<?php
/* ============================================================
 * 表单设计器 API（F2 三段式画布）
 * - GET  /api/form-designer/load?code=xxx  加载表单（layout 旧格式自动转 v2）
 * - POST /api/form-designer/save            保存 layout v2
 * - POST /api/form-designer/create          新建表单（name/entity）
 * - GET  /api/form/history?code=&field=     表单字段历史值（F8 智能检索输入框）
 * ============================================================ */
/* 🔒 P2 · 设计态 API 服务端强制闸（改前【完全裸奔】：只靠页面闸 ⇒ 任何登录用户可直调此 API 改表单定义）
   判据：非设计态角色 POST /api/form-designer/save ⇒ 403 FORBIDDEN_DESIGN ＋ 拒绝留痕；证伪：仍返字段校验错误（= 未拦）。 */
if (strpos($path, '/api/form-designer/') === 0) { require_once __DIR__ . '/../core/DesignAccess.php'; DesignAccess::requireApi('表单设计器'); }

/* ══════════════════════════════════════════════════════════════════════════
 * 🛑 S1-G01 闸门出口：HTTP 4xx + 结构化错误体
 *   原因：原实现 validate() FAIL 只回 {ok:false} 且 HTTP 200 —— 调用方/脚本
 *   极易把"没落库"误读成"请求成功"。闸2 要求 FAIL 即 4xx 真拒绝。
 * ══════════════════════════════════════════════════════════════════════════ */
