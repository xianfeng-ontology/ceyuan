<?php
/* ---------------- 🔀 流程中心 API（FlowEngine 流程引擎：边驱动 + 节点/边编排） ---------------- */
require_once __DIR__ . '/../core/FlowEngine.php';
require_once __DIR__ . '/../core/OpLogService.php';
/* 🔒 P2 · 流程【定义类】写入强制闸（⛔ 不含使用态端点 run/transfer/remind/todo/monitor，避免误拦业务） */
if ($method === 'POST' && in_array($path, ['/api/flows', '/api/flows/save-graph', '/api/flows/toggle', '/api/flows/clone'], true)) { require_once __DIR__ . '/../core/DesignAccess.php'; DesignAccess::requireApi('流程设计器'); }
/* 流程定义 + 节点 */
if ($path === '/api/flows' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $defs = [];
    foreach ($pdo->query("SELECT * FROM flow_defs ORDER BY (created_by='system') DESC, id")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $ns = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY step'); $ns->execute([$d['id']]);
        $d['nodes'] = $ns->fetchAll(PDO::FETCH_ASSOC);
        $defs[] = $d;
    }
    json_out(['ok' => true, 'flows' => $defs]);
}
if ($path === '/api/flows' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    if ($action === 'add' || $action === 'update') {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { json_out(['ok' => false, 'error' => '流程名称必填']); }
        if ($action === 'add') {
            $pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
                ->execute([$name, trim((string) ($d['biz_type'] ?? '')), trim((string) ($d['description'] ?? '')), (string) ($me['username'] ?? ''), $now, $now]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE flow_defs SET name=?,biz_type=?,description=?,updated_at=? WHERE id=?')
                ->execute([$name, trim((string) ($d['biz_type'] ?? '')), trim((string) ($d['description'] ?? '')), $now, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'toggle') {
        $pdo->prepare('UPDATE flow_defs SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at=? WHERE id=?')->execute([$now, $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'delete') {
        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
        $pdo->beginTransaction();
        try {
            /* ① 引用预检：进行中实例禁止删除（防悬空外键+孤儿实例） */
            $pendingStmt = $pdo->prepare('SELECT COUNT(*) FROM flow_instances WHERE flow_id=? AND status IN ("pending","running","todo")');
            $pendingStmt->execute([$id]);
            $pending = (int) $pendingStmt->fetchColumn();
            if ($pending > 0) {
                $pdo->rollBack();
                json_out(['ok' => false, 'error' => "该流程有 {$pending} 条进行中实例，不能删除（请先完结或撤回实例）"]);
            }
            /* ② 清表单绑定（外键置 NULL，非 bind_flows JSON） */
            $boundStmt = $pdo->prepare('SELECT COUNT(*) FROM form_defs WHERE flow_id=?');
            $boundStmt->execute([$id]);
            $bound = (int) $boundStmt->fetchColumn();
            if ($bound > 0) {
                $pdo->prepare('UPDATE form_defs SET flow_id=NULL, updated_at=? WHERE flow_id=?')->execute([$now, $id]);
            }
            /* ③ 级联：日志 → 实例 → 边 → 节点 → 定义 */
            $pdo->prepare('DELETE FROM flow_logs WHERE instance_id IN (SELECT id FROM flow_instances WHERE flow_id=?)')->execute([$id]);
            $pdo->prepare('DELETE FROM flow_instances WHERE flow_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM flow_edges WHERE flow_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM flow_nodes WHERE flow_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM flow_defs WHERE id=?')->execute([$id]);
            OpLogService::log('delete', 'flow_defs', $id,
                "删除流程：级联清理日志/实例/边/节点；解绑表单 {$bound} 张",
                ['module' => 'flows', 'app_code' => 'BL02', 'domain' => '基础域']);
            $pdo->commit();
            json_out(['ok' => true]);
        } catch (Exception $e) {
            $pdo->rollBack();
            json_out(['ok' => false, 'error' => '删除失败：' . $e->getMessage()]);
        }
    }
    /* ⚡ 标准四步流程模板（业务域内表单）：提交 → 复核 → 审核 → 核定（user→reviewer→manager→director） */
    if ($action === 'std_flow') {
        $formCode = trim((string) ($d['form_code'] ?? ''));
        if ($formCode === '') { json_out(['ok' => false, 'error' => '表单代号必填']); }
        $fs = $pdo->prepare('SELECT id, name, flow_id FROM form_defs WHERE code=?');
        $fs->execute([$formCode]);
        $form = $fs->fetch(PDO::FETCH_ASSOC);
        if (!$form) { json_out(['ok' => false, 'error' => '表单不存在']); }
        if ((int) $form['flow_id'] > 0) { json_out(['ok' => false, 'error' => '该表单已绑定流程']); }
        // 幂等：同名标准流程已存在则复用
        $stF = $pdo->prepare("SELECT id FROM flow_defs WHERE name=? AND biz_type=? AND created_by='system'");
        $stF->execute([$form['name'] . '标准流程', $formCode]);
        $fid = (int) $stF->fetchColumn();
        if (!$fid) {
            $pdo->prepare("INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,'system',?,?)")
                ->execute([$form['name'] . '标准流程', $formCode, '业务域标准流程：提交 → 复核 → 审核 → 核定', $now, $now]);
            $fid = (int) $pdo->lastInsertId();
            /* 🔒 P5-3（填无漏 2026-09-16）· 模板默认【装配审批人】：
               提交=发起人本人；复核/审核/核定=业务域角色（domain_supervisor/manager/director，按 orgs.domains 配置解析）。
               ⚠️ 改前这四步 assignees 被写死 '[]' ⇒ 一键标准流程【提交后无人可审】（引擎会显式告警，且这是存量空审批人节点的来源之一）。
               判据：调用 std_flow 后，四节点 assignees 依次为 creator / domain_supervisor / domain_manager / domain_director；
               证伪：仍为 '[]' ⇒ 本修法无效。 */
            $stdNodes = [
                [1, 'user', '提交', '发起人提交', json_encode([['type' => 'creator']], JSON_UNESCAPED_UNICODE)],
                [2, 'reviewer', '复核', '主管复核', json_encode([['type' => 'related', 'value' => 'domain_supervisor']], JSON_UNESCAPED_UNICODE)],
                [3, 'manager', '审核', '经理审核', json_encode([['type' => 'related', 'value' => 'domain_manager']], JSON_UNESCAPED_UNICODE)],
                [4, 'director', '核定', '总监核定', json_encode([['type' => 'related', 'value' => 'domain_director']], JSON_UNESCAPED_UNICODE)],
            ];
            foreach ($stdNodes as $n) {
                $pdo->prepare("INSERT INTO flow_nodes (flow_id,step,role_key,node_name,note,node_type,mode,assignees,x,y,agent_mode,created_at) VALUES (?,?,?,?,?,'approve','single',?,?,?, 'suggest', ?)")
                    ->execute([$fid, $n[0], $n[1], $n[2], $n[3], $n[4], 60 + ($n[0] - 1) * 240, 60, $now]);
            }
        }
        $pdo->prepare('UPDATE form_defs SET flow_id=?, updated_at=? WHERE code=?')->execute([$fid, $now, $formCode]);
        json_out(['ok' => true, 'flow_id' => $fid]);
    }
    /* 节点编排（G1 扩展：node_type/mode/assignees/timeout/坐标/api_config/skip_rules） */
    if ($action === 'node_add' || $action === 'node_update') {
        $flowId = (int) ($d['flow_id'] ?? 0);
        $step = (int) ($d['step'] ?? 1);
        $role = trim((string) ($d['role_key'] ?? 'reviewer'));
        $nodeName = trim((string) ($d['node_name'] ?? ''));
        if ($flowId === 0 || $nodeName === '') { json_out(['ok' => false, 'error' => '流程与节点名必填']); }
        $nodeType = trim((string) ($d['node_type'] ?? 'approve'));
        $mode = trim((string) ($d['mode'] ?? 'single'));
        $assignees = is_array($d['assignees'] ?? null) ? json_encode($d['assignees'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['assignees'] ?? ''));
        $timeout = (int) ($d['timeout_hours'] ?? 0);
        $x = (int) ($d['x'] ?? 0);
        $y = (int) ($d['y'] ?? 0);
        $apiCfg = is_array($d['api_config'] ?? null) ? json_encode($d['api_config'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['api_config'] ?? ''));
        $skipRules = is_array($d['skip_rules'] ?? null) ? json_encode($d['skip_rules'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['skip_rules'] ?? ''));
        if ($action === 'node_add') {
            $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,note,created_at,node_type,mode,assignees,timeout_hours,x,y,api_config,skip_rules) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$flowId, $step, $role, $nodeName, trim((string) ($d['note'] ?? '')), $now, $nodeType, $mode, $assignees, $timeout, $x, $y, $apiCfg, $skipRules]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE flow_nodes SET step=?,role_key=?,node_name=?,note=?,node_type=?,mode=?,assignees=?,timeout_hours=?,x=?,y=?,api_config=?,skip_rules=? WHERE id=?')
                ->execute([$step, $role, $nodeName, trim((string) ($d['note'] ?? '')), $nodeType, $mode, $assignees, $timeout, $x, $y, $apiCfg, $skipRules, $id]);
        }
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'node_delete') {
        $pdo->prepare('DELETE FROM flow_nodes WHERE id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM flow_edges WHERE from_node=? OR to_node=?')->execute([$id, $id]);
        json_out(['ok' => true]);
    }
    /* 边编排（G1：流程连线 + 条件） */
    if ($action === 'edge_add') {
        $flowId = (int) ($d['flow_id'] ?? 0);
        $fromNode = (int) ($d['from_node'] ?? 0);
        $toNode = (int) ($d['to_node'] ?? 0);
        $cond = is_array($d['condition'] ?? null) ? json_encode($d['condition'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['condition'] ?? ''));
        if ($flowId === 0 || $fromNode === 0 || $toNode === 0) { json_out(['ok' => false, 'error' => '流程与起止节点必填']); }
        $pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$flowId, $fromNode, $toNode, $cond, (int) ($d['priority'] ?? 0), $now]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
    }
    if ($action === 'edge_update') {
        $toNode = (int) ($d['to_node'] ?? 0);
        $cond = is_array($d['condition'] ?? null) ? json_encode($d['condition'], JSON_UNESCAPED_UNICODE) : trim((string) ($d['condition'] ?? ''));
        $pdo->prepare('UPDATE flow_edges SET to_node=?,condition_json=?,priority=? WHERE id=?')
            ->execute([$toNode, $cond, (int) ($d['priority'] ?? 0), $id]);
        json_out(['ok' => true]);
    }
    if ($action === 'edge_delete') {
        $pdo->prepare('DELETE FROM flow_edges WHERE id=?')->execute([$id]);
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 流程实例：发起 / 审批 / 列表 / 待办 */
if ($path === '/api/flows/run' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $insts = [];
    foreach ($pdo->query('SELECT * FROM flow_instances ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $fn = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? AND step=?'); $fn->execute([$it['flow_id'], $it['current_step']]);
        $cur = $fn->fetch(PDO::FETCH_ASSOC);
        $fl = $pdo->prepare('SELECT * FROM flow_logs WHERE instance_id=? ORDER BY id'); $fl->execute([$it['id']]);
        $it['current_node'] = $cur ? $cur['node_name'] : '';
        $it['current_role'] = $cur ? $cur['role_key'] : '';
        $it['logs'] = $fl->fetchAll(PDO::FETCH_ASSOC);
        $insts[] = $it;
    }
    json_out(['ok' => true, 'instances' => $insts]);
}
if ($path === '/api/flows/run' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $meUser = (string) ($me['username'] ?? '');
    $meRole = (string) ($me['role'] ?? '');
    if ($action === 'start') {
        /* 🔄 N1 2026-10-13 · 多表单发起（老路拍板）：走 FlowEngine::start（多表单归一+草稿态），
           替换原「路由内直插实例」——原实现不过引擎（无图校验/无 nodes[0] 推导/无 orig_biz） */
        $flowId = (int) ($d['flow_id'] ?? 0);
        if ($flowId === 0) { json_out(['ok' => false, 'error' => '请选择流程']); }
        $bizData = (array) ($d['data'] ?? []);
        $forms = (array) ($d['forms'] ?? []);
        if ($forms) { $bizData['forms'] = $forms; }
        $r = FlowEngine::start($flowId, trim((string) ($d['biz_type'] ?? '')), (int) ($d['biz_id'] ?? 0), trim((string) ($d['biz_code'] ?? '')), $bizData, $me, ['status' => (string) ($d['status'] ?? 'pending')]);
        json_out($r);
    }
    if ($action === 'approve' || $action === 'reject') {
        $iid = (int) ($d['id'] ?? 0);
        $comment = trim((string) ($d['comment'] ?? ''));
        $seal = trim((string) ($d['seal'] ?? ''));
        $source = trim((string) ($d['source'] ?? 'system'));
        /* 🚦 T4（2026-12-01）· AI 必经位：人工代签理由透传给引擎（仅 approve + 标准审批链消费）
           —— 空/过短/非 admin ⇒ AiGateService 一律拒，不在此处提前放行 */
        $overrideReason = trim((string) ($d['override_reason'] ?? ''));
        // 引擎处理（边驱动 + 权限 + 日志）
        $r = FlowEngine::run($iid, $action, $me, $comment, $seal, $source, ['override_reason' => $overrideReason]);
        json_out($r);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}

/* 🔄 N1 2026-10-13 · 流程挂接的表单清单（一对多·设计器/运行期选单用） */
if ($path === '/api/flows/forms' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $flowId = (int) ($_GET['id'] ?? 0);
    if ($flowId <= 0) { json_out(['ok' => false, 'error' => '流程 id 必填']); }
    $rows = FlowEngine::formsOf($flowId);
    if (!$rows) { json_out(['ok' => false, 'error' => '流程未挂接表单（flow_defs.form_codes 空）']); }
    json_out(['ok' => true, 'rows' => $rows]);
}

/* 🔄 N1 2026-10-13 · 保存流程挂接表单（flow_defs.form_codes 一对多·老路拍板） */
if ($path === '/api/flows/save-forms' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $flowId = (int) ($d['flow_id'] ?? 0);
    $codes = (array) ($d['form_codes'] ?? []);
    if ($flowId <= 0) { json_out(['ok' => false, 'error' => 'flow_id 必填']); }
    $pdo = Database::pdo();
    /* 校验：只留真实存在的表单 code（防脏值·禁手输） */
    $clean = [];
    foreach ($codes as $c) {
        $c = trim((string) $c);
        if ($c === '') { continue; }
        $st = $pdo->prepare('SELECT COUNT(*) FROM form_defs WHERE code=?');
        $st->execute([$c]);
        if ((int) $st->fetchColumn() === 1) { $clean[] = $c; }
    }
    $st = $pdo->prepare('UPDATE flow_defs SET form_codes=?, updated_at=? WHERE id=?');
    $st->execute([json_encode(array_values(array_unique($clean)), JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $flowId]);
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('flows', 'form_codes', $flowId, '流程挂接表单变更（' . count($clean) . ' 张·操作人 ' . (string) ($me['username'] ?? '?') . '）', ['module' => 'flow', 'sensitivity' => 'normal']);
    } catch (Throwable $eL) { }
    json_out(['ok' => true, 'count' => count($clean), 'form_codes' => $clean]);
}

/* 流程图加载（G1：编排器/管理台用，含节点+边+旧线性转换标记） */
if ($path === '/api/flows/graph' && $method === 'GET') {    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $flowId = (int) ($_GET['id'] ?? 0);
    $graph = FlowEngine::load($flowId);
    if (!$graph) { json_out(['ok' => false, 'error' => '流程不存在']); }
    json_out(['ok' => true, 'flow' => $graph['flow'], 'nodes' => $graph['nodes'], 'edges' => $graph['edges'], 'legacy' => $graph['legacy']]);
}

/* G2 整图保存（事务：edges 重建 + nodes 按 id 更新/新增/安全删除 + 可达性校验） */
if ($path === '/api/flows/save-graph' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $flowId = (int) ($d['flow_id'] ?? 0);
    $nodes = is_array($d['nodes'] ?? null) ? $d['nodes'] : [];
    $edges = is_array($d['edges'] ?? null) ? $d['edges'] : [];
    $name = trim((string) ($d['name'] ?? ''));
    $startId = (int) ($d['start_id'] ?? -1);
    $endId = (int) ($d['end_id'] ?? -2);
    if ($flowId === 0) { json_out(['ok' => false, 'error' => '缺少流程 ID']); }
    $pdo = Database::pdo();
    // 流程名更新（新流程先建）
    if ($flowId < 0) {
        $pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
            ->execute([$name !== '' ? $name : '未命名流程', 'form', '可视化编排', (string) ($me['username'] ?? ''), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $flowId = (int) $pdo->lastInsertId();
    } elseif ($name !== '') {
        $pdo->prepare('UPDATE flow_defs SET name=?,updated_at=? WHERE id=?')->execute([$name, date('Y-m-d H:i:s'), $flowId]);
    }
    // 虚拟 start/end 节点不入库（仅用于画布），先记录其 id 与真实节点的关系
    $realNodes = array_values(array_filter($nodes, fn($n) => (int) ($n['id'] ?? 0) !== $startId && (int) ($n['id'] ?? 0) !== $endId));
    $virtual = array_values(array_filter($nodes, fn($n) => (int) ($n['id'] ?? 0) === $startId || (int) ($n['id'] ?? 0) === $endId));
    // 可达性校验（用真实节点图 + 虚拟起点补边；新节点负 id 暂用 -1000+i 占位）
    $tmpMap = [];
    $tmpId = -1000;
    foreach ($realNodes as $rn) { $tmpMap[(int) ($rn['id'] ?? 0)] = $tmpId++; }
    $vgNodes = array_map(fn($rn) => ['id' => $tmpMap[(int) ($rn['id'] ?? 0)] ?? (int) ($rn['id'] ?? 0), 'node_name' => (string) ($rn['node_name'] ?? '')], $realNodes);
    $vgEdges = [];
    foreach ($edges as $e) {
        $f = (int) ($e['from_node'] ?? 0); $t = (int) ($e['to_node'] ?? 0);
        if ($f === $startId) { $f = -1; } elseif ($f === $endId) { $f = 0; } else { $f = $tmpMap[$f] ?? $f; }
        if ($t === $startId) { $t = -1; } elseif ($t === $endId) { $t = 0; } else { $t = $tmpMap[$t] ?? $t; }
        $vgEdges[] = ['from_node' => $f, 'to_node' => $t, 'condition_json' => (string) ($e['condition_json'] ?? '')];
    }
    $vg = FlowEngine::validateGraph($vgNodes, $vgEdges);
    if (!$vg['ok']) { json_out(['ok' => false, 'error' => '流程图校验失败：' . implode('；', $vg['errors'])]); }
    /* 🔒 B-3 M5（②环 v3 §3.4 · 填无漏实施 2026-09-16）· 甲型装配缺失：装配校验
       —— 配置动作、非开发动作（B.10.2）；approve 节点 assignees 为空 ⇒ 必须显式确认才可保存（fail-closed，写在事务之前）。
       判据：不带 confirm_empty_assignees=1 保存含空审批人的 approve 节点 ⇒ ok:false + need_confirm + 列出节点名。
       证伪：空审批人 approve 节点在无确认下保存成功 ⇒ 本修法无效。
       ⚠️ 存量 10 行（全表口径）/ 7 行（启用流程口径）【不补数据】（B.10.1/B.10.4：不给垃圾数据转正）。 */
    $__emptyApprove = [];
    foreach ($realNodes as $__rn) {
        if ((string) ($__rn['node_type'] ?? '') !== 'approve') { continue; }
        $__as = $__rn['assignees'] ?? null;
        $__isEmpty = is_array($__as) ? (count($__as) === 0) : in_array(trim((string) $__as), ['', '[]'], true);
        if ($__isEmpty) { $__emptyApprove[] = (string) ($__rn['node_name'] ?? ('节点#' . (int) ($__rn['id'] ?? 0))); }
    }
    if ($__emptyApprove && (string) ($d['confirm_empty_assignees'] ?? '') !== '1') {
        /* 🔒 补偿动作（自查发现）：新流程的 flow_def 在本校验【之前】已创建（L240）⇒
           校验未过时必须回收，否则「驳回却留孤儿流程」= 脏件（判据：拒绝后 flow_defs 计数不增）。 */
        if ((int) ($d['flow_id'] ?? 0) < 0) {
            try { $pdo->prepare('DELETE FROM flow_defs WHERE id=?')->execute([$flowId]); } catch (Throwable $e) { /* 回收失败不阻断报错 */ }
        }
        json_out(['ok' => false, 'need_confirm' => true, 'empty_nodes' => $__emptyApprove,
            'error' => '以下审批节点未配置审批人：' . implode('、', $__emptyApprove) . ' —— 保存后该节点无法流转（引擎会显式告警，只能由管理员转签）。确认仍要保存吗？']);
    }
    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        // 1. 现有节点：不在提交里的删除（若被进行中实例引用则拒绝）
        $existing = $pdo->prepare('SELECT id FROM flow_nodes WHERE flow_id=?'); $existing->execute([$flowId]);
        $haveIds = [];
        foreach ($nodes as $n) { $id = (int) ($n['id'] ?? 0); if ($id > 0) { $haveIds[$id] = true; } }
        foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $oldId) {
            if (!isset($haveIds[(int) $oldId])) {
                $inst = $pdo->prepare('SELECT COUNT(*) FROM flow_instances WHERE flow_id=? AND status="pending" AND current_step=(SELECT step FROM flow_nodes WHERE id=?)');
                $inst->execute([$flowId, (int) $oldId]);
                if ((int) $inst->fetchColumn() > 0) {
                    $pdo->rollBack();
                    json_out(['ok' => false, 'error' => '节点 #' . $oldId . ' 有进行中实例，不能删除']);
                }
                $pdo->prepare('DELETE FROM flow_nodes WHERE id=?')->execute([(int) $oldId]);
            }
        }
        // 2. 保存节点（start_id/end_id 虚拟跳过；其他 id<0 视为新增 INSERT；id>0 更新）
        $idMap = [];
        $upd = $pdo->prepare('UPDATE flow_nodes SET step=?,role_key=?,node_name=?,node_type=?,mode=?,assignees=?,timeout_hours=?,x=?,y=?,api_config=?,skip_rules=?,agent_mode=?,edit_fields=?,readonly_fields=?,hidden_fields=?,node_script=?,ai_kit=?,form_code=?,human_owner=? WHERE id=?');
        $ins = $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,node_type,mode,assignees,timeout_hours,x,y,api_config,skip_rules,agent_mode,edit_fields,readonly_fields,hidden_fields,node_script,ai_kit,form_code,human_owner,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stepCounter = 1;
        foreach ($nodes as $n) {
            $id = (int) ($n['id'] ?? 0);
            if ($id === $startId || $id === $endId) { continue; } // 虚拟 start/end 不入库
            $assignees = is_array($n['assignees'] ?? null) ? json_encode($n['assignees'], JSON_UNESCAPED_UNICODE) : (string) ($n['assignees'] ?? '');
            $apiCfg = is_array($n['api_config'] ?? null) ? json_encode($n['api_config'], JSON_UNESCAPED_UNICODE) : (string) ($n['api_config'] ?? '');
            $skipRules = is_array($n['skip_rules'] ?? null) ? json_encode($n['skip_rules'], JSON_UNESCAPED_UNICODE) : (string) ($n['skip_rules'] ?? '');
            $editF = (string) ($n['edit_fields'] ?? '');
            $roF = (string) ($n['readonly_fields'] ?? '');
            $hideF = (string) ($n['hidden_fields'] ?? '');
            $nodeScript = (string) ($n['node_script'] ?? '');
            $aiKit = is_array($n['ai_kit'] ?? null) ? json_encode($n['ai_kit'], JSON_UNESCAPED_UNICODE) : (string) ($n['ai_kit'] ?? '');
            $formCode = (string) ($n['form_code'] ?? '');
            $humanOwner = (string) ($n['human_owner'] ?? '');   /* 🧑‍💼 纠偏①：agent 节点人工责任人（问责主体） */
            $roleKey = (string) ($n['role_key'] ?? '');
            if ($roleKey === '' && ($n['node_type'] ?? '') === 'approve') { $roleKey = 'reviewer'; }
            if ($id > 0) {
                $upd->execute([(int) ($n['step'] ?? $stepCounter), $roleKey, (string) ($n['node_name'] ?? '节点'), (string) ($n['node_type'] ?? 'approve'), (string) ($n['mode'] ?? 'single'), $assignees, (int) ($n['timeout_hours'] ?? 0), (int) ($n['x'] ?? 0), (int) ($n['y'] ?? 0), $apiCfg, $skipRules, (string) ($n['agent_mode'] ?? 'suggest'), $editF, $roF, $hideF, $nodeScript, $aiKit, $formCode, $humanOwner, $id]);
                $idMap[$id] = $id;
            } else {
                $ins->execute([$flowId, (int) ($n['step'] ?? $stepCounter), $roleKey, (string) ($n['node_name'] ?? '节点'), (string) ($n['node_type'] ?? 'approve'), (string) ($n['mode'] ?? 'single'), $assignees, (int) ($n['timeout_hours'] ?? 0), (int) ($n['x'] ?? 0), (int) ($n['y'] ?? 0), $apiCfg, $skipRules, (string) ($n['agent_mode'] ?? 'suggest'), $editF, $roF, $hideF, $nodeScript, $aiKit, $formCode, $humanOwner, $now]);
                $idMap[$id] = (int) $pdo->lastInsertId();
            }
            $stepCounter++;
        }
        // 3. 边重建（先删后插；start_id→-1 起点 / end_id→0 终点）
        $pdo->prepare('DELETE FROM flow_edges WHERE flow_id=?')->execute([$flowId]);
        $insE = $pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)');
        foreach ($edges as $e) {
            $f = (int) ($e['from_node'] ?? -1);
            $t = (int) ($e['to_node'] ?? 0);
            if ($f === $startId) { $f = -1; } elseif ($f === $endId) { $f = 0; }
            if ($t === $startId) { $t = -1; } elseif ($t === $endId) { $t = 0; }
            $f = $idMap[$f] ?? $f; // 新增节点（负 id）→ 真实 DB id
            $t = $idMap[$t] ?? $t;
            $cond = is_array($e['condition'] ?? null) ? json_encode($e['condition'], JSON_UNESCAPED_UNICODE) : (string) ($e['condition_json'] ?? '');
            $insE->execute([$flowId, $f, $t, $cond, (int) ($e['priority'] ?? 0), $now]);
        }
        $pdo->commit();
        /* ⚠️ T26（2026-10-27）：保存期体检 —— 审批节点没配审批人 ⇒ 运行时"发起后批不了"
           （实测 flow#369 三节点 assignees 全空：有人收到待办，点审批却被 fail-closed 拒绝）。
           这里只**告警不阻断**（历史流程可能故意留空），但把结果回给前端并留痕。 */
        $warn = [];
        try {
            foreach ($pdo->query("SELECT step,node_name,COALESCE(assignees,'') a,COALESCE(node_type,'approve') t FROM flow_nodes WHERE flow_id=" . (int)$flowId . " ORDER BY step")->fetchAll(PDO::FETCH_ASSOC) as $n) {
                if (!in_array($n['t'], ['approve', ''], true)) continue;
                $asg = json_decode((string)$n['a'], true);
                if (!is_array($asg) || !$asg) $warn[] = '第' . (int)$n['step'] . '步「' . $n['node_name'] . '」未配置审批人（发起后无法审批）';
            }
            if ($warn) {
                $pdo->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([(string)($me['username'] ?? ''), 'flow_design_warning', 'flow', 'flow_def', (int)$flowId, mb_substr(implode('；', $warn), 0, 300), date('Y-m-d H:i:s')]);
            }
        } catch (Throwable $e) { /* 体检失败不影响保存 */ }
        json_out(['ok' => true, 'flow_id' => $flowId, 'nodes' => count($realNodes), 'edges' => count($edges), 'warnings' => $warn]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => '保存失败：' . $e->getMessage()]);
    }
}

/* 实例详情（管理台/页面用） */
if ($path === '/api/flows/detail' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $r = FlowEngine::detail((int) ($_GET['id'] ?? 0));
    json_out($r ? ['ok' => true, 'instance' => $r] : ['ok' => false, 'error' => '实例不存在']);
}

/* G3 超时催办（扫描 pending 超时节点 → AlertPusher） */
if ($path === '/api/flows/remind' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'remind' => FlowEngine::remindOverdue()]);
}

/* G3 归档知识库（流程结束 → 语料） */
if ($path === '/api/flows/archive' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(FlowEngine::archiveToKb((int) ($d['id'] ?? 0)));
}

/* G3 补充证据：流程中上传材料（图片/文档）→ 存 uploads + 审批日志留痕 */
if ($path === '/api/flows/evidence' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $iid = (int) ($_POST['instance_id'] ?? 0);
    if ($iid === 0 || empty($_FILES['file']['tmp_name'])) { json_out(['ok' => false, 'error' => '缺少实例或文件']); }
    $dir = __DIR__ . '/../uploads/evidence';
    if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
    $ext = strtolower(pathinfo((string) $_FILES['file']['name'], PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt'];
    if (!in_array($ext, $allowed, true)) { json_out(['ok' => false, 'error' => '不支持的文件类型：' . $ext]); }
    $name = 'ev_' . $iid . '_' . time() . '_' . preg_replace('/[^A-Za-z0-9_\-\x{4e00}-\x{9fa5}]/u', '_', basename((string) $_FILES['file']['name']));
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/' . $name)) { json_out(['ok' => false, 'error' => '保存失败']); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT current_step FROM flow_instances WHERE id=?'); $st->execute([$iid]);
    $step = (int) ($st->fetchColumn() ?: 0);
    $pdo->prepare('INSERT INTO flow_logs (instance_id,step,role_key,actor,action,comment,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$iid, $step, '', (string) ($me['username'] ?? ''), 'evidence', '补充证据：' . basename((string) $_FILES['file']['name']) . '（/uploads/evidence/' . $name . '）', $now]);
    json_out(['ok' => true, 'file' => $name, 'url' => '/uploads/evidence/' . $name]);
}

/* ═══════════════ G4 管理台 API ═══════════════ */

/* 我的待办（按当前用户聚合） */
if ($path === '/api/flows/todo' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'items' => FlowEngine::todoList((string) ($me['username'] ?? ''))]);
}

/* 实例监控（全部实例 + 超时标红） */
if ($path === '/api/flows/monitor' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'items' => FlowEngine::monitor((string) ($me['username'] ?? ''))]);
}

