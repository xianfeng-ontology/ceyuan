<?php
/* ---------------- AI 统一网关（智味/策元经此走模型池智能路由） ---------------- */
function ai_gateway_key(): string
{
    $k = getenv('XF_AI_GATEWAY_KEY');
    if ($k === false || $k === '') {
        $cfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
        $k = $cfg['secret'] ?? 'xianfeng-engine';
    }
    return (string) $k;
}
if (str_starts_with($path, '/api/ai-gateway/')) {
    // 共享 Key 鉴权（智味/策元 config 里配置同一 Key）
    $hdrs = getallheaders();
    $auth = (string) ($hdrs['Authorization'] ?? '');
    $given = (string) ($hdrs['X-AI-Key'] ?? $hdrs['X-Ai-Key'] ?? ($_SERVER['HTTP_X_AI_KEY'] ?? str_replace('Bearer ', '', $auth)));
    if (!hash_equals(ai_gateway_key(), $given)) {
        json_out(['ok' => false, 'error' => ['message' => 'AI Gateway 鉴权失败', 'type' => 'auth_error']]);
    }
    $sub = substr($path, strlen('/api/ai-gateway/v1'));
    $body = file_get_contents('php://input');
    if ($sub === '/chat/completions' && $method === 'POST') {
        @ini_set('max_execution_time', '200');
        $j = json_decode($body, true);
        $messages = $j['messages'] ?? [];
        $last = $messages[count($messages) - 1] ?? [];
        $content = $last['content'] ?? '';
        // 判断是否带图（content 为数组含 image_url）→ 视觉路由
        $hasImage = is_array($content) && array_filter($content, fn ($p) => isset($p['image_url']));
        $text = is_array($content) ? implode('\n', array_map(fn ($p) => $p['text'] ?? '', $content)) : (string) $content;
        $mtype = $hasImage ? 'vision' : 'llm';
        $model = ModelRouter::route($mtype, $text, mb_strlen($text));
        if (!$model) { json_out(['ok' => false, 'error' => ['message' => '模型池无可用 ' . $mtype . ' 模型', 'type' => 'no_model']]); }
        // 图片消息：保留 image_url 原样透传给视觉模型（modelscope Qwen3-VL 支持 base64 data URL；不再降级为文本）
        // 2026-08-18 修复：原降级「（图片消息）」导致照片提取失效——VL 模型实测可识别 base64 图
        // 故障降级：模型无响应 → 依次尝试同类型已启用模型（按延迟升序），最多 5 个
        $cands = array_values(array_filter(ModelRouter::pool($mtype), fn ($mm) => (int) ($mm['enabled'] ?? 0) === 1 && $mm['status'] === 'passed'));
        usort($cands, fn ($a, $b) => ((int) $a['latency_ms']) <=> ((int) $b['latency_ms']));
        $answer = null; $used = null;
        foreach (array_slice($cands, 0, 10) as $cand) {
            $answer = ModelRouter::ask($cand, $messages, ['max_tokens' => (int) ($j['max_tokens'] ?? 4096)]);
            if ($answer !== null) { $used = $cand; break; }
        }
        if ($answer === null) { json_out(['ok' => false, 'error' => ['message' => '模型池全部无响应', 'type' => 'no_answer']]); }
        json_out([
            'id' => 'chatcmpl-pool-' . ($used['id'] ?? 0), 'object' => 'chat.completion', 'created' => time(),
            'model' => ($used['model'] ?? '') ?: 'pool',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $answer], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            'meta' => ['routed' => ($used['name'] ?? ''), 'tier' => ($used['tier'] ?? ''), 'primary' => $model['name']],
        ]);
    }
    if ($sub === '/embeddings' && $method === 'POST') {
        $j = json_decode($body, true);
        $input = is_array($j['input'] ?? null) ? implode('\n', $j['input']) : (string) ($j['input'] ?? '');
        $model = ModelRouter::route('embedding', '', 0);
        if (!$model) { json_out(['ok' => false, 'error' => ['message' => '模型池无可用 embedding 模型', 'type' => 'no_model']]); }
        $vec = ModelRouter::embed($model, $input);
        if ($vec === null) { json_out(['ok' => false, 'error' => ['message' => '向量化失败', 'type' => 'no_answer']]); }
        json_out(['object' => 'list', 'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => $vec]], 'model' => $model['model']]);
    }
    if ($sub === '/models' && $method === 'GET') {
        $list = array_values(array_filter(ModelRouter::pool('llm'), fn ($m) => (int) ($m['enabled'] ?? 0) === 1));
        json_out(['object' => 'list', 'data' => array_map(fn ($m) => ['id' => $m['model'], 'object' => 'model', 'owned_by' => 'model-pool'], $list)]);
    }
    json_out(['ok' => false, 'error' => ['message' => 'not found: ' . $sub]]);
}

/* ---------------- chat2api 会话管理（已弃用 2026-08-18 · 官方 API 已切通；09-01 物理删除） ---------------- */
if ($path === '/api/chat2api') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => false, 'error' => ['message' => 'chat2api 已弃用（2026-08-18），请使用官方 API 通道；本接口将于 09-01 物理删除']]);
}
function c2a_writeStateFile(int $id, string $name, int $port, string $token, string $cookies): void
{
    // 生成 Node 引擎可读的会话文件 ds-state-{id}.json（Playwright storageState 格式）
    $ck = [];
    foreach (array_filter(array_map('trim', explode(';', $cookies))) as $pair) {
        if (!str_contains($pair, '=')) { continue; }
        [$k, $v] = explode('=', $pair, 2);
        $ck[] = ['name' => trim($k), 'value' => trim($v), 'domain' => '.deepseek.com', 'path' => '/', 'expires' => -1, 'httpOnly' => false, 'secure' => false];
    }
    $state = ['cookies' => $ck, 'origins' => [['origin' => 'https://chat.deepseek.com', 'localStorage' => [
        ['name' => 'userToken', 'value' => json_encode(['value' => $token, 'exp' => time() * 1000 + 30 * 86400 * 1000], JSON_UNESCAPED_SLASHES)],
    ]]]];
    $dir = __DIR__ . '/../../scripts';
    file_put_contents($dir . '/ds-state-' . $id . '.json', json_encode($state, JSON_UNESCAPED_SLASHES));
    // 同时更新默认 ds-state.json（供默认引擎使用）
    if ($port === 0 || $port === 8791) {
        file_put_contents($dir . '/ds-state.json', json_encode($state, JSON_UNESCAPED_SLASHES));
    }
}
if ($path === '/api/chat2api' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $st = Database::pdo()->query('SELECT * FROM chat2api_sessions ORDER BY id');
    json_out(['ok' => true, 'sessions' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}
if ($path === '/api/chat2api' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    if ($action === 'add' || $action === 'update') {
        $name = trim((string) ($d['name'] ?? ''));
        $token = trim((string) ($d['token'] ?? ''));
        $cookies = (string) ($d['cookies'] ?? '');
        $port = (int) ($d['port'] ?? 0);
        if ($name === '' || $token === '') { json_out(['ok' => false, 'error' => '账号名称与 Token 必填']); }
        if ($action === 'add') {
            $pdo->prepare('INSERT INTO chat2api_sessions (name,port,token,cookies,status,note,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$name, $port, $token, $cookies, 'untested', $d['note'] ?? '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE chat2api_sessions SET name=?,port=?,token=?,cookies=?,note=?,updated_at=? WHERE id=?')
                ->execute([$name, $port, $token, $cookies, $d['note'] ?? '', date('Y-m-d H:i:s'), $id]);
        }
        c2a_writeStateFile($id, $name, $port, $token, $cookies);
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle') {
        $st = $pdo->prepare('SELECT * FROM chat2api_sessions WHERE id=?'); $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) { json_out(['ok' => false, 'error' => '不存在']); }
        $want = (int) ($s['enabled'] ?? 0) === 0 ? 1 : 0;
        $pdo->prepare('UPDATE chat2api_sessions SET enabled=?,updated_at=? WHERE id=?')->execute([$want, date('Y-m-d H:i:s'), $id]);
        json_out(['ok' => true, 'enabled' => $want]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM chat2api_sessions WHERE id=?')->execute([$id]);
        @unlink(__DIR__ . '/../../scripts/ds-state-' . $id . '.json');
        json_out(['ok' => true]);
    }
    if ($action === 'test') {
        $st = $pdo->prepare('SELECT * FROM chat2api_sessions WHERE id=?'); $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) { json_out(['ok' => false, 'error' => '不存在']); }
        // 用 create_pow_challenge 探测：能拿 challenge = 会话有效，Missing Token = 无效
        $ch = curl_init('https://chat.deepseek.com/api/v0/chat/create_pow_challenge');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $s['token']],
            CURLOPT_POSTFIELDS => json_encode(['target_path' => '/api/v0/chat/completion']),
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode((string) $resp, true);
        $ok = isset($j['data']['biz_data']['challenge']['challenge']) || (isset($j['code']) && (int) $j['code'] === 0);
        $detail = $ok ? '会话有效' : ('会话无效: ' . ($j['msg'] ?? $j['message'] ?? 'HTTP ' . $code));
        $pdo->prepare('UPDATE chat2api_sessions SET status=?,updated_at=? WHERE id=?')
            ->execute([$ok ? 'passed' : 'failed', date('Y-m-d H:i:s'), $id]);
        json_out(['ok' => $ok, 'status' => $ok ? 'passed' : 'failed', 'detail' => $ok ? '会话有效' : '会话无效（HTTP ' . $code . '）']);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}






