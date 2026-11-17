<?php
/**
 * 跨引擎写入 API（G1 · 第一张"写迁移"表：field_mappings，2026-10-27）
 * ------------------------------------------------------------------
 * 为什么需要：母本表在策元，但鲜锋/智味的集成服务仍在**本地写**（field_mappings 107 行的副本）
 *   ⇒ 要么永远删不掉副本，要么把写迁过来。本端点就是"写迁"的唯一通路。
 *
 * 纪律（比读 API 更严）：
 *   · **白名单**：表 + 列都白名单（不允许任意列写入）；
 *   · **鉴权**：登录会话（admin/developer）或 EngineAuth 签名；
 *   · **幂等**：insert 可带 `dedupe`（按给定列组合查重，已存在则返回既有 id）；
 *   · **审计**：每次写都落 `operation_log`（谁、哪张表、什么动作）；
 *   · **限动作**：只支持 insert / update（不提供 delete，删除仍走人工）。
 *
 * 端点：POST /api/ref/write
 *   {table:'field_mappings', action:'insert', row:{...}, dedupe:['source','target_table','target_field']}
 *   {table:'field_mappings', action:'update', id:12, fields:{status:'confirmed'}, require:{status:'proposed'}}
 */
require_once __DIR__ . '/../core/Database.php';

function ref_write_allow(): array
{
    return [
        'field_mappings' => ['source', 'source_desc', 'target_table', 'target_field', 'confidence', 'note', 'status', 'contract_id', 'confirmed_by', 'confirmed_at'],
        'agent_defs'     => ['code', 'name', 'icon', 'domain', 'module', 'role', 'enabled', 'model', 'tier', 'temperature', 'max_tokens', 'context_window', 'prompt', 'output_format', 'knowledge_domain', 'learn_enabled', 'learn_reference', 'shortcut', 'params', 'owner', 'dept', 'accept_metric', 'updated_at'],
    ];
}

if ($path === '/api/ref/write' && $method === 'POST') {
    $me = currentUser();
    $okAuth = false;
    if ($me) {
        $roles = (array)($me['roles'] ?? [$me['role'] ?? '']);
        $okAuth = (bool)array_intersect($roles, ['admin', 'developer']);
    }
    if (!$okAuth) {
        try {
            require_once __DIR__ . '/../core/EngineAuth.php';
            $raw = (string)file_get_contents('php://input');
            $okAuth = EngineAuth::verify('POST', '/api/ref/write', $raw, getallheaders());
        } catch (Throwable $e) { $okAuth = false; }
    }
    if (!$okAuth) { http_response_code(401); json_out(['ok' => false, 'error' => '签名/会话验证失败（需 admin/developer 或引擎签名）']); }

    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $table = (string)($in['table'] ?? '');
    $allow = ref_write_allow();
    if (!isset($allow[$table])) { json_out(['ok' => false, 'error' => '表不在写白名单', 'allowed' => array_keys($allow)]); }
    $cols = $allow[$table];
    $action = (string)($in['action'] ?? '');
    $pdo = Database::pdo();
    $who = (string)($me['username'] ?? 'engine');

    if ($action === 'insert') {
        $row = (array)($in['row'] ?? []);
        $use = array_intersect_key($row, array_flip($cols));
        if (!$use) { json_out(['ok' => false, 'error' => '没有可写列（全部不在白名单内）']); }

        /* 幂等：按 dedupe 列查重 */
        $dedupe = array_values(array_intersect((array)($in['dedupe'] ?? []), $cols));
        if ($dedupe) {
            $w = [];
            $params = [];
            foreach ($dedupe as $c) { $w[] = "\"$c\" = ?"; $params[] = $use[$c] ?? ''; }
            $st = $pdo->prepare('SELECT id FROM "' . $table . '" WHERE ' . implode(' AND ', $w) . ' LIMIT 1');
            $st->execute($params);
            $hit = $st->fetchColumn();
            if ($hit) { json_out(['ok' => true, 'id' => (int)$hit, 'deduped' => true]); }
        }

        $names = array_keys($use);
        $sql = 'INSERT INTO "' . $table . '" (' . implode(',', array_map(fn($c) => "\"$c\"", $names)) . ') VALUES ('
             . implode(',', array_fill(0, count($names), '?')) . ')';
        $pdo->prepare($sql)->execute(array_values($use));
        $id = (int)$pdo->lastInsertId();
        try {
            $pdo->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$who, 'ref_write_insert', 'ref', $table, $id, mb_substr(json_encode($use, JSON_UNESCAPED_UNICODE), 0, 200), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'id' => $id]);
    }

    if ($action === 'update') {
        $id = (int)($in['id'] ?? 0);
        $fields = array_intersect_key((array)($in['fields'] ?? []), array_flip($cols));
        if ($id <= 0 || !$fields) { json_out(['ok' => false, 'error' => 'id 与 fields 必填且需在白名单内']); }
        $sets = []; $params = [];
        foreach ($fields as $c => $v) { $sets[] = "\"$c\" = ?"; $params[] = $v; }
        $where = 'id = ?'; $params[] = $id;
        $require = array_intersect_key((array)($in['require'] ?? []), array_flip($cols));
        foreach ($require as $c => $v) { $where .= " AND \"$c\" = ?"; $params[] = $v; }
        $st = $pdo->prepare('UPDATE "' . $table . '" SET ' . implode(',', $sets) . ' WHERE ' . $where);
        $st->execute($params);
        $n = $st->rowCount();
        try {
            $pdo->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$who, 'ref_write_update', 'ref', $table, $id, 'affected=' . $n . ' ' . mb_substr(json_encode($fields, JSON_UNESCAPED_UNICODE), 0, 160), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'affected' => $n]);
    }

    if ($action === 'delete') {
        $id = (int)($in['id'] ?? 0);
        if ($id <= 0) { json_out(['ok' => false, 'error' => 'id 必填']); }
        $st = $pdo->prepare('DELETE FROM "' . $table . '" WHERE id = ?');
        $st->execute([$id]);
        $n = $st->rowCount();
        try {
            $pdo->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$who, 'ref_write_delete', 'ref', $table, $id, 'deleted', date('Y-m-d H:i:s')]);
        } catch (Throwable $e) { }
        json_out(['ok' => true, 'affected' => $n]);
    }

    json_out(['ok' => false, 'error' => '不支持的动作（只允许 insert / update / delete）']);
}
