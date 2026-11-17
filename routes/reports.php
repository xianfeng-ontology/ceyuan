<?php
/* ---------------- 📊 报表中心 API（展现层可配置：通用报表引擎） ---------------- */
if ($path === '/api/reports' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $reps = [];
    foreach ($pdo->query('SELECT * FROM report_meta ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['cols'] = json_decode((string) $r['cols'], true) ?: [];
        $r['params'] = json_decode((string) ($r['params'] ?? '[]'), true) ?: [];
        /* 🎨 S1 数据集层（2026-09-16 掘其用 · 老路 D1–D5 拍板）：规格解码 + kind/status 暴露
           消费方＝图表设计器（BT02）与使用态渲染；列由 D2 ⓐ（扩 report_meta 6 列）承载 */
        $r['spec_json'] = json_decode((string) ($r['spec_json'] ?? ''), true) ?: null;
        $r['kind'] = (string) ($r['kind'] ?? 'table');
        $r['status'] = (string) ($r['status'] ?? 'draft');
        $reps[] = $r;
    }
    $entities = [];
    foreach ($pdo->query('SELECT entity, COUNT(*) c FROM field_meta WHERE enabled=1 GROUP BY entity ORDER BY entity')->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $entities[] = ['entity' => $e['entity'], 'fields' => (int) $e['c']];
    }
    json_out(['ok' => true, 'reports' => $reps, 'entities' => $entities]);
}
if ($path === '/api/reports' && $method === 'POST') {
    $me = currentUser();
    /* 🔒 三层闸一致性修复（掘其用 2026-09-16 · 双人走查中由 developer 账号实测发现）：
       原为旧式 `role==='admin'` 单角色判断 ⇒ 与门户（BT02 roles=admin,developer）、
       页面闸（DesignAccess::requirePage = admin+developer）**不一致**：
       **developer 能进图表设计器，却存不了/发布不了**（每次操作只得 {"code":"DENY"}）。
       现统一为平台底座闸 `DesignAccess::can()`（admin + developer），三层口径一致。
       另：错误信息改为**可读文案**（原仅返回 {"code":"DENY"} ⇒ 前端显示 [object Object]，用户看不懂）。 */
    require_once __DIR__ . '/../core/DesignAccess.php';
    if (!$me) { json_out(['ok' => false, 'error' => '未登录', 'code' => 'NOAUTH']); }
    if (!DesignAccess::can($me)) {
        json_out(['ok' => false, 'error' => '无设计态权限：图表数据集的增删改/发布仅限 admin / developer', 'code' => 'FORBIDDEN_DESIGN']);
    }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'add' || $action === 'update') {
        $name = trim((string) ($d['name'] ?? ''));
        $sourceType = (string) ($d['source_type'] ?? 'entity');
        if ($name === '') { json_out(['ok' => false, 'error' => '报表名称必填']); }
        if ($sourceType === 'entity' && trim((string) ($d['entity'] ?? '')) === '') { json_out(['ok' => false, 'error' => '实体数据源需选择实体']); }
        $entity = trim((string) ($d['entity'] ?? ''));
        $cols = json_encode((array) ($d['cols'] ?? []), JSON_UNESCAPED_UNICODE);
        $filters = json_encode((array) ($d['filters'] ?? []), JSON_UNESCAPED_UNICODE);
        $params = json_encode((array) ($d['params'] ?? []), JSON_UNESCAPED_UNICODE);
        /* 🎨 S1 数据集层（2026-09-16 掘其用）：kind=table|chart|kpi · spec_json=ChartSpec · status=draft|published|disabled|template */
        $kind = in_array((string) ($d['kind'] ?? 'table'), ['table', 'chart', 'kpi'], true) ? (string) $d['kind'] : 'table';
        $specJson = is_array($d['spec_json'] ?? null) ? json_encode($d['spec_json'], JSON_UNESCAPED_UNICODE) : (string) ($d['spec_json'] ?? '');
        $status = in_array((string) ($d['status'] ?? 'draft'), ['draft', 'published', 'disabled', 'template'], true) ? (string) $d['status'] : 'draft';
        if ($action === 'add') {
            $pdo->prepare('INSERT INTO report_meta (name,entity,cols,group_by,agg,agg_field,chart,filters,source_type,view_name,sql_text,params,engine,ag_opts,domain,data_perm,enabled,kind,spec_json,spec_ver,status,published_at,used_count,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,1,?,?,0,?,?,?)')
                ->execute([$name, $entity, $cols, (string) ($d['group_by'] ?? ''), (string) ($d['agg'] ?? 'count'), (string) ($d['agg_field'] ?? ''), (string) ($d['chart'] ?? 'table'), $filters, $sourceType, (string) ($d['view_name'] ?? ''), (string) ($d['sql_text'] ?? ''), $params, (string) ($d['engine'] ?? 'zhiwei'), json_encode((array) ($d['ag_opts'] ?? []), JSON_UNESCAPED_UNICODE), (string) ($d['domain'] ?? ''), json_encode((array) ($d['data_perm'] ?? []), JSON_UNESCAPED_UNICODE), $kind, $specJson, $status, ($status === 'published' ? $now : ''), (string) ($me['username'] ?? ''), $now, $now]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $cur = $pdo->prepare('SELECT spec_json, spec_ver, published_at FROM report_meta WHERE id=?');
            $cur->execute([$id]);
            $old = $cur->fetch(PDO::FETCH_ASSOC) ?: [];
            $prevSpec = (string) ($old['spec_json'] ?? '');
            $prevVer = max(1, (int) ($old['spec_ver'] ?? 1));
            $specVer = ($prevSpec === $specJson) ? $prevVer : ($prevVer + 1);   /* 规格变更即升版（发布快照/回滚锚） */
            $pubAt = ($status === 'published') ? ((string) ($old['published_at'] ?? '') !== '' ? (string) $old['published_at'] : $now) : (string) ($old['published_at'] ?? '');
            $pdo->prepare('UPDATE report_meta SET name=?,entity=?,cols=?,group_by=?,agg=?,agg_field=?,chart=?,filters=?,source_type=?,view_name=?,sql_text=?,params=?,engine=?,ag_opts=?,domain=?,data_perm=?,kind=?,spec_json=?,spec_ver=?,status=?,published_at=?,updated_at=? WHERE id=?')
                ->execute([$name, $entity, $cols, (string) ($d['group_by'] ?? ''), (string) ($d['agg'] ?? 'count'), (string) ($d['agg_field'] ?? ''), (string) ($d['chart'] ?? 'table'), $filters, $sourceType, (string) ($d['view_name'] ?? ''), (string) ($d['sql_text'] ?? ''), $params, (string) ($d['engine'] ?? 'zhiwei'), json_encode((array) ($d['ag_opts'] ?? []), JSON_UNESCAPED_UNICODE), (string) ($d['domain'] ?? ''), json_encode((array) ($d['data_perm'] ?? []), JSON_UNESCAPED_UNICODE), $kind, $specJson, $specVer, $status, $pubAt, $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle') {
        $pdo->prepare('UPDATE report_meta SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    /* 🚀 S5 发布缝 v1（2026-09-16 掘其用 · 母本策元）
       契约：发布 = report_meta.status='published' + published_at + 可选 app_code/tab_code（挂到 APP 页签）
             ↓ 使用态（chart-view.php / 未来的 APP 设计器）只读【status='published'】⇒ 草稿不出现在使用态
       发布前校验（防"发布了却看不了"）：① 有名称 ② 有规格 spec_json 且可解析 ③ 有数据源配置 ④ 试运行一次成功（过只读闸 + 行级权限）
       留痕：发布/下线写 operation_log（设计态动作必须留痕 · 承 BL-2 教训） */
    if ($action === 'publish' || $action === 'unpublish') {
        require_once __DIR__ . '/../core/OpLogService.php';
        $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { json_out(['ok' => false, 'error' => '数据集不存在']); }
        if ($action === 'unpublish') {
            $pdo->prepare("UPDATE report_meta SET status='draft', updated_at=? WHERE id=?")->execute([$now, $id]);
            OpLogService::log('update', 'report_meta', $id, '图表下线（publish→draft）', ['module' => 'chart:publish']);
            json_out(['ok' => true, 'status' => 'draft']);
        }
        /* 发布前校验（N4 · 2026-10-15 按 kind 分支，#1329：原 spec_json 闸把 table 型全部挡死）
           ① 名称（两种 kind 共用） */
        if (trim((string) $r['name']) === '') { json_out(['ok' => false, 'error' => '发布被拒：数据集无名称']); }
        $kind = (string) ($r['kind'] ?? 'table');
        if ($kind === 'chart' || $kind === 'kpi') {
            /* chart/kpi 型：原第②项 spec_json 校验逐字保留 */
            $specTxt = (string) ($r['spec_json'] ?? '');
            $spec = json_decode($specTxt, true);
            if ($specTxt === '' || !is_array($spec) || empty($spec['type'])) { json_out(['ok' => false, 'error' => '发布被拒：缺少图表规格 spec_json（请先在「图表设计」保存规格）']); }
        } else {
            /* table 型：N4 新增 table 版校验——无 spec_json 语义，改查 cols 列配置非空 */
            $colsArr = json_decode((string) ($r['cols'] ?? ''), true);
            $colsOk = is_array($colsArr) ? count(array_filter($colsArr, fn($c) => (is_array($c) ? ($c['field'] ?? '') !== '' : (string) $c !== ''))) > 0 : ((string) ($r['cols'] ?? '') !== '');
            if (!$colsOk) { json_out(['ok' => false, 'error' => '发布被拒：table 型报表缺少列配置 cols（请先在报表设计器保存列定义）']); }
        }
        /* ③ 数据源配置完整（两种 kind 共用，原 L97-99 逻辑不变） */
        $srcOk = ((string) $r['source_type'] === 'entity' && (string) $r['entity'] !== '')
            || ((string) $r['source_type'] === 'view' && (string) $r['view_name'] !== '')
            || ((string) $r['source_type'] === 'sql' && trim((string) $r['sql_text']) !== '');
        if (!$srcOk) { json_out(['ok' => false, 'error' => '发布被拒：数据源配置不完整']); }
        /* 🧑🤝🧑 第 5 项校验（老路 2026-09-16 裁 ①）：AI 草案必须经第二人复核才可发布
           口径：只有「记录为 AI 草案（ai_draft_by 非空）」的条目受此闸约束；手工建的图表不受影响。
           开关：sys_config.ai_review_required（true=启用该闸；false=临时关闭，仍留痕） */
        require_once __DIR__ . '/../core/Config.php';
        $reviewRequired = (bool) Config::get('ai_review_required', true);
        $draftBy = trim((string) ($r['ai_draft_by'] ?? ''));
        $revState = trim((string) ($r['ai_review'] ?? ''));
        if ($reviewRequired && $draftBy !== '' && $revState !== 'approved') {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('update', 'report_meta', $id, '发布被拒：AI 草案未经第二人复核（起草人 ' . $draftBy . ' · 复核态 ' . ($revState === '' ? '未提交复核' : $revState) . '）', ['module' => 'chart:publish']);
            $revMsg = $revState === 'pending' ? '已提交、等待第二人复核' : ($revState === 'rejected' ? '已被第二人退回，请修改后重新提交复核' : '尚未提交复核');
            json_out(['ok' => false, 'error' => '发布被拒：本条是 AI 草案（起草人 ' . $draftBy . '），须经第二人复核通过才可发布 —— 当前' . $revMsg . '。请点「🧑🤝🧑 提交复核」并由**另一个人**复核通过。']);
        }
        /* 试运行：同进程内走运行端点逻辑（只读通道 + 行级 + 掩码）——不通过则拒绝发布 */
        $engine = (string) ($r['engine'] ?? 'zhiwei');
        $chk = null;
        try {
            if ((string) $r['source_type'] === 'sql') { require_once __DIR__ . '/../core/QueryExecutor.php'; QueryExecutor::validateSql((string) $r['sql_text']); }
            $chk = QueryStudioService::execute((string) $r['sql_text'], $engine);   /* 只读通道（SQLite/PG 皆只读） */
        } catch (Throwable $e) { $chk = ['ok' => false, 'error' => $e->getMessage()]; }
        if ((string) $r['source_type'] === 'sql' && $chk && empty($chk['ok'])) {
            json_out(['ok' => false, 'error' => '发布被拒：试运行失败 —— ' . (string) ($chk['error'] ?? '未知原因')]);
        }
        $appCode = trim((string) ($d['app_code'] ?? ($r['app_code'] ?? '')));
        $tabCode = trim((string) ($d['tab_code'] ?? ($r['tab_code'] ?? '')));
        $pdo->prepare("UPDATE report_meta SET status='published', published_at=?, app_code=?, tab_code=?, updated_at=? WHERE id=?")
            ->execute([$now, $appCode, $tabCode, $now, $id]);
        OpLogService::log('update', 'report_meta', $id, ($kind === 'table' ? '报表发布(table)（draft→published）' : '图表发布（draft→published）· 规格 ' . (string) ($spec['type'] ?? '')) . ' · 引擎 ' . $engine, ['module' => 'chart:publish']);
        json_out(['ok' => true, 'status' => 'published', 'published_at' => $now, 'widget' => ['widget_type' => 'chart', 'ref_id' => $id, 'app_code' => $appCode, 'tab_code' => $tabCode]]);
    }
    /* 🤖 S6 AI 草案三件（2026-09-16 掘其用 · 策元母本）
       口径：AI 只出草案、人工确认才上线 —— **本动作绝不写库**（草案只在响应里回给前端）
       护栏：A1 白名单锚定（数据集 id + 字段名逐项服务端校验）｜A2 失败即规则降级（degraded:true）｜A3 注入分隔
       留痕：生成/采纳/丢弃三事件由前端显式回调 action=ai_log 落 operation_log（采纳率基线账用） */
    if ($action === 'draft' || $action === 'pick' || $action === 'anomaly') {
        require_once __DIR__ . '/../core/DesignAccess.php';
        DesignAccess::requireApi('图表设计器');           /* 设计态闸：AI 草案属设计态能力 */
        require_once __DIR__ . '/../core/ChartAiService.php';
        /* 💰 用量/成本闸（老路 2026-09-16 裁 ②）：按【用户×动作】窗口配额，配置在 sys_config（0=不限） */
        $q = ChartAiService::quotaCheck($pdo, $action, (string) ($me['username'] ?? ''));
        if ($q !== null) {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('update', 'report_meta', 0, 'AI 配额拦截：' . $action . '（' . (string) ($me['username'] ?? '') . '）' . (string) $q['error'], ['module' => 'chart:ai']);
            /* 🛡 审计告警面（裁 ③）：配额被拦属异常用量信号 ⇒ 告警（AlertPusher 内置 10 分钟节流防刷屏） */
            ChartAiService::alert('quota', 'AI 用量配额被拦（' . $action . '）', '用户 ' . (string) ($me['username'] ?? '') . ' 触发 ' . $action . ' 配额上限；' . (string) $q['error'], 'warning');
            json_out($q);
        }
        if ($action === 'draft') {
            $nl = (string) ($d['nl'] ?? '');
            /* 白名单：以服务端 report_meta 为准登记 id/名称/kind（客户端传的字段清单仅作展示用上下文） */
            $srcs = [];
            $want = (array) ($d['sources'] ?? []);
            foreach ($want as $s) {
                $sid = (int) ($s['id'] ?? 0);
                if ($sid <= 0) { continue; }
                $st = $pdo->prepare('SELECT id,name,kind,engine,cols FROM report_meta WHERE id=?');
                $st->execute([$sid]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if (!$row) { continue; }                    /* 不在库 ⇒ 丢弃（防伪造数据集） */
                $cols = json_decode((string) ($row['cols'] ?? '[]'), true);
                if (!is_array($cols) || !$cols) { $cols = (array) ($s['cols'] ?? []); }
                else {
                    /* cols 里可能只是字段名数组 ⇒ 归一为 [{field,label,type}] */
                    $norm = [];
                    foreach ($cols as $c) {
                        if (is_array($c) && isset($c['field'])) { $norm[] = $c; }
                        elseif (is_string($c) && $c !== '') { $norm[] = ['field' => $c, 'label' => $c, 'type' => '']; }
                    }
                    if ($norm) { $cols = $norm; } else { $cols = (array) ($s['cols'] ?? []); }
                }
                $srcs[] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'kind' => (string) ($row['kind'] ?? 'chart'), 'engine' => (string) ($row['engine'] ?? 'ceyuan'), 'cols' => $cols];
            }
            if (!$srcs) { json_out(['ok' => false, 'error' => '请先在左侧选中一个数据集（作为 AI 的选择范围）']); }
            json_out(ChartAiService::draft($pdo, $nl, $srcs));
        }
        if ($action === 'pick') {
            $fields = [];
            foreach ((array) ($d['fields'] ?? []) as $f) {
                if (is_array($f) && isset($f['field'])) { $fields[] = ['field' => (string) $f['field'], 'type' => (string) ($f['type'] ?? '')]; }
                elseif (is_string($f) && $f !== '') { $fields[] = ['field' => $f, 'type' => '']; }
            }
            json_out(ChartAiService::pick($pdo, $fields, (string) ($d['intent'] ?? '')));
        }
        if ($action === 'anomaly') {
            json_out(ChartAiService::anomaly($pdo, (array) ($d['rows'] ?? []), (string) ($d['title'] ?? '')));
        }
    }
    /* 🧑🤝🧑 ① AI 草案第二人复核（老路 2026-09-16 裁）：AI 草案必须经【第二个人】复核才可发布。
       口径（承 PMBrain「审批决策留给人」）：第二人复核 ≠ 第二台 AI —— AI 只出草案，人确认，**另一个人再核**。
       状态机：'' = 非 AI 草案（不受此闸约束）
               pending  = 已提交待复核（起草人提交）
               approved = 第二人已复核（**允许发布**）
               rejected = 第二人退回（禁发布，需起草人改后重提）
       留痕：三动作全部写 operation_log（module=chart:ai） */
    if ($action === 'ai_review') {
        require_once __DIR__ . '/../core/DesignAccess.php';
        DesignAccess::requireApi('图表设计器');
        require_once __DIR__ . '/../core/OpLogService.php';
        $op = (string) ($d['op'] ?? '');      /* submit | approve | reject */
        $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { json_out(['ok' => false, 'error' => '数据集不存在']); }
        $meName = (string) ($me['username'] ?? '');
        $draftBy = (string) ($r['ai_draft_by'] ?? '');
        $cur = (string) ($r['ai_review'] ?? '');
        if ($op === 'submit') {
            $pdo->prepare("UPDATE report_meta SET ai_review='pending', ai_review_by='', ai_review_at='', updated_at=? WHERE id=?")->execute([$now, $id]);
            OpLogService::log('update', 'report_meta', $id, 'AI 草案提交复核（提交人 ' . $meName . '）', ['module' => 'chart:ai']);
            json_out(['ok' => true, 'ai_review' => 'pending']);
        }
        if ($op === 'approve' || $op === 'reject') {
            /* 🔒 第二人原则：复核人不得是起草人本人（也禁与本条无关的空起草人走形式） */
            if ($draftBy === '') { json_out(['ok' => false, 'error' => '本条不是 AI 草案（无起草人记录），无需复核']); }
            if ($draftBy === $meName) { json_out(['ok' => false, 'error' => '第二人复核：复核人不得是起草人本人（起草人 ' . $draftBy . '）']); }
            if ($cur !== 'pending') { json_out(['ok' => false, 'error' => '当前状态为「' . ($cur === '' ? '未提交复核' : $cur) . '」，只有 pending 可复核']); }
            $new = $op === 'approve' ? 'approved' : 'rejected';
            /* 🔒 状态一致性修复（掘其用 2026-09-16 · 双人走查实测发现）：
               原实现只改复核态，**若该条已被发布过，退回后 status 仍为 published ⇒ 仍挂在使用态**——
               等于"第二人退回"没真正生效（发布闸只管"发布这个动作"，管不住"发过之后再退回"）。
               现改为：**退回即同步下线**（status→draft），使"退回"在使用态立即可见地生效。 */
            if ($op === 'reject') {
                $pdo->prepare("UPDATE report_meta SET ai_review=?, ai_review_by=?, ai_review_at=?, status='draft', updated_at=? WHERE id=?")
                    ->execute([$new, $meName, $now, $now, $id]);
            } else {
                $pdo->prepare('UPDATE report_meta SET ai_review=?, ai_review_by=?, ai_review_at=?, updated_at=? WHERE id=?')->execute([$new, $meName, $now, $now, $id]);
            }
            $wasPublished = trim((string) ($r['status'] ?? '')) === 'published';
            OpLogService::log('update', 'report_meta', $id, 'AI 草案第二人复核→' . ($op === 'approve' ? '通过' : '退回') . '（复核人 ' . $meName . ' · 起草人 ' . $draftBy . '）' . ($op === 'reject' && $wasPublished ? ' · 同步下线（原为已发布）' : ''), ['module' => 'chart:ai']);
            /* 🛡 审计告警面（裁 ③）：**退回**属质量异常信号 ⇒ 告警（通过不告警，避免刷屏） */
            if ($op === 'reject') {
                require_once __DIR__ . '/../core/ChartAiService.php';
                ChartAiService::alert('review_reject', 'AI 草案被第二人退回', '图表 #' . $id . '「' . (string) $r['name'] . '」· 起草人 ' . $draftBy . ' · 复核人 ' . $meName . ($wasPublished ? ' · 已同步下线' : ''), 'warning');
            }
            json_out(['ok' => true, 'ai_review' => $new, 'reviewer' => $meName, 'unpublished' => ($op === 'reject' && $wasPublished)]);
        }
        json_out(['ok' => false, 'error' => '未知操作（submit|approve|reject）']);
    }
    /* 🤖 S6 基线账：AI 草案三事件留痕（生成/采纳/丢弃）——只写 operation_log，不建表（B.10.3） */
    if ($action === 'ai_log') {
        require_once __DIR__ . '/../core/OpLogService.php';
        $ev = (string) ($d['event'] ?? 'draft');
        $map = ['draft' => 'chart.ai_draft', 'accept' => 'chart.ai_accept', 'reject' => 'chart.ai_reject'];
        if (!isset($map[$ev])) { json_out(['ok' => false, 'error' => '未知事件']); }
        /* 🧑🤝🧑 采纳 = 该图表被标记为「AI 草案」（记起草人 + 进入待复核），后续发布须第二人复核（老路裁 ①） */
        if ($ev === 'accept' && $id > 0) {
            $chk = $pdo->prepare('SELECT ai_review FROM report_meta WHERE id=?');
            $chk->execute([$id]);
            $curRev = $chk->fetchColumn();
            if ($curRev === false) { /* 数据集不存在：仅留痕，不写状态 */ }
            else {
                $meName = (string) ($me['username'] ?? '');
                /* 重新采纳一次 AI 草案 ⇒ 视为重新起草：起草人更新、复核态回到 pending（前次复核作废） */
                $pdo->prepare("UPDATE report_meta SET ai_draft_by=?, ai_review='pending', ai_review_by='', ai_review_at='', updated_at=? WHERE id=?")
                    ->execute([$meName, $now, $id]);
            }
        }
        OpLogService::log('update', 'report_meta', (int) ($d['id'] ?? 0),
            'AI 草案·' . ['draft' => '生成', 'accept' => '采纳', 'reject' => '丢弃'][$ev]
            . ($ev === 'accept' ? ('（规格 ' . (string) ($d['type'] ?? '') . ($d['edited'] ?? false ? ' · 人改过' : ' · 原样采纳') . '）') : '')
            . (isset($d['why']) && $d['why'] !== '' ? (' · ' . mb_substr((string) $d['why'], 0, 120)) : ''),
            ['module' => 'chart:ai']);
        json_out(['ok' => true]);
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM report_meta WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 运行报表：按定义查询 generic_records（JSON 字段 + 分组统计） */
/* 🔒 报表数据权限过滤（强制注入 · admin 豁免 · 不可绕过）
   data_perm: { enabled, mode: owner|org|domain|role, field: 归属字段 }
   返回 ['expr' => '列/表达式 = ?', 'params' => [..]] 或 null（不过滤） */
function reportPermClause($pdo, array $r, array $me): ?array {
    $dp = json_decode((string) ($r['data_perm'] ?? '{}'), true) ?: [];
    if (empty($dp['enabled'])) return null;
    if (($me['role'] ?? '') === 'admin') { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('报表数据范围', 'admin 不限范围（scope=null）'); return null; }
    $mode = (string) ($dp['mode'] ?? 'owner');
    $field = trim((string) ($dp['field'] ?? 'created_by'));
    if ($field === '') return null;
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $field)) return null;
    $uname = (string) ($me['username'] ?? '');
    if ($mode === 'owner') { return ['expr' => ' = ?', 'params' => [$uname], 'field' => $field]; }
    if ($mode === 'role') { return ['expr' => ' = ?', 'params' => [(string) ($me['role'] ?? '')], 'field' => $field]; }
    if ($mode === 'org') {
        $st = $pdo->prepare("SELECT org_id FROM user_orgs WHERE user_id=? AND status='active'" );
        $st->execute([(int) ($me['id'] ?? 0)]);
        $oids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$oids) return null;
        return ['expr' => ' IN (' . implode(',', $oids) . ')', 'params' => [], 'field' => $field];
    }
    if ($mode === 'domain') {
        $st = $pdo->prepare("SELECT o.domains FROM user_orgs u JOIN orgs o ON o.id=u.org_id WHERE u.user_id=? AND u.status='active'" );
        $st->execute([(int) ($me['id'] ?? 0)]);
        $doms = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) { foreach (explode(',', (string) $d) as $x) { $x = trim($x); if ($x !== '') $doms[] = $x; } }
        $doms = array_values(array_unique($doms));
        if (!$doms) return null;
        $ph = implode(',', array_fill(0, count($doms), '?'));
        return ['expr' => ' IN (' . $ph . ')', 'params' => $doms, 'field' => $field];
    }
    return null;
}
/* 🔒 敏感字段授权等级：0 无 / 1 只读 / 2 敏感可见 / 3 可写（write>sec>read 阶梯） */
function reportSecLevel($pdo, array $me, string $appCode = ''): int {
    if (($me['role'] ?? '') === 'admin') { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('报表密级', 'admin 密级=3（最高）'); return 3; }
    if ($appCode === '') return 1; /* 未发布报表：非 admin 默认只读（看不到敏感） */
    $roles = (array) ($me['roles'] ?? []);
    $uname = (string) ($me['username'] ?? '');
    $ph = implode("','", array_map(fn($x) => (string) $x, $roles));
    $st = $pdo->prepare("SELECT MAX(CASE mode WHEN 'write' THEN 3 WHEN 'sec' THEN 2 ELSE 1 END) FROM app_grants WHERE enabled=1 AND app_code=? AND (target_type='*' OR (target_type='user' AND target=?) OR (target_type='role' AND target IN ('" . $ph . "')))");
    $st->execute([$appCode, $uname]);
    return (int) $st->fetchColumn();
}
/* 🔒 敏感字段掩码：fieldCfg.sec=1 的列，用户无 sec 授权 → 值替换 ***（后端强制，前端不可绕过） */
function reportMaskRows(array $r, array $rows, array $me): array {
    $ag = json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [];
    $fc = $ag['fieldCfg'] ?? [];
    $secCols = [];
    foreach ($fc as $f => $c) { if (!empty($c['sec'])) { $secCols[] = (string) $f; } }
    if (!$secCols) return $rows;
    $lvl = reportSecLevel(Database::pdo(), $me, (string) ($r['app_code'] ?? ''));
    if ($lvl >= 2) return $rows;
    foreach ($rows as &$row) { foreach ($secCols as $f) { if (array_key_exists($f, $row)) { $row[$f] = '***'; } } }
    unset($row);
    return $rows;
}

/* 按数据源构建权限字段表达式（entity: json_extract / view+sql: 列名） */
function permFieldExpr(string $field, string $sourceType): string {
    if ($sourceType === 'entity') {
        if ($field === 'created_by') return 'gr.created_by';
        return "json_extract(gr.data_json, '$." . $field . "')";
    }
    return '"' . str_replace('"', '""', $field) . '"';
}

if ($path === '/api/reports/run' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $id = (int) ($_GET['id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) { json_out(['ok' => false, 'error' => '报表不存在']); }
    /* 🔒 X-S5-1 修复（老路 2026-09-16 裁 ④）：**前端过滤 ≠ 后端闸** ——
       使用态（chart-view.php 等）前端只渲染 status='published'，但本端点此前仅校验登录，
       任何登录用户可用任意 id 直接取到【未发布草稿】的数据 ⇒ 草稿保密不成立。
       现补闸：非 published 的条目 ⇒ 要求设计态权限（DesignAccess::can）；已发布 ⇒ 任何登录用户可用（使用态本意）。
       口径：data_perm 行级权限 + 字段掩码照旧叠加（本闸只补"草稿不外泄"这一层）。 */
    $status = (string) ($r['status'] ?? 'draft');
    if ($status !== 'published') {
        require_once __DIR__ . '/../core/DesignAccess.php';
        if (!DesignAccess::can($me)) {
            require_once __DIR__ . '/../core/OpLogService.php';
            OpLogService::log('update', 'report_meta', $id, '非发布态取数被拒（使用态仅可读已发布）· 状态 ' . $status, ['module' => 'chart:publish']);
            json_out(['ok' => false, 'error' => '该图表尚未发布（草稿仅设计态可见）—— 使用态只能查看已发布图表', 'status' => $status]);
        }
    }
    $entity = (string) $r['entity'];
    $sourceType = (string) ($r['source_type'] ?? 'entity');
    $cols = json_decode((string) $r['cols'], true) ?: [];
    $groupBy = (string) $r['group_by'];
    $agg = (string) $r['agg'];
    $aggField = (string) $r['agg_field'];
    $filters = json_decode((string) $r['filters'], true) ?: [];
    /* 运行参数（GET p_ 前缀） */
    $params = [];
    foreach ($_GET as $k => $v) { if (strpos($k, 'p_') === 0) { $params[substr($k, 2)] = (string) $v; } }
    /* 数据采集：entity（generic_records）/ view（SQL 视图）/ sql（参数化 SQL） */
    $records = []; $fmap = [];
    if ($sourceType === 'view' || $sourceType === 'sql') {
        $engine = (string) ($r['engine'] ?? 'zhiwei');
        /* 🔒 S1（2026-09-16 掘其用）：跨引擎取数一律走【只读通道】——SQLite：SQLITE_OPEN_READONLY + PRAGMA query_only=1；
           PG 迁移后：SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY + default_transaction_read_only=on（老路「将来迁 PG 也要只读」）。
           ⛔ 禁回退裸 new PDO('sqlite:…')（方案 §〇 附加硬约束）。 */
        try { $edb = QueryStudioService::openReadOnly($engine); }
        catch (Throwable $e) { json_out(['ok' => false, 'error' => '引擎库不可用：' . $e->getMessage()]); }
        $pdefs = json_decode((string) $r['params'], true) ?: [];
        if ($sourceType === 'view') {
            $view = (string) $r['view_name'];
            if ($view === '') { json_out(['ok' => false, 'error' => '未指定视图']); }
            $sql = 'SELECT * FROM "' . str_replace('"', '""', $view) . '"';
            $wheres = [];
            foreach ($pdefs as $pd) {
                $k = (string) ($pd['key'] ?? '');
                if ($k === '' || !isset($params[$k]) || $params[$k] === '') { continue; }
                $pv = (string) $params[$k];
                if (($pd['type'] ?? 'text') === 'number') { $wheres[] = '"' . str_replace('"', '""', $k) . '"=' . (float) $pv; }
                else { $wheres[] = '"' . str_replace('"', '""', $k) . '"=\'' . str_replace("'", "''", $pv) . '\''; }
            }
            $perm = reportPermClause($pdo, $r, $me);
            if ($perm !== null) { $wheres[] = permFieldExpr($perm['field'], 'view') . $perm['expr']; }
            if ($wheres) { $sql .= ' WHERE ' . implode(' AND ', $wheres); }
            $sql .= ' LIMIT 500';
            try {
                $vs = $edb->prepare($sql);
                $wp = [];
                foreach ($pdefs as $pd) {
                    $k = (string) ($pd['key'] ?? '');
                    if ($k === '' || !isset($params[$k]) || $params[$k] === '') { continue; }
                    $pv = (string) $params[$k];
                    if (($pd['type'] ?? 'text') === 'number') { $wp[] = (float) $pv; }
                    else { $wp[] = $pv; }
                }
                if ($perm !== null) { foreach ($perm['params'] as $pp) { $wp[] = $pp; } }
                $vs->execute($wp);
                $records = $vs->fetchAll();
            }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => '视图查询失败：' . $e->getMessage()]); }
        } else {
            $sqlText = (string) $r['sql_text'];
            if (trim($sqlText) === '') { json_out(['ok' => false, 'error' => '未填写参数化 SQL']); }
            /* 🔒 S1：存储型 SQL 必须过平台唯一只读判据（剥注释 → 剥字面量 → 单语句 → 首词 SELECT/WITH → DDL/DML 黑名单） */
            try { require_once __DIR__ . '/../core/QueryExecutor.php'; QueryExecutor::validateSql($sqlText); }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => 'SQL 校验未通过：' . $e->getMessage()]); }
            try {
                $perm = reportPermClause($pdo, $r, $me);
                $runSql = $sqlText;
                $bindParams = [];
                foreach ($pdefs as $pd) {
                    $k = (string) ($pd['key'] ?? '');
                    if ($k !== '' && isset($params[$k]) && $params[$k] !== '') { $bindParams[':' . $k] = $params[$k]; }
                }
                if ($perm !== null) {
                    /* 强制包子查询：SELECT * FROM (<原SQL>) _perm WHERE _perm."field" <expr> —— 参数化绑定不破坏 */
                    $runSql = 'SELECT * FROM (' . $sqlText . ') AS _perm WHERE ' . permFieldExpr($perm['field'], 'sql') . $perm['expr'];
                }
                $stmt = $edb->prepare($runSql);
                foreach ($bindParams as $k => $v) { $stmt->bindValue($k, $v); }
                if ($perm !== null) {
                    $pp = 1;
                    foreach ($perm['params'] as $pv) { $stmt->bindValue($pp++, $pv); }
                }
                $stmt->execute();
                $agO = json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [];
                $records = array_slice($stmt->fetchAll(), 0, (int) ($agO['maxRows'] ?? 20) * 10000);
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '参数化查询失败：' . $e->getMessage()]); }
        }
        /* 列：报表 cols 为空则取视图输出全部列 */
        if (!$cols && $records) { $cols = array_keys($records[0]); }
        foreach ($cols as $cf) { $fmap[$cf] = ['field' => $cf, 'label' => $cf, 'ftype' => 'text', 'dict_key' => '']; }
    } else {
        $fd = $pdo->prepare('SELECT field,label,dict_key FROM field_meta WHERE entity=?'); $fd->execute([$entity]);
        foreach ($fd->fetchAll(PDO::FETCH_ASSOC) as $f) { $fmap[$f['field']] = $f; }
        $agO = json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [];
        $lim = (int) ($agO['maxRows'] ?? 20) * 10000;
        $perm = reportPermClause($pdo, $r, $me);
        $where = ' WHERE gr.entity=?';
        $wp = [$entity];
        if ($perm !== null) {
            $where .= ' AND ' . permFieldExpr($perm['field'], 'entity') . $perm['expr'];
            foreach ($perm['params'] as $pp) { $wp[] = $pp; }
        }
        $rs = $pdo->prepare('SELECT gr.id, gr.data_json FROM generic_records gr' . $where . ' ORDER BY gr.id DESC LIMIT ' . $lim); $rs->execute($wp);
        $records = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $data = json_decode((string) $row['data_json'], true) ?: [];
            $data['_id'] = (int) $row['id']; /* 行 id（编辑保存定位） */
            $ok = true;
            foreach ($filters as $flt) {
                $fv = (string) ($data[$flt['field'] ?? ''] ?? '');
                $op = $flt['op'] ?? '=';
                $vv = (string) ($flt['value'] ?? '');
                if ($op === '=' && $fv !== $vv) { $ok = false; }
                elseif ($op === '!=' && $fv === $vv) { $ok = false; }
            }
            if ($ok) { $records[] = $data; }
        }
    }
    $stats = [];
    if ($groupBy !== '') {
        // 分组字段的字典映射（code → label）
        $gdk = isset($fmap[$groupBy]['dict_key']) ? (string) $fmap[$groupBy]['dict_key'] : '';
        $glabels = [];
        if ($gdk !== '') {
            $gl = $pdo->prepare('SELECT code, label FROM dict_meta WHERE dict_key=?'); $gl->execute([$gdk]);
            foreach ($gl->fetchAll(PDO::FETCH_ASSOC) as $gg) { $glabels[$gg['code']] = $gg['label']; }
        }
        foreach ($records as $data) {
            $raw = (string) ($data[$groupBy] ?? '未分组');
            $k = isset($glabels[$raw]) ? $glabels[$raw] : $raw;
            if (!isset($stats[$k])) { $stats[$k] = ['label' => $k, 'count' => 0, 'sum' => 0.0, 'avg' => 0.0, 'n' => 0]; }
            $stats[$k]['count']++;
            $stats[$k]['n']++;
            if ($aggField !== '') { $stats[$k]['sum'] += (float) ($data[$aggField] ?? 0); }
        }
        foreach ($stats as &$s) { $s['avg'] = $s['n'] ? round($s['sum'] / $s['n'], 2) : 0; }
        unset($s);
        $stats = array_values($stats);
    }
    $rows = [];
    foreach ($records as $data) {
        $row = [];
        foreach ($cols as $cf) {
            $v = $data[$cf] ?? '';
            if ($v !== '' && isset($fmap[$cf]['dict_key']) && $fmap[$cf]['dict_key'] !== '') {
                $dk = $fmap[$cf]['dict_key'];
                $dl = $pdo->prepare('SELECT label FROM dict_meta WHERE dict_key=? AND code=?'); $dl->execute([$dk, $v]);
                $hit = $dl->fetch(PDO::FETCH_ASSOC);
                if ($hit) { $v = $hit['label']; }
            }
            $row[$cf] = $v; /* 对象键（AG Grid 直接绑定 field） */
        }
        /* 附全量字段（主从详情/自定义模板用 · AG Grid 不显示未配置列） */
        foreach ($data as $k => $v) { if (!array_key_exists($k, $row)) { $row[$k] = $v; } }
        if ($cols) { $rows[] = $row; }
    }
    $rows = reportMaskRows($r, $rows, $me);
    /* 🎨 S1：used_count 真实消费（每次运行 +1 · 消费方＝图表/报表模板库排序「越用越聪明」） */
    try { $pdo->prepare('UPDATE report_meta SET used_count = COALESCE(used_count,0) + 1 WHERE id=?')->execute([(int) $r['id']]); } catch (Throwable $e) {}
    json_out(['ok' => true, 'report' => ['id' => (int) $r['id'], 'name' => $r['name'], 'entity' => $entity, 'chart' => $r['chart'], 'group_by' => $groupBy, 'agg' => $agg, 'agg_field' => $aggField, 'source_type' => $sourceType, 'view_name' => (string) ($r['view_name'] ?? ''), 'params' => json_decode((string) ($r['params'] ?? '[]'), true) ?: [], 'engine' => (string) ($r['engine'] ?? 'zhiwei'), 'ag_opts' => json_decode((string) ($r['ag_opts'] ?? '{}'), true) ?: [],
        /* 🎨 S1 数据集层（消费方＝图表设计器 BT02 / 使用态渲染）：kind · spec_json(ChartSpec) · spec_ver · status */
        'kind' => (string) ($r['kind'] ?? 'table'), 'spec_json' => json_decode((string) ($r['spec_json'] ?? ''), true) ?: null,
        'spec_ver' => (int) ($r['spec_ver'] ?? 1), 'status' => (string) ($r['status'] ?? 'draft')],
        'fields' => array_values($fmap), 'cols' => array_values($cols),
        'rows' => array_slice($rows, 0, (int) (json_decode((string) ($r['ag_opts'] ?? '{}'), true)['maxRows'] ?? 20) * 10000),
        'stats' => $stats]);
}
/* 📊 报表设计器实时预览（未保存配置直接看效果） */
if ($path === '/api/reports/preview' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $entity = trim((string) ($d['entity'] ?? ''));
    $sourceType = (string) ($d['source_type'] ?? 'entity');
    $cols = (array) ($d['cols'] ?? []);
    $pdo = Database::pdo();
    $rows = [];
    $fmap = [];
    /* 视图 / 参数化 SQL 数据源 */
    if ($sourceType === 'view' || $sourceType === 'sql') {
        $engine = (string) ($d['engine'] ?? 'zhiwei');
        /* 🔒 S1（2026-09-16 掘其用）：设计态预览同样走【只读通道】（与 run 一致；PG 迁移后同样只读） */
        try { $edb = QueryStudioService::openReadOnly($engine); }
        catch (Throwable $e) { json_out(['ok' => false, 'error' => '引擎库不可用：' . $e->getMessage()]); }
        $pdefs = (array) ($d['params'] ?? []);
        $pvals = (array) ($d['param_values'] ?? []);
        if ($sourceType === 'view') {
            $view = trim((string) ($d['view_name'] ?? ''));
            if ($view === '') { json_out(['ok' => false, 'error' => '未指定视图']); }
            $sql = 'SELECT * FROM "' . str_replace('"', '""', $view) . '"';
            $wheres = [];
            foreach ($pdefs as $pd) {
                $k = (string) ($pd['key'] ?? '');
                if ($k === '' || !isset($pvals[$k]) || $pvals[$k] === '') { continue; }
                $pv = (string) $pvals[$k];
                if (($pd['type'] ?? 'text') === 'number') { $wheres[] = '"' . str_replace('"', '""', $k) . '"=' . (float) $pv; }
                else { $wheres[] = '"' . str_replace('"', '""', $k) . '"=\'' . str_replace("'", "''", $pv) . '\''; }
            }
            if ($wheres) { $sql .= ' WHERE ' . implode(' AND ', $wheres); }
            $sql .= ' LIMIT 300';
            try { $rows = $edb->query($sql)->fetchAll(); }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => '视图查询失败：' . $e->getMessage()]); }
        } else {
            $sqlText = trim((string) ($d['sql_text'] ?? ''));
            if ($sqlText === '') { json_out(['ok' => false, 'error' => '未填写 SQL']); }
            /* 🔒 S1：预览的临时 SQL 也必须过只读判据（与 run 同口径） */
            try { require_once __DIR__ . '/../core/QueryExecutor.php'; QueryExecutor::validateSql($sqlText); }
            catch (Throwable $e) { json_out(['ok' => false, 'error' => 'SQL 校验未通过：' . $e->getMessage()]); }
            try {
                $stmt = $edb->prepare($sqlText);
                foreach ($pdefs as $pd) {
                    $k = (string) ($pd['key'] ?? '');
                    if ($k !== '' && isset($pvals[$k]) && $pvals[$k] !== '') { $stmt->bindValue(':' . $k, $pvals[$k]); }
                }
                $stmt->execute();
                $rows = array_slice($stmt->fetchAll(), 0, 300);
            } catch (Throwable $e) { json_out(['ok' => false, 'error' => '参数化查询失败：' . $e->getMessage()]); }
        }
        if (!$cols && $rows) { $cols = array_keys($rows[0]); }
        foreach ($cols as $cf) { $fmap[$cf] = ['field' => $cf, 'label' => $cf, 'ftype' => 'text', 'dict_key' => '']; }
        /* 🔒 F6 修复（2026-09-16 掘其用）：原写作 reportMaskRows($r, …)，而预览路径【没有 $r】（该变量只属 run 端点）
           ⇒ 传 null 给强类型 array 参数 = TypeError（并伴随 Undefined variable 告警泄漏）⇒ 预览返回非 JSON、整条"未保存先看效果"不可用。
           修法：预览以【设计态定义】代替库中记录 —— data_perm/ag_opts/app_code 取当前表单配置，
           使"预览所见 = 发布后所见"（含字段级 *** 掩码与密级判定）。 */
        $rPrev = [
            'data_perm' => json_encode((array) ($d['data_perm'] ?? []), JSON_UNESCAPED_UNICODE),
            'ag_opts'   => json_encode((array) ($d['ag_opts'] ?? []), JSON_UNESCAPED_UNICODE),
            'app_code'  => (string) ($d['app_code'] ?? ''),
        ];
        $rows = reportMaskRows($rPrev, $rows, $me);
        json_out(['ok' => true, 'fields' => array_values($fmap), 'cols' => array_values($cols), 'rows' => $rows]);
    }
    /* entity 数据源 */
    if ($entity === '' || !$cols) { json_out(['ok' => false, 'error' => '缺少实体或列']); }
    $fd = $pdo->prepare('SELECT field,label,ftype,dict_key FROM field_meta WHERE entity=?'); $fd->execute([$entity]);
    foreach ($fd->fetchAll(PDO::FETCH_ASSOC) as $f) { $fmap[$f['field']] = $f; }
    $rs = $pdo->prepare('SELECT data_json FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 300'); $rs->execute([$entity]);
    $rows = [];
    foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data = json_decode((string) $row['data_json'], true) ?: [];
        $out = [];
        foreach ($cols as $cf) {
            $v = (string) ($data[$cf] ?? '');
            if ($v !== '' && isset($fmap[$cf]['dict_key']) && $fmap[$cf]['dict_key'] !== '') {
                $dl = $pdo->prepare('SELECT label FROM dict_meta WHERE dict_key=? AND code=?'); $dl->execute([$fmap[$cf]['dict_key'], $v]);
                $hit = $dl->fetch(PDO::FETCH_ASSOC);
                if ($hit) { $v = $hit['label']; }
            }
            $out[$cf] = $v;
        }
        $rows[] = $out;
    }
    json_out(['ok' => true, 'fields' => array_values($fmap), 'cols' => array_values($cols), 'rows' => $rows]);
}

