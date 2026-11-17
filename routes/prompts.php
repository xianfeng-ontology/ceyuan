<?php
/* ---------------- 提示词管理 API（老路 2026-08-18：提示词是系统智能核心资产，不写死代码，可编辑=可学习自增长）
   GET  /api/prompts            → 列表（每 key 当前启用版 + 版本数 + 启用态）
   GET  /api/prompts/history?key= → 某 key 版本历史（回退用）
   POST /api/prompts/save {key,name,scene,content} → 保存新版本（旧版停用历史行保留）
   POST /api/prompts/toggle {id} → 启用指定版本（一键回退）
   POST /api/prompts/disable {key} → 停用整个 key（消费方回退代码默认）
   权限：admin（提示词=系统智能资产，禁普通用户改）
   GET 无副作用铁律照守；全 prepared statement ---------------- */
if (str_starts_with($path, '/api/prompts')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => '无权限（提示词管理仅限管理员）']); }
    require_once __DIR__ . '/../core/PromptService.php';
    $pdo = db();

    /* 列表：已配置（库）+ 未配置入口（defaults 登记但库无记录=代码写死待配置） */
    if ($path === '/api/prompts' && $method === 'GET') {
        $configured = PromptService::listAll($pdo);
        $defaults = PromptService::defaults();
        $cfgKeys = array_flip(array_column($configured, 'pkey'));
        $known = [];
        foreach ($defaults as $key => $d) {
            if (isset($cfgKeys[$key])) { continue; } /* 已配置 → 只在组 1（小八核验缺陷1） */
            $known[] = [
                'pkey' => $key, 'name' => (string) ($d['name'] ?? ''), 'scene' => (string) ($d['scene'] ?? ''),
                'version' => 0, 'enabled' => 0, 'configured' => false, 'default_content' => (string) ($d['content'] ?? ''),
            ];
        }
        json_out(['ok' => true, 'prompts' => $configured, 'known' => $known]);
    }

    /* 未配置入口：一键配置（把代码默认抄入库为 v1 启用） */
    if ($path === '/api/prompts/configure' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $key = trim((string) ($body['key'] ?? ''));
        if ($key === '' || !isset(PromptService::defaults()[$key])) { json_out(['ok' => false, 'error' => '未知的提示词入口']); }
        $d = PromptService::defaults()[$key];
        json_out(PromptService::save($pdo, $key, (string) ($d['name'] ?? ''), (string) ($d['scene'] ?? ''), (string) ($d['content'] ?? ''), (string) ($me['username'] ?? 'admin'), (int) ($d['locked'] ?? 0)));
    }

    /* 历史版本 */
    if ($path === '/api/prompts/history' && $method === 'GET') {
        $key = trim((string) ($_GET['key'] ?? ''));
        if ($key === '') { json_out(['ok' => false, 'error' => '缺少 key']); }
        json_out(['ok' => true, 'history' => PromptService::history($pdo, $key)]);
    }

    /* 保存新版本 */
    if ($path === '/api/prompts/save' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $key = trim((string) ($body['key'] ?? ''));
        $name = trim((string) ($body['name'] ?? ''));
        $scene = trim((string) ($body['scene'] ?? ''));
        $content = (string) ($body['content'] ?? '');
        json_out(PromptService::save($pdo, $key, $name, $scene, $content, (string) ($me['username'] ?? 'admin')));
    }

    /* 启用指定版本（回退） */
    if ($path === '/api/prompts/toggle' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $id = (int) ($body['id'] ?? 0);
        if ($id <= 0) { json_out(['ok' => false, 'error' => '缺少 id']); }
        json_out(PromptService::toggle($pdo, $id));
    }

    /* 停用整个 key → 回退代码默认 */
    if ($path === '/api/prompts/disable' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $key = trim((string) ($body['key'] ?? ''));
        if ($key === '') { json_out(['ok' => false, 'error' => '缺少 key']); }
        json_out(PromptService::disable($pdo, $key));
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