if (!function_exists('json_guard_fail')) {
    function json_guard_fail(string $msg, array $details = [], int $status = 422): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $msg, 'details' => $details, 'guard' => 'S1-G01'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

/* ---------------- 表单字段历史值（F8 智能检索输入框数据源） ---------------- */
if ($path === '/api/form/history' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $code = trim((string) ($_GET['code'] ?? ''));
    $field = trim((string) ($_GET['field'] ?? ''));
    if ($code === '' || $field === '') { json_out(['ok' => true, 'values' => []]); }
    $st = db()->prepare('SELECT entity FROM form_defs WHERE code=?');
    $st->execute([$code]);
    $entity = $st->fetchColumn();
    if (!$entity) { json_out(['ok' => true, 'values' => []]); }
    // 从该类表单历史记录取该字段去重值（按最近优先）
    $p = '$.' . $field;
    $st2 = db()->prepare("SELECT DISTINCT json_extract(data_json, ?) v FROM generic_records WHERE entity=? AND json_extract(data_json, ?) IS NOT NULL AND json_extract(data_json, ?) != '' ORDER BY id DESC LIMIT 30");
    $st2->execute([$p, $entity, $p, $p]);
    $values = array_map('strval', $st2->fetchAll(PDO::FETCH_COLUMN));
    json_out(['ok' => true, 'values' => $values]);
}

/* ---------------- 🌐 S2 2026-10-08 · API 数据源支撑（表单设计器「⑧ API」类型） ----------------
 * GET /api/form-designer/contract-apis  集成中心契约接口清单（只读·无敏感字段·继承上方 DesignAccess 设计态闸）
 *   ⇒ 数据源与 /api/httpbuilder/contract-apis 同一底表（integration_contracts.endpoints），
 *     但【不放行 auth/headers 等敏感配置】，只回 id/名称/方法/路径/实体 —— 禁手填 URL 的纯点选数据。
 * GET /api/form-designer/engine-list    引擎清单（SsoService 注册表·key/name/reserved）
 */
if ($path === '/api/form-designer/contract-apis' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $rows = db()->query('SELECT id, source_name, status, contract FROM integration_contracts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $j = json_decode((string) $r['contract'], true);
        if (!is_array($j)) { continue; }
        $eps = is_array($j['endpoints'] ?? null) ? $j['endpoints'] : [];
        foreach ($eps as $idx => $ep) {
            if (!is_array($ep)) { continue; }
            $m = strtoupper((string) ($ep['method'] ?? 'GET'));
            if ($m !== 'GET') { continue; } /* 取数=读：只列 GET 接口 */
            $out[] = [
                'contract_id' => (int) $r['id'],
                'contract_name' => (string) $r['source_name'],
                'status' => (string) $r['status'],
                'ep_index' => (int) $idx,
                'entity' => (string) ($ep['entity'] ?? ''),
                'path' => (string) ($ep['path'] ?? ''),
                'method' => $m,
            ];
        }
    }
    json_out(['ok' => true, 'rows' => $out, 'total' => count($out)]);
}
if ($path === '/api/form-designer/engine-list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/SsoService.php';
    $out = [];
    foreach (SsoService::engines() as $k => $e) {
        $out[] = ['key' => (string) $k, 'name' => (string) ($e['name'] ?? $k), 'reserved' => !empty($e['reserved'])];
    }
    json_out(['ok' => true, 'rows' => $out]);
}

if ($path === '/api/form-designer/load' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormControls.php';
    require_once __DIR__ . '/../core/FormVars.php';
    require_once __DIR__ . '/../core/FormLayout.php';
    $code = trim((string) ($_GET['code'] ?? ''));
    if ($code === '') { json_out(['ok' => false, 'error' => '表单代号必填']); }
    $st = db()->prepare('SELECT * FROM form_defs WHERE code=?');
    $st->execute([$code]);
    $f = $st->fetch();
    if (!$f) { json_out(['ok' => false, 'error' => '表单不存在']); }
    $rawLayout = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];

    /* ══════════════════════════════════════════════════════════════════════
     * 🛑 S1-G01 止血（2026-09-13）· 形态识别 ＋ 同序分派 ＋ 闸1/闸2/闸3
     * ----------------------------------------------------------------------
     * 缺陷：ceyuan form_defs 50 行中 36 行 = {master,controls} 无 html 的"B 形"。
     *   ① FormLayout::isV2() 要求 html 或 _v===2 ⇒ B 形判定 false；
     *   ② 旧代码无条件走 fromLegacy() —— 它把 master/controls 当【分区键名】迭代
     *      ⇒ 顶层 controls 7 → 0，且 master 整棵子树被丢弃；
     *   ③ 设计器画布仅由 layout.html 驱动 ⇒ 显示"已加载：0 控件"。
     * 一旦在画布上点「保存」，第 ② 步的清空结果即【落库】⇒ master.tabs
     * （该结构的唯一载体）不可逆丢失（form_defs 无版本表、无 snapshot 列）。
     *
     * 修复口径（合 form.php L86/L170 同序分派）：
     *   ① design_mode==='master' → master 分支（保留原样，只读呈现）
     *   ② FormLayout::isV2()     → v2 分支
     *   ③ 其余                   → legacy 分支（才允许 fromLegacy）
     * 并且：凡【不认识】的形态一律 只读 + 明确告警，禁静默置空。
     * ══════════════════════════════════════════════════════════════════════ */
    $bsDesignMode = (string) ($f['design_mode'] ?? 'entry');
    $bsIsMasterB  = (!FormLayout::isV2($rawLayout) && isset($rawLayout['master'])); // B 形判据（与总案 §3.2 一致）
    $bsRawCtl     = is_array($rawLayout['controls'] ?? null) ? count($rawLayout['controls']) : 0;
    $bsShape      = '';
    $bsDegraded   = false;   // true ⇒ 只读降级（闸1）
    $bsWarn       = '';

    if ($bsDesignMode === 'master') {
        /* ── 分支①：master（同 form.php L86 序号）────────────────────────── */
        $bsShape = $bsIsMasterB ? 'master-b' : 'master-v2';
        if ($bsIsMasterB) {
            /* 2a-guard 主断言：B 形 ⇒ 拒绝走 fromLegacy，原样保留 master 子树 */
            $bsDegraded = true; // B 形无 html，设计器不认该形态 ⇒ 只读，禁保存
            $bsTabs = is_array($rawLayout['master']['tabs'] ?? null) ? count($rawLayout['master']['tabs']) : 0;
            $bsWarn = '此表单为【master 型·B 形】布局（master 子树 + ' . $bsRawCtl . ' 个信息区控件 / ' . $bsTabs . ' 个页签），'
                . '设计器画布不认该形态。已【只读呈现】以防误保存清空 master.tabs —— 保存已被拒绝。'
                . '（运行字段真源 = master_field_defs，请到「主数据字段」页维护。）';
        }
        /* ★ 2a-guard 核心：原样透传，绝不做任何转换。
           旧代码在此处会走 fromLegacy() ⇒ master 子树被丢、controls 归零。 */
    } elseif (FormLayout::isV2($rawLayout)) {
        /* ── 分支②：v2（同 form.php L170 序号）───────────────────────────── */
        $bsShape = 'v2';
        $rawLayout = FormLayout::normalize($rawLayout);
    } else {
        /* ── 分支③：legacy ──────────────────────────────────────────────── */
        $bsShape = 'legacy';
        /* 闸1：形态识别 —— 不认识的形态一律 只读 + 告警，禁静默置空 */
        $bsKnown = true;
        if ($rawLayout !== [] && $bsRawCtl > 0) {
            /* 有顶层 controls 却无 html/_v ⇒ 既非合法 legacy 分区数组、又非 v2：
               极可能又是某类"新形态"被误当 legacy 展开（G-01 同型）⇒ 拒绝转换 */
            $bsKnown = false;
        }
        if (!$bsKnown) {
            $bsDegraded = true;
            $bsShape = 'unknown';
            $bsWarn = '此表单 layout 形态【无法识别】（含 ' . $bsRawCtl . ' 个顶层控件但无 html/_v 标识）。'
                . '已【只读呈现】并拒绝保存，以防 legacy 转换器误将结构当分区键名展开而清空。'
                . '请人工核对该表单 layout 后再决定处置。';
        } else {
            $fields = [];
            try {
                $fs = db()->prepare('SELECT field, ftype, label FROM field_meta WHERE entity=? AND enabled=1');
                $fs->execute([(string) $f['entity']]);
                $fields = $fs->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {}
            $rawLayout = FormLayout::fromLegacy($rawLayout, $fields);
            $rawLayout = FormLayout::normalize($rawLayout);
        }
    }
    // 流程定义列表（设计器流程绑定用）
    $flows = [];
    try {
        $fs2 = db()->query('SELECT id, name, biz_type FROM flow_defs WHERE enabled=1 ORDER BY id');
        foreach ($fs2->fetchAll(PDO::FETCH_ASSOC) as $fl2) { $flows[] = $fl2; }
    } catch (Throwable $e) {}
    /* 实体用途描述（entity_meta.desc_text）：V1-1 —— 编辑既有表单须带回设计器 */
    $descText = '';
    try {
        $ds = db()->prepare('SELECT desc_text FROM entity_meta WHERE entity=?');
        $ds->execute([(string) $f['entity']]);
        $descText = (string) ($ds->fetchColumn() ?: '');
    } catch (Throwable $e) { $descText = ''; }
    /* 🪟 DM-S3-R ①：回读弹窗档位（publish_conf.open.size；缺省 d1280 = 改前行为）
       🧬 DM-S3-R ⑤：回读本体挂接（form_defs.category_code / ont_type 既有两列）
       ⚠️ 五档白名单与 assets/js/app-modal.js 的 SIZES 严格同源（禁 640/720/860/900/1020） */
    $openSize = 'd1280';
    try {
        $pcRaw = json_decode((string) ($f['publish_conf'] ?? '{}'), true) ?: [];
        $szRaw = (string) ($pcRaw['open']['size'] ?? '');
        if (in_array($szRaw, ['d1280', 'd800', 'd600', 'd400', 'd300'], true)) { $openSize = $szRaw; }
    } catch (Throwable $e) {}
    json_out([
        'ok' => true,
        'form' => [
            'id' => (int) $f['id'], 'code' => $f['code'], 'name' => $f['name'],
            'entity' => (string) $f['entity'], 'submit_label' => (string) ($f['submit_label'] ?? ''),
            'domain' => (string) ($f['domain'] ?? ''), 'tab_code' => (string) ($f['tab_code'] ?? ''),
            'flow_id' => (int) ($f['flow_id'] ?? 0),
            /* 🛑 S1-G01：design_mode 白名单曾漏 'master'（库中 36 张 master 型表单
               读到该字段会一律回落 'entry'）⇒ 已补入。分派据此字段，
               漏配会导致 master 型表单被误判为 legacy。 */
            'design_mode' => in_array((string) ($f['design_mode'] ?? 'entry'), ['entry', 'overlay', 'doc', 'master'], true) ? (string) $f['design_mode'] : 'entry',
            'print_config' => json_decode((string) ($f['print_config'] ?? '{}'), true) ?: [],
            /* 实体用途描述：publish 写入 entity_meta.desc_text，编辑既有表单须回读，
               否则设计器描述框恒空、"描述必填"对已发布表单形同虚设（V1-1） */
            'desc' => $descText,
            /* 🪟 DM-S3-R ①：弹窗档位（前端据此回填"弹窗档位"格）
               🧬 DM-S3-R ⑤：本体挂接（表单级；前端据此回填本体挂接 UI） */
            'open_size' => $openSize,
            'category_code' => (string) ($f['category_code'] ?? ''),
            'ont_type' => (string) ($f['ont_type'] ?? ''),
        ],
        'layout' => $rawLayout,
        /* 🛑 S1-G01：形态识别 / 只读降级 / 告警（闸1）—— 前端据此禁用保存 */
        'shape' => $bsShape,
        'readonly_guard' => $bsDegraded,
        'guard_warn' => $bsWarn,
        'controls_all' => FormControls::all(),
        /* 📥 DM-S6 · **系统默认值来源表**（颜如栅 2026-09-14 · 承老路「控件获取系统的默认值…ip/用户/角色/组织/岗位/电话」）
           ★ 由服务端单一事实源提供 ⇒ 设计器下拉与运行期取值**不会两处漂移**（承 #993/#999/#1012 教训）。 */
        'def_sources' => FormControls::defaultSources(),
        /* ✅ DM-S6 · **验证规则表**（颜如栅 2026-09-15 · 承老路「是否必填项 + 格式验证」）
           ★ 同 `def_sources` 口径：**服务端单一事实源** ⇒ 设计器下拉与运行期校验**不两处漂移**。 */
        'valid_rules' => FormControls::validRules(),
        'vars' => FormVars::list(),
        'flows' => $flows,
    ]);
}

/* 🧬 DM-S3-R ⑤：本体选项（动态取值 · 非硬编码 7 项）
   - 返回 ont_type 去重清单（取自 cat_category，实测含 20 种）
   - 返回各 ont 下的分类清单（供"挂接分类"下拉）
   🔴 P0-6：纯查询 GET，无任何副作用（不写库、不建磁贴）
   🔴 P0-5：100% prepared statement（无 SQL 拼接）
   ⚠️ 依 T6 §3.1 R1 blocker：下拉必须动态取值 —— 硬编码 7 项会把 10 个
      超名单表单（cip/cost/eem/eoee/kpi/mi/mkt/ppd/tms/wo）的断裂缺陷复制进新路径。 */
if ($path === '/api/form-designer/ont-options' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $onts = []; $cats = [];
    try {
        foreach (db()->query('SELECT DISTINCT ont_type FROM cat_category WHERE ont_type IS NOT NULL AND ont_type <> "" ORDER BY ont_type') as $r) {
            $onts[] = (string) $r['ont_type'];
        }
        $stC = db()->prepare('SELECT category_code, category_name, ont_type FROM cat_category WHERE ont_type = ? ORDER BY category_code LIMIT 300');
        foreach ($onts as $ot) {
            $stC->execute([$ot]);
            $rows = [];
            foreach ($stC->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                $rows[] = ['category_code' => (string) $cr['category_code'], 'category_name' => (string) $cr['category_name']];
            }
            $cats[$ot] = $rows;
        }
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => '本体分类表读取失败：' . $e->getMessage()]);
    }
    json_out(['ok' => true, 'onts' => $onts, 'cats' => $cats]);
}

/* 🪟 DM-S3-R ①：表单自声明弹窗档位（供 assets/js/app-modal.js 的委托取用）
   - 来源：form_defs.publish_conf.open.size（设计器"弹窗档位"格写入）
   - 返回：{ok:true, size:'d800'}（缺省/非法 ⇒ 'd1280'）
   🔴 P0-6：纯查询 GET，零副作用
   🔴 P0-5：100% prepared statement */
if ($path === '/api/form-designer/open-size' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $code = trim((string) ($_GET['code'] ?? ''));
    $size = 'd1280';
    if ($code !== '') {
        try {
            $st = db()->prepare('SELECT publish_conf FROM form_defs WHERE code=?');
            $st->execute([$code]);
            $pc = json_decode((string) ($st->fetchColumn() ?: '{}'), true) ?: [];
            $sz = (string) ($pc['open']['size'] ?? '');
            if (in_array($sz, ['d1280', 'd800', 'd600', 'd400', 'd300'], true)) { $size = $sz; }
        } catch (Throwable $e) { /* fail-soft：回落 d1280 */ }
    }
    json_out(['ok' => true, 'size' => $size]);
}

if ($path === '/api/form-designer/save' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormControls.php';
    require_once __DIR__ . '/../core/FormVars.php';
    require_once __DIR__ . '/../core/FormLayout.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = trim((string) ($in['code'] ?? ''));
    $name = trim((string) ($in['name'] ?? ''));
    $layout = (array) ($in['layout'] ?? []);
    if ($code === '' || $name === '') { json_out(['ok' => false, 'error' => '代号/名称必填']); }

    /* ══════════════════════════════════════════════════════════════════════
     * 🛑 S1-G01 闸2 · 二稿（2026-09-13 · 应验无漏风险1 修正）
     * ----------------------------------------------------------------------
     * 🔴 一稿缺陷：直接把 validate() FAIL 接成 4xx 闸门。
     *    但 FormLayout::validate() 对【html 为空】一律 FAIL —— 而
     *    「本即空表单」（f-kb / f-org-fact）与「尚未转换的真 legacy」
     *    （cert-form 等在保存前 html 亦为空）**正当**地 html 为空
     *    ⇒ 一稿会把它们**永久锁死无法保存**。
     *
     * ✅ 正确判据（验无漏给定 + 本席加严）：
     *    - **不得**用 `html === ''` 或"单纯 validate() FAIL"判清空；
     *    - validate() FAIL **仅在其自身报错**
     *      【锚点/控件不一致、非法变量】时才拦（那些是**结构性真错**）；
     *    - 而「html 不能为空」这一条**必须降级为不拦** —— 交由下面的
     *      【原库有控件 且 提交后骤降】判据去区分"空表单"与"被清空"。
     * ══════════════════════════════════════════════════════════════════════ */
    $layout = FormLayout::normalize($layout);
    [$okV, $errsV] = FormLayout::validate($layout);
    if (!$okV) {
        /* 从 validate 的报错中剔除"空 html"类（那是"本即空"的合法态），
           只保留结构性真错（锚点缺控件 / 控件无锚点 / 非法变量）。 */
        $bsHardErrs = [];
        foreach ($errsV as $e) {
            if (strpos($e, 'html 不能为空') !== false) { continue; } // ← 交由存量比对判据处理
            $bsHardErrs[] = $e;
        }
        if ($bsHardErrs) {
            json_guard_fail('布局校验失败：' . implode('；', $bsHardErrs), $bsHardErrs);
        }
        $errsV = []; // 仅剩"空 html"，不在此处拦
    }
    $ex = db()->prepare('SELECT COUNT(*) FROM form_defs WHERE code=?');
    $ex->execute([$code]);
    $bsExists = (bool) $ex->fetchColumn();   // ⚠️ 只取一次（游标不可重复消费）
    /* 存量形态保护（读旧行，写入前比对） */
    $bsOldCtl = 0; $bsOldMaster = false; $bsOldHtml = ''; $bsOldRawJson = '';
    if ($bsExists) {
        try {
            $stOld = db()->prepare('SELECT layout FROM form_defs WHERE code=?');
            $stOld->execute([$code]);
            $oldRaw = (string) ($stOld->fetchColumn() ?: '[]');
            $bsOldRawJson = $oldRaw;   // 闸3 回滚用快照
            $oldL = json_decode($oldRaw, true) ?: [];
            $bsOldCtl = is_array($oldL['controls'] ?? null) ? count($oldL['controls']) : 0;
            $bsOldMaster = isset($oldL['master']);
            $bsOldHtml = (string) ($oldL['html'] ?? '');
        } catch (Throwable $e) {}
    }
    $bsNewCtl = is_array($layout['controls'] ?? null) ? count($layout['controls']) : 0;
    $bsNewHtml = (string) ($layout['html'] ?? '');
    $bsNewMaster = isset($layout['master']);
    /* ──────────────────────────────────────────────────────────────────────
     * 🔴 存量结构保护（G-01 真防线 · 2026-09-13 二稿）
     * 一稿只拦"完全空"（0 控件 + 无 html + 无 master）—— 实测【漏】：
     *   构造一个能通过 validate() 的最小 stub（有 html 骨架、0 控件、无 master）
     *   即可绕过，并把 B 形表单的 master 子树整棵写没（实测 23,416B → 202B）。
     * 二稿判据改为【结构要素丢失】而非"是否为空"：
     *   ① master 子树：旧有 ⇒ 新必须仍有（B 形唯一载体，丢了不可逆）
     *   ② 控件数骤降：旧 >0 ⇒ 新不得低于旧值的 50%（且不得归零）
     * 触发即 4xx 拒落库（不写库 ⇒ 无 rollback 必要性，最干净）。
     * ────────────────────────────────────────────────────────────────────── */
    $bsViolations = [];
    if ($bsOldMaster && !$bsNewMaster) {
        $bsViolations[] = 'master 子树将被丢弃（旧有 master / 新无）';
    }
    if ($bsOldCtl > 0 && $bsNewCtl === 0) {
        $bsViolations[] = '控件数将归零（旧 ' . $bsOldCtl . ' → 新 0）';
    } elseif ($bsOldCtl >= 4 && $bsNewCtl < $bsOldCtl * 0.5) {
        $bsViolations[] = '控件数将骤降（旧 ' . $bsOldCtl . ' → 新 ' . $bsNewCtl . '，降幅 ≥50%）';
    }
    if ($bsViolations) {
        json_guard_fail(
            '拒绝保存：本次提交会导致【结构丢失】—— ' . implode('；', $bsViolations)
            . '。库中该表单为 ' . ($bsOldMaster ? 'master 型（B 形，master.tabs 为其唯一载体）' : '既有结构')
            . '，且 form_defs 无版本表/无 snapshot 列，一旦落库不可恢复。'
            . '若确需此变更，请先人工备份并在任务单内明示。',
            $bsViolations
        );
    }
    $json = json_encode($layout, JSON_UNESCAPED_UNICODE);
    $flowId = max(0, (int) ($in['flow_id'] ?? 0));
    $printConfig = json_encode((array) ($in['print_config'] ?? []), JSON_UNESCAPED_UNICODE);
    /* 🛑 S1-G01：白名单补 'master' —— 否则保存 master 型表单会把 design_mode
       降级写为 'entry'（实测事故：一次 save 即把 f-raw-master 的 master 改 entry）。 */
    $designMode = in_array((string) ($in['design_mode'] ?? 'entry'), ['entry', 'overlay', 'doc', 'master'], true) ? (string) ($in['design_mode'] ?? 'entry') : 'entry';   /* 🔒 P5-3：补 ?? —— 改前缺键即 warning 泄漏进 JSON 响应 */
    /* ══════════════════════════════════════════════════════════════════════
     * 🪟 DM-S3-R ①：弹窗档位 ⇒ 合并写入 publish_conf.open.size（零 DDL）
     * 🧬 DM-S3-R ⑤：本体挂接 ⇒ 写入 form_defs.category_code / ont_type（既有两列，零 DDL）
     *   ⚠️ 口径：
     *     · 档位白名单与 assets/js/app-modal.js 的 SIZES 严格同源（5 档）
     *     · publish_conf 为【合并写】—— 保留既有 roles / fields 等键，
     *       只覆盖 open.size（防 S0 母本带来的 {"roles":[...]} 被冲掉）
     *     · 未传 open_size ⇒ 保持库中原值（缺省语义 = 不打扰既有 53 张表单）
     *     · 后端不在此处做 ont 白名单归一（白名单 8 处收敛已裁【另立】；
     *       本单只做"能配 + 能存"，禁把 7 项旧白名单缺陷复制进新路径 —— T6 §3.4 R1）
     * ══════════════════════════════════════════════════════════════════════ */
    $openSizeIn = (string) ($in['open_size'] ?? '');
    if ($openSizeIn !== '' && !in_array($openSizeIn, ['d1280', 'd800', 'd600', 'd400', 'd300'], true)) {
        $openSizeIn = 'd1280'; // fail-closed 回落主编辑档
    }
    $catCodeIn = trim((string) ($in['category_code'] ?? ''));
    $ontTypeIn = trim((string) ($in['ont_type'] ?? ''));
    /* 读既有 publish_conf（合并写基线） */
    $oldPcRaw = [];
    if ($bsExists) {
        try {
            $pcSt = db()->prepare('SELECT publish_conf FROM form_defs WHERE code=?');
            $pcSt->execute([$code]);
            $oldPcRaw = json_decode((string) ($pcSt->fetchColumn() ?: '{}'), true) ?: [];
        } catch (Throwable $e) { $oldPcRaw = []; }
    }
    if ($openSizeIn !== '') {
        $oldPcRaw['open'] = array_merge((array) ($oldPcRaw['open'] ?? []), ['size' => $openSizeIn]);
    }
    $pcMerged = json_encode($oldPcRaw, JSON_UNESCAPED_UNICODE);
    if ($bsExists) {
        db()->prepare('UPDATE form_defs SET name=?, layout=?, flow_id=?, print_config=?, design_mode=?, publish_conf=?, category_code=?, ont_type=?, updated_at=datetime("now","localtime") WHERE code=?')
            ->execute([$name, $json, $flowId, $printConfig, $designMode, $pcMerged, $catCodeIn, $ontTypeIn, $code]);
    } else {
        db()->prepare('INSERT INTO form_defs (code, name, entity, layout, flow_id, print_config, design_mode, publish_conf, category_code, ont_type, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,datetime("now","localtime"),datetime("now","localtime"))')
            ->execute([$code, $name, (string) ($in['entity'] ?? $code), $json, $flowId, $printConfig, $designMode, $pcMerged, $catCodeIn, $ontTypeIn, (string) ($me['username'] ?? '')]);
    }
    /* ═══════════════════════════════════════════════════════════════════════════
     * 🔴 DM-S6-Q2（填无漏 2026-09-13）· 引用关系写入（`meta_relation` · captain 裁定"并入 Q2"）
     * ---------------------------------------------------------------------------
     * 由来：Q2 的 `bind_form`（页内嵌页）会在【表单 A 的页面容器里嵌入表单 B】
     *   ⇒ ★ 这正是 captain 裁定"A（并入）"要写的那条关系：
     *     「**Q2 落 `bind_form` 时本就知道"谁引用谁" ⇒ 顺手写入，边际成本近零**」
     *   ⇒ 且 **不写入 ⇒ 触感通"防线二（被 M 处引用提示）"永远缺数据** ⇒ 长期挂起
     *
     * 🔴 语义（本席在 Q2 方案 §3.7 已定 · 五条）：
     *   · `relation_type` = **`embeds`**（不选 `subform_ref` ⇒ 防与既有 `sub_tables`（表内明细）混淆）
     *   · `strength`      = **被引用次数**（沿用现值语义；**防后人误读为"权重"**）
     *   · `source`        = **`auto`**（**须显式写** —— 列默认值是 `manual`，不符）
     *   · `domain`        = **`''`**（**不臆造**；现有 8 行全空 ⇒ 无既定词表）
     *   · 时机            = **save 时写**（设计期即应可见"被引用"）+ publish 兜底（见 publish 端点）
     *
     * 🔴🔴 两处须特别处理（本席实测发现的既有隐患）：
     *   ① **`meta_relation` 无 UNIQUE 约束**（只有 from/to 两个普通索引）
     *      ⇒ **不能直接 upsert** ⇒ **必须先查重**（否则每次 save 追加一行 ⇒ 膨胀）
     *      ⇒ ★ 且现有 8 行**已有重复对**（`app_mat→test_entity` 出现 2 次）⇒ 证明"无去重"是既有现象
     *   ② **已删除的引用须清理** ⇒ 否则留"幽灵引用" ⇒ 触感通的"被 M 处引用"**N 虚高**
     *      ⇒ 口径：**以本次归集结果为准做差集** ⇒ 本次不再引用的 `embeds` 行 ⇒ DELETE
     *
     * ⚠️ 幂等性：同一份 layout 反复 save ⇒ 结果一致（不新增、不残留）
     * ═══════════════════════════════════════════════════════════════════════════ */
    try {
        $toSet = [];
        foreach ((array) ($layout['controls'] ?? []) as $cld) {
            if ((string) ($cld['type'] ?? '') !== 'subpage') { continue; }
            $bf = trim((string) ($cld['bind_form'] ?? ''));
            // 自引用与空值不计（自己嵌自己不是关系；空 = 未绑表）
            if ($bf === '' || $bf === $code) { continue; }
            $toSet[$bf] = ($toSet[$bf] ?? 0) + 1;
        }
        // ① 现有该表单的 embeds 行（用于差集清理 + 去重）
        $stEx = db()->prepare("SELECT id, to_entity, strength FROM meta_relation WHERE from_entity=? AND relation_type='embeds'");
        $stEx->execute([$code]);
        $exist = [];
        foreach ($stEx->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $exist[(string) $r['to_entity']] = ['id' => (int) $r['id'], 'strength' => (float) $r['strength']];
        }
        // ② upsert（去重：命中则 UPDATE，未命中则 INSERT）
        $stUp = db()->prepare("UPDATE meta_relation SET strength=?, source='auto', note=? WHERE id=?");
        $stIn = db()->prepare("INSERT INTO meta_relation (from_entity, to_entity, relation_type, strength, source, domain, note) VALUES (?,?, 'embeds', ?, 'auto', '', ?)");
        foreach ($toSet as $to => $cnt) {
            if (isset($exist[$to])) {
                $stUp->execute([$cnt, 'save 自动登记（Q2 页内嵌页）', $exist[$to]['id']]);
            } else {
                $stIn->execute([$code, $to, $cnt, 'save 自动登记（Q2 页内嵌页）']);
            }
        }
        // ③ 清理"幽灵引用"（本次不再引用的 ⇒ 删）
        $stDel = db()->prepare('DELETE FROM meta_relation WHERE id=?');
        $ghost = 0;
        foreach ($exist as $to => $row) {
            if (!isset($toSet[$to])) { $stDel->execute([$row['id']]); $ghost++; }
        }
    } catch (Throwable $e) {
        /* 引用关系写入失败【不得阻断保存主链】（保存表单是主功能，引用关系是附属索引） */
        error_log('form_designer save: meta_relation write failed: ' . $e->getMessage());
    }
    /* 📦 创建实体：控件字段自动注册到 field_meta（Word 模式：设计完表格控件，实体+字段即建立，数据可存可查） */
    $entity = (string) ($in['entity'] ?? $code);
    if ($entity !== '') {
        $ftypeMap = ['text' => 'text', 'textarea' => 'text', 'password' => 'text', 'email' => 'text', 'tel' => 'text', 'url' => 'text', 'search' => 'text', 'icon_input' => 'text', 'autocomplete' => 'text', 'hidden_data' => 'text', 'label' => 'text', 'note' => 'text', 'mark' => 'text', 'link' => 'text', 'user_pick' => 'text', 'signature' => 'text',
            'number' => 'number', 'slider' => 'number', 'rating' => 'number',
            'date' => 'date', 'datetime' => 'date', 'time' => 'date', 'month' => 'date', 'week' => 'date',
            'select' => 'dict', 'select_multi' => 'dict', 'radio' => 'dict', 'bool' => 'dict', 'tree' => 'dict', 'cascade' => 'dict', 'segment' => 'dict', 'multi_select' => 'dict',
            'file' => 'file', 'image' => 'file', 'color' => 'text'];
        $now = date('Y-m-d H:i:s');
        $stCnt = db()->prepare('SELECT COUNT(*) FROM field_meta WHERE entity=? AND field=?');
        $stUp = db()->prepare('UPDATE field_meta SET label=?, ftype=?, updated_at=? WHERE entity=? AND field=?');
        $stIn = db()->prepare('INSERT INTO field_meta (entity, field, label, ftype, dict_key, required, sort, enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,?,1,?,?)');
        $sort = 10;
        foreach ((array) ($layout['controls'] ?? []) as $cld) {
            $fname = (string) ($cld['name'] ?? '');
            if ($fname === '' || isset($fname[64])) { continue; }
            $flabel = (string) ($cld['label'] ?? $fname);
            $ftype = $ftypeMap[(string) ($cld['type'] ?? '')] ?? 'text';
            $stCnt->execute([$entity, $fname]);
            if ($stCnt->fetchColumn()) {
                $stUp->execute([$flabel, $ftype, $now, $entity, $fname]);
            } else {
                $stIn->execute([$entity, $fname, $flabel, $ftype, (string) ($cld['dict_key'] ?? ''), (int) !empty($cld['required']), $sort, $now, $now]);
                $sort += 10;
            }
        }
    }
    /* ══════════════════════════════════════════════════════════════════════
     * 🛑 S1-G01 闸3：写入后【回读比对】，控件数骤降则告警/回滚
     *    口径：写库成功 ≠ 写对。回读落库值，与提交值及写前值三方比对。
     *    发生"骤降"（写前 >0 且写后 =0，或降幅 ≥50%）⇒ 回滚到写前 layout 快照。
     *    ⚠️ 回滚条件是【有快照】而非"旧行有 html" —— B 形旧行恰恰无 html，
     *       若按 html 判可回滚性，正是最该救的 B 形反而救不了（一稿缺陷）。
     * ══════════════════════════════════════════════════════════════════════ */
    $bsVerify = ['checked' => false, 'db_controls' => null, 'expected' => $bsNewCtl, 'rolled_back' => false];
    try {
        $stV = db()->prepare('SELECT layout FROM form_defs WHERE code=?');
        $stV->execute([$code]);
        $dbL = json_decode((string) ($stV->fetchColumn() ?: '[]'), true) ?: [];
        $bsDbCtl = is_array($dbL['controls'] ?? null) ? count($dbL['controls']) : 0;
        $bsDbMaster = isset($dbL['master']);
        $bsVerify['checked'] = true;
        $bsVerify['db_controls'] = $bsDbCtl;
        /* 骤降判据：控件归零 / 降幅 ≥50% / master 子树丢失 */
        $bsDrop = ($bsOldCtl > 0 && $bsDbCtl === 0)
            || ($bsOldCtl >= 4 && $bsDbCtl < $bsOldCtl * 0.5)
            || ($bsOldMaster && !$bsDbMaster);
        if ($bsDrop && $bsOldRawJson !== '') {
            /* 回滚到写前 layout 快照（仅 layout 列；形态保护已在闸2 前置拦截，
               此处为兜底 —— 防闸2 被绕过/未来新增写入路径漏接） */
            db()->prepare('UPDATE form_defs SET layout=? WHERE code=?')->execute([$bsOldRawJson, $code]);
            $bsVerify['rolled_back'] = true;
            $bsVerify['warning'] = '闸3 触发：写入后回读控件数由 ' . $bsOldCtl . ' 变为 ' . $bsDbCtl
                . ($bsOldMaster && !$bsDbMaster ? '、且 master 子树丢失' : '')
                . '，已自动回滚到写前布局，请人工核查。';
        } elseif ($bsDrop) {
            $bsVerify['warning'] = '闸3 告警：写入后回读控件数由 ' . $bsOldCtl . ' 变为 ' . $bsDbCtl
                . '（骤降），且无写前快照可回滚，请人工核查。';
        }
    } catch (Throwable $e) {
        $bsVerify['warning'] = '闸3 回读比对未能完成：' . $e->getMessage();
    }
    json_out([
        'ok' => true, 'code' => $code,
        'controls' => count($layout['controls']),
        'anchors' => count(FormLayout::anchors($layout['html'])),
        'verify' => $bsVerify,
    ]);
}

/* 🚀 发布转正：固化为业务实体（entity_meta + field_meta 完整字段 + 子表实体 + 字典关联） */
if ($path === '/api/form-designer/publish' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormControls.php';
    require_once __DIR__ . '/../core/FormLayout.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = trim((string) ($in['code'] ?? ''));
    $name = trim((string) ($in['name'] ?? ''));
    $entity = trim((string) ($in['entity'] ?? $code));
    $layout = FormLayout::normalize((array) ($in['layout'] ?? []));
    if ($code === '' || $name === '' || $entity === '') { json_out(['ok' => false, 'error' => '代号/名称/实体必填']); }
    $now = date('Y-m-d H:i:s');
    $uname = (string) ($me['username'] ?? '');
    /* 1) 表单标记已发布
       🪟 DM-S3-R ① + 🧬 ⑤：发布时【同时固化】弹窗档位与本体挂接（与 save 同一份事实）
       —— 与 save 侧同口径：档位合并写 publish_conf.open.size；两列写入既有列（零 DDL）。 */
    $pubOpenSize = (string) ($in['open_size'] ?? '');
    if ($pubOpenSize !== '' && !in_array($pubOpenSize, ['d1280', 'd800', 'd600', 'd400', 'd300'], true)) {
        $pubOpenSize = 'd1280';
    }
    $pubCat = trim((string) ($in['category_code'] ?? ''));
    $pubOnt = trim((string) ($in['ont_type'] ?? ''));
    $pubPc = [];
    try {
        $pcSt2 = db()->prepare('SELECT publish_conf FROM form_defs WHERE code=?');
        $pcSt2->execute([$code]);
        $pubPc = json_decode((string) ($pcSt2->fetchColumn() ?: '{}'), true) ?: [];
    } catch (Throwable $e) { $pubPc = []; }
    if ($pubOpenSize !== '') {
        $pubPc['open'] = array_merge((array) ($pubPc['open'] ?? []), ['size' => $pubOpenSize]);
    }
    db()->prepare('UPDATE form_defs SET published=1, publish_conf=?, category_code=?, ont_type=?, updated_at=? WHERE code=?')
        ->execute([json_encode($pubPc, JSON_UNESCAPED_UNICODE), $pubCat, $pubOnt, $now, $code]);
    /* 2) 实体注册（entity_meta：实体名/用途描述/子表清单） */
    $subs = [];
    foreach ((array) ($layout['controls'] ?? []) as $cld) {
        if (($cld['type'] ?? '') === 'subtable' && !empty($cld['table'])) { $subs[] = (string) $cld['table']; }
    }
    $subJson = json_encode(array_values(array_unique($subs)), JSON_UNESCAPED_UNICODE);
    $stE = db()->prepare('SELECT id FROM entity_meta WHERE entity=?');
    $stE->execute([$entity]);
    if ($stE->fetchColumn()) {
        db()->prepare('UPDATE entity_meta SET name=?, desc_text=?, sub_tables=?, updated_at=? WHERE entity=?')
            ->execute([$name, (string) ($in['desc'] ?? ''), $subJson, $now, $entity]);
    } else {
        db()->prepare('INSERT INTO entity_meta (entity, name, desc_text, sub_tables, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)')
            ->execute([$entity, $name, (string) ($in['desc'] ?? ''), $subJson, $uname, $now, $now]);
    }
    /* 3) 字段固化（field_meta 完整：描述/长度/唯一/编码/字典） */
    $ftypeMap = ['text' => 'text', 'textarea' => 'text', 'password' => 'text', 'email' => 'text', 'tel' => 'text', 'url' => 'text', 'search' => 'text', 'icon_input' => 'text', 'autocomplete' => 'text', 'hidden_data' => 'text', 'label' => 'text', 'note' => 'text', 'mark' => 'text', 'link' => 'text', 'user_pick' => 'text', 'signature' => 'text', 'color' => 'text',
            'number' => 'number', 'slider' => 'number', 'rating' => 'number',
            'date' => 'date', 'datetime' => 'date', 'time' => 'date', 'month' => 'date', 'week' => 'date',
            'select' => 'dict', 'select_multi' => 'dict', 'radio' => 'dict', 'bool' => 'dict', 'tree' => 'dict', 'cascade' => 'dict', 'segment' => 'dict', 'multi_select' => 'dict',
            'file' => 'file', 'image' => 'file'];
    $stC = db()->prepare('SELECT COUNT(*) FROM field_meta WHERE entity=? AND field=?');
    $stUp = db()->prepare('UPDATE field_meta SET label=?, ftype=?, dict_key=?, fd_desc=?, f_len=?, is_unique=?, is_code=?, updated_at=? WHERE entity=? AND field=?');
    $stIn = db()->prepare('INSERT INTO field_meta (entity, field, label, ftype, dict_key, fd_desc, f_len, is_unique, is_code, required, sort, enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,1,?,?)');
    $sort = 10; $count = 0;
    foreach ((array) ($layout['controls'] ?? []) as $cld) {
        $fname = (string) ($cld['name'] ?? '');
        if ($fname === '' || isset($fname[64])) { continue; }
        $flabel = (string) ($cld['label'] ?? $fname);
        $ftype = $ftypeMap[(string) ($cld['type'] ?? '')] ?? 'text';
        $dict = (string) ($cld['dict_key'] ?? '');
        $desc = (string) ($cld['fd_desc'] ?? '');
        $len = max(0, (int) ($cld['f_len'] ?? 0));
        $uniq = !empty($cld['is_unique']) ? 1 : 0;
        $iscode = !empty($cld['is_code']) ? 1 : 0;
        $stC->execute([$entity, $fname]);
        if ($stC->fetchColumn()) {
            $stUp->execute([$flabel, $ftype, $dict, $desc, $len, $uniq, $iscode, $now, $entity, $fname]);
        } else {
            $stIn->execute([$entity, $fname, $flabel, $ftype, $dict, $desc, $len, $uniq, $iscode, (int) !empty($cld['required']), $sort, $now, $now]);
            $sort += 10;
        }
        $count++;
    }
    /* 4) 子表实体注册（entity_dtN 独立实体） */
    foreach ($subs as $stn) {
        $stS = db()->prepare('SELECT id FROM entity_meta WHERE entity=?');
        $stS->execute([$stn]);
        if (!$stS->fetchColumn()) {
            db()->prepare('INSERT INTO entity_meta (entity, name, desc_text, sub_tables, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)')
                ->execute([$stn, $name . '·明细', '', '[]', $uname, $now, $now]);
        }
    }
    json_out(['ok' => true, 'code' => $code, 'entity' => $entity, 'fields' => $count, 'subs' => count($subs),
        /* 🪟 DM-S3-R ①：回显落库后的档位（供前端确证） */
        'open_size' => $pubOpenSize !== '' ? $pubOpenSize : 'd1280']);
}

