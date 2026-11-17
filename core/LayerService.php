<?php
/* ═══════════════════════════════════════════════════════════
 * 🧱 LayerService · 落地三层补齐（J1/K1/K2/O1/G2）
 * 2026-10-27 · 基如山位
 * J1 岗位卡：一页纸（职责/权限/动作/风险/验收/owner）；无卡不上线
 * K1 三类知识：CRM/产品/SOP 分类+owner+认证
 * K2 SOP 知识化：从 flow_defs/nodes 生成可检索 SOP
 * O1 闭环最后一环：outcome→知识更新草稿→人确认→入库（版本+1）
 * G2 可复制：场景模板包（岗位+流程+知识+指标，不导数据）
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class LayerService
{
    /* J1 生成/更新岗位卡草稿 */
    public static function genJobCards(): array
    {
        $pdo = Database::pdo();
        $agents = $pdo->query("SELECT code,name,domain,role,prompt,owner,accept_metric,enabled FROM agent_defs ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $ins = $pdo->prepare("INSERT INTO agent_job_cards (agent_code,duty,permission_scope,actions_json,risk_max,accept_metric,owner,status,version,updated_at)
            VALUES (?,?,?,?,?,?,?, 'draft', 1, ?)
            ON CONFLICT(agent_code) DO UPDATE SET duty=excluded.duty,permission_scope=excluded.permission_scope,actions_json=excluded.actions_json,risk_max=excluded.risk_max,accept_metric=excluded.accept_metric,owner=excluded.owner,updated_at=excluded.updated_at");
        $n = 0;
        foreach ($agents as $a) {
            $st = $pdo->prepare("SELECT id,entity,action_code,risk_level FROM meta_action WHERE impl_type='agent' AND (impl_ref=? OR impl_ref=?)");
            $st->execute([$a['code'], $a['code'] . '@zhiwei']);
            $acts = $st->fetchAll(PDO::FETCH_ASSOC);
            $risk = 'none';
            $order = ['none' => 0, 'low' => 1, 'mid' => 2, 'high' => 3];
            foreach ($acts as $x) { if (($order[$x['risk_level']] ?? 0) > ($order[$risk] ?? 0)) { $risk = $x['risk_level']; } }
            $duty = trim((string) $a['role']) !== '' ? $a['role'] : mb_substr((string) $a['prompt'], 0, 120);
            $ins->execute([$a['code'], $duty, (string) $a['domain'], json_encode($acts, JSON_UNESCAPED_UNICODE), $risk,
                (string) ($a['accept_metric'] ?? ''), (string) ($a['owner'] ?? ''), date('Y-m-d H:i:s')]);
            $n++;
        }
        return ['ok' => true, 'cards' => $n];
    }

    public static function jobCards(): array
    {
        $pdo = Database::pdo();
        return ['ok' => true, 'cards' => $pdo->query("SELECT * FROM agent_job_cards ORDER BY status, agent_code")->fetchAll(PDO::FETCH_ASSOC)];
    }

    public static function certifyCard(string $code, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM agent_job_cards WHERE agent_code=?"); $st->execute([$code]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) { return ['ok' => false, 'error' => '岗位卡不存在']; }
        foreach (['duty', 'permission_scope', 'accept_metric', 'owner'] as $k) {
            if (trim((string) $c[$k]) === '') { return ['ok' => false, 'error' => '岗位卡缺：' . $k . '（不许空卡认证）']; }
        }
        $pdo->prepare("UPDATE agent_job_cards SET status='certified', version=version+1, certified_by=?, certified_at=?, updated_at=? WHERE agent_code=?")
            ->execute([$user, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $code]);
        return ['ok' => true, 'version' => (int) $c['version'] + 1];
    }

    /* K1 三类知识分类（approval→SOP；form/doc→产品；term→其他；可再人工改） */
    public static function classifyKnowledge(): array
    {
        $pdo = Database::pdo();
        $pdo->exec("UPDATE kb_docs SET kb_class='sop' WHERE dtype='approval'");
        $pdo->exec("UPDATE kb_docs SET kb_class='product' WHERE dtype IN ('form','doc')");
        $pdo->exec("UPDATE kb_docs SET kb_class='other' WHERE dtype IN ('term','system','enum','label')");
        $rows = $pdo->query("SELECT kb_class, COUNT(*) n FROM kb_docs GROUP BY kb_class")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'by_class' => $rows];
    }

    public static function knowledgeStats(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs")->fetchColumn();
        $cert = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE kb_certified=1")->fetchColumn();
        $by = [];
        foreach (['crm', 'product', 'sop', 'other'] as $c) { $by[$c] = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE kb_class='$c'")->fetchColumn(); }
        return ['ok' => true, 'total' => $total, 'certified' => $cert,
            'certified_rate' => $total > 0 ? round($cert / $total * 100, 1) : 0.0, 'by_class' => $by,
            'definition' => '三类知识=CRM（客户）/产品（能给什么）/SOP（怎么做）；认证=有 owner 且人工确认'];
    }

    public static function certifyKnowledge(int $id, string $owner, string $user): array
    {
        if (trim($owner) === '') { return ['ok' => false, 'error' => 'owner 必填']; }
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE kb_docs SET kb_owner=?, kb_certified=1, kb_version=kb_version+1 WHERE id=?")->execute([$owner, $id]);
        return ['ok' => true];
    }

    /* K2 SOP 知识化：flow_defs+nodes → kb_docs(dtype=sop) */
    public static function sopGenerate(): array
    {
        $pdo = Database::pdo();
        $flows = $pdo->query("SELECT id,name,biz_type,description FROM flow_defs WHERE enabled=1")->fetchAll(PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($flows as $f) {
            $title = 'SOP：' . $f['name'];
            $chk = $pdo->prepare("SELECT id FROM kb_docs WHERE dtype='sop' AND source=? LIMIT 1"); $chk->execute(['flow:' . $f['id']]);
            if ($chk->fetchColumn()) { continue; }
            $st = $pdo->prepare("SELECT step,node_name,role_key,node_type FROM flow_nodes WHERE flow_id=? ORDER BY step");
            $st->execute([$f['id']]);
            $lines = ['流程：' . $f['name'], '类型：' . $f['biz_type'], '说明：' . $f['description']];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $nd) {
                $lines[] = '第' . $nd['step'] . '步 [' . $nd['node_type'] . '] ' . $nd['node_name'] . '（角色：' . $nd['role_key'] . '）';
            }
            $pdo->prepare("INSERT INTO kb_docs (dtype,source,title,content,domain,kb_class,kb_owner,kb_certified,kb_version,weight,used_count,created_at,updated_at) VALUES ('sop',?,?,?,?, 'sop','',0,1,50,0,?,?)")
                ->execute(['flow:' . $f['id'], $title, implode("\n", $lines), (string) $f['biz_type'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
            $n++;
        }
        return ['ok' => true, 'generated' => $n, 'enabled_flows' => count($flows)];
    }

    /* O1 闭环最后一环：outcome → 知识更新草稿 */
    public static function suggestUpdates(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT t.* FROM decision_trace t LEFT JOIN kb_update_drafts d ON d.trace_id=t.id WHERE t.outcome<>'' AND d.id IS NULL ORDER BY t.id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($rows as $t) {
            $title = '经验更新：' . mb_substr((string) $t['chosen'], 0, 40);
            $body = '对象：' . $t['subject_type'] . '#' . $t['subject_id'] . "\n结论：" . $t['chosen'] . "\n结果：" . $t['outcome'] . ($t['outcome_metric'] !== '' ? '（指标：' . $t['outcome_metric'] . '）' : '');
            $pdo->prepare("INSERT INTO kb_update_drafts (trace_id,subject_type,subject_id,title,body,status,created_at) VALUES (?,?,?,?,?, 'draft', ?)")
                ->execute([(int) $t['id'], $t['subject_type'], (int) $t['subject_id'], $title, $body, date('Y-m-d H:i:s')]);
            $n++;
        }
        return ['ok' => true, 'drafts' => $n];
    }

    public static function updates(): array
    {
        $pdo = Database::pdo();
        return ['ok' => true, 'drafts' => $pdo->query("SELECT * FROM kb_update_drafts ORDER BY status, id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC)];
    }

    public static function confirmUpdate(int $id, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM kb_update_drafts WHERE id=?"); $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) { return ['ok' => false, 'error' => '草稿不存在']; }
        if ($d['status'] !== 'draft') { return ['ok' => false, 'error' => '非 draft']; }
        $pdo->prepare("INSERT INTO kb_docs (dtype,source,title,content,domain,kb_class,kb_owner,kb_certified,kb_version,weight,used_count,created_at,updated_at) VALUES ('feedback',?,?,?, '', 'sop', ?,1,1,40,0,?,?)")
            ->execute(['trace:' . $d['trace_id'], $d['title'], $d['body'], $user, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $pdo->prepare("UPDATE kb_update_drafts SET status='confirmed', confirmed_by=?, confirmed_at=? WHERE id=?")->execute([$user, date('Y-m-d H:i:s'), $id]);
        return ['ok' => true, 'kb_id' => (int) $pdo->lastInsertId()];
    }

    /* G2 场景模板包（只导能力，不导业务数据） */
    public static function exportTemplate(string $name, string $user): array
    {
        $pdo = Database::pdo();
        $metrics = [];
        try { $metrics = $pdo->query("SELECT DISTINCT metriccode FROM metric_defs")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { $metrics = []; }
        $pack = [
            'name' => $name, 'version' => 1, 'exported_at' => date('Y-m-d H:i:s'),
            'job_cards' => $pdo->query("SELECT agent_code,duty,permission_scope,risk_max,accept_metric,owner FROM agent_job_cards WHERE status='certified'")->fetchAll(PDO::FETCH_ASSOC),
            'flows' => $pdo->query("SELECT id,name,biz_type FROM flow_defs WHERE enabled=1")->fetchAll(PDO::FETCH_ASSOC),
            'knowledge' => ['classes' => ['crm', 'product', 'sop'], 'certified_required' => true],
            'metrics' => $metrics,
        ];
        $pdo->prepare("INSERT INTO scenario_templates (name,pack_json,created_by,created_at) VALUES (?,?,?,?)")
            ->execute([$name, json_encode($pack, JSON_UNESCAPED_UNICODE), $user, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'pack' => $pack];
    }

    public static function templates(): array
    {
        $pdo = Database::pdo();
        return ['ok' => true, 'templates' => $pdo->query("SELECT id,name,created_by,created_at FROM scenario_templates ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** 导入预检（不写数据）：检查引用是否齐 */
    public static function importDryRun(array $pack): array
    {
        $pdo = Database::pdo();
        $missing = [];
        foreach ((array) ($pack['job_cards'] ?? []) as $c) {
            if (empty($c['agent_code'])) { continue; }
            $st = $pdo->prepare("SELECT COUNT(*) FROM agent_defs WHERE code=?"); $st->execute([$c['agent_code']]);
            if ((int) $st->fetchColumn() === 0) { $missing[] = '员工缺失：' . $c['agent_code']; }
        }
        foreach ((array) ($pack['flows'] ?? []) as $f) {
            if (empty($f['id'])) { continue; }
            $st = $pdo->prepare("SELECT COUNT(*) FROM flow_defs WHERE id=?"); $st->execute([(int) $f['id']]);
            if ((int) $st->fetchColumn() === 0) { $missing[] = '流程缺失：' . $f['id']; }
        }
        return ['ok' => true, 'dry_run' => true, 'missing' => $missing, 'ready' => count($missing) === 0,
            'note' => '导入只建/更新能力定义，不导入业务数据'];
    }
}
