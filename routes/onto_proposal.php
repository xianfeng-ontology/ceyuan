<?php
/* ---------------- 🧬 跨引擎本体提议（2026-08-31 老路：智味是源头，可经 API 提议更正策元分类本体，策元管理员审核生效）
   闭环：智味(业务发现) → POST 提议(EngineAuth 签名) → 策元管理员审核 → 通过则写入 cat_category 生效 → 智味引用即见新树
   自学习自增长：业务侧发现分类缺失/错误 → 提议 → 审核 → 本体自增长 ---------------- */
if ($path === '/api/onto/proposal' && $method === 'POST') {
    $body = (string) file_get_contents('php://input');
    $me = currentUser();
    $okAuth = $me ? true : false;
    if (!$okAuth) {
        try {
            require_once __DIR__ . '/../core/EngineAuth.php';
            $okAuth = EngineAuth::verify('POST', '/api/onto/proposal', $body, getallheaders());
        } catch (Throwable $e) { $okAuth = false; }
    }
    if (!$okAuth) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => '签名验证失败']); }
    $in = json_decode($body, true);
    if (!is_array($in)) { json_out(['ok' => false, 'error' => 'payload 非法']); }
    $ontType = (string) ($in['ont_type'] ?? 'mat');
    /* geo=产地区域本体（GEO·2026-09-07 N4 放行：仅追加，现 11 型行为不变） */
    /* P20 L-12（2026-09-11）：白名单缺 sfs —— 风味本体已由 flv 改名为 sfs(86 节点)，
       智味侧提风味本体提案会被判「未知本体类型」而拒。补齐与 category.php/cat_ref.php 同源白名单。 */
    if (!in_array($ontType, ['mat', 'prc', 'qlt', 'flv', 'sfs', 'sen', 'doc', 'kb', 'rdp', 'equ', 'org', 'geo'], true)) { json_out(['ok' => false, 'error' => '未知本体类型']); }
    $action = (string) ($in['action'] ?? 'add_node');
    if (!in_array($action, ['add_node', 'rename_node'], true)) { json_out(['ok' => false, 'error' => '未知提议动作']); }
    $name = trim((string) ($in['node_name'] ?? ''));
    if ($name === '') { json_out(['ok' => false, 'error' => '分类名称必填']); }
    if (mb_strlen($name) < 2) { json_out(['ok' => false, 'error' => '分类名称至少 2 个字']); }
    $parent = trim((string) ($in['parent_code'] ?? ''));
    /* 根放行：仅 geo（产地区域本体）允许 add_node 且 parent 为空建根（N4 契约）；其余类型维持「请选择父级分类」 */
    if ($action === 'add_node' && $parent === '' && $ontType !== 'geo') { json_out(['ok' => false, 'error' => '请选择父级分类']); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $proposer = (string) ($me['username'] ?? ($in['proposer'] ?? ''));
    $proposerName = (string) ($me['name'] ?? $me['display'] ?? ($in['proposer_name'] ?? $proposer));
    $sourceEngine = $me ? 'ceyuan' : (string) ($in['source_engine'] ?? 'zhiwei');
    $pdo->prepare("INSERT INTO ontology_proposal (ont_type,action,parent_code,node_code,node_name,description,reason,source_engine,proposer,proposer_name,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,'pending',?,?)")
        ->execute([$ontType, $action, $parent, trim((string) ($in['node_code'] ?? '')), $name, (string) ($in['description'] ?? ''), (string) ($in['reason'] ?? ''), $sourceEngine, $proposer, $proposerName, $now, $now]);
    $nid = (int) $pdo->lastInsertId();
    /* 审计日志 */
    try { db()->prepare("INSERT INTO op_logs (op_type,entity,entity_id,detail,operator,created_at) VALUES ('onto_proposal','ontology_proposal',?,?,?,?)")->execute([$nid, '提交本体提议：' . $name . '（' . $ontType . '）', $proposerName, $now]); } catch (Throwable $e) {}
    json_out(['ok' => true, 'msg' => '本体提议已提交，待策元管理员审核', 'id' => $nid]);
}