/* ══════════════════════════════════════════════════════════════════════════════════════════
   🤖 ② AI 生成脚本（颜如栅 2026-09-15 · 承老路「② AI 生成脚本」）
   ------------------------------------------------------------------------------------------
   ★ 端点：`POST /api/form-designer/ai-script`
     入参：`{ code, layout, requirement }`（layout 传当前编辑态 ⇒ **含未保存改动** ⇒ 上下文更准）
     出参：`{ ok:true, script:"..." }` 或 `{ ok:false, error:"..." }`
   ★ 边界（**守核心范式**）：
     · **AI 只出草案** —— 本端点**只返回字符串**，**绝不写库**；是否采用由用户在设计器点"保存脚本"决定
     · **不改 layout**、**不碰任何业务表** ⇒ GET 无副作用同理适用（此处为 POST，但同样"计算型"无副作用）
   ★ 复用既有网关（见 `core/FormScriptAiService.php` ⇒ 与 FormAssistantService 同源配置）
   ══════════════════════════════════════════════════════════════════════════════════════════ */
if ($path === '/api/form-designer/ai-script' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) { $body = $_POST; }
    $code = trim((string) ($body['code'] ?? ''));
    $requirement = (string) ($body['requirement'] ?? '');
    $layout = $body['layout'] ?? null;
    if (!is_array($layout)) { $layout = []; }
    /* 表单头信息（取不到也不阻断 ⇒ 只影响上下文丰富度） */
    $formInfo = ['code' => $code, 'name' => '', 'entity' => ''];
    if ($code !== '') {
        try {
            $st = db()->prepare('SELECT code, name, entity FROM form_defs WHERE code=?');
            $st->execute([$code]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r) { $formInfo = ['code' => (string) $r['code'], 'name' => (string) $r['name'], 'entity' => (string) $r['entity']]; }
        } catch (Throwable $e) { /* 降级：用传入的 code */ }
    }
    require_once __DIR__ . '/../core/FormScriptAiService.php';
    $engineKey = 'ceyuan';
    /* 🆕 D 步：接收【当前真产物 HTML】⇒ 喂给 AI（老路：「AI 直接根据当前的 html 生成 js 脚本」）*/
    $curHtml = (string) ($body['current_html'] ?? '');
    $res = FormScriptAiService::generate($engineKey, $layout, $formInfo, $requirement, $curHtml);
    if (empty($res['ok'])) {
        json_out(['ok' => false, 'error' => (string) ($res['error'] ?? '生成失败')]);
    }
    json_out(['ok' => true, 'script' => (string) $res['script'],
        /* 🆕 D 步：**选择器自检**结果（防 AI 引用不存在的 id/字段）*/
        'check' => $res['check'] ?? null,
        /* 🛡 明确标注"草案"（守 AI 只出草案范式 ⇒ 前端也要给用户"确认才采用"的界面） */
        'draft' => true]);
}

/* ══════════════════════════════════════════════════════════════════════════════════════════
   📥 A · 「源码框出真产物」（颜如栅 2026-09-15 · 老路令 · 承「顺序 A → C → D」）
   ------------------------------------------------------------------------------------------
   ★★ **老路意图（逐字）**：「**AI 直接根据字段，把控件元素也加到 html 代码中，真正的所见即所得。**
      设计器本质上是给**想使用低代码的人**使用的，不懂 html，又喜欢自己设计 form。
      设计好 form 后 **在源码直接显示真正的设计后源码**，AI 一美化就 ok。**这是我想要的自由**」
   ★★ **做法（本端点）**：**复用运行期同源的渲染器** ——
        `FormLayout::renderTree($layout, fn => FormControls::render(type, props, cid))`
      ⇒ 产出**与 `form.php` 运行期一致的 HTML**（真 class / 真 `data-*` / 真 `<table class="subtable">`）
      ⇒ **不是**数据树骨架（旧实现只给 `<div data-cid>` 空壳 ⇒ 信息量太低，AI 无法有的放矢）。
   ★★ **入参**：`POST { code, layout }`（传当前编辑态 ⇒ 未保存的改动也能看到真产物）
   ★★ **出参**：`{ ok, html }` —— **纯字符串，不写库**（守「AI/工具只出草案」范式）
   ★★ **画布不动**（零回归）：本端点**只服务源码框**；画布仍用设计器自己的 `renderCtl` 精简版。
   ══════════════════════════════════════════════════════════════════════════════════════════ */
