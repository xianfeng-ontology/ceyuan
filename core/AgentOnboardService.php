<?php
/* ═══════════════════════════════════════════════════════════
 * 🧑‍💼 AgentOnboardService · 部门级 Agent 五件套检查（纠偏L5 · 战略复盘五）
 * 2026-10-24 · 基如山位
 * 上架标准：①部门 dept ②责任人 owner（非"待指派"）③绑定动作（meta_action.impl=agent 且引用本员工）
 *           ④验收指标 accept_metric ⑤试跑留痕（有执行记录：agent_experiences / agent_tasks 结果）
 * 铁律：只读检查；不满足者不许上架（老路书面批准为例外，须留痕）。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class AgentOnboardService
{
    public static function check(): array
    {
        $pdo = Database::pdo();
        $rows = [];
        foreach ($pdo->query("SELECT id, code, name, domain, owner, dept, accept_metric, enabled FROM agent_defs ORDER BY id") as $a) {
            $code = (string) $a['code'];
            $actions = (int) $pdo->query("SELECT COUNT(*) FROM meta_action WHERE impl_type='agent' AND (impl_ref=" . $pdo->quote($code) . " OR impl_ref=" . $pdo->quote($code . '@zhiwei') . ")")->fetchColumn();
            $ran = (int) $pdo->query("SELECT COUNT(*) FROM agent_experiences WHERE agent_key=" . $pdo->quote($code))->fetchColumn();
            if ($ran === 0) {
                /* 也认 agent_tasks 结果里的执行记录 */
                $ran = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE result_json LIKE " . $pdo->quote('%' . $code . '%'))->fetchColumn();
            }
            $items = [
                'dept' => trim((string) $a['dept']) !== '',
                'owner' => trim((string) $a['owner']) !== '' && trim((string) $a['owner']) !== '待指派',
                'action' => $actions > 0,
                'metric' => trim((string) $a['accept_metric']) !== '',
                'ran' => $ran > 0,
            ];
            $score = count(array_filter($items));
            $rows[] = [
                'id' => (int) $a['id'], 'code' => $code, 'name' => $a['name'], 'domain' => $a['domain'],
                'enabled' => (int) $a['enabled'], 'items' => $items, 'score' => $score,
                'pass' => $score === 5, 'actions' => $actions, 'ran' => $ran,
                'owner' => (string) $a['owner'], 'dept' => (string) $a['dept'], 'metric' => (string) $a['accept_metric'],
                'missing' => array_keys(array_filter($items, fn($v) => !$v)),
            ];
        }
        $pass = count(array_filter($rows, fn($r) => $r['pass']));
        $enabled = count(array_filter($rows, fn($r) => $r['enabled'] === 1));
        $enabledPass = count(array_filter($rows, fn($r) => $r['pass'] && $r['enabled'] === 1));
        return ['ok' => true, 'total' => count($rows), 'enabled' => $enabled, 'pass' => $pass,
            'enabled_pass_rate' => $enabled > 0 ? round($enabledPass / $enabled * 100, 1) : 0.0,
            'agents' => $rows, 'standard' => '部门/责任人/绑定动作/验收指标/试跑留痕（五件套）'];
    }

    /** 设置五件套字段（部门/责任人/验收指标）——写操作，审计留痕 */
    public static function setMeta(string $code, array $d, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id,name FROM agent_defs WHERE code=?'); $st->execute([$code]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) { return ['ok' => false, 'error' => '员工不存在']; }
        $dept = array_key_exists('dept', $d) ? trim((string) $d['dept']) : null;
        $owner = array_key_exists('owner', $d) ? trim((string) $d['owner']) : null;
        $metric = array_key_exists('accept_metric', $d) ? trim((string) $d['accept_metric']) : null;
        $sets = []; $vals = [];
        if ($dept !== null) { $sets[] = 'dept=?'; $vals[] = $dept; }
        if ($owner !== null) { $sets[] = 'owner=?'; $vals[] = $owner; }
        if ($metric !== null) { $sets[] = 'accept_metric=?'; $vals[] = $metric; }
        if (!$sets) { return ['ok' => false, 'error' => '无可更新字段']; }
        $vals[] = $code;
        $pdo->prepare('UPDATE agent_defs SET ' . implode(',', $sets) . ' WHERE code=?')->execute($vals);
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('update', 'agent_defs', (int) $a['id'], "五件套更新：{$a['name']}（dept/owner/metric）", ['module' => 'agent:onboard']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'code' => $code];
    }
}
