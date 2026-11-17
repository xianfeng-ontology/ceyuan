<?php
/* 💰 ValueService · 避免损失账（纠偏N3 · 战略复盘七）
 * 原则：只记"避免的损失"（钱），不记"省人天"；必须有证据与基准线；可对财务科目。
 * 铁律：AI 只读汇总；录入须带 evidence（哪张单/哪条预警/哪个决策）与 baseline（不做会怎样）。
 */
require_once __DIR__ . '/Config.php';

class ValueService
{
    public static function record(array $d, string $user): array
    {
        $cat = trim((string) ($d['category'] ?? ''));
        $amount = (float) ($d['amount'] ?? 0);
        $evidence = trim((string) ($d['evidence'] ?? ''));
        $baseline = trim((string) ($d['baseline'] ?? ''));
        if ($cat === '' || $amount <= 0) { return ['ok' => false, 'error' => 'category 与 amount(>0) 必填']; }
        if ($evidence === '') { return ['ok' => false, 'error' => 'evidence 必填（哪张单/哪条预警/哪个决策）']; }
        if ($baseline === '') { return ['ok' => false, 'error' => 'baseline 必填（不做会怎样，才能算避免的损失）']; }
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO value_records (category,amount,currency,chain,evidence,baseline,finance_account,recorded_by,period,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$cat, $amount, (string) ($d['currency'] ?? 'CNY'), (string) ($d['chain'] ?? ''), $evidence, $baseline,
                (string) ($d['finance_account'] ?? ''), $user, (string) ($d['period'] ?? date('Y-m')), date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    public static function summary(string $period = ''): array
    {
        $pdo = Database::pdo();
        $where = $period !== '' ? ' WHERE period=' . $pdo->quote($period) : '';
        $rows = $pdo->query("SELECT * FROM value_records" . $where . " ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        $total = 0.0; $byCat = []; $byChain = [];
        foreach ($rows as $r) {
            $total += (float) $r['amount'];
            $byCat[$r['category']] = ($byCat[$r['category']] ?? 0) + (float) $r['amount'];
            if ($r['chain'] !== '') { $byChain[$r['chain']] = ($byChain[$r['chain']] ?? 0) + (float) $r['amount']; }
        }
        return ['ok' => true, 'period' => $period, 'count' => count($rows), 'total_amount' => round($total, 2),
            'by_category' => $byCat, 'by_chain' => $byChain, 'records' => $rows,
            'definition' => '避免损失(元)=因 Agent 提前发现/拦截而避免的报废/退货/停线/逾期金额；须有 evidence+baseline'];
    }
}
