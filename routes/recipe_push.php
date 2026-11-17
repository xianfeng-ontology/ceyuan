<?php
/* ---------------- 策元 · 配方接收接口 + 生产料品主档（pm_item_master）API（2026-09-09 实施批 · 码可溯）
   ===== 配方接收 =====
   POST /api/recipe-push  （EngineAuth 签名鉴权，双引擎共享 secret · 会话直调亦放行）
   契约：小试→中试跨引擎推送 v1.2（衡有据 2026-09-09）
   - SEC-7 收端键白名单强制：只取 §4.1 schema 白名单键，黑名单键（total_cost/unit_cost/price/cost/supplier/remark/
     material_name/原名/version_note/owner/secret_level…）一律不读 → 落库成本恒 0（发端剥离 + 收端兜底双层）
   - J-PT-ONT-1 根级校验（四码四根）：prod→ONT_003 / formula→ONT_013 / proc→ONT_015 /
     bom.material_cat(主档 material)→ONT_005 / output.product_code(主档 product mat_cat)→ONT_003
     错根/不在树/主档未建 → 422 拒绝且绝不建码（J-PT-ONT-2 禁双写旁路：本文件 0 次写 cat_category）
   - pm_item_master 回填 recipe_bom.material_name（主档名，绝不落研发原名）+ 校验主档存在性
   - recipe_master 补 3 本体码列 / recipe_control 补 6 列落库（DDL 由 shell/migrate_pm_item_master.php）
   - 幂等：同 source_code+version 已接收 → 更新头 + 清明细重灌（旧测试行刷新为 C 档卡，SEC-5）
   - A-3（2026-09-10）：action=push（默认）/promote 分流——promote=正式量产通知轻转换（recipe_kind pilot→production +
     locked=1 冻结 + trace，无明细重传，D-PT-3/5/6）；push 命中 locked 行 → 409 引导派生新版本；推送行落 recipe_kind='pilot'
   ===== 生产料品主档 API =====
   GET  /api/pm/item?all=1|code=PM-xxx|kw=名称   （EngineAuth 只读 · CodeMapService 候选/预检用）
   POST /api/pm/item                            （EngineAuth 或登录会话：upsert 建档 source_kind=pushed/manual）
   只读铁律：接收=下发确认后的正式配方数据（业务写）；主档 upsert=映射初始化的人工确认产物（业务写） ---------------- */

/* ================= 生产料品主档 API ================= */
if ($path === '/api/pm/item' && $method === 'GET') {
    $okAuth = false;
    try {
        require_once __DIR__ . '/../core/EngineAuth.php';
        $okAuth = EngineAuth::verify('GET', '/api/pm/item', '', getallheaders());
    } catch (Throwable $e) { $okAuth = false; }
    if (!$okAuth && !currentUser()) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => '签名或登录验证失败']); }
    $pdo = Database::pdo();
    $fw = ' WHERE deleted_at IS NULL'; $fp = [];
    $all = (string) ($_GET['all'] ?? '');
    $code = trim((string) ($_GET['code'] ?? ''));
    $kw = trim((string) ($_GET['kw'] ?? ''));
    $kind = trim((string) ($_GET['kind'] ?? ''));
    if ($code !== '') { $fw .= ' AND item_code = ?'; $fp[] = $code; }
    if ($kw !== '') { $fw .= ' AND (item_name LIKE ? OR item_code LIKE ? OR spec LIKE ?)'; $fp[] = "%$kw%"; $fp[] = "%$kw%"; $fp[] = "%$kw%"; }
    if ($kind !== '') { $fw .= ' AND item_kind = ?'; $fp[] = $kind; }
    $st = $pdo->prepare("SELECT item_code,item_name,item_kind,spec,unit,mat_cat_code,source_kind,status,remark,updated_at FROM pm_item_master$fw ORDER BY item_code LIMIT 500");
    $st->execute($fp);
    json_out(['ok' => true, 'total' => $st->rowCount(), 'items' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($path === '/api/pm/item' && $method === 'POST') {
    $body = (string) file_get_contents('php://input');
    $okAuth = false;
    try {
        require_once __DIR__ . '/../core/EngineAuth.php';
        $okAuth = EngineAuth::verify('POST', '/api/pm/item', $body, getallheaders());
    } catch (Throwable $e) { $okAuth = false; }
    if (!$okAuth && !currentUser()) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => '签名或登录验证失败']); }
    $in = json_decode($body, true);
    if (!is_array($in)) { $in = $_POST; }
    $itemCode = trim((string) ($in['item_code'] ?? ''));
    $itemName = trim((string) ($in['item_name'] ?? ''));
    $itemKind = (string) ($in['item_kind'] ?? 'material');
    if (!in_array($itemKind, ['material', 'product'], true)) { json_out(['ok' => false, 'error' => 'item_kind 须为 material/product']); }
    if ($itemCode === '' || $itemName === '') { json_out(['ok' => false, 'error' => 'item_code/item_name 必填']); }
    if (strpos($itemCode, 'PM-') !== 0) { json_out(['ok' => false, 'error' => '生产料品码须为 PM- 码段']); }
    $spec = (string) ($in['spec'] ?? '');
    $unit = (string) ($in['unit'] ?? 'kg');
    $matCat = (string) ($in['mat_cat_code'] ?? '');
    $sourceKind = in_array((string) ($in['source_kind'] ?? 'pushed'), ['pushed', 'manual'], true) ? (string) ($in['source_kind'] ?? 'pushed') : 'pushed';
    $remark = trim((string) ($in['remark'] ?? ''));
    /* 主档 mat_cat 若给 → 根级校验（material→ONT_005 / product→ONT_003），防脏建 */
    if ($matCat !== '') {
        $root = cy_root_of_code($matCat);
        $expect = $itemKind === 'product' ? 'ONT_003' : 'ONT_005';
        if ($root === '') { json_out(['ok' => false, 'error' => '分类码不在策元本体树：' . $matCat]); }
        if ($root !== $expect) { json_out(['ok' => false, 'error' => '主档分类码根不符（' . $itemKind . ' 须 ' . $expect . ' 根）：' . $matCat]); }
    }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $me = currentUser();
    $meName = (string) ($me['name'] ?? $me['username'] ?? ($in['created_name'] ?? 'system'));
    $meUser = (string) ($me['username'] ?? ($in['created_by'] ?? 'system'));
    $st = $pdo->prepare("SELECT id FROM pm_item_master WHERE item_code=?");
    $st->execute([$itemCode]);
    $id = (int) $st->fetchColumn();
    if ($id > 0) {
        $pdo->prepare("UPDATE pm_item_master SET item_name=?,item_kind=?,spec=?,unit=?,mat_cat_code=?,source_kind=?,status='active',remark=?,updated_by=?,updated_at=? WHERE id=?")
            ->execute([$itemName, $itemKind, $spec, $unit, $matCat, $sourceKind, $remark, $meUser, $now, $id]);
        json_out(['ok' => true, 'msg' => '主档已更新：' . $itemCode, 'id' => $id]);
    }
    $pdo->prepare("INSERT INTO pm_item_master (item_code,item_name,item_kind,spec,unit,mat_cat_code,source_kind,status,remark,created_by,created_name,created_at,updated_at,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)")
        ->execute([$itemCode, $itemName, $itemKind, $spec, $unit, $matCat, $sourceKind, 'active', $remark, $meUser, $meName, $now, $now]);
    json_out(['ok' => true, 'msg' => '主档已建档：' . $itemCode, 'id' => (int) $pdo->lastInsertId()]);
}

