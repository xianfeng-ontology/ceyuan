<?php
/* ═══════════════════════════════════════════════════════════
 * 👤 SubjectProfileService · 外部主体模型 v1（纠偏L3 · 战略复盘五）
 * 2026-10-24 · 基如山位
 * 为什么：文章"两个世界模型"——主观世界模型（客户/供应商是谁、会怎么反应）我们几乎空白。
 * 做法：只用平台真实单据做**规则特征**（不训练、不标签沼泽）：订单/金额/交期/信用/质量预警/投诉。
 * 铁律：只读；特征必须带"数据依据"（条数），数据不足明说，不编造风险分。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class SubjectProfileService
{
    /** @param string $type customer|supplier @param string $key 名称或编码 */
    public static function profile(string $type, string $key): array
    {
        $type = strtolower($type);
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'error' => '缺少 key（客户/供应商名称或编码）']; }
        if (!in_array($type, ['customer', 'supplier'], true)) { return ['ok' => false, 'error' => 'type 须为 customer|supplier']; }
        $pdo = Database::pdo();
        $f = ['order_count' => 0, 'order_amount' => 0.0, 'avg_amount' => 0.0, 'late_count' => 0, 'alert_count' => 0, 'complaint_count' => 0, 'credit_ratio' => null];
        $basis = [];
        $like = '%' . $key . '%';

        if ($type === 'customer') {
            /* 订单：sales_order 的客户字段 soldtoparty / soldtoparty 或 name 含 key */
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='sales_order'");
            $st->execute();
            $n = 0; $sum = 0.0;
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dj) {
                $d = json_decode((string) $dj, true) ?: [];
                $who = (string) ($d['soldtoparty'] ?? ($d['soldToParty'] ?? ($d['customer'] ?? '')));
                if ($who !== '' && mb_stripos($who, $key) !== false) { $n++; $sum += (float) ($d['totalnetamount'] ?? 0); }
            }
            $f['order_count'] = $n; $f['order_amount'] = round($sum, 2); $f['avg_amount'] = $n > 0 ? round($sum / $n, 2) : 0.0;
            $basis['sales_order'] = $n;
            /* 交期：delivery_order 中客户匹配且交期已过 */
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='delivery_order'");
            $st->execute();
            $late = 0; $dn = 0;
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dj) {
                $d = json_decode((string) $dj, true) ?: [];
                $who = (string) ($d['soldtoparty'] ?? ($d['customer'] ?? ''));
                if ($who === '' || mb_stripos($who, $key) === false) { continue; }
                $dn++;
                $dd = (string) ($d['deliverydate'] ?? '');
                if ($dd !== '' && $dd < date('Y-m-d')) { $late++; }
            }
            $f['late_count'] = $late; $basis['delivery_order'] = $dn;
            /* 信用：cus_master 信用使用率 */
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='cus_master'");
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dj) {
                $d = json_decode((string) $dj, true) ?: [];
                $who = (string) ($d['name'] ?? ($d['short_name'] ?? ''));
                if ($who === '' || mb_stripos($who, $key) === false) { continue; }
                $limit = (float) ($d['credit_limit'] ?? 0); $used = (float) ($d['credit_used'] ?? 0);
                if ($limit > 0) { $f['credit_ratio'] = round($used / $limit, 3); }
                $basis['cus_master'] = 1;
                break;
            }
            /* 投诉（本地库） */
            $f['complaint_count'] = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='cus_complaint' AND data_json LIKE " . $pdo->quote($like))->fetchColumn();
            $basis['cus_complaint'] = $f['complaint_count'];
        } else {
            /* 供应商：purchase_order 的 supplier 字段 */
            $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='purchase_order'");
            $st->execute();
            $n = 0; $sum = 0.0; $late = 0;
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dj) {
                $d = json_decode((string) $dj, true) ?: [];
                $who = (string) ($d['supplier'] ?? '');
                if ($who === '' || mb_stripos($who, $key) === false) { continue; }
                $n++; $sum += (float) ($d['amount'] ?? 0);
                $ed = (string) ($d['expected_date'] ?? ($d['expecteddate'] ?? ''));
                if ($ed !== '' && $ed < date('Y-m-d')) { $late++; }
            }
            $f['order_count'] = $n; $f['order_amount'] = round($sum, 2); $f['avg_amount'] = $n > 0 ? round($sum / $n, 2) : 0.0;
            $f['late_count'] = $late; $basis['purchase_order'] = $n;
            /* 质量预警（智味只读）：ref_name 含供应商名 */
            try {
                $zw = new PDO('sqlite:D:/wnmp/WWW/zhiwei/data/zhiwei.db');
                $st2 = $zw->prepare("SELECT COUNT(*) FROM quality_alert WHERE ref_name LIKE ? OR title LIKE ?");
                $st2->execute([$like, $like]);
                $f['alert_count'] = (int) $st2->fetchColumn();
            } catch (Throwable $e) { $f['alert_count'] = -1; }
            $basis['quality_alert'] = $f['alert_count'];
        }

        /* 规则化风险标签（阈值透明，可配置化后再抽到 sys_config） */
        $flags = [];
        if ($type === 'customer') {
            if ($f['credit_ratio'] !== null && $f['credit_ratio'] >= 0.8) { $flags[] = '信用使用率≥80%'; }
            if ($f['late_count'] > 0) { $flags[] = '存在交期已过记录 ' . $f['late_count'] . ' 条'; }
            if ($f['complaint_count'] > 0) { $flags[] = '有投诉记录 ' . $f['complaint_count'] . ' 条'; }
        } else {
            if ($f['alert_count'] > 0) { $flags[] = '质量预警 ' . $f['alert_count'] . ' 条'; }
            if ($f['late_count'] > 0) { $flags[] = '采购交期已过 ' . $f['late_count'] . ' 条'; }
        }
        $enough = ($type === 'customer' ? $f['order_count'] : $f['order_count']) >= 3;
        return ['ok' => true, 'type' => $type, 'key' => $key, 'features' => $f, 'basis' => $basis,
            'flags' => $flags, 'confidence' => $enough ? 'medium' : 'low（数据不足 3 单，仅作参考）',
            'note' => '规则特征（未训练模型）；阈值需业务确认后配置化', 'generated_at' => date('Y-m-d H:i:s')];
    }
}
