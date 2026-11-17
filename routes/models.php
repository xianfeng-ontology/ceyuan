<?php
/* ---------------- 模型供应商映射（添加模型弹窗用） ---------------- */
if ($path === '/api/suppliers' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $sup = [
        ['name' => 'Agnes AI 国际', 'base' => 'https://apihub.agnes-ai.com/v1'],
        ['name' => 'Agnes AI 中国', 'base' => 'https://api.agnes-ai.cn/v1'],
        ['name' => 'DeepSeek', 'base' => 'https://api.deepseek.com/v1'],
        ['name' => '百智云', 'base' => 'https://model-square.app.baizhi.cloud/v1'],
        ['name' => '魔搭 ModelScope', 'base' => 'https://api-inference.modelscope.cn/v1'],
        ['name' => 'Ollama（本地）', 'base' => 'http://127.0.0.1:11434/v1'],
        ['name' => 'OpenAI', 'base' => 'https://api.openai.com/v1'],
        ['name' => '智谱', 'base' => 'https://open.bigmodel.cn/api/paas/v4'],
        ['name' => '阿里云百炼', 'base' => 'https://dashscope.aliyuncs.com/compatible-mode/v1'],
        ['name' => '腾讯混元', 'base' => 'https://api.hunyuan.cloud.tencent.com/v1'],
        ['name' => '火山引擎', 'base' => 'https://ark.cn-beijing.volces.com/api/v3'],
        ['name' => '硅基流动', 'base' => 'https://api.siliconflow.cn/v1'],
        ['name' => '月之暗面 Kimi', 'base' => 'https://api.moonshot.cn/v1'],
        ['name' => 'Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai'],
        ['name' => '零一万物', 'base' => 'https://api.lingyiwanwu.com/v1'],
        ['name' => '百度千帆', 'base' => 'https://qianfan.baidubce.com/v2'],
        ['name' => '无问芯穹', 'base' => 'https://api.infini-ai.com/maas/v1'],
        ['name' => '302.AI', 'base' => 'https://api.302.ai/v1'],
        ['name' => '英伟达 NIM', 'base' => 'https://integrate.api.nvidia.com/v1'],
        ['name' => 'Fireworks', 'base' => 'https://api.fireworks.ai/inference/v1'],
        ['name' => 'Azure OpenAI', 'base' => 'https://<资源名>.openai.azure.com/openai/v1'],
        ['name' => '七牛云', 'base' => 'https://api-llm.qiniu.com/v1'],
        ['name' => 'Xinference', 'base' => 'http://127.0.0.1:9997/v1'],
        ['name' => 'GPUStack', 'base' => 'http://127.0.0.1:8089/v1'],
        ['name' => '其他（自定义）', 'base' => ''],
    ];
    json_out(['ok' => true, 'suppliers' => $sup]);
}

