<?php
/* ---------------- 策元 · 分类只读引用 API（2026-08-27 老路：本体统一建策元，zhiwei 等引擎只读引用）
   GET /api/cat/ref/tree?type=flv        分类树（含字段，zhiwei 下拉/树选择器用）
   GET /api/cat/ref/path?code=FLV_01_01  编码 → 名称链（面包屑/回显）
   GET /api/cat/ref/enum?ref=FLV_01_01:flavor_category_l1  枚举项（字典下拉）
   鉴权：EngineAuth 签名双通道（登录 session 或引擎签名）；纯只读，无任何写操作
   F21 本体星图（2026-09-07）：GET /starmap 只读中心页（登录可见），数据全链路实时走下方
   ref API（treelist/tree/node 三源，DB==API==徽标三值相等，页面零写死节点数）
   ---------------- */
/* F21 本体星图 · 只读中心页（路由页 · 与 /integration 同款：route 文件内渲染 HTML + exit） */
if ($method === 'GET' && $path === '/starmap') {
    $smMe = currentUser();
    if (!$smMe) { redirect('/login'); }
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    $vCss = filemtime(__DIR__ . '/../assets/starmap.css');
    $vJs = filemtime(__DIR__ . '/../assets/star-map.js');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>🪐 本体星图 · 策元本体平台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/starmap.css?v=<?= (int) $vCss ?>">
</head>
<body>
<div class="sm-app">
  <header class="sm-top">
    <b class="sm-title">🪐 本体星图</b>
    <span class="sm-sub">策元本体知识宇宙 · 只读呈现 · 实时 API</span>
    <div class="sm-stats" id="sm-stats">
      <div class="sm-stat" id="st-total" title="DB COUNT(cat_category) == treelist API total == 徽标（实时相等，禁写死）"><span class="sm-n">·</span><span class="sm-l">总节点</span></div>
      <div class="sm-stat" id="st-fields" title="DB COUNT(cat_field) 实时值"><span class="sm-n">·</span><span class="sm-l">总字段</span></div>
      <div class="sm-stat" id="st-trees" title="有料树（节点&gt;1）：主画布树簇数"><span class="sm-n">·</span><span class="sm-l">有料主树</span></div>
      <div class="sm-stat" id="st-skel" title="单节点骨架型：弱化折叠区"><span class="sm-n">·</span><span class="sm-l">骨架型</span></div>
    </div>
    <span style="flex:1"></span>
    <button class="sm-btn" id="btn-refresh" title="重新拉取实时数据（仅 GET）">🔄 刷新</button>
    <a class="sm-btn" href="/" title="返回工作台">🏠</a>
  </header>

  <!-- 图例：树簇色板（有料树 + 骨架灰） -->
  <div class="sm-legend" id="sm-legend"><span class="sm-lg-t">🌌 树簇图例</span></div>

  <div class="sm-body">
    <div class="sm-left">
      <!-- 树探索工具栏（星图总览态隐藏） -->
      <div class="sm-toolbar" id="sm-toolbar" style="display:none">
        <button class="sm-btn" id="btn-back" title="返回星图总览">⬅ 星图总览</button>
        <span class="sm-crumb" id="sm-crumb"></span>
        <span style="flex:1"></span>
        <span class="sm-lv-label">展开层级</span>
        <span class="sm-lv" id="lv-btns"></span>
      </div>
      <!-- 星图画布 -->
      <div class="sm-canvas" id="sm-canvas">
        <svg id="sm-svg" xmlns="http://www.w3.org/2000/svg"></svg>
        <div class="sm-loading" id="sm-loading">⏳ 正在连接本体宇宙（实时拉取策元…）</div>
        <div class="sm-empty" id="sm-empty" style="display:none"></div>
      </div>
      <!-- 骨架弱化区（折叠） -->
      <div class="sm-skel" id="sm-skel">
        <div class="sm-skel-head" id="sm-skel-head">🗂 骨架（单节点型 · 待生长）<span style="flex:1"></span><span class="sm-skel-n" id="skel-n"></span><button class="sm-skel-arr" id="skel-arr" title="展开/收起">▾</button></div>
        <div class="sm-skel-body" id="skel-body" style="display:none"></div>
      </div>
    </div>

    <!-- 节点下钻抽屉：三链路（字段/挂载/血缘） -->
    <aside class="sm-drawer" id="sm-drawer" style="display:none">
      <div class="sm-dr-head">
        <div class="sm-dr-node" id="dr-node"></div>
        <button class="sm-dr-x" id="dr-close" title="关闭抽屉（可再点其它节点）">✕</button>
      </div>
      <div class="sm-dr-tabs">
        <button class="sm-dr-tab on" data-tab="fields" id="tb-fields">🧾 字段 <span class="sm-td-c" id="c-fields">0</span></button>
        <button class="sm-dr-tab" data-tab="mounts" id="tb-mounts">📌 挂载 <span class="sm-td-c" id="c-mounts">0</span></button>
        <button class="sm-dr-tab" data-tab="lineage" id="tb-lineage">🧬 血缘 <span class="sm-td-c" id="c-lineage">0</span></button>
      </div>
      <div class="sm-dr-body" id="sm-dr-body">
        <div class="sm-dr-sec" id="sec-fields"></div>
        <div class="sm-dr-sec" id="sec-mounts"></div>
        <div class="sm-dr-sec" id="sec-lineage"></div>
      </div>
    </aside>
  </div>

  <div class="sm-foot">只读展示 · 数据实时来自策元 ref API（GET，零写本体）· 骨架/血缘/实例稀疏为真实数据状态，不虚构边</div>
</div>
<script src="/assets/star-map.js?v=<?= (int) $vJs ?>"></script>
</body>
</html>
<?php
    exit;
}
$refPath = $path ?? '';
if (str_starts_with($refPath, '/api/cat/ref') && $method === 'GET') {
    $me = currentUser();
    $okAuth = $me ? true : false;
    if (!$okAuth) {
        try {
            require_once __DIR__ . '/../core/EngineAuth.php';
            $rawBody = (string) file_get_contents('php://input');
            $okAuth = EngineAuth::verify('GET', $refPath, $rawBody, getallheaders());
        } catch (Throwable $e) { $okAuth = false; }
    }
    if (!$okAuth) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => '签名验证失败']); }
    $pdo = Database::pdo();

    /* ① 树清单（F21 本体星图·2026-09-07：20 型全量实时 total/字段计数/主树-骨架划分/根节点/层级分布，计数零写死） */
    if ($refPath === '/api/cat/ref/treelist') {
        $cats = $pdo->query("SELECT ont_type,category_code,category_name,parent_code FROM cat_category WHERE status='active' ORDER BY ont_type,node_order,id")->fetchAll(PDO::FETCH_ASSOC);
        $fieldCnt = [];
        foreach ($pdo->query('SELECT ont_type, COUNT(*) c FROM cat_field GROUP BY ont_type') as $fr) { $fieldCnt[(string) $fr['ont_type']] = (int) $fr['c']; }
        $byType = [];
        foreach ($cats as $c) { $byType[(string) $c['ont_type']][] = $c; }
        $main = []; $skeleton = [];
        foreach ($byType as $t => $list) {
            $codeSet = array_column($list, 'category_code');
            $roots = [];
            foreach ($list as $c) {
                if (trim((string) $c['parent_code']) === '' || !in_array((string) $c['parent_code'], $codeSet, true)) { $roots[] = $c; }
            }
            /* 层级分布 depth→节点数（按 parent 一次 DFS，防环防重） */
            $childrenOf = [];
            foreach ($list as $c) { $childrenOf[(string) $c['parent_code']][] = (string) $c['category_code']; }
            $depthOf = []; $levels = [];
            $walk = function (string $code, int $d) use (&$walk, &$childrenOf, &$depthOf, &$levels): void {
                if (isset($depthOf[$code])) { return; }
                $depthOf[$code] = $d; $levels[$d] = ($levels[$d] ?? 0) + 1;
                foreach (($childrenOf[$code] ?? []) as $ch) { $walk($ch, $d + 1); }
            };
            foreach ($list as $c) {
                $pc = (string) $c['parent_code'];
                if ($pc === '' || !in_array($pc, $codeSet, true)) { $walk((string) $c['category_code'], 1); }
            }
            foreach ($list as $c) { /* 兜底：环/悬空节点也入图不丢 */
                if (!isset($depthOf[(string) $c['category_code']])) { $walk((string) $c['category_code'], 1); }
            }
            ksort($levels);
            $entry = [
                'type' => (string) $t, 'count' => count($list),
                'fields' => $fieldCnt[$t] ?? 0,
                'levels' => array_map('intval', $levels),
                'roots' => array_map(static fn($r) => ['code' => (string) $r['category_code'], 'name' => (string) $r['category_name']], array_slice($roots, 0, 6)),
                'root_count' => count($roots),
            ];
            if (count($list) > 1) { $main[] = $entry; } else { $skeleton[] = $entry; }
        }
        usort($main, static fn($a, $b) => $b['count'] <=> $a['count']);
        usort($skeleton, static fn($a, $b) => strcmp((string) $a['type'], (string) $b['type']));
        json_out(['ok' => true,
            'total' => count($cats),
            'fieldTotal' => (int) $pdo->query('SELECT COUNT(*) FROM cat_field')->fetchColumn(),
            'fieldActive' => (int) $pdo->query('SELECT COUNT(*) FROM cat_field WHERE disabled=0')->fetchColumn(),
            'main' => $main, 'skeleton' => $skeleton]);
    }

    /* ② 分类树（含字段元数据，供引用方渲染树/下拉） */
    if ($refPath === '/api/cat/ref/tree') {
        $type = isset($_GET['type']) ? preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $_GET['type']))) : '';
        /* geo=产地区域本体（GEO·2026-09-07 N4 放行：仅追加）；骨架型（wo/tms/ppd/mkt/mi/kpi/eoee/eem/cost/cip）F21 星图补全量只读通道 */
        if (!in_array($type, ['org', 'mat', 'equ', 'prc', 'qlt', 'doc', 'kb', 'flv', 'rdp', 'sen', 'sfs', 'geo'], true)) {
            /* 静态白名单外：库内实存（如单节点骨架型）放行只读拉取；未知类型拒绝 */
            $chk = $pdo->prepare('SELECT 1 FROM cat_category WHERE ont_type=? AND status="active" LIMIT 1');
            $chk->execute([$type]);
            if (!$chk->fetchColumn()) {
                json_out(['ok' => false, 'error' => '未知本体类型']);
            }
        }
        $rows = [];
        $st = $pdo->prepare('SELECT category_code,category_name,parent_code,node_order,icon,color,description FROM cat_category WHERE ont_type=? AND status="active" ORDER BY node_order,id');
        $st->execute([$type]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) { $rows[] = $c; }
        $codes = array_column($rows, 'category_code');
        $byParent = [];
        foreach ($rows as $r) { $byParent[(string) ($r['parent_code'] ?? '')][] = $r; }
        /* 孤立节点兜底挂根 */
        foreach ($rows as $r) {
            $pc = (string) ($r['parent_code'] ?? '');
            if ($pc !== '' && !in_array($pc, $codes, true)) { $byParent[''][] = $r; }
        }
        $build = function (array $node) use (&$build, $byParent, $pdo): array {
            /* 字段元数据（引用方可选展示；description=分值定义 scale+hint，2026-08-30 C2 认知层） */
            $fs = $pdo->prepare('SELECT field_code,field_name,data_type,enum_values,json_config,description FROM cat_field WHERE category_code=? AND disabled=0 ORDER BY sort_order,id');
            $fs->execute([$node['category_code']]);
            $fields = [];
            foreach ($fs->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $fields[] = [
                    'code' => $f['field_code'], 'name' => $f['field_name'], 'type' => $f['data_type'],
                    'enum' => json_decode((string) ($f['enum_values'] ?? '[]'), true) ?: [],
                    'config' => json_decode((string) ($f['json_config'] ?? ''), true) ?: [],
                    'desc' => (string) ($f['description'] ?? ''),
                ];
            }
            $n = ['code' => $node['category_code'], 'name' => $node['category_name'],
                  'parent' => (string) ($node['parent_code'] ?? ''), 'icon' => (string) ($node['icon'] ?? ''),
                  'color' => (string) ($node['color'] ?? ''), 'desc' => (string) ($node['description'] ?? ''),
                  'fields' => $fields, 'children' => []];
            foreach (($byParent[$node['category_code']] ?? []) as $c) { $n['children'][] = $build($c); }
            return $n;
        };
        $tree = [];
        foreach (($byParent[''] ?? []) as $r) { $tree[] = $build($r); }
        json_out(['ok' => true, 'type' => $type, 'total' => count($rows), 'tree' => $tree]);
    }

    /* ③ 编码 → 名称链 */
    if ($refPath === '/api/cat/ref/path') {
        $code = trim((string) ($_GET['code'] ?? ''));
        if ($code === '') { json_out(['ok' => false, 'error' => '缺少 code']); }
        $rows = [];
        foreach ($pdo->query('SELECT category_code,category_name,parent_code FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $r) { $rows[$r['category_code']] = $r; }
        $names = []; $guard = 0; $cur = $code;
        while ($cur !== '' && isset($rows[$cur]) && $guard++ < 10) {
            array_unshift($names, (string) $rows[$cur]['category_name']);
            $cur = (string) $rows[$cur]['parent_code'];
        }
        json_out(['ok' => true, 'code' => $code, 'path' => implode('>', $names)]);
    }

    /* ④ 枚举项（array/enum 字段字典） */
    if ($refPath === '/api/cat/ref/enum') {
        $ref = trim((string) ($_GET['ref'] ?? ''));
        [$ec, $ef] = array_pad(explode(':', $ref, 2), 2, '');
        $ec = strtoupper(trim($ec)); $ef = trim($ef);
        if ($ec === '' || $ef === '') { json_out(['ok' => false, 'error' => '格式：分类编码:字段编码']); }
        $f = $pdo->prepare('SELECT field_code,field_name,data_type,enum_values,json_config FROM cat_field WHERE category_code=? AND field_code=?');
        $f->execute([$ec, $ef]);
        $fld = $f->fetch(PDO::FETCH_ASSOC);
        if (!$fld) { json_out(['ok' => false, 'error' => '字段不存在']); }
        $items = [];
        if (($fld['data_type'] ?? '') === 'enum') {
            foreach ((array) json_decode((string) ($fld['enum_values'] ?? '[]'), true) as $v) { $items[] = ['label' => (string) $v, 'value' => (string) $v]; }
        } elseif (($fld['data_type'] ?? '') === 'array') {
            foreach ((array) json_decode((string) ($fld['json_config'] ?? '[]'), true) as $v) { $items[] = ['label' => (string) $v, 'value' => (string) $v]; }
        }
        json_out(['ok' => true, 'ref' => $ref, 'field' => $fld['field_name'], 'items' => $items]);
    }

    /* ⑤ 品类联动规则（产品分类 → 配方/工艺分类候选 · 品类即规则 · 2026-08-31 老路 link 下沉本体）
       rule_type=推导 + rule_name LIKE '品类联动%'；action_expr={"formula":[...],"proc":[...]} 优先级顺序 */
    if ($refPath === '/api/cat/ref/link') {
        $link = [];
        $st = $pdo->query("SELECT category_code, rule_name, action_expr, description FROM cat_infer_rule WHERE rule_type='推导' AND rule_name LIKE '品类联动%' AND enabled=1");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pc = (string) $r['category_code'];
            $act = json_decode((string) ($r['action_expr'] ?? '{}'), true) ?: [];
            $link[$pc] = [
                'formula' => array_values(array_filter((array) ($act['formula'] ?? []), fn($x) => $x !== '')),
                'proc' => array_values(array_filter((array) ($act['proc'] ?? []), fn($x) => $x !== '')),
            ];
        }
        json_out(['ok' => true, 'link' => $link]);
    }
    /* ⑥ 节点下钻三链路聚合（F21 本体星图·2026-09-07：字段/挂载/血缘 全 GET 只读零写）
       挂载 = cat_instance 实例 + category_ref_map 域引用 + form_defs 业务表单 + 其它分类字段 fk_ref 互引；
       血缘 = data_lineage 与本节点 code/name 相关记录 + cat_logs obj_key 审计轨迹（稀疏如实，空态由前端文案） */
    if ($refPath === '/api/cat/ref/node') {
        $code = strtoupper(trim((string) ($_GET['code'] ?? '')));
        if ($code === '' || !preg_match('/^[A-Z0-9_\-]{1,64}$/', $code)) { json_out(['ok' => false, 'error' => '缺少/非法 code']); }
        $st = $pdo->prepare('SELECT category_code,category_name,parent_code,icon,color,description,category_type,ont_type,status FROM cat_category WHERE category_code=? LIMIT 1');
        $st->execute([$code]);
        $node = $st->fetch(PDO::FETCH_ASSOC);
        if (!$node) { json_out(['ok' => false, 'error' => '节点不存在']); }
        /* 面包屑：code → 根 名称链 */
        $all = [];
        foreach ($pdo->query('SELECT category_code,category_name,parent_code FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $r) { $all[$r['category_code']] = $r; }
        $pathNames = []; $guard = 0; $cur = $code;
        while ($cur !== '' && isset($all[$cur]) && $guard++ < 12) {
            array_unshift($pathNames, (string) $all[$cur]['category_name']);
            $cur = (string) $all[$cur]['parent_code'];
        }
        /* 字段（disabled=0 与既有 tree 内嵌口径一致） */
        $fld = $pdo->prepare('SELECT field_code,field_name,data_type,is_required,is_unique,enum_values,json_config,fk_ref,field_group,sort_order,description FROM cat_field WHERE category_code=? AND disabled=0 ORDER BY sort_order,id');
        $fld->execute([$code]);
        $fields = [];
        foreach ($fld->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $fields[] = [
                'code' => (string) $f['field_code'], 'name' => (string) $f['field_name'], 'type' => (string) $f['data_type'],
                'required' => (int) $f['is_required'] === 1, 'unique' => (int) $f['is_unique'] === 1,
                'group' => (string) ($f['field_group'] ?? ''), 'sort' => (int) ($f['sort_order'] ?? 0),
                'fk' => (string) ($f['fk_ref'] ?? ''), 'desc' => (string) ($f['description'] ?? ''),
                'enum' => json_decode((string) ($f['enum_values'] ?? '[]'), true) ?: [],
                'config' => json_decode((string) ($f['json_config'] ?? ''), true) ?: [],
            ];
        }
        /* 挂载 */
        $inst = $pdo->prepare('SELECT inst_code,inst_name,inst_path FROM cat_instance WHERE category_code=? AND status="active" ORDER BY id LIMIT 100');
        $inst->execute([$code]);
        $refs = $pdo->prepare('SELECT domain_type,label FROM category_ref_map WHERE category_code=? ORDER BY id');
        $refs->execute([$code]);
        $forms = $pdo->prepare('SELECT code,name,ont_type FROM form_defs WHERE category_code=? AND enabled=1 ORDER BY id LIMIT 100');
        $forms->execute([$code]);
        $fref = $pdo->prepare('SELECT category_code,field_code,field_name,field_group FROM cat_field WHERE fk_ref=? AND disabled=0 ORDER BY category_code,sort_order,id LIMIT 100');
        $fref->execute([$code]);
        /* 血缘：data_lineage from/to 命中 code 或名称；cat_logs obj_key 命中 code */
        $lg = $pdo->prepare("SELECT engine,from_type,from_id,from_name,to_type,to_id,to_name,relation,operator,detail,created_at FROM data_lineage WHERE from_id=? OR to_id=? OR from_name=? OR to_name=? ORDER BY id DESC LIMIT 50");
        $lg->execute([$code, $code, $node['category_name'], $node['category_name']]);
        $logs = $pdo->prepare('SELECT id,action,obj_type,obj_key,detail,username,created_at FROM cat_logs WHERE obj_key=? ORDER BY id DESC LIMIT 100');
        $logs->execute([$code]);
        /* 🔗 S4 全链回溯（2026-09-19 掘其用）：接 S3 的 LineageService::trace() —— 多跳 + 两表合查
           口径：原 records 保留（向后兼容）；新增 chain 供图形化展示（星图看结构 + 链路看复盘）
           边界：本节点在边表里以【本体编码 code】出现（如 frm_master#FRM-...），故按 type=code 回溯 */
        $chain = ['ok' => false, 'chain' => [], 'upstream' => [], 'downstream' => [], 'nodes' => 0, 'edges' => 0, 'note' => '血缘回溯不可用'];
        try {
            require_once __DIR__ . '/../app/Services/LineageService.php';
            $chain = LineageService::traceByClass($code, $code, 3);
        } catch (Throwable $e) { /* 回溯失败不阻断本页（如实留 note） */ }
        json_out([
            'ok' => true,
            'node' => [
                'code' => $node['category_code'], 'name' => $node['category_name'],
                'parent' => (string) ($node['parent_code'] ?? ''), 'icon' => (string) ($node['icon'] ?? ''),
                'color' => (string) ($node['color'] ?? ''), 'desc' => (string) ($node['description'] ?? ''),
                'type' => (string) ($node['category_type'] ?? ''), 'ont_type' => (string) ($node['ont_type'] ?? ''),
                'status' => (string) ($node['status'] ?? ''), 'path' => $pathNames,
            ],
            'fields' => $fields,
            'fieldTotal' => (int) $pdo->query('SELECT COUNT(*) FROM cat_field WHERE category_code="' . $code . '"')->fetchColumn(),
            'fieldTotalActive' => count($fields),
            'mounts' => [
                'instances' => $inst->fetchAll(PDO::FETCH_ASSOC),
                'refs' => $refs->fetchAll(PDO::FETCH_ASSOC),
                'forms' => $forms->fetchAll(PDO::FETCH_ASSOC),
                'fieldRefs' => $fref->fetchAll(PDO::FETCH_ASSOC),
            ],
            'lineage' => [
                'records' => $lg->fetchAll(PDO::FETCH_ASSOC),
                'logs' => $logs->fetchAll(PDO::FETCH_ASSOC),
                /* 🔗 S4：多跳全链（S3 traceByClass 产物）—— frontend 据此画链路 */
                'chain' => (array) ($chain['chain'] ?? []),
                'chain_up' => (array) ($chain['upstream'] ?? []),
                'chain_down' => (array) ($chain['downstream'] ?? []),
                'chain_by_class' => (array) ($chain['by_class'] ?? []),
                'chain_nodes' => (int) ($chain['nodes'] ?? 0),
                'chain_edges' => (int) ($chain['edges'] ?? 0),
                'chain_note' => (string) ($chain['note'] ?? ''),
            ],
        ]);
    }
    json_out(['ok' => false, 'error' => '未知子路径']);
}
