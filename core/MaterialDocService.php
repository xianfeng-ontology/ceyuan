<?php
/** 📦 物料凭证共享服务（2026-08-15 抽取：matdoc.php / delivery.php 共用，防复制漂移）
 * SAP 移动类型体系：入库+（101/321/501·561/312/602/653/161/202/262/332）
 *                 出库−（102/122/201/261/311/331/601/654）
 * 凭证是流水（因），台账是余额（果），凭证过账驱动台账增减 */
declare(strict_types=1);

/** SAP 移动类型方向表：入库=1 出库=-1 */
function moveDirection(string $type): int {
    $in = ['101', '321', '501', '561', '312', '602', '653', '161', '202', '262', '332', '盘点盈'];
    foreach ($in as $k) { if (strpos($type, $k) === 0) return 1; }
    return -1;
}

/** 冲销映射：原移动类型 → 冲销移动类型（SAP 标准） */
function reverseType(string $type): string {
    $map = ['101' => '102', '102' => '101', '122' => '161', '161' => '122',
            '201' => '202', '202' => '201', '261' => '262', '262' => '261',
            '311' => '312', '312' => '311', '321' => '322', '322' => '321',
            '331' => '332', '332' => '331', '601' => '602', '602' => '601',
            '653' => '654', '654' => '653'];
    $code = substr($type, 0, 3);
    if (isset($map[$code])) { return $map[$code] . '-' . substr($type, 4); }
    return '102-冲销收货'; // 默认冲销
}

/** 移动类型中文名（供门户/日志展示） */
function moveName(string $type): string {
    $names = ['101' => '收货', '102' => '冲销收货', '122' => '退货给供应商', '161' => '退货收回',
              '201' => '领料', '202' => '冲销领料', '261' => '生产发料', '262' => '冲销发料',
              '311' => '转储出', '312' => '转储入', '321' => '质检放行', '322' => '冲销放行',
              '331' => '冻结', '332' => '冲销冻结', '501' => '期初入库', '561' => '期初库存',
              '601' => '销售发货', '602' => '冲销发货', '653' => '客户退货', '654' => '冲销退货',
              '盘点盈' => '盘点盈', '盘点亏' => '盘点亏'];
    return $names[substr($type, 0, 3)] ?? substr($type, 0, 3);
}

/** 校验出库行库存足够 */
function checkStock(PDO $pdo, array $items): array {
    $insufficient = [];
    foreach ($items as $it) {
        $mat = (string) ($it['material'] ?? '');
        $qty = (float) ($it['quantity'] ?? 0);
        $type = (string) ($it['goodsmovementtype'] ?? '101-收货');
        if ($mat === '' || $qty <= 0) { return ['ok' => false, 'msg' => '行项目物料与数量必填']; }
        if (moveDirection($type) >= 0) { continue; }
        $plant = (string) ($it['plant'] ?? ''); $loc = (string) ($it['storagelocation'] ?? ''); $batch = (string) ($it['batch'] ?? '');
        $bal = 0.0;
        foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'stock_master\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            if ((string) ($d['material'] ?? '') !== $mat) continue;
            if ($plant !== '' && (string) ($d['plant'] ?? '') !== $plant) continue;
            if ($loc !== '' && (string) ($d['storagelocation'] ?? '') !== $loc) continue;
            if ($batch !== '' && (string) ($d['batch'] ?? '') !== $batch) continue;
            $bal = (float) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? 0); break;
        }
        if ($qty > $bal + 0.001) { $insufficient[] = $mat . ' 当前余额 ' . $bal . '，出库 ' . $qty . ' 不足'; }
    }
    return $insufficient ? ['ok' => false, 'msg' => '库存不足：' . implode('；', $insufficient)] : ['ok' => true];
}

/** 写凭证 + 过账（核心，所有端点共用）
 * $statusOnly=true 时：只更新库存行 quality_status（检验联动 321/331），不动数量 */
