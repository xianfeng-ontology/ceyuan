<?php
/**
 * MultiHopService · 跨文档两跳检索（批次 B · P1-⑥ · 2026-11-30）
 * 第一跳：关键词命中种子文档 → 取已确认证据中的实体；
 * 第二跳：沿 meta_relation 找关联实体 → 回到 kb_evidence 找别的文档出处。
 * 每跳写 kb_trace；第一跳无命中时显式 unresolved，**不硬编答案**。
 */
/* 依赖加载须在幂等守卫之前（PHP 8.5 final class 提前绑定） */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/KbService.php';

if (class_exists('MultiHopService', false)) { return; }

final class MultiHopService
{
    /** 每跳留痕（只写 kb_trace，不写业务数据） */
    private static function trace(int $step, string $ref, string $result, string $opinion, string $actor): void
    {
        try {
            // kb_trace 无 ref 列：把检索词并入 result，保持 5 个占位符与参数一一对应
            $merged = mb_substr($ref . ' ⇒ ' . $result, 0, 500, 'UTF-8');
            Database::pdo()->prepare("INSERT INTO kb_trace (biz, ref_id, step, result, opinion, created_by, created_name, created_at)
                VALUES ('multihop', 0, ?, ?, ?, ?, ?, datetime('now','localtime'))")
                ->execute([$step, $merged, mb_substr($opinion, 0, 200, 'UTF-8'), $actor, $actor]);
        } catch (Throwable $e) { error_log('[MultiHopService] trace failed: ' . $e->getMessage()); }
    }

    private static function hasTable(string $table): bool
    {
        return (int) Database::pdo()->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='" . $table . "'")->fetchColumn() > 0;
    }

    public static function search(string $query, int $top = 5, string $actor = 'system'): array
    {
        $query = trim($query);
        if ($query === '') { return ['ok' => false, 'error' => '查询为空']; }
        $top = max(1, min(20, $top));
        $pdo = Database::pdo();

        /* ── 第一跳：关键词命中种子文档 ── */
        $hits = KbService::search($query, min(20, $top * 2));
        $hop1 = [];
        foreach ($hits as $h) {
            $hop1[] = ['kb_doc_id' => (int) $h['id'], 'title' => (string) $h['title'],
                'snippet' => mb_substr((string) $h['content'], 0, 160, 'UTF-8')];
        }
        self::trace(1, $query, json_encode($hop1, JSON_UNESCAPED_UNICODE),
            $hits ? '第一跳命中 ' . count($hits) . ' 篇' : '第一跳无命中', $actor);
        if (!$hits) {
            self::trace(2, $query, '[]', '第一跳无命中，停止扩展（不编造关联）', $actor);
            return ['ok' => true, 'unresolved' => true, 'reason' => '第一跳无命中',
                'hops' => [['step' => 1, 'rows' => $hop1], ['step' => 2, 'rows' => []]], 'evidence' => []];
        }

        if (!self::hasTable('kb_evidence') || !self::hasTable('meta_relation')) {
            self::trace(2, $query, '[]', '证据链/关系表未初始化，无法扩展', $actor);
            return ['ok' => true, 'unresolved' => true, 'reason' => '证据链未初始化',
                'hops' => [['step' => 1, 'rows' => $hop1], ['step' => 2, 'rows' => []]], 'evidence' => []];
        }

        /* ── 取种子文档对应的已确认实体 ── */
        $seedIds = array_column($hop1, 'kb_doc_id');
        $ph = implode(',', array_fill(0, count($seedIds), '?'));
        $se = $pdo->prepare("SELECT DISTINCT canonical FROM kb_evidence WHERE status='confirmed' AND kb_doc_id IN ($ph) AND canonical<>''");
        $se->execute($seedIds);
        $entities = array_values(array_filter(array_map('strval', $se->fetchAll(PDO::FETCH_COLUMN))));
        if (!$entities) {
            self::trace(2, $query, '[]', '种子文档无已确认实体，无法扩展', $actor);
            return ['ok' => true, 'unresolved' => true, 'reason' => '种子文档无已确认实体',
                'hops' => [['step' => 1, 'rows' => $hop1], ['step' => 2, 'rows' => []]], 'evidence' => []];
        }

        /* ── 第二跳：沿 meta_relation 找关联实体（1 跳） ── */
        $ph2 = implode(',', array_fill(0, count($entities), '?'));
        $sr = $pdo->prepare("SELECT from_entity, to_entity, relation_type FROM meta_relation
            WHERE from_entity IN ($ph2) OR to_entity IN ($ph2)");
        $sr->execute(array_merge($entities, $entities));
        $related = []; $edges = [];
        foreach ($sr->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $a = (string) $r['from_entity']; $b = (string) $r['to_entity'];
            $other = in_array($a, $entities, true) ? $b : $a;
            if ($other !== '' && !in_array($other, $entities, true)) { $related[$other] = $r['relation_type']; }
            $edges[] = ['from' => $a, 'to' => $b, 'rel' => $r['relation_type']];
        }
        $hop2 = array_map(fn($e, $rel) => ['entity' => $e, 'via' => $rel], array_keys($related), array_values($related));

        /* ── 回到证据表：关联实体在别的文档中的出处 ── */
        $evidence = [];
        if ($related) {
            $ph3 = implode(',', array_fill(0, count($related), '?'));
            $sv = $pdo->prepare("SELECT e.id, e.kb_doc_id, e.chunk_index, e.canonical, e.relation, e.target, e.quote, d.title
                FROM kb_evidence e LEFT JOIN kb_docs d ON d.id=e.kb_doc_id
                WHERE e.status='confirmed' AND e.canonical IN ($ph3) AND e.kb_doc_id NOT IN ($ph) LIMIT 50");
            $sv->execute(array_merge(array_keys($related), $seedIds));
            foreach ($sv->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $evidence[] = ['evidence_id' => (int) $r['id'], 'kb_doc_id' => (int) $r['kb_doc_id'],
                    'chunk_index' => (int) $r['chunk_index'], 'entity' => (string) $r['canonical'],
                    'relation' => (string) $r['relation'], 'target' => (string) $r['target'],
                    'quote' => mb_substr((string) $r['quote'], 0, 160, 'UTF-8'), 'title' => (string) $r['title']];
            }
        }
        self::trace(2, implode('、', $entities), json_encode(['edges' => $edges, 'evidence' => $evidence], JSON_UNESCAPED_UNICODE),
            '第二跳关联 ' . count($related) . ' 实体 / ' . count($evidence) . ' 条他文档证据', $actor);

        return ['ok' => true, 'unresolved' => false,
            'hops' => [['step' => 1, 'rows' => $hop1], ['step' => 2, 'rows' => $hop2, 'edges' => $edges]],
            'evidence' => $evidence,
            'note' => $related ? '已给出两跳路径与出处' : '关联实体无他文档证据，仅有第一跳命中'];
    }
}
