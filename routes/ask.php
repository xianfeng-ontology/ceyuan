<?php
/* ---------------- 🤖 全局问数 API（AskEngine · 只读） ---------------- */
require_once __DIR__ . '/../core/AskEngine.php';
require_once __DIR__ . '/../core/QueryExecutor.php';
require_once __DIR__ . '/../core/RateGateService.php';
require_once __DIR__ . '/../core/Database.php';

if ($path === '/api/ask' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    /* 🚦 只读限流（2026-12-03）：先在读侧拒，未执行任何 SQL 就返回 429，保护业务库。
       配额走 sys_config（rate:read:ask，默认 30 次/分钟/人）；0 或未配置 = 不限。 */
    if ($gate = RateGateService::guard('ask', $me, RateGateService::limitFor('read', 'ask', 30))) {
        http_response_code(429);
        json_out($gate);
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q === '') { json_out(['ok' => false, 'error' => ['code' => 'EMPTY', 'message' => '请输入问题']]); }
    $r = AskEngine::route($q, $me);
    if ($r === null) {
        /* 🧾 未命中也要留痕（这是"问数能力缺口"，与知识库缺口分开统计） */
        try {
            require_once __DIR__ . '/../core/AnswerTraceService.php';
            AnswerTraceService::record(['question' => $q, 'source' => 'ask', 'row_state' => 'no_match',
                'error' => '未命中问数函数']);
        } catch (Throwable $e) {}
        json_out(['ok' => false, 'code' => 'NO_MATCH', 'message' => '未命中问数函数，交还 AI 助手']);
    }
    /* 🔐 读链路字段脱敏（2026-12-03）：mask=1 的字段按权限遮蔽，无权限者看星号。
       AI 与前端拿到的同一份结果都走这里 —— 避免"表单掩了、问数不掩"的漏口。 */
    if (!empty($r['rows']) && !empty($r['entity'])) {
        require_once __DIR__ . '/../core/FieldMaskService.php';
        $mask = FieldMaskService::projectRows((string) $r['entity'], (array) $r['rows'], $me);
        if (!empty($mask['masked_rows'])) {
            $r['rows'] = $mask['rows'];
            $r['masked'] = true;
            $r['masked_fields'] = $mask['masked_fields'];
            $r['masked_rows'] = $mask['masked_rows'];
            $r['mask_note'] = '部分字段已按权限遮蔽（涉密字段不向无权限者返回原值）';
        }
    }
    /* 🧾 证据链（2026-12-10）：这次回答用了哪些术语(版本)、什么实体、结果状态与摘要 */
    try {
        require_once __DIR__ . '/../core/AnswerTraceService.php';
        $terms = [];
        if (!empty($r['entity'])) {
            $ts = Database::pdo()->prepare("SELECT term_key, version, status FROM term_catalog WHERE entity=? AND status='certified' LIMIT 5");
            $ts->execute([(string) $r['entity']]);
            foreach ($ts->fetchAll(PDO::FETCH_ASSOC) as $t) { $terms[] = ['key' => (string) $t['term_key'], 'version' => (int) $t['version'], 'status' => (string) $t['status']]; }
        }
        $tid = AnswerTraceService::record([
            'question' => $q, 'source' => 'ask', 'terms' => $terms,
            'row_state' => (string) ($r['row_state'] ?? ''),
            'rows' => (array) ($r['rows'] ?? []),
            'latency_ms' => (int) ($r['latency_ms'] ?? 0),
        ]);
        if ($tid > 0) { $r['trace_id'] = $tid; }
    } catch (Throwable $e) { /* 留痕失败不影响回答 */ }
    json_out($r);
}

/* 问数函数列表（前端可展示能力） */
if ($path === '/api/ask/functions' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if ($gate = RateGateService::guard('ask_functions', $me, RateGateService::limitFor('read', 'ask_functions', 60))) {
        http_response_code(429);
        json_out($gate);
    }
    // 简单列表：函数名 + 描述
    $r = new ReflectionClass('AskEngine');
    $m = $r->getMethod('functions');
    $m->setAccessible(true);
    $fns = $m->invoke(null);
    $out = [];
    foreach ($fns as $k => $f) {
        $out[] = ['code' => $k, 'name' => $f['name'], 'desc' => $f['desc']];
    }
    json_out(['ok' => true, 'functions' => $out]);
}
