<?php
/** ⚡ MRP 计划层 API（老路 2026-08-15：第一批②——销售需求→净需求→计划订单→转生产/采购）
 * POST /api/mrp/run       运行 MRP：汇总需求−可用−已计划=净需求 → 生成计划订单 + BOM 递归展开
 * POST /api/mrp/convert   计划订单→生产订单(自产) / 采购申请(外购)
 * GET  /api/mrp/list 计划订单 | GET /api/mrp/demand 需求汇总视图 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();
$who = is_array($user) ? (string) ($user['username'] ?? 'admin') : (string) $user;

function mrpAll(string $entity): array {
    global $pdo;
    $out = [];
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $d['_id'] = (int) $r['id'];
        $out[] = $d;
    }
    return $out;
}
function mrpInsert(string $entity, array $d, string $who): int {
    global $pdo;
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (?,?,?,?)')
        ->execute([$entity, json_encode($d, JSON_UNESCAPED_UNICODE), $who, date('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
}
function mrpUpdate(int $id, array $d): void {
    global $pdo;
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
}
/** PLR 唯一编码（MAX 流水防重复） */
function plrNo(): string {
    global $pdo;
    $prefix = 'PLR-' . date('Ymd') . '-';
    $max = 0;
    foreach (mrpAll('planned_order') as $d) {
        $c = (string) ($d['plannedorder'] ?? '');
        if (strpos($c, $prefix) === 0) $max = max($max, (int) substr($c, strlen($prefix)));
    }
    return $prefix . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
}
/** 物料自产判定：PRD/WIP 前缀或有配方产出（rel_content=物料） */
function isSelfMade(array $formulas, string $material): bool {
    if (strpos($material, 'PRD') === 0 || strpos($material, 'WIP') === 0) return true;
    foreach ($formulas as $f) { if (formulaKey($f) === $material) return true; }
    return false;
}
/** 配方关联物料键：product_code 优先，兼容旧 rel_content 存编码的数据 */
function formulaKey(array $f): string {
    $k = (string) ($f['product_code'] ?? '');
    if ($k === '') { $k = (string) ($f['rel_content'] ?? ''); }
    return $k;
}
/** 找物料配方（product_code=物料 且已发布；兼容 rel_content） */
function formulaOf(array $formulas, string $material): ?array {
    foreach ($formulas as $f) {
        if (formulaKey($f) === $material && ($f['status'] ?? '') === '已发布') return $f;
    }
    return null;
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 运行 MRP ── */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账） */
if (isset($user) && (($method ?? 'GET') === 'POST')) {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny($user, ['purchase','po_admin','pp_admin'], 'MRP 运算/转换');
}

if ($method === 'POST' && $path === '/api/mrp/run') {
    /* 1. 清空旧"建议"计划（重跑） */
    foreach (mrpAll('planned_order') as $d) {
        if ((string) ($d['status'] ?? '') === '建议') {
            $pdo->prepare('DELETE FROM generic_records WHERE id=?')->execute([(int) ($d['_id'] ?? 0)]);
        }
    }
    /* 2. 需求池：销售订单毛需求（状态非已关闭）+ 预测需求（forecast_demand 已释放，UAT02 按预测生产） */
    $demand = []; // material => qty
    foreach (mrpAll('sales_order') as $d) {
        if (in_array((string) ($d['status'] ?? ''), ['已关闭', '已发货', '已退货'], true)) continue;
        foreach ((array) ($d['_subs']['items'] ?? []) as $it) {
            $mat = (string) ($it['material'] ?? '');
            if ($mat === '') continue;
            $demand[$mat] = ($demand[$mat] ?? 0) + (float) ($it['quantity'] ?? 0);
        }
    }
    foreach (mrpAll('forecast_demand') as $f) {
        if ((string) ($f['status'] ?? '') !== '已释放') continue;
        $mat = (string) ($f['material'] ?? '');
        if ($mat === '') continue;
        $demand[$mat] = ($demand[$mat] ?? 0) + (float) ($f['quantity'] ?? 0);
    }
    if (!$demand) { echo json_encode(['ok' => true, 'msg' => '无销售订单/预测需求（MRP 无输入）', 'created' => 0]); exit; }
    /* 3. 可用库存池 */
    $stock = [];
    foreach (mrpAll('stock_master') as $d) {
        $mat = (string) ($d['material'] ?? '');
        if ($mat === '') continue;
        $stock[$mat] = ($stock[$mat] ?? 0) + (float) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? 0);
    }
    /* 4. 已计划池（未转单的计划订单） */
    $planned = [];
    foreach (mrpAll('planned_order') as $d) {
        if (strpos((string) ($d['status'] ?? ''), '已转') === 0) continue;
        $mat = (string) ($d['material'] ?? '');
        if ($mat === '') continue;
        $planned[$mat] = ($planned[$mat] ?? 0) + (float) ($d['totalquantity'] ?? 0);
    }
    /* 5. 配方池（BOM） */
    $formulas = array_values(array_filter(mrpAll('frm_master'), fn($f) => ($f['status'] ?? '') === '已发布'));
    /* 6. 递归计算：净需求 → 计划订单 + BOM 展开 */
    $created = 0;
    $visited = [];
    $detail = []; // material => ['gross','avail','planned','net']
    $walk = function (string $material, float $qty, string $origin, int $level, int $parentId = 0) use (&$walk, &$created, &$visited, &$detail, $demand, &$stock, &$planned, $formulas, $who) {
        if ($qty <= 0 || $level > 3) return;
        $net = $qty - ($stock[$material] ?? 0) - ($planned[$material] ?? 0);
        $detail[$material] = ['gross' => ($detail[$material]['gross'] ?? 0) + $qty,
            'avail' => $stock[$material] ?? 0, 'planned' => $planned[$material] ?? 0, 'net' => $net];
        if ($net <= 0.0001) return;
        /* 消耗库存（本级） */
        $stock[$material] = 0;
        $planned[$material] = ($planned[$material] ?? 0) + $net;
        $self = isSelfMade($formulas, $material);
        $no = plrNo();
        $matName = '';
        $baseUnit = 'kg'; // 计划单位跟随物料基础单位（单位换算主数据支持跨单位统一）
        foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $e) {
            foreach (mrpAll($e) as $m) {
                if ((string) ($m['code'] ?? '') === $material) {
                    $matName = (string) ($m['name'] ?? '');
                    $bu = (string) ($m['baseunit'] ?? '');
                    if ($bu !== '') $baseUnit = $bu;
                    break 2;
                }
            }
        }
        $d = [
            'code' => $no, 'name' => ($self ? '生产计划' : '采购计划') . '：' . ($matName ?: $material) . ' x' . $net,
            'plannedorder' => $no,
            'plannedordertype' => $self ? '生产计划' : '采购计划',
            'material' => $material, 'materialname' => $matName,
            'materialprocurementcategory' => $self ? '自产' : '外购',
            'totalquantity' => (string) round($net, 3), 'baseunit' => $baseUnit,
            'plndorderplannedstartdate' => date('Y-m-d'), 'plndorderplannedenddate' => date('Y-m-d', strtotime('+7 day')),
            'salesorder' => $origin, 'demandorigin' => 'MRP', 'mrpcontroller' => 'MRP01',
            'plannedorderisfirm' => '否', 'plannedorderisconvertible' => '是',
            'status' => '建议', 'remark' => $level > 1 ? 'BOM 展开层级 ' . $level : 'MRP 生成',
            'grossrequirement' => (string) round($qty, 3), 'availableqty' => (string) round($stock[$material], 3),
            'openqty' => '0', 'plannedqty' => (string) round($planned[$material] - $net, 3),
            'netrequirement' => (string) round($net, 3),
            '_subs' => ['components' => []],
        ];
        $id = mrpInsert('planned_order', $d, $who);
        $created++;
        /* BOM 展开（自产且配方存在） */
        if ($self) {
            $f = formulaOf($formulas, $material);
            if ($f) {
                $cfg = (float) ($f['config_qty'] ?? 0);
                $factor = $cfg > 0 ? $net / $cfg : 1.0;
                $comps = [];
                foreach ((array) ($f['_subs']['components'] ?? []) as $c) {
                    if (!empty($c['disabled'])) continue;
                    $cm = (string) ($c['comp_code'] ?? '');
                    $cq = (float) ($c['comp_qty'] ?? 0) * $factor;
                    if ($cm === '' || $cq <= 0) continue;
                    $comps[] = ['material' => $cm, 'componentquantity' => (string) round($cq, 3),
                        'componentunit' => (string) ($c['comp_unit'] ?? 'kg'),
                        'requirementdate' => date('Y-m-d'), 'requirementorigin' => '配方:' . (string) ($f['name'] ?? ''), 'level' => (string) $level];
                    /* 组件需求递归（内容物→原料，最多 3 层） */
                    $walk($cm, $cq, $origin, $level + 1);
                }
                if ($comps) { $d['_subs']['components'] = $comps; mrpUpdate($id, $d); }
            }
        }
    };
    foreach ($demand as $mat => $qty) {
        $walk($mat, $qty, implode(',', array_keys(array_filter($demand, fn($v) => $v === $qty))) === $mat ? 'MRP' : 'MRP', 1);
    }
    echo json_encode(['ok' => true, 'msg' => 'MRP 运行完成，生成 ' . $created . ' 条计划订单', 'created' => $created,
        'detail' => $detail], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 计划订单 → 转单（生产/采购）── */
if ($method === 'POST' && $path === '/api/mrp/convert') {
    $no = trim((string) ($in['plannedorder'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '计划订单号必填']); exit; }
    $target = null;
    foreach (mrpAll('planned_order') as $d) {
        if ((string) ($d['plannedorder'] ?? '') === $no) { $target = $d; break; }
    }
    if (!$target) { echo json_encode(['ok' => false, 'msg' => '计划订单 ' . $no . ' 不存在']); exit; }
    if (strpos((string) ($target['status'] ?? ''), '已转') === 0) { echo json_encode(['ok' => false, 'msg' => '计划订单已转单（' . (string) ($target['status'] ?? '') . '）']); exit; }
    $mat = (string) ($target['material'] ?? '');
    $qty = (string) ($target['totalquantity'] ?? '0');
    $unit = (string) ($target['baseunit'] ?? 'kg');
    $type = (string) ($target['plannedordertype'] ?? '生产计划');
    $converted = '';
    if ($type === '生产计划') {
        /* 转生产订单 f-prod-order（组件带入） */
        $moNo = 'MO-' . date('Ymd') . '-' . str_pad((string) rand(1, 999), 3, '0', STR_PAD_LEFT);
        $components = [];
        foreach ((array) ($target['_subs']['components'] ?? []) as $c) {
            $components[] = ['material' => (string) ($c['material'] ?? ''), 'componentquantity' => (string) ($c['componentquantity'] ?? ''),
                'componentunit' => (string) ($c['componentunit'] ?? ''), 'storagelocation' => '',
                'requirementdate' => date('Y-m-d'), 'goodsreceiptquantity' => '', 'withdrawnquantity' => '', 'backflush' => ''];
        }
        $mo = [
            'code' => 'MO-' . date('Ymd') . '-' . str_pad((string) rand(1, 999), 3, '0', STR_PAD_LEFT),
            'name' => '生产订单 ' . $moNo . '（源自计划 ' . $no . '）',
            'manufacturingorder' => $moNo, 'manufacturingordertype' => '标准订单',
            'material' => $mat, 'totalquantity' => $qty, 'productionunit' => $unit,
            'plndorderplannedstartdate' => date('Y-m-d'), 'status' => '已创建',
            'planned_order_source' => $no,
            '_subs' => ['components' => $components],
        ];
        $mid = mrpInsert('prod_order', $mo, $who);
        $converted = $moNo;
        $target['status'] = '已转生产订单';
    } else {
        /* 转采购申请 pr_master（走审批→转 PO 链） */
        $reqNo = 'REQ-' . date('Ymd') . '-' . str_pad((string) rand(1, 999), 3, '0', STR_PAD_LEFT);
        $sup = (string) ($target['fixedsupplier'] ?? '');
        $pr = [
            'code' => $reqNo, 'name' => 'MRP 采购申请：' . $mat . ' x' . $qty . $unit,
            'purchaserequisition' => $reqNo, 'purchaserequisitiontype' => '标准采购',
            'purreqndescription' => 'MRP 计划 ' . $no . ' 转采购申请', 'requisitionername' => $who,
            'purreqnorigin' => 'MRP', 'creationdate' => date('Y-m-d'),
            'purchaserequisitionstatus' => '草稿', 'status' => '草稿',
            'purchasinggroup' => (string) ($target['purchasinggroup'] ?? ''),
            '_subs' => ['items' => [[
                'purchaserequisitionitem' => '1', 'material' => $mat, 'materialgroup' => '',
                'requestedquantity' => $qty, 'baseunit' => $unit,
                'deliverydate' => (string) ($target['plndorderplannedenddate'] ?? date('Y-m-d')),
                'plant' => '', 'storagelocation' => (string) ($target['storagelocation'] ?? ''),
                'supplier' => $sup, 'purchaserequisitionprice' => '0', 'purreqnitemcurrency' => 'CNY',
                'purchasinggroup' => '', 'purchaserequisitionitemtext' => 'MRP:' . $no, 'processingstatus' => '待处理',
            ]]],
        ];
        mrpInsert('pr_master', $pr, $who);
        $converted = $reqNo;
        $target['status'] = '已转采购申请';
    }
    $target['converteddocument'] = $converted;
    $target['updated_at'] = date('Y-m-d H:i:s');
    foreach (mrpAll('planned_order') as $d) {
        if ((string) ($d['plannedorder'] ?? '') === $no) {
            $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($target, JSON_UNESCAPED_UNICODE), (int) ($d['_id'] ?? 0)]);
            break;
        }
    }
    echo json_encode(['ok' => true, 'plannedorder' => $no, 'converted' => $converted, 'type' => $type,
        'msg' => $type . '已转 ' . $converted], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 计划订单列表 ── */
if ($method === 'GET' && $path === '/api/mrp/list') {
    $rows = [];
    foreach (mrpAll('planned_order') as $d) {
        $rows[] = [
            'id' => (int) ($d['_id'] ?? 0),
            'plannedorder' => (string) ($d['plannedorder'] ?? ''),
            'name' => (string) ($d['name'] ?? ''),
            'type' => (string) ($d['plannedordertype'] ?? ''),
            'material' => (string) ($d['material'] ?? ''),
            'materialname' => (string) ($d['materialname'] ?? ''),
            'totalquantity' => (string) ($d['totalquantity'] ?? ''),
            'unit' => (string) ($d['baseunit'] ?? ''),
            'start' => (string) ($d['plndorderplannedstartdate'] ?? ''),
            'netrequirement' => (string) ($d['netrequirement'] ?? ''),
            'status' => (string) ($d['status'] ?? ''),
            'converted' => (string) ($d['converteddocument'] ?? ''),
            'components' => count((array) ($d['_subs']['components'] ?? [])),
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 需求汇总视图 ── */
if ($method === 'GET' && $path === '/api/mrp/demand') {
    $demand = [];
    foreach (mrpAll('sales_order') as $d) {
        if (in_array((string) ($d['status'] ?? ''), ['已关闭', '已发货', '已退货'], true)) continue;
        foreach ((array) ($d['_subs']['items'] ?? []) as $it) {
            $mat = (string) ($it['material'] ?? '');
            if ($mat === '') continue;
            $demand[$mat] = ($demand[$mat] ?? 0) + (float) ($it['quantity'] ?? 0);
        }
    }
    $stock = [];
    foreach (mrpAll('stock_master') as $d) {
        $mat = (string) ($d['material'] ?? '');
        $stock[$mat] = ($stock[$mat] ?? 0) + (float) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? 0);
    }
    $rows = [];
    foreach ($demand as $mat => $qty) {
        $avail = $stock[$mat] ?? 0;
        $rows[] = ['material' => $mat, 'gross' => $qty, 'available' => $avail, 'gap' => max(0, $qty - $avail)];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 预测需求（UAT02 按预测生产：forecast_demand 建单/列表/释放）── */
if ($method === 'POST' && $path === '/api/mrp/forecast') {
    $action = (string) ($in['action'] ?? 'create');
    if ($action === 'create') {
        $mat = trim((string) ($in['material'] ?? ''));
        $qty = (float) ($in['quantity'] ?? 0);
        $month = trim((string) ($in['forecastmonth'] ?? date('Y-m')));
        if ($mat === '' || $qty <= 0) { echo json_encode(['ok' => false, 'msg' => '物料与预测数量必填']); exit; }
        $matName = '';
        foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $e) {
            foreach (mrpAll($e) as $m) {
                if ((string) ($m['code'] ?? '') === $mat) { $matName = (string) ($m['name'] ?? ''); break 2; }
            }
        }
        $no = 'FC-' . date('Ymd') . '-' . str_pad((string) (rand(1, 999)), 3, '0', STR_PAD_LEFT);
        $d = [
            'code' => $no, 'name' => '预测需求：' . ($matName ?: $mat) . ' x' . $qty,
            'forecastcode' => $no, 'forecastmonth' => $month,
            'material' => $mat, 'materialname' => $matName,
            'quantity' => (string) $qty, 'baseunit' => 'kg', 'plant' => (string) ($in['plant'] ?? '1100'),
            'status' => '计划',
        ];
        $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (\'forecast_demand\',?,?,datetime(\'now\',\'localtime\'))')
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $who]);
        echo json_encode(['ok' => true, 'forecastcode' => $no, 'msg' => '预测需求已建 ' . $no . '（' . $matName . ' x' . $qty . '）'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'release') {
        $code = trim((string) ($in['forecastcode'] ?? ''));
        if ($code === '') { echo json_encode(['ok' => false, 'msg' => '预测单号必填']); exit; }
        $up = false;
        foreach (mrpAll('forecast_demand') as $f) {
            if ((string) ($f['forecastcode'] ?? '') !== $code) continue;
            $d = $f; $d['status'] = '已释放'; unset($d['_id']);
            $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (int) $f['_id']]);
            $up = true;
        }
        echo json_encode(['ok' => $up, 'msg' => $up ? '预测需求已释放（进入 MRP 需求池）' : '预测单不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => false, 'msg' => '未知操作']); exit;
}
if ($method === 'GET' && $path === '/api/mrp/forecasts') {
    $rows = [];
    foreach (mrpAll('forecast_demand') as $f) {
        $rows[] = ['forecastcode' => (string) ($f['forecastcode'] ?? ''), 'forecastmonth' => (string) ($f['forecastmonth'] ?? ''),
            'material' => (string) ($f['material'] ?? ''), 'materialname' => (string) ($f['materialname'] ?? ''),
            'quantity' => (string) ($f['quantity'] ?? ''), 'status' => (string) ($f['status'] ?? '')];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */
