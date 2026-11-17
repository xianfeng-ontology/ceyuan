<?php
/**
 * 跨引擎只读引用 API（G1 第一批 · 2026-10-27）
 * ------------------------------------------------------------------
 * 目的：让"读别人家的母本表"这件事**有唯一通路**，从而能安全删掉本地的克隆副本。
 *
 * 纪律（照抄 cat_ref 的成熟范式）：
 *   · **只读**：仅 SELECT，只认白名单表；
 *   · **鉴权**：登录会话 或 EngineAuth 签名（跨引擎）；两者都没有 ⇒ 401；
 *   · **防拖库**：强制 limit（≤500）+ 只允许白名单列过滤；
 *   · **不走动态拼表名**：表名只从常量白名单里取（`$TABLES[$t]`），杜绝注入。
 *
 * 端点：GET /api/ref/read?table=intent_map&limit=200[&where=doc_type:xxx]
 * 返回：{ok:true, table, rows:[...], count, source:'ceyuan'}
 */
require_once __DIR__ . '/../core/Database.php';

/** 白名单：只允许"母本在策元"的表 */
function ref_allow(): array
{
    return [
        'intent_map'     => ['label', 'actions_json', 'doc_type', 'enabled'],
        'contract_tpl'   => ['id', 'tpl_code', 'tpl_name', 'tpl_type', 'fields_json', 'content', 'enabled'],
        'out_contracts'  => ['id', 'code', 'name', 'enabled'],
        'doc_category'   => ['id', 'parent_id', 'name', 'code', 'kind', 'sort', 'created_at'],
        'kb_category'    => ['id', 'parent_id', 'name', 'code', 'kind', 'sort', 'created_at'],
        'release_notes'  => ['id', 'version', 'title', 'body', 'released_at'],
        'dict_meta'      => ['dict_key', 'code', 'label', 'sort', 'enabled'],
        'cat_scale'      => ['category_code', 'dimension_name', 'axis_code', 'scale_type', 'range_min', 'range_max', 'scale_steps', 'direction', 'source'],
        'agent_defs'     => ['id', 'code', 'name', 'icon', 'domain', 'module', 'role', 'enabled', 'model', 'tier', 'temperature', 'max_tokens', 'context_window', 'prompt', 'output_format', 'knowledge_domain', 'learn_enabled', 'learn_reference', 'shortcut', 'owner', 'dept', 'accept_metric'],
        'field_mappings' => ['id', 'source', 'source_desc', 'target_table', 'target_field', 'note', 'status', 'confidence', 'contract_id'],
    ];
}

if ($path === '/api/ref/read' && $method === 'GET') {
    /* 鉴权：会话 或 引擎签名 */
    $me = currentUser();
    $okAuth = (bool)$me;
    if (!$okAuth) {
        try {
            require_once __DIR__ . '/../core/EngineAuth.php';
            $okAuth = EngineAuth::verify('GET', $path, '', getallheaders());
        } catch (Throwable $e) { $okAuth = false; }
    }
    if (!$okAuth) { http_response_code(401); json_out(['ok' => false, 'error' => '签名/会话验证失败']); }

    $table = (string)($_GET['table'] ?? '');
    $allow = ref_allow();
    if (!isset($allow[$table])) { json_out(['ok' => false, 'error' => '表不在只读白名单', 'allowed' => array_keys($allow)]); }

    $limit = min(500, max(1, (int)($_GET['limit'] ?? 200)));
    $cols = $allow[$table];

    /* 单条件过滤：where=col:value（列必须在白名单内） */
    $whereSql = ''; $params = [];
    $w = trim((string)($_GET['where'] ?? ''));
    if ($w !== '') {
        $parts = explode(':', $w, 2);
        $col = $parts[0]; $val = $parts[1] ?? '';
        if (!in_array($col, $cols, true)) { json_out(['ok' => false, 'error' => '过滤列不在白名单']); }
        $whereSql = ' WHERE "' . $col . '" = ?';
        $params[] = $val;
    }

    $sel = implode(',', array_map(fn($c) => '"' . $c . '"', $cols));
    $sql = 'SELECT ' . $sel . ' FROM "' . $table . '"' . $whereSql . ' LIMIT ' . $limit;
    try {
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        json_out(['ok' => true, 'table' => $table, 'rows' => $rows, 'count' => count($rows), 'source' => 'ceyuan']);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => '查询失败：' . mb_substr($e->getMessage(), 0, 80)]);
    }
}
