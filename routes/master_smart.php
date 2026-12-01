<?php
/* ---------------- 主数据智能能力（老路 2026-08-14：能听能扫能拍 · AI 认知） ----------------
   ① POST /api/master/ai     AI 解读：传 record_id + question → 取主数据摘要 → 网关回答
   ② POST /api/master/vision 拍照解析：传 image(dataURL) + form_code → 网关 vision → 返回字段建议 JSON
   鉴权：会话登录 + 网关 Key（X-AI-Key 转发） */
if (str_starts_with($path, '/api/master/')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    /* AI 网关调用可能 30s+：放宽执行上限（既有缺陷，2026-08-14 修复） */
    @ini_set('max_execution_time', '300');
    @set_time_limit(300);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    /* 网关调用封装：转发到 AI 网关（走模型池智能路由） */
    $gatewayAsk = function (array $messages, int $maxTokens = 2048) {
        $gwCfg = require __DIR__ . '/../config/engines.php';
        $base = (string) ($gwCfg['gateway_base'] ?? 'http://127.0.0.1:8080/api/ai-gateway/v1');
        $ch = curl_init($base . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . (string) ($gwCfg['secret'] ?? '')],
            CURLOPT_POSTFIELDS => json_encode(['messages' => $messages, 'max_tokens' => $maxTokens], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode((string) $resp, true);
        if ($code !== 200 || !$j) { return ['ok' => false, 'error' => '网关无响应（HTTP ' . $code . '）']; }
        $content = $j['choices'][0]['message']['content'] ?? '';
        if ($content === '') { return ['ok' => false, 'error' => '模型无输出']; }
        return ['ok' => true, 'content' => $content, 'model' => (string) ($j['model'] ?? '')];
    };

    /* ① AI 解读：主数据认知助手 */
    if ($path === '/api/master/ai' && $method === 'POST') {
        $pdo = db();
        $fCode = (string) ($body['form_code'] ?? '');
        $rid = (int) ($body['record_id'] ?? 0);
        $question = trim((string) ($body['question'] ?? ''));
        if ($fCode === '' || $rid <= 0) { json_out(['ok' => false, 'error' => '参数缺失']); }
        $form = $pdo->prepare('SELECT * FROM form_defs WHERE code=?'); $form->execute([$fCode]);
        $form = $form->fetch(PDO::FETCH_ASSOC);
        if (!$form) { json_out(['ok' => false, 'error' => '表单不存在']); }
        $rec = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=? AND entity=?'); $rec->execute([$rid, $form['entity']]);
        $data = json_decode((string) $rec->fetchColumn(), true) ?: [];
        /* 字段中文标签映射（从 master_field_defs 读） */
        $labelMap = [];
        foreach ($pdo->query("SELECT field_name, field_label FROM master_field_defs WHERE master_code='" . str_replace("'", "''", $fCode) . "'") as $f) {
            $labelMap[$f['field_name']] = $f['field_label'];
        }
        $lines = [];
        foreach ($data as $k => $v) {
            if (is_array($v) || $v === '' || $v === null || str_starts_with($k, '_')) { continue; }
            $lines[] = ($labelMap[$k] ?? $k) . '：' . (string) $v;
        }
        $digest = implode('；', array_slice($lines, 0, 80));
        /* 🖼️ 分类画像注入：从 cat_path（回退 lv1/lv2/lv3）反查分类树 → 路径 + 末级特征字段
           让 AI 像人一样掌握「这条主数据挂在哪个分类、该分类定义了什么特征」 */
        $catPathArr = [];
        $rawPath = (string) ($data['cat_path'] ?? '');
        if ($rawPath !== '' && str_starts_with($rawPath, '[')) {
            $pp = json_decode($rawPath, true);
            if (is_array($pp)) {
                foreach ($pp as $p) { if (is_array($p) && !empty($p['code'])) { $catPathArr[] = ['code' => (string) $p['code'], 'name' => (string) ($p['name'] ?? '')]; } }
            }
        }
        if (!$catPathArr) { /* 旧数据兼容：lv1/lv2/lv3 回退 */
            $ccfg = json_decode((string) ($form['layout'] ?? '[]'), true);
            $ccfg = is_array($ccfg) ? (array) ($ccfg['master']['category'] ?? []) : [];
            foreach (['lv1', 'lv2', 'lv3'] as $lvi) {
                $fk = (string) ($ccfg[$lvi] ?? '');
                $cv = $fk !== '' ? (string) ($data[$fk] ?? '') : '';
                if ($cv !== '') { $catPathArr[] = ['code' => $cv, 'name' => '']; }
            }
        }
        $catPic = '';
        if ($catPathArr) {
            $pathNames = array_map(fn ($p) => $p['name'] !== '' ? $p['name'] : $p['code'], $catPathArr);
            $leaf = end($catPathArr);
            $featLines = [];
            $stF = $pdo->prepare('SELECT field_name, field_code, data_type, description FROM cat_field WHERE category_code=? AND disabled=0 ORDER BY field_group, sort_order');
            $stF->execute([$leaf['code']]);
            foreach ($stF->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $featLines[] = $f['field_name'] . '(' . $f['field_code'] . '·' . $f['data_type'] . ')' . (trim((string) $f['description']) !== '' ? '：' . $f['description'] : '');
            }
            $catPic = '【分类画像】路径：' . implode(' › ', $pathNames)
                . ($featLines ? "\n末级分类「" . end($pathNames) . '」特征字段：' . implode('；', array_slice($featLines, 0, 40)) : '');
        }
        /* 提示词库注入（可编辑=可学习自增长 · 老路 2026-08-18）；无配置回退代码默认 */
        require_once __DIR__ . '/../core/PromptService.php';
        $sys = PromptService::get(db(), 'master_cognition',
            '你是鲜锋大主数据的 AI 认知助手。下面是某条主数据记录的字段摘要（中文标签：值）及其所属分类画像。请结合分类特征回答用户问题，只讲事实、不编造、不确定就说不确定。');
        $r = $gatewayAsk([
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => '【记录摘要】' . $digest . ($catPic !== '' ? "\n\n" . $catPic : '') . "\n\n【用户问题】" . $question],
        ]);
        json_out($r);
    }

    /* ② 拍照解析：图片 → AI 视觉识别 → 字段建议 */
    if ($path === '/api/master/vision' && $method === 'POST') {
        $pdo = db();
        $image = (string) ($body['image'] ?? '');
        $fCode = (string) ($body['form_code'] ?? '');
        $question = (string) ($body['question'] ?? '请识别这张图片中的原料信息');
        if ($image === '') { json_out(['ok' => false, 'error' => '缺少图片']); }
        if (!str_starts_with($image, 'data:image/')) { json_out(['ok' => false, 'error' => '图片格式须为 data URL']); }
        /* 提取字段清单（提示模型按这些字段输出 JSON） */
        $fields = [];
        if ($fCode !== '') {
            $st = $pdo->prepare("SELECT field_label FROM master_field_defs WHERE master_code=? AND fill_type='manual' AND input_type IN ('text','number','select','date','textarea') ORDER BY sort_order LIMIT 30");
            $st->execute([$fCode]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lb) { $fields[] = $lb; }
        }
        require_once __DIR__ . '/../core/PromptService.php';
        $sys = PromptService::get(db(), 'master_vision',
            '你是鲜锋主数据的智能识别助手。根据图片识别原料信息，只输出 JSON 对象，键用字段中文名，值用识别到的内容；识别不到的字段省略。字段候选：' . ($fields ? implode('、', $fields) : '无'));
        $r = $gatewayAsk([
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $question],
                ['type' => 'image_url', 'image_url' => ['url' => $image]],
            ]],
        ]);
        /* 尝试解析 JSON 便于前端回填 */
        if ($r['ok'] && isset($r['content'])) {
            $txt = $r['content'];
            $jsonStr = $txt;
            if (preg_match('/\{.*\}/s', $txt, $m)) { $jsonStr = $m[0]; }
            $parsed = json_decode($jsonStr, true);
            if (is_array($parsed)) { $r['fields'] = $parsed; }
        }
        json_out($r);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