/* 流程统计 */
if ($path === '/api/flows/stats' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'stats' => FlowEngine::stats()]);
}

/* 节点移交（请假/离职批量转办：from → to） */
if ($path === '/api/flows/transfer' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $from = trim((string) ($d['from'] ?? ''));
    $to = trim((string) ($d['to'] ?? ''));
    $reason = trim((string) ($d['reason'] ?? ''));
    if ($from === '' || $to === '') { json_out(['ok' => false, 'error' => '移交人与接收人必填']); }
    $st = $pdo->prepare('SELECT COUNT(*) FROM portal_users WHERE username=?'); $st->execute([$to]);
    if ((int) $st->fetchColumn() === 0) { json_out(['ok' => false, 'error' => '接收人不存在：' . $to]); }
    $r = FlowEngine::transfer($from, $to, (string) ($me['username'] ?? 'admin'), $reason);
    json_out($r);
}

/* 流程启停（N2 2026-10-13：支持显式 enabled 值 + 回传新态·供流程中心台账按钮） */
if ($path === '/api/flows/toggle' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) {   /* 🔒 P5：放开 developer（原 admin-only） */ json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $fid = (int) ($d['id'] ?? 0);
    if ($fid <= 0) { json_out(['ok' => false, 'error' => '缺少流程 ID']); }
    $pdo = Database::pdo();
    $cur = $pdo->prepare('SELECT enabled FROM flow_defs WHERE id=?'); $cur->execute([$fid]);
    $old = (int) $cur->fetchColumn();
    $new = isset($d['enabled']) ? (int) (!empty($d['enabled']) ? 1 : 0) : (1 - $old);   // 未显式给 → 翻转
    $pdo->prepare('UPDATE flow_defs SET enabled=?, updated_at=? WHERE id=?')->execute([$new, date('Y-m-d H:i:s'), $fid]);
    json_out(['ok' => true, 'enabled' => $new]);
}

