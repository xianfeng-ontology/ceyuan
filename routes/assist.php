<?php
/* ---------------- 助录词条 · 千人千面（老路 2026-08-14 定 · 万物可被定义）
   通用组件：任何表单的文本字段旁 📌 助录按钮 → 读"我的高频输入" → 点选填入 / 自定义添加
   GET  /api/assist?form_code=&field=     → 我的词条（频次降序，高频上浮）
   POST /api/assist {form_code,field,term}→ 自定义添加词条
   POST /api/assist/touch {form_code,field,term} → 记频（保存时自动调用，use_count+1）
   千人千面：词条按 user_key 隔离；跨用户聚合留待智能助手分析（AI 认知） ---------------- */
if (str_starts_with($path, '/api/assist')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $uk = (string) ($me['username'] ?? (string) ($me['id'] ?? '0'));
    $pdo = db();
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    /* 读我的高频词条 */
    if ($path === '/api/assist' && $method === 'GET') {
        $fCode = (string) ($_GET['form_code'] ?? '');
        $field = (string) ($_GET['field'] ?? '');
        if ($fCode === '' || $field === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        $st = $pdo->prepare('SELECT term, use_count, is_custom, last_used_at FROM assist_entries WHERE user_key=? AND form_code=? AND field_name=? ORDER BY use_count DESC, last_used_at DESC LIMIT 30');
        $st->execute([$uk, $fCode, $field]);
        json_out(['ok' => true, 'entries' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }

    /* 自定义添加词条（用户手动记的，is_custom=1） */
    if ($path === '/api/assist' && $method === 'POST') {
        $fCode = trim((string) ($body['form_code'] ?? ''));
        $field = trim((string) ($body['field'] ?? ''));
        $term = trim((string) ($body['term'] ?? ''));
        if ($fCode === '' || $field === '' || $term === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        if (mb_strlen($term) > 100) { json_out(['ok' => false, 'error' => '词条过长']); }
        $now = date('Y-m-d H:i:s');
        $st = $pdo->prepare('INSERT INTO assist_entries (user_key,form_code,field_name,term,use_count,is_custom,last_used_at,created_at) VALUES (?,?,?,?,1,1,?,?) ON CONFLICT(user_key,form_code,field_name,term) DO UPDATE SET use_count=use_count+1, is_custom=1, last_used_at=excluded.last_used_at');
        $st->execute([$uk, $fCode, $field, $term, $now, $now]);
        json_out(['ok' => true, 'term' => $term]);
    }

    /* 记频（保存数据时自动调用：该字段填的值 → use_count+1，频次高自动上浮） */
    if ($path === '/api/assist/touch' && $method === 'POST') {
        $fCode = trim((string) ($body['form_code'] ?? ''));
        $field = trim((string) ($body['field'] ?? ''));
        $term = trim((string) ($body['term'] ?? ''));
        if ($fCode === '' || $field === '' || $term === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        if (mb_strlen($term) > 100) { json_out(['ok' => false, 'error' => '词条过长']); }
        $now = date('Y-m-d H:i:s');
        $st = $pdo->prepare('INSERT INTO assist_entries (user_key,form_code,field_name,term,use_count,is_custom,last_used_at,created_at) VALUES (?,?,?,?,1,0,?,?) ON CONFLICT(user_key,form_code,field_name,term) DO UPDATE SET use_count=use_count+1, last_used_at=excluded.last_used_at');
        $st->execute([$uk, $fCode, $field, $term, $now, $now]);
        json_out(['ok' => true, 'count' => (int) $pdo->lastInsertId()]);
    }

    /* 🤖 AI 填报建议（填报助手 · 2026-08-18 老路排期大道项）：
       POST /api/assist/ai_suggest {form_code, data:{字段:值}} → 建议草案（未填字段建议值 + 提示） */
    if ($path === '/api/assist/ai_suggest' && $method === 'POST') {
        $fCode = trim((string) ($body['form_code'] ?? ''));
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        if ($fCode === '') { json_out(['ok' => false, 'error' => '缺少 form_code']); }
        require_once __DIR__ . '/../core/FormAssistantService.php';
        $cfgFile = __DIR__ . '/../config/engines.php';
        $ekey = is_file($cfgFile) ? ((require $cfgFile)['secret'] ?? '') : '';
        json_out(FormAssistantService::suggest($pdo, $ekey, $fCode, $data));
    }

    /* 🤖 AI 风险预判（复核/核验/核准前 · 2026-08-18 老路排期大道项）：
       POST /api/assist/risk_assess {form_code, data:{字段:值}} → 三态 verdict: pass|warn|block */
    if ($path === '/api/assist/risk_assess' && $method === 'POST') {
        $fCode = trim((string) ($body['form_code'] ?? ''));
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        if ($fCode === '') { json_out(['ok' => false, 'error' => '缺少 form_code']); }
        require_once __DIR__ . '/../core/FormAssistantService.php';
        $cfgFile = __DIR__ . '/../config/engines.php';
        $ekey = is_file($cfgFile) ? ((require $cfgFile)['secret'] ?? '') : '';
        json_out(FormAssistantService::riskAssess($pdo, $ekey, $fCode, $data));
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