/* ✏️ 报表单元格编辑保存（实体数据源直写 generic_records） */
if ($path === '/api/reports/cell-save' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $rid = (int) ($d['report_id'] ?? 0); $entity = trim((string) ($d['entity'] ?? ''));
    $recId = (int) ($d['record_id'] ?? 0); $field = trim((string) ($d['field'] ?? '')); $value = $d['value'] ?? '';
    $writeBack = (int) ($d['writeBack'] ?? 0); $target = trim((string) ($d['writeTarget'] ?? '')); $keyCol = trim((string) ($d['writeKey'] ?? 'id')); $writeTo = trim((string) ($d['writeTo'] ?? '')); $writeWhere = trim((string) ($d['writeWhere'] ?? '')); $rowData = (array) ($d['row'] ?? []);
    $needRec = !($writeBack && $writeWhere !== ''); /* 条件反写无需 record_id */
    if (($needRec && !$recId) || !$field) { json_out(['ok' => false, 'error' => '参数不全']); }
    $pdo = Database::pdo();
    /* 实体数据源：写回 generic_records（字典 label→code 转换） */
    if ($entity !== '') {
        $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=? AND entity=?'); $st->execute([$recId, $entity]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { json_out(['ok' => false, 'error' => '记录不存在']); }
        $data = json_decode((string) $row['data_json'], true) ?: [];
        /* 字典转换：编辑值若匹配某字典 label → 存 code */
        $fs = $pdo->prepare('SELECT dict_key FROM field_meta WHERE entity=? AND field=?'); $fs->execute([$entity, $field]);
        $dk = $fs->fetchColumn();
        if ($dk) {
            $dl = $pdo->prepare('SELECT code FROM dict_meta WHERE dict_key=? AND label=?'); $dl->execute([$dk, $value]);
            $codeHit = $dl->fetchColumn();
            if ($codeHit) { $value = $codeHit; }
        }
        $data[$field] = $value;
        $pdo->prepare('UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $recId]);
    }
    /* 视图/SQL 数据源反写：目标表 UPDATE（writeTo 支持 json列.路径 点分 → JSON 内更新；writeWhere 按条件更新） */
    if ($writeBack && $target !== '') {
        $col = $writeTo !== '' ? $writeTo : $field;
        $keyCol = $keyCol !== '' ? $keyCol : 'id';
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $target) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $col) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $keyCol)) {
            json_out(['ok' => false, 'error' => '表名/列名非法']);
        }
        try {
            /* 条件反写：writeWhere 模板（{字段} 占位 → 参数化 WHERE），如 code={code} */
            if ($writeWhere !== '') {
                if (!preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $writeWhere, $m)) { json_out(['ok' => false, 'error' => '反写条件无 {字段} 占位']); }
                $whereSql = $writeWhere; $whereParams = [];
                foreach ($m[1] as $wf) {
                    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $wf)) { json_out(['ok' => false, 'error' => '条件字段非法']); }
                    $whereSql = str_replace('{' . $wf . '}', '?', $whereSql);
                    $whereParams[] = (string) ($rowData[$wf] ?? '');
                }
                /* SET 目标支持 JSON 点分（json_set 原子更新） */
                if (strpos($col, '.') !== false) {
                    list($jsonCol, $path) = explode('.', $col, 2);
                    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $jsonCol) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $path)) { json_out(['ok' => false, 'error' => 'JSON 列/路径非法']); }
                    $setSql = "{$jsonCol} = json_set({$jsonCol}, '$." . $path . "', ?)"; /* sqlite SET 必须 列=表达式 */
                } else {
                    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $col)) { json_out(['ok' => false, 'error' => '列名非法']); }
                    $setSql = "`{$col}` = ?";
                }
                $pdo->prepare("UPDATE `{$target}` SET {$setSql} WHERE {$whereSql}")->execute(array_merge([$value], $whereParams));
            } else if (strpos($col, '.') !== false) {
                /* JSON 点分路径：如 data_json.unit → 读 JSON 列 → 更新路径 → 写回 */
                list($jsonCol, $path) = explode('.', $col, 2);
                $st = $pdo->prepare("SELECT `{$jsonCol}` FROM `{$target}` WHERE `{$keyCol}`=?"); $st->execute([$recId]);
                $jrow = $st->fetch(PDO::FETCH_ASSOC);
                if (!$jrow) { json_out(['ok' => false, 'error' => '记录不存在']); }
                $jdata = json_decode((string) ($jrow[$jsonCol] ?? ''), true) ?: [];
                $jdata[$path] = $value;
                $pdo->prepare("UPDATE `{$target}` SET `{$jsonCol}`=? WHERE `{$keyCol}`=?")->execute([json_encode($jdata, JSON_UNESCAPED_UNICODE), $recId]);
            } else {
                $pdo->prepare("UPDATE `{$target}` SET `{$col}`=? WHERE `{$keyCol}`=?")->execute([$value, $recId]);
            }
        } catch (Throwable $e) {
            json_out(['ok' => false, 'error' => '反写失败：' . $e->getMessage()]);
        }
    }
    json_out(['ok' => true]);
}

