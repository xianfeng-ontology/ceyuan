<?php
/* ═══════════════════════════════════════════════════════════
 * 💰 QuoteService · 非标报价初稿（B1–B3 · 任务重写书）
 * 2026-10-24 · 基如山位
 * 铁律：AI 只出初稿（硬规则计算），人确认才对外；永不自动报价；
 *      价格/折扣/工时只来自规则表或源数据，LLM 不自悟。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class QuoteService
{
    private static function rule(string $key, string $scope = 'default', float $def = 0): float
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT value FROM quote_rule WHERE rule_key=? AND scope=? AND enabled=1 ORDER BY id DESC LIMIT 1");
        $st->execute([$key, $scope]);
        $v = $st->fetchColumn();
        if ($v === false && $scope !== 'default') { return self::rule($key, 'default', $def); }
        return $v === false ? $def : (float) $v;
    }

    private static function rate(string $item, float $def = 0): float
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT value FROM cost_rate WHERE item=? AND enabled=1 ORDER BY id DESC LIMIT 1");
        $st->execute([$item]);
        $v = $st->fetchColumn();
        return $v === false ? $def : (float) $v;
    }

    /** 原料单价：优先 prod_master.standard_price；否则按采购历史均价；否则按分组示例价（标注） */
    public static function materialPrice(string $codeOrName): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, data_json FROM generic_records WHERE entity='prod_master' AND (json_extract(data_json,'$.code')=? OR json_extract(data_json,'$.name')=?) LIMIT 1");
        $st->execute([$codeOrName, $codeOrName]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return ['price' => 0.0, 'source' => 'not_found']; }
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if (!empty($d['standard_price'])) { return ['price' => (float) $d['standard_price'], 'source' => 'prod_master.standard_price', 'id' => (int) $r['id']]; }
        if (!empty($d['_demo_price'])) { return ['price' => (float) $d['_demo_price'], 'source' => 'demo_price', 'id' => (int) $r['id']]; }
        /* 采购历史均价：purchase_order 里 material 匹配 */
        $st2 = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='purchase_order'");
        $st2->execute();
        $sum = 0.0; $qty = 0.0;
        foreach ($st2->fetchAll(PDO::FETCH_COLUMN) as $dj) {
            $o = json_decode((string) $dj, true) ?: [];
            if ((string) ($o['material'] ?? '') === (string) ($d['name'] ?? $codeOrName)) {
                $sum += (float) ($o['amount'] ?? 0); $qty += (float) ($o['quantity'] ?? 0);
            }
        }
        if ($qty > 0) { return ['price' => round($sum / $qty, 2), 'source' => 'purchase_history_avg', 'id' => (int) $r['id']]; }
        return ['price' => 0.0, 'source' => 'no_price', 'id' => (int) $r['id']];
    }

    /** 相似配方/物料候选（只做候选，不定价） */
    public static function similar(string $request, int $n = 5): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT id, data_json FROM generic_records WHERE entity='prod_master' ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $name = (string) ($d['name'] ?? '');
            if ($name === '') { continue; }
            $score = 0;
            foreach (preg_split('/[\s,，、]+/u', $request) ?: [] as $w) {
                if ($w !== '' && mb_strpos($name, $w) !== false) { $score += 2; }
            }
            if ($score > 0) { $out[] = ['id' => (int) $r['id'], 'name' => $name, 'score' => $score, 'group' => $d['materialgroup'] ?? '']; }
        }
        usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($out, 0, $n);
    }

    /** 生成报价初稿（硬规则；不写业务库；只写 quote_draft） */
    public static function draft(array $d, string $user): array
    {
        $t0 = microtime(true);
        $customer = trim((string) ($d['customer'] ?? ''));
        $level = trim((string) ($d['customer_level'] ?? 'C'));
        $request = trim((string) ($d['request'] ?? ''));
        $items = (array) ($d['items'] ?? []);   // [{name, qty}]
        if ($items === [] && $request === '') { return ['ok' => false, 'error' => 'items 或 request 必填']; }
        if ($items === []) {
            /* 无明细时：从相似候选自动挑最多 4 个（标注需人确认） */
            $sim = self::similar($request, 4);
            $items = array_map(fn($s) => ['name' => $s['name'], 'qty' => 10], $sim);
        }
        $pdo = Database::pdo();
        $rules = [];
        $lines = [];
        $material = 0.0;
        foreach ($items as $it) {
            $name = (string) ($it['name'] ?? '');
            $qty = (float) ($it['qty'] ?? 0);
            $p = self::materialPrice($name);
            $amt = round($p['price'] * $qty, 2);
            $material += $amt;
            $lines[] = ['type' => 'material', 'name' => $name, 'qty' => $qty, 'unit_price' => $p['price'], 'amount' => $amt, 'price_source' => $p['source']];
            if ($p['source'] === 'demo_price') { $rules[] = '原料价=示例价（demo）:' . $name; }
        }
        $laborHours = (float) ($d['labor_hours'] ?? 2.0);
        $rateHour = self::rate('工时-综合', 80.0);
        $labor = round($laborHours * $rateHour, 2);
        $lines[] = ['type' => 'labor', 'name' => '工时-' . $laborHours . 'h', 'qty' => $laborHours, 'unit_price' => $rateHour, 'amount' => $labor];
        $rules[] = '工时费率=' . $rateHour . '元/h（cost_rate）';
        $lossRate = self::rate('损耗率', 3.0) / 100.0;
        $loss = round(($material + $labor) * $lossRate, 2);
        $lines[] = ['type' => 'loss', 'name' => '损耗', 'rate' => $lossRate * 100, 'amount' => $loss];
        $freight = self::rate('运费', 200.0);
        $lines[] = ['type' => 'freight', 'name' => '运费', 'amount' => $freight];
        $cost = round($material + $labor + $loss + $freight, 2);
        $target = self::rule('target_margin', 'default', 0.25);
        $minMargin = self::rule('min_margin', 'default', 0.15);
        $listPrice = round($cost * (1 + $target), 2);
        $discount = self::rule('customer_discount', $level, 1.0);
        $quote = round($listPrice * $discount, 2);
        $margin = $quote > 0 ? round(($quote - $cost) / $quote, 4) : 0;
        $warn = [];
        if ($margin < $minMargin) { $warn[] = '低于最低毛利线 ' . ($minMargin * 100) . '%（当前 ' . round($margin * 100, 1) . '%）——需审批或改价'; }
        $approvalLine = self::rule('approval_line', 'default', 50000);
        if ($quote >= $approvalLine) { $warn[] = '金额≥审批线 ' . $approvalLine . ' 元——须经理审批'; }
        $rules[] = '目标毛利=' . ($target * 100) . '%（quote_rule）';
        $rules[] = '客户等级 ' . $level . ' 折扣=' . $discount . '（quote_rule）';
        $rules[] = '最低毛利=' . ($minMargin * 100) . '%（quote_rule）';
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $pdo->prepare("INSERT INTO quote_draft (customer,customer_level,request,items_json,cost_total,list_price,quote_price,margin,rules_json,status,gen_ms,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?, 'draft', ?,?,?)")
            ->execute([$customer, $level, $request, json_encode(['items' => $lines], JSON_UNESCAPED_UNICODE), $cost, $listPrice, $quote, $margin,
                json_encode(['rules' => $rules, 'warnings' => $warn], JSON_UNESCAPED_UNICODE), $ms, $user, date('Y-m-d H:i:s')]);
        $newId = (int) $pdo->lastInsertId();
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('quote_draft', 'quote_draft', $newId, '生成报价初稿：' . $customer . '｜' . $request . '｜初稿价 ' . $quote, ['app_code' => 'BZ09']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'id' => $newId, 'gen_ms' => $ms,
            'items' => $lines, 'cost_total' => $cost, 'list_price' => $listPrice, 'quote_price' => $quote,
            'margin' => $margin, 'rules' => $rules, 'warnings' => $warn,
            'gate' => 'draft——须成本会计确认后才能对外'];
    }

    /** B2 人工确认闸：确认/驳回 + 记录最终价与偏差 */
    public static function confirm(int $id, array $d, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM quote_draft WHERE id=?'); $st->execute([$id]);
        $q = $st->fetch(PDO::FETCH_ASSOC);
        if (!$q) { return ['ok' => false, 'error' => '报价不存在']; }
        if ($q['status'] !== 'draft') { return ['ok' => false, 'error' => '状态非 draft']; }
        $action = (string) ($d['action'] ?? 'confirm');
        if ($action === 'reject') {
            $pdo->prepare("UPDATE quote_draft SET status='rejected', confirmed_by=?, confirmed_at=?, deviation_reason=? WHERE id=?")
                ->execute([$user, date('Y-m-d H:i:s'), (string) ($d['reason'] ?? ''), $id]);
            return ['ok' => true, 'status' => 'rejected'];
        }
        $final = (float) ($d['final_price'] ?? $q['quote_price']);
        $dev = (float) $q['quote_price'] > 0 ? round(($final - (float) $q['quote_price']) / (float) $q['quote_price'] * 100, 2) : 0.0;
        $pdo->prepare("UPDATE quote_draft SET status='confirmed', final_price=?, deviation=?, deviation_reason=?, confirmed_by=?, confirmed_at=? WHERE id=?")
            ->execute([$final, $dev, (string) ($d['reason'] ?? ''), $user, date('Y-m-d H:i:s'), $id]);
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('quote_confirm', 'quote_draft', $id, '人工确认报价：最终价 ' . $final . '，偏差 ' . $dev . '%', ['app_code' => 'BZ09']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'status' => 'confirmed', 'final_price' => $final, 'deviation' => $dev];
    }

    /** P2 主管审批（两级：会计确认→主管审批；approved 后才可对外） */
    public static function approve(int $id, string $user, string $note = ''): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM quote_draft WHERE id=?'); $st->execute([$id]);
        $q = $st->fetch(PDO::FETCH_ASSOC);
        if (!$q) { return ['ok' => false, 'error' => '报价不存在']; }
        if ($q['status'] !== 'confirmed') { return ['ok' => false, 'error' => '须先由成本会计确认（当前状态 ' . $q['status'] . '）']; }
        if (trim($note) === '') { return ['ok' => false, 'error' => '审批意见必填']; }
        $pdo->prepare("UPDATE quote_draft SET status='approved', approved_by=?, approved_at=?, approve_note=? WHERE id=?")
            ->execute([$user, date('Y-m-d H:i:s'), $note, $id]);
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('quote_approve', 'quote_draft', $id, '主管审批报价：' . $user . '｜' . $note, ['app_code' => 'BZ09']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'status' => 'approved'];
    }

    /** B3 偏差分布（目标 |偏差|≤10%） */
    public static function deviationStats(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT deviation FROM quote_draft WHERE status='confirmed' AND deviation IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        $vals = array_map('abs', array_map('floatval', $rows));
        sort($vals);
        $n = count($vals);
        $pct = function (float $q) use ($vals, $n) { return $n ? round($vals[(int) floor(($n - 1) * $q)], 2) : null; };
        return ['ok' => true, 'confirmed' => $n, 'p50_abs' => $pct(0.5), 'p90_abs' => $pct(0.9),
            'within_10' => $n ? round(count(array_filter($vals, fn($v) => $v <= 10)) / $n * 100, 1) : 0.0,
            'definition' => '|最终价-初稿价|/初稿价；目标 P90≤10%', 'samples' => $vals];
    }

    public static function listDrafts(int $limit = 30): array
    {
        $pdo = Database::pdo();
        return ['ok' => true, 'drafts' => $pdo->query("SELECT id,customer,customer_level,request,cost_total,quote_price,margin,status,final_price,deviation,gen_ms,created_at FROM quote_draft ORDER BY id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** B5 供应商比价表（只列对比，采购经理选；不下单） */
    public static function suppliers(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT supplier,material_group,price_index,pass_rate,lead_days,note FROM supplier_score ORDER BY price_index ASC")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'suppliers' => $rows, 'note' => '仅比价参考；采购经理选择后才走下单流程（永不自动下单）'];
    }

    /* ── Q0/Q3/Q4 场景统计（数据为场景杜撰，source 标明） ── */
    public static function history(int $limit = 20): array
    {
        $pdo = Database::pdo();
        return ['ok' => true, 'quotes' => $pdo->query("SELECT * FROM quote_history ORDER BY quote_date DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC)];
    }

    public static function q0Stats(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM quote_history")->fetchColumn();
        $won = (int) $pdo->query("SELECT COUNT(*) FROM quote_history WHERE status='won'")->fetchColumn();
        $lost = (int) $pdo->query("SELECT COUNT(*) FROM quote_history WHERE status='lost'")->fetchColumn();
        $pending = (int) $pdo->query("SELECT COUNT(*) FROM quote_history WHERE status='pending'")->fetchColumn();
        $avgHours = (float) $pdo->query("SELECT COALESCE(AVG(human_hours),0) FROM quote_history")->fetchColumn();
        $avgMargin = (float) $pdo->query("SELECT COALESCE(AVG(margin_pct),0) FROM quote_history")->fetchColumn();
        $lostReasons = [];
        foreach ($pdo->query("SELECT lost_reason, COUNT(*) n FROM quote_history WHERE status='lost' GROUP BY lost_reason") as $r) { $lostReasons[] = $r; }
        return ['ok' => true, 'total' => $total, 'won' => $won, 'lost' => $lost, 'pending' => $pending,
            'win_rate' => $total > 0 ? round($won / $total * 100, 1) : 0.0,
            'avg_human_hours' => round($avgHours, 2), 'avg_margin' => round($avgMargin * 100, 1),
            'lost_reasons' => $lostReasons,
            'note' => 'Q0 单点证明：赢单率/丢失原因/人工耗时/毛利（source=场景杜撰-20261027）'];
    }

    public static function blindStats(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT * FROM quote_blind_tests ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $n = count($rows); $sysOk = 0; $newbieOk = 0;
        foreach ($rows as $r) { if (abs((float) $r['diff_master_system']) <= 10) { $sysOk++; } if (abs((float) $r['diff_master_newbie']) <= 10) { $newbieOk++; } }
        return ['ok' => true, 'tests' => $rows, 'count' => $n,
            'system_within_10' => $n ? round($sysOk / $n * 100, 1) : 0.0,
            'newbie_within_10' => $n ? round($newbieOk / $n * 100, 1) : 0.0,
            'definition' => '盲测：新人用系统/老师傅各报价，|差|≤10% 算达标（去人治证据）'];
    }

    public static function shadowStats(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT deviation, gen_ms FROM quote_draft WHERE request LIKE '【影子】%' AND status='confirmed'")->fetchAll(PDO::FETCH_ASSOC);
        $vals = array_map(fn($r) => abs((float) $r['deviation']), $rows);
        sort($vals); $n = count($vals);
        $pct = function (float $q) use ($vals, $n) { return $n ? round($vals[(int) floor(($n - 1) * $q)], 2) : null; };
        $within = $n ? round(count(array_filter($vals, fn($v) => $v <= 10)) / $n * 100, 1) : 0.0;
        $avgMs = (float) $pdo->query("SELECT COALESCE(AVG(gen_ms),0) FROM quote_draft WHERE request LIKE '【影子】%'")->fetchColumn();
        return ['ok' => true, 'samples' => $n, 'p50_abs' => $pct(0.5), 'p90_abs' => $pct(0.9),
            'within_10' => $within, 'avg_gen_ms' => (int) $avgMs,
            'human_review_min_est' => 10,
            'note' => '影子：AI 初稿 vs 人工最终价；人工复核时长为场景假设 10 分钟'];
    }
}
