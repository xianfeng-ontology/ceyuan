<?php
/** 🧬 配方 API：生成标准 BOM / BOM 列表 / BOM 详情（老路 2026-08-14）
 * 生成标准BOM：配方组件（components 子表）→ 多级递归展开（组件若是内容物 → 找其已发布配方 → 递归到原料）→ 扁平 BOM 存 bom_master */
if (!function_exists('currentUser')) { require_once __DIR__ . '/../core/Auth.php'; }

/* 生成标准 BOM：POST /api/frm/gen-bom {id: 配方记录id} */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账）
   注：本文件没有 $user 变量（用 currentUser()），故直接取当前用户。 */
if (($method ?? 'GET') === 'POST') {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny(currentUser(), ['rd_admin', 'developer', 'pp_admin'], '配方工单');
}

if ($path === '/api/frm/gen-bom' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => '未登录']); }
    $pdo = Database::pdo();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $fid = (int) ($d['id'] ?? 0);
    if ($fid <= 0) { json_out(['ok' => false, 'error' => '缺少配方 id']); }
    $st = $pdo->prepare('SELECT * FROM generic_records WHERE id=? AND entity="frm_master"'); $st->execute([$fid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { json_out(['ok' => false, 'error' => '配方不存在']); }
    $formula = json_decode((string) $row['data_json'], true) ?: [];
    if (($formula['status'] ?? '') !== '已发布') { json_out(['ok' => false, 'error' => '仅已发布配方可生成标准 BOM']); }

    /* 多级递归展开：层级/数量累计 */
    $bom = [];
    $line = 0;
    $seen = [];
    $frmCache = [];   // 内容物 code → 配方记录
    $wipCache = [];   // 内容物/包材 code → 名称
    $st = $pdo->prepare('SELECT id, data_json FROM generic_records WHERE entity="frm_master"'); $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dd = json_decode((string) $r['data_json'], true) ?: [];
        $frmCache[(string) ($dd['rel_content'] ?? '')] = ['id' => (int) $r['id'], 'data' => $dd];
    }
    $st = $pdo->prepare('SELECT id, data_json FROM generic_records WHERE entity="wip_master"'); $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dd = json_decode((string) $r['data_json'], true) ?: [];
        $wipCache[(string) ($dd['code'] ?? '')] = (string) ($dd['name'] ?? '');
    }
    $st = $pdo->prepare('SELECT id, data_json FROM generic_records WHERE entity="pkg_master"'); $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dd = json_decode((string) $r['data_json'], true) ?: [];
        $wipCache[(string) ($dd['code'] ?? '')] = (string) ($dd['name'] ?? '');
    }

    $walk = function (array $components, float $factor, int $level, string $src) use (&$walk, &$bom, &$line, &$seen, $frmCache, $wipCache, $pdo) {
        foreach ($components as $c) {
            if (empty($c['comp_code'])) { continue; }
            $code = (string) $c['comp_code'];
            $qty = (float) ($c['comp_qty'] ?? 0) * $factor;
            $unit = (string) ($c['comp_unit'] ?? '');
            $name = (string) ($c['comp_name'] ?? $code);
            $sub = $frmCache[$code] ?? null; /* 组件是内容物 → 有子配方 */
            if ($sub && ($sub['data']['status'] ?? '') === '已发布' && !isset($seen[$code . '@' . $level])) {
                $seen[$code . '@' . $level] = 1;
                $line++;
                $bom[] = ['level' => $level, 'code' => $code, 'name' => $name, 'qty' => $qty, 'unit' => $unit, 'type' => '内容物(展开)', 'source' => $src, 'line' => $line];
                $walk((array) (($sub['data']['_subs']['components'] ?? []) ?: []), $qty, $level + 1, $src . ' › ' . $name);
            } else {
                $line++;
                $bom[] = ['level' => $level, 'code' => $code, 'name' => $name, 'qty' => $qty, 'unit' => $unit,
                    'type' => isset($frmCache[$code]) ? '内容物' : (isset($wipCache[$code]) ? '物料' : '组件'), 'source' => $src, 'line' => $line];
            }
        }
    };
    $walk((array) (($formula['_subs']['components'] ?? []) ?: []), 1.0, 1, (string) ($formula['name'] ?? $formula['code'] ?? ''));

    if (!$bom) { json_out(['ok' => false, 'error' => '配方没有组件，无法生成 BOM']); }

    /* 存 bom_master */
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES ("bom_master",?,?,datetime("now","localtime"))')
        ->execute([json_encode([
            'formula_id' => $fid,
            'formula_code' => (string) ($formula['code'] ?? ''),
            'formula_name' => (string) ($formula['name'] ?? ''),
            'version' => (string) ($formula['version'] ?? ''),
            'bom' => $bom,
            'total_lines' => $line,
            'generated_at' => date('Y-m-d H:i:s'),
            'generated_by' => (string) ($me['username'] ?? ''),
        ], JSON_UNESCAPED_UNICODE), (string) ($me['username'] ?? '')]);
    $bid = (int) $pdo->lastInsertId();
    /* 🧬 抽边（S1 首个业务挂载点 · 2026-09-19 掘其用 · 方案「业务写一笔，语义自己长一根边」）
       语义关系：配方(frm_master) → 生成 → BOM(bom_master) → 含 → 各物料/内容物
       落点分工：结构边 → meta_relation（appframe 已按 edge_class 渲染）；数据流转边 → data_lineage
       🔒 纪律：**抽边失败绝不阻断业务**（BOM 生成是主线，边是副产物）；命名空间经 ns() 归一（防孤儿） */
    try {
        require_once __DIR__ . '/../core/LineageEdgeService.php';
        $fcode = (string) ($formula['code'] ?? '');
        $fname = (string) ($formula['name'] ?? '');
        /* ① 配方 → BOM（结构边） */
        LineageEdgeService::draw('frm_master', 'bom_master', 'produces', [
            'source' => 'auto', 'note' => '生成标准BOM：' . $fcode . ' → ' . $line . ' 行',
        ]);
        /* ② BOM → 每个组件（血缘边：从物料/内容物来）—— 按 code 去重，防同料多行刷边 */
        $seenCode = [];
        foreach ($bom as $bi) {
            $cc = (string) ($bi['code'] ?? '');
            if ($cc === '' || isset($seenCode[$cc])) { continue; }
            $seenCode[$cc] = 1;
            LineageEdgeService::flow('material', $cc, 'bom_master', (string) $bid, 'consumed_by', [
                'engine' => 'ceyuan',
                'from_name' => (string) ($bi['name'] ?? $cc),
                'to_name' => 'BOM#' . $bid . '（' . $fname . '）',
                'operator' => (string) ($me['username'] ?? ''),
                'detail' => '生成标准BOM：' . $fcode . ' · 层级 L' . (int) ($bi['level'] ?? 1) . ' · 用量 ' . ($bi['qty'] ?? 0) . ($bi['unit'] ?? ''),
            ]);
        }
    } catch (Throwable $e) {
        /* 抽边失败不阻断业务（静默）；如需排查可查 operation_log 或临时打开下面这行 */
        /* error_log('抽边失败：' . $e->getMessage()); */
    }
    /* 配方回写 BOM 引用 + 审计 */
    $formula['bom_id'] = $bid;
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($formula, JSON_UNESCAPED_UNICODE), $fid]);
    $pdo->prepare('INSERT INTO frm_access_log (username, action, detail, ip, created_at) VALUES (?,?,?,?,datetime("now","localtime"))')
        ->execute([(string) ($me['username'] ?? ''), 'gen_bom', '生成标准BOM：' . ($formula['code'] ?? '') . ' → ' . $line . ' 行', (string) ($_SERVER['REMOTE_ADDR'] ?? '')]);
    json_out(['ok' => true, 'id' => $bid, 'lines' => $line, 'bom' => $bom]);
}

/* BOM 列表：GET /api/frm/boms */
if ($path === '/api/frm/boms' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => '未登录']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT id, data_json, created_by, created_at FROM generic_records WHERE entity="bom_master" ORDER BY id DESC LIMIT 100');
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $out[] = ['id' => (int) $r['id'], 'formula_code' => (string) ($d['formula_code'] ?? ''), 'formula_name' => (string) ($d['formula_name'] ?? ''),
            'version' => (string) ($d['version'] ?? ''), 'lines' => (int) ($d['total_lines'] ?? 0), 'generated_by' => (string) ($d['generated_by'] ?? ''),
            'generated_at' => (string) ($d['generated_at'] ?? ''), 'created_at' => (string) $r['created_at']];
    }
    json_out(['ok' => true, 'rows' => $out]);
}

/* BOM 详情：GET /api/frm/bom?id= */
if ($path === '/api/frm/bom' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => '未登录']); }
    $pdo = Database::pdo();
    $id = (int) ($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM generic_records WHERE id=? AND entity="bom_master"'); $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { json_out(['ok' => false, 'error' => 'BOM 不存在']); }
    $d = json_decode((string) $row['data_json'], true) ?: [];
    json_out(['ok' => true, 'bom' => $d]);
}