/* ================= 本体根辅助（cat_category 母链到根；<900 节点一次内存化） ================= */
function cy_cat_parents(): array {
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            foreach (Database::pdo()->query("SELECT category_code,parent_code FROM cat_category")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $map[(string) $r['category_code']] = (string) ($r['parent_code'] ?? '');
            }
        } catch (Throwable $e) { $map = []; }
    }
    return $map;
}
/** 返回码的母链根；不在树返回 '' */
function cy_root_of_code(string $code): string {
    $map = cy_cat_parents();
    if ($code === '' || !isset($map[$code])) { return ''; }
    $cur = $code; $guard = 0;
    while (isset($map[$cur]) && $map[$cur] !== '' && $guard++ < 30) { $cur = $map[$cur]; }
    return $cur;
}

/* ================= 配方接收（幂等 + 白名单 + 根级校验 + 主档回填） ================= */
if ($path === '/api/recipe-push' && $method === 'POST') {
    $body = (string) file_get_contents('php://input');
    $me = currentUser();
    $okAuth = $me ? true : false;
    if (!$okAuth) {
        try {
            require_once __DIR__ . '/../core/EngineAuth.php';
            $okAuth = EngineAuth::verify('POST', '/api/recipe-push', $body, getallheaders());
        } catch (Throwable $e) { $okAuth = false; }
    }
    if (!$okAuth) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => '签名验证失败']); }
    $in = json_decode($body, true);
    if (!is_array($in) || !isset($in['recipe'])) { json_out(['ok' => false, 'error' => 'payload 缺少 recipe']); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $r = $in['recipe'];

    /* ---- A-3 量产通知=状态放行 · action 分流（D-PT-3/5/6 · 2026-09-10） ----
     * push（默认）=内容推送建/刷中试镜像（现行路径）；promote=正式量产通知轻转换（无明细重传，
     * 内容权威=最近一次 push 镜像；只做类型转换+冻结）。SEC 面延续：recipe 内容白名单键零新增。 */
    $action = (string) ($in['action'] ?? 'push');
    if (!in_array($action, ['push', 'promote'], true)) {
        http_response_code(422);
        json_out(['ok' => false, 'error' => '未知 action：' . $action . '（须为 push/promote）']);
    }

    /* ---- SEC-7 · 收端键白名单强制（只取白名单键；黑名单键忽略，落库成本/原名恒 0）
       SEC 白名单延续（血缘修复 2026-09-10）：source_code=版本记录码 / source_family_code=族锚（族首 FR 码）两血缘键入白名单，
       收端只从白名单键取血缘（SEC 零增列：无新增表列，族链落现有 parent_id/root_id） ---- */
    $wRecipe = ['name','version','product_name','net_content','exec_std','product_type','equipment_type','process_type','scope','usage_scope','source_code','source_family_code','total_weight','yield_rate','config_batch_weight','estimated_output','scale_range','proc_mode','proc_loss','loss_detail','prod_cat_code','formula_cat_code','proc_cat_code'];
    $wBom    = ['material_code','quantity','unit','wastage_rate','process_step','feeding_group','mat_handle','material_cat','sort','child_recipe_code'];
    $wProc   = ['step_no','name','content','temp_req','time_req','action_req','equipment','key_point','ccp_flag','ccp_type','feeding_group','batch_tag','batch_weight','pressure_req','duration','target_phenomenon'];
    $wCtrl   = ['title','level','descr','freq','deviation','sort','limit_value','method','judge','ccp_no','ccp_type','standard_name'];
    $wOut    = ['name','spec','quantity','unit','yield_rate','output_type','product_code','process_step','equipment','code','total_input'];
    $pick = function (array $src, array $keys): array { $o = []; foreach ($keys as $k) { if (array_key_exists($k, $src)) { $o[$k] = $src[$k]; } } return $o; };
    $rh = $pick($r, $wRecipe);
    $bomRows  = array_map(fn($b) => $pick((array) $b, $wBom), (array) ($in['bom'] ?? []));
    $procRows = array_map(fn($p) => $pick((array) $p, $wProc), (array) ($in['process'] ?? []));
    $ctrlRows = array_map(fn($c) => $pick((array) $c, $wCtrl), (array) ($in['control'] ?? []));
    $outRows  = array_map(fn($o) => $pick((array) $o, $wOut), (array) ($in['output'] ?? []));
    /* ---- F1/F2 血缘键解析（白名单内 · 2026-09-10） ----
     * source_code=智味版本记录码（幂等键；F1 防派生新版断链）；source_family_code=族锚=族首 FR 码（F2 归族锚）。
     * 旧 payload（两键缺失）→ 降级兼容（D-PT-2 容错段）：source_code 兜底 r.code（translate 同源值），
     * 族锚为空 → 维持现状"孤儿插入"路径（存量链路零影响）。 */
    $srcCode = (string) ($rh['source_code'] ?? '');
    if ($srcCode === '') { $srcCode = (string) ($r['source_code'] ?? $r['code'] ?? ''); }
    $familyCode = (string) ($rh['source_family_code'] ?? $r['source_family_code'] ?? '');

    /* ================= promote · 正式量产通知（轻转换 · 无明细重传） ================= */
    if ($action === 'promote') {
        $depCode = (string) ($r['deploy_code'] ?? '');
        /* 族首定位：锚=族首行 source_code（族锚缺失时降级 source_code 精确行定位） */
        $headId = 0;
        if ($familyCode !== '') {
            $stH = $pdo->prepare("SELECT id FROM recipe_master WHERE source_code=? AND source_system='zhiwei' AND deleted_at IS NULL ORDER BY id LIMIT 1");
            $stH->execute([$familyCode]);
            $headId = (int) $stH->fetchColumn();
        }
        /* 目标=族内最新 in_use 行（版本链语义：push 已保证族内至多一条 in_use pilot/生产链） */
        $target = null;
        if ($headId > 0) {
            $stT = $pdo->prepare("SELECT id,code,name,version,recipe_kind,locked,status FROM recipe_master WHERE (id=? OR root_id=?) AND status='in_use' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
            $stT->execute([$headId, $headId]);
            $target = $stT->fetch(PDO::FETCH_ASSOC);
        } elseif ($srcCode !== '') {
            $stT = $pdo->prepare("SELECT id,code,name,version,recipe_kind,locked,status FROM recipe_master WHERE source_code=? AND source_system='zhiwei' AND status='in_use' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
            $stT->execute([$srcCode]);
            $target = $stT->fetch(PDO::FETCH_ASSOC);
        }
        if (!$target) {
            http_response_code(409);
            json_out(['ok' => false, 'error' => 'promote 未命中：族内无现行 in_use 行可转量产（中试镜像须先经 push 落库）']);
        }
        if ((string) ($target['recipe_kind'] ?? '') === 'production') {
            /* D-PT-5 幂等：已 production 重复通知 → 幂等回 ok（无副作用，不重复冻结/留痕） */
            json_out(['ok' => true, 'msg' => '正式量产通知幂等：' . $target['code'] . ' 已是量产配方（重复通知无副作用）', 'code' => $target['code'], 'id' => (int) $target['id']]);
        }
        if ((string) ($target['recipe_kind'] ?? '') !== 'pilot') {
            http_response_code(409);
            json_out(['ok' => false, 'error' => 'promote 目标 recipe_kind 非 pilot（现行值=' . (string) ($target['recipe_kind'] ?? '') . '）：请先经 push 下发中试镜像']);
        }
        /* 转换：recipe_kind pilot→production + locked=1 量产冻结（禁反馈校准/禁覆盖/禁编辑） */
        $lockNote = '量产冻结：正式量产通知（' . ($depCode !== '' ? $depCode . ' · ' : '') . date('Y-m-d H:i:s') . '）——禁反馈校准/禁覆盖/禁编辑，修订回智味派生新版本（量产受控变更）';
        $up = $pdo->prepare("UPDATE recipe_master SET recipe_kind='production', locked=1, locked_at=?, lock_note=? WHERE id=? AND recipe_kind='pilot'");
        $up->execute([$now, $lockNote, (int) $target['id']]);
        if ($up->rowCount() !== 1) {
            http_response_code(409);
            json_out(['ok' => false, 'error' => 'promote 转换失败（目标行状态已变），请重试']);
        }
        $pdo->prepare("INSERT INTO recipe_trace (recipe_id,step,result,opinion,created_by,created_name,created_at) VALUES (?,?,?,?,?,?,?)")
            ->execute([(int) $target['id'], '量产通知', '转量产正式：recipe_kind pilot→production · locked=1 量产冻结（正式量产受控变更，改=回智味派生新版本）', $depCode, 'system', '智味下发', $now]);
        json_out(['ok' => true, 'msg' => '正式量产通知已生效：' . $target['code'] . '（recipe_kind→production · 已冻结 locked=1）', 'code' => $target['code'], 'id' => (int) $target['id']]);
    }

    /* ---- J-PT-ONT-1 · 根级校验（四码四根；错根/不在树 → 422 拒绝且不建码） ---- */
    $rootNeed = ['prod_cat_code' => 'ONT_003', 'formula_cat_code' => 'ONT_013', 'proc_cat_code' => 'ONT_015'];
    foreach ($rootNeed as $f => $root) {
        $v = (string) ($rh[$f] ?? '');
        if ($v === '') {
            http_response_code(422);
            json_out(['ok' => false, 'error' => 'payload 缺少本体码：' . $f]);
        }
        if (cy_root_of_code($v) !== $root) {
            http_response_code(422);
            json_out(['ok' => false, 'error' => '分类码非策元' . ['prod_cat_code' => '产品分类本体 ONT_003', 'formula_cat_code' => '配方分类本体 ONT_013', 'proc_cat_code' => '工艺分类本体 ONT_015'][$f] . '：' . $v]);
        }
    }
    /* BOM 行：主档存在性（kind=material）+ 分类根 ONT_005 */
    $masterCache = [];
    $masterOf = function (string $code) use ($pdo, &$masterCache): ?array {
        if ($code === '') { return null; }
        if (!array_key_exists($code, $masterCache)) {
            $st = $pdo->prepare("SELECT item_code,item_name,item_kind,mat_cat_code FROM pm_item_master WHERE item_code=? AND deleted_at IS NULL");
            $st->execute([$code]);
            $masterCache[$code] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        return $masterCache[$code];
    };
    foreach ($bomRows as $bi => $b) {
        $mc = (string) ($b['material_code'] ?? '');
        if ($mc === '') { http_response_code(422); json_out(['ok' => false, 'error' => 'BOM 第 ' . ($bi + 1) . ' 行缺 material_code']); }
        $m = $masterOf($mc);
        if (!$m) { http_response_code(422); json_out(['ok' => false, 'error' => '生产料品主档未建（PM 码无主档行，映射未初始化）：' . $mc]); }
        if ((string) $m['item_kind'] !== 'material') { http_response_code(422); json_out(['ok' => false, 'error' => 'BOM 料码主档 kind 非 material：' . $mc]); }
        $cat = (string) ($b['material_cat'] ?? '');
        if ($cat === '') { http_response_code(422); json_out(['ok' => false, 'error' => 'BOM 第 ' . ($bi + 1) . ' 行缺 material_cat（本体码）']); }
        if (cy_root_of_code($cat) !== 'ONT_005') { http_response_code(422); json_out(['ok' => false, 'error' => 'BOM 分类码非策元物料分类本体 ONT_005：' . $cat]); }
        if ((string) $m['mat_cat_code'] !== '' && (string) $m['mat_cat_code'] !== $cat) {
            http_response_code(422); json_out(['ok' => false, 'error' => 'BOM 分类码与主档 mat_cat_code 不一致：' . $mc . ' 主档=' . $m['mat_cat_code'] . ' payload=' . $cat]);
        }
    }
    /* 产出行：product_code → 主档 kind=product + 主档 mat_cat 根 ONT_003 */
    foreach ($outRows as $oi => $o) {
        $pc = (string) ($o['product_code'] ?? '');
        if ($pc === '') { continue; } /* 非主产出（未映射）行跳过 */
        $m = $masterOf($pc);
        if (!$m) { http_response_code(422); json_out(['ok' => false, 'error' => '产出料品主档未建：' . $pc]); }
        if ((string) $m['item_kind'] !== 'product') { http_response_code(422); json_out(['ok' => false, 'error' => '产出码主档 kind 非 product：' . $pc]); }
        if ((string) $m['mat_cat_code'] !== '' && cy_root_of_code((string) $m['mat_cat_code']) !== 'ONT_003') {
            http_response_code(422); json_out(['ok' => false, 'error' => '产出主档分类码根非 ONT_003 产品分类本体：' . $pc]);
        }
    }

    /* ---- 生成/复用配方码（版本链三态 · 血缘修复 F1/F2 · 2026-09-10） ----
     * 族锚=source_family_code（payload 族首 FR 码）；同族成员以 source_code（版本记录码）+ version 精确定位：
     *  ① 同族同 version 已接收（同版本记录重推修订）→ 现 UPDATE + 清明细重灌（幂等路径不变，parent/root 不动）；
     *  ② 同族新 version（派生新版本首推）→ INSERT 新行后写链：parent_id=族内当前最新 in_use 行、root_id=族首行，
     *     旧版 in_use 行 → archived（同智味发布语义：生产只认族内最新版，旧版保留可追溯）；
     *  ③ 族首首推（族锚码无存量行）→ INSERT 后自指 parent_id=root_id=id（同智味族首语义）。
     * 旧 payload（族锚缺失）→ 降级兼容（D-PT-2）：维持原"source_code+version 命中即更新、否则 INSERT"路径（无链）。
     * 列面零新增（SEC 零增列）：血缘落库复用现 source_code + parent_id/root_id，无新表列。 */
    $y = date('Y');
    $st = $pdo->prepare("SELECT COUNT(*) FROM recipe_master WHERE code LIKE ?");
    $st->execute(['FRP-' . $y . '-%']);
    $code = 'FRP-' . $y . '-' . str_pad((string) ((int) $st->fetchColumn() + 1), 4, '0', STR_PAD_LEFT);
    $version = (string) ($rh['version'] ?? 'v1.0');
    $chainNote = '';    // 版本链事件留痕（拼入接收 trace）
    /* 族首定位：source_code=族锚码 的最早行（族首首推时 source_code=自身码=族锚码 → 恒可命中；旧版 archived 不影响定位） */
    $headId = 0;
    if ($familyCode !== '') {
        $sth = $pdo->prepare("SELECT id FROM recipe_master WHERE source_code=? AND source_system='zhiwei' AND deleted_at IS NULL ORDER BY id LIMIT 1");
        $sth->execute([$familyCode]);
        $headId = (int) $sth->fetchColumn();
    }
    $dup = $pdo->prepare("SELECT id FROM recipe_master WHERE source_code=? AND version=? AND source_system='zhiwei' AND deleted_at IS NULL ORDER BY id LIMIT 1");
    $dup->execute([$srcCode, $version]);
    $existId = (int) $dup->fetchColumn();
    $recId = 0;
    $name = (string) ($rh['name'] ?? '');
    $usageScope = (string) ($rh['usage_scope'] ?? $rh['scope'] ?? 'production');
    $nameC = mb_substr($name, 0, 60);
    $nameC = str_replace('（镜像）', '', $nameC);
    if ($existId > 0) {
        $recId = $existId;
        /* D-PT-6 量产锁定后修订路径：同版修订命中 locked 行 → 409（禁覆盖；量产受控变更走智味派生新版本） */
        $stLk = $pdo->prepare("SELECT locked FROM recipe_master WHERE id=?");
        $stLk->execute([$existId]);
        if ((int) $stLk->fetchColumn() === 1) {
            http_response_code(409);
            json_out(['ok' => false, 'error' => '配方已量产冻结（locked=1）：同版修订禁覆盖——量产受控变更，须回智味派生新版本再下发中试']);
        }
        $pdo->prepare("UPDATE recipe_master SET name=?,status='in_use',recipe_kind='pilot',product_name=?,net_content=?,exec_std=?,product_type=?,equipment_type=?,process_type=?,usage_scope=?,total_weight=?,yield_rate=?,config_batch_weight=?,estimated_output=?,scale_range=?,proc_mode=?,proc_loss=?,loss_detail=?,prod_cat_code=?,formula_cat_code=?,proc_cat_code=?,total_cost=0,unit_cost=0,updated_at=? WHERE id=?")
            ->execute([$nameC, (string) ($rh['product_name'] ?? ''), (string) ($rh['net_content'] ?? ''), (string) ($rh['exec_std'] ?? ''), (string) ($rh['product_type'] ?? ''), (string) ($rh['equipment_type'] ?? ''), (string) ($rh['process_type'] ?? ''), $usageScope, (float) ($rh['total_weight'] ?? 0), (float) ($rh['yield_rate'] ?? 0), (float) ($rh['config_batch_weight'] ?? 0), (float) ($rh['estimated_output'] ?? 0), (string) ($rh['scale_range'] ?? ''), (string) ($rh['proc_mode'] ?? ''), (float) ($rh['proc_loss'] ?? 0), (string) ($rh['loss_detail'] ?? ''), (string) ($rh['prod_cat_code'] ?? ''), (string) ($rh['formula_cat_code'] ?? ''), (string) ($rh['proc_cat_code'] ?? ''), $now, $existId]);
        /* 清明细重灌（旧测试行含泄漏 price/cost/原名 → 整清重灌，SEC-5） */
        foreach (['recipe_bom', 'recipe_process', 'recipe_control', 'recipe_output'] as $tb) {
            $pdo->prepare("DELETE FROM $tb WHERE recipe_id=?")->execute([$existId]);
        }
    } else {
        /* F2 修复（验无漏 t7 F2 blocker）：新码 INSERT 列=32、占位符=32、绑定参数=32 全对齐
           —— total_cost/unit_cost 恒 0（SEC-7 收端兜底）；output_weight=estimated_output（沿用 B 语义）；
           血缘落库：source_code=版本记录码（F1 非空），parent_id/root_id 随链补写（见下） */
        $pdo->prepare("INSERT INTO recipe_master (code,name,type,version,status,usage_scope,product_name,net_content,exec_std,source_system,source_code,total_weight,total_cost,unit_cost,yield_rate,output_weight,config_batch_weight,estimated_output,scale_range,product_type,equipment_type,process_type,proc_mode,proc_loss,loss_detail,prod_cat_code,formula_cat_code,proc_cat_code,created_by,created_name,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$code, $nameC, 'PROCESS', $version, 'in_use', $usageScope, (string) ($rh['product_name'] ?? ''), (string) ($rh['net_content'] ?? ''), (string) ($rh['exec_std'] ?? ''), 'zhiwei', $srcCode, (float) ($rh['total_weight'] ?? 0), 0, 0, (float) ($rh['yield_rate'] ?? 0), (float) ($rh['estimated_output'] ?? 0), (float) ($rh['config_batch_weight'] ?? 0), (float) ($rh['estimated_output'] ?? 0), (string) ($rh['scale_range'] ?? ''), (string) ($rh['product_type'] ?? ''), (string) ($rh['equipment_type'] ?? ''), (string) ($rh['process_type'] ?? ''), (string) ($rh['proc_mode'] ?? ''), (float) ($rh['proc_loss'] ?? 0), (string) ($rh['loss_detail'] ?? ''), (string) ($rh['prod_cat_code'] ?? ''), (string) ($rh['formula_cat_code'] ?? ''), (string) ($rh['proc_cat_code'] ?? ''), 'system', '智味下发', $now, $now]);
        $recId = (int) $pdo->lastInsertId();
        /* 中试镜像落值 recipe_kind='pilot'（A-2 类型位：推送即中试验证；量产由 promote 通知转换） */
        $pdo->prepare("UPDATE recipe_master SET recipe_kind='pilot' WHERE id=?")->execute([$recId]);
        if ($familyCode !== '') {
            if ($headId === 0) {
                /* ③ 族首首推：自指 parent_id=root_id=id（同智味族首语义；存量族首行 0/自指兼容——不动存量） */
                $pdo->prepare("UPDATE recipe_master SET parent_id=id, root_id=id WHERE id=?")->execute([$recId]);
                $chainNote = ' · 族首建档（parent_id=root_id=id 自指）';
            } else {
                /* ② 同族新 version：parent_id=族内当前最新 in_use 行、root_id=族首行；
                   旧版 in_use → archived（locked=0 才归档——locked=1 量产冻结基准行保留在产，受控切换位点后续批） */
                $parentId = $headId;
                $stp2 = $pdo->prepare("SELECT id FROM recipe_master WHERE (id=? OR root_id=?) AND status='in_use' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
                $stp2->execute([$headId, $headId]);
                $pid = (int) $stp2->fetchColumn();
                if ($pid > 0) { $parentId = $pid; }
                $pdo->prepare("UPDATE recipe_master SET parent_id=?, root_id=? WHERE id=?")->execute([$parentId, $headId, $recId]);
                $arch = $pdo->prepare("UPDATE recipe_master SET status='archived' WHERE (id=? OR root_id=?) AND id<>? AND status='in_use' AND locked=0 AND deleted_at IS NULL");
                $arch->execute([$headId, $headId, $recId]);
                $chainNote = ' · 派生新版本 ' . $version . '：parent_id=#' . $parentId . ' root_id=#' . $headId . '（旧版 archived）';
            }
        }
    }
    /* BOM（material_name 回填=策元主档名；价格/成本/供应商/备注恒 0/空 —— 收端兜底） */
    foreach ($bomRows as $i => $b) {
        $m = $masterOf((string) ($b['material_code'] ?? ''));
        $pdo->prepare("INSERT INTO recipe_bom (recipe_id,material_code,material_name,material_cat,quantity,unit,wastage_rate,supplier,price,cost,process_step,feeding_group,child_recipe_code,mat_handle,sort,remark,created_at,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)")
            ->execute([$recId, (string) ($b['material_code'] ?? ''), (string) ($m['item_name'] ?? ''), (string) ($b['material_cat'] ?? ''), (float) ($b['quantity'] ?? 0), (string) ($b['unit'] ?? 'kg'), (float) ($b['wastage_rate'] ?? 0), '', 0, 0, (int) ($b['process_step'] ?? 0), (int) ($b['feeding_group'] ?? 0), (string) ($b['child_recipe_code'] ?? ''), (string) ($b['mat_handle'] ?? ''), $i + 1, '', $now]);
    }
    /* 工艺 */
    foreach ($procRows as $p) {
        $pdo->prepare("INSERT INTO recipe_process (recipe_id,step_no,name,content,temp_req,time_req,action_req,equipment,key_point,ccp_flag,ccp_type,feeding_group,batch_tag,batch_weight,output_code,input_code,pressure_req,duration,target_phenomenon,sort,created_at,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)")
            ->execute([$recId, (int) ($p['step_no'] ?? 0), (string) ($p['name'] ?? ''), (string) ($p['content'] ?? ''), (string) ($p['temp_req'] ?? ''), (string) ($p['time_req'] ?? ''), (string) ($p['action_req'] ?? ''), (string) ($p['equipment'] ?? ''), (string) ($p['key_point'] ?? ''), (int) ($p['ccp_flag'] ?? 0), (string) ($p['ccp_type'] ?? 'normal'), (int) ($p['feeding_group'] ?? 0), (string) ($p['batch_tag'] ?? ''), (float) ($p['batch_weight'] ?? 0), (string) ($p['output_code'] ?? ''), (string) ($p['input_code'] ?? ''), (string) ($p['pressure_req'] ?? ''), (string) ($p['duration'] ?? ''), (string) ($p['target_phenomenon'] ?? ''), (int) ($p['sort'] ?? 0), $now]);
    }
    /* 控制点（含补 6 列：limit_value/method/judge/ccp_no/ccp_type/standard_name） */
    foreach ($ctrlRows as $c) {
        $pdo->prepare("INSERT INTO recipe_control (recipe_id,title,level,descr,freq,deviation,sort,limit_value,method,judge,ccp_no,ccp_type,standard_name,created_at,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)")
            ->execute([$recId, (string) ($c['title'] ?? ''), (string) ($c['level'] ?? 'normal'), (string) ($c['descr'] ?? ''), (string) ($c['freq'] ?? ''), (string) ($c['deviation'] ?? ''), (int) ($c['sort'] ?? 0), (string) ($c['limit_value'] ?? ''), (string) ($c['method'] ?? ''), (string) ($c['judge'] ?? ''), (string) ($c['ccp_no'] ?? ''), (string) ($c['ccp_type'] ?? 'ccp'), (string) ($c['standard_name'] ?? ''), $now]);
    }
    /* 产出 */
    foreach ($outRows as $i => $o) {
        $pdo->prepare("INSERT INTO recipe_output (recipe_id,name,spec,quantity,unit,yield_rate,output_type,product_code,process_step,equipment,code,total_input,sort,created_at,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)")
            ->execute([$recId, (string) ($o['name'] ?? ''), (string) ($o['spec'] ?? ''), (float) ($o['quantity'] ?? 0), (string) ($o['unit'] ?? 'kg'), (float) ($o['yield_rate'] ?? 0), (string) ($o['output_type'] ?? 'main'), (string) ($o['product_code'] ?? ''), (int) ($o['process_step'] ?? 0), (string) ($o['equipment'] ?? ''), (string) ($o['code'] ?? ''), (float) ($o['total_input'] ?? 0), $i + 1, $now]);
    }
    /* 留痕（文案 T 化 · D-批6.1/§一.3：目标量 T=payload recipe.config_batch_weight，缺省回退 C 档表法 1000——
       与发端 send-push 回执同源口径；数值链落库早已 payload 驱动，此处仅展示文案不再钉死 1000） */
    $Tkg = (float) ($rh['config_batch_weight'] ?? 0);
    if (!($Tkg > 0)) { $Tkg = 1000.0; }
    $Ttxt = rtrim(rtrim(number_format($Tkg, 4, '.', ''), '0'), '.');
    $pdo->prepare("INSERT INTO recipe_trace (recipe_id,step,result,opinion,created_by,created_name,created_at) VALUES (?,?,?,?,?,?,?)")
        ->execute([$recId, '接收', '智味配方下发接收（' . ($srcCode !== '' ? $srcCode . ' ' : '') . (string) ($rh['version'] ?? '') . ' · C 档 ' . $Ttxt . 'kg 中试镜像' . $chainNote . '）', (string) ($r['deploy_code'] ?? ''), 'system', '智味下发', $now]);
    json_out(['ok' => true, 'msg' => '配方已接收落库（C 档 ' . $Ttxt . 'kg 中试镜像 · 收端键白名单纯净）', 'code' => $existId > 0 ? (string) ($pdo->query("SELECT code FROM recipe_master WHERE id=" . (int) $existId)->fetchColumn()) : $code, 'id' => $recId]);
}

/* ================= 中试加工配方页（策元镜像消费 · 只读 API，2026-09-09 实施批） =================
 * GET /api/recipe-pilot/list?kw=     中试镜像列表（FRP 中试配方，source_system='zhiwei'）
 * GET /api/recipe-pilot/get?id=N     详情（头部/BOM(主档 join)/工艺/CCP 6 列/产出/留痕/C 档数据块）
 * 保密：成本/原名零出现（落库即结构性零金额）；料行名=pm_item_master.item_name；分类码=策元本体名+根 */
if ($path === '/api/recipe-pilot/list' && $method === 'GET') {
    $me = currentUser(); if (!$me) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $kw = trim((string) ($_GET['kw'] ?? ''));
    $fw = " WHERE source_system='zhiwei' AND deleted_at IS NULL"; $fp = [];
    if ($kw !== '') { $fw .= ' AND (name LIKE ? OR code LIKE ? OR source_code LIKE ? OR product_name LIKE ?)'; array_push($fp, "%$kw%", "%$kw%", "%$kw%", "%$kw%"); }
    $st = $pdo->prepare("SELECT id,code,name,version,status,product_name,source_code,config_batch_weight,estimated_output,scale_range,proc_mode,updated_at FROM recipe_master$fw ORDER BY id DESC LIMIT 200");
    $st->execute($fp);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sr = json_decode((string) ($r['scale_range'] ?? ''), true) ?: [];
        $rows[] = [
            'id' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'version' => $r['version'],
            'status' => $r['status'], 'source_code' => $r['source_code'], 'product_name' => $r['product_name'],
            'config_batch_weight' => (float) $r['config_batch_weight'], 'estimated_output' => (float) $r['estimated_output'],
            'scale_note' => (string) ($sr['note'] ?? ''), 'nominal' => (string) ($sr['nominal'] ?? ''),
            'tiers' => $sr['tiers'] ?? [], 'proc_mode' => $r['proc_mode'], 'updated_at' => $r['updated_at'],
        ];
    }
    json_out(['ok' => true, 'list' => $rows, 'total' => count($rows)]);
}

if ($path === '/api/recipe-pilot/get' && $method === 'GET') {
    $me = currentUser(); if (!$me) { header('HTTP/1.1 401 Unauthorized'); json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) { json_out(['ok' => false, 'error' => '缺 id']); }
    $st = $pdo->prepare("SELECT * FROM recipe_master WHERE id=? AND deleted_at IS NULL AND source_system='zhiwei'");
    $st->execute([$id]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) { json_out(['ok' => false, 'error' => '中试镜像配方不存在']); }
    /* 本体名链 + 根徽标（cat_category 母链） */
    $catMap = [];
    foreach ($pdo->query("SELECT category_code,category_name,parent_code FROM cat_category")->fetchAll(PDO::FETCH_ASSOC) as $c) { $catMap[$c['category_code']] = $c; }
    $pathOf = function (string $code) use ($catMap): array {
        $codes = []; $cur = $code; $guard = 0;
        while ($cur !== '' && isset($catMap[$cur]) && $guard++ < 30) { array_unshift($codes, $cur); $cur = (string) ($catMap[$cur]['parent_code'] ?? ''); }
        $names = [];
        foreach ($codes as $c) { $names[] = (string) ($catMap[$c]['category_name'] ?? $c); }
        return ['code' => $code, 'root' => $codes[0] ?? '', 'root_name' => (string) ($catMap[$codes[0] ?? '']['category_name'] ?? ''), 'chain' => $names, 'chain_txt' => implode(' > ', $names)];    };
    $sr = json_decode((string) ($m['scale_range'] ?? ''), true) ?: [];
    $ld = json_decode((string) ($m['loss_detail'] ?? ''), true) ?: [];
    /* BOM join 主档 */
    $pm = [];
    foreach ($pdo->query("SELECT item_code,item_name,item_kind,spec,unit FROM pm_item_master WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $it) { $pm[$it['item_code']] = $it; }
    $bomRows = [];
    $stb = $pdo->prepare("SELECT * FROM recipe_bom WHERE recipe_id=? AND deleted_at IS NULL ORDER BY sort,id");
    $stb->execute([$id]);
    $sumKg = 0.0;
    foreach ($stb->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $sumKg += (float) $b['quantity'];
        $bomRows[] = [
            'material_code' => $b['material_code'], 'material_name' => $b['material_name'],
            'spec' => (string) ($pm[$b['material_code']]['spec'] ?? ''),
            'material_cat' => $b['material_cat'], 'material_cat_name' => (string) ($catMap[$b['material_cat']]['category_name'] ?? ''),
            'quantity' => (float) $b['quantity'], 'unit' => $b['unit'], 'wastage_rate' => (float) $b['wastage_rate'],
            'process_step' => (int) $b['process_step'], 'feeding_group' => (int) $b['feeding_group'],
            'mat_handle' => $b['mat_handle'], 'sort' => (int) $b['sort'],
        ];
    }
    /* 投料组（源配方组名不随推——生产按组号+投料顺序执行） */
    $groups = [];
    foreach ($bomRows as $b) {
        $g = (int) $b['feeding_group'];
        if ($g > 0) {
            $groups[$g]['group_no'] = $g;
            $groups[$g]['name'] = 'G' . $g . ' 投料组';
            $groups[$g]['members'][] = $b['material_name'] . ' ' . rtrim(rtrim(number_format((float) $b['quantity'], 4, '.', ''), '0'), '.') . 'kg';
        }
    }
    ksort($groups);
    $groups = array_values(array_map(fn($g) => ['group_no' => $g['group_no'], 'name' => $g['name'], 'members' => $g['members'], 'member_count' => count($g['members'])], $groups));
    /* 工艺 / CCP / 产出 / 留痕 */
    $procRows = [];
    $stp = $pdo->prepare("SELECT * FROM recipe_process WHERE recipe_id=? AND deleted_at IS NULL ORDER BY step_no,id");
    $stp->execute([$id]);
    foreach ($stp->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $procRows[] = ['step_no' => (int) $p['step_no'], 'name' => $p['name'], 'content' => $p['content'], 'temp_req' => $p['temp_req'], 'time_req' => $p['time_req'], 'action_req' => $p['action_req'], 'equipment' => $p['equipment'], 'key_point' => $p['key_point'], 'ccp_flag' => (int) $p['ccp_flag'], 'ccp_type' => $p['ccp_type'], 'ccp_no' => (string) ($p['ccp_no'] ?? ''), 'feeding_group' => (int) $p['feeding_group'], 'batch_tag' => $p['batch_tag'], 'batch_weight' => (float) $p['batch_weight'], 'target_phenomenon' => $p['target_phenomenon']];
    }
    $ctrlRows = [];
    $stc = $pdo->prepare("SELECT * FROM recipe_control WHERE recipe_id=? AND deleted_at IS NULL ORDER BY sort,id");
    $stc->execute([$id]);
    foreach ($stc->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $ctrlRows[] = ['title' => $c['title'], 'level' => $c['level'], 'descr' => $c['descr'], 'freq' => $c['freq'], 'deviation' => $c['deviation'], 'limit_value' => $c['limit_value'], 'method' => $c['method'], 'judge' => $c['judge'], 'ccp_no' => $c['ccp_no'], 'ccp_type' => $c['ccp_type'], 'standard_name' => $c['standard_name']];
    }
    $outRows = [];
    $sto = $pdo->prepare("SELECT * FROM recipe_output WHERE recipe_id=? AND deleted_at IS NULL ORDER BY sort,id");
    $sto->execute([$id]);
    foreach ($sto->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $outRows[] = ['name' => $o['name'], 'spec' => $o['spec'], 'quantity' => (float) $o['quantity'], 'unit' => $o['unit'], 'yield_rate' => (float) $o['yield_rate'], 'output_type' => $o['output_type'], 'product_code' => $o['product_code'], 'code' => $o['code'], 'total_input' => (float) $o['total_input'], 'process_step' => (int) $o['process_step']];
    }
    $traceRows = [];
    $stt = $pdo->prepare("SELECT step,result,opinion,created_by,created_name,created_at FROM recipe_trace WHERE recipe_id=? ORDER BY id DESC LIMIT 30");
    $stt->execute([$id]);
    $traceRows = $stt->fetchAll(PDO::FETCH_ASSOC);
    json_out([
        'ok' => true,
        'recipe' => [
            'id' => (int) $m['id'], 'code' => $m['code'], 'name' => $m['name'], 'version' => $m['version'], 'status' => $m['status'],
            'source_code' => $m['source_code'], 'product_name' => $m['product_name'], 'net_content' => $m['net_content'],
            'exec_std' => $m['exec_std'], 'product_type' => $m['product_type'], 'equipment_type' => $m['equipment_type'],
            'process_type' => $m['process_type'], 'proc_mode' => $m['proc_mode'], 'usage_scope' => $m['usage_scope'],
            'config_batch_weight' => (float) $m['config_batch_weight'], 'total_weight' => (float) $m['total_weight'],
            'estimated_output' => (float) $m['estimated_output'], 'yield_rate' => (float) $m['yield_rate'],
            'proc_loss' => (float) $m['proc_loss'],
            'prod_cat_code' => $m['prod_cat_code'], 'formula_cat_code' => $m['formula_cat_code'], 'proc_cat_code' => $m['proc_cat_code'],
            'updated_at' => $m['updated_at'],
            'cats' => ['prod' => $pathOf((string) $m['prod_cat_code']), 'formula' => $pathOf((string) $m['formula_cat_code']), 'proc' => $pathOf((string) $m['proc_cat_code'])],
            'scale' => ['range' => $sr, 'loss_detail' => $ld, 'bom_sum_kg' => round($sumKg, 4)],
        ],
        'bom' => $bomRows, 'groups' => $groups, 'process' => $procRows, 'control' => $ctrlRows,
        'output' => $outRows, 'trace' => $traceRows,
    ]);
}
