<?php
/* ---------------- 枚举申请 · 通用共享（老路 2026-08-14 定：枚举是通用选项，管理员确认后生效）
   POST /api/enum-proposal            {master_code,field,proposal,reason} → 提交申请（pending）
   GET  /api/enum-proposal?status=    → 申请列表（默认待审；管理员看全部）
   POST /api/enum-proposal/approve    {id} → 管理员批准：并入 master_field_defs.enum_options + status=approved
   POST /api/enum-proposal/reject     {id,reason} → 管理员驳回
   与助录词条互补：助录=个人私有立即生效（千人千面）；枚举申请=通用共享审批生效（万人共享） ---------------- */
if (str_starts_with($path, '/api/enum-proposal')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = db();
    $uk = (string) ($me['username'] ?? (string) ($me['id'] ?? '0'));
    $myRoles = (array) ($me['roles'] ?? []);
    $IS_ADMIN = in_array('admin', $myRoles, true);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    /* 提交申请（枚举四项：值/名/说明/排序——人和 AI 都理解） */
    if ($path === '/api/enum-proposal' && $method === 'POST') {
        $mc = trim((string) ($body['master_code'] ?? ''));
        $field = trim((string) ($body['field'] ?? ''));
        $proposal = trim((string) ($body['proposal'] ?? ''));   /* 名称（label） */
        $value = trim((string) ($body['value'] ?? $proposal));  /* 值（默认=名称） */
        $desc = trim((string) ($body['desc'] ?? ''));           /* 说明 */
        $sort = (int) ($body['sort'] ?? 0);                     /* 排序号（0=自动排末尾） */
        if ($mc === '' || $field === '' || $proposal === '') { json_out(['ok' => false, 'error' => '参数缺失']); }
        if (mb_strlen($proposal) > 30 || mb_strlen($value) > 30) { json_out(['ok' => false, 'error' => '枚举项过长（≤30字）']); }
        if (mb_strlen($desc) > 100) { json_out(['ok' => false, 'error' => '说明过长（≤100字）']); }
        /* 查字段当前枚举，去重（按 value 与 label 双查） */
        $st = $pdo->prepare('SELECT enum_options FROM master_field_defs WHERE master_code=? AND field_name=?');
        $st->execute([$mc, $field]);
        $opts = json_decode((string) $st->fetchColumn(), true) ?: [];
        foreach ($opts as $o) {
            $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
            $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
            if ($ov === $value || $ol === $proposal) { json_out(['ok' => false, 'error' => '枚举项已存在：' . ($ol !== '' ? $ol : $ov)]); }
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO enum_proposals (master_code,field_name,proposal,value,opt_desc,opt_sort,reason,status,proposer,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$mc, $field, $proposal, $value, $desc, $sort, trim((string) ($body['reason'] ?? '')), 'pending', $uk, $now]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'tip' => '已提交，等待管理员确认后生效']);
    }

    /* 申请列表 */
    if ($path === '/api/enum-proposal' && $method === 'GET') {
        $status = (string) ($_GET['status'] ?? 'pending');
        if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) { $status = 'pending'; }
        $sql = 'SELECT * FROM enum_proposals';
        $args = [];
        if ($status !== 'all') { $sql .= ' WHERE status=?'; $args[] = $status; }
        $sql .= ' ORDER BY id DESC LIMIT 100';
        $st = $pdo->prepare($sql); $st->execute($args);
        json_out(['ok' => true, 'proposals' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }

    /* 管理员审批通过：并入枚举 */
    if ($path === '/api/enum-proposal/approve' && $method === 'POST') {
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅管理员可审批']); }
        $id = (int) ($body['id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM enum_proposals WHERE id=?'); $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) { json_out(['ok' => false, 'error' => '申请不存在']); }
        if ($p['status'] !== 'pending') { json_out(['ok' => false, 'error' => '该申请已处理']); }
        /* 并入字段枚举（结构化四项：值/名/说明/排序） */
        $st = $pdo->prepare('SELECT enum_options FROM master_field_defs WHERE master_code=? AND field_name=?');
        $st->execute([$p['master_code'], $p['field_name']]);
        $opts = json_decode((string) $st->fetchColumn(), true) ?: [];
        $newVal = (string) ($p['value'] ?? $p['proposal']);
        $exists = false;
        foreach ($opts as $o) {
            if (is_array($o) && (string) ($o['value'] ?? '') === $newVal) { $exists = true; break; }
            if (!is_array($o) && (string) $o === $newVal) { $exists = true; break; }
        }
        if (!$exists) {
            $opt = ['value' => $newVal, 'label' => (string) $p['proposal'], 'desc' => (string) ($p['opt_desc'] ?? ''), 'sort' => (int) ($p['opt_sort'] ?? 0)];
            $sort = (int) $opt['sort'];
            if ($sort > 0) {
                /* 按排序号插入：插入位置后所有 sort≥排序号 的顺延 */
                $inserted = false;
                $out2 = [];
                foreach ($opts as $o) {
                    $os = is_array($o) ? (int) ($o['sort'] ?? 0) : 0;
                    if (!$inserted && $os >= $sort) { $out2[] = $opt; $inserted = true; }
                    $out2[] = $o;
                }
                if (!$inserted) { $out2[] = $opt; }
                $opts = $out2;
            } else {
                $opts[] = $opt; /* 末尾追加 */
            }
            $pdo->prepare('UPDATE master_field_defs SET enum_options=? WHERE master_code=? AND field_name=?')
                ->execute([json_encode($opts, JSON_UNESCAPED_UNICODE), $p['master_code'], $p['field_name']]);
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE enum_proposals SET status=?, reviewed_by=?, reviewed_at=? WHERE id=?')
            ->execute(['approved', $uk, $now, $id]);
        json_out(['ok' => true, 'tip' => '已通过：' . $p['proposal'] . ' 已加入枚举']);
    }

    /* 管理员驳回 */
    if ($path === '/api/enum-proposal/reject' && $method === 'POST') {
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅管理员可审批']); }
        $id = (int) ($body['id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM enum_proposals WHERE id=?'); $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) { json_out(['ok' => false, 'error' => '申请不存在']); }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE enum_proposals SET status=?, reviewed_by=?, reviewed_at=? WHERE id=?')
            ->execute(['rejected', $uk, $now, $id]);
        json_out(['ok' => true, 'tip' => '已驳回']);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