/* ---------------- 模型池 API（多模型 · 测试 · 启用 · 路由） ---------------- */
if ($path === '/api/models' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'pool' => ModelRouter::pool()]);
}
if ($path === '/api/models' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($raw['action'] ?? '');
    $id = (int) ($raw['id'] ?? 0);
    if ($action === 'add') { json_out(ModelRouter::add($raw)); }
    if ($action === 'test') { json_out(ModelRouter::test($id)); }
    if ($action === 'toggle') { json_out(ModelRouter::toggle($id)); }
    if ($action === 'delete') { ModelRouter::remove($id); json_out(['ok' => true]); }
    if ($action === 'update') { json_out(ModelRouter::update($id, $raw)); }
    if ($action === 'autoconfig') { json_out(ModelRouter::autoConfig()); }
    if ($action === 'discover') { json_out(ModelRouter::autoDiscover()); }
    if ($action === 'route') {
        $m = ModelRouter::route((string) ($raw['mtype'] ?? 'llm'), (string) ($raw['task'] ?? ''), (int) ($raw['len'] ?? 0));
        json_out(['ok' => $m !== null, 'model' => $m]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* ---------------- 智能体执行引擎（按配置取模型/提示词/经验 → 干活 → 自动沉淀） ---------------- */
if ($path === '/api/agent/run' && $method === 'POST') {
    $me = currentUser();
    if (!$me && !EngineAuth::verify($method, $path, file_get_contents('php://input'), getallheaders())) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]);
    }
    @ini_set('max_execution_time', '200');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = (string) ($d['agent'] ?? '');
    $message = (string) ($d['message'] ?? '');
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM agent_defs WHERE code=? AND enabled=1');
    $st->execute([$code]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) { json_out(['ok' => false, 'error' => '智能体不存在或未启用: ' . $code]); }
    if (trim($message) === '') { json_out(['ok' => false, 'error' => '消息为空']); }

    // 1) 组装消息：系统提示词（智能体人设）
    $messages = [];
    if (!empty($a['prompt'])) { $messages[] = ['role' => 'system', 'content' => $a['prompt']]; }
    $messages[] = ['role' => 'user', 'content' => $message];

    // 2) 经验检索增强（RAG）：智能体学习开关 learn_reference
    if ((int) ($a['learn_reference'] ?? 1) === 1) {
        $ev = ModelRouter::route('embedding', '', 0);
        $qvec = $ev ? ModelRouter::embed($ev, $message) : null;
        if ($qvec) {
            $es = $pdo->prepare('SELECT scene,output,weight FROM agent_experiences WHERE agent_key=? ORDER BY id DESC LIMIT 200');
            $es->execute([$code]);
            $scored = [];
            foreach ($es->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $score = (float) $r['weight'] * 0.5;
                if (mb_strpos($message, $r['scene']) !== false) { $score += 0.5; }
                $scored[] = ['scene' => $r['scene'], 'output' => $r['output'], 'score' => $score];
            }
            usort($scored, fn ($x, $y) => $y['score'] <=> $x['score']);
            $top = array_slice($scored, 0, 3);
            if ($top) {
                $ctx = "\n\n【历史经验参考（来自该智能体过往任务）】\n" . implode("\n", array_map(fn ($e) => '- ' . $e['scene'] . ': ' . $e['output'], $top));
                $messages[0]['content'] .= $ctx;
            }
        }
    }

    // 2.5) 🧑‍💼 P0-4（2026-10-16）：知识库域感知检索——按该员工 knowledge_domain 软加权（域内×1.5），
    //      命中注入「知识库参考」（如实标注命中数，无依据不臆造）；使"同一句话不同员工检索到不同重点的知识"。
    if ((int) ($a['learn_reference'] ?? 1) === 1) {
        try {
            require_once __DIR__ . '/../core/KbService.php';
            $kbDomain = trim((string) ($a['knowledge_domain'] ?? ''));
            $kbHits = KbService::search($message, 2, $kbDomain);
            if ($kbHits) {
                $kbLines = array_map(fn ($d) => '- ' . (string) $d['title'] . '：' . mb_substr(preg_replace('/\s+/', ' ', strip_tags((string) $d['content'])), 0, 120), $kbHits);
                $kbTag = $kbDomain !== '' ? '（按知识域「' . $kbDomain . '」加权）' : '';
                $messages[0]['content'] .= "\n\n【知识库参考" . $kbTag . " · 命中 " . count($kbHits) . " 条】\n" . implode("\n", $kbLines);
            }
        } catch (Throwable $e) { /* 知识库不可用跳过，不影响回答 */ }
    }

    // 3) 选模型（智能体 tier 偏好 → 模型池路由）
    $preferTier = in_array($a['tier'] ?? '', ['lite', 'standard', 'pro'], true) ? $a['tier'] : '';
    $model = ModelRouter::route('llm', $message, mb_strlen($message), $preferTier);
    if (!$model) { json_out(['ok' => false, 'error' => '模型池无可用 LLM']); }

    // 4) 调用模型（降级重试同类型）
    $cands = array_values(array_filter(ModelRouter::pool('llm'), fn ($m) => (int) ($m['enabled'] ?? 0) === 1 && $m['status'] === 'passed'));
    usort($cands, fn ($x, $y) => ($y['last_ok'] ?? '') <=> ($x['last_ok'] ?? '') ?: (((int) $x['latency_ms']) <=> ((int) $y['latency_ms'])));
    $answer = null; $used = null;
    foreach (array_slice($cands, 0, 10) as $cand) {
        $answer = ModelRouter::ask($cand, $messages, ['temperature' => (float) ($a['temperature'] ?? 0.7), 'max_tokens' => (int) ($a['max_tokens'] ?? 4096)]);
        if ($answer !== null) { $used = $cand; break; }
    }
    if ($answer === null) { json_out(['ok' => false, 'error' => '模型池全部无响应']); }

    // 5) 自动沉淀经验（智能体学习开关 learn_enabled）
    // 🔒 P0-2（2026-10-16）：try 包裹——经验沉淀是学习数据，SQLite 写锁冲突时丢弃本次沉淀即可，
    // 绝不能 fatal 炸掉已成功拿到的回答（实测：并发 agent run 互锁，200 响应体变 fatal HTML ⇒ 编排器收到非 JSON）
    $expId = 0;
    if ((int) ($a['learn_enabled'] ?? 1) === 1) {
        try {
            $vec = null;
            $ev = ModelRouter::route('embedding', '', 0);
            if ($ev) { $vec = ModelRouter::embed($ev, $message); }
            $pdo->prepare('INSERT INTO agent_experiences (agent_key,scene,input_summary,output,feedback,weight,tags,embedding,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$code, mb_substr($message, 0, 200), $message, $answer, 'accepted', 1.0, (string) ($a['knowledge_domain'] ?: $a['domain']), $vec ? json_encode($vec) : '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
            $expId = (int) $pdo->lastInsertId();
        } catch (Throwable $e) { $expId = 0; }
    }

    json_out(['ok' => true, 'answer' => $answer, 'agent' => $code, 'name' => $a['name'], 'model' => $used['name'], 'exp_id' => $expId, 'learned' => $expId > 0]);
}
