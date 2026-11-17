<?php
/* ---------------- 出接口（Out API · 集成中心 B3） ----------------
 * /api/out/{contract} —— 给第三方只读调用（对接只读铁律：无写入口）
 * 认证：X-API-Key 头 或 ?key= 参数（out_contracts.api_keys 逗号分隔）
 * 数据源：local.{表} portal 库只读 / plm.{表} 智味库只读 / ontology.{表} 策元库只读 / engine.{引擎}.{路径} 跨引擎 API
 * 字段映射：field_mapping JSON [{source,target,transform}]（与策元同款转换规则）
 */
if (preg_match('#^/api/out/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
    $code = $m[1];
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM out_contracts WHERE code=? AND enabled=1');
    $st->execute([$code]);
    $ct = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ct) { json_out(['ok' => false, 'error' => 'CONTRACT_NOT_FOUND']); }
    // 认证：API Key（X-API-Key 头 / ?key= 参数）
    $key = (string) ($_GET['key'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''));
    $keys = array_map('trim', explode(',', (string) ($ct['api_keys'] ?? '')));
    if (($ct['auth_type'] ?? 'key') === 'key' && !in_array($key, $keys, true)) {
        json_out(['ok' => false, 'error' => 'AUTH_FAILED']);
    }
    // 取数（只读）
    $rows = outFetch($ct['source']);
    if ($rows === null) { json_out(['ok' => false, 'error' => 'SOURCE_FAILED']); }
    // 应用字段映射
    $maps = json_decode((string) ($ct['field_mapping'] ?? '[]'), true);
    $maps = is_array($maps) ? $maps : [];
    if ($maps) {
        $mappedRows = [];
        foreach ($rows as $row) {
            $mappedRows[] = outApplyMapping($maps, $row);
        }
        $rows = $mappedRows;
    }
    json_out(['ok' => true, 'code' => $code, 'name' => $ct['name'], 'count' => count($rows), 'data' => $rows]);
}

/** 取数：source 支持 local.{表} / plm.{表} / ontology.{表} / engine.{引擎}.{路径} */
function outFetch(string $source): ?array
{
    $pdo = Database::pdo();
    $where = '';
    $params = [];
    // 通用过滤参数：?f_字段=值（只读白名单列，防注入：列名正则校验）
    foreach ($_GET as $k => $v) {
        if (str_starts_with($k, 'f_') && preg_match('/^f_[A-Za-z_][A-Za-z0-9_]*$/', $k)) {
            $col = substr($k, 2);
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $col)) {
                $where .= ($where === '' ? ' WHERE ' : ' AND ') . '"' . $col . '"=?';
                $params[] = (string) $v;
            }
        }
    }
    if (str_starts_with($source, 'local.')) {
        $table = substr($source, 6);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) { return null; }
        // 表白名单：只允许明确注册的业务表
        $allow = ['employees', 'ontology_nodes', 'ontology_defs', 'generic_records', 'app_defs'];
        if (!in_array($table, $allow, true)) { return null; }
        $st = $pdo->prepare('SELECT * FROM "' . $table . '"' . $where . ' LIMIT 200');
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    if (str_starts_with($source, 'zhiwei.') || str_starts_with($source, 'ceyuan.')) {
        [$eng, $table] = explode('.', $source, 2);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) { return null; }
        /* 🔧 2026-11-11：策元主库改走上面已取得的统一连接 $pdo（随 database.ini 的 driver 切换），
           不再另开硬编码的 ceyuan.db；智味仍按跨引擎只读文件处理。 */
        if ($eng === 'ceyuan') {
            $xpdo = $pdo;
        } else {
            $dbFile = 'D:/wnmp/WWW/zhiwei/data/zhiwei.db';
            if (!is_file($dbFile)) { return null; }
            try {
                $xpdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $xpdo->exec('PRAGMA query_only=ON'); // 只读铁律：查询模式
            } catch (Throwable $e) { return null; }
        }
        try {
            $st = $xpdo->prepare('SELECT * FROM "' . $table . '"' . $where . ' LIMIT 200');
            $st->execute($params);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return null; }
    }
    if (str_starts_with($source, 'engine.')) {
        $rest = substr($source, 7);
        [$eng, $ep] = explode(':', $rest, 2);
        $ep = '/' . ltrim($ep, '/');
        /* 2026-11-11 拆分部署：对外数据服务的跨引擎取数统一走签名通道；
           互信关闭时回退原回环 + EngineAuth（行为不变）。 */
        global $ENGINE_INTERNAL;
        if (!isset($ENGINE_INTERNAL[$eng])) { return null; }
        require_once __DIR__ . '/../core/CrossSsoApi.php';
        $q = array_filter($_GET, fn($k) => !str_starts_with($k, 'key'), ARRAY_FILTER_USE_KEY);
        $r = CrossSsoApi::call($eng, (string) $ENGINE_INTERNAL[$eng], $ep, $q, null, 'GET',
            function_exists('currentUser') ? currentUser() : null, 8);
        $d = $r['json'];
        return isset($d['data']) && is_array($d['data']) ? $d['data'] : (is_array($d) ? $d : null);
    }
    return null;
}

/** 字段映射执行（与策元 IntegrationService 同款转换规则） */
function outApplyMapping(array $maps, array $row): array
{
    $out = [];
    foreach ($maps as $mp) {
        $src = trim((string) ($mp['source'] ?? ''));
        $tgt = trim((string) ($mp['target'] ?? '')) ?: $src;
        $tf = trim((string) ($mp['transform'] ?? ''));
        $val = $src !== '' ? outPickPath($row, $src) : null;
        $out[$tgt] = outTransform($val, $tf);
    }
    return $out;
}

function outPickPath(array $data, string $path): mixed
{
    $norm = str_replace(['[', ']'], ['.', ''], $path);
    $segs = array_values(array_filter(explode('.', $norm), fn($s) => $s !== ''));
    $cur = $data;
    foreach ($segs as $seg) {
        if (is_array($cur) && array_key_exists($seg, $cur)) { $cur = $cur[$seg]; }
        else { return null; }
    }
    return $cur;
}

function outTransform(mixed $val, string $tf): mixed
{
    $tf = trim($tf);
    if ($tf === '' || $tf === 'direct') { return $val; }
    if (str_starts_with($tf, 'cast:')) {
        return match (strtolower(trim(substr($tf, 5)))) {
            'int' => (int) $val, 'float' => (float) $val, 'str' => (string) $val, 'bool' => (bool) $val,
            default => $val,
        };
    }
    if (str_starts_with($tf, 'concat:')) {
        [$pre, $suf] = array_pad(explode('|', substr($tf, 7), 2), 2, '');
        return $pre . (string) ($val ?? '') . $suf;
    }
    if (str_starts_with($tf, 'dict:')) {
        $dict = [];
        foreach (explode(',', substr($tf, 5)) as $pair) {
            [$k, $v] = array_pad(explode(':', $pair, 2), 2, '');
            $dict[$k] = $v;
        }
        return array_key_exists((string) $val, $dict) ? $dict[(string) $val] : $val;
    }
    if (str_starts_with($tf, 'default:')) {
        $dv = substr($tf, 8);
        return ($val === null || $val === '' || $val === []) ? $dv : $val;
    }
    return $val;
}
