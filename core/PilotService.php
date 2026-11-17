<?php
/* ═══════════════════════════════════════════════════════════
 * 🤝 PilotService · AI 提效试点（U0–U5 · 组织契约）
 * 2026-10-26 · 基如山位
 * 原则：五问答不全不立项；契约不签不采集；基线没有不算提效；决策按预登记。
 * 铁律：不做公开岗位体检表（只汇总不点名）；不以使用次数当成功；不默认省时间=加活。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class PilotService
{
    /* U0：五问决策单（缺一不立项） */
    public static function create(array $d, string $user): array
    {
        $need = ['title' => '标题', 'why' => '为什么做', 'which_step' => '改了哪一步', 'decision_owner' => '谁有决定权', 'error_owner' => '出错谁接', 'time_split' => '省下的时间怎么分'];
        foreach ($need as $k => $label) {
            if (trim((string) ($d[$k] ?? '')) === '') { return ['ok' => false, 'error' => '五问缺：' . $label . '（答不全不立项）']; }
        }
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO ai_pilots (title,why,which_step,decision_owner,error_owner,time_split,level_target,status,created_by,created_at) VALUES (?,?,?,?,?,?,?, 'proposed', ?, ?)")
            ->execute([trim((string) $d['title']), (string) $d['why'], (string) $d['which_step'], (string) $d['decision_owner'],
                (string) $d['error_owner'], (string) $d['time_split'], (string) ($d['level_target'] ?? 'process'), $user, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'status' => 'proposed'];
    }

    /* U1：使用契约（五项条款 + 双方签字；未签不采集） */
    public static function contract(int $pilotId, array $d, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM ai_pilots WHERE id=?"); $st->execute([$pilotId]);
        if (!$st->fetch()) { return ['ok' => false, 'error' => '试点不存在']; }
        $keys = ['time_share' => '时间归属', 'appraisal_hold' => '考核不变', 'job_guard' => '岗位保障', 'error_rule' => '错误责任', 'data_rule' => '数据边界'];
        foreach ($keys as $k => $label) {
            if (trim((string) ($d[$k] ?? '')) === '') { return ['ok' => false, 'error' => '契约缺：' . $label]; }
        }
        $signed = trim((string) ($d['signed_by_owner'] ?? '')) !== '' && trim((string) ($d['signed_by_hr'] ?? '')) !== '';
        $pdo->prepare("INSERT INTO ai_pilot_contracts (pilot_id,time_share,appraisal_hold,job_guard,error_rule,data_rule,signed_by_owner,signed_by_hr,signed_at)
            VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT(pilot_id) DO UPDATE SET time_share=excluded.time_share,appraisal_hold=excluded.appraisal_hold,job_guard=excluded.job_guard,error_rule=excluded.error_rule,data_rule=excluded.data_rule,signed_by_owner=excluded.signed_by_owner,signed_by_hr=excluded.signed_by_hr,signed_at=excluded.signed_at")
            ->execute([$pilotId, $d['time_share'], $d['appraisal_hold'], $d['job_guard'], $d['error_rule'], $d['data_rule'],
                (string) ($d['signed_by_owner'] ?? ''), (string) ($d['signed_by_hr'] ?? ''), $signed ? date('Y-m-d H:i:s') : '']);
        if ($signed) { $pdo->prepare("UPDATE ai_pilots SET status='contracted' WHERE id=?")->execute([$pilotId]); }
        return ['ok' => true, 'signed' => $signed, 'status' => $signed ? 'contracted' : 'proposed'];
    }

    /* U3：匿名基线（只汇总任务级耗时/质量，不点名；submitted_by 仅用于员工自查/删除） */
    public static function baseline(int $pilotId, array $d, string $user = ''): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT status FROM ai_pilots WHERE id=?"); $st->execute([$pilotId]);
        $s = $st->fetchColumn();
        if ($s === false) { return ['ok' => false, 'error' => '试点不存在']; }
        $c = $pdo->prepare("SELECT signed_at FROM ai_pilot_contracts WHERE pilot_id=?"); $c->execute([$pilotId]);
        if ((string) $c->fetchColumn() === '') { return ['ok' => false, 'error' => '契约未签，不采集基线']; }
        $pdo->prepare("INSERT INTO ai_pilot_baselines (pilot_id,task,minutes_before,omissions_before,review_min_before,rework_before,source,at,submitted_by) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$pilotId, (string) ($d['task'] ?? ''), (float) ($d['minutes_before'] ?? 0), (float) ($d['omissions_before'] ?? 0),
                (float) ($d['review_min_before'] ?? 0), (float) ($d['rework_before'] ?? 0), (string) ($d['source'] ?? '匿名汇总'), date('Y-m-d H:i:s'), $user]);
        $pdo->prepare("UPDATE ai_pilots SET status='baselined' WHERE id=? AND status IN ('contracted','proposed')")->execute([$pilotId]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    /** X1：员工自查（只返回自己提交的基线；汇总仍匿名展示） */
    public static function mine(string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT b.*, p.title pilot_title FROM ai_pilot_baselines b LEFT JOIN ai_pilots p ON p.id=b.pilot_id WHERE b.submitted_by=? ORDER BY b.id DESC LIMIT 50");
        $st->execute([$user]);
        return ['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC), 'note' => '仅你可见；删除后汇总不再计入'];
    }

    /** X1：员工删除自己的基线（只能删自己的） */
    public static function deleteBaseline(int $id, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT submitted_by FROM ai_pilot_baselines WHERE id=?"); $st->execute([$id]);
        $owner = $st->fetchColumn();
        if ($owner === false) { return ['ok' => false, 'error' => '记录不存在']; }
        if ((string) $owner !== $user) { return ['ok' => false, 'error' => '只能删除自己的记录']; }
        $pdo->prepare("DELETE FROM ai_pilot_baselines WHERE id=?")->execute([$id]);
        return ['ok' => true, 'deleted' => $id];
    }

    /** X2：首次成功（10 分钟内；记录任务/耗时/结果/证据） */
    public static function firstWin(int $pilotId, array $d, string $user): array
    {
        $minutes = (float) ($d['minutes'] ?? 0);
        $task = trim((string) ($d['task'] ?? ''));
        $result = trim((string) ($d['result'] ?? ''));
        if ($task === '' || $result === '') { return ['ok' => false, 'error' => 'task 与 result 必填']; }
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO ai_first_wins (pilot_id,user_name,task,minutes,result,evidence,at) VALUES (?,?,?,?,?,?,?)")
            ->execute([$pilotId, $user, $task, $minutes, $result, (string) ($d['evidence'] ?? ''), date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'within_10min' => $minutes > 0 && $minutes <= 10];
    }

    public static function firstWins(int $pilotId): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM ai_first_wins WHERE pilot_id=? ORDER BY id DESC LIMIT 50"); $st->execute([$pilotId]);
        return ['ok' => true, 'wins' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** X3：新能力案例卡（业务层：以前做不到→现在怎么做→用户得到什么→证据） */
    public static function caseCard(int $pilotId, array $d, string $user): array
    {
        foreach (['before_impossible' => '以前做不到什么', 'now_how' => '现在怎么做', 'user_value' => '用户得到什么', 'evidence' => '证据'] as $k => $label) {
            if (trim((string) ($d[$k] ?? '')) === '') { return ['ok' => false, 'error' => '案例卡缺：' . $label]; }
        }
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO ai_capability_cases (pilot_id,before_impossible,now_how,user_value,evidence,status,created_by,created_at) VALUES (?,?,?,?,?, 'draft', ?, ?)")
            ->execute([$pilotId, (string) $d['before_impossible'], (string) $d['now_how'], (string) $d['user_value'], (string) $d['evidence'], $user, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    public static function cases(int $pilotId): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM ai_capability_cases WHERE pilot_id=? ORDER BY id DESC LIMIT 50"); $st->execute([$pilotId]);
        return ['ok' => true, 'cases' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** X4：契约兑现检查（时间/质量/学习 计划 vs 实际；实际≥计划80% 才通过） */
    public static function contractCheck(int $pilotId, array $d, string $user): array
    {
        $pdo = Database::pdo();
        $c = $pdo->prepare("SELECT signed_at FROM ai_pilot_contracts WHERE pilot_id=?"); $c->execute([$pilotId]);
        if ((string) $c->fetchColumn() === '') { return ['ok' => false, 'error' => '契约未签，无需兑现检查']; }
        $pairs = [['time', '时间'], ['quality', '质量'], ['learning', '学习']];
        $rows = []; $pass = true;
        foreach ($pairs as [$k, $label]) {
            $p = (float) ($d[$k . '_planned'] ?? 0);
            $a = (float) ($d[$k . '_actual'] ?? 0);
            if ($p <= 0) { return ['ok' => false, 'error' => $label . '计划比例必填(>0)']; }
            if ($a < $p * 0.8) { $pass = false; }
            $rows[$k . '_planned'] = $p; $rows[$k . '_actual'] = $a;
        }
        $verdict = $pass ? 'pass' : 'fail';
        $pdo->prepare("INSERT INTO ai_contract_checks (pilot_id,time_planned,time_actual,quality_planned,quality_actual,learning_planned,learning_actual,verdict,checked_by,at) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$pilotId, $rows['time_planned'], $rows['time_actual'], $rows['quality_planned'], $rows['quality_actual'], $rows['learning_planned'], $rows['learning_actual'], $verdict, $user, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'verdict' => $verdict, 'detail' => $rows];
    }

    public static function latestCheck(int $pilotId): ?array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM ai_contract_checks WHERE pilot_id=? ORDER BY id DESC LIMIT 1"); $st->execute([$pilotId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /* U4：三层指标（工具/流程/业务；必须有基线） */
    public static function metric(int $pilotId, array $d): array
    {
        $pdo = Database::pdo();
        $b = $pdo->prepare("SELECT COUNT(*) FROM ai_pilot_baselines WHERE pilot_id=?"); $b->execute([$pilotId]);
        if ((int) $b->fetchColumn() === 0) { return ['ok' => false, 'error' => '先录基线，再录指标（没有基线不算提效）']; }
        $stage = (string) ($d['stage'] ?? 'process');
        if (!in_array($stage, ['tool', 'process', 'business'], true)) { return ['ok' => false, 'error' => 'stage 须 tool|process|business']; }
        $pdo->prepare("INSERT INTO ai_pilot_metrics (pilot_id,stage,name,before_v,after_v,note,at) VALUES (?,?,?,?,?,?,?)")
            ->execute([$pilotId, $stage, (string) ($d['name'] ?? ''), (float) ($d['before_v'] ?? 0), (float) ($d['after_v'] ?? 0), (string) ($d['note'] ?? ''), date('Y-m-d H:i:s')]);
        $pdo->prepare("UPDATE ai_pilots SET status='running' WHERE id=?")->execute([$pilotId]);
        return ['ok' => true];
    }

    /* U5：决策（扩/调/停；必须有指标） */
    public static function decide(int $pilotId, array $d, string $user): array
    {
        $pdo = Database::pdo();
        $m = $pdo->prepare("SELECT COUNT(*) FROM ai_pilot_metrics WHERE pilot_id=?"); $m->execute([$pilotId]);
        if ((int) $m->fetchColumn() === 0) { return ['ok' => false, 'error' => '无指标不得决策（先跑试点）']; }
        $decision = (string) ($d['decision'] ?? '');
        if (!in_array($decision, ['expand', 'adjust', 'stop'], true)) { return ['ok' => false, 'error' => 'decision 须 expand|adjust|stop']; }
        if ($decision === 'expand') {
            $ck = self::latestCheck($pilotId);
            if (!$ck || $ck['verdict'] !== 'pass') { return ['ok' => false, 'error' => '契约兑现未通过：不得扩容（先做 X4 兑现检查且 pass）']; }
        }
        if (trim((string) ($d['reason'] ?? '')) === '') { return ['ok' => false, 'error' => 'reason 必填（按预登记指标说明）']; }
        $pdo->prepare("INSERT INTO ai_pilot_decisions (pilot_id,decision,reason,decided_by,at) VALUES (?,?,?,?,?)
            ON CONFLICT(pilot_id) DO UPDATE SET decision=excluded.decision,reason=excluded.reason,decided_by=excluded.decided_by,at=excluded.at")
            ->execute([$pilotId, $decision, (string) $d['reason'], $user, date('Y-m-d H:i:s')]);
        $pdo->prepare("UPDATE ai_pilots SET status='decided' WHERE id=?")->execute([$pilotId]);
        return ['ok' => true, 'decision' => $decision];
    }

    public static function listPilots(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT p.*, c.signed_at, d.decision, d.reason,
            (SELECT COUNT(*) FROM ai_pilot_baselines b WHERE b.pilot_id=p.id) baselines,
            (SELECT COUNT(*) FROM ai_pilot_metrics m WHERE m.pilot_id=p.id) metrics
            FROM ai_pilots p LEFT JOIN ai_pilot_contracts c ON c.pilot_id=p.id LEFT JOIN ai_pilot_decisions d ON d.pilot_id=p.id
            ORDER BY p.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'pilots' => $rows];
    }

    public static function detail(int $id): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM ai_pilots WHERE id=?"); $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) { return ['ok' => false, 'error' => '不存在']; }
        $c = $pdo->prepare("SELECT * FROM ai_pilot_contracts WHERE pilot_id=?"); $c->execute([$id]);
        $b = $pdo->prepare("SELECT * FROM ai_pilot_baselines WHERE pilot_id=?"); $b->execute([$id]);
        $m = $pdo->prepare("SELECT * FROM ai_pilot_metrics WHERE pilot_id=?"); $m->execute([$id]);
        return ['ok' => true, 'pilot' => $p, 'contract' => $c->fetch(PDO::FETCH_ASSOC) ?: null,
            'baselines' => $b->fetchAll(PDO::FETCH_ASSOC), 'metrics' => $m->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** U5 汇总：三层覆盖 + 预登记对照 */
    public static function summary(): array
    {
        $pdo = Database::pdo();
        return ['ok' => true,
            'pilots' => (int) $pdo->query("SELECT COUNT(*) FROM ai_pilots")->fetchColumn(),
            'contracted' => (int) $pdo->query("SELECT COUNT(*) FROM ai_pilot_contracts WHERE signed_at<>''")->fetchColumn(),
            'baselined' => (int) $pdo->query("SELECT COUNT(DISTINCT pilot_id) FROM ai_pilot_baselines")->fetchColumn(),
            'running' => (int) $pdo->query("SELECT COUNT(DISTINCT pilot_id) FROM ai_pilot_metrics")->fetchColumn(),
            'decided' => (int) $pdo->query("SELECT COUNT(*) FROM ai_pilot_decisions")->fetchColumn(),
            'first_wins' => (int) $pdo->query("SELECT COUNT(*) FROM ai_first_wins")->fetchColumn(),
            'first_win_10min' => (int) $pdo->query("SELECT COUNT(*) FROM ai_first_wins WHERE minutes>0 AND minutes<=10")->fetchColumn(),
            'case_cards' => (int) $pdo->query("SELECT COUNT(*) FROM ai_capability_cases")->fetchColumn(),
            'checks_pass' => (int) $pdo->query("SELECT COUNT(*) FROM ai_contract_checks WHERE verdict='pass'")->fetchColumn(),
            'definition' => '五问立项→契约签字→基线→三层指标→首胜/案例卡→兑现检查→决策（每步有硬门槛）'];
    }
}
