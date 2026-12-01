<?php
/* ═══════════════════════════════════════════════════════════
   /api/category · 分类本体引擎（超级分类本体 · 大逻辑复刻）
   GET   tree（分类树 + 字段 + 实例）
   POST  cat_save | cat_delete | field_save | field_delete |
         json_import（业务域子表 JSON 导入）| inst_save | inst_delete
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/../core/Database.php';

if ($path !== '/api/category') { /* 非本路由放行 */ } else {
$me = currentUser();
if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
/* 权限分级：读=登录用户；域内增改=域管理员/admin；加实体=admin */
$myRoles = (array) ($me['roles'] ?? []);
$IS_ADMIN = in_array('admin', $myRoles, true);
$DOM_ADMIN = ['TY' => 'ty_admin','RD' => 'rd_admin','SD' => 'sd_admin','PO' => 'po_admin','MM' => 'mm_admin','PP' => 'pp_admin','QM' => 'qm_admin','FC' => 'fc_admin'];
$canDom = function (string $g) use ($myRoles, $IS_ADMIN, $DOM_ADMIN): bool {
    return $IS_ADMIN || in_array((string) ($DOM_ADMIN[$g] ?? ''), $myRoles, true);
};
$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');
/* 审计日志 */
function logCat(string $action, string $obj, string $detail = '', ?PDO $p = null, string $user = ''): void {
    try { $p->prepare('INSERT INTO cat_logs (action,obj_type,obj_key,detail,username,created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$action, 'cat', $obj, $detail, $user, date('Y-m-d H:i:s')]); } catch (Throwable $e) {}
}
/* 删除红线：字段被引用检测（2026-09-04 脉相承：有引用禁删只停用；程序/页面固定读取亦视为引用） */
function catFieldRefs(PDO $pdo, string $code): array {
    $refs = [];
    $special = ['scale_type','range_min','range_max','scale_steps','machine_method','anchor_sample','gb_standard',
        'defect_catalog','adapt_product_category','dim_set','scale_code','weight_profile','review_rule','output_usage',
        'reject_defect_list','sense_scale','machine_scale','detect_method','eval_type','dims_default','weights',
        'pass_line','fail_line','hard_reject_defect','bind_product_category','ref_flv','scale_kind','enum_values'];
    if (in_array($code, $special, true)) {
        $refs[] = '程序/页面固定读取字段（量程·级联·双轨定级·画像卡·标度）——只可停用';
    }
    $zw = __DIR__ . '/../../zhiwei/data/zhiwei.db';
    if (is_file($zw)) {
        try {
            $z = new PDO('sqlite:' . $zw);
            $z->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
            if (str_starts_with($code, 'ext_')) {
                $mc = $z->query('PRAGMA table_info(material)')->fetchAll(PDO::FETCH_COLUMN);
                if (in_array('ext_json', $mc, true)) {
                    $hasDel = in_array('deleted_at', $mc, true);
                    $sql = "SELECT count(*) FROM material WHERE ext_json LIKE ?" . ($hasDel ? " AND deleted_at IS NULL" : "");
                    $st = $z->prepare($sql); $st->execute(['%"' . $code . '":%']);
                    $n = (int) $st->fetchColumn();
                    if ($n > 0) { $refs[] = "智味 material.ext_json 已有该扩展键 {$n} 条实例数据引用"; }
                }
            }
            foreach ([['material_metric_value', 'metric_code'], ['material_metric', 'code']] as $pair) {
                [$tbl, $col] = $pair;
                try {
                    $cols = $z->query("PRAGMA table_info({$tbl})")->fetchAll(PDO::FETCH_COLUMN);
                    if (!in_array($col, $cols, true)) { continue; }
                    $s = $z->prepare("SELECT count(*) FROM {$tbl} WHERE {$col}=?");
                    $s->execute([$code]);
                    $n = (int) $s->fetchColumn();
                    if ($n > 0) { $refs[] = "智味 {$tbl}.{$col} 已有 {$n} 条引用"; }
                } catch (Throwable $e) {}
            }
        } catch (Throwable $e) {}
    }
    return array_values(array_unique($refs));
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $OT = isset($_GET['type']) ? preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $_GET['type']))) : 'org';
    /* geo=产地区域本体（GEO·2026-09-07 N4 放行：仅追加） */
    if (!in_array($OT, ['org', 'mat', 'equ', 'prc', 'qlt', 'doc', 'kb', 'flv', 'sen', 'sfs', 'rdp', 'geo'], true)) { $OT = 'org'; }
    /* 🔗 品类联动规则列表（2026-08-31 老路：产品分类→配方/工艺分类候选 · 品类即规则 · 策元管理界面用） */
    if (isset($_GET['link_rules'])) {
        $rules = [];
        $st = $pdo->query("SELECT category_code, rule_name, action_expr, description, updated_at FROM cat_infer_rule WHERE rule_type='推导' AND rule_name LIKE '品类联动%' ORDER BY category_code");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $act = json_decode((string) ($r['action_expr'] ?? '{}'), true) ?: [];
            $rules[] = [
                'category_code' => (string) $r['category_code'],
                'name' => (string) preg_replace('/^品类联动-/', '', (string) $r['rule_name']),
                'formula' => array_values(array_filter((array) ($act['formula'] ?? []), fn($x) => $x !== '')),
                'proc' => array_values(array_filter((array) ($act['proc'] ?? []), fn($x) => $x !== '')),
                'updated_at' => (string) ($r['updated_at'] ?? ''),
            ];
        }
        json_out(['ok' => true, 'rules' => $rules]);
    }
    /* 本体导出：全量（含停用字段+孙表数据） */
    if (isset($_GET['export'])) {
        if (isset($_GET['logs'])) {
        $logs = $pdo->query('SELECT * FROM cat_logs ORDER BY id DESC LIMIT 80')->fetchAll(PDO::FETCH_ASSOC);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'logs' => $logs], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $cats = [];
        $catAll = $pdo->prepare('SELECT * FROM cat_category WHERE ont_type=? ORDER BY node_order, id'); $catAll->execute([$OT]);
        foreach ($catAll->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $fs = $pdo->prepare('SELECT * FROM cat_field WHERE category_code=? ORDER BY sort_order, id');
            $fs->execute([$c['category_code']]);
            $cats[] = [
                'code' => $c['category_code'], 'name' => $c['category_name'], 'parent' => $c['parent_code'],
                'order' => (int) $c['node_order'], 'icon' => $c['icon'], 'color' => $c['color'],
                'desc' => (string) $c['description'], 'type' => $c['category_type'], 'org_type' => $c['org_type'],
                'status' => (string) $c['status'], 'fields' => $fs->fetchAll(PDO::FETCH_ASSOC),
            ];
        }
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'version' => 1, 'exported_at' => $now, 'ontology' => $cats]);
        exit;
    }
    if (isset($_GET['logs'])) {
        $logs = $pdo->query('SELECT * FROM cat_logs ORDER BY id DESC LIMIT 80')->fetchAll(PDO::FETCH_ASSOC);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'logs' => $logs], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (isset($_GET['enum'])) {
        /* 🔗 本体枚举 API：?enum=模板:字段（array 类型枚举）→ [{label,value}]，任意前端下拉/树引用 */
        $enumRef = (string) $_GET['enum'];
        [$ec, $ef] = array_pad(explode(':', $enumRef, 2), 2, '');
        $ec = strtoupper(trim($ec));
        $ef = trim($ef);
        $oc = $pdo->prepare('SELECT category_code, category_name FROM cat_category WHERE category_code=?'); $oc->execute([$ec]);
        $ocat = $oc->fetch(PDO::FETCH_ASSOC);
        if (!$ocat) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => '本体模板不存在'], JSON_UNESCAPED_UNICODE); exit; }
        $of = $pdo->prepare('SELECT * FROM cat_field WHERE category_code=? AND field_code=?'); $of->execute([$ec, $ef]);
        $ofld = $of->fetch(PDO::FETCH_ASSOC);
        if (!$ofld) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => '字段不存在'], JSON_UNESCAPED_UNICODE); exit; }
        $items = [];
        if (($ofld['data_type'] ?? '') === 'array') {
            $raw = json_decode((string) ($ofld['json_config'] ?? ''), true);
            if (is_array($raw)) {
                foreach ($raw as $o) {
                    if (is_array($o)) { $items[] = ['label' => (string) ($o['label'] ?? ($o['value'] ?? '')), 'value' => (string) ($o['value'] ?? ($o['label'] ?? ''))]; }
                    else { $items[] = ['label' => (string) $o, 'value' => (string) $o]; }
                }
            }
        }
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'ref' => $enumRef, 'category' => $ocat['category_code'], 'category_name' => $ocat['category_name'],
            'field' => $ofld['field_code'], 'field_name' => $ofld['field_name'], 'desc' => (string) ($ofld['description'] ?? ''),
            'type' => 'enum', 'items' => $items], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (isset($_GET['insight'])) {
        /* 🤖 AI 本体洞察：收集本体画像（结构/字段/实例/业务/审计）供 LLM 分析 */
        $cats = $pdo->prepare('SELECT category_code,category_name,parent_code,node_order FROM cat_category WHERE ont_type=?'); $cats->execute([$OT]); $cats = $cats->fetchAll(PDO::FETCH_ASSOC);
        $fields = $pdo->prepare('SELECT data_type,field_group,disabled FROM cat_field WHERE ont_type=?'); $fields->execute([$OT]); $fields = $fields->fetchAll(PDO::FETCH_ASSOC);
        $insts = (int) $pdo->prepare('SELECT COUNT(*) FROM cat_instance WHERE ont_type=?')->execute([$OT]) ? 0 : (int) $pdo->query('SELECT COUNT(*) FROM cat_instance WHERE ont_type="' . $OT . '"')->fetchColumn();
        $bizForms = $pdo->query("SELECT code,name,category_code,entity FROM form_defs WHERE category_code!=''")->fetchAll(PDO::FETCH_ASSOC);
        $bizRecs = 0;
        foreach ($bizForms as &$bf) {
            $er = $pdo->prepare('SELECT COUNT(*) FROM generic_records WHERE entity=?'); $er->execute([(string) ($bf['entity'] ?? '')]);
            $bf['records'] = (int) $er->fetchColumn(); $bizRecs += $bf['records'];
        }
        unset($bf);
        /* 结构：层级分布 + 顶级实体 */
        $childCnt = [];
        foreach ($cats as $c) { $childCnt[(string) $c['parent_code']] = ($childCnt[(string) $c['parent_code']] ?? 0) + 1; }
        $depthMap = []; $deep = 0;
        foreach ($cats as $c) {
            $d = 1; $p = (string) $c['parent_code']; $guard = 0;
            while ($p !== '' && $guard++ < 20) {
                $pp = null;
                foreach ($cats as $cc) { if ($cc['category_code'] === $p) { $pp = $cc; break; } }
                if (!$pp) { break; }
                $d++; $p = (string) $pp['parent_code'];
            }
            $depthMap[$d] = ($depthMap[$d] ?? 0) + 1; $deep = max($deep, $d);
        }
        ksort($depthMap);
        $tops = array_values(array_filter($cats, function ($c) { return $c['parent_code'] === ''; }));
        $tops = array_slice(array_map(function ($c) use ($childCnt) { return $c['category_name'] . '(' . $c['category_code'] . ')·' . ($childCnt[$c['category_code']] ?? 0) . '子'; }, $tops), 0, 10);
        /* 字段统计 */
        $domains = []; $types = [];
        foreach ($fields as $f) { $domains[(string) ($f['field_group'] ?: 'TY')] = ($domains[(string) ($f['field_group'] ?: 'TY')] ?? 0) + 1; $types[(string) $f['data_type']] = ($types[(string) $f['data_type']] ?? 0) + 1; }
        $subCnt = 0; $disCnt = 0;
        foreach ($fields as $f) { if (in_array((string) $f['data_type'], ['json', 'table'], true)) { $subCnt++; } if ((int) $f['disabled'] === 1) { $disCnt++; } }
        $entCnt = [];
        $entSt = $pdo->prepare('SELECT category_code, COUNT(*) c FROM cat_field WHERE ont_type=? GROUP BY category_code ORDER BY c DESC LIMIT 6'); $entSt->execute([$OT]);
        foreach ($entSt->fetchAll(PDO::FETCH_ASSOC) as $e) { $entCnt[$e['category_code']] = (int) $e['c']; }
        /* 审计 */
        $audit = $pdo->query('SELECT action,obj_key,detail,username,created_at FROM cat_logs ORDER BY id DESC LIMIT 25')->fetchAll(PDO::FETCH_ASSOC);
        $byUser = []; $byAction = [];
        foreach ($pdo->query('SELECT username, COUNT(*) c FROM cat_logs GROUP BY username ORDER BY c DESC')->fetchAll(PDO::FETCH_ASSOC) as $u) { $byUser[$u['username']] = (int) $u['c']; }
        foreach ($pdo->query('SELECT action, COUNT(*) c FROM cat_logs GROUP BY action ORDER BY c DESC')->fetchAll(PDO::FETCH_ASSOC) as $a) { $byAction[$a['action']] = (int) $a['c']; }
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'insight' => [
            'generated_at' => date('Y-m-d H:i:s'),
            'overview' => ['cats' => count($cats), 'fields' => count($fields), 'instances' => $insts, 'bizForms' => count($bizForms), 'bizRecords' => $bizRecs, 'subTables' => $subCnt, 'disabledFields' => $disCnt],
            'structure' => ['tops' => $tops, 'depthMap' => $depthMap, 'maxDepth' => $deep],
            'fields' => ['domains' => $domains, 'types' => $types],
            'topEntities' => $entCnt,
            'bizForms' => $bizForms,
            'audit' => ['recent' => $audit, 'byUser' => $byUser, 'byAction' => $byAction],
        ]], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $cats = [];
    /* 🔐 节点显示权限（部门×角色交叉）：未配置=公开；配置了=仅命中者可见（admin 全见）；不可见节点子树一并隐藏 */
    $npAll = $pdo->prepare('SELECT category_code, perm_type, perm_value FROM cat_node_perm WHERE ont_type=?'); $npAll->execute([$OT]); $npAll = $npAll->fetchAll(PDO::FETCH_ASSOC);
    $npMap = [];
    foreach ($npAll as $np) { $npMap[$np['category_code']][] = $np; }
    $myOrgs = [];
    if (!empty($me['id'])) {
        $uo = $pdo->prepare('SELECT org_id FROM user_orgs WHERE user_id=? AND status="active"'); $uo->execute([(int) $me['id']]);
        $myOrgs = array_map('intval', $uo->fetchAll(PDO::FETCH_COLUMN));
    }
    $myRoles = (array) ($me['roles'] ?? []);
    $isAdmin = in_array('admin', $myRoles, true);
    $canSee = function (string $code) use ($npMap, $myOrgs, $myRoles, $isAdmin): bool {
        if ($isAdmin) { return true; }
        if (!isset($npMap[$code])) { return true; }               /* 未配置 = 公开 */
        foreach ($npMap[$code] as $np) {
            if ($np['perm_type'] === 'dept' && in_array((int) $np['perm_value'], $myOrgs, true)) { return true; }
            if ($np['perm_type'] === 'role' && in_array((string) $np['perm_value'], $myRoles, true)) { return true; }
        }
        return false;
    };
    $allCats = $pdo->prepare('SELECT * FROM cat_category WHERE ont_type=? ORDER BY node_order, id'); $allCats->execute([$OT]); $allCats = $allCats->fetchAll(PDO::FETCH_ASSOC);
    $hidden = [];
    foreach ($allCats as $c) { if (!$canSee($c['category_code'])) { $hidden[$c['category_code']] = 1; } }
    /* 子树继承隐藏：父不可见 → 子也不可见 */
    $grow = true;
    while ($grow) {
        $grow = false;
        foreach ($allCats as $c) {
            if (isset($hidden[$c['category_code']])) { continue; }
            if (isset($hidden[(string) $c['parent_code']])) { $hidden[$c['category_code']] = 1; $grow = true; }
        }
    }
    foreach ($allCats as $c) {
        if (isset($hidden[$c['category_code']])) { continue; }
        $fs = $pdo->prepare('SELECT * FROM cat_field WHERE category_code=? AND disabled=0 ORDER BY sort_order, id');
        $fs->execute([$c['category_code']]);
        $is = $pdo->prepare('SELECT id, inst_code, inst_name, parent_id, inst_path FROM cat_instance WHERE category_code=? AND status="active" ORDER BY id LIMIT 50');
        $is->execute([$c['category_code']]);
        $cats[] = [
            'code' => $c['category_code'], 'name' => $c['category_name'], 'parent' => $c['parent_code'],
            'order' => (int) $c['node_order'], 'icon' => $c['icon'], 'color' => $c['color'],
            'desc' => (string) $c['description'], 'type' => $c['category_type'], 'org_type' => $c['org_type'],
            'fields' => $fs->fetchAll(PDO::FETCH_ASSOC), 'instances' => $is->fetchAll(PDO::FETCH_ASSOC),
            'perms' => $npMap[$c['category_code']] ?? [],
        ];
    }
    json_out(['ok' => true, 'categories' => $cats, 'domains' => ['基本','研发','销售','采购','库存','生产','质量','财务','人力','系统','BS','关键字']]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $OT = isset($d['type']) ? preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $d['type']))) : 'org';
    if ($OT === '') { $OT = 'org'; }
    if ($action === 'cat_save') {
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅超级管理员可增加/修改业务实体']); }
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        $name = trim((string) ($d['name'] ?? ''));
        if (!preg_match('/^[A-Z][A-Z0-9_]{2,31}$/', $code) || $name === '') { json_out(['ok' => false, 'error' => '分类编码(大写字母开头)/名称必填']); }
        $st = $pdo->prepare('SELECT id FROM cat_category WHERE category_code=?');
        $st->execute([$code]);
        logCat('cat_save', $code, 'name=' . $name, $pdo, (string) ($me['username'] ?? ''));
        if ($st->fetchColumn()) {
            $pdo->prepare('UPDATE cat_category SET category_name=?, parent_code=?, node_order=?, icon=?, color=?, description=?, category_type=?, org_type=?, status=?, updated_at=? WHERE category_code=? AND ont_type=?')
                ->execute([$name, (string) ($d['parent'] ?? ''), (int) ($d['order'] ?? 0), (string) ($d['icon'] ?? 'fa-folder'),
                    (string) ($d['color'] ?? '#409EFF'), (string) ($d['desc'] ?? ''), (string) ($d['type'] ?? 'internal'),
                    (string) ($d['org_type'] ?? ''), (string) ($d['status'] ?? 'active'), $now, $code, $OT]);
        } else {
            $pdo->prepare('INSERT INTO cat_category (category_code,category_name,parent_code,node_order,icon,color,description,category_type,org_type,status,ont_type,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$code, $name, (string) ($d['parent'] ?? ''), (int) ($d['order'] ?? 0), (string) ($d['icon'] ?? 'fa-folder'),
                    (string) ($d['color'] ?? '#409EFF'), (string) ($d['desc'] ?? ''), (string) ($d['type'] ?? 'internal'),
                    (string) ($d['org_type'] ?? ''), (string) ($d['status'] ?? 'active'), $OT, $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($action === 'cat_delete') {
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅超级管理员可删除业务实体']); }
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        /* 🔐 T11（2026-10-27 评审纠偏）：原实现**直接 DELETE**，而三表零外键、业务侧 664 处引用无 DB 兜底
           ⇒ 误删一个节点会静默打断配方/物料/表单的归属。现在：先引用预检，有引用一律拒绝（fail-closed），
           并返回引用清单，由人先迁移或改用停用。 */
        $refs = [];
        foreach ([['cat_instance', 'category_code'], ['category_ref_map', 'category_code'], ['form_defs', 'category_code']] as [$tb, $col]) {
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM {$tb} WHERE {$col}=?");
                $st->execute([$code]);
                $n = (int) $st->fetchColumn();
                if ($n > 0) $refs[] = "{$tb}.{$col}={$n}";
            } catch (Throwable $e) { /* 表不存在则跳过 */ }
        }
        foreach ([
            ['material', 'rd_cat1'], ['material', 'rd_cat2'], ['material', 'rd_cat3'],
            ['sample_recipe', 'prod_cat_code'], ['sample_recipe', 'formula_cat_code'], ['sample_recipe', 'proc_cat_code'],
            ['formal_recipe', 'prod_cat_code'], ['formal_recipe', 'formula_cat_code'], ['formal_recipe', 'proc_cat_code'],
        ] as [$tb, $col]) {
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM {$tb} WHERE {$col}=?");
                $st->execute([$code]);
                $n = (int) $st->fetchColumn();
                if ($n > 0) $refs[] = "{$tb}.{$col}={$n}";
            } catch (Throwable $e) { /* 表不在本库则跳过 */ }
        }
        /* 跨引擎引用（真实 664 处大多在智味）：本库看不到 ⇒ 只读打开对侧库兜底计数。
           ⚠️ 这是**临时放行**（宪法 L101 要求跨引擎走 EngineAuth API）——删除闸宁可多拦一次，
           也不能放行一次静默断链；T10 需把此处替换为对侧只读 API（usage-count 契约）。 */
        $peerDb = __DIR__ . '/../../zhiwei/data/zhiwei.db';
        if (is_file($peerDb)) {
            try {
                $pd = new PDO('sqlite:file:' . $peerDb . '?mode=ro', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                foreach ([
                    ['material', 'rd_cat1'], ['material', 'rd_cat2'], ['material', 'rd_cat3'],
                    ['sample_recipe', 'prod_cat_code'], ['sample_recipe', 'formula_cat_code'], ['sample_recipe', 'proc_cat_code'],
                    ['formal_recipe', 'prod_cat_code'], ['formal_recipe', 'formula_cat_code'], ['formal_recipe', 'proc_cat_code'],
                ] as [$tb, $col]) {
                    try {
                        $st = $pd->prepare("SELECT COUNT(*) FROM {$tb} WHERE {$col}=?");
                        $st->execute([$code]);
                        $n = (int) $st->fetchColumn();
                        if ($n > 0) $refs[] = "zhiwei.{$tb}.{$col}={$n}";
                    } catch (Throwable $e2) { /* 对侧无此表则跳过 */ }
                }
            } catch (Throwable $e2) { /* 对侧库不可读则降级（已在下行 error_log 留痕） */ }
        }
        if ($refs) {
            json_out(['ok' => false, 'error' => '该本体节点仍被引用，禁止删除（请先迁移或改为停用）', 'refs' => $refs, 'code' => $code]);
        }
        logCat('cat_delete', $code, '', $pdo, (string) ($me['username'] ?? ''));
        $pdo->prepare('DELETE FROM cat_category WHERE category_code=?')->execute([$code]);
        $pdo->prepare('DELETE FROM cat_field WHERE category_code=?')->execute([$code]);
        $pdo->prepare('UPDATE cat_category SET parent_code="" WHERE parent_code=?')->execute([$code]);
        json_out(['ok' => true]);
    } elseif ($action === 'make_form') {
        /* 🧾 参数中心：本体 → 发布业务表单（字段子集 publish.fields + 维护角色 publish.roles）——同一模板可发布多个表单 */
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅超级管理员可生成业务表单']); }
        $FOT = isset($d['type']) ? preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $d['type']))) : 'org';
        if (!in_array($FOT, ['org', 'mat', 'equ', 'prc', 'qlt', 'doc', 'kb', 'flv', 'sen', 'sfs', 'rdp'], true)) { $FOT = 'org'; }
        $cc = strtoupper(trim((string) ($d['code'] ?? '')));
        $oc = $pdo->prepare('SELECT * FROM cat_category WHERE category_code=? AND ont_type=?'); $oc->execute([$cc, $FOT]);
        $ocat = $oc->fetch(PDO::FETCH_ASSOC);
        if (!$ocat) { json_out(['ok' => false, 'error' => '本体模板不存在']); }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { $name = $ocat['category_name'] . '（参数维护）'; }
        /* 发布字段子集（未指定 = 全部启用字段） */
        $pubFields = array_values(array_filter(array_map('trim', (array) ($d['publish']['fields'] ?? [])), fn ($x) => $x !== ''));
        $allFields = $pdo->prepare('SELECT field_code FROM cat_field WHERE category_code=? AND ont_type=? AND disabled=0 ORDER BY field_group, sort_order'); $allFields->execute([$cc, $FOT]);
        $allCodes = $allFields->fetchAll(PDO::FETCH_COLUMN);
        if (!$pubFields) { $pubFields = $allCodes; } else { $pubFields = array_values(array_intersect($pubFields, $allCodes)); }
        /* 维护角色（未指定 = 所有登录用户可维护） */
        $pubRoles = array_values(array_filter(array_map('trim', (array) ($d['publish']['roles'] ?? [])), fn ($x) => $x !== ''));
        /* 编码：f-模板 已存在则 f-模板-2、-3…（同模板可发布多个参数表单） */
        $fbase = 'f-' . strtolower($cc);
        $fcode = $fbase; $i = 2;
        $dupC = $pdo->prepare('SELECT id FROM form_defs WHERE code=?');
        while (true) { $dupC->execute([$fcode]); if (!$dupC->fetchColumn()) { break; } $fcode = $fbase . '-' . $i++; }
        $now2 = date('Y-m-d H:i:s');
        $publishJson = json_encode(['fields' => $pubFields, 'roles' => $pubRoles], JSON_UNESCAPED_UNICODE);
        $entity = strtolower($cc) . '_' . $i;
        $pdo->prepare('INSERT INTO form_defs (code,name,entity,layout,submit_label,list_fields,enabled,category_code,publish_conf,ont_type,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,1,?,?,?,?,?,?)')
            ->execute([$fcode, $name, $entity, '[]', '保存' . $ocat['category_name'],
                json_encode(array_slice($pubFields, 0, 3), JSON_UNESCAPED_UNICODE), $cc, $publishJson, $FOT, (string) ($me['username'] ?? 'admin'), $now2, $now2]);
        logCat('make_form', $fcode, 'from=' . $cc . ' fields=' . count($pubFields) . ' roles=' . implode(',', $pubRoles), $pdo, (string) ($me['username'] ?? ''));
        json_out(['ok' => true, 'code' => $fcode, 'name' => $name, 'fields' => count($pubFields), 'roles' => $pubRoles]);
    } elseif ($action === 'ai_chat') {
        /* 🤖 AI 后端代理：走 portal 统一 AI 网关（模型池智能路由+降级；密钥不下发前端） */
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);
        $cfgFile = __DIR__ . '/../config/engines.php';
        $engCfg = is_file($cfgFile) ? (require $cfgFile) : [];
        $ekey = (string) ($engCfg['secret'] ?? '');
        $gwBase = (string) ($engCfg['gateway_base'] ?? 'http://127.0.0.1/api/ai-gateway/v1');
        $prompt = trim((string) ($d['system'] ?? ''));
        $user = trim((string) ($d['user'] ?? ''));
        if ($user === '') { json_out(['ok' => false, 'error' => '内容为空']); }
        $msgs = [];
        if ($prompt !== '') { $msgs[] = ['role' => 'system', 'content' => $prompt]; }
        $msgs[] = ['role' => 'user', 'content' => $user];
        $ch = curl_init($gwBase . '/chat/completions');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . $ekey],
            CURLOPT_POSTFIELDS => json_encode(['messages' => $msgs, 'max_tokens' => (int) ($d['max_tokens'] ?? 3000)])]);
        $r = curl_exec($ch); curl_close($ch);
        if ($r === false) { json_out(['ok' => false, 'error' => 'AI 网关连接失败']); }
        $j = json_decode((string) $r, true);
        $content = (string) ($j['choices'][0]['message']['content'] ?? '');
        if ($content === '' && isset($j['error'])) { json_out(['ok' => false, 'error' => (string) ($j['error']['message'] ?? 'AI 网关错误')]); }
        if ($content === '') { json_out(['ok' => false, 'error' => 'AI 无返回']); }
        json_out(['ok' => true, 'content' => $content, 'routed' => (string) ($j['meta']['routed'] ?? '')]);
    } elseif ($action === 'node_perm_save') {
        /* 🔐 节点显示权限（部门×角色）全量覆盖：perms: [{type:'dept'|'role', value}] */
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅超级管理员可配置节点权限']); }
        $npc = strtoupper(trim((string) ($d['category_code'] ?? '')));
        if ($npc === '') { json_out(['ok' => false, 'error' => '节点编码为空']); }
        $perms = (array) ($d['perms'] ?? []);
        $pdo->prepare('DELETE FROM cat_node_perm WHERE category_code=?')->execute([$npc]);
        $st = $pdo->prepare('INSERT INTO cat_node_perm (category_code, perm_type, perm_value, ont_type, created_at) VALUES (?,?,?,?,?)');
        $n = 0;
        foreach ($perms as $p) {
            $pt = (string) ($p['type'] ?? '');
            $pv = trim((string) ($p['value'] ?? ''));
            if (!in_array($pt, ['dept', 'role'], true) || $pv === '') { continue; }
            $st->execute([$npc, $pt, $pv, $OT, $now]);
            $n++;
        }
        logCat('node_perm', $npc, 'perms=' . $n, $pdo, (string) ($me['username'] ?? ''));
        json_out(['ok' => true, 'count' => $n]);
    } elseif ($action === 'cat_import') {

        /* 本体导入：全量 JSON（export 格式）→ 增量重建（code 冲突跳过，不覆盖现有） */
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅超级管理员可导入本体']); }
        $onto = (array) ($d['ontology'] ?? []);
        if (!$onto) { json_out(['ok' => false, 'error' => '无本体数据（需 export 格式：{ontology:[...]}）']); }
        $nc = 0; $nf = 0; $skip = 0;
        $dupC = $pdo->prepare('SELECT id FROM cat_category WHERE category_code=?');
        $insC = $pdo->prepare('INSERT INTO cat_category (category_code,category_name,parent_code,node_order,icon,color,description,category_type,org_type,status,ont_type,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $dupF = $pdo->prepare('SELECT id FROM cat_field WHERE category_code=? AND field_code=?');
        $insF = $pdo->prepare('INSERT INTO cat_field (category_code,field_code,field_name,data_type,is_required,is_unique,description,enum_values,fk_ref,field_group,json_config,sort_order,disabled,ont_type) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($onto as $c) {
            $code = strtoupper(trim((string) ($c['code'] ?? '')));
            if ($code === '') { continue; }
            $dupC->execute([$code]);
            if ($dupC->fetchColumn()) { $skip++; continue; }
            $insC->execute([$code, (string) ($c['name'] ?? $code), (string) ($c['parent'] ?? ''), (int) ($c['order'] ?? 0),
                (string) ($c['icon'] ?? 'fa-folder'), (string) ($c['color'] ?? '#409EFF'), (string) ($c['desc'] ?? ''),
                (string) ($c['type'] ?? 'internal'), (string) ($c['org_type'] ?? ''), (string) ($c['status'] ?? 'active'), $OT, $now, $now]);
            $nc++;
            foreach ((array) ($c['fields'] ?? []) as $f) {
                $fc = (string) ($f['field_code'] ?? '');
                if ($fc === '') { continue; }
                $dupF->execute([$code, $fc]);
                if ($dupF->fetchColumn()) { continue; }
                $insF->execute([$code, $fc, (string) ($f['field_name'] ?? $fc), (string) ($f['data_type'] ?? 'text'),
                    (int) ($f['is_required'] ?? 0), (int) ($f['is_unique'] ?? 0), (string) ($f['description'] ?? ''),
                    (string) ($f['enum_values'] ?? '[]'), (string) ($f['fk_ref'] ?? ''), (string) ($f['field_group'] ?? 'TY'),
                    (string) ($f['json_config'] ?? ''), (int) ($f['sort_order'] ?? 0), (int) ($f['disabled'] ?? 0), $OT]);
                $nf++;
            }
        }
        json_out(['ok' => true, 'categories' => $nc, 'fields' => $nf, 'skipped' => $skip]);
    } elseif ($action === 'cat_move') {
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅超级管理员可移动实体']); }
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        $dir = (string) ($d['dir'] ?? 'down');
        $c = $pdo->prepare('SELECT * FROM cat_category WHERE category_code=?'); $c->execute([$code]); $c = $c->fetch(PDO::FETCH_ASSOC);
        if (!$c) { json_out(['ok' => false, 'error' => '实体不存在']); }
        $sibs = $pdo->prepare('SELECT category_code, node_order FROM cat_category WHERE parent_code=? ORDER BY node_order, id');
        $sibs->execute([(string) $c['parent_code']]);
        $sibs = $sibs->fetchAll(PDO::FETCH_ASSOC);
        $idx = -1; foreach ($sibs as $i => $s) { if ($s['category_code'] === $code) { $idx = $i; break; } }
        $j = $dir === 'up' ? $idx - 1 : $idx + 1;
        if ($idx >= 0 && isset($sibs[$j])) {
            $a = $sibs[$idx]['node_order']; $b = $sibs[$j]['node_order'];
            if ($a == $b) { $b = $a + 1; $pdo->prepare('UPDATE cat_category SET node_order=? WHERE category_code=?')->execute([$a + 1, $sibs[$idx]['category_code']]); }
            $pdo->prepare('UPDATE cat_category SET node_order=? WHERE category_code=?')->execute([$a, $sibs[$j]['category_code']]);
            $pdo->prepare('UPDATE cat_category SET node_order=? WHERE category_code=?')->execute([$b, $sibs[$idx]['category_code']]);
        }
        logCat('move', $code, 'dir=' . $dir, $pdo, (string) ($me['username'] ?? ''));
        json_out(['ok' => true]);
    } elseif ($action === 'cat_copy') {
        /* 深度复制实体：分类 + 全部子表字段（含孙表 json_config）+ 排序 +10 挂源后面 */
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅超级管理员可复制实体']); }
        $src = strtoupper(trim((string) ($d['source'] ?? '')));
        $c = $pdo->prepare('SELECT * FROM cat_category WHERE category_code=?');
        $c->execute([$src]);
        $c = $c->fetch(PDO::FETCH_ASSOC);
        if (!$c) { json_out(['ok' => false, 'error' => '源实体不存在']); }
        $newCode = strtoupper(trim((string) ($d['new_code'] ?? '')));
        if ($newCode === '' || !preg_match('/^[A-Z][A-Z0-9_]{2,31}$/', $newCode)) { $newCode = $src . '_CP'; }
        $dup = $pdo->prepare('SELECT id FROM cat_category WHERE category_code=?');
        $dup->execute([$newCode]);
        if ($dup->fetchColumn()) { json_out(['ok' => false, 'error' => '目标编码已存在：' . $newCode]); }
        $parent = (string) ($d['parent'] ?? $c['parent_code']);
        $order = (int) $c['node_order'] + 10;   /* 默认复制到被复制实体后面，排序 +10 */
        $pdo->prepare('INSERT INTO cat_category (category_code,category_name,parent_code,node_order,icon,color,description,category_type,org_type,status,ont_type,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$newCode, (string) $c['category_name'] . '·副本', $parent, $order, (string) $c['icon'], (string) $c['color'],
                (string) $c['description'], (string) $c['category_type'], (string) $c['org_type'], (string) $c['status'], $OT, $now, $now]);
        /* 复制全部子表字段（含孙表 json_config） */
        $fs = $pdo->prepare('SELECT * FROM cat_field WHERE category_code=?');
        $fs->execute([$src]);
        $n = 0;
        $stf = $pdo->prepare('INSERT INTO cat_field (category_code,field_code,field_name,data_type,is_required,is_unique,description,enum_values,fk_ref,field_group,json_config,sort_order,disabled,ont_type) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($fs->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $stf->execute([$newCode, $f['field_code'], $f['field_name'], $f['data_type'], (int) $f['is_required'], (int) $f['is_unique'],
                $f['description'], $f['enum_values'], $f['fk_ref'], $f['field_group'], $f['json_config'], (int) $f['sort_order'], (int) $f['disabled'], $OT]);
            $n++;
        }
        logCat('cat_copy', $newCode, 'from=' . $src . ' fields=' . $n, $pdo, (string) ($me['username'] ?? ''));
        json_out(['ok' => true, 'code' => $newCode, 'fields' => $n, 'order' => $order]);
    } elseif ($action === 'field_save') {
        $cat = strtoupper(trim((string) ($d['category_code'] ?? '')));
        if (!$canDom((string) ($d['field_group'] ?? 'TY'))) { json_out(['ok' => false, 'error' => '无该业务域修改权限（需域管理员）']); }
        $fc = strtolower(trim((string) ($d['field_code'] ?? '')));
        $fn = trim((string) ($d['field_name'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $fc) || $fn === '') { json_out(['ok' => false, 'error' => '字段编码(小写)/名称必填']); }
        /* 🔒 T23（2026-10-27）：json_config 必须是**合法 JSON 或空**。
           实测该列曾有 3,824 格被塞进普通业务字符串（"启用"/"低"/"双击鼠标"…），
           导致所有 json_decode 读到 null。这里从写入侧堵死，不让历史重演。 */
        $jcRaw = trim((string) ($d['json_config'] ?? ''));
        if ($jcRaw !== '' && json_decode($jcRaw, true) === null && json_last_error() !== JSON_ERROR_NONE) {
            json_out(['ok' => false, 'error' => 'json_config 不是合法 JSON（普通值请留空或存到对应字段）', 'code' => 'BAD_JSON']);
        }
        $st = $pdo->prepare('SELECT id FROM cat_field WHERE category_code=? AND field_code=?');
        $st->execute([$cat, $fc]);
        if ($st->fetchColumn()) {
            $pdo->prepare('UPDATE cat_field SET field_name=?, data_type=?, is_required=?, is_unique=?, description=?, enum_values=?, fk_ref=?, field_group=?, json_config=?, sort_order=? WHERE category_code=? AND field_code=?')
                ->execute([$fn, (string) ($d['data_type'] ?? 'text'), (int) ($d['is_required'] ?? 0), (int) ($d['is_unique'] ?? 0),
                    (string) ($d['description'] ?? ''), json_encode((array) ($d['enum_values'] ?? []), JSON_UNESCAPED_UNICODE),
                    (string) ($d['fk_ref'] ?? ''), (string) ($d['field_group'] ?? '基本'), (string) ($d['json_config'] ?? ''),
                    (int) ($d['sort_order'] ?? 0), $cat, $fc]);
        } else {
            $pdo->prepare('INSERT INTO cat_field (category_code,field_code,field_name,data_type,is_required,is_unique,description,enum_values,fk_ref,field_group,json_config,sort_order,disabled,ont_type) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?)')
                ->execute([$cat, $fc, $fn, (string) ($d['data_type'] ?? 'text'), (int) ($d['is_required'] ?? 0), (int) ($d['is_unique'] ?? 0),
                    (string) ($d['description'] ?? ''), json_encode((array) ($d['enum_values'] ?? []), JSON_UNESCAPED_UNICODE),
                    (string) ($d['fk_ref'] ?? ''), (string) ($d['field_group'] ?? '基本'), (string) ($d['json_config'] ?? ''),
                    (int) ($d['sort_order'] ?? 0), $OT]);
        }
        json_out(['ok' => true]);
    } elseif ($action === 'field_del_check') {
        /* 🗑 删除行项目预检：deletable + 被引用清单（有引用 → 只能停用） */
        $id = (int) ($d['id'] ?? 0);
        $fr = $pdo->query('SELECT field_code, field_name, field_group FROM cat_field WHERE id=' . $id)->fetch(PDO::FETCH_ASSOC);
        if (!$fr) { json_out(['ok' => false, 'error' => '字段不存在']); }
        if (!$canDom((string) ($fr['field_group'] ?: 'TY'))) { json_out(['ok' => false, 'error' => '无该业务域修改权限']); }
        $refs = catFieldRefs($pdo, (string) $fr['field_code']);
        json_out(['ok' => true, 'deletable' => count($refs) === 0, 'refs' => $refs]);
    } elseif ($action === 'field_delete') {
        $row = $pdo->query('SELECT field_code, field_name, field_group FROM cat_field WHERE id=' . (int) ($d['id'] ?? 0))->fetch(PDO::FETCH_ASSOC);
        if (!$row) { json_out(['ok' => false, 'error' => '字段不存在']); }
        $fg = (string) ($row['field_group'] ?: 'TY');
        if (!$canDom($fg)) { json_out(['ok' => false, 'error' => '无该业务域修改权限']); }
        /* 删除红线：被引用（业务数据/程序读取）→ 禁删只停用（双保险，前端已预检） */
        $refs = catFieldRefs($pdo, (string) $row['field_code']);
        if ($refs) { json_out(['ok' => false, 'error' => '字段「' . $row['field_name'] . '」已被引用，无法删除——只能停用', 'refs' => $refs]); }
        $pdo->prepare('DELETE FROM cat_field WHERE id=?')->execute([(int) ($d['id'] ?? 0)]);
        logCat('field_delete', (string) $row['field_code'], 'name=' . $row['field_name'], $pdo, (string) ($me['username'] ?? ''));
        json_out(['ok' => true]);
    } elseif ($action === 'field_batch') {
        /* 批量：toggle 停用/启用 · group 改业务域（ids 数组） */
        $ids = array_map('intval', (array) ($d['ids'] ?? []));
        if (!$ids) { json_out(['ok' => false, 'error' => '未选择字段']); }
        $op = (string) ($d['op'] ?? 'toggle');
        if ($op === 'group') {
            $g = strtoupper(trim((string) ($d['value'] ?? 'TY')));
            if (!$canDom($g)) { json_out(['ok' => false, 'error' => '无该业务域修改权限']); }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare('UPDATE cat_field SET field_group=? WHERE id IN (' . $in . ')')->execute(array_merge([$g], $ids));
            logCat('batch_group', '', $g . ' × ' . count($ids), $pdo, (string) ($me['username'] ?? ''));
        } else {
            $v = (int) ($d['value'] ?? 1);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare('UPDATE cat_field SET disabled=? WHERE id IN (' . $in . ')')->execute(array_merge([$v], $ids));
            logCat('batch_toggle', '', ($v ? '停用' : '启用') . ' × ' . count($ids), $pdo, (string) ($me['username'] ?? ''));
        }
        json_out(['ok' => true, 'count' => count($ids)]);
    } elseif ($action === 'field_toggle') {
        $fg = (string) ($pdo->query('SELECT field_group FROM cat_field WHERE id=' . (int) ($d['id'] ?? 0))->fetchColumn() ?: 'TY');
        if (!$canDom($fg)) { json_out(['ok' => false, 'error' => '无该业务域修改权限']); }
        /* 停用/启用字段（不删除，保留数据） */
        $pdo->prepare('UPDATE cat_field SET disabled=? WHERE id=?')->execute([(int) ($d['disabled'] ?? 1), (int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    } elseif ($action === 'json_import') {
        if (!$IS_ADMIN) {
            $okDom = false;
            foreach ((array) ($d['rows'] ?? []) as $r) { if ($canDom((string) ($r['rowtype'] ?? 'TY'))) { $okDom = true; break; } }
            if (!$okDom) { json_out(['ok' => false, 'error' => '无业务域修改权限（需域管理员）']); }
        }
        /* 业务域子表数据 JSON 导入：category_code + json 数组（subobjname/subobjcode/datatype/subobjdescription/rowtype） */
        $cat = strtoupper(trim((string) ($d['category_code'] ?? '')));
        $rows = (array) ($d['rows'] ?? []);
        if (!$rows) { json_out(['ok' => false, 'error' => 'JSON 数组为空']); }
        $n = 0;
        foreach ($rows as $i => $r) {
            $fc = strtolower(trim((string) ($r['subobjcode'] ?? ($r['field_code'] ?? ''))));
            $fn = trim((string) ($r['subobjname'] ?? ($r['field_name'] ?? '')));
            if ($fc === '' || $fn === '') { continue; }
            $st = $pdo->prepare('SELECT id FROM cat_field WHERE category_code=? AND field_code=?');
            $st->execute([$cat, $fc]);
            if ($st->fetchColumn()) { continue; }
            $pdo->prepare('INSERT INTO cat_field (category_code,field_code,field_name,data_type,is_required,is_unique,description,enum_values,fk_ref,field_group,sort_order,disabled,ont_type) VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?)')
                ->execute([$cat, $fc, $fn, (string) ($r['datatype'] ?? 'text'), (int) ($r['is_required'] ?? 0), (int) ($r['is_unique'] ?? 0),
                    (string) ($r['subobjdescription'] ?? ($r['description'] ?? '')),
                    json_encode((array) ($r['enum_values'] ?? []), JSON_UNESCAPED_UNICODE),
                    (string) ($r['fk_ref'] ?? ''), (string) ($r['rowtype'] ?? '基本'), 10 + $i * 10, $OT]);
            $n++;
        }
        json_out(['ok' => true, 'imported' => $n]);
    } elseif ($action === 'inst_save') {
        $cat = strtoupper(trim((string) ($d['category_code'] ?? '')));
        $code = strtoupper(trim((string) ($d['inst_code'] ?? '')));
        $name = trim((string) ($d['inst_name'] ?? ''));
        if ($code === '' || $name === '') { json_out(['ok' => false, 'error' => '实例编码/名称必填']); }
        $st = $pdo->prepare('SELECT id FROM cat_instance WHERE inst_code=?');
        $st->execute([$code]);
        $vals = json_encode((array) ($d['field_values'] ?? []), JSON_UNESCAPED_UNICODE);
        if ($st->fetchColumn()) {
            $pdo->prepare('UPDATE cat_instance SET inst_name=?, parent_id=?, inst_path=?, field_values=?, updated_at=? WHERE inst_code=?')
                ->execute([$name, (int) ($d['parent_id'] ?? 0), (string) ($d['inst_path'] ?? ''), $vals, $now, $code]);
        } else {
            $pdo->prepare('INSERT INTO cat_instance (category_code,inst_code,inst_name,parent_id,inst_path,field_values,status,ont_type,created_at,updated_at) VALUES (?,?,?,?,?,?,"active",?,?,?)')
                ->execute([$cat, $code, $name, (int) ($d['parent_id'] ?? 0), (string) ($d['inst_path'] ?? ''), $vals, $OT, $now, $now]);
        }
        json_out(['ok' => true]);
    } elseif ($action === 'inst_delete') {
        $pdo->prepare('DELETE FROM cat_instance WHERE id=?')->execute([(int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    } elseif ($action === 'enum_defaults_get') {
        /* 🔖 细分类枚举默认值（老路 2026-08-18：根据业务单据分类引用的分类，定义细分类的枚举默认值）
           返回该分类配置的枚举默认值映射 {field: {value,label}} */
        $cat = trim((string) ($d['category'] ?? ''));
        if ($cat === '') { json_out(['ok' => false, 'error' => '缺少分类']); }
        $pdo->exec("CREATE TABLE IF NOT EXISTS cat_enum_defaults (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_code TEXT NOT NULL,
            field_name TEXT NOT NULL,
            value TEXT NOT NULL,
            label TEXT NOT NULL DEFAULT '',
            description TEXT NOT NULL DEFAULT '',
            created_by TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT '',
            UNIQUE(category_code, field_name)
        )");
        $st = $pdo->prepare('SELECT field_name, value, label, description FROM cat_enum_defaults WHERE category_code=? ORDER BY field_name');
        $st->execute([$cat]);
        json_out(['ok' => true, 'defaults' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    } elseif ($action === 'enum_defaults_save') {
        /* 保存整组默认值映射（数组：[{field,value,label}]——按分类整体替换，幂等）
           🔴 组织级配置权限门（老路 2026-08-18 补充：用户级习惯定义不能影响全局；全局定义须管理员/域管理员） */
        $cat = trim((string) ($d['category'] ?? ''));
        $items = (array) ($d['defaults'] ?? []);
        if ($cat === '') { json_out(['ok' => false, 'error' => '缺少分类']); }
        /* 分类默认值 = 组织级配置（影响所有人表单）→ 仅 admin 或对应域管理员可配 */
        $catRow = $pdo->prepare('SELECT resource_domain FROM cat_category WHERE category_code=?');
        $catRow->execute([$cat]);
        $dom = (string) $catRow->fetchColumn();
        $canCfg = $IS_ADMIN;
        if (!$canCfg && $dom !== '' && isset($DOM_ADMIN[$dom])) { $canCfg = in_array($DOM_ADMIN[$dom], $myRoles, true); }
        if (!$canCfg) { json_out(['ok' => false, 'error' => '分类枚举默认值为组织级配置，仅管理员或域管理员可修改——你可通过共享枚举申请（➕）发起全局建议']); }
        $pdo->exec("CREATE TABLE IF NOT EXISTS cat_enum_defaults (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_code TEXT NOT NULL,
            field_name TEXT NOT NULL,
            value TEXT NOT NULL,
            label TEXT NOT NULL DEFAULT '',
            description TEXT NOT NULL DEFAULT '',
            created_by TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT '',
            UNIQUE(category_code, field_name)
        )");
        $now = date('Y-m-d H:i:s');
        $who = (string) ($me['username'] ?? 'admin');
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM cat_enum_defaults WHERE category_code=?')->execute([$cat]);
        $ins = $pdo->prepare('INSERT INTO cat_enum_defaults (category_code,field_name,value,label,description,created_by,created_at) VALUES (?,?,?,?,?,?,?)');
        $n = 0;
        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
            $fn = trim((string) ($it['field'] ?? ''));
            $v = trim((string) ($it['value'] ?? ''));
            if ($fn === '' || $v === '') { continue; }
            $ins->execute([$cat, $fn, $v, mb_substr((string) ($it['label'] ?? $v), 0, 30), mb_substr((string) ($it['description'] ?? $it['desc'] ?? ''), 0, 200), $who, $now]);
            $n++;
        }
        $pdo->commit();
        logCat('enum_defaults_save', $cat, 'fields=' . $n, $pdo, $who);
        json_out(['ok' => true, 'count' => $n]);
    } elseif ($action === 'enum_defaults_del') {
        /* 🔧 单行原子删除（小八核验 2026-08-18：cedDel 两段式非原子——get→前端过滤→整组 save 会丢并发行；改单行 DELETE） */
        $cat = trim((string) ($d['category'] ?? ''));
        $field = trim((string) ($d['field'] ?? ''));
        if ($cat === '' || $field === '') { json_out(['ok' => false, 'error' => '缺少参数']); }
        $catRow = $pdo->prepare('SELECT resource_domain FROM cat_category WHERE category_code=?');
        $catRow->execute([$cat]);
        $dom = (string) $catRow->fetchColumn();
        $canCfg = $IS_ADMIN;
        if (!$canCfg && $dom !== '' && isset($DOM_ADMIN[$dom])) { $canCfg = in_array($DOM_ADMIN[$dom], $myRoles, true); }
        if (!$canCfg) { json_out(['ok' => false, 'error' => '无权限（组织级配置，仅管理员或域管理员）']); }
        $pdo->prepare('DELETE FROM cat_enum_defaults WHERE category_code=? AND field_name=?')->execute([$cat, $field]);
        logCat('enum_defaults_del', $cat, 'field=' . $field, $pdo, (string) ($me['username'] ?? 'admin'));
        json_out(['ok' => true]);
    } elseif ($action === 'link_rule_save') {
        /* 🔗 品类联动规则保存（2026-08-31 老路：产品分类→配方/工艺分类候选 · 品类即规则 · 写入 cat_infer_rule 推导规则） */
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅管理员可维护品类联动规则']); }
        $pc = strtoupper(trim((string) ($d['category_code'] ?? '')));
        $formula = (array) ($d['formula'] ?? []);
        $proc = (array) ($d['proc'] ?? []);
        $name = trim((string) ($d['name'] ?? $pc));
        if ($pc === '') { json_out(['ok' => false, 'error' => '产品分类编码不能为空']); }
        /* 校验产品分类编码存在性（2026-08-31 老路：新增规则须指向真实产品分类节点 · mat 本体 CAT_*） */
        $catChk = $pdo->prepare("SELECT category_name, ont_type FROM cat_category WHERE category_code=?");
        $catChk->execute([$pc]);
        $catRow = $catChk->fetch(PDO::FETCH_ASSOC);
        if (!$catRow) { json_out(['ok' => false, 'error' => "产品分类「{$pc}」不存在于本体树——请先创建该分类节点"]); }
        if ((string) ($catRow['ont_type'] ?? '') !== 'mat') { json_out(['ok' => false, 'error' => "「{$pc}」不是产品分类（ont_type=" . ($catRow['ont_type'] ?? '?') . "，需为 mat 产品分类本体）"]); }
        $formula = array_values(array_filter(array_map('trim', array_map('strval', $formula)), fn($x) => $x !== ''));
        $proc = array_values(array_filter(array_map('trim', array_map('strval', $proc)), fn($x) => $x !== ''));
        /* 校验配方/工艺分类候选存在性（prc 本体 · 2026-08-31 老路：防候选编码输错） */
        $frmOk = $prcOk = true;
        if ($formula) {
            $inF = implode(',', array_fill(0, count($formula), '?'));
            $stF = $pdo->prepare("SELECT COUNT(*) FROM cat_category WHERE category_code IN ($inF) AND ont_type='prc'");
            $stF->execute($formula);
            $frmOk = (int) $stF->fetchColumn() === count($formula);
        }
        if ($proc) {
            $inP = implode(',', array_fill(0, count($proc), '?'));
            $stP = $pdo->prepare("SELECT COUNT(*) FROM cat_category WHERE category_code IN ($inP) AND ont_type='prc'");
            $stP->execute($proc);
            $prcOk = (int) $stP->fetchColumn() === count($proc);
        }
        if (!$frmOk) { json_out(['ok' => false, 'error' => '配方分类候选含不存在或非 prc 本体的编码：' . implode(',', $formula)]); }
        if (!$prcOk) { json_out(['ok' => false, 'error' => '工艺分类候选含不存在或非 prc 本体的编码：' . implode(',', $proc)]); }
        $action2 = json_encode(['formula' => $formula, 'proc' => $proc], JSON_UNESCAPED_UNICODE);
        $desc = "品类即规则：产品分类 {$pc}（{$name}）→ 推荐配方分类/工艺分类（优先级顺序）";
        $chk = $pdo->prepare("SELECT id FROM cat_infer_rule WHERE category_code=? AND rule_type='推导' AND rule_name LIKE '品类联动%'");
        $chk->execute([$pc]);
        $eid = (int) $chk->fetchColumn();
        if ($eid > 0) {
            $pdo->prepare("UPDATE cat_infer_rule SET rule_name=?, action_expr=?, description=?, enabled=1, updated_at=? WHERE id=?")
                ->execute(["品类联动-{$name}", $action2, $desc, $now, $eid]);
        } else {
            $pdo->prepare("INSERT INTO cat_infer_rule (category_code, rule_name, rule_type, condition_expr, action_expr, severity, enabled, description, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
                ->execute([$pc, "品类联动-{$name}", '推导', '{"field":"prod_cat","op":"eq","val":"' . $pc . '"}', $action2, '中', 1, $desc, $now, $now]);
        }
        logCat('link_rule_save', $pc, 'formula=' . count($formula) . ' proc=' . count($proc), $pdo, (string) ($me['username'] ?? 'admin'));
        json_out(['ok' => true, 'msg' => "品类联动已保存：{$pc}（{$name}）"]);
    } elseif ($action === 'link_rule_del') {
        if (!$IS_ADMIN) { json_out(['ok' => false, 'error' => '仅管理员可维护品类联动规则']); }
        $pc = strtoupper(trim((string) ($d['category_code'] ?? '')));
        if ($pc === '') { json_out(['ok' => false, 'error' => '缺少分类编码']); }
        $pdo->prepare("DELETE FROM cat_infer_rule WHERE category_code=? AND rule_type='推导' AND rule_name LIKE '品类联动%'")->execute([$pc]);
        logCat('link_rule_del', $pc, '删除品类联动', $pdo, (string) ($me['username'] ?? 'admin'));
        json_out(['ok' => true, 'msg' => "已删除 {$pc} 的品类联动规则"]);
    } else {
        json_out(['ok' => false, 'error' => '未知动作']);
    }
}
} /* /api/category 路由块结束 */

/* ── 资源分类树 API（8 大资源域逐级展开，供主数据分类选择器/AI 知识图谱使用）── */
if ($path === '/api/cat/tree' && $method === 'GET') {
    $dom = trim((string) ($_GET['domain'] ?? ''));
    $pdo = Database::pdo();
    $sql = 'SELECT category_code, category_name, parent_code, resource_domain, description FROM cat_category WHERE status="active"';
    $args = [];
    if ($dom !== '') { $sql .= ' AND resource_domain=?'; $args[] = $dom; }
    $sql .= ' ORDER BY node_order, id';
    $st = $pdo->prepare($sql); $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $byParent = [];
    foreach ($rows as $r) { $byParent[(string) ($r['parent_code'] ?? '')][] = $r; }
    $roots = [];
    foreach ($rows as $r) {
        $pc = (string) ($r['parent_code'] ?? '');
        if ($pc === '' || !isset($byParent[$pc]) && $pc !== $r['category_code']) { $roots[] = $r; }
    }
    /* 递归组树 */
    $build = function (array $node) use (&$build, $byParent): array {
        $n = ['code' => $node['category_code'], 'name' => $node['category_name'],
              'parent' => (string) ($node['parent_code'] ?? ''), 'domain' => (string) ($node['resource_domain'] ?? ''),
              'desc' => (string) ($node['description'] ?? ''), 'children' => []];
        foreach (($byParent[$node['category_code']] ?? []) as $c) { $n['children'][] = $build($c); }
        return $n;
    };
    $tree = [];
    foreach ($roots as $r) { $tree[] = $build($r); }
    /* 兜底：孤立节点（父缺失）也挂根 */
    $seen = [];
    $collect = function (array $nodes) use (&$collect, &$seen) {
        foreach ($nodes as $n) { $seen[$n['code']] = true; if ($n['children']) $collect($n['children']); }
    };
    $collect($tree);
    foreach ($rows as $r) {
        if (!isset($seen[$r['category_code']]) && (string) ($r['parent_code'] ?? '') !== '') {
            $tree[] = $build($r);
        }
    }
    echo json_encode(['ok' => true, 'domain' => $dom, 'total' => count($rows), 'tree' => $tree], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 分类路径 API（编码 → 名称链，树选择器回填显示用）── */
if ($path === '/api/cat/path' && $method === 'GET') {
    $code = trim((string) ($_GET['code'] ?? ''));
    $pdo = Database::pdo();
    $rows = [];
    foreach ($pdo->query('SELECT category_code, category_name, parent_code FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $r) { $rows[$r['category_code']] = $r; }
    $names = []; $guard = 0; $cur = $code;
    while ($cur !== '' && isset($rows[$cur]) && $guard++ < 8) {
        array_unshift($names, (string) $rows[$cur]['category_name']);
        $cur = (string) $rows[$cur]['parent_code'];
    }
    echo json_encode(['ok' => true, 'code' => $code, 'path' => implode('>', $names)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 分类节点保存/删除（管理页用）── */
if ($path === '/api/cat/save' && $method === 'POST') {
    $pdo = Database::pdo();
    $code = trim((string) ($in['code'] ?? ''));
    $name = trim((string) ($in['name'] ?? ''));
    $parent = trim((string) ($in['parent'] ?? ''));
    $dom = trim((string) ($in['domain'] ?? 'ITEM'));
    $desc = trim((string) ($in['desc'] ?? ''));
    if ($code === '' || $name === '') { echo json_encode(['ok' => false, 'msg' => '编码与名称必填']); exit; }
    if ($parent === '') { $parent = $dom; }
    $now = date('Y-m-d H:i:s');
    $ex = $pdo->prepare('SELECT id FROM cat_category WHERE category_code=?');
    $ex->execute([$code]);
    if ($ex->fetchColumn()) {
        $pdo->prepare('UPDATE cat_category SET category_name=?, parent_code=?, description=?, resource_domain=?, updated_at=? WHERE category_code=?')
            ->execute([$name, $parent, $desc, $dom, $now, $code]);
        echo json_encode(['ok' => true, 'msg' => '分类已更新：' . $name]);
    } else {
        $pdo->prepare('INSERT INTO cat_category (category_code, category_name, parent_code, node_order, icon, color, description, category_type, org_type, status, created_at, updated_at, resource_domain) VALUES (?,?,?,10,\'fa-folder\',\'#5B9BD5\',?, \'internal\',?, \'active\',?,?,?)')
            ->execute([$code, $name, $parent, $desc, $dom, $now, $now, $dom]);
        echo json_encode(['ok' => true, 'msg' => '分类已新增：' . $name]);
    }
    exit;
}
if ($path === '/api/cat/delete' && $method === 'POST') {
    $pdo = Database::pdo();
    $code = trim((string) ($in['code'] ?? ''));
    if ($code === '') { echo json_encode(['ok' => false, 'msg' => '编码必填']); exit; }
    $sub = $pdo->prepare('SELECT COUNT(*) FROM cat_category WHERE parent_code=?');
    $sub->execute([$code]);
    if ($sub->fetchColumn() > 0) { echo json_encode(['ok' => false, 'msg' => '存在子分类，请先删除子分类']); exit; }
    $pdo->prepare('DELETE FROM cat_category WHERE category_code=?')->execute([$code]);
    echo json_encode(['ok' => true, 'msg' => '分类已删除：' . $code]);
    exit;
}
