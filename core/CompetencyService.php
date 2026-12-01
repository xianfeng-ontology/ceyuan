<?php
/* ═══════════════════════════════════════════════════════════
 * 📝 CompetencyService · 本体能力问题/验收题（第二篇本体文章 · 差异① · 2026-11-24）
 * ------------------------------------------------------------------
 * 为什么：文章"最好的本体项目都有一套考题"——业务真会问的问题既是需求，
 *        也是验收题；上线后拿同一套题回测，答错先定位数据/映射/权限/规则，
 *        最后才改本体。策元原有 ai_gold_set 是 0/1 拦截标注、meta_capability 是
 *        APP 元能力，均不承担"问题→期望答案→通过率"这一职责，故独立成表。
 * 铁律：
 *   · 全部登录闸（在路由层做）；
 *   · 题目/期望/裁定留痕到人（owner / checked_by），AI 不自报通过；
 *   · 回测只写 pass_rate/runs/last_checked，不改题目本身（状态变了改实例）；
 *   · 100% prepared statement；只读统计不写业务库。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class CompetencyService
{
    /** 列出全部能力题（带通过率概览） */
    public static function list(int $limit = 100): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM onto_competency ORDER BY status DESC, id ASC LIMIT ?');
        $st->execute([$limit]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $active = array_values(array_filter($rows, fn($r) => ($r['status'] ?? '') === 'active'));
        $pass = 0;
        foreach ($active as $r) { if ((float) ($r['pass_rate'] ?? 0) >= 0.8) { $pass++; } }
        return [
            'ok' => true,
            'items' => $rows,
            'stats' => [
                'total' => count($rows),
                'active' => count($active),
                'pass_ge_80' => $pass,
                'pass_rate' => $active ? round($pass * 100 / count($active), 1) : 0.0,
            ],
            'note' => '业务真会问的问题＝需求＝验收题；答错先查数据/映射/权限/规则，最后才改本体。',
        ];
    }

    /** 新增/更新一道能力题（人出题，owner 必填） */
    public static function save(array $d, string $user): array
    {
        $code = trim((string) ($d['code'] ?? ''));
        $question = trim((string) ($d['question'] ?? ''));
        $owner = trim((string) ($d['owner'] ?? $user));
        if ($code === '' || $question === '') {
            return ['ok' => false, 'error' => 'code 与 question 必填'];
        }
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $exists = $pdo->prepare('SELECT id FROM onto_competency WHERE code=?');
        $exists->execute([$code]);
        $id = (int) $exists->fetchColumn();
        $status = in_array(($d['status'] ?? 'draft'), ['draft', 'active'], true) ? (string) $d['status'] : 'draft';
        $params = [
            $question,
            trim((string) ($d['domain'] ?? '')),
            trim((string) ($d['expect'] ?? '')),
            $owner,
            $status,
        ];
        if ($id > 0) {
            $pdo->prepare('UPDATE onto_competency SET question=?,domain=?,expect=?,owner=?,status=?,updated_at=? WHERE id=?')
                ->execute([...$params, $now, $id]);
        } else {
            $pdo->prepare('INSERT INTO onto_competency (code,question,domain,expect,owner,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$code, ...$params, $now, $now]);
            $id = (int) $pdo->lastInsertId();
        }
        self::oplog('save', $id, "能力题保存：{$code}（{$owner}）", $user);
        return ['ok' => true, 'id' => $id, 'code' => $code];
    }

    /** 回测一道题：只写通过率/次数/时间，不改题目定义（人机分工：人裁定） */
    public static function check(int $id, bool $pass, string $failReason, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT runs,pass_rate FROM onto_competency WHERE id=?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => false, 'error' => '题目不存在']; }
        $prevRuns = (int) ($row['runs'] ?? 0);
        $runs = $prevRuns + 1;
        /* pass_rate 存的是百分数(0-100)，还原成通过次数需 ÷100 */
        $okCount = (int) round((float) ($row['pass_rate'] ?? 0) / 100 * $prevRuns);
        if ($pass) { $okCount++; }
        $passRate = round($okCount * 100 / $runs, 1);
        $pdo->prepare('UPDATE onto_competency SET pass_rate=?,runs=?,last_checked=?,updated_at=? WHERE id=?')
            ->execute([$passRate, $runs, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $id]);
        self::oplog('check', $id, "回测 " . ($pass ? 'PASS' : 'FAIL') . ($failReason !== '' ? "（{$failReason}）" : '') . " · 通过率{$passRate}%", $user);
        return ['ok' => true, 'id' => $id, 'pass_rate' => $passRate, 'runs' => $runs];
    }

    /** 删除一道题 */
    public static function delete(int $id, string $user): array
    {
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM onto_competency WHERE id=?')->execute([$id]);
        self::oplog('delete', $id, '能力题删除', $user);
        return ['ok' => true, 'id' => $id];
    }

    /** 失败定位引导：答错时的排查顺序（对应文章"先查数据/映射/权限/规则，最后改本体"） */
    public static function triageGuide(): array
    {
        return [
            'ok' => true,
            'order' => ['数据', '映射', '权限', '规则', '本体'],
            'steps' => [
                '数据' => '事实数据是否缺失/错误（graph_ref / 源系统）',
                '映射' => '概念到真实数据的映射是否对得上（entity_alias / field_mappings）',
                '权限' => '是否被权限闸拦住（viewable / EngineAuth / 风险分级闸）',
                '规则' => '业务规则/指标口径是否失效（decision_trace / MetricService）',
                '本体' => '确认是业务概念本身缺失才改本体（ontology_defs / attr_tpl）',
            ],
        ];
    }

    private static function oplog(string $op, int $id, string $note, string $user): void
    {
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log($op, 'onto_competency', $id, $note . '（' . $user . '）', ['module' => 'onto:competency']);
        } catch (Throwable $e) { /* 留痕失败不阻断主流程 */ }
    }
}
