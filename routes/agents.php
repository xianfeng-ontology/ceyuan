<?php
/* ---------------- 智能体中心（数字员工：可配置 · 可灵活增加） ---------------- */

/* 🎯 G3（2026-10-27）：27 个数字员工的 accept_metric 逐条求值
   —— 必须放**扁平层**：放进 /api/agent/orchestrate 的外层 if 里会被 404（实测过） */
if ($path === '/api/agent/metrics/acceptance' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/AgentMetricService.php';
    $r = AgentMetricService::runAll(Database::pdo());
    json_out(['ok' => true, 'coverage_pct' => $r['coverage_pct'], 'with_data_pct' => $r['with_data_pct'],
              'total' => $r['total'], 'computable' => $r['computable'], 'items' => $r['items'],
              'unsupported' => $r['unsupported']]);
}

if ($path === '/api/agents' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $st = Database::pdo()->query('SELECT * FROM agent_defs ORDER BY domain, id');
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // 附加经验统计
    foreach ($rows as &$r) {
        $es = Database::pdo()->prepare('SELECT COUNT(*) c FROM agent_experiences WHERE agent_key=?');
        $es->execute([$r['code']]);
        $r['exp_count'] = (int) $es->fetchColumn();
    }
    json_out(['ok' => true, 'agents' => $rows]);
}
if ($path === '/api/agents' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    if ($action === 'add') {
        $code = trim((string) ($d['code'] ?? ''));
        $name = trim((string) ($d['name'] ?? ''));
        if ($code === '' || $name === '') { json_out(['ok' => false, 'error' => '代号与名称必填']); }
        $pdo->prepare('INSERT INTO agent_defs (code,name,icon,domain,module,role,enabled,model,tier,temperature,max_tokens,context_window,prompt,output_format,knowledge_domain,learn_enabled,learn_reference,shortcut,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$code, $name, $d['icon'] ?? '🤖', $d['domain'] ?? '研发', $d['module'] ?? '', $d['role'] ?? '',
                (int) ($d['enabled'] ?? 1), $d['model'] ?? 'auto', $d['tier'] ?? 'auto', $d['temperature'] ?? '0.7',
                (int) ($d['max_tokens'] ?? 4096), (int) ($d['context_window'] ?? 32768), $d['prompt'] ?? '',
                $d['output_format'] ?? 'markdown', $d['knowledge_domain'] ?? '', (int) ($d['learn_enabled'] ?? 1),
                (int) ($d['learn_reference'] ?? 1), $d['shortcut'] ?? '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
    }
    if ($action === 'update') {
        $fields = ['name','icon','domain','module','role','model','tier','temperature','output_format','knowledge_domain','prompt','shortcut'];
        $sets = []; $vals = [];
        foreach ($fields as $f) { if (array_key_exists($f, $d)) { $sets[] = "$f = ?"; $vals[] = (string) $d[$f]; } }
        foreach (['enabled','max_tokens','context_window','learn_enabled','learn_reference'] as $f) { if (array_key_exists($f, $d)) { $sets[] = "$f = ?"; $vals[] = (int) $d[$f]; } }
        if (!$sets) { json_out(['ok' => false, 'error' => '无更新字段']); }
        $sets[] = 'updated_at = ?'; $vals[] = date('Y-m-d H:i:s'); $vals[] = $id;
        $pdo->prepare("UPDATE agent_defs SET " . implode(',', $sets) . " WHERE id = ?")->execute($vals);
        json_out(['ok' => true, 'message' => '已更新']);
    }
    if ($action === 'toggle') {
        $st = $pdo->prepare('SELECT enabled FROM agent_defs WHERE id=?'); $st->execute([$id]);
        $cur = (int) ($st->fetchColumn() ?: 0);
        $pdo->prepare('UPDATE agent_defs SET enabled=?,updated_at=? WHERE id=?')->execute([$cur ? 0 : 1, date('Y-m-d H:i:s'), $id]);
        json_out(['ok' => true, 'enabled' => $cur ? 0 : 1]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM agent_defs WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------------- 智能体经验库（数字员工学习闭环：记录→检索→反馈） ---------------- */
function exp_embed(string $text): ?array
{
    $m = ModelRouter::route('embedding', '', 0);
    if (!$m) { return null; }
    return ModelRouter::embed($m, $text);
}
function exp_cosim(array $a, array $b): float
{
    $n = min(count($a), count($b));
    $dot = 0.0; $na = 0.0; $nb = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $dot += $a[$i] * $b[$i];
        $na += $a[$i] * $a[$i];
        $nb += $b[$i] * $b[$i];
    }
    if ($na == 0 || $nb == 0) { return 0.0; }
    return $dot / (sqrt($na) * sqrt($nb));
}
if ($path === '/api/agent/experience' && $method === 'POST') {
    $me = currentUser();
    // 支持智味/策元引擎签名调用（Agent 自动沉淀经验）
    if (!$me && !EngineAuth::verify($method, $path, file_get_contents('php://input'), getallheaders())) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? 'record');
    $pdo = Database::pdo();
    if ($action === 'record') {
        $agent = (string) ($d['agent'] ?? 'general');
        $scene = trim((string) ($d['scene'] ?? ''));
        $output = trim((string) ($d['output'] ?? ''));
        if ($scene === '' || $output === '') { json_out(['ok' => false, 'error' => '场景与输出必填']); }
        $inputSummary = trim((string) ($d['input'] ?? ''));
        $tags = trim((string) ($d['tags'] ?? ''));
        // 向量化（bge-m3）
        $vec = exp_embed($scene . ' ' . $inputSummary);
        $pdo->prepare('INSERT INTO agent_experiences (agent_key,scene,input_summary,output,feedback,weight,tags,embedding,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$agent, $scene, $inputSummary, $output, 'accepted', 1.0, $tags, $vec ? json_encode($vec) : '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
        // 智能体标签同步到 Agent 配置（下次调用可见）
        json_out(['ok' => true, 'id' => $id, 'embedded' => $vec !== null]);
    }
    if ($action === 'search') {
        $agent = (string) ($d['agent'] ?? '');
        $query = trim((string) ($d['query'] ?? ''));
        $top = min(10, (int) ($d['top'] ?? 5));
        $qvec = $query !== '' ? exp_embed($query) : null;
        $sql = 'SELECT * FROM agent_experiences' . ($agent !== '' ? ' WHERE agent_key = ?' : '') . ' ORDER BY id DESC LIMIT 200';
        $st = $agent !== '' ? $pdo->prepare($sql) : $pdo->query($sql);
        if ($agent !== '') { $st->execute([$agent]); }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $scored = [];
        foreach ($rows as $r) {
            $score = 0.0;
            if ($qvec !== null && !empty($r['embedding'])) {
                $ev = json_decode($r['embedding'], true);
                if (is_array($ev)) { $score += exp_cosim($qvec, $ev) * 0.8; }
            }
            if ($query !== '') {
                if (mb_strpos($r['scene'], $query) !== false) { $score += 0.3; }
                if (mb_strpos($r['tags'], $query) !== false) { $score += 0.2; }
            }
            $score *= (float) $r['weight'];
            $scored[] = ['id' => (int) $r['id'], 'agent' => $r['agent_key'], 'scene' => $r['scene'], 'output' => $r['output'], 'feedback' => $r['feedback'], 'weight' => (float) $r['weight'], 'tags' => $r['tags'], 'score' => round($score, 4)];
        }
        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);
        json_out(['ok' => true, 'hits' => array_slice($scored, 0, $top)]);
    }
    if ($action === 'feedback') {
        $id = (int) ($d['id'] ?? 0);
        $fb = in_array($d['feedback'] ?? '', ['accepted', 'modified', 'rejected'], true) ? $d['feedback'] : 'accepted';
        $weight = match ($fb) { 'accepted' => 1.5, 'modified' => 1.0, 'rejected' => 0.2 };
        $pdo->prepare('UPDATE agent_experiences SET feedback=?,weight=?,updated_at=? WHERE id=?')
            ->execute([$fb, $weight, date('Y-m-d H:i:s'), $id]);
        json_out(['ok' => true, 'weight' => $weight]);
    }
    if ($action === 'list') {
        $agent = (string) ($d['agent'] ?? '');
        $sql = 'SELECT id,agent_key,scene,feedback,weight,tags,created_at FROM agent_experiences' . ($agent !== '' ? ' WHERE agent_key = ?' : '') . ' ORDER BY id DESC LIMIT 50';
        $st = $agent !== '' ? $pdo->prepare($sql) : $pdo->query($sql);
        if ($agent !== '') { $st->execute([$agent]); }
        json_out(['ok' => true, 'list' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 📢 P0-6b #1（2026-10-20）：跨引擎异常推送接收端（alert-scan 定时器签名直调）。
   ⚠️ 位置纪律：必须在 /api/agent/orchestrate 编排块【之前】——该块开头有统一 session 闸
      （str_starts_with('/api/agent/orchestrate') + if(!$me) NOAUTH），本端点走 EngineAuth 双通道
      （无 session 的定时器场景），闸后即被拦（#1358 后续诊断锁定的真因）。
   铁律：只收推送登记（AutoException::raise 自带防重），不回写来源引擎。 */
if ($path === '/api/agent/orchestrate/exception' && $method === 'POST') {
    $me = currentUser();
    $body = (string) file_get_contents('php://input');
    /* 🔧 取签名头：php-cgi (FastCGI) 无 getallheaders()——从 $_SERVER HTTP_X_SIG_* 前缀取（CrossReadGate L82 同款正解） */
    $sigHeaders = [];
    foreach ($_SERVER as $k => $v) {
        if (str_starts_with((string) $k, 'HTTP_X_SIG_')) {
            $sigHeaders[str_replace('_', '-', substr((string) $k, 5))] = $v;
        }
    }
    if (!$me && !EngineAuth::verify($method, $path, $body, $sigHeaders)) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    require_once __DIR__ . '/../core/AutoException.php';
    $d = json_decode($body, true) ?: [];
    $src = trim((string) ($d['source'] ?? ''));
    $title = trim((string) ($d['title'] ?? ''));
    if ($src === '' || $title === '') { json_out(['ok' => false, 'error' => 'source 与 title 必填']); }
    $user = $me ? (string) $me['username'] : ('engine:' . ($d['source'] ?? 'remote'));
    json_out(AutoException::raise(
        $src,
        (string) ($d['entity'] ?? ''),
        (int) ($d['bizId'] ?? 0),
        (string) ($d['level'] ?? 'yellow'),
        $title,
        (string) ($d['detail'] ?? ''),
        $user
    ));
}


/* P0-6b #1：策元异常人工复核关闭（AutoException::resolve 的页面出口）。
   位置纪律：必须在 /api/agent/orchestrate 统一 session 块之前；只允许登录用户操作，不开放匿名机器写入。 */
if ($path === '/api/agent/orchestrate/exception/resolve' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($d['id'] ?? 0);
    if ($id <= 0) { json_out(['ok' => false, 'error' => '缺少异常任务 ID']); }
    require_once __DIR__ . '/../core/AutoException.php';
    json_out(AutoException::resolve($id, (string) $me['username'], (string) ($d['note'] ?? '')));
}

/* ═══════════════════════════════════════════════════════════
   🧭 纠偏A/B/C（2026-10-23 · 战略复盘二）：意图对象 / 决策轨迹 / 金标标注
   /api/intent/create|list|advance|resume|traces   （意图跨天持有 + 调度 + 轨迹）
   /api/agent/gold/list|label|export              （金标双人标注工具；标注是人的动作）
   /api/agent/trace/recent                        （轨迹审计抽样）
   铁律：全部登录闸；标注/放行留痕到人；AI 不自标。 */
if (str_starts_with($path, '/api/intent') || str_starts_with($path, '/api/agent/gold') || $path === '/api/agent/trace/recent') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $meName2 = (string) ($me['username'] ?? '');
    $pdo2 = Database::pdo();
    $d2 = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];

    if ($path === '/api/intent/create' && $method === 'POST') {
        require_once __DIR__ . '/../core/IntentService.php';
        json_out(IntentService::create($d2, $meName2));
    }
    if ($path === '/api/intent/list' && $method === 'GET') {
        require_once __DIR__ . '/../core/IntentService.php';
        json_out(['ok' => true, 'intents' => IntentService::list((int) ($_GET['limit'] ?? 50))]);
    }
    if ($path === '/api/intent/advance' && $method === 'POST') {
        require_once __DIR__ . '/../core/IntentService.php';
        @ini_set('max_execution_time', '500');
        if (function_exists('set_time_limit')) { @set_time_limit(500); }   /* 🩺 长链执行：防 180s 硬超时 */
        $iid = (int) ($d2['id'] ?? 0);
        if ($iid <= 0) { json_out(['ok' => false, 'error' => '缺少意图 id']); }
        json_out(IntentService::advance($iid, $meName2, false));   /* web 只入队：执行交 CLI 调度器（180s 硬超时规避） */
    }
    if ($path === '/api/intent/resume' && $method === 'POST') {
        require_once __DIR__ . '/../core/IntentService.php';
        $iid = (int) ($d2['id'] ?? 0);
        if ($iid <= 0) { json_out(['ok' => false, 'error' => '缺少意图 id']); }
        json_out(IntentService::resume($iid, $meName2, (string) ($d2['note'] ?? '')));
    }
    if ($path === '/api/intent/traces' && $method === 'GET') {
        require_once __DIR__ . '/../core/DecisionTraceService.php';
        $iid = (int) ($_GET['id'] ?? 0);
        if ($iid <= 0) { json_out(['ok' => false, 'error' => '缺少意图 id']); }
        json_out(['ok' => true, 'traces' => DecisionTraceService::timeline('intent', $iid)]);
    }
    if ($path === '/api/agent/trace/recent' && $method === 'GET') {
        require_once __DIR__ . '/../core/DecisionTraceService.php';
        json_out(['ok' => true, 'traces' => DecisionTraceService::recent((int) ($_GET['limit'] ?? 20), (string) ($_GET['subject_type'] ?? '')), 'coverage' => DecisionTraceService::coverage()]);
    }
    if ($path === '/api/agent/gold/list' && $method === 'GET') {
        $chain = trim((string) ($_GET['chain'] ?? ''));
        $only = (int) ($_GET['only_unlabeled'] ?? 0);
        $sql = "SELECT id,chain,entity,biz_id,input_json,ai_verdict,ai_reason,label,label_note,label_by,label_at,label2,label_note2,label_by2,label_at2,source,created_at FROM ai_gold_set WHERE 1=1";
        $args = [];
        if ($chain !== '') { $sql .= ' AND chain=?'; $args[] = $chain; }
        if ($only) { $sql .= " AND label=''"; }
        $sql .= ' ORDER BY id ASC LIMIT ?'; $args[] = (int) ($_GET['limit'] ?? 100);
        $st = $pdo2->prepare($sql); $st->execute($args);
        json_out(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }
    if ($path === '/api/agent/gold/label' && $method === 'POST') {
        $gid = (int) ($d2['id'] ?? 0);
        $label = trim((string) ($d2['label'] ?? ''));
        $slot = (int) ($d2['slot'] ?? 1);
        if ($gid <= 0) { json_out(['ok' => false, 'error' => '缺少金标 id']); }
        if (!in_array($label, ['0', '1'], true)) { json_out(['ok' => false, 'error' => 'label 须为 0/1（1=需处置/应拦截）']); }
        $now2 = date('Y-m-d H:i:s');
        if ($slot === 2) {
            $pdo2->prepare('UPDATE ai_gold_set SET label2=?, label_note2=?, label_by2=?, label_at2=? WHERE id=?')
                ->execute([$label, (string) ($d2['note'] ?? ''), $meName2, $now2, $gid]);
        } else {
            $pdo2->prepare('UPDATE ai_gold_set SET label=?, label_note=?, label_by=?, label_at=? WHERE id=?')
                ->execute([$label, (string) ($d2['note'] ?? ''), $meName2, $now2, $gid]);
        }
        try {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('update', 'ai_gold_set', $gid, "金标标注 slot{$slot}={$label}（{$meName2}）", ['module' => 'agent:gold']);
        } catch (Throwable $e) {}
        json_out(['ok' => true, 'id' => $gid, 'slot' => $slot, 'label' => $label]);
    }
    if ($path === '/api/agent/gold/export' && $method === 'GET') {
        $chain = trim((string) ($_GET['chain'] ?? ''));
        $sql = 'SELECT id,chain,entity,biz_id,input_json,ai_verdict,ai_reason,label FROM ai_gold_set';
        $args = [];
        if ($chain !== '') { $sql .= ' WHERE chain=?'; $args[] = $chain; }
        $sql .= ' ORDER BY id ASC';
        $st = $pdo2->prepare($sql); $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="gold_' . ($chain ?: 'all') . '_' . date('Ymd') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");   /* BOM：Excel 中文不乱码 */
        fputcsv($out, ['id', 'chain', 'entity', 'biz_id', 'ai_verdict', 'label(1=需处置/应拦截,0=否)', 'input_json', 'ai_reason']);
        foreach ($rows as $r) {
            fputcsv($out, [$r['id'], $r['chain'], $r['entity'], $r['biz_id'], $r['ai_verdict'], $r['label'], $r['input_json'], $r['ai_reason']]);
        }
        fclose($out);
        exit;
    }
    json_out(['ok' => false, 'error' => '未知意图/轨迹/金标操作']);
}

/* 🧾 纠偏N5（2026-10-24）：审计抽样 + 成熟度自评（独立路径，必须在 orchestrate 块之前） */
if ($path === '/api/agent/audit-sample' || $path === '/api/agent/maturity') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $meName = (string) ($me['username'] ?? '');
    require_once __DIR__ . '/../core/OrchestrateService.php';
    $pdo = Database::pdo();
    if ($path === '/api/agent/audit-sample' && $method === 'GET') {
        $n = max(1, min(500, (int) ($_GET['n'] ?? 100)));
        $rows = $pdo->query("SELECT id,user_name,action,module,entity,entity_id,detail,sensitivity,created_at FROM operation_log ORDER BY RANDOM() LIMIT $n")->fetchAll(PDO::FETCH_ASSOC);
        $hi = 0; foreach ($rows as $r) { if (in_array((string) ($r['sensitivity'] ?? ''), ['high', 'critical'], true)) { $hi++; } }
        json_out(['ok' => true, 'requested' => $n, 'sampled' => count($rows), 'high_sensitivity' => $hi,
            'operator' => $meName, 'generated_at' => date('Y-m-d H:i:s'), 'samples' => $rows,
            'note' => '审计判据：抽样逐笔核 权限越界/错操作/漏操作；签字由审计部门完成']);
    }
    if ($path === '/api/agent/maturity' && $method === 'GET') {
        $m = OrchestrateService::metrics();
        $mm = $m['metrics'] ?? [];
        $mau = (float) ($mm['mau_rate']['value'] ?? 0);
        $auto = (float) ($mm['auto_complete_rate']['value'] ?? 0);
        $take = (float) ($mm['takeover_rate_threshold']['value'] ?? 100);
        $val = (float) ($mm['value_total']['value'] ?? 0);
        $level = 1; $why = 'Demo：真实业务调用极少';
        if ($mau >= 30) { $level = 2; $why = '部分部门在用'; }
        if ($mau >= 50 && $auto >= 60 && $val > 0) { $level = 3; $why = '核心场景在用且有可算成本节省'; }
        if ($mau >= 70 && $auto >= 75 && $take < 20) { $level = 4; $why = '核心流程离不开（阈值达标）'; }
        json_out(['ok' => true, 'level' => $level, 'why' => $why, 'mau_rate' => $mau, 'auto_complete_rate' => $auto, 'takeover_rate' => $take, 'value_total' => $val,
            'definition' => '1 Demo/2 部分部门/3 核心场景+成本节省/4 离不开+30天无P1/5 融入业务逻辑']);
    }
}

/* ═══════════════════════════════════════════════════════════
   🤖 P0-2 Agent 编排最小闭环（2026-10-16 · 基如山位 · 契约 P0-2需求契约-20261016.md）
   /api/agent/orchestrate/plan   POST 一句话 → LLM 拆解任务卡草案（A1 锚定/A2 降级）→ 落库 draft
   /api/agent/orchestrate/confirm POST {id, cards?} 人确认（可改卡）→ 逐卡串行执行 → done/paused
   /api/agent/orchestrate/list   GET 台账
   铁律：AI 只出草案（执行须人确认 status 机防跳步）；执行零直写业务库；全程留痕 */
if (str_starts_with($path, '/api/agent/orchestrate')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/OrchestrateService.php';
    require_once __DIR__ . '/../core/OpLogService.php';
    $pdo = Database::pdo();
    $d = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
    $meName = (string) ($me['username'] ?? '');
    $now = date('Y-m-d H:i:s');

    if ($path === '/api/agent/orchestrate/plan' && $method === 'POST') {
        @ini_set('max_execution_time', '200');
        $query = trim((string) ($d['query'] ?? ''));
        if ($query === '') { json_out(['ok' => false, 'error' => '请输入要编排的任务']); }
        $p = OrchestrateService::plan($query, $meName);
        if (empty($p['ok'])) { json_out($p); }
        $intentId = (int) ($d['intent_id'] ?? 0);   /* 🧭 纠偏A：任务可归属某意图（跨天持有） */
        $pdo->prepare('INSERT INTO agent_tasks (summary,query_text,cards_json,status,created_by,created_at,intent_id) VALUES (?,?,?,?,?,?,?)')
            ->execute([mb_substr($query, 0, 120), $query, json_encode($p['cards'], JSON_UNESCAPED_UNICODE), 'draft', $meName, $now, $intentId]);
        $tid = (int) $pdo->lastInsertId();
        OpLogService::log('insert', 'agent_tasks', $tid, "编排草案提交（{$p['source']}）：{$query} · " . count($p['cards']) . ' 卡', ['module' => 'agent:orchestrate']);
        json_out(['ok' => true, 'id' => $tid, 'cards' => $p['cards'], 'source' => $p['source'], 'dropped' => $p['dropped'], 'tip' => 'AI 草案：可增删改卡后点「确认执行」']);
    }

    if ($path === '/api/agent/orchestrate/confirm' && $method === 'POST') {
        @ini_set('max_execution_time', '900');
        $id = (int) ($d['id'] ?? 0);
        $edited = $d['cards'] ?? null;
        /* 人可改卡：仅 draft 态允许覆写 cards_json（编辑也是确认的一部分） */
        if (is_array($edited)) {
            $st = $pdo->prepare('SELECT status FROM agent_tasks WHERE id=?'); $st->execute([$id]);
            if ($st->fetchColumn() === 'draft') {
                $clean = []; $seq = 1;
                foreach ($edited as $c) {
                    $code = trim((string) ($c['agent_code'] ?? ''));
                    $task = trim((string) ($c['task'] ?? ''));
                    if ($code === '' || $task === '') { continue; }
                    $an = false;
                    if (preg_match('/^([^@]+)@zhiwei$/', $code, $rm)) {
                        /* 跨引擎卡：按对侧只读清单验真，避免本地 agent_defs 误拒合法远程智能体 */
                        require_once __DIR__ . '/../core/AgentProfileService.php';
                        foreach (AgentProfileService::remoteAgentList('zhiwei') as $ra) {
                            if ((string) ($ra['code'] ?? '') === $rm[1]) { $an = (string) ($ra['name'] ?? $rm[1]); break; }
                        }
                    } else {
                        $ag = $pdo->prepare('SELECT name FROM agent_defs WHERE code=? AND enabled=1'); $ag->execute([$code]);
                        $an = $ag->fetchColumn();
                    }
                    if ($an === false) { json_out(['ok' => false, 'error' => "智能体不可用：{$code}（写入闸）"]); }
                    $clean[] = ['seq' => $seq++, 'agent_code' => $code, 'agent_name' => (string) $an, 'task' => mb_substr($task, 0, 500), 'expect' => mb_substr(trim((string) ($c['expect'] ?? '')), 0, 300)];
                }
                if (!$clean) { json_out(['ok' => false, 'error' => '编辑后无有效任务卡']); }
                /* 🧭 纠偏B（2026-10-23）：人工改卡也是决策点——记轨迹（原卡 vs 改后卡，谁改的） */
                try {
                    $oldSt = $pdo->prepare('SELECT cards_json FROM agent_tasks WHERE id=?'); $oldSt->execute([$id]);
                    $oldCards = json_decode((string) $oldSt->fetchColumn(), true) ?: [];
                    if ($oldCards !== $clean) {
                        require_once __DIR__ . '/../core/DecisionTraceService.php';
                        DecisionTraceService::record('agent_task', $id,
                            array_map(fn($x) => (string) ($x['agent_code'] ?? '') . ':' . mb_substr((string) ($x['task'] ?? ''), 0, 60), $oldCards),
                            'human_edited:' . count($clean) . '卡',
                            '人工修改任务卡（AI 原案被改）', '人工确认编辑', $meName, 0);
                    }
                } catch (Throwable $e) {}
                $pdo->prepare('UPDATE agent_tasks SET cards_json=? WHERE id=?')->execute([json_encode($clean, JSON_UNESCAPED_UNICODE), $id]);
            }
        }
        json_out(OrchestrateService::confirmAndRun($id, $meName));
    }

    if ($path === '/api/agent/orchestrate/list' && $method === 'GET') {
        json_out(['ok' => true, 'tasks' => OrchestrateService::list((int) ($_GET['limit'] ?? 50))]);
    }

    /* 📊 P0-6 D 基线账：自动化率/时效/异常拦截（agent_tasks 聚合） */
    if ($path === '/api/agent/orchestrate/stats' && $method === 'GET') {
        json_out(['ok' => true, 'stats' => OrchestrateService::stats()]);
    }

    /* 📐 纠偏②（2026-10-23）：价值链四指标（常态化调用率/活跃员工率/建议采纳率/人工接管率/时效/失败分类/问责覆盖率） */
    if ($path === '/api/agent/orchestrate/metrics' && $method === 'GET') {
        json_out(OrchestrateService::metrics());
    }

    /* 🎯 G3（2026-10-27）：27 个数字员工的 accept_metric 逐条求值 —— 已移到文件顶层扁平路由
       （原放此处时被 /api/agent/orchestrate 外层条件挡住，实测 404；教训：新增路由必须注册在扁平层） */

    /* 🧑‍💼 纠偏L5（2026-10-24）：部门级 Agent 五件套检查（部门/责任人/绑定动作/验收指标/试跑留痕） */
    if ($path === '/api/agent/orchestrate/onboard-check' && $method === 'GET') {
        require_once __DIR__ . '/../core/AgentOnboardService.php';
        json_out(AgentOnboardService::check());
    }
    if ($path === '/api/agent/orchestrate/onboard-set' && $method === 'POST') {
        require_once __DIR__ . '/../core/AgentOnboardService.php';
        $code = trim((string) ($d['code'] ?? ''));
        if ($code === '') { json_out(['ok' => false, 'error' => '缺少 code']); }
        json_out(AgentOnboardService::setMeta($code, $d, $meName));
    }

    /* 📝 纠偏L2（2026-10-24）：Evals 结果回填——把"做完"变成"做对了"（无结果=无法校准）
       用法：{task_id, outcome:"业务结果描述", metric:"可量化指标（如 交付准时率 92%）"} */
    if ($path === '/api/agent/orchestrate/outcome' && $method === 'POST') {
        require_once __DIR__ . '/../core/DecisionTraceService.php';
        $tid = (int) ($d['task_id'] ?? 0);
        $outcome = trim((string) ($d['outcome'] ?? ''));
        if ($tid <= 0 || $outcome === '') { json_out(['ok' => false, 'error' => 'task_id 与 outcome 必填']); }
        $st = $pdo->prepare('SELECT id,summary,status FROM agent_tasks WHERE id=?'); $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { json_out(['ok' => false, 'error' => '任务不存在']); }
        $r = DecisionTraceService::reportOutcome('agent_task', $tid, $outcome, (string) ($d['metric'] ?? ''));
        if (empty($r['ok'])) {
            /* 无待回填轨迹（历史任务）：补一条结果轨迹（只追加，不改历史） */
            DecisionTraceService::record('agent_task', $tid, [], 'outcome_backfill', '', '结果回填（补记）', $meName, (int) ($t['intent_id'] ?? 0) ?? 0, $outcome, (string) ($d['metric'] ?? ''));
            $r = ['ok' => true, 'backfilled' => true];
        }
        try { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::log('update', 'agent_tasks', $tid, "结果回填：{$outcome}" . (($d['metric'] ?? '') !== '' ? '（' . $d['metric'] . '）' : ''), ['module' => 'agent:eval']); } catch (Throwable $e) {}
        json_out(['ok' => true, 'task_id' => $tid] + $r);
    }

    /* 🔁 纠偏H（2026-10-24）：断点续做——paused 任务从失败卡续跑 */
    if ($path === '/api/agent/orchestrate/resume' && $method === 'POST') {
        @ini_set('max_execution_time', '500');
        if (function_exists('set_time_limit')) { @set_time_limit(500); }
        $rid = (int) ($d['id'] ?? 0);
        if ($rid <= 0) { json_out(['ok' => false, 'error' => '缺少任务 ID']); }
        json_out(OrchestrateService::resumeTask($rid, $meName));
    }

    /* 📦 纠偏G（2026-10-24）：交付物下载（JSON；内容=任务摘要+摘要结论+卡统计） */
    if ($path === '/api/agent/orchestrate/deliverable' && $method === 'GET') {
        $did = (int) ($_GET['id'] ?? 0);
        $st = $pdo->prepare('SELECT summary, deliverable_json, result_json FROM agent_tasks WHERE id=?'); $st->execute([$did]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || trim((string) $row['deliverable_json']) === '') { json_out(['ok' => false, 'error' => '该任务无交付物']); }
        $del = json_decode((string) $row['deliverable_json'], true) ?: [];
        $results = json_decode((string) $row['result_json'], true) ?: [];
        $payload = ['task_id' => $did, 'summary' => $row['summary'], 'deliverable' => $del,
            'answers' => array_map(fn($r) => ['seq' => $r['seq'] ?? 0, 'agent' => $r['agent_code'] ?? '', 'ok' => !empty($r['ok']), 'answer' => $r['answer'] ?? '', 'issues' => $r['validation']['issues'] ?? []], $results)];
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="deliverable_task_' . $did . '_' . date('Ymd_His') . '.json"');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    /* 🧾 纠偏J（2026-10-24）：任务资产视图（意图下所有任务+轨迹+交付物） */
    if ($path === '/api/agent/orchestrate/assets' && $method === 'GET') {
        $iid = (int) ($_GET['intent_id'] ?? 0);
        require_once __DIR__ . '/../core/DecisionTraceService.php';
        if ($iid > 0) {
            $st = $pdo->prepare("SELECT id,summary,status,created_at,finished_at,fail_class,retry_count,resumed_count,deliverable_json FROM agent_tasks WHERE intent_id=? ORDER BY id DESC LIMIT 50");
            $st->execute([$iid]);
            $tasks = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $st = $pdo->query("SELECT id,summary,status,created_at,finished_at,fail_class,retry_count,resumed_count,deliverable_json FROM agent_tasks ORDER BY id DESC LIMIT 30");
            $tasks = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($tasks as &$tk) {
            $dl = json_decode((string) $tk['deliverable_json'], true) ?: [];
            $tk['deliverable'] = $dl;
            unset($tk['deliverable_json']);
            $tk['traces'] = DecisionTraceService::timeline('agent_task', (int) $tk['id']);
        }
        json_out(['ok' => true, 'intent_id' => $iid, 'tasks' => $tasks]);
    }

    /* 🧑‍💼 纠偏①（2026-10-23）：责任人指派（agent Owner）——写操作，审计留痕 */
    if ($path === '/api/agent/orchestrate/owner' && $method === 'POST') {
        $code = trim((string) ($d['code'] ?? ''));
        $owner = trim((string) ($d['owner'] ?? ''));
        if ($code === '') { json_out(['ok' => false, 'error' => '缺少 code']); }
        $st = $pdo->prepare('SELECT id,name FROM agent_defs WHERE code=?'); $st->execute([$code]);
        $ag = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ag) { json_out(['ok' => false, 'error' => '员工不存在']); }
        $pdo->prepare('UPDATE agent_defs SET owner=?, updated_at=? WHERE code=?')->execute([$owner, $now, $code]);
        OpLogService::log('update', 'agent_defs', (int) $ag['id'], "责任人指派：{$ag['name']}（{$code}）→ " . ($owner === '' ? '（清空）' : $owner), ['module' => 'agent:owner']);
        json_out(['ok' => true, 'code' => $code, 'owner' => $owner]);
    }

    /* 🧑‍💼 纠偏①：流程 agent 节点人工责任人（#1379：生产角色替换）——写操作，审计留痕 */
    if ($path === '/api/agent/orchestrate/node-owner' && $method === 'POST') {
        $nodeId = (int) ($d['node_id'] ?? 0);
        $owner = trim((string) ($d['human_owner'] ?? ''));
        if ($nodeId <= 0) { json_out(['ok' => false, 'error' => '缺少 node_id']); }
        $st = $pdo->prepare("SELECT id,flow_id,node_name FROM flow_nodes WHERE id=? AND node_type='agent'"); $st->execute([$nodeId]);
        $n = $st->fetch(PDO::FETCH_ASSOC);
        if (!$n) { json_out(['ok' => false, 'error' => 'agent 节点不存在']); }
        $pdo->prepare('UPDATE flow_nodes SET human_owner=? WHERE id=?')->execute([$owner, $nodeId]);
        OpLogService::log('update', 'flow_nodes', $nodeId, "agent节点人工责任人：" . ($n['node_name'] ?: ('#' . $nodeId)) . ' → ' . ($owner === '' ? '（清空）' : $owner), ['module' => 'flow:owner']);
        json_out(['ok' => true, 'node_id' => $nodeId, 'human_owner' => $owner]);
    }

    if ($path === '/api/agent/orchestrate/get' && $method === 'GET') {
        $st = $pdo->prepare('SELECT * FROM agent_tasks WHERE id=?'); $st->execute([(int) ($_GET['id'] ?? 0)]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { json_out(['ok' => false, 'error' => '任务不存在']); }
        $t['cards'] = json_decode((string) $t['cards_json'], true) ?: [];
        $t['results'] = json_decode((string) $t['result_json'], true) ?: [];
        unset($t['cards_json'], $t['result_json']);
        json_out(['ok' => true, 'task' => $t]);
    }

    json_out(['ok' => false, 'error' => '未知编排操作']);
}

/* 🧑‍💼 P0-5 A-④：跨引擎员工列表（只读镜像对侧 agent_defs；engine 白名单 zhiwei） */
if ($path === '/api/agents/remote' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $engine = trim((string) ($_GET['engine'] ?? ''));
    if (!in_array($engine, ['zhiwei'], true)) { json_out(['ok' => false, 'error' => '未知引擎（白名单：zhiwei）']); }
    require_once __DIR__ . '/../core/AgentProfileService.php';
    $list = AgentProfileService::remoteAgentList($engine);
    json_out(['ok' => true, 'engine' => $engine, 'agents' => $list]);
}