if ($path === '/api/form-designer/render-preview' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormControls.php';
    require_once __DIR__ . '/../core/FormLayout.php';

    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) { $body = $_POST; }
    $code = trim((string) ($body['code'] ?? ''));
    $layout = $body['layout'] ?? null;

    /* layout 未传 ⇒ 从库里读（**只读**，GET 无副作用同理） */
    if (!is_array($layout)) {
        if ($code === '') { json_out(['ok' => false, 'error' => '需要 code 或 layout']); }
        $st = db()->prepare('SELECT layout FROM form_defs WHERE code=?');
        $st->execute([$code]);
        $layout = json_decode((string) $st->fetchColumn(), true) ?: [];
    }
    if (!is_array($layout) || !$layout) { json_out(['ok' => false, 'error' => 'layout 为空']); }

    /* 归一化（与运行期同一入口 ⇒ 产物一致） */
    $lay = FormLayout::isV2($layout) ? FormLayout::normalize($layout) : $layout;

    /* ★ 核心：用**运行期同源渲染器**产出真 HTML
       ⚠️🔴 **签名陷阱（颜如栅 2026-09-15 · L3 实测抓出）**：
         `FormControls::render($type, $p, $value)` —— **第 3 参是【值】不是【cid】**。
         我首版误传 cid ⇒ 产物出现 `value="f_vdate"`（**值被污染成控件 id**）。
         ⇒ **第 3 参一律传空串**（源码预览是"空白表单"形态；真实值属运行期数据，不属设计期产物）。 */
    $render = function ($cid, $c) {
        return FormControls::render((string) ($c['type'] ?? 'text'), (array) $c, '');
    };
    try {
        if ((int) ($lay['tree'] ?? 0) === 1 || isset($lay['controls'])) {
            $html = FormLayout::renderTree($lay, $render);
        } else {
            /* 旧格式（v1 分区数组）：先转 v2 再渲染 */
            $v2 = FormLayout::fromLegacy((array) $lay, []);
            $html = FormLayout::renderTree($v2, $render);
        }
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => '渲染失败：' . $e->getMessage()]);
    }

    /* 🎨 **格式化**（老路报「看起来全挤一起了」⇒ 运行期产物是单行 ⇒ 源码框无法阅读/编辑）
       ★ 默认格式化（`pretty=1`）；传 `pretty=0` 可拿原始单行（调试用）
       ★ 语义零改动（只加换行/缩进，`pre/textarea/script/style` 内容原样） */
    $pretty = true;
    if (isset($body['pretty'])) { $pretty = (bool) $body['pretty']; }
    $rawLen = strlen((string) $html);
    if ($pretty) { $html = FormLayout::prettyHtml((string) $html); }

    json_out(['ok' => true, 'html' => (string) $html,
        'len' => strlen((string) $html),
        'raw_len' => $rawLen,
        /* 🛡 标注产品性质：这是**运行期同源产物**（供 AI 分析/编辑）*/
        'source' => 'runtime-renderer',
        'pretty' => $pretty,
        'draft' => true]);
}

