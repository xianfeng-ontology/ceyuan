<?php
/* ═══════════════════════════════════════════════════════════
 * 📚 KnowledgePilotService · 知识萃取第一性（纠偏O1–O5 · 战略复盘八）
 * 2026-10-24 · 基如山位
 * 原则：先问题后经验；先班组后全公司；先流程后系统；先四指标后文档数。
 * 铁律：AI 只出草稿（采集转写→知识点草稿；测验自动判分）；人确认才入库。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class KnowledgePilotService
{
    public static function qKey(string $q): string
    {
        return mb_strtoupper(preg_replace('/[\s，。？！?？、：:；;（）()]+/u', '', trim($q)));
    }

    /* O1 问题库：新增（同问题累计频次） */
    public static function addQuestion(array $d): array
    {
        $q = trim((string) ($d['question'] ?? ''));
        if ($q === '') { return ['ok' => false, 'error' => 'question 必填']; }
        $k = self::qKey($q);
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, freq FROM nh_questions WHERE q_key=?");
        $st->execute([$k]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $pdo->prepare("UPDATE nh_questions SET freq=freq+1, asked_at=?, hit_by_kb=MAX(hit_by_kb,?), still_ask_master=MAX(still_ask_master,?) WHERE id=?")
                ->execute([date('Y-m-d H:i:s'), !empty($d['hit_by_kb']) ? 1 : 0, !empty($d['still_ask_master']) ? 1 : 0, (int) $row['id']]);
            return ['ok' => true, 'deduped' => true, 'id' => (int) $row['id']];
        }
        $pdo->prepare("INSERT INTO nh_questions (question,q_key,source,asked_by,asked_at,freq,ref_answer,ref_source,hit_by_kb,still_ask_master,tags,note,created_at) VALUES (?,?,?,?,?,1,?,?,?,?,?,?,?)")
            ->execute([$q, $k, (string) ($d['source'] ?? 'manual'), (string) ($d['asked_by'] ?? ''), date('Y-m-d H:i:s'),
                (string) ($d['ref_answer'] ?? ''), (string) ($d['ref_source'] ?? ''), !empty($d['hit_by_kb']) ? 1 : 0,
                !empty($d['still_ask_master']) ? 1 : 0, (string) ($d['tags'] ?? ''), (string) ($d['note'] ?? ''), date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    /* O1 帕累托：按频次排序 + 累计占比（前 30 问覆盖 80% 是判据） */
    public static function pareto(int $n = 30): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT id,question,freq,source,hit_by_kb,still_ask_master FROM nh_questions ORDER BY freq DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $total = 0; foreach ($rows as $r) { $total += (int) $r['freq']; }
        $out = []; $cum = 0;
        foreach (array_slice($rows, 0, $n) as $i => $r) {
            $cum += (int) $r['freq'];
            $out[] = ['rank' => $i + 1, 'id' => (int) $r['id'], 'question' => $r['question'], 'freq' => (int) $r['freq'],
                'cum_pct' => $total > 0 ? round($cum / $total * 100, 1) : 0, 'source' => $r['source'],
                'hit_by_kb' => (int) $r['hit_by_kb'], 'still_ask_master' => (int) $r['still_ask_master']];
        }
        return ['ok' => true, 'total_freq' => $total, 'top' => $out,
            'coverage' => $total > 0 ? round(array_sum(array_column($out, 'freq')) / $total * 100, 1) : 0.0,
            'definition' => '帕累托：按提问频次降序；前 N 问累计占比（目标：前 30 问覆盖 80%）'];
    }

    /* O2 默会采集：转写 → 知识点草稿（规则：含现场信号词的句子即候选） */
    public static function addCapture(array $d, string $user): array
    {
        $transcript = trim((string) ($d['transcript'] ?? ''));
        $master = trim((string) ($d['master_name'] ?? ''));
        if ($transcript === '' || $master === '') { return ['ok' => false, 'error' => 'master_name 与 transcript 必填']; }
        $signals = ['温度', '颜色', '气泡', '火候', '时间', '手感', '闻', '声音', '黏', '稠', '泡沫', '转小火', '大火', '湿度'];
        $sentences = preg_split('/(?<=[。！？；])/u', $transcript) ?: [];
        $drafts = [];
        foreach ($sentences as $s) {
            $s = trim($s);
            if ($s === '') { continue; }
            foreach ($signals as $sig) {
                if (mb_strpos($s, $sig) !== false) {
                    $drafts[] = ['draft' => $s, 'signal' => $sig, 'status' => 'draft'];
                    break;
                }
            }
        }
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO capture_sessions (master_name,process,media_path,transcript,drafts,status,created_at) VALUES (?,?,?,?,?, 'draft', ?)")
            ->execute([$master, (string) ($d['process'] ?? ''), (string) ($d['media_path'] ?? ''), $transcript,
                json_encode($drafts, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'drafts' => $drafts, 'count' => count($drafts),
            'note' => 'AI 只出草稿；须人工确认后写入知识库'];
    }

    /* O5 查询闭环：记录一次查询是否命中；命中后是否仍问师傅 */
    public static function logQuery(array $d): array
    {
        $q = trim((string) ($d['question'] ?? ''));
        if ($q === '') { return ['ok' => false, 'error' => 'question 必填']; }
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO kb_query_log (question,q_key,asked_by,matched_doc,hit,re_asked,at) VALUES (?,?,?,?,?,?,?)")
            ->execute([$q, self::qKey($q), (string) ($d['asked_by'] ?? ''), (int) ($d['matched_doc'] ?? 0),
                !empty($d['hit']) ? 1 : 0, !empty($d['re_asked']) ? 1 : 0, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    /* O4 入职测验：抽 10 题，按参考答案关键词判分（80 分通过） */
    public static function submitQuiz(string $user, array $answers): array
    {
        $pdo = Database::pdo();
        $qs = $pdo->query("SELECT id,question,ref_answer FROM nh_questions WHERE ref_answer<>'' ORDER BY freq DESC, id ASC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        if (!$qs) { return ['ok' => false, 'error' => '题库无参考答案，先补 ref_answer']; }
        $correct = 0; $detail = [];
        foreach ($qs as $q) {
            $ans = trim((string) ($answers[$q['id']] ?? ''));
            $kw = preg_split('/[，,、]/u', (string) $q['ref_answer']) ?: [];
            $hit = 0; $need = max(1, count($kw));
            foreach ($kw as $k) { if ($k !== '' && mb_strpos($ans, trim($k)) !== false) { $hit++; } }
            $ok = $ans !== '' && ($hit / $need) >= 0.5;
            if ($ok) { $correct++; }
            $detail[] = ['id' => (int) $q['id'], 'question' => $q['question'], 'answer' => $ans, 'ok' => $ok];
        }
        $score = round($correct / count($qs) * 100, 1);
        $passed = $score >= 80 ? 1 : 0;
        $pdo->prepare("INSERT INTO nh_quiz_attempts (user_name,score,passed,total,correct,detail,at) VALUES (?,?,?,?,?,?,?)")
            ->execute([$user, $score, $passed, count($qs), $correct, json_encode($detail, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s')]);
        return ['ok' => true, 'score' => $score, 'passed' => (bool) $passed, 'correct' => $correct, 'total' => count($qs), 'detail' => $detail];
    }

    /* O3 班组试点状态 */
    public static function pilot(): array
    {
        $pdo = Database::pdo();
        $row = $pdo->query("SELECT * FROM kb_pilot ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => true, 'pilot' => null]; }
        $days = max(0, (int) floor((time() - strtotime((string) $row['start_at'])) / 86400));
        $row['days_elapsed'] = $days;
        $row['baseline'] = json_decode((string) $row['baseline_json'], true) ?: [];
        $row['questions'] = (int) $pdo->query('SELECT COUNT(*) FROM nh_questions')->fetchColumn();
        return ['ok' => true, 'pilot' => $row, 'definition' => '最小班组：2 师傅 + 10 新人 × 30 问 × 1 个月；达标再复制'];
    }

    /* O3/O5 四指标（缺数据明说，不编） */
    public static function metrics(): array
    {
        $pdo = Database::pdo();
        $totalQ = (int) $pdo->query("SELECT COUNT(*) FROM nh_questions")->fetchColumn();
        $still = (int) $pdo->query("SELECT COUNT(*) FROM nh_questions WHERE still_ask_master=1")->fetchColumn();
        $hitRows = (int) $pdo->query("SELECT COUNT(*) FROM kb_query_log")->fetchColumn();
        $hitOk = (int) $pdo->query("SELECT COUNT(*) FROM kb_query_log WHERE hit=1")->fetchColumn();
        $reAsk = (int) $pdo->query("SELECT COUNT(*) FROM kb_query_log WHERE re_asked=1")->fetchColumn();
        $thisMonth = date('Y-m');
        $newThisMonth = (int) $pdo->query("SELECT COUNT(*) FROM nh_questions WHERE created_at LIKE '" . $thisMonth . "%'")->fetchColumn();
        $monthlyUpdate = $totalQ > 0 ? round($newThisMonth / $totalQ * 100, 1) : 0.0;
        $latestQuiz = $pdo->query("SELECT user_name,score,passed,at FROM nh_quiz_attempts ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return ['ok' => true,
            'ask_master_freq' => ['value' => $totalQ > 0 ? round($still / max(1, $totalQ) * 100, 1) : 0, 'unit' => '%',
                'raw' => $still . '/' . $totalQ, 'definition' => '仍会问师傅的问题占比（目标：从人均20次/周降到≤5次/周，需按人统计）', 'threshold' => '≤5次/周'],
            'hit_rate' => ['value' => $hitRows > 0 ? round($hitOk / $hitRows * 100, 1) : 0, 'unit' => '%',
                'raw' => $hitOk . '/' . $hitRows, 'definition' => '查询命中率（目标≥80%）', 'threshold' => 80],
            're_ask_rate' => ['value' => $hitRows > 0 ? round($reAsk / $hitRows * 100, 1) : 0, 'unit' => '%',
                'raw' => $reAsk . '/' . $hitRows, 'definition' => '查后仍问师傅比例（越低越说明命中）'],
            'monthly_update_rate' => ['value' => $monthlyUpdate, 'unit' => '%', 'raw' => $newThisMonth . '/' . $totalQ,
                'definition' => '本月新增问题/总量（目标≥10%）', 'threshold' => 10],
            'ramp_days' => ['value' => null, 'unit' => '天', 'definition' => '新人独立上岗天数（需人事培训档案，当前无数据源）'],
            'quiz_latest' => $latestQuiz ?: null,
            'generated_at' => date('Y-m-d H:i:s')];
    }
}