/* 克隆流程（定义+节点+边） */
if ($path === '/api/flows/clone' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $fid = (int) ($d['id'] ?? 0);
    if ($fid === 0) { json_out(['ok' => false, 'error' => '缺少流程 ID']); }
    $pdo->beginTransaction();
    $f = $pdo->prepare('SELECT * FROM flow_defs WHERE id=?'); $f->execute([$fid]);
    $src = $f->fetch(PDO::FETCH_ASSOC);
    if (!$src) { $pdo->rollBack(); json_out(['ok' => false, 'error' => '流程不存在']); }
    $now = date('Y-m-d H:i:s');
    /* N2 2026-10-13 · 克隆升级：自定义名 + 继承 form_codes(N1) + 新流程=draft 态（人确认后发布·AI 只出草案同构纪律） */
    $newName = trim((string) ($d['name'] ?? '')) ?: ((string) $src['name'] . ' 副本');
    $srcForms = json_decode((string) ($src['form_codes'] ?? '[]'), true) ?: [];
    $pdo->prepare('INSERT INTO flow_defs (name,biz_type,description,enabled,created_by,created_at,updated_at,form_codes,flow_kind,status,version) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$newName, (string) $src['biz_type'], (string) $src['description'], 0, (string) ($me['username'] ?? ''), $now, $now,
            json_encode($srcForms, JSON_UNESCAPED_UNICODE), (string) ($src['flow_kind'] ?? 'basic'), 'draft', 1]);
    $newId = (int) $pdo->lastInsertId();
    $map = [];
    $ns = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=?'); $ns->execute([$fid]);
    foreach ($ns->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $pdo->prepare('INSERT INTO flow_nodes (flow_id,step,role_key,node_name,note,created_at,node_type,mode,assignees,timeout_hours,x,y,api_config,skip_rules,agent_mode,node_script,ai_kit,edit_fields,readonly_fields,hidden_fields) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$newId, (int) $n['step'], (string) $n['role_key'], (string) $n['node_name'], (string) ($n['note'] ?? ''), $now, (string) ($n['node_type'] ?? 'approve'), (string) ($n['mode'] ?? 'single'), (string) ($n['assignees'] ?? ''), (int) ($n['timeout_hours'] ?? 0), (int) ($n['x'] ?? 0), (int) ($n['y'] ?? 0), (string) ($n['api_config'] ?? ''), (string) ($n['skip_rules'] ?? ''), (string) ($n['agent_mode'] ?? 'suggest'), (string) ($n['node_script'] ?? ''), (string) ($n['ai_kit'] ?? ''), (string) ($n['edit_fields'] ?? ''), (string) ($n['readonly_fields'] ?? ''), (string) ($n['hidden_fields'] ?? '')]);
        $map[(int) $n['id']] = (int) $pdo->lastInsertId();
    }
    foreach ($pdo->query('SELECT * FROM flow_edges WHERE flow_id=' . $fid)->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $f = (int) $e['from_node']; $t = (int) $e['to_node'];
        $pdo->prepare('INSERT INTO flow_edges (flow_id,from_node,to_node,condition_json,priority,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$newId, $f < 0 ? $f : ($map[$f] ?? $f), $t <= 0 ? $t : ($map[$t] ?? $t), (string) ($e['condition_json'] ?? ''), (int) ($e['priority'] ?? 0), $now]);
    }
    $pdo->commit();
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('flows', 'clone', $newId, '克隆流程：源#' . $fid . ' → 新#' . $newId . '「' . $newName . '」（draft·表单挂接 ' . count($srcForms) . ' 张继承）', ['module' => 'flow', 'sensitivity' => 'normal']);
    } catch (Throwable $eL) { }
    json_out(['ok' => true, 'flow_id' => $newId, 'id' => $newId, 'name' => $newName, 'design_url' => '/flow-designer.php?fid=' . $newId]);
}

