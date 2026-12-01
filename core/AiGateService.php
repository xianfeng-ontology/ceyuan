<?php
/**
 * ============================================================================
 * 🚦 T4 · AI 必经位：标准审批链 AI 预审 gate（策元 · 只做「标准审批链」这一条）
 * ============================================================================
 * 定位：把「AI 是可选按钮」改成「AI 是必经关口」——
 *   审批提交前，AI 必须先对单据出一份预审结论（pass|warn|block|unknown），
 *   结论落 ai_gate_log；是否真的拦截由**配置开关**决定（禁写死，B.10.2）。
 *
 * 开关：sys_config.ai_gate_standard_approval
 *   '0'（默认）⇒ 只记录、照常放行（观察期：先看 AI 判得准不准）
 *   '1'         ⇒ verdict=block / unknown ⇒ 拒提交，返回中文可读原因 + 人工代签通道
 *
 * 🚦 T8（2026-12-01）· 开关 0 改采样：sys_config.ai_gate_sample_rate（整数 0~100，默认 10）
 *   · 开关 1 ⇒ **全量调 AI**（采样率不生效，安全优先）
 *   · 开关 0 ⇒ 按采样率随机命中才调 AI；未命中**不调模型**，写
 *     ai_gate_log(verdict='skipped', latency_ms=0, model='') 并放行
 *   · 随机源 random_int()；审计口径：switch_on=0 + verdict='skipped' ⇒ 未调模型
 *   · 命中/未命中都落 1 行（观察能力不丢，只是不再每次都白等 2~5s）
 *
 * 逃生门（绝不静默 pass）：
 *   AI 超时（单次调用 ≤8s 预算）/ 无可用模型 / 返回不可解析 ⇒ verdict=unknown
 *   · 开关 0 ⇒ 放行（但 ai_gate_log 有 unknown 行，不静默）
 *   · 开关 1 ⇒ 拒提交，需管理员代签
 * 代签（human_override）：操作人 admin + override_reason 长度 ≥4 ⇒ 放行，
 *   写 ai_gate_log.decided_by=human_override + override_reason/override_by + operation_log。
 *   理由为空/过短 ⇒ 一律拒；非 admin ⇒ 一律拒。
 *
 * 判据（可复跑）：
 *   ① 开关 0 + 审批提交 ⇒ 提交成功，ai_gate_log 新增 1 行（switch_on=0）
 *   ② 开关 1 + verdict=block ⇒ 提交被拒（ok:false + error_code=AI_GATE_BLOCK + 中文原因），
 *      flow_logs / flow_instances **不新增**该次审批行
 *   ③ 开关 1 + 代签（admin + 理由 ≥4）⇒ 放行，ai_gate_log(decided_by=human_override) 1 行 + operation_log 1 行
 * 证伪：
 *   · 开关 1 时 block 仍被放行 ⇒ 拦截失效
 *   · AI 超时后 ai_gate_log 无 unknown 行 / 开关 1 时仍放行 ⇒ 存在静默 pass
 *   · 非 admin 或空理由也能代签 ⇒ 代签通道被绕过
 * ============================================================================
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ModelRouter.php';
require_once __DIR__ . '/OpLogService.php';

class AiGateService
{
    /** 配置键（sys_config） */
    public const CFG_KEY = 'ai_gate_standard_approval';
    /** T8 采样率配置键（sys_config · 0~100 · 仅开关=0 时生效） */
    public const SAMPLE_KEY = 'ai_gate_sample_rate';
    /** T8 采样率缺省值（配置缺失/非法时用 10%） */
    public const SAMPLE_DEFAULT = 10;
    /** AI 预审总预算（秒）——超预算 ⇒ verdict=unknown，绝不静默 pass */
    public const TIMEOUT_SEC = 8;
    /** 代签理由最短长度 */
    public const MIN_OVERRIDE_LEN = 4;
    /** 标准审批链识别标记（数据侧：flow_defs.name / description） */
    private const STD_MARKERS = ['标准审批链', '业务域标准流程'];

    /** 读开关：'1'/'true'/'on'/'yes' ⇒ true；缺省/其它 ⇒ false（默认关闭）
     *  ⚠️ 不缓存：开关是「热配置」（配置即生效），每次预审都读一次库（一条索引查询，成本可忽略）；
     *     原先的进程内静态缓存会在同一进程内翻转开关后读到旧值（CLI/常驻场景已证伪，2026-12-01 撤除）。 */
    public static function enabled(): bool
    {
        try {
            $st = Database::pdo()->prepare('SELECT config_value FROM sys_config WHERE config_key=?');
            $st->execute([self::CFG_KEY]);
            $v = strtolower(trim((string) ($st->fetchColumn() ?: '')));
            $st->closeCursor();
            return in_array($v, ['1', 'true', 'on', 'yes'], true);
        } catch (Throwable $e) {
            return false;   /* 读不到配置 ⇒ 按默认关闭（不因此拦住业务），但 ai_gate_log 照记 */
        }
    }

    /** T8 读采样率：整数 0~100；缺省/非数字/越界 ⇒ 收敛到 0~100，缺省用 SAMPLE_DEFAULT(10)
     *  读失败 ⇒ 缺省值（绝不因配置读失败而让每次审批都白等 AI） */
    public static function sampleRate(): int
    {
        try {
            $st = Database::pdo()->prepare('SELECT config_value FROM sys_config WHERE config_key=?');
            $st->execute([self::SAMPLE_KEY]);
            $raw = $st->fetchColumn();
            $st->closeCursor();
            /* ⚠️ 勿写 `fetchColumn() ?: ''`：PHP 里字符串 '0' 是 falsy ⇒ 采样率 0 会被误当空值
               而回落到默认 10（T8 边界测试首跑即踩中）⇒ 必须显式区分 false 与 '0'。 */
            $v = trim((string) ($raw === false || $raw === null ? '' : $raw));
            if ($v === '' || !preg_match('/^-?\d+$/', $v)) { return self::SAMPLE_DEFAULT; }
            return max(0, min(100, (int) $v));
        } catch (Throwable $e) {
            return self::SAMPLE_DEFAULT;
        }
    }

    /** T8 采样命中判定：random_int(1,100) ≤ 采样率 ⇒ 命中（可审计：命中与否由调用方写进 ai_gate_log）
     *  ≥100 ⇒ 恒命中（等价全量调）；≤0 ⇒ 恒不命中（全 skipped，但仍留痕）。 */
    public static function sampleHit(int $rate): bool
    {
        if ($rate >= 100) { return true; }
        if ($rate <= 0) { return false; }
        try {
            return random_int(1, 100) <= $rate;
        } catch (Throwable $e) {
            return false;   /* 随机源不可用 ⇒ 不调模型（宁可少采样，也不给审批白加秒级延迟） */
        }
    }

    /** 是否「标准审批链」（软标记：名称/描述含标准审批链语义；其它链一律不插桩不落行） */
    public static function isStandardFlow(int $flowId): bool
    {
        if ($flowId <= 0) { return false; }
        try {
            $st = Database::pdo()->prepare('SELECT name, description FROM flow_defs WHERE id=?');
            $st->execute([$flowId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) { return false; }
            $hay = (string) ($r['name'] ?? '') . ' ' . (string) ($r['description'] ?? '');
            foreach (self::STD_MARKERS as $mk) {
                if (mb_strpos($hay, $mk) !== false) { return true; }
            }
        } catch (Throwable $e) {
            return false;
        }
        return false;
    }

    /** 操作人是否管理员（多角色任一命中；无 roles 时按 role 兜底） */
    public static function isAdminActor(array $actor): bool
    {
        $roles = (array) ($actor['roles'] ?? []);
        if (!$roles) { $roles = [(string) ($actor['role'] ?? '')]; }
        return in_array('admin', array_map('strval', $roles), true);
    }

    /**
     * 审批提交前的关口。
     * @return array{allow:bool, skipped:bool, sampled:bool, verdict:string, reasons:array, log_id:int, mode:string,
     *               overridden:bool, error_code:string, message:string, model:string, latency_ms:int}
     */
    public static function beforeApprove(int $iid, array $instance, array $node, array $actor, string $overrideReason = '', array $opts = []): array
    {
        $flowId = (int) ($instance['flow_id'] ?? 0);
        $base = ['allow' => true, 'skipped' => false, 'sampled' => false, 'verdict' => 'pass', 'reasons' => [], 'log_id' => 0,
            'mode' => 'off', 'overridden' => false, 'error_code' => '', 'message' => '', 'model' => '', 'latency_ms' => 0];
        /* ① 只做标准审批链 —— 其它链（配方/证件/试点等）零介入 */
        if (!self::isStandardFlow($flowId)) {
            return array_merge($base, ['skipped' => true]);
        }
        $on = self::enabled();
        $mode = $on ? 'on' : 'off';

        /* ② T8 前置分流（**必须在调模型之前**）：让「开关 0（只记录）」不再给每次审批白加 2~5s
           · 开关 1 ⇒ 全量调 AI（安全优先，采样率**不生效**）
           · 开关 0 ⇒ 按 ai_gate_sample_rate 随机命中才调；未命中 ⇒ 不调模型，写
             ai_gate_log(verdict='skipped', latency_ms=0, model='') 并放行
           审计口径：ai_gate_log.switch_on=0 + verdict='skipped' ⇒ 未调模型（采样未命中）；
                     其余 verdict(pass|warn|block|unknown) ⇒ 真调用过模型。 */
        if (!$on) {
            $rate = self::sampleRate();
            if (!self::sampleHit($rate)) {
                $logId = self::writeLog($iid, $flowId, $node, 'skipped',
                    ['采样未命中（ai_gate_sample_rate=' . $rate . '%）：未调用模型，直接放行'],
                    '', 0, 'system', '', '', 0);
                return array_merge($base, [
                    'sampled' => true,
                    'verdict' => 'skipped',
                    'reasons' => ['采样未命中（ai_gate_sample_rate=' . $rate . '%）：未调用模型，直接放行'],
                    'log_id' => $logId,
                    'mode' => $mode,
                ]);
            }
        }

        /* ③ AI 预审（预算 8s；异常/超时/不可解析 ⇒ unknown） */
        $rv = self::review($instance, $node, $actor, $opts);
        $verdict = (string) $rv['verdict'];
        $reasons = (array) $rv['reasons'];

        /* ④ 代签资格（admin + 理由 ≥4）—— 仅在需要拦截时才校验 */
        $reason = trim($overrideReason);
        $isAdmin = self::isAdminActor($actor);
        $reasonLen = mb_strlen($reason);
        $needBlock = $on && in_array($verdict, ['block', 'unknown'], true);
        $overrideOk = $needBlock && $isAdmin && $reasonLen >= self::MIN_OVERRIDE_LEN;

        $allow = true;
        $errorCode = '';
        $message = '';
        $decidedBy = 'system';
        $overrideBy = '';
        $overrideReasonSaved = '';

        if (!$needBlock) {
            /* 放行：pass/warn；或开关 off（只记录） */
            $allow = true;
        } elseif ($overrideOk) {
            $allow = true;
            $decidedBy = 'human_override';
            $overrideBy = (string) ($actor['username'] ?? '');
            $overrideReasonSaved = $reason;
        } else {
            /* 拦截：理由/权限不足或未提供 */
            $allow = false;
            $errorCode = $verdict === 'block' ? 'AI_GATE_BLOCK' : 'AI_GATE_UNKNOWN';
            $why = $verdict === 'block'
                ? 'AI 预审未通过（block）'
                : 'AI 预审不可用（超时/异常/返回不可解析，' . self::TIMEOUT_SEC . ' 秒预算）';
            $head = $errorCode === 'AI_GATE_BLOCK'
                ? '【AI 必经关口】AI 预审未通过，本次提交已被拒绝。'
                : '【AI 必经关口】AI 预审不可用（' . implode('、', $reasons) . '），按「不静默通过」规则本次提交不予放行。';
            $body = $verdict === 'block' ? ('原因：' . self::reasonText($reasons) . '。') : '';
            if ($reason === '') {
                $tail = '如确需提交，请由管理员填写「人工代签理由」（不少于 ' . self::MIN_OVERRIDE_LEN . ' 字）后重新提交。';
            } elseif ($reasonLen < self::MIN_OVERRIDE_LEN) {
                $tail = '人工代签理由过短（当前 ' . $reasonLen . ' 字，至少 ' . self::MIN_OVERRIDE_LEN . ' 字），本次不予放行。';
            } else {
                $tail = '人工代签仅限管理员操作（当前操作人：' . (string) ($actor['username'] ?? '?') . '），本次不予放行。';
            }
            $message = $head . $body . $tail;
            /* 说明：$why 已并入 $head，保留变量以便排障日志阅读 */
            unset($why);
        }

        /* ⑤ 落 ai_gate_log（每次预审 1 行；写失败不得阻断业务，但记 error_log） */
        $logId = self::writeLog($iid, $flowId, $node, $verdict, $reasons, (string) $rv['model'], (int) $rv['latency_ms'],
            $decidedBy, $overrideReasonSaved, $overrideBy, $on ? 1 : 0);

        /* ⑥ 代签留痕 operation_log（与审批本身另有一条 flow_approve 留痕，二者可区分） */
        if ($decidedBy === 'human_override') {
            try {
                OpLogService::log('ai_gate_human_override', 'flow_instance', $iid,
                    'AI 预审代签放行：流程实例 #' . $iid . ' 节点「' . (string) ($node['node_name'] ?? '') . '」'
                    . '｜AI 结论=' . $verdict . '｜代签理由=' . $reason,
                    ['module' => 'flow', 'app_code' => 'BL01', 'domain' => '基础域', 'operation_id' => 'ai_gate_override_' . $iid . '_' . $logId]);
            } catch (Throwable $e) { /* 留痕失败不阻断业务 */ }
        }

        if (!$allow && $message === '') { $message = 'AI 预审未通过，本次提交已被拒绝。'; }

        return array_merge($base, [
            'allow' => $allow,
            'verdict' => $verdict,
            'reasons' => $reasons,
            'log_id' => $logId,
            'mode' => $mode,
            'overridden' => $decidedBy === 'human_override',
            'error_code' => $errorCode,
            'message' => $message,
            'model' => (string) $rv['model'],
            'latency_ms' => (int) $rv['latency_ms'],
        ]);
    }

    /* ------------------------------------------------------------------
     * AI 预审：一次审批只看一份单据；失败即 unknown（不猜、不放行）
     * ------------------------------------------------------------------ */
    private static function review(array $instance, array $node, array $actor, array $opts = []): array
    {
        $reasons = [];
        $t0 = microtime(true);
        $modelUsed = '';
        $raw = null;

        $biz = (string) ($instance['orig_biz'] ?? '[]');
        $bizShort = mb_substr($biz, 0, 3000);
        $prompt = "你是策元平台「标准审批链」的 AI 预审关口。审批人正准备提交审批，请对下面这张单据做提交前预审。\n\n"
            . "【流程实例】#" . (int) ($instance['id'] ?? 0) . "　单据号：" . (string) ($instance['biz_code'] ?? '') . "\n"
            . "【当前节点】第 " . (int) ($node['step'] ?? 0) . " 步「" . (string) ($node['node_name'] ?? '') . "」\n"
            . "【审批人】" . (string) ($actor['username'] ?? '') . "\n"
            . "【审批意见】" . mb_substr((string) ($opts['comment'] ?? ''), 0, 500) . "\n"
            . "【单据数据（JSON）】\n" . $bizShort . "\n\n"
            . "预审要点（任一严重问题 ⇒ block；只有轻微瑕疵 ⇒ warn；无问题 ⇒ pass）：\n"
            . "1. 关键字段缺失：供应商、数量、金额、日期、部门、事由等为空或只有占位符（如 测试/xxx/TODO/待填）\n"
            . "2. 数值荒谬：金额 ≤0、数量 ≤0、明显异常量级、单位缺失\n"
            . "3. 逻辑矛盾：数量与金额不匹配、日期早于创建时间、单据号重复或空\n"
            . "4. 合规红线：无审批依据、越权越级、缺少必要依据说明或附件\n\n"
            . "只输出一个 JSON 对象，不要解释、不要代码块：\n"
            . "{\"verdict\":\"pass|warn|block\",\"reasons\":[\"中文原因1\",\"中文原因2\"],\"confidence\":0.0}";

        $messages = [['role' => 'user', 'content' => $prompt]];
        $cands = (array) ($opts['models'] ?? []);
        if (!$cands) {
            try { $cands = ModelRouter::candidates('llm', '', 2); } catch (Throwable $e) { $cands = []; }
        }
        if (!$cands) {
            return ['verdict' => 'unknown', 'reasons' => ['模型池无可用 LLM（未配置或全部禁用）'], 'model' => '', 'latency_ms' => 0];
        }
        /* 硬预算：每次尝试的 curl 超时 = 剩余预算；超出 ⇒ 不再试 ⇒ unknown */
        foreach ($cands as $m) {
            $remain = self::TIMEOUT_SEC - (microtime(true) - $t0);
            if ($remain < 1.0) { break; }
            $mm = $m;
            $mm['timeout'] = max(1, (int) floor($remain));
            try {
                $r = ModelRouter::ask($mm, $messages, ['temperature' => 0.1, 'max_tokens' => 400]);
            } catch (Throwable $e) {
                $r = null;
            }
            if (is_string($r) && trim($r) !== '') {
                $raw = $r;
                $modelUsed = (string) ($m['model'] ?? '');
                break;
            }
        }
        $latency = (int) round((microtime(true) - $t0) * 1000);
        if ($raw === null) {
            return ['verdict' => 'unknown', 'reasons' => ['AI 调用失败/超时（' . self::TIMEOUT_SEC . 's 预算内未拿到回答）'], 'model' => $modelUsed, 'latency_ms' => $latency];
        }
        $parsed = self::parseVerdict($raw);
        if ($parsed === null) {
            return ['verdict' => 'unknown', 'reasons' => ['AI 返回不符合约定 JSON 格式（无法判定结论，按不通过处理）'], 'model' => $modelUsed, 'latency_ms' => $latency];
        }
        return [
            'verdict' => $parsed['verdict'],
            'reasons' => $parsed['reasons'],
            'model' => $modelUsed,
            'latency_ms' => $latency,
        ];
    }

    /** 解析 AI 结论：只接受 {verdict, reasons}；解析不出 ⇒ null（调用方判 unknown） */
    private static function parseVerdict(string $raw): ?array
    {
        $s = trim($raw);
        $s = (string) preg_replace('/^```[a-zA-Z]*\s*/', '', $s);
        $s = (string) preg_replace('/```\s*$/', '', $s);
        $p1 = strpos($s, '{');
        $p2 = strrpos($s, '}');
        if ($p1 === false || $p2 === false || $p2 <= $p1) { return null; }
        $j = json_decode(substr($s, $p1, $p2 - $p1 + 1), true);
        if (!is_array($j)) { return null; }
        $v = strtolower(trim((string) ($j['verdict'] ?? '')));
        if (!in_array($v, ['pass', 'warn', 'block'], true)) { return null; }
        $rs = [];
        foreach ((array) ($j['reasons'] ?? []) as $r) {
            if (is_string($r) && trim($r) !== '') { $rs[] = mb_substr(trim($r), 0, 200); }
            if (count($rs) >= 5) { break; }
        }
        if (!$rs) { $rs = $v === 'pass' ? ['AI 未列出问题'] : ['AI 判定 ' . $v . '，但未给出具体原因']; }
        return ['verdict' => $v, 'reasons' => $rs];
    }

    /** 写 ai_gate_log（prepared；失败不阻断业务，但落 error_log 便于排障）
     *
     *  T9（2026-12-01）· gate_seq：同一 flow_instance_id 的第几次预审（1 起；含 skipped ——
     *  skipped 也是「一次预审尝试」，只是没调模型，故同样占号，保证序号=尝试序）。
     *  **一条语句完成取号+插入**：INSERT ... SELECT COALESCE(MAX(gate_seq),0)+1
     *  ⇒ SQLite 在同一语句内持写锁，MAX 与 INSERT 原子，无「先查后插」竞态、不重号；
     *  跨进程并发只会排队（busy_timeout），也不会重号。
     *  ⚠️ 依赖列存在：shell/mig_ai_gate_seq_20261201.php（回滚见该脚本头注释）。 */
    private static function writeLog(int $iid, int $flowId, array $node, string $verdict, array $reasons,
                                   string $model, int $latencyMs, string $decidedBy,
                                   string $overrideReason, string $overrideBy, int $switchOn): int
    {
        try {
            $st = Database::pdo()->prepare('INSERT INTO ai_gate_log
                (created_at,flow_instance_id,flow_id,node_id,node_name,verdict,reasons_json,model,latency_ms,decided_by,override_reason,override_by,switch_on,gate_seq)
                SELECT ?,?,?,?,?,?,?,?,?,?,?,?,?, COALESCE((SELECT MAX(gate_seq) FROM ai_gate_log WHERE flow_instance_id=?),0)+1');
            $st->execute([
                date('Y-m-d H:i:s'), $iid, $flowId, (int) ($node['id'] ?? 0), (string) ($node['node_name'] ?? ''),
                $verdict, json_encode(array_values($reasons), JSON_UNESCAPED_UNICODE), $model, $latencyMs,
                $decidedBy, $overrideReason, $overrideBy, $switchOn, $iid,
            ]);
            return (int) Database::pdo()->lastInsertId();
        } catch (Throwable $e) {
            error_log('[AiGateService] ai_gate_log 写入失败：' . $e->getMessage());
            return 0;
        }
    }

    /** 原因列表 → 中文可读串（最多 5 条，序号分隔） */
    private static function reasonText(array $reasons): string
    {
        $out = [];
        foreach (array_values($reasons) as $i => $r) {
            $out[] = (count($reasons) > 1 ? ('(' . ($i + 1) . ') ') : '') . (string) $r;
        }
        return $out ? implode('；', $out) : '（AI 未给出具体原因）';
    }
}
