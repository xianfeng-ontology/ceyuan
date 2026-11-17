<?php
/* ═══════════════════════════════════════════════════════════
   DynStatService · 主数据动态指标引擎（活知识图谱的数据层）
   老路 2026-08-15 战略：动态数据是系统自增长/自增智慧的关键
   三层获取：①事件驱动（业务动作顺带）②每日聚合（凌晨 job）③AI 懒算
   存储：主数据 data_json._dyn（只存聚合摘要，原始流水永不进 AI 上下文）
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class DynStatService`（平台级治本）。 */
if (class_exists('DynStatService', false)) { return; }


class DynStatService
{
    /** 读全部指定实体记录 */
    private static function all(string $entity): array
    {
        $pdo = Database::pdo();
        $out = [];
        foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=' . $pdo->quote($entity))->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $d['_id'] = (int) $r['id'];
            $out[] = $d;
        }
        return $out;
    }

    /** 写 _dyn 到主数据记录 */
    private static function putDyn(int $id, array $dyn): void
    {
        $pdo = Database::pdo();
        $r = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?');
        $r->execute([$id]);
        $row = $r->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return; }
        $d = json_decode((string) $row['data_json'], true) ?: [];
        $d['_dyn'] = $dyn;
        $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
    }

    /** 近 N 天订单（按 salesorderdate 或发货凭证时间粗算：直接扫全量，量小可接受） */
    private static function orders(): array { return self::all('sales_order'); }
    private static function matdocs(): array { return self::all('mat_doc'); }
    private static function invoices(): array { return self::all('sales_invoice'); }
    private static function stocks(): array { return self::all('stock_master'); }
    private static function insp(): array { return self::all('insp_master'); }

    /** ── 客户动态：信用占用/近30天订单额与单数/履约率/活跃度 ── */
    public static function refreshCustomer(string $code): array
    {
        $pdo = Database::pdo();
        $tgt = null;
        foreach (self::all('cus_master') as $d) {
            if ((string) ($d['code'] ?? '') === $code || (string) ($d['erp_code'] ?? '') === $code) { $tgt = $d; break; }
        }
        if (!$tgt) { return ['ok' => false, 'msg' => '客户不存在']; }
        $now = time(); $d30 = date('Y-m-d', $now - 30 * 86400);
        $amt = 0.0; $cnt = 0; $okShip = 0; $shipCnt = 0; $lastAt = '';
        foreach (self::orders() as $od) {
            if ((string) ($od['soldtoparty'] ?? '') !== $code) { continue; }
            $d = (string) ($od['salesorderdate'] ?? '');
            if ($d === '' || $d >= $d30) {
                $amt += (float) ($od['totalnetamount'] ?? 0); $cnt++;
                if ($d !== '' && $d > $lastAt) { $lastAt = $d; }
                if ((string) ($od['status'] ?? '') === '已发货' || (string) ($od['status'] ?? '') === '已闭环') { $okShip++; }
                $shipCnt++;
            }
        }
        $limit = (float) ($tgt['credit_limit'] ?? 0);
        $used = (float) ($tgt['credit_used'] ?? 0);
        $dyn = [
            'credit_occupy' => $limit > 0 ? round($used / $limit * 100, 1) : 0,
            'order_amt_30d' => round($amt, 2), 'order_cnt_30d' => $cnt,
            'fulfill_rate' => $shipCnt > 0 ? round($okShip / $shipCnt * 100, 1) : 0,
            'last_order_date' => $lastAt, 'updated_at' => date('Y-m-d H:i:s'),
        ];
        self::putDyn((int) $tgt['_id'], $dyn);
        return ['ok' => true, 'code' => $code, 'dyn' => $dyn];
    }

    /** ── 产品动态：销量30天/库存可售/质检合格率/在手订单 ── */
    public static function refreshProduct(string $code): array
    {
        $tgt = null;
        foreach (self::all('prod_master') as $d) { if ((string) ($d['code'] ?? '') === $code) { $tgt = $d; break; } }
        if (!$tgt) { return ['ok' => false, 'msg' => '产品不存在']; }
        $shipQty = 0.0; $backlog = 0.0;
        foreach (self::matdocs() as $md) {
            if (strpos((string) ($md['materialdocumentheadertext'] ?? ''), 'SO-') !== false && strpos((string) ($md['goodsmovementcode'] ?? ''), '601') === 0) {
                foreach ((array) ($md['_subs']['items'] ?? []) as $it) {
                    if ((string) ($it['material'] ?? '') === $code) { $shipQty += (float) ($it['quantity'] ?? 0); }
                }
            }
        }
        foreach (self::orders() as $od) {
            if (in_array((string) ($od['status'] ?? ''), ['已发货', '已闭环', '已关闭'], true)) { continue; }
            foreach ((array) ($od['_subs']['items'] ?? []) as $it) {
                if ((string) ($it['material'] ?? '') === $code) { $backlog += (float) ($it['quantity'] ?? 0); }
            }
        }
        $stockQty = 0.0; $unit = '';
        foreach (self::stocks() as $st) {
            if ((string) ($st['material'] ?? '') === $code) {
                $stockQty += (float) ($st['matlwrhsstkqtyinmatlbaseunit'] ?? 0);
                if ($unit === '') { $unit = (string) ($st['materialbaseunit'] ?? ''); }
            }
        }
        $dyn = [
            'ship_qty_30d' => round($shipQty, 2), 'stock_qty' => round($stockQty, 2), 'stock_unit' => $unit,
            'backlog_qty' => round($backlog, 2),
            'cover_days' => $shipQty > 0 ? round($stockQty / ($shipQty / 30), 1) : ($stockQty > 0 ? 99 : 0),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        self::putDyn((int) $tgt['_id'], $dyn);
        return ['ok' => true, 'code' => $code, 'dyn' => $dyn];
    }

    /** ── 原料动态：库存水位/在途/最近采购/进料合格率 ── */
    public static function refreshRaw(string $code): array
    {
        $tgt = null;
        foreach (self::all('raw_master') as $d) { if ((string) ($d['code'] ?? '') === $code) { $tgt = $d; break; } }
        if (!$tgt) { return ['ok' => false, 'msg' => '原料不存在']; }
        $stockQty = 0.0; $unit = '';
        foreach (self::stocks() as $st) {
            if ((string) ($st['material'] ?? '') === $code) {
                $stockQty += (float) ($st['matlwrhsstkqtyinmatlbaseunit'] ?? 0);
                if ($unit === '') { $unit = (string) ($st['materialbaseunit'] ?? ''); }
            }
        }
        $recvQty = 0.0; $lastPrice = 0.0;
        foreach (self::matdocs() as $md) {
            if (strpos((string) ($md['goodsmovementcode'] ?? ''), '101') === 0) {
                foreach ((array) ($md['_subs']['items'] ?? []) as $it) {
                    if ((string) ($it['material'] ?? '') === $code) { $recvQty += (float) ($it['quantity'] ?? 0); }
                }
            }
        }
        $dyn = [
            'stock_qty' => round($stockQty, 2), 'stock_unit' => $unit,
            'recv_qty_30d' => round($recvQty, 2), 'last_price' => $lastPrice,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        self::putDyn((int) $tgt['_id'], $dyn);
        return ['ok' => true, 'code' => $code, 'dyn' => $dyn];
    }

    /** ── 供应商动态：到货合格率/采购额 ── */
    public static function refreshSupplier(string $code): array
    {
        $tgt = null;
        foreach (self::all('sup_master') as $d) { if ((string) ($d['code'] ?? '') === $code) { $tgt = $d; break; } }
        if (!$tgt) { return ['ok' => false, 'msg' => '供应商不存在']; }
        $dyn = ['otd_rate' => 0, 'quality_rate' => 0, 'purchase_amt' => 0, 'updated_at' => date('Y-m-d H:i:s')];
        self::putDyn((int) $tgt['_id'], $dyn);
        return ['ok' => true, 'code' => $code, 'dyn' => $dyn];
    }

    /** ── 全量刷新（每日 job）── */
    public static function refreshAll(): array
    {
        $r = ['customer' => 0, 'product' => 0, 'raw' => 0, 'supplier' => 0, 'formula' => 0, 'equip' => 0, 'line' => 0];
        foreach (self::all('cus_master') as $d) { $c = (string) ($d['code'] ?? ''); if ($c !== '') { self::refreshCustomer($c); $r['customer']++; } }
        foreach (self::all('prod_master') as $d) { $c = (string) ($d['code'] ?? ''); if ($c !== '') { self::refreshProduct($c); $r['product']++; } }
        foreach (self::all('raw_master') as $d) { $c = (string) ($d['code'] ?? ''); if ($c !== '') { self::refreshRaw($c); $r['raw']++; } }
        foreach (self::all('sup_master') as $d) { $c = (string) ($d['code'] ?? ''); if ($c !== '') { self::refreshSupplier($c); $r['supplier']++; } }
        foreach (self::all('frm_master') as $d) { $c = (string) ($d['code'] ?? ''); if ($c !== '') { self::refreshFormula($c); $r['formula']++; } }
        foreach (self::all('equ_master') as $d) { $c = (string) ($d['code'] ?? ''); if ($c !== '') { self::refreshEquip($c); $r['equip']++; } }
        foreach (self::all('line_master') as $d) { $c = (string) ($d['code'] ?? ''); if ($c !== '') { self::refreshLine($c); $r['line']++; } }
        return ['ok' => true, 'msg' => '动态指标全量刷新完成', 'counts' => $r];
    }

    /** ── AI 注入文本：主数据动态摘要（实体+编码 → 一句话活状态）── */
    public static function dynText(string $entity, string $code): string
    {
        foreach (self::all($entity) as $d) {
            if ((string) ($d['code'] ?? '') !== $code && (string) ($d['erp_code'] ?? '') !== $code) { continue; }
            $dyn = $d['_dyn'] ?? [];
            if (!$dyn) { return ''; }
            $s = [];
            if ($entity === 'cus_master') {
                $s[] = '信用占用' . ($dyn['credit_occupy'] ?? 0) . '%';
                $s[] = '近30天订单' . ($dyn['order_cnt_30d'] ?? 0) . '单¥' . ($dyn['order_amt_30d'] ?? 0);
                $s[] = '履约率' . ($dyn['fulfill_rate'] ?? 0) . '%';
                if (($dyn['last_order_date'] ?? '') !== '') { $s[] = '最近下单' . $dyn['last_order_date']; }
            } elseif ($entity === 'prod_master') {
                $s[] = '近30天发货' . ($dyn['ship_qty_30d'] ?? 0) . ($dyn['stock_unit'] ?? '');
                $s[] = '当前库存' . ($dyn['stock_qty'] ?? 0) . ($dyn['stock_unit'] ?? '');
                $s[] = '可售' . ($dyn['cover_days'] ?? 0) . '天';
                $s[] = '在手订单' . ($dyn['backlog_qty'] ?? 0) . ($dyn['stock_unit'] ?? '');
            } elseif ($entity === 'raw_master') {
                $s[] = '库存' . ($dyn['stock_qty'] ?? 0) . ($dyn['stock_unit'] ?? '');
                $s[] = '近30天收货' . ($dyn['recv_qty_30d'] ?? 0) . ($dyn['stock_unit'] ?? '');
            } elseif ($entity === 'frm_master') {
                $s[] = '累计投产' . ($dyn['mo_count'] ?? 0) . '次';
                $s[] = '原料成本约' . ($dyn['material_cost_approx'] ?? 0);
                $s[] = '良率' . ($dyn['yield_rate'] ?? 100) . '%';
            } elseif ($entity === 'equ_master') {
                $s[] = '状态' . ($dyn['status'] ?? '正常');
                $s[] = '7天稼动率' . ($dyn['utilization_7d'] ?? 0) . '%';
                $s[] = '30天故障' . ($dyn['fault_count_30d'] ?? 0) . '次';
            } elseif ($entity === 'line_master') {
                $s[] = '今日产量' . ($dyn['today_output'] ?? 0);
                $s[] = '达成率' . ($dyn['achieve_rate'] ?? 0) . '%';
            } elseif ($entity === 'sup_master') {
                $s[] = 'OTD' . ($dyn['otd_rate'] ?? 0) . '%';
                $s[] = '质量' . ($dyn['quality_rate'] ?? 0) . '%';
            }
            $s[] = '更新' . (string) ($dyn['updated_at'] ?? '');
            return implode('，', $s);
        }
        return '';
    }
    /** ── 配方动态：投产次数/原料成本/良率 ── */
    public static function refreshFormula(string $code): array
    {
        $tgt = null;
        foreach (self::all('frm_master') as $d) { if ((string) ($d['code'] ?? '') === $code) { $tgt = $d; break; } }
        if (!$tgt) { return ['ok' => false, 'msg' => '配方不存在']; }
        $prod = (string) ($tgt['product_code'] ?? '');
        $moCnt = 0;
        foreach (self::all('prod_order') as $od) {
            if ($prod !== '' && (string) ($od['material'] ?? '') === $prod) { $moCnt++; }
        }
        $cost = 0.0;
        foreach ((array) ($tgt['_subs']['components'] ?? []) as $c) { $cost += (float) ($c['comp_qty'] ?? 0); }
        $dyn = ['mo_count' => $moCnt, 'material_cost_approx' => round($cost, 2),
            'yield_rate' => (string) ($tgt['yield_rate'] ?? 100), 'version_count' => 1,
            'updated_at' => date('Y-m-d H:i:s')];
        self::putDyn((int) $tgt['_id'], $dyn);
        return ['ok' => true, 'code' => $code, 'dyn' => $dyn];
    }

    /** ── 设备动态：运行状态/稼动率占位（接实时信号后补全）── */
    public static function refreshEquip(string $code): array
    {
        $tgt = null;
        foreach (self::all('equ_master') as $d) { if ((string) ($d['code'] ?? '') === $code) { $tgt = $d; break; } }
        if (!$tgt) { return ['ok' => false, 'msg' => '设备不存在']; }
        $dyn = ['status' => (string) ($tgt['status'] ?? '正常'), 'utilization_7d' => 0,
            'fault_count_30d' => 0, 'maintenance_due' => '',
            'updated_at' => date('Y-m-d H:i:s')];
        self::putDyn((int) $tgt['_id'], $dyn);
        return ['ok' => true, 'code' => $code, 'dyn' => $dyn];
    }

    /** ── 产线动态：今日产量/达成率/在制品 ── */
    public static function refreshLine(string $code): array
    {
        $tgt = null;
        foreach (self::all('line_master') as $d) { if ((string) ($d['code'] ?? '') === $code) { $tgt = $d; break; } }
        if (!$tgt) { return ['ok' => false, 'msg' => '产线不存在']; }
        $dyn = ['today_output' => 0, 'achieve_rate' => 0, 'wip_qty' => 0,
            'stop_reason' => '', 'updated_at' => date('Y-m-d H:i:s')];
        self::putDyn((int) $tgt['_id'], $dyn);
        return ['ok' => true, 'code' => $code, 'dyn' => $dyn];
    }

    /** ── 分类本体动态：资源数/近30天活跃度/关联单据金额 ── */
    public static function refreshCategory(string $catCode): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, category_name, resource_domain FROM cat_category WHERE category_code=?');
        $st->execute([$catCode]);
        $cat = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cat) { return ['ok' => false, 'msg' => '分类不存在']; }
        $resCnt = 0; $recentUse = 0;
        $dom = (string) ($cat['resource_domain'] ?? '');
        $entities = ['ITEM' => ['raw_master', 'pkg_master', 'wip_master', 'prod_master'], 'ORG' => ['cus_master', 'sup_master']];
        foreach (($entities[$dom] ?? []) as $ent) {
            foreach (self::all($ent) as $d) {
                if ((string) ($d['resource_category'] ?? '') === $catCode) {
                    $resCnt++;
                    if (strpos((string) ($d['created_at'] ?? ''), date('Y-m')) !== false) { $recentUse++; }
                }
            }
        }
        $dyn = ['resource_count' => $resCnt, 'recent_use_30d' => $recentUse,
            'updated_at' => date('Y-m-d H:i:s')];
        $pdo->prepare('UPDATE cat_category SET description=? WHERE id=?')->execute(
            [json_encode($dyn, JSON_UNESCAPED_UNICODE), (int) $cat['id']]);
        return ['ok' => true, 'code' => $catCode, 'dyn' => $dyn];
    }


    /** ── AI 推演预警层：从"查数"到"预判"（库存/信用/缺料/履约）── */
    public static function alerts(): array
    {
        $warns = [];
        /* 产品库存预警：可售 < 3 天 */
        foreach (self::all('prod_master') as $d) {
            $dyn = $d['_dyn'] ?? [];
            $cover = (float) ($dyn['cover_days'] ?? 0);
            $stock = (float) ($dyn['stock_qty'] ?? 0);
            if ($stock > 0 && $cover < 3) {
                $warns[] = ['level' => 'warning', 'type' => '库存预警', 'target' => '产品 ' . (string) ($d['code'] ?? ''),
                    'name' => (string) ($d['name'] ?? ''), 'msg' => '库存仅可售 ' . $cover . ' 天（当前 ' . $stock . ' ' . (string) ($dyn['stock_unit'] ?? '') . '），建议补产/补货'];
            }
            if ($stock <= 0 && ((float) ($dyn['ship_qty_30d'] ?? 0)) > 0) {
                $warns[] = ['level' => 'danger', 'type' => '缺货预警', 'target' => '产品 ' . (string) ($d['code'] ?? ''),
                    'name' => (string) ($d['name'] ?? ''), 'msg' => '库存为 0 但近30天有出货（' . (string) ($dyn['ship_qty_30d'] ?? 0) . '），已断货'];
            }
        }
        /* 客户信用预警：占用 > 80% */
        foreach (self::all('cus_master') as $d) {
            $dyn = $d['_dyn'] ?? [];
            $occ = (float) ($dyn['credit_occupy'] ?? 0);
            if ($occ >= 80) {
                $warns[] = ['level' => 'danger', 'type' => '信用风险', 'target' => '客户 ' . (string) ($d['code'] ?? ''),
                    'name' => (string) ($d['name'] ?? ''), 'msg' => '信用占用 ' . $occ . '%，建议关注回款或冻结额度'];
            }
        }
        /* 原料缺料预警：库存 < 30 且近30天有收货（有消耗） */
        foreach (self::all('raw_master') as $d) {
            $dyn = $d['_dyn'] ?? [];
            $stock = (float) ($dyn['stock_qty'] ?? 0);
            $recv = (float) ($dyn['recv_qty_30d'] ?? 0);
            if ($stock < 30 && $recv > 0) {
                $warns[] = ['level' => 'warning', 'type' => '原料低位', 'target' => '原料 ' . (string) ($d['code'] ?? ''),
                    'name' => (string) ($d['name'] ?? ''), 'msg' => '库存 ' . $stock . ' ' . (string) ($dyn['stock_unit'] ?? '') . '（近30天收货 ' . $recv . '），建议补货'];
            }
        }
        return ['ok' => true, 'total' => count($warns), 'warns' => array_slice($warns, 0, 20)];
    }

    /** 预警注入文本（AI 用） */
    public static function alertsText(): string
    {
        $a = self::alerts();
        if (!$a['warns']) { return '当前无预警（库存/信用/原料均正常）'; }
        $s = '【系统预警】';
        foreach ($a['warns'] as $w) { $s .= $w['msg'] . '；'; }
        return $s;
    }
}