/* ══════════════════════════════════════════════════════════════════════════════════════════
   🎨 C · AI 美化/生成 HTML（颜如栅 2026-09-15 · 老路令「顺序 A → C → D」）
   ------------------------------------------------------------------------------------------
   ★★ 入参：`{ code, layout, requirement, current_html }`
        · `current_html` = **A 步产出的真产物**（源码框当前内容）⇒ AI 在此基础上美化
   ★★ 出参：`{ ok, html, check }`
        · `check` = **三键保全自检**（`data-cid` 缺失/新增）⇒ 前端据此**显式告警**
   ★★ 边界（守「AI 只出草案」）：**只返回字符串、不写库**；是否采用由用户点「应用」决定。
   ══════════════════════════════════════════════════════════════════════════════════════════ */
if ($path === '/api/form-designer/ai-html' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) { $body = $_POST; }
    $code = trim((string) ($body['code'] ?? ''));
    $requirement = (string) ($body['requirement'] ?? '');
    $curHtml = (string) ($body['current_html'] ?? '');
    $layout = $body['layout'] ?? null;
    if (!is_array($layout)) { $layout = []; }

    $formInfo = ['code' => $code, 'name' => '', 'entity' => ''];
    if ($code !== '') {
        try {
            $st = db()->prepare('SELECT code, name, entity FROM form_defs WHERE code=?');
            $st->execute([$code]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r) { $formInfo = ['code' => (string) $r['code'], 'name' => (string) $r['name'], 'entity' => (string) $r['entity']]; }
        } catch (Throwable $e) { /* 降级：用传入的 code */ }
    }
    require_once __DIR__ . '/../core/FormScriptAiService.php';
    $res = FormScriptAiService::generateHtml('ceyuan', $layout, $formInfo, $requirement, $curHtml);
    if (empty($res['ok'])) {
        json_out(['ok' => false, 'error' => (string) ($res['error'] ?? '生成失败')]);
    }
    json_out(['ok' => true, 'html' => (string) $res['html'],
        'check' => $res['check'] ?? null,
        /* 🛡 明确标注"草案"（守 AI 只出草案范式）*/
        'draft' => true]);
}

/* ══════════════════════════════════════════════════════════════════════════════════════════
   ⤢ 格式化（颜如栅 2026-09-15 · 老路报「看起来全挤一起了」）
   ------------------------------------------------------------------------------------------
   ★ 用途：把**任意 HTML**（用户手写的、粘贴的、AI 产出的）**只做缩进美化** ——
     **不重渲染、不改属性、不改结构**（与 A 端点的区别：A 会**重新渲染**，会丢掉用户手改）。
   ★ 入参：`{ html }`；出参：`{ ok, html, lines }`
   ★ 语义零改动保证：`FormLayout::prettyHtml` 只加换行/缩进，且 `pre/textarea/script/style` 内容原样。
   ══════════════════════════════════════════════════════════════════════════════════════════ */
if ($path === '/api/form-designer/format-html' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/FormLayout.php';
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) { $body = $_POST; }
    $html = (string) ($body['html'] ?? '');
    if (trim($html) === '') { json_out(['ok' => false, 'error' => 'html 为空']); }
    $pretty = FormLayout::prettyHtml($html);
    json_out(['ok' => true, 'html' => $pretty, 'lines' => substr_count($pretty, "\n") + 1,
        'same_semantics' => (preg_replace('/\s+/', '', $pretty) === preg_replace('/\s+/', '', $html))]);
}

/* ══════════════════════════════════════════════════════════════════════════════════════════
   🔗 D0 · 智能绑定字段（颜如栅 2026-09-15 · 老路令「AI 根据 html 源码和实体字段把字段数据写到对应位置」）
   ------------------------------------------------------------------------------------------
   ★★ 场景：用户**手写/粘贴 HTML 排版** + **选了实体** ⇒ AI **按语义把字段绑到对应位置**
        （**乙案**：AI 只加 `data-bind="字段名"`，**平台注入真控件** ⇒ 样式/校验/事件全继承）
   ★★ 入参：`{ code, layout, current_html }`；**字段清单从实体建模读**（`form_defs.entity → entity_def`）
   ★★ 出参：`{ ok, html, coverage }`  —— `coverage` = **"已绑定 N / 共 M" + 未绑定清单**（**不假装全绑上**）
   ★★ 边界：**只返回字符串、不写库**（草案制）
   ══════════════════════════════════════════════════════════════════════════════════════════ */
if ($path === '/api/form-designer/ai-bind-fields' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    require_once __DIR__ . '/../core/EntityDefService.php';
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) { $body = $_POST; }
    $code = trim((string) ($body['code'] ?? ''));
    $curHtml = (string) ($body['current_html'] ?? '');
    $layout = $body['layout'] ?? null;
    if (!is_array($layout)) { $layout = []; }

    /* ① 取表单 + 其实体 */
    $entKey = '';
    $formInfo = ['code' => $code, 'name' => '', 'entity' => ''];
    if ($code !== '') {
        $st = db()->prepare('SELECT code, name, entity FROM form_defs WHERE code=?');
        $st->execute([$code]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) {
            $entKey = (string) $r['entity'];
            $formInfo = ['code' => (string) $r['code'], 'name' => (string) $r['name'], 'entity' => $entKey];
        }
    }
    if ($entKey === '') { json_out(['ok' => false, 'error' => '该表单未关联实体 —— 请先在设计器里选实体']); }

    /* ② 🔴 **字段清单从【实体建模】读**（老路：「实体建模完了，在设计器中关联引用，用 AI 直接生成」）*/
    $fields = [];
    try {
        $ems = new EntityDefService();
        $st2 = db()->prepare('SELECT * FROM entity_def WHERE ent_key=? LIMIT 1');
        $st2->execute([$entKey]);
        $ent = $st2->fetch(PDO::FETCH_ASSOC);
        if ($ent) {
            /* 主表字段 */
            foreach ($ems->fields($ent) as $f) {
                $fields[] = ['name' => $f['name'], 'label' => $f['label'], 'type' => $f['type'],
                    'required' => $f['required'], 'sub' => false];
            }
            /* 子表字段（**子表也存在 ⇒ 一并给 AI**）*/
            foreach ($ems->subTablesOf($ent) as $sub) {
                foreach ((array) ($sub['cols_list'] ?? []) as $col) {
                    $cn = (string) ($col['field'] ?? '');
                    if ($cn === '') { continue; }
                    $fields[] = ['name' => $cn, 'label' => (string) ($col['label'] ?? $cn),
                        'type' => (string) ($col['ftype'] ?? 'text'),
                        'required' => (int) ($col['required'] ?? 0), 'sub' => true];
                }
            }
        }
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => '读取实体字段失败：' . $e->getMessage()]);
    }
    if (!$fields) {
        json_out(['ok' => false, 'error' => '实体「' . $entKey . '」暂无字段 —— 请先在【表单实体建模】中定义字段']);
    }

    require_once __DIR__ . '/../core/FormScriptAiService.php';
    $res = FormScriptAiService::bindFields('ceyuan', $layout, $formInfo, $curHtml, $fields);
    if (empty($res['ok'])) { json_out(['ok' => false, 'error' => (string) ($res['error'] ?? '绑定失败')]); }
    json_out(['ok' => true, 'html' => (string) $res['html'],
        'coverage' => $res['coverage'] ?? null,
        'entity' => $entKey, 'field_count' => count($fields),
        'draft' => true]);
}
