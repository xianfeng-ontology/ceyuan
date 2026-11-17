<?php
/* ================= 中试反馈中继发送（策元 outbound · YZ02 M2 闭环 · 2026-09-09 码可溯 t5） =================
 * POST /api/pilot-feedback/save
 * 用途：策元执行人录入 F1-F7 → 过收尾 gate 提交（页面 pxFbCommit 本地落台账 + 调本端点）→ 本端点
 *       校验会话 → 从策元镜像库取配方映射（recipe_master.source_system='zhiwei' → source_code=FR-xxx）
 *       → 按智味收端白名单（routes/pilot_feedback.php SEC-7 键集合）服务器端组装载荷
 *       → EngineAuth 双向签名（X-Sig-*，secret 同源）→ POST http://127.0.0.1:8082/api/pilot/feedback
 * 保密延续：本端点只发送生产侧自有执行数据（理论/实际投料/收率/分通道损耗/口感/判定/问题/时间戳），
 *       不读、不转发任何研发成本/营养/原名键（智味收端黑名单键在本端即不组装）。
 * 失败处理：智味 422（签名/引擎/白名单/映射/二期 auto）或网络错误 → 原样回传错误信息（ok:false + error），
 *       页面置批次 relay='error'（回传失败·待重试），载荷不丢可重试；成功 → ok:true + feedback_id（幂等 existing）。
 * 幂等：重复提交同一批次 → 智味收端应用层先查（recipe_id+plan_code+batch_id）返回 existing:true，本端透传。
 * ============================================================================== */

