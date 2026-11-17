<?php
/**
 * 鲜锋 · LineageService（数据血缘：谁→改了什么→影响了什么，跨平台溯源）
 * 引擎关键动作（发布/版本/入库/回写/转换）→ 记血缘 → portal 统一图谱
 * 上游 = 谁产生了我（from→me）；下游 = 我影响了谁（me→to）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B3 扩展）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class LineageService`（平台级治本）。 */
if (class_exists('LineageService', false)) { return; }


class LineageService
{
    /** 记血缘（引擎签名调用 / 登录用户调用） */
    public static function add(array $data): array
    {
        $fromType = trim((string) ($data['from_type'] ?? ''));
        $fromId = trim((string) ($data['from_id'] ?? ''));
        $toType = trim((string) ($data['to_type'] ?? ''));
        $toId = trim((string) ($data['to_id'] ?? ''));
        $relation = trim((string) ($data['relation'] ?? 'sync'));
        if ($fromType === '' || $fromId === '' || $toType === '' || $toId === '') {
            return ['ok' => false, 'error' => 'from/to 对象必填'];
        }
        $engine = in_array($data['engine'] ?? '', ['zhiwei', 'ceyuan', 'xianfeng'], true) ? $data['engine'] : 'zhiwei';
        $st = Database::pdo()->prepare('INSERT INTO data_lineage (engine, from_type, from_id, from_name, to_type, to_id, to_name, relation, operator, detail) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $engine, $fromType, $fromId, mb_substr((string) ($data['from_name'] ?? ''), 0, 120),
            $toType, $toId, mb_substr((string) ($data['to_name'] ?? ''), 0, 120),
            $relation, mb_substr((string) ($data['operator'] ?? 'system'), 0, 40), mb_substr((string) ($data['detail'] ?? ''), 0, 500),
        ]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    /** 查血缘：上游（谁产生我）+ 下游（我影响谁） */
    public static function query(string $type, string $id): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM data_lineage WHERE to_type = ? AND to_id = ? ORDER BY id DESC LIMIT 50");
        $st->execute([$type, $id]);
        $upstream = $st->fetchAll();
        $st = $pdo->prepare("SELECT * FROM data_lineage WHERE from_type = ? AND from_id = ? ORDER BY id DESC LIMIT 50");
        $st->execute([$type, $id]);
        $downstream = $st->fetchAll();
        return ['ok' => true, 'object' => ['type' => $type, 'id' => $id], 'upstream' => $upstream, 'downstream' => $downstream];
    }

    /* ══════════════════════════════════════════════════════════════════════
     * 🔗 全链回溯（S3 · 2026-09-19 掘其用）
     * 原有 query() 只查 data_lineage 一跳；本组补齐三个缺口（均为 M1 运行期实测得出）：
     *   ① 只查 data_lineage ⇒ 结构边（meta_relation，如 frm_master→form:bom_master）在回溯里**隐形**
     *   ② 无多跳 ⇒ 查不到"全链"，只能看一跳
     *   ③ type 口径不统一 ⇒ data_lineage 存裸名、meta_relation 存归一后（form:xxx）
     * ⇒ 本组做「两表合查 + 多跳递归 + 类型容错」。
     * 🔒 只读；带环检测与深度上限（防爆栈）；**不新增表**（复用既有两张边表）。
     * ══════════════════════════════════════════════════════════════════════ */

    /** 类型容错：给定一个 type，返回它的等价写法（裸名 ↔ form: 前缀） */
    private static function typeVariants(string $type): array
    {
        $t = trim($type);
        if ($t === '') { return ['']; }
        $out = [$t];
        if (strpos($t, 'form:') === 0) { $out[] = substr($t, 5); }
        else { $out[] = 'form:' . $t; }
        return array_values(array_unique($out));
    }

