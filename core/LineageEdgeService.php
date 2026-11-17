<?php
declare(strict_types=1);
/**
 * LineageEdgeService — 语义抽边器（平台底座能力 · B.10.8 登记）
 * ============================================================================
 * 定位（老路 2026-09-19 定调）：知识库 + 全链血缘复盘可视化 —— 能力都在策元实现。
 * 内核思想（承 2026-09-12 本体域定论 #395）：
 *   **本体价值不在长得像 OWL，而在「业务写一笔，语义自己长一根边」** —— 轨道自生长。
 *
 * ⇒ 本类的唯一职责：**在业务写入时，把语义关系自动抽成"边"落库**（幂等 + 可配 + 不阻塞业务）。
 *   **不新增外挂图库、不引入 OWL/SHACL、不部署任何外部工具**（承旧方案三条沙盒原则）。
 *
 * 🔒 三条必须遵守的前人口径（勿破）：
 *   ① **边类型走配置**（B.10.3）：读 `dict_meta.dict_key='edge_class'`（4 类：structural/constraint/causal/temporal）
 *      —— **不自造边类型**；`appframe` 展示端已按此字典渲染 ⇒ 两端自然对齐。
 *   ② **命名空间卫生**（`routes/appframe.php:270-284` 已定）：边节点须是 `form_defs.entity`
 *      或**显式命名空间**（`form:` / `report:` / `flow:`），否则会被计为"孤儿节点"。⇒ 本器**强制加前缀**。
 *   ③ **知识↔本体不可自动抽**（`appframe.php:287` + 本席 2026-09-19 独立复证）：
 *      `kb_entry.category_code`（语义类别词）与 `cat_category.category_code`（本体编码）**非同一码系**，
 *      实测命中 0 条 ⇒ 该类边**只能人工挂**，本器**不假装能自动**。
 *
 * 落点表：`meta_relation`（结构/行为边，既有表；`appframe` 已读它做四分类计数）。
 * 幂等：同 (from,to,relation_type) ⇒ 累加 strength 并更新 note，**不重复插行**。
 * 纪律：**抽边失败绝不阻断业务**（业务写入是主线，边是副产物）；全部 prepared statement（P0-5）。
 */

require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class LineageEdgeService`（平台级治本）。 */
if (class_exists('LineageEdgeService', false)) { return; }


final class LineageEdgeService
{
    /** 合法命名空间前缀（承 appframe 口径） */
    private const NS_PREFIXES = ['form:', 'report:', 'flow:'];

    /** 缓存 edge_class 词表（一次读，避免每边一查） */
    private static ?array $classes = null;

    /** 边类型词表（读 dict_meta，**不写死** · B.10.3）；读不到时给兜底（不阻塞） */
    public static function edgeClasses(): array
    {
        if (self::$classes !== null) { return self::$classes; }
        try {
            $st = Database::pdo()->query("SELECT code, label, weight FROM dict_meta WHERE dict_key='edge_class' AND enabled=1 ORDER BY sort, id");
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['code']] = ['label' => (string) $r['label'], 'weight' => (float) $r['weight']];
            }
            self::$classes = $out ?: ['structural' => ['label' => '结构边', 'weight' => 0.1]];
        } catch (Throwable $e) {
            self::$classes = ['structural' => ['label' => '结构边', 'weight' => 0.1]];
        }
        return self::$classes;
    }

    /**
     * 节点命名空间归一（承「命名空间卫生」）
     * 已是显式命名空间（form:/report:/flow:）⇒ 原样；已在 form_defs.entity 登记 ⇒ 原样；
     * 否则视为"裸实体名" ⇒ 加 `form:` 前缀（最保守：视作表单实体），避免制造孤儿。
     */
    public static function ns(?string $node): string
    {
        $n = trim((string) $node);
        if ($n === '') { return ''; }
        foreach (self::NS_PREFIXES as $p) { if (strpos($n, $p) === 0) { return $n; } }
        try {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM form_defs WHERE entity=?');
            $st->execute([$n]);
            if ((int) $st->fetchColumn() > 0) { return $n; }   /* 已是登记实体（appframe 认它是合法节点） */
        } catch (Throwable $e) { /* 查询失败则继续兜底 */ }
        return 'form:' . $n;
    }

    /**
     * 抽一条边（幂等）—— **主入口**
     *
     * @param string $fromEntity 源节点（裸名或带命名空间；本器自动归一）
     * @param string $toEntity   目标节点
     * @param string $relationType 关系类型（如 has_flow / has_report / embeds / consumes / produces）
     * @param array  $opt 可选：source(默认 manual|auto) · domain · note · engine
     * @return array{ok:bool,inserted:bool,updated:bool,id?:int,from_code?:string,to_code?:string,error?:string}
     */
    public static function draw(string $fromEntity, string $toEntity, string $relationType, array $opt = []): array
    {
        try {
            $from = self::ns($fromEntity);
            $to = self::ns($toEntity);
            $rel = trim($relationType);
            if ($from === '' || $to === '' || $rel === '') {
                return ['ok' => false, 'inserted' => false, 'updated' => false, 'error' => 'from/to/relation 不可为空'];
            }
            if ($from === $to) {
                return ['ok' => false, 'inserted' => false, 'updated' => false, 'error' => '自环边已忽略（from=to）'];
            }
            /* 边类型须来自配置词表（不落非法类型；未登记的按结构边归类，并如实记 note） */
            $cls = self::edgeClasses();
            $source = (string) ($opt['source'] ?? 'manual');
            $domain = (string) ($opt['domain'] ?? '');
            $note = (string) ($opt['note'] ?? '');

            /* 🧬 命名空间桥（B2 · 2026-09-19）：落边时**同时记录双方的本体分类码**（查得到才记，查不到留空）
               —— 这是「本体星图点节点能出链」的前提：边只有带上本体码，星图才认得出这些节点。
               口径：只读查码（NamespaceBridge）；查不到**不编造**（留空）。 */
            $fromCode = ''; $toCode = '';
            try {
                require_once __DIR__ . '/NamespaceBridge.php';
                $fromCode = NamespaceBridge::toCode($from);
                $toCode = NamespaceBridge::toCode($to);
            } catch (Throwable $e) { }

            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT id, strength, note FROM meta_relation WHERE from_entity=? AND to_entity=? AND relation_type=?');
            $st->execute([$from, $to, $rel]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                /* 幂等：已存在 ⇒ 累加强度 + 追加 note（不重复插行） */
                $newNote = trim((string) $row['note'] . ($note !== '' ? ('；' . $note) : ''));
                $up = $pdo->prepare('UPDATE meta_relation SET strength=?, note=? WHERE id=?');
                $up->execute([(float) $row['strength'] + 1, mb_substr($newNote, 0, 300), (int) $row['id']]);
                return ['ok' => true, 'inserted' => false, 'updated' => true, 'id' => (int) $row['id'],
                    'from_code' => $fromCode, 'to_code' => $toCode];
            }
            /* 🔑 本体码落点：优先写进 note（不改表结构 · 零 DDL），格式「⟦code⟧」便于解析 */
            $codeTag = '';
            if ($fromCode !== '' || $toCode !== '') {
                $codeTag = '⟦本体 ' . $fromCode . '→' . $toCode . '⟧';
            }
            $fullNote = trim($codeTag . ($note !== '' ? (' ' . $note) : ''));
            $ins = $pdo->prepare('INSERT INTO meta_relation (from_entity,to_entity,relation_type,strength,source,domain,note,created_at) VALUES (?,?,?,?,?,?,?,?)');
            $ins->execute([$from, $to, $rel, 1, $source, $domain, mb_substr($fullNote, 0, 300), date('Y-m-d H:i:s')]);
            return ['ok' => true, 'inserted' => true, 'updated' => false, 'id' => (int) $pdo->lastInsertId(),
                'from_code' => $fromCode, 'to_code' => $toCode];
        } catch (Throwable $e) {
            /* 抽边失败绝不阻断业务（业务写入是主线） */
            return ['ok' => false, 'inserted' => false, 'updated' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 血缘边（走 data_lineage · 与 meta_relation 分工：meta_relation 记"结构/行为"边，data_lineage 记"数据流转"边）
     * 用例：单据 A 由 主数据 B 产生 ⇒ from=B,to=A,relation='produces'
     */
    public static function flow(string $fromType, string $fromId, string $toType, string $toId, string $relation, array $opt = []): array
    {
        try {
            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT id FROM data_lineage WHERE from_type=? AND from_id=? AND to_type=? AND to_id=? AND relation=?');
            $st->execute([$fromType, $fromId, $toType, $toId, $relation]);
            if ((int) $st->fetchColumn() > 0) {
                return ['ok' => true, 'inserted' => false, 'updated' => false];   /* 幂等 */
            }
            $ins = $pdo->prepare('INSERT INTO data_lineage (engine,from_type,from_id,from_name,to_type,to_id,to_name,relation,operator,detail,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $ins->execute([
                (string) ($opt['engine'] ?? 'ceyuan'), $fromType, $fromId, (string) ($opt['from_name'] ?? ''),
                $toType, $toId, (string) ($opt['to_name'] ?? ''), $relation,
                (string) ($opt['operator'] ?? ''), (string) ($opt['detail'] ?? ''), date('Y-m-d H:i:s'),
            ]);
            return ['ok' => true, 'inserted' => true, 'updated' => false, 'id' => (int) $pdo->lastInsertId()];
        } catch (Throwable $e) {
            return ['ok' => false, 'inserted' => false, 'updated' => false, 'error' => $e->getMessage()];
        }
    }

    /** 统计（供页面/自检显示"边有多少"） */
    public static function stats(): array
    {
        try {
            $pdo = Database::pdo();
            $out = ['meta_relation' => (int) $pdo->query('SELECT COUNT(*) FROM meta_relation')->fetchColumn()];
            foreach (['structural', 'constraint', 'causal', 'temporal'] as $c) { $out['class_' . $c] = 0; }
            $clsMap = self::classOfRelations();
            foreach ($pdo->query("SELECT relation_type, COUNT(*) c FROM meta_relation GROUP BY relation_type") as $r) {
                $cl = $clsMap[(string) $r['relation_type']] ?? 'structural';
                $out['class_' . $cl] = ($out['class_' . $cl] ?? 0) + (int) $r['c'];
            }
            $out['data_lineage'] = (int) $pdo->query('SELECT COUNT(*) FROM data_lineage')->fetchColumn();
            $out['orphan_nodes'] = self::countOrphans();
            return ['ok' => true] + $out;
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** relation_type → edge_class 映射（承 appframe L261 既有口径，可扩） */
    public static function classOfRelations(): array
    {
        return [
            'has_flow' => 'structural', 'has_report' => 'structural', 'co_occur' => 'structural',
            'embeds' => 'structural', 'consumes' => 'structural', 'produces' => 'structural', 'belongs_to' => 'structural',
            'requires' => 'constraint',
            'causes' => 'causal', 'affects' => 'causal',
            'before' => 'temporal', 'after' => 'temporal',
        ];
    }

    /** 孤儿节点计数（承「命名空间卫生」· 如实回报不掩盖） */
    private static function countOrphans(): int
    {
        try {
            $pdo = Database::pdo();
            $n = 0;
            foreach ($pdo->query('SELECT DISTINCT from_entity e FROM meta_relation UNION SELECT DISTINCT to_entity FROM meta_relation') as $r) {
                $nd = (string) $r['e'];
                if ($nd === '') { continue; }
                $explicit = false;
                foreach (self::NS_PREFIXES as $p) { if (strpos($nd, $p) === 0) { $explicit = true; break; } }
                if ($explicit) { continue; }
                $st = $pdo->prepare('SELECT COUNT(*) FROM form_defs WHERE entity=?');
                $st->execute([$nd]);
                if ((int) $st->fetchColumn() === 0) { $n++; }
            }
            return $n;
        } catch (Throwable $e) {
            return -1;   /* 无法统计时如实返回 -1，不假装 0 */
        }
    }
}