function postMaterialDoc(PDO $pdo, string $who, string $materialdocument, string $code, string $note, array $items, array $extra = [], bool $statusOnly = false): array {
    $now = date('Y-m-d H:i:s');
    $data = [
        'code' => 'MTD-' . date('Ymd') . '-' . str_pad((string) (rand(1, 999)), 3, '0', STR_PAD_LEFT),
        'name' => '物料凭证 ' . $materialdocument,
        'materialdocument' => $materialdocument,
        'materialdocumentyear' => date('Y'),
        'inventorytransactiontype' => moveName($code),
        'goodsmovementcode' => $code,
        'documentdate' => date('Y-m-d'),
        'postingdate' => date('Y-m-d'),
        'materialdocumentheadertext' => $note,
        'createdbyuser' => $who,
        'creationdate' => date('Y-m-d'),
        'status' => '已过账',
        '_subs' => ['items' => array_map(fn($it) => array_merge($it, ['goodsmovementtype' => (string) ($it['goodsmovementtype'] ?? '101-收货')]), $items)],
    ];
    foreach ($extra as $k => $v) { $data[$k] = $v; }
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (\'mat_doc\',?,?,?)')
        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $who, $now]);
    $docId = (int) $pdo->lastInsertId();
    $posted = 0;
    foreach ($items as $it) {
        $mat = (string) ($it['material'] ?? ''); $qty = (float) ($it['quantity'] ?? 0);
        $dir = moveDirection((string) ($it['goodsmovementtype'] ?? '101-收货'));
        $plant = (string) ($it['plant'] ?? ''); $loc = (string) ($it['storagelocation'] ?? ''); $batch = (string) ($it['batch'] ?? '');
        $unit = (string) ($it['unit'] ?? 'kg');
        $target = null;
        foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'stock_master\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            if ((string) ($d['material'] ?? '') !== $mat) continue;
            if ($plant !== '' && (string) ($d['plant'] ?? '') !== $plant) continue;
            if ($loc !== '' && (string) ($d['storagelocation'] ?? '') !== $loc) continue;
            if ($batch !== '' && (string) ($d['batch'] ?? '') !== $batch) continue;
            $target = ['id' => (int) $r['id'], 'd' => $d]; break;
        }
        if ($target) {
            $d = $target['d'];
            if ($statusOnly) {
                /* 检验联动：只改质检状态，数量不动（321/331 同量内部移动） */
                $d['quality_status'] = (string) ($it['quality_status'] ?? '合格');
                $d['updated_at'] = $now;
                $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $target['id']]);
                $posted++;
                continue;
            }
            $old = (float) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? 0);
            $d['matlwrhsstkqtyinmatlbaseunit'] = (string) max(0, $old + $dir * $qty);
            $d['materialbaseunit'] = $unit ?: (string) ($d['materialbaseunit'] ?? 'kg');
            $d['updated_at'] = $now;
            $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $target['id']]);
        } else {
            if ($statusOnly) { return ['ok' => false, 'msg' => '台账无此物料批次（' . $mat . ($batch ? ' 批次' . $batch : '') . '），无法检验联动']; }
            $d = [
                'code' => 'STK-' . date('Ymd') . '-' . str_pad((string) (rand(1, 999)), 3, '0', STR_PAD_LEFT),
                'name' => $mat . ' @' . $loc . ($batch ? ' 批次' . $batch : ''),
                'material' => $mat, 'plant' => $plant, 'storagelocation' => $loc, 'batch' => $batch,
                'inventorystocktype' => '01-普通库存', 'materialbaseunit' => $unit ?: 'kg',
                'matlwrhsstkqtyinmatlbaseunit' => (string) max(0, $dir * $qty),
                'quality_status' => '待检', 'status' => '正常',
            ];
            $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (\'stock_master\',?,?,?)')
                ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $who, $now]);
        }
        $posted++;
    }
    /* 过账成功 → 自动入回传队列（收货/完工/发货确认写回 SAP；开关 XF_OUTBOUND_ENABLED=1 才真正发送） */
    try {
        require_once __DIR__ . '/OutboundService.php';
        if (class_exists('OutboundService')) {
            OutboundService::enqueue($docId, $who);
        }
    } catch (Throwable $e) { /* 回传失败不影响本地过账 */ }
    /* 📊 过账成功 → 事件驱动刷新相关主数据动态（发货→产品销量/库存，收货→原料水位——准实时活状态） */
    try {
        require_once __DIR__ . '/DynStatService.php';
        $dynTouched = [];
        foreach ($items as $it) {
            $dm = (string) ($it['material'] ?? '');
            if ($dm === '') { continue; }
            foreach (['prod_master', 'raw_master', 'pkg_master', 'wip_master'] as $de) {
                $pdo2 = Database::pdo();
                $hit = $pdo2->prepare('SELECT COUNT(*) FROM generic_records WHERE entity=? AND data_json LIKE ?');
                $hit->execute([$de, '%"' . $dm . '"%']);
                if ($hit->fetchColumn() > 0) {
                    if ($de === 'prod_master') { DynStatService::refreshProduct($dm); }
                    elseif ($de === 'raw_master') { DynStatService::refreshRaw($dm); }
                    $dynTouched[] = $de . ':' . $dm;
                    break;
                }
            }
        }
    } catch (Throwable $e) { /* 动态刷新失败不影响过账 */ }
    return ['ok' => true, 'doc_id' => $docId, 'posted_lines' => $posted];
}

/** 按订单号更新单据状态 */
function updateOrderStatus(PDO $pdo, string $entity, string $field, string $value, string $status, array $extra = []): bool {
    $rows = $pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d[$field] ?? '') !== $value) continue;
        $d['status'] = $status;
        foreach ($extra as $k => $v) { $d[$k] = $v; }
        $d['updated_at'] = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (int) $r['id']]);
        return true;
    }
    return false;
}

/** 按订单号找单据（entity + 字段）返回 data，找不到返回 null */
function findOrder(PDO $pdo, string $entity, string $field, string $value): ?array {
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d[$field] ?? '') === $value) return $d;
    }
    return null;
}