    /**
     * 取某对象的所有邻边（两表合查 + 类型容错）
     * @return array [['dir'=>'up'|'down','from_type','from_id','from_name','to_type','to_id','to_name','relation','note','src'=>'flow'|'struct']]
     */
    private static function neighbors(string $type, string $id): array
    {
        $pdo = Database::pdo();
        $variants = self::typeVariants($type);
        $ph = implode(',', array_fill(0, count($variants), '?'));
        $out = [];
        /* ① data_lineage（数据流转边） */
        try {
            $sql = "SELECT from_type,from_id,from_name,to_type,to_id,to_name,relation,detail FROM data_lineage
                    WHERE (from_type IN ($ph) AND from_id = ?) OR (to_type IN ($ph) AND to_id = ?) LIMIT 200";
            $args = array_merge($variants, [$id], $variants, [$id]);
            $st = $pdo->prepare($sql);
            $st->execute($args);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $isDown = in_array((string) $r['from_type'], $variants, true) && (string) $r['from_id'] === $id;
                $out[] = [
                    'dir' => $isDown ? 'down' : 'up',
                    'from_type' => $r['from_type'], 'from_id' => $r['from_id'], 'from_name' => (string) $r['from_name'],
                    'to_type' => $r['to_type'], 'to_id' => $r['to_id'], 'to_name' => (string) $r['to_name'],
                    'relation' => (string) $r['relation'], 'note' => (string) $r['detail'], 'src' => 'flow',
                ];
            }
        } catch (Throwable $e) { }
        /* ② meta_relation（结构/行为边 · 承命名空间归一） */
        try {
            $sql2 = "SELECT from_entity,to_entity,relation_type,strength,note FROM meta_relation
                     WHERE from_entity IN ($ph) OR to_entity IN ($ph) LIMIT 200";
            $st2 = $pdo->prepare($sql2);
            $st2->execute(array_merge($variants, $variants));
            foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $isDown = in_array((string) $r['from_entity'], $variants, true);
                $out[] = [
                    'dir' => $isDown ? 'down' : 'up',
                    'from_type' => $r['from_entity'], 'from_id' => '', 'from_name' => '',
                    'to_type' => $r['to_entity'], 'to_id' => '', 'to_name' => '',
                    'relation' => (string) $r['relation_type'], 'note' => (string) $r['note'], 'src' => 'struct',
                ];
            }
        } catch (Throwable $e) { }
        return $out;
    }

    /**
     * 🔗 全链回溯（正/逆向 · 多跳 · 两表合查）
     * @param string $type 对象类型（裸名或 form: 前缀皆可）
     * @param string $id   对象 id（结构边无 id 时可为空）
     * @param int    $maxDepth 最大跳数（默认 3，防爆栈）
     * @return array{ok:bool,object:array,chain:array,upstream:array,downstream:array,nodes:int,edges:int,max_depth_hit:bool}
     */
    public static function trace(string $type, string $id, int $maxDepth = 3): array
    {
        $maxDepth = max(1, min(6, $maxDepth));
        $seenNode = [];
        $chain = [];          /* 逐跳记录（带层级） */
        $visitedEdge = [];    /* 去重：同一条边只走一次 */
        $frontier = [['type' => $type, 'id' => $id, 'depth' => 0]];
        $seenNode[$type . '#' . $id] = true;
        $depthHit = false;

        while ($frontier) {
            $next = [];
            foreach ($frontier as $node) {
                $d = (int) $node['depth'];
                if ($d >= $maxDepth) { $depthHit = true; continue; }
                foreach (self::neighbors((string) $node['type'], (string) $node['id']) as $nb) {
                    $ekey = $nb['src'] . '|' . $nb['from_type'] . '|' . $nb['from_id'] . '|' . $nb['to_type'] . '|' . $nb['to_id'] . '|' . $nb['relation'];
                    if (isset($visitedEdge[$ekey])) { continue; }
                    $visitedEdge[$ekey] = true;
                    $chain[] = [
                        'depth' => $d + 1, 'dir' => $nb['dir'],
                        'from' => $nb['from_type'] . ($nb['from_id'] !== '' ? ('#' . $nb['from_id']) : ''),
                        'to' => $nb['to_type'] . ($nb['to_id'] !== '' ? ('#' . $nb['to_id']) : ''),
                        'relation' => $nb['relation'], 'note' => $nb['note'], 'src' => $nb['src'],
                    ];
                    /* 对端节点继续展开（只沿"对端"走，避免来回振荡） */
                    $oT = $nb['dir'] === 'down' ? (string) $nb['to_type'] : (string) $nb['from_type'];
                    $oI = $nb['dir'] === 'down' ? (string) $nb['to_id'] : (string) $nb['from_id'];
                    $nk = $oT . '#' . $oI;
                    if (!isset($seenNode[$nk])) {
                        $seenNode[$nk] = true;
                        $next[] = ['type' => $oT, 'id' => $oI, 'depth' => $d + 1];
                    }
                }
            }
            $frontier = $next;
        }

        $up = array_values(array_filter($chain, fn($c) => $c['dir'] === 'up'));
        $down = array_values(array_filter($chain, fn($c) => $c['dir'] === 'down'));
        return [
            'ok' => true,
            'object' => ['type' => $type, 'id' => $id],
            'chain' => $chain,
            'upstream' => $up,
            'downstream' => $down,
            'nodes' => count($seenNode),
            'edges' => count($chain),
            'max_depth_hit' => $depthHit,
            'note' => $depthHit ? ('已达最大跳数 ' . $maxDepth . '，链可能未走完（可调大 max_depth）') : '',
        ];
    }

    /** 按 edge_class 分类统计链（供页面按"结构/约束/因果/时态"分组展示） */
    public static function traceByClass(string $type, string $id, int $maxDepth = 3): array
    {
        $t = self::trace($type, $id, $maxDepth);
        require_once __DIR__ . '/../../core/LineageEdgeService.php';
        $map = LineageEdgeService::classOfRelations();
        $byClass = [];
        foreach ($t['chain'] as $c) {
            $cl = $map[(string) $c['relation']] ?? 'structural';
            $byClass[$cl][] = $c;
        }
        $t['by_class'] = $byClass;
        return $t;
    }

    /** 最近血缘（图谱页默认视图） */
    public static function recent(int $limit = 30): array
    {
        return Database::pdo()->query('SELECT * FROM data_lineage ORDER BY id DESC LIMIT ' . (int) $limit)->fetchAll();
    }
}