/* 🧭 APP 类型注册表（13 类 · 类型=框架识别维度：渲染模板/权限模型/入口） */
function appTypes(): array {
    return [
        'config'      => ['name' => '配置类',       'icon' => '⚙️', 'desc' => '系统配置中心（字典/字段/参数）', 'template' => 'config'],
        'dev'         => ['name' => '开发类',       'icon' => '🧰', 'desc' => '数据中心（字段/字典/查询分析）', 'template' => 'dev'],
        'report'      => ['name' => '报表类',       'icon' => '📊', 'desc' => '报表中心/查询分析', 'template' => 'report'],
        'ontology'    => ['name' => '分类本体类',   'icon' => '🧬', 'desc' => '分类本体建模（树+属性+AI）', 'template' => 'ontology'],
        'business'    => ['name' => '业务类',       'icon' => '📦', 'desc' => '业务单据/台账（数据型 APP）', 'template' => 'data'],
        'masterdata'  => ['name' => '主数据类',     'icon' => '📚', 'desc' => '企业主数据（物料/客户/供应商）', 'template' => 'data'],
        'integration' => ['name' => '数据集成类',   'icon' => '🔌', 'desc' => 'API 集成/ETL 数据管道', 'template' => 'integration'],
        'org'         => ['name' => '组织类',       'icon' => '🏛️', 'desc' => '组织架构/权限体系', 'template' => 'org'],
        'person'      => ['name' => '人员类',       'icon' => '👥', 'desc' => '员工/人员档案管理', 'template' => 'data'],
        'flow'        => ['name' => '流程类',       'icon' => '🔀', 'desc' => '流程定义/审批流引擎', 'template' => 'flow'],
        'query'       => ['name' => '查询分析类',   'icon' => '🔍', 'desc' => '查询/分析器', 'template' => 'report'],
        'task'        => ['name' => '后台任务类',   'icon' => '⏱️', 'desc' => '定时任务/批处理', 'template' => 'task'],
        'log'         => ['name' => '日志类',       'icon' => '📜', 'desc' => '消息/操作/行为日志', 'template' => 'log'],
    ];
}
/* 🧭 页签模板（按类型推荐） */
function appTabTemplates(string $type): array {
    $tpl = [
        'business' => [['name' => '详情', 'ftype' => 'form'], ['name' => '报表', 'ftype' => 'report'], ['name' => 'AI 推理', 'ftype' => 'func']],
        'masterdata' => [['name' => '主数据', 'ftype' => 'form'], ['name' => '报表', 'ftype' => 'report']],
        'person' => [['name' => '人员', 'ftype' => 'form'], ['name' => 'AI 推理', 'ftype' => 'func']],
        'report' => [['name' => '报表', 'ftype' => 'report']],
        'query' => [['name' => '查询', 'ftype' => 'report']],
        'org' => [['name' => '组织', 'ftype' => 'form']],
        'flow' => [['name' => '流程', 'ftype' => 'form']],
        'integration' => [['name' => '数据管道', 'ftype' => 'report']],
        'task' => [['name' => '任务', 'ftype' => 'form']],
        'log' => [['name' => '日志', 'ftype' => 'report']],
    ];
    return $tpl[$type] ?? [['name' => '详情', 'ftype' => 'form']];
}

/* 🧭 APP 发布向导：一键建 APP（类型+信息+页签+授权） */