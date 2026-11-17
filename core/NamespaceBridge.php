<?php
declare(strict_types=1);
/**
 * NamespaceBridge — 命名空间桥（平台底座能力 · B.10.8 登记）
 * ============================================================================
 * 解决的问题（S4 实测暴露 · 2026-09-19 老路令做 B）：
 *   **本体树节点**（`cat_category.category_code` 如 `MAT_01`）与
 *   **边表节点**（业务实体名如 `frm_master`/`app_mat`）**命名空间完全不通**
 *   —— 双向实测 0 命中 ⇒ 在「本体星图」点节点**永远画不出链**。
 *
 * 本类提供 **业务实体名 ↔ 本体分类码** 的双向转换（只读为主 · 可配）。
 *
 * ── 两条转换路径（按可信度排序 · 一切皆可配置 B.10.2）──────────────────────
 *   ① **`form_defs.category_code`**（既有·权威）：表单挂的本体码。
 *      实测：77 个表单中 20 个有码（26%），且这些码 **17/17 全部命中 `cat_category`** ⇒ 真材料。
 *   ② **`dict_meta.dict_key='entity_ontology'`**（前人设计·当前空）：
 *      `owner_entity`=<实体> · `code`=<本体码> · `source`='manual'|'auto:form'。
 *      ⚠️ 实测该字典 **0 行**（`routes/appframe.php` 的注释给了设计，但从未落数据）
 *      ⇒ 本类**把它作为"人工指定/覆盖"层**（优先级高于 ①），**不预设已有数据**。
 *
 * ── 优先级 ───────────────────────────────────────────────────────────────
 *   `entity_ontology.source='manual'`（人工）>  `form_defs.category_code`（表单权威）
 *   >  `entity_ontology.source='auto:*'`（自动派生）
 *   —— 口径与 `appframe.php:296` 一致（「人工永远压过自动，防被自动覆盖」）。
 *
 * 🔒 只读查询为主；`remember()` 为该字典的唯一写入口（幂等 · 只动本字典行）。
 */

require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class NamespaceBridge`（平台级治本）。 */
if (class_exists('NamespaceBridge', false)) { return; }


final class NamespaceBridge
{
    private const DICT = 'entity_ontology';

    /** 显式命名空间前缀（承 appframe 口径：form:/report:/flow:） */
    private const NS_PREFIXES = ['form:', 'report:', 'flow:'];

    /** 缓存（一次请求内） */
    private static array $cacheE2C = [];
    private static ?array $cacheCodeSet = null;

    /**
     * 业务实体 → 本体分类码
     * @return string 本体码；查不到返回 ''（**不猜、不编**）
     */
    public static function toCode(string $entity): string
    {
        $e = self::bare($entity);
        if ($e === '') { return ''; }
        if (array_key_exists($e, self::$cacheE2C)) { return self::$cacheE2C[$e]; }

        $pdo = Database::pdo();
        $code = '';
        /* ① 人工指定（最高优先级） */
        try {
            $st = $pdo->prepare("SELECT code FROM dict_meta WHERE dict_key=? AND owner_entity=? AND enabled=1 AND source='manual' LIMIT 1");
            $st->execute([self::DICT, $e]);
            $code = (string) $st->fetchColumn();
        } catch (Throwable $ex) { }
        /* ② 表单权威（form_defs.category_code） */
        if ($code === '') {
            try {
                $st = $pdo->prepare("SELECT category_code FROM form_defs WHERE entity=? AND category_code IS NOT NULL AND category_code<>'' LIMIT 1");
                $st->execute([$e]);
                $c = (string) $st->fetchColumn();
                if ($c !== '' && self::isRealCode($c)) { $code = $c; }
            } catch (Throwable $ex) { }
        }
        /* ③ 自动派生条目 */
        if ($code === '') {
            try {
                $st = $pdo->prepare("SELECT code FROM dict_meta WHERE dict_key=? AND owner_entity=? AND enabled=1 LIMIT 1");
                $st->execute([self::DICT, $e]);
                $c = (string) $st->fetchColumn();
                if ($c !== '' && self::isRealCode($c)) { $code = $c; }
            } catch (Throwable $ex) { }
        }
        self::$cacheE2C[$e] = $code;
        return $code;
    }

    /**
     * 本体分类码 → 挂接的业务实体列表（反向）
     * @return array<array{entity:string,form:string,name:string,source:string}>
     */
    public static function toEntities(string $code): array
    {
        $c = trim($code);
        if ($c === '') { return []; }
        $pdo = Database::pdo();
        $out = [];
        /* ① 人工指定 */
        try {
            $st = $pdo->prepare("SELECT owner_entity FROM dict_meta WHERE dict_key=? AND code=? AND enabled=1 AND owner_entity<>''");
            $st->execute([self::DICT, $c]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) {
                $out[(string) $e] = ['entity' => (string) $e, 'form' => '', 'name' => '', 'source' => 'manual'];
            }
        } catch (Throwable $ex) { }
        /* ② 表单挂接 */
        try {
            $st = $pdo->prepare("SELECT entity, code, name FROM form_defs WHERE category_code=? AND enabled=1");
            $st->execute([$c]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $e = (string) $r['entity'];
                if (isset($out[$e])) { $out[$e]['form'] = (string) $r['code']; $out[$e]['name'] = (string) $r['name']; continue; }
                $out[$e] = ['entity' => $e, 'form' => (string) $r['code'], 'name' => (string) $r['name'], 'source' => 'form_defs'];
            }
        } catch (Throwable $ex) { }
        return array_values($out);
    }

    /** 该码是否是真实存在的本体分类码（防编造 · 承 B.13「不虚构」） */
    public static function isRealCode(string $code): bool
    {
        if (self::$cacheCodeSet === null) {
            self::$cacheCodeSet = [];
            try {
                foreach (Database::pdo()->query("SELECT category_code FROM cat_category") as $r) {
                    self::$cacheCodeSet[(string) $r['category_code']] = 1;
                }
            } catch (Throwable $e) { }
        }
        return isset(self::$cacheCodeSet[trim($code)]);
    }

    /**
     * 节点归一：把边表里的各种节点标识归一成"可桥接"的实体名
     * - `form:xxx` ⇒ `xxx`（去前缀）
     * - 已是实体名 ⇒ 原样
     * - `report:N` / `flow:N` ⇒ 原样返回（这类**无本体码可桥**，由调用方判断）
     */
    public static function bare(string $node): string
    {
        $n = trim($node);
        if ($n === '') { return ''; }
        if (strpos($n, 'form:') === 0) { return substr($n, 5); }
        return $n;
    }

    /** 是否为"可桥接"的节点（能查到本体码的） */
    public static function isBridgeable(string $node): bool
    {
        return self::toCode($node) !== '';
    }

    /**
     * 节点是否"有真身"（承 S4 的「无归属噪声」判据）
     * 真身 = ① 显式命名空间（form:/report:/flow:）② 在 form_defs 登记 ③ 是本体码
     * 三者皆非 ⇒ 视为**噪声节点**（如历史遗留的 app_mat/materials；**只标记不删除**）
     */
    public static function isNoise(string $node): bool
    {
        $n = trim($node);
        if ($n === '') { return true; }
        foreach (self::NS_PREFIXES as $p) { if (strpos($n, $p) === 0) { return false; } }
        if (self::isRealCode($n)) { return false; }
        try {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM form_defs WHERE entity=?');
            $st->execute([$n]);
            if ((int) $st->fetchColumn() > 0) { return false; }
        } catch (Throwable $e) { }
        return true;
    }

    /**
     * 写入/更新一条 实体→本体码 映射（**本字典的唯一写入口** · 幂等）
     * 🔒 只动 `dict_key='entity_ontology'` 的行（承 appframe:300 归属口径，绝不碰其他 dict_key）
     * @param string $source 'manual'（人工）| 'auto:xxx'（自动派生）
     */
    public static function remember(string $entity, string $code, string $source = 'manual'): array
    {
        $e = self::bare($entity);
        $c = trim($code);
        if ($e === '' || $c === '') { return ['ok' => false, 'error' => 'entity/code 不可为空']; }
        if (!self::isRealCode($c)) { return ['ok' => false, 'error' => '本体码不存在：' . $c]; }
        try {
            $pdo = Database::pdo();
            $st = $pdo->prepare("SELECT id, source FROM dict_meta WHERE dict_key=? AND owner_entity=? LIMIT 1");
            $st->execute([self::DICT, $e]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $now = date('Y-m-d H:i:s');
            if ($row) {
                /* 人工永远压过自动（防被自动覆盖） */
                if ((string) $row['source'] === 'manual' && $source !== 'manual') {
                    return ['ok' => true, 'updated' => false, 'id' => (int) $row['id'], 'note' => '已存在人工条目，自动更新被拒（保护人工）'];
                }
                $up = $pdo->prepare("UPDATE dict_meta SET code=?, label=?, source=?, updated_at=? WHERE id=?");
                $up->execute([$c, $c, $source, $now, (int) $row['id']]);
                self::$cacheE2C = [];
                return ['ok' => true, 'updated' => true, 'id' => (int) $row['id']];
            }
            $ins = $pdo->prepare("INSERT INTO dict_meta (dict_key,dict_name,code,label,sort,weight,use_count,source,enabled,remark,created_at,updated_at,domain,app_code,tab_code,scope,owner_entity) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $ins->execute([self::DICT, '实体本体映射', $c, $c, 100, 0, 0, $source, 1, 'NamespaceBridge', $now, null, '', '', '', 'global', $e]);
            self::$cacheE2C = [];
            return ['ok' => true, 'inserted' => true, 'id' => (int) $pdo->lastInsertId()];
        } catch (Throwable $ex) {
            return ['ok' => false, 'error' => $ex->getMessage()];
        }
    }

    /** 桥的健康度/覆盖率（供自检与 S4 页面显示"桥通了多少"） */
    public static function stats(): array
    {
        try {
            $pdo = Database::pdo();
            $formTotal = (int) $pdo->query('SELECT COUNT(*) FROM form_defs')->fetchColumn();
            $formWith = (int) $pdo->query("SELECT COUNT(*) FROM form_defs WHERE category_code IS NOT NULL AND category_code<>''")->fetchColumn();
            $manual = (int) $pdo->query("SELECT COUNT(*) FROM dict_meta WHERE dict_key='" . self::DICT . "' AND source='manual'")->fetchColumn();
            $auto = (int) $pdo->query("SELECT COUNT(*) FROM dict_meta WHERE dict_key='" . self::DICT . "'")->fetchColumn();
            /* 边表节点覆盖率 */
            $nodes = [];
            foreach ($pdo->query("SELECT DISTINCT from_entity e FROM meta_relation UNION SELECT DISTINCT to_entity FROM meta_relation") as $r) { $nodes[] = (string) $r['e']; }
            $nodes = array_values(array_unique(array_filter($nodes)));
            $bridgeable = 0; $noise = 0;
            foreach ($nodes as $n) { if (self::isBridgeable($n)) { $bridgeable++; } elseif (self::isNoise($n)) { $noise++; } }
            return ['ok' => true,
                'form_total' => $formTotal, 'form_with_code' => $formWith,
                'form_cover_pct' => $formTotal ? round($formWith * 100 / $formTotal, 1) : 0.0,
                'dict_rows' => $auto, 'dict_manual' => $manual,
                'edge_nodes' => count($nodes), 'bridgeable' => $bridgeable, 'noise' => $noise,
                'bridge_pct' => count($nodes) ? round($bridgeable * 100 / count($nodes), 1) : 0.0];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
