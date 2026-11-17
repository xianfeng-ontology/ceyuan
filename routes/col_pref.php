<?php
/* ---------------- 列宽偏好 · 跨设备同步（老路 2026-08-18：子表列宽调整并记住是千人千面；跨设备同步是必须的）
   GET  /api/col-pref?form=xxx            → 我的该表单全部列宽偏好 [{sub,col,width}]
   POST /api/col-pref {form,sub,col,width} → 保存/更新我的列宽偏好（upsert）
   按 user_key 隔离（千人千面）；GET 无副作用；全 prepared ---------------- */
if (str_starts_with($path, '/api/col-pref')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = db();
    $uk = (string) ($me['username'] ?? (string) ($me['id'] ?? '0'));
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    /* 建表（幂等）——仅写操作前（GET 无副作用铁律） */
    $ensure = function () use ($pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS col_pref (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_key TEXT NOT NULL,
            form_code TEXT NOT NULL,
            sub_key TEXT NOT NULL,
            col_key TEXT NOT NULL,
            width INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT '',
            UNIQUE(user_key, form_code, sub_key, col_key)
        )");
    };

    /* 读我的该表单全部列宽偏好 */
    if ($path === '/api/col-pref' && $method === 'GET') {
        $form = (string) ($_GET['form'] ?? '');
        if ($form === '') { json_out(['ok' => false, 'error' => '缺少 form']); }
        try {
            $st = $pdo->prepare('SELECT sub_key, col_key, width FROM col_pref WHERE user_key=? AND form_code=? ORDER BY sub_key, col_key');
            $st->execute([$uk, $form]);
            json_out(['ok' => true, 'prefs' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        } catch (Throwable $e) { json_out(['ok' => true, 'prefs' => []]); }
    }

    /* 保存/更新单条列宽偏好 */
    if ($path === '/api/col-pref' && $method === 'POST') {
        $form = trim((string) ($body['form'] ?? ''));
        $sub = trim((string) ($body['sub'] ?? ''));
        $col = trim((string) ($body['col'] ?? ''));
        $width = (int) ($body['width'] ?? 0);
        if ($form === '' || $sub === '' || $col === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        if ($width < 20 || $width > 2000) { json_out(['ok' => false, 'error' => '宽度超出范围（20-2000px）']); }
        $ensure();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO col_pref (user_key,form_code,sub_key,col_key,width,created_at,updated_at) VALUES (?,?,?,?,?,?,?) ON CONFLICT(user_key,form_code,sub_key,col_key) DO UPDATE SET width=excluded.width, updated_at=excluded.updated_at')
            ->execute([$uk, $form, $sub, $col, $width, $now, $now]);
        json_out(['ok' => true]);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
