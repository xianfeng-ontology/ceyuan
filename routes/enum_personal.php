<?php
/* ---------------- 个人枚举 · 千人千面（老路 2026-08-18：员工除申请共享枚举项外，也可定义自己的默认选项——这也是千人千面）
   GET  /api/enum-personal?master_code=&field=  → 我的选项（use_count 降序）
   POST /api/enum-personal {master_code,field,value,label?} → 添加我的选项（立即生效，个人私有）
   POST /api/enum-personal/touch {master_code,field,value} → 记频（选中时自动调用，use_count+1）
   POST /api/enum-personal/remove {id} → 删除我的选项
   与共享枚举申请互补：枚举申请=万人共享审批生效；个人枚举=个人私有立即生效 ---------------- */
if (str_starts_with($path, '/api/enum-personal')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = db();
    $uk = (string) ($me['username'] ?? (string) ($me['id'] ?? '0'));
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    /* 读我的选项（use_count 降序，高频上浮）——GET 无副作用（小八核验 2026-08-18：建表挪写分支，GET 只读兜空） */
    if ($path === '/api/enum-personal' && $method === 'GET') {
        $mc = (string) ($_GET['master_code'] ?? '');
        $field = (string) ($_GET['field'] ?? '');
        if ($mc === '' || $field === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        try {
            $st = $pdo->prepare('SELECT id, value, label, use_count FROM enum_personal WHERE user_key=? AND master_code=? AND field_name=? ORDER BY use_count DESC, id DESC LIMIT 20');
            $st->execute([$uk, $mc, $field]);
            json_out(['ok' => true, 'entries' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        } catch (Throwable $e) { json_out(['ok' => true, 'entries' => []]); }
    }

    /* 建表（幂等）——只在写操作前执行（GET 无副作用铁律） */
    $ensure = function () use ($pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS enum_personal (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_key TEXT NOT NULL,
            master_code TEXT NOT NULL,
            field_name TEXT NOT NULL,
            value TEXT NOT NULL,
            label TEXT NOT NULL DEFAULT '',
            use_count INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT '',
            UNIQUE(user_key, master_code, field_name, value)
        )");
    };

    /* 添加我的选项（立即生效；存在则记频上浮） */
    if ($path === '/api/enum-personal' && $method === 'POST') {
        $ensure();
        $mc = trim((string) ($body['master_code'] ?? ''));
        $field = trim((string) ($body['field'] ?? ''));
        $value = trim((string) ($body['value'] ?? ''));
        $label = trim((string) ($body['label'] ?? $value));
        if ($mc === '' || $field === '' || $value === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        if (mb_strlen($value) > 30) { json_out(['ok' => false, 'error' => '选项过长（≤30字）']); }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO enum_personal (user_key,master_code,field_name,value,label,use_count,created_at) VALUES (?,?,?,?,?,1,?) ON CONFLICT(user_key,master_code,field_name,value) DO UPDATE SET use_count=use_count+1, label=excluded.label')
            ->execute([$uk, $mc, $field, $value, $label, $now]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'tip' => '已加入我的选项']);
    }

    /* 记频（选中/保存时自动调用：该值用一次 +1，高频自动上浮） */
    if ($path === '/api/enum-personal/touch' && $method === 'POST') {
        $ensure();
        $mc = trim((string) ($body['master_code'] ?? ''));
        $field = trim((string) ($body['field'] ?? ''));
        $value = trim((string) ($body['value'] ?? ''));
        if ($mc === '' || $field === '' || $value === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        if (mb_strlen($value) > 30) { json_out(['ok' => false, 'error' => '选项过长（≤30字）']); } /* 小八核验 2026-08-18：touch 补长度校验 */
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO enum_personal (user_key,master_code,field_name,value,label,use_count,created_at) VALUES (?,?,?,?,?,1,?) ON CONFLICT(user_key,master_code,field_name,value) DO UPDATE SET use_count=use_count+1')
            ->execute([$uk, $mc, $field, $value, $value, $now]);
        json_out(['ok' => true]);
    }

    /* 删除我的选项 */
    if ($path === '/api/enum-personal/remove' && $method === 'POST') {
        $ensure();
        $id = (int) ($body['id'] ?? 0);
        $pdo->prepare('DELETE FROM enum_personal WHERE id=? AND user_key=?')->execute([$id, $uk]);
        json_out(['ok' => true]);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