/* ═══ 2026-12-01 AI 决策自动审批闸门配置（默认全关 · admin/developer 才可改） ═══
   设计：总闸 + 节点白名单 + 样本/一致率门槛 + 改判熔断，判定逻辑全在 FlowAutoApproveService。
   读端点仅登录可见；写端点沿用 DesignAccess（admin/developer），不新造权限码。 */
if (strpos($path, '/api/flows/auto-approve/') === 0) {
    require_once __DIR__ . '/../core/FlowAutoApproveService.php';
    $meAA = currentUser();
    if (!$meAA) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $aaIn = $method === 'POST' ? (json_decode((string) file_get_contents('php://input'), true) ?: []) : $_GET;
    if ($method === 'GET' && $path === '/api/flows/auto-approve/overview') {
        json_out(FlowAutoApproveService::overview());
    }
    if ($method === 'GET' && $path === '/api/flows/auto-approve/decisions') {
        json_out(FlowAutoApproveService::decisions((int) ($aaIn['node_id'] ?? 0), (int) ($aaIn['limit'] ?? 50)));
    }
    if ($method === 'GET' && $path === '/api/flows/auto-approve/preview') {
        $nid = (int) ($aaIn['node_id'] ?? 0);
        $lvl = (string) ($aaIn['level'] ?? 'green');
        json_out(FlowAutoApproveService::isAutoAllowed($nid, $lvl));
    }
    if ($method === 'POST') {
        if (!DesignAccess::can($meAA)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员/-developer 可配置自动审批']]); }
        $actor = (string) ($meAA['username'] ?? 'unknown');
        if ($path === '/api/flows/auto-approve/global') {
            $on = !empty($aaIn['enabled']);
            json_out(['ok' => FlowAutoApproveService::setGlobal($on, $actor), 'config' => FlowAutoApproveService::config()]);
        }
        if ($path === '/api/flows/auto-approve/node') {
            $nid = (int) ($aaIn['node_id'] ?? 0);
            if ($nid <= 0) { json_out(['ok' => false, 'error' => 'node_id 必填']); }
            $on = !empty($aaIn['enabled']);
            json_out(['ok' => FlowAutoApproveService::setNode($nid, $on, $actor),
                'node_id' => $nid, 'enabled' => $on, 'preview' => FlowAutoApproveService::stats($nid)]);
        }
    }
    json_out(['ok' => false, 'error' => '未知自动审批配置端点']);
}

/* ==================== 🚦 T9 · AI 预审稳定性（只读 · admin） ====================
   归属：烛照微（决策智能席）· 2026-12-01 · task-17「T9 稳定性观测」。
   目的：回答「同一单据多次预审，AI 结论到底稳不稳」——这是把开关
        sys_config.ai_gate_standard_approval 从 0 翻到 1 的前置判据（门槛：同单一致率 ≥90%）。
   契约：
     · **只读** —— 全部 SELECT：不建表、不写行、不 checkpoint（GET 无副作用铁律）。
     · 鉴权复用既有 isAdmin()（不新造判定）；未登录 NOAUTH / 非管理员 DENY。
     · 100% prepared statement：无任何变量拼接进 SQL（排序键用两段常量 SQL 二选一）。
     · 口径（关键取舍，避免"看起来稳"的假象）：
       - 分析单元 = flow_instance_id；**排除 verdict='skipped'**：
         T8 采样未命中 = 根本没让 AI 判，不是一种 AI 结论；把 skipped 计入一致率会系统性虚高。
         skipped 单独报 skipped_rate（分母=窗口内全部预审尝试）。
       - 众数占比 = 组内出现最多的 verdict 次数 / 组内**真判**次数；
         agreement_rate = 合格实例 Σ(众数次数) / Σ(真判次数) —— 即"逐实例众数占比再加权"（按次数加权）。
       - min_runs（默认 2）针对**真判次数**：1 次真判 + N 次 skipped 的实例不算"重复预审"。
       - days 窗口按 created_at；gate_seq 序 = 写入时快照（迁移未跑时回退 id 序）。
     · 参数：?days=7&min_runs=2（days 收敛 1~90；min_runs 收敛 2~50）
     · ⚠️ 口径局限（本端点如实暴露、不掩盖）：同一 flow_instance_id 的多次预审可能来自
       **不同审批节点**（流程每推进一个节点就预审一次）——样例里带 node_ids 供区分；
       严格"同节点重跑"的一致率需要按 (instance_id, node_id) 分组（下一轮增强，非本期口径）。
     · 返回：ok / engine / window / basis / totals / instances / agreement_rate /
             unknown_rate / block_rate / pass_rate / warn_rate / skipped_rate /
             avg_latency_ms / by_verdict / by_model / sample_instances / note
   ---------------------------------------------------------------------------- */
if ($path === '/api/ai/gate/stability' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }

    $days = (int) ($_GET['days'] ?? 7);
    if ($days < 1) { $days = 1; }
    if ($days > 90) { $days = 90; }
    $minRuns = (int) ($_GET['min_runs'] ?? 2);
    if ($minRuns < 2) { $minRuns = 2; }
    if ($minRuns > 50) { $minRuns = 50; }
    $since = date('Y-m-d H:i:s', time() - $days * 86400);
    $engine = basename(dirname(__DIR__));

    $pdo = Database::pdo();
    $hasTable = false;
    try {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='ai_gate_log'");
        $chk->execute();
        $hasTable = (int) $chk->fetchColumn() > 0;
        $chk->closeCursor();
    } catch (Throwable $e) {
        $hasTable = false;
    }

    $empty = [
        'ok' => true, 'engine' => $engine, 'days' => $days, 'since' => $since, 'min_runs' => $minRuns,
        'basis' => 'per_instance_mode_share_excl_skipped',
        'totals' => ['runs_all' => 0, 'runs_judged' => 0, 'runs_skipped' => 0, 'instances_seen' => 0, 'instances_judged_ge_min' => 0],
        'instances' => 0, 'agreement_rate' => null,
        'unknown_rate' => null, 'block_rate' => null, 'pass_rate' => null, 'warn_rate' => null, 'skipped_rate' => null,
        'avg_latency_ms' => null, 'by_verdict' => [], 'by_model' => [], 'sample_instances' => [],
        'sample_limit' => 20, 'sample_instances_returned' => 0, 'sample_instances_total' => 0,
        'note' => 'ai_gate_log 暂无记录：开关=0 + 采样 10%，需真实审批按同单多次预审判定；本端点口径已就绪',
    ];
    if (!$hasTable) {
        $empty['note'] = 'ai_gate_log 表不存在（未跑 T4 建表脚本），无法计算一致率';
        json_out($empty);
    }

    /* gate_seq 列存在性：迁移未跑时回退「id 序」（note 注明，避免误读序号语义） */
    $hasSeq = false;
    try {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM pragma_table_info('ai_gate_log') WHERE name='gate_seq'");
        $chk->execute();
        $hasSeq = (int) $chk->fetchColumn() > 0;
        $chk->closeCursor();
    } catch (Throwable $e) {
        $hasSeq = false;
    }

    /* 单条 SELECT 取窗口内全部预审尝试（两段常量 SQL 二选一，不做字符串拼接） */
    $sqlSeq = 'SELECT id, flow_instance_id, node_id, verdict, latency_ms, model, created_at, gate_seq FROM ai_gate_log WHERE created_at >= ? ORDER BY flow_instance_id, gate_seq, id';
    $sqlId  = 'SELECT id, flow_instance_id, node_id, verdict, latency_ms, model, created_at, id AS gate_seq FROM ai_gate_log WHERE created_at >= ? ORDER BY flow_instance_id, id';
    $st = $pdo->prepare($hasSeq ? $sqlSeq : $sqlId);
    $st->execute([$since]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $st->closeCursor();

    $VALID = ['pass', 'warn', 'block', 'unknown', 'skipped'];
    $byVerdict = array_fill_keys($VALID, 0);
    $groups = [];
    $byModel = [];
    $runsJudged = 0;
    $runsSkipped = 0;

    foreach ($rows as $r) {
        $v = strtolower(trim((string) ($r['verdict'] ?? '')));
        if (!in_array($v, $VALID, true)) { $v = 'unknown'; }   /* 脏值归 unknown，不静默丢弃 */
        $byVerdict[$v]++;
        $iid = (int) ($r['flow_instance_id'] ?? 0);
        $lat = (int) ($r['latency_ms'] ?? 0);
        $at = (string) ($r['created_at'] ?? '');

        if (!isset($groups[$iid])) {
            $groups[$iid] = [
                'instance_id' => $iid, 'counts' => [], 'judged' => 0, 'seq' => [], 'gate_seq' => [],
                'lat_sum' => 0, 'lat_n' => 0, 'first_at' => $at, 'last_at' => $at,
            ];
        }
        $groups[$iid]['seq'][] = $v;
        $groups[$iid]['gate_seq'][] = (int) ($r['gate_seq'] ?? 0);
        $nodes = (array) ($groups[$iid]['node_ids'] ?? []);
        $nid = (int) ($r['node_id'] ?? 0);
        if (!in_array($nid, $nodes, true)) { $nodes[] = $nid; }
        $groups[$iid]['node_ids'] = $nodes;
        if ($at !== '' && ($groups[$iid]['first_at'] === '' || $at < $groups[$iid]['first_at'])) { $groups[$iid]['first_at'] = $at; }
        if ($at !== '' && $at > $groups[$iid]['last_at']) { $groups[$iid]['last_at'] = $at; }

        if ($v === 'skipped') {
            $runsSkipped++;
            continue;   /* skipped 不进一致率分母（没调模型，不是 AI 结论） */
        }
        $runsJudged++;
        $groups[$iid]['judged']++;
        $groups[$iid]['counts'][$v] = ($groups[$iid]['counts'][$v] ?? 0) + 1;
        if ($lat > 0) {
            $groups[$iid]['lat_sum'] += $lat;
            $groups[$iid]['lat_n']++;
        }
        $mk = (string) ($r['model'] ?? '');
        if ($mk === '') { $mk = '(unknown)'; }
        if (!isset($byModel[$mk])) {
            $byModel[$mk] = ['model' => $mk, 'runs' => 0, 'pass' => 0, 'warn' => 0, 'block' => 0, 'unknown' => 0];
        }
        $byModel[$mk]['runs']++;
        $byModel[$mk][$v] = ($byModel[$mk][$v] ?? 0) + 1;
    }

    /* 合格实例（真判次数 ≥ min_runs）：逐实例众数占比，再按次数加权汇总 */
    $qual = 0;
    $qJudged = 0;
    $qMode = 0;
    $qCounts = ['pass' => 0, 'warn' => 0, 'block' => 0, 'unknown' => 0];
    $qLatSum = 0;
    $qLatN = 0;
    $samples = [];
    foreach ($groups as $g) {
        if ((int) $g['judged'] < $minRuns) { continue; }
        $qual++;
        $qJudged += (int) $g['judged'];
        $mode = '';
        $modeCnt = 0;
        /* $g['counts'] 按首次出现顺序 ⇒ 同票时取"先出现"的 verdict（确定性，不随机） */
        foreach ($g['counts'] as $v => $c) {
            if ((int) $c > $modeCnt) { $modeCnt = (int) $c; $mode = (string) $v; }
            if (isset($qCounts[$v])) { $qCounts[$v] += (int) $c; }
        }
        $qMode += $modeCnt;
        if ((int) $g['lat_n'] > 0) { $qLatSum += (int) $g['lat_sum']; $qLatN += (int) $g['lat_n']; }
        $samples[] = [
            'instance_id' => (int) $g['instance_id'],
            'gate_seq' => $g['gate_seq'],
            'seq' => $g['seq'],
            /* 注意：同一实例的多次预审可能来自**不同节点**（流程推进每节点都会预审一次），
               node_ids 用于区分"同节点重跑"与"跨节点各判一次"，避免把跨节点各一次误读为不稳定 */
            'node_ids' => array_values((array) ($g['node_ids'] ?? [])),
            'judged_runs' => (int) $g['judged'],
            'mode' => $mode,
            'mode_count' => $modeCnt,
            'mode_share' => (int) $g['judged'] > 0 ? round($modeCnt / (int) $g['judged'], 4) : null,
            'verdict_counts' => $g['counts'],
            'avg_latency_ms' => (int) $g['lat_n'] > 0 ? (int) round((int) $g['lat_sum'] / (int) $g['lat_n']) : null,
            'first_at' => $g['first_at'],
            'last_at' => $g['last_at'],
        ];
    }
    /* 明细排序：真判次数多的在前，其次实例号升序（最多 20 条） */
    usort($samples, function ($a, $b) {
        if ($a['judged_runs'] !== $b['judged_runs']) { return $b['judged_runs'] <=> $a['judged_runs']; }
        return $a['instance_id'] <=> $b['instance_id'];
    });
    $sampleTotal = count($samples);
    $samples = array_slice($samples, 0, 20);

    /* by_model 按真判次数降序 */
    $byModel = array_values($byModel);
    usort($byModel, function ($a, $b) { return $b['runs'] <=> $a['runs']; });

    $runsAll = count($rows);
    $note = $hasSeq ? '' : 'ai_gate_log 缺 gate_seq 列（未跑 T9 迁移），本次序号回退按 id 序，可能与真实重跑次序不符';
    if ($qual === 0) {
        $note = ($note !== '' ? $note . '；' : '') . '窗口内没有「同一单据真判 ≥' . $minRuns . ' 次」的实例，一致率不可算（不编数）';
    }

    json_out([
        'ok' => true,
        'engine' => $engine,
        'days' => $days,
        'since' => $since,
        'min_runs' => $minRuns,
        'basis' => 'per_instance_mode_share_excl_skipped',
        'totals' => [
            'runs_all' => $runsAll,
            'runs_judged' => $runsJudged,
            'runs_skipped' => $runsSkipped,
            'instances_seen' => count($groups),
            'instances_judged_ge_min' => $qual,
        ],
        'instances' => $qual,
        'agreement_rate' => $qJudged > 0 ? round($qMode / $qJudged, 4) : null,
        'unknown_rate' => $qJudged > 0 ? round(($qCounts['unknown'] ?? 0) / $qJudged, 4) : null,
        'block_rate' => $qJudged > 0 ? round(($qCounts['block'] ?? 0) / $qJudged, 4) : null,
        'pass_rate' => $qJudged > 0 ? round(($qCounts['pass'] ?? 0) / $qJudged, 4) : null,
        'warn_rate' => $qJudged > 0 ? round(($qCounts['warn'] ?? 0) / $qJudged, 4) : null,
        'skipped_rate' => $runsAll > 0 ? round($runsSkipped / $runsAll, 4) : null,
        'avg_latency_ms' => $qLatN > 0 ? (int) round($qLatSum / $qLatN) : null,
        'by_verdict' => $byVerdict,
        'by_model' => $byModel,
        'sample_instances' => $samples,
        'sample_limit' => 20,
        'sample_instances_returned' => count($samples),
        'sample_instances_total' => $sampleTotal,
        'note' => $note,
    ]);
}