/* 提议列表（策元管理员） */
if ($path === '/api/onto/proposal' && $method === 'GET') {
    $me = currentUser();
    if (!$me || !in_array('admin', (array) ($me['roles'] ?? [$me['role'] ?? '']), true)) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $status = (string) ($_GET['status'] ?? '');
    $fw = '1=1'; $fp = [];
    if ($status !== '') { $fw .= ' AND status=?'; $fp[] = $status; }
    $st = Database::pdo()->prepare("SELECT * FROM ontology_proposal WHERE $fw ORDER BY id DESC LIMIT 200");
    $st->execute($fp);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $stCnt = Database::pdo()->query("SELECT status, COUNT(*) c FROM ontology_proposal GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
    json_out(['ok' => true, 'list' => $rows, 'stats' => $stCnt]);
}

/* 审核（策元管理员）：通过 → 写入 cat_category 生效；驳回 → 记录意见 */
if ($path === '/api/onto/proposal/review' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !in_array('admin', (array) ($me['roles'] ?? [$me['role'] ?? '']), true)) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $id = (int) ($in['id'] ?? 0);
    $result = (string) ($in['result'] ?? '');
    if (!in_array($result, ['approve', 'reject'], true)) { json_out(['ok' => false, 'error' => '未知审核结果']); }
    $opinion = trim((string) ($in['opinion'] ?? ''));
    if ($result === 'reject' && $opinion === '') { json_out(['ok' => false, 'error' => '驳回时必须填写意见']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM ontology_proposal WHERE id=?'); $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) { json_out(['ok' => false, 'error' => '提议不存在']); }
    if ($p['status'] !== 'pending') { json_out(['ok' => false, 'error' => '该提议已处理']); }
    $now = date('Y-m-d H:i:s');
    $meName = (string) ($me['name'] ?? $me['display'] ?? $me['username']);
    if ($result === 'approve') {
        $code = trim((string) ($in['node_code'] ?? $p['node_code']));
        $dup = $pdo->prepare('SELECT COUNT(*) FROM cat_category WHERE category_code=?'); $dup->execute([$code]);
        if ((int) $dup->fetchColumn() > 0) { json_out(['ok' => false, 'error' => "分类编码 $code 已存在，请修改后重试"]); }
        $parent = trim((string) ($in['parent_code'] ?? $p['parent_code']));
        if ($parent !== '') {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM cat_category WHERE category_code=?'); $chk->execute([$parent]);
            if ((int) $chk->fetchColumn() === 0) { json_out(['ok' => false, 'error' => '父级分类不存在：' . $parent]); }
        }
        $name = trim((string) ($in['node_name'] ?? $p['node_name']));
        $desc = trim((string) ($in['description'] ?? $p['description']));
        $ontType = (string) $p['ont_type'];
        $order = (int) $pdo->prepare('SELECT COALESCE(MAX(node_order),0)+1 FROM cat_category WHERE parent_code=?')->execute([$parent]) ? 0 : 0;
        $stO = $pdo->prepare('SELECT COALESCE(MAX(node_order),0)+1 FROM cat_category WHERE parent_code=?'); $stO->execute([$parent]);
        $order = (int) $stO->fetchColumn();
        $pdo->prepare("INSERT INTO cat_category (category_code,category_name,parent_code,node_order,description,category_type,status,created_at,updated_at,ont_type) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$code, $name, $parent, $order, $desc, 'ontology', 'active', $now, $now, $ontType]);
        $pdo->prepare("UPDATE ontology_proposal SET status='approved',review_opinion=?,reviewed_by=?,reviewed_at=?,updated_at=? WHERE id=?")
            ->execute([$opinion, $meName, $now, $now, $id]);
        json_out(['ok' => true, 'msg' => '已通过，分类「' . $name . '」已写入本体生效（编码 ' . $code . '）', 'code' => $code]);
    } else {
        $pdo->prepare("UPDATE ontology_proposal SET status='rejected',review_opinion=?,reviewed_by=?,reviewed_at=?,updated_at=? WHERE id=?")
            ->execute([$opinion, $meName, $now, $now, $id]);
        json_out(['ok' => true, 'msg' => '已驳回，意见已记录']);
    }
}