if ($path === '/api/pilot-feedback/save' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => 'NOAUTH']); }
    $body = (string) file_get_contents('php://input');
    $in = json_decode($body, true);
    if (!is_array($in)) { http_response_code(422); json_out(['ok' => false, 'error' => 'payload 须为合法 JSON 对象']); }
    $rid = (int) ($in['rid'] ?? 0);
    $no = (int) ($in['no'] ?? 0);
    $fb = $in['feedback'] ?? null;
    if ($rid <= 0 || $no <= 0) { http_response_code(422); json_out(['ok' => false, 'error' => 'rid（配方 id）/ no（批次号）必填']); }
    if (!is_array($fb)) { http_response_code(422); json_out(['ok' => false, 'error' => '缺 feedback 载荷']); }

    /* ---- 配方映射：仅接受策元中试镜像（智味下发 · source_system=zhiwei） ---- */
    $pdo = Database::pdo();
    $st = $pdo->prepare("SELECT id,code,source_code,name,product_type,config_batch_weight FROM recipe_master WHERE id=? AND deleted_at IS NULL AND source_system='zhiwei'");
    $st->execute([$rid]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) { http_response_code(422); json_out(['ok' => false, 'error' => '配方映射失败：rid=' . $rid . ' 非智味中试镜像（source_system=zhiwei）']); }
    $srcCode = trim((string) ($m['source_code'] ?? ''));
    if ($srcCode === '') { http_response_code(422); json_out(['ok' => false, 'error' => '镜像配方缺 source_code（智味 FR 码）映射']); }

    /* ---- 数值收敛（与智味收端同口径：kg 4 位内部 / 百分比 2 位） ---- */
    $theory = (float) ($fb['header']['theory_total'] ?? ($fb['theory_total'] ?? 1000));
    $actual = (float) ($fb['actual_total'] ?? 0);
    $yield = (float) ($fb['yield_rate'] ?? ($theory > 0 ? round($actual / $theory * 100, 2) : 0));
    $netIn = (float) ($fb['net_in_kg'] ?? $theory);
    $c0 = (float) (($fb['loss']['c0_kg'] ?? 0));
    $evapRate = (float) (($fb['loss']['evap_rate'] ?? 0)); /* 小数 */
    $lossRatePct = $evapRate > 0 ? round($evapRate * 100, 2) : ($theory > 0 ? round(max(0, (1 - $actual / $theory)) * 100, 2) : 0);

    /* ---- feeding 行映射（wFeed 白名单键：material_code/material_name/theoretical_qty/actual_qty/unit/feed_form/deviation） ---- */
    $feedRows = [];
    foreach ((array) ($fb['feeding']['rows'] ?? []) as $f) {
        $row = [
            'material_code' => (string) ($f['material_code'] ?? ''),
            'material_name' => (string) ($f['material_name'] ?? ''),
            'theoretical_qty' => (float) ($f['theory_qty'] ?? 0),
            'actual_qty' => ($f['actual_qty'] === null || $f['actual_qty'] === '') ? null : (float) $f['actual_qty'],
            'unit' => (string) ($f['unit'] ?? 'kg'),
            'feed_form' => in_array((string) ($f['feed_form'] ?? 'net'), ['net', 'gross'], true) ? (string) $f['feed_form'] : 'net',
            'deviation' => $f['deviation_pct'] === null ? 0 : (float) $f['deviation_pct'],
        ];
        if ($row['material_code'] === '') { continue; }
        $feedRows[] = $row;
    }

    /* ---- issues 映射（wIssue 白名单） ---- */
    $issueRows = [];
    foreach ((array) ($fb['issues'] ?? []) as $q) {
        $sev = in_array((string) ($q['severity'] ?? ''), ['info', 'warning', 'critical'], true) ? (string) $q['severity'] : 'warning';
        $issueRows[] = [
            'title' => (string) ($q['title'] ?? ''),
            'severity' => $sev,
            'cause' => (string) ($q['cause'] ?? ''),
            'measure' => (string) ($q['measure'] ?? ''),
        ];
    }

    /* ---- taste_scores 映射（wTaste：dim/score/note） ---- */
    $tasteRows = [];
    foreach ((array) (($fb['taste']['quality'] ?? [])) as $tq) {
        $tasteRows[] = ['dim' => (string) ($tq['dim'] ?? ''), 'score' => (int) ($tq['score'] ?? 0), 'note' => (string) ($tq['note'] ?? '')];
    }

    /* ---- 服务器端白名单组装（只发生产必需键；成本/营养/原名/owner/remark 等一律不组装） ---- */
    $code = (string) $m['code'];
    $name = (string) $m['name'];
    $planCode = sprintf('%s-B%d', $code, $no);
    $opUser = (string) ($fb['submitted_by'] ?? '');
    if ($opUser === '') { $opUser = (string) ($me['display'] ?? $me['username']); }
    $out = [
        'engine' => 'ceyuan',
        'plan_code' => $planCode,
        'batch_no' => $no,
        'recipe_code' => $srcCode,
        'formula_name' => mb_substr((string) ($fb['recipe']['name'] ?? $name), 0, 60),
        'plan_name' => mb_substr($name . ' · 中试执行 ' . $planCode, 0, 100),
        'theory_total' => $theory,
        'actual_total' => $actual,
        'yield_rate' => $yield,
        'loss_rate' => $lossRatePct,
        'loss_detail' => (array) ($fb['loss_detail'] ?? []),
        'feed_form' => 'net',
        'feeding' => $feedRows,
        'taste_scores' => $tasteRows,
        'taste_summary' => (string) (($fb['taste']['summary'] ?? '')),
        'conclusion' => (string) ($fb['conclusion'] ?? ''),
        'conclusion_code' => (string) ($fb['conclusion_code'] ?? ''),
        'issues' => $issueRows,
        'optimization' => (string) (($fb['optimization']['draft'] ?? '')),
        'operator' => mb_substr($opUser, 0, 30),
        'username' => (string) ($me['username'] ?? 'ceyuan-user'),
        'submitted_at' => (string) ($fb['submitted_at'] ?? date('Y-m-d H:i:s')),
        'source' => 'manual',
    ];

    /* ---- 2026-11-11 拆分部署：中试反馈中继统一走 CrossSso 签名通道 ----
       对端 /api/pilot/feedback 仍用既有 EngineAuth 验签，CrossSso 出站同时下发
       X-Sig-*（旧格式）与 X-XF-*（强签名），因此对端零改动即可验收。 */
    $outBody = json_encode($out, JSON_UNESCAPED_UNICODE);
    if ($outBody === false) { http_response_code(422); json_out(['ok' => false, 'error' => '载荷编码失败（含非法 UTF-8/NaN）']); }
    require_once __DIR__ . '/../core/CrossSso.php';
    require_once __DIR__ . '/../core/CrossSsoApi.php';
    if (!defined('ZHIWEI_PILOT_BASE')) { define('ZHIWEI_PILOT_BASE', CrossSso::base('zhiwei')); }
    $r = CrossSsoApi::call('zhiwei', ZHIWEI_PILOT_BASE, '/api/pilot/feedback',
        [], $outBody, 'POST', function_exists('currentUser') ? currentUser() : null, 60);
    if ($r['body'] === '' || ($r['status'] === 0 && !$r['ok'])) {
        http_response_code(422);
        json_out(['ok' => false, 'error' => '智味收端不可达：' . ($r['error'] !== '' ? $r['error'] : '空响应'), 'plan_code' => $planCode]);
    }
    $resp = $r['body'];
    $http = $r['status'];
    $j = $r['json'];
    if (!is_array($j)) {
        http_response_code(422);
        json_out(['ok' => false, 'error' => '智味收端非 JSON 响应（HTTP ' . $http . '）', 'plan_code' => $planCode, 'raw' => mb_substr((string) $resp, 0, 300)]);
    }
    if (!empty($j['ok'])) {
        json_out(['ok' => true, 'msg' => $j['msg'] ?? '中试反馈已回流智味', 'feedback_id' => $j['feedback_id'] ?? 0, 'existing' => !empty($j['existing']), 'plan_code' => $planCode]);
    }
    http_response_code($http >= 400 ? $http : 422);
    json_out(['ok' => false, 'error' => (string) ($j['error'] ?? ('智味收端拒绝（HTTP ' . $http . '）')), 'plan_code' => $planCode]);
}
