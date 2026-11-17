<?php
require_once __DIR__ . '/../core/AppCode.php'; /* P2 编码校验（2026-08-18） */
/* ═══════════════ 🔒 S1（填无漏 2026-09-16）· 实体驱动的【页签视图候选发现】 ═══════════════
   老路 2026-09-16 清单（可挂项）：实体列表 list ／ 实体表单增加 form ／ 流程状态 flow ／ 查询报表 report
       ／ 打印模版 print ／ 图表趋势 chart ／ AI 洞察 ai ／ 实体知识库 kb ／ 血缘·知识图谱 lineage ／ 外部链接 url
       （＋特殊功能特殊开发 ⇒ url 通道）
   口径：候选项一律【可溯源】（带 source 与 mount：表单 code／flow_id／report_id／agent_code）；
        available=false 表示"该实体暂无此产物/暂不可用"，仍返回以便向导给出引导（不是静默省略）。
   判据：库中该实体的每类产物都在候选中出现且 source 可逐条核对；
   证伪：库中存在该实体的某类产物却不在候选里 ⇒ 本端点无效。 */
if ($path === '/api/appframe/candidates' && $method === 'GET') {
    require_once __DIR__ . '/../core/DesignAccess.php';
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $entity = trim((string) ($_GET['entity'] ?? ''));
    if ($entity === '') { json_out(['ok' => false, 'error' => '缺少实体（?entity=）']); }
    $pdo = Database::pdo();
    $out = [];
    $st = $pdo->prepare('SELECT code, name, flow_id, print_config, enabled, published FROM form_defs WHERE entity=? ORDER BY id');
    $st->execute([$entity]);
    $forms = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($forms as $f2) {
        /* 🔒 N3：未启用/未发布的表单如实标 available=false + reason（候选仍返回，可溯源原则不变） */
        $fOn = ((int) $f2['enabled'] === 1);
        $fPub = ((int) ($f2['published'] ?? 0) === 1);
        $fAvail = $fOn && $fPub;
        $fReason = $fAvail ? '' : ($fOn ? '表单未发布（draft 态）' : '表单未启用');
        $out[] = ['ftype' => 'list', 'label' => '📋 ' . $f2['name'] . '（列表）', 'mount' => (string) $f2['code'], 'name' => (string) $f2['name'], 'info' => ['view' => 'list'], 'available' => $fAvail, 'reason' => $fReason, 'count' => 1, 'source' => 'form_defs:' . $f2['code']];
        $out[] = ['ftype' => 'form', 'label' => '📝 ' . $f2['name'] . '（新增）', 'mount' => (string) $f2['code'], 'name' => (string) $f2['name'] . '新增', 'info' => ['view' => 'create'], 'available' => $fAvail, 'reason' => $fReason, 'count' => 1, 'source' => 'form_defs:' . $f2['code']];
        $pc = trim((string) $f2['print_config']);
        if ($pc !== '' && $pc !== '{}' && $pc !== '[]') {
            $out[] = ['ftype' => 'print', 'label' => '🖨 ' . $f2['name'] . '（打印）', 'mount' => (string) $f2['code'], 'name' => (string) $f2['name'] . '打印', 'info' => ['view' => 'print'], 'available' => true, 'count' => 1, 'source' => 'form_defs:' . $f2['code'] . '#print_config'];
        }
    }
    if ($forms) {
        $codes = array_values(array_map(fn($x) => (string) $x['code'], $forms));
        $ph = implode(',', array_fill(0, count($codes), '?'));
        $sf = $pdo->prepare('SELECT id, name, enabled FROM flow_defs WHERE id IN (' . $ph . ') OR biz_type IN (' . $ph . ') ORDER BY id');
        $sf->execute(array_merge($codes, $codes));
        foreach ($sf->fetchAll(PDO::FETCH_ASSOC) as $fl) {
            $out[] = ['ftype' => 'flow', 'label' => '🔄 ' . $fl['name'] . '（流程状态）', 'mount' => (string) $fl['id'], 'name' => (string) $fl['name'], 'info' => ['flow_id' => (int) $fl['id'], 'filter' => ['status' => ['pending']]], 'available' => true, 'count' => 1, 'source' => 'flow_defs:' . $fl['id']];
        }
    }
    $sr = $pdo->prepare('SELECT id, name, chart, enabled FROM report_meta WHERE entity=? ORDER BY id');
    $sr->execute([$entity]);
    foreach ($sr->fetchAll(PDO::FETCH_ASSOC) as $rp) {
        $ch = trim((string) $rp['chart']);
        $isChart = ($ch !== '' && $ch !== 'table');
        /* 🔒 N3：未启用报表如实标 available=false + reason */
        $rAvail = ((int) ($rp['enabled'] ?? 0) === 1);
        $out[] = ['ftype' => $isChart ? 'chart' : 'report', 'label' => ($isChart ? '📈 ' : '📊 ') . $rp['name'], 'mount' => (string) $rp['id'], 'name' => (string) $rp['name'], 'info' => ['report_id' => (int) $rp['id'], 'chart' => $ch], 'available' => $rAvail, 'reason' => $rAvail ? '' : '报表未启用', 'count' => 1, 'source' => 'report_meta:' . $rp['id']];
    }
    $kbCount = 0;
    if ($forms) {
        $codes2 = array_values(array_map(fn($x) => (string) $x['code'], $forms));
        $ph2 = implode(',', array_fill(0, count($codes2), '?'));
        $sk = $pdo->prepare('SELECT COUNT(*) FROM kb_docs WHERE source IN (' . $ph2 . ')');
        $sk->execute($codes2);
        $kbCount = (int) $sk->fetchColumn();
    }
    $out[] = ['ftype' => 'kb', 'label' => '📚 实体知识库', 'mount' => '', 'name' => '知识库', 'info' => ['source_codes' => array_values(array_map(fn($x) => (string) $x['code'], $forms))], 'available' => $kbCount > 0, 'count' => $kbCount, 'source' => 'kb_docs'];
    $lineCount = 0;
    try {
        $sl = $pdo->prepare('SELECT COUNT(*) FROM meta_relation WHERE from_entity=? OR to_entity=?');
        $sl->execute([$entity, $entity]);
        $lineCount = (int) $sl->fetchColumn();
    } catch (Throwable $e) { $lineCount = 0; }
    $out[] = ['ftype' => 'lineage', 'label' => '🕸 血缘·知识图谱', 'mount' => '', 'name' => '血缘图谱', 'info' => ['entity' => $entity], 'available' => $lineCount > 0, 'count' => $lineCount, 'source' => 'meta_relation'];
    $agents = [];
    try {
        $sa = $pdo->query('SELECT code, name, icon, domain FROM agent_defs ORDER BY id LIMIT 20');
        $agents = $sa->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $agents = []; }
    foreach ($agents as $a) {
        $out[] = ['ftype' => 'ai', 'label' => ((string) ($a['icon'] ?: '🤖')) . ' ' . $a['name'], 'mount' => (string) $a['code'], 'name' => (string) $a['name'], 'info' => ['agent_code' => (string) $a['code']], 'available' => true, 'count' => 1, 'source' => 'agent_defs:' . $a['code']];
    }
    $out[] = ['ftype' => 'url', 'label' => '🔗 外部链接 / 特殊开发页', 'mount' => '', 'name' => '外链', 'info' => ['url' => ''], 'available' => false, 'count' => 0, 'source' => 'manual'];
    $byType = [];
    foreach ($out as $x) { $byType[$x['ftype']] = ($byType[$x['ftype']] ?? 0) + 1; }
    json_out(['ok' => true, 'entity' => $entity, 'count' => count($out), 'by_type' => $byType, 'candidates' => $out]);
}
/* ═══════════════ 🔒 S2-A（填无漏 2026-09-16）· 写边通路：实体关系边自动抽取 ═══════════════
   由来：老路 2026-09-16 令「先做写边通路＋kb/lineage 页签」。
   背景实测：kb_relation/kb_lineage/kb_trace 三库均 0 行（写方 routes/kb.php 存在但从未产出）；
            meta_relation 仅 9 行（策元，全 auto/co_occur，含重复对与测试实体）⇒ 图谱页签"无图可画"。
   口径（**沿用 2026-09-13 既定五条，不造第二套**）：
      ① relation_type 显式；② strength = 【被引用/共现次数】（非权重）；③ source 须显式写 'auto'；
      ④ domain 写 ''（不臆造，无既定词表）；⑤ **meta_relation 无 UNIQUE ⇒ 必须先查重 upsert**，
         并以本次归集结果做【差集清理】⇒ 防膨胀、防幽灵边。
   规则（每条都源自库中既有关联，非臆造）：
      · has_flow   ：entity → 'flow:<id>'     依据 form_defs.flow_id（实体与其流程）
      · has_report ：entity → 'report:<id>'   依据 report_meta.entity（实体与其报表/图表）
      · co_occur   ：entity ↔ entity          依据表单 layout 内嵌子表单（bind_form）跨实体的嵌入
   判据：① 跑一次后 meta_relation 出现上述三类边且条数 = 归集结果；② **连跑两次结果一致**（幂等）；
        ③ 手工插入一条"不再成立"的 auto 边 ⇒ 再跑被清掉（差集清理生效）。
   证伪：连跑两次出现新增行（不幂等）／幽灵边未被清理／边与库中关联对不上。 */
/* ═══════════════ 🔒 D1（填无漏 2026-09-16）· 知识↔本体桥 ＋ 边四分类 ═══════════════
   老路 2026-09-16 拍板「按你推荐」：① 知识↔本体桥 = **(a) 本体分类码**（承 mxc 本体引用铁律：
   业务对象分类须引用策元 cat_category，禁硬编码；承 #983 行为位：挂接键取 category_code，实时查不建表）；
   ② **边四分类**（structural 结构 / constraint 约束 / causal 因果 / temporal 时态），edge_class 用
   `dict_meta.dict_key='edge_class'` 配置词表表达，**不写死**。
   实测断点（必须如实）：
     · 桥两端【不同码系】—— 实体/表单侧 `form_defs.category_code`（20/77 非空，如 MAT_01_05）✅ 是本体码；
       知识侧 `kb_entry.category_code` 存的是【知识类型】（experience/regulation…）**不是本体码** ⇒
       **无法自动匹配**（实测命中 0）⇒ 桥只能【人工挂一次】，由本端点写入 `kb_relation`（边即桥）。
     · 由此桥的产出是"边"，而非改列 ⇒ **零 DDL**、不改既有列语义（kb_entry.category_code 仍是知识类型）。
   判据：① 本端点写入的桥边可被 `GET /api/appframe/edges?entity=` 与 lineage 页签消费；
        ② 幂等（同一条桥重复挂不产生重复行）；
        ③ **无本体码可挂时明示"待挂"**，绝不臆造分类。
   证伪：出现无 category_code 的桥边（臆造）／重复挂产生重复行／改了 kb_entry.category_code 列的既有语义。 */
/* ═══════ 🔒 D2（填无漏 2026-09-16）· AI 语义上下文包端点 ═══════
   用途：给「AI 洞察」页签与任何 AI 调用方提供**带出处、可降级、无据明示**的上下文。
   口径：见 KbAiService::contextPack() 的四条硬口径（可溯源／分层降级／边界知识／只读）。
   判据：① 每段带 source（`sources[].ref`）；② 不存在实体 ⇒ `no_evidence=true` 且 `sources=[]`；
        ③ `?format=text` ⇒ 返回可直插提示词的文本（带 [n] 编号）。 */
if ($path === '/api/ai/context' && $method === 'GET') {
    require_once __DIR__ . '/../core/DesignAccess.php';
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $entity = trim((string) ($_GET['entity'] ?? ''));
    $rid = (int) ($_GET['record'] ?? 0);
    if ($entity === '') { json_out(['ok' => false, 'error' => '缺少 entity']); }
    require_once __DIR__ . '/../core/KbAiService.php';
    try {
        $pack = KbAiService::contextPack($entity, $rid, 5);
        if (strtolower((string) ($_GET['format'] ?? '')) === 'text') {
            json_out(['ok' => true, 'entity' => $entity, 'no_evidence' => !empty($pack['no_evidence']), 'text' => KbAiService::contextToText($pack)]);
        }
        json_out(['ok' => true] + $pack);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => 'context 组装失败：' . $e->getMessage()]);
    }
}
if ($path === '/api/appframe/knowledge_ontology' && $method === 'POST') {
    require_once __DIR__ . '/../core/DesignAccess.php';
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $entryId = (int) ($d['entry_id'] ?? 0);
    $catCode = trim((string) ($d['category_code'] ?? ''));
    $note    = trim((string) ($d['note'] ?? ''));
    if ($entryId <= 0 || $catCode === '') { json_out(['ok' => false, 'error' => 'entry_id 与 category_code 必填']); }
    $pdo = Database::pdo();
    /* 承 mxc 本体引用铁律：分类码必须在策元本体里真实存在（禁硬编码/禁臆造） */
    $ck = $pdo->prepare('SELECT category_code, category_name, ont_type FROM cat_category WHERE category_code=? LIMIT 1');
    $ck->execute([$catCode]);
    $cat = $ck->fetch(PDO::FETCH_ASSOC);
    if (!$cat) { json_out(['ok' => false, 'error' => '本体分类码不存在于 cat_category：' . $catCode . '（须引用策元本体，禁自造）']); }
    /* 🔴 双载体兼容（实测：kb/save 写 generic_records(entity='kb_entry')，kb_entry 表另有克隆遗留 22 行）
       ⇒ 先查表、未命中再查通用记录；两处都无 ⇒ 明示不存在（不静默） */
    $entry = null; $srcTable = '';
    $en = $pdo->prepare('SELECT id, title FROM kb_entry WHERE id=? LIMIT 1');
    $en->execute([$entryId]);
    $entry = $en->fetch(PDO::FETCH_ASSOC);
    if ($entry) { $srcTable = 'kb_entry'; }
    if (!$entry) {
        $en2 = $pdo->prepare("SELECT id, json_extract(data_json,'$.title') AS title FROM generic_records WHERE id=? AND entity='kb_entry' LIMIT 1");
        $en2->execute([$entryId]);
        $entry = $en2->fetch(PDO::FETCH_ASSOC);
        if ($entry) { $srcTable = 'generic_records'; }
    }
    if (!$entry) { json_out(['ok' => false, 'error' => '知识条目不存在（kb_entry 表与 generic_records 均未命中）：' . $entryId]); }
    /* 幂等：同 (entry, ontology, code) 未删的桥只留一条 */
    $ex = $pdo->prepare("SELECT id FROM kb_relation WHERE entry_id=? AND target_type='ontology' AND target_code=? AND (deleted_at IS NULL OR deleted_at='') LIMIT 1");
    $ex->execute([$entryId, $catCode]);
    $dup = (int) $ex->fetchColumn();
    if ($dup) { json_out(['ok' => true, 'bridged' => true, 'rel_id' => $dup, 'msg' => '桥已存在（幂等）']); }
    $pdo->prepare("INSERT INTO kb_relation (entry_id,rel_type,target_type,target_id,target_code,target_label,note,created_at) VALUES (?,'ontology','ontology',0,?,?,?,?)")
        ->execute([$entryId, $catCode, (string) $cat['category_name'], ($note !== '' ? $note : '知识挂本体分类（D1 桥）'), date('Y-m-d H:i:s')]);
    $rid = (int) $pdo->lastInsertId();
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('bridge', 'kb_relation', $rid, '知识↔本体挂接：' . $entryId . ' → ' . $catCode,
            ['module' => 'appframe', 'app_code' => 'BL01', 'domain' => '通用']);
    } catch (Throwable $e) { }
    json_out(['ok' => true, 'bridged' => true, 'rel_id' => $rid, 'onto' => $catCode, 'onto_name' => $cat['category_name'], 'ont_type' => $cat['ont_type'], 'entry_source' => $srcTable]);
}
/* 读取：某实体（或某本体分类）已挂的知识 + 桥的现状（供 lineage/kb 页签消费） */
if ($path === '/api/appframe/edges' && $method === 'GET') {
    require_once __DIR__ . '/../core/DesignAccess.php';
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $entity = trim((string) ($_GET['entity'] ?? ''));
    if ($entity === '') { json_out(['ok' => false, 'error' => '缺少 entity']); }
    $pdo = Database::pdo();
    /* 实体 → 本体分类码（经该实体的表单；承 #983：实时查 cat_category，不建表） */
    $st = $pdo->prepare("SELECT DISTINCT category_code FROM form_defs WHERE entity=? AND category_code IS NOT NULL AND category_code<>''");
    $st->execute([$entity]);
    $cats = array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))));
    /* $onto 延后到 $cats 最终确定后统一计算（单一出口 · 防两份口径各自算） */
    /* 已挂知识（两路并集 · 承实测：app_mat 无本体码 ⇒ 只按码找会漏）：
         ① 经【本体分类码】挂接（target_type=ontology, target_code=cat_category.category_code）
         ② 经【该实体的表单 code / 实体名】直接挂接（target_type 为 form/entity，target_code=表单code或实体名）
       载体兼容：知识条目可能在 kb_entry 表，也可能在 generic_records(entity=kb_entry)（实测双载体并存） */
    $kb = [];
    /* 🔴 实体解析【三态回退】（实测：meta_relation 混三套命名空间 —— 真 form_defs.entity ／ 表单 code ／
       field_meta.entity；旧脚本写的 app_mat/materials 只在 field_meta 命中）⇒ 不猜、不臆造，逐态回退并回报命中态。 */
    $formCodes = [];
    $nsHit = [];
    $sfc = $pdo->prepare("SELECT code FROM form_defs WHERE entity=?");
    $sfc->execute([$entity]);
    $formCodes = array_values(array_filter(array_map('strval', $sfc->fetchAll(PDO::FETCH_COLUMN))));
    if ($formCodes) { $nsHit[] = 'form_defs.entity'; }
    if (!$formCodes) {
        $sfc2 = $pdo->prepare("SELECT entity FROM form_defs WHERE code=?");
        $sfc2->execute([$entity]);
        $e2 = trim((string) $sfc2->fetchColumn());
        if ($e2 !== '') { $formCodes = [$entity]; $nsHit[] = 'form_defs.code'; }
    }
    /* 🥇 实体级本体码配置（G2 · dict_meta.dict_key='entity_ontology' ｜ manual 优先）——地基拧正后的权威路径 */
    try {
        $sco = $pdo->prepare("SELECT code, source FROM dict_meta WHERE dict_key=? AND enabled=1");
        $sco->execute(['entity_ontology:' . $entity]);
        $rows = $sco->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $manual = []; $auto = [];
            foreach ($rows as $r2) { if ((string) $r2['source'] === 'manual') { $manual[] = (string) $r2['code']; } else { $auto[] = (string) $r2['code']; } }
            $cats = $manual ?: $auto;
            $nsHit[] = $manual ? 'dict_meta.entity_ontology(manual)' : 'dict_meta.entity_ontology(auto)';
        }
    } catch (Throwable $e0) { }
    /* 回退：表单码派生（配置缺位时）*/
    if (!$cats) {
        $sfc3 = $pdo->prepare("SELECT DISTINCT category_code FROM form_defs WHERE code IN (SELECT DISTINCT entity FROM field_meta WHERE entity=?) AND category_code<>''");
        $sfc3->execute([$entity]);
        $cats = array_values(array_filter(array_map('strval', $sfc3->fetchAll(PDO::FETCH_COLUMN))));
        if ($cats) { $nsHit[] = 'field_meta.entity'; }
    }
    if (!$cats) {
        $sfc4 = $pdo->prepare("SELECT DISTINCT category_code FROM form_defs WHERE entity=? AND category_code<>''");
        $sfc4->execute([$entity]);
        $cats = array_values(array_filter(array_map('strval', $sfc4->fetchAll(PDO::FETCH_COLUMN))));
        if ($cats) { $nsHit[] = 'form_defs.category_code'; }
    }
    /* ✅ 本体分类详情：在 $cats 最终确定后【唯一一次】查询（配置路径也算在内 · 单一出口防两份口径） */
    $onto = [];
    if ($cats) {
        $ph = implode(',', array_fill(0, count($cats), '?'));
        $so = $pdo->prepare("SELECT category_code, category_name, ont_type, parent_code FROM cat_category WHERE category_code IN ($ph)");
        $so->execute($cats);
        $onto = $so->fetchAll(PDO::FETCH_ASSOC);
    }
    $orbits = [];
    if ($cats) { $orbits[] = ["r.target_type='ontology' AND r.target_code IN (" . implode(',', array_fill(0, count($cats), '?')) . ")", $cats]; }
    if ($formCodes) { $orbits[] = ["r.target_code IN (" . implode(',', array_fill(0, count($formCodes), '?')) . ")", $formCodes]; }
    if ($orbits) {
        $where2 = '(' . implode(' OR ', array_map(fn($o2) => $o2[0], $orbits)) . ')';
        $par2 = array_merge(...array_map(fn($o2) => $o2[1], $orbits));
        $sql2 = "SELECT r.id rel_id, r.entry_id, r.target_type, r.target_code, r.rel_type, r.note,
                        COALESCE(e.title, json_extract(g.data_json,'$.title')) AS title,
                        COALESCE(e.status, json_extract(g.data_json,'$.status')) AS status
                 FROM kb_relation r
                 LEFT JOIN kb_entry e ON e.id = r.entry_id
                 LEFT JOIN generic_records g ON g.id = r.entry_id AND g.entity='kb_entry'
                 WHERE " . $where2 . " AND (r.deleted_at IS NULL OR r.deleted_at='') LIMIT 200";
        $sk = $pdo->prepare($sql2);
        $sk->execute($par2);
        $kb = $sk->fetchAll(PDO::FETCH_ASSOC);
    }
    /* 关系边（S2-A 抽出的）＋ 四分类映射（edge_class 词表） */
    $se = $pdo->prepare("SELECT relation_type, from_entity, to_entity, strength, source, note FROM meta_relation WHERE from_entity=? OR to_entity=? LIMIT 200");
    $se->execute([$entity, $entity]);
    $edges = $se->fetchAll(PDO::FETCH_ASSOC);
    $clsMap = ['has_flow' => 'structural', 'has_report' => 'structural', 'co_occur' => 'structural', 'embeds' => 'structural'];
    $cnt = [];
    foreach ($edges as $e2) { $cl = $clsMap[(string) $e2['relation_type']] ?? 'structural'; $cnt[$cl] = ($cnt[$cl] ?? 0) + 1; }
    $cls = [];
    try {
        foreach ($pdo->query("SELECT code, label FROM dict_meta WHERE dict_key='edge_class' AND enabled=1 ORDER BY sort")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cls[] = ['code' => $r['code'], 'label' => $r['label'], 'count' => (int) ($cnt[(string) $r['code']] ?? 0)];
        }
    } catch (Throwable $e3) { }
    /* 🔎 命名空间卫生（G1）：本实体相关边里有多少"孤儿节点"（既非 form_defs.entity、也非显式命名空间）
       —— 如实回报，供消费方判断可信度（B.13：结论须带边界；承 #408 三库同病） */
    $orphan = 0; $nodeNs = [];
    foreach ($edges as $e3) {
        foreach (['from_entity', 'to_entity'] as $c3) {
            $nd = (string) ($e3[$c3] ?? '');
            if ($nd === '') { continue; }
            if (strpos($nd, 'form:') === 0 || strpos($nd, 'report:') === 0 || strpos($nd, 'flow:') === 0) { $nodeNs[$nd] = 'explicit'; continue; }
            try {
                $q3 = $pdo->prepare('SELECT COUNT(*) FROM form_defs WHERE entity=?'); $q3->execute([$nd]);
                if ((int) $q3->fetchColumn() > 0) { $nodeNs[$nd] = 'form_defs.entity'; continue; }
            } catch (Throwable $e4) { }
            $nodeNs[$nd] = 'orphan'; $orphan++;
        }
    }
    json_out(['ok' => true, 'entity' => $entity, 'namespace_hit' => $nsHit, 'ontology' => $onto, 'kb_bridged' => $kb, 'orphan_refs' => $orphan, 'node_namespace' => $nodeNs,
        'edge_classes' => $cls, 'edges' => $edges,
        'note' => '知识点与本体分类的桥须人工挂一次（两类码系不同，无法自动匹配；实测 kb_entry.category_code 命中 cat_category 0 条）']);
}
/* ═══════════════ 🔒 G2（填无漏 2026-09-16）· 实体级本体码（配置化 · 零 DDL） ═══════════════
   老路 2026-09-16 裁决：「把地基拧正，再做 D2/D3/D4」。
   问题（D1 实测）：本体码只挂在 `form_defs.category_code`（20/77），**`entity_meta` 无 category_code 列**
   ⇒ 「本体 → 实体」这一环在【实体级】断掉（读到的是"实体→其表单→码"的间接路径，且多表单实体口径不一）。
   解法（遵 B.10.2 一切皆可配置，不加列）：落 `dict_meta`：
        dict_key='entity_ontology' ｜ owner_entity=<实体名> ｜ code=<cat_category.category_code> ｜ label=<分类名>
        source='auto:form'（由该实体的表单码派生·多数决）| 'manual'（人工指定，优先级最高）
   来源与优先级：manual > auto:form（人工永远压过自动，防被自动覆盖）。
   判据：① 重建后每个"有本体码表单"的实体在配置中都有码；② **幂等**（连跑不变）；③ **人工条目不被自动覆盖**；
        ④ 自造码被拦（须存在于 cat_category）。
   证伪：连跑两次行数变化／manual 条目被改写／出现 cat_category 中不存在的码。
   归属口径（承 S2-A 教训）：本器只管理 `source LIKE 'auto:%'` 与 `dict_key='entity_ontology'` 的条目，
        绝不动其他 dict_key 的任何行。 */
if ($path === '/api/appframe/ontology/rebuild' && $method === 'POST') {
    require_once __DIR__ . '/../core/DesignAccess.php';
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');
    /* 1) 归集：实体 → 本体码（取该实体各表单码中出现最多者 · 多数决；并列时取 sort 最小码，稳定可复跑） */
    $want = [];   /* entity => [code => 次数] */
    foreach ($pdo->query("SELECT entity, category_code FROM form_defs WHERE entity IS NOT NULL AND entity<>'' AND category_code IS NOT NULL AND category_code<>''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $want[(string) $r['entity']][(string) $r['category_code']] = ((int) ($want[(string) $r['entity']][(string) $r['category_code']] ?? 0)) + 1;
    }
    /* 2) 现有配置（本器归属：dict_key='entity_ontology'） */
    $exist = [];
    foreach ($pdo->query("SELECT id, owner_entity, code, label, source FROM dict_meta WHERE dict_key LIKE 'entity_ontology%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $exist[(string) $r['owner_entity']] = $r;
    }
    $ins = $pdo->prepare("INSERT INTO dict_meta (dict_key, dict_name, code, label, sort, weight, use_count, source, enabled, remark, created_at, owner_entity, scope) VALUES (?, '实体本体码', ?, ?, 10,0.1,0,'auto:form',1, ?, ?, ?, ?)");
    $upd = $pdo->prepare("UPDATE dict_meta SET code=?, label=?, updated_at=?, remark=? WHERE id=?");
    $added = 0; $updated = 0; $skippedManual = 0;
    foreach ($want as $ent => $codes) {
        arsort($codes);
        $top = (string) array_key_first($codes);
        $ck = $pdo->prepare('SELECT category_name FROM cat_category WHERE category_code=? LIMIT 1');
        $ck->execute([$top]);
        $cname = (string) $ck->fetchColumn();
        if ($cname === '') { continue; }   /* 码不在本体 ⇒ 不写（禁自造） */
        $cur = $exist[$ent] ?? null;
        if ($cur === null) {
            $ins->execute(['entity_ontology:' . $ent, $top, $cname, '由表单码派生（auto:form）· 来源 form_defs.category_code', $now, $ent, 'entity']);
            $added++;
        } elseif ((string) $cur['source'] === 'manual') {
            $skippedManual++;   /* 人工优先，不覆盖 */
        } elseif ((string) $cur['code'] !== $top) {
            $upd->execute([$top, $cname, $now, '由表单码派生（auto:form）· 来源 form_defs.category_code', (int) $cur['id']]);
            $updated++;
        }
    }
    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM dict_meta WHERE dict_key LIKE 'entity_ontology%'")->fetchColumn();
    json_out(['ok' => true, 'added' => $added, 'updated' => $updated, 'skipped_manual' => $skippedManual, 'total' => $cnt]);
}
/* 人工指定实体本体码（manul 优先，永不被自动覆盖） */
if ($path === '/api/appframe/ontology/set' && $method === 'POST') {
    require_once __DIR__ . '/../core/DesignAccess.php';
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $ent = trim((string) ($d['entity'] ?? ''));
    $code = trim((string) ($d['category_code'] ?? ''));
    if ($ent === '' || $code === '') { json_out(['ok' => false, 'error' => 'entity 与 category_code 必填']); }
    $pdo = Database::pdo();
    $ck = $pdo->prepare('SELECT category_name FROM cat_category WHERE category_code=? LIMIT 1');
    $ck->execute([$code]);
    $cname = (string) $ck->fetchColumn();
    if ($cname === '') { json_out(['ok' => false, 'error' => '本体分类码不存在于 cat_category：' . $code . '（须引用策元本体，禁自造）']); }
    $ex = $pdo->prepare("SELECT id, source FROM dict_meta WHERE dict_key=? LIMIT 1");
    $ex->execute(['entity_ontology:' . $ent]);
    $row = $ex->fetch(PDO::FETCH_ASSOC);
    $now = date('Y-m-d H:i:s');
    if ($row) {
        $pdo->prepare("UPDATE dict_meta SET code=?, label=?, source='manual', updated_at=?, remark='人工指定（manual·优先于 auto）' WHERE id=?")
            ->execute([$code, $cname, $now, (int) $row['id']]);
        json_out(['ok' => true, 'mode' => 'updated', 'entity' => $ent, 'code' => $code, 'label' => $cname]);
    }
    $pdo->prepare("INSERT INTO dict_meta (dict_key, dict_name, code, label, sort, weight, use_count, source, enabled, remark, created_at, owner_entity, scope) VALUES (?, '实体本体码', ?, ?, 10,0.1,0,'manual',1,'人工指定（manual·优先于 auto）',?,?,?)")
        ->execute(['entity_ontology:' . $ent, $code, $cname, $now, $ent, 'entity']);
    json_out(['ok' => true, 'mode' => 'created', 'entity' => $ent, 'code' => $code, 'label' => $cname]);
}
if ($path === '/api/appframe/edges/rebuild' && $method === 'POST') {
    require_once __DIR__ . '/../core/DesignAccess.php';
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $pdo = Database::pdo();
    $now = date('Y-m-d H:i:s');

    /* 1) 归集：三类关系 ⇒ $want[relation_type][from] = ['to'=>strength, ...] */
    $want = ['has_flow' => [], 'has_report' => [], 'co_occur' => []];
    foreach ($pdo->query("SELECT code, entity, flow_id FROM form_defs WHERE entity IS NOT NULL AND entity<>''")->fetchAll(PDO::FETCH_ASSOC) as $f2) {
        $ent = (string) $f2['entity'];
        $fid = (int) $f2['flow_id'];
        if ($fid > 0) {
            $to = 'flow:' . $fid;
            $want['has_flow'][$ent][$to] = ((int) ($want['has_flow'][$ent][$to] ?? 0)) + 1;
        }
    }
    foreach ($pdo->query("SELECT id, entity FROM report_meta WHERE entity IS NOT NULL AND entity<>''")->fetchAll(PDO::FETCH_ASSOC) as $rp) {
        $ent = (string) $rp['entity'];
        $to = 'report:' . (int) $rp['id'];
        $want['has_report'][$ent][$to] = 1;
    }
    /* co_occur：表单内嵌子表单（bind_form）⇒ 表A实体 ↔ 被嵌表单实体 */
    $fmap = [];
    foreach ($pdo->query("SELECT code, entity, layout FROM form_defs")->fetchAll(PDO::FETCH_ASSOC) as $f3) { $fmap[(string) $f3['code']] = $f3; }
    foreach ($fmap as $code => $f4) {
        $ly = json_decode((string) $f4['layout'], true);
        if (!is_array($ly) || empty($ly['controls'])) { continue; }
        $entA = (string) $f4['entity'];
        foreach ((array) $ly['controls'] as $ctl) {
            if ((string) ($ctl['type'] ?? '') !== 'subpage') { continue; }
            $bf = trim((string) ($ctl['bind_form'] ?? ''));
            if ($bf === '' || $bf === $code || !isset($fmap[$bf])) { continue; }
            $entB = (string) $fmap[$bf]['entity'];
            if ($entA === '' || $entB === '' || $entA === $entB) { continue; }
            $want['co_occur'][$entA][$entB] = ((int) ($want['co_occur'][$entA][$entB] ?? 0)) + 1;
            $want['co_occur'][$entB][$entA] = ((int) ($want['co_occur'][$entB][$entA] ?? 0)) + 1;   /* 无向边对称写 */
        }
    }

    /* 🔎 G1 口径（新增写入统一）：**form_defs.entity 是唯一合法实体命名空间**；表单 code 一律写 \'form:<code>\'，
       报表/流程写 \'report:<id>\'/\'flow:<id>\'。历史行不迁移（多为开发期探针残留 · B.10.4），读取端以
       namespace_hit / node_namespace 如实标注（容忍但可见）。 */
    /* 2) 现有该三类的 auto 边（用于 upsert 与差集） */
    $stEx = $pdo->prepare("SELECT id, relation_type, from_entity, to_entity, strength, source, note FROM meta_relation WHERE relation_type IN ('has_flow','has_report','co_occur')");
    $stEx->execute();
    $exist = [];
    foreach ($stEx->fetchAll(PDO::FETCH_ASSOC) as $r) { $exist[(string) $r['relation_type']][(string) $r['from_entity']][(string) $r['to_entity']] = $r; }

    $ins = $pdo->prepare("INSERT INTO meta_relation (from_entity,to_entity,relation_type,strength,source,domain,note,created_at) VALUES (?,?,?,?, 'auto', '', ?, ?)");
    $upd = $pdo->prepare("UPDATE meta_relation SET strength=? WHERE id=?");
    $del = $pdo->prepare("DELETE FROM meta_relation WHERE id=?");
    $added = 0; $updated = 0; $cleaned = 0; $kept = [];
    foreach ($want as $rtype => $froms) {
        foreach ($froms as $from => $tos) {
            foreach ($tos as $to => $strength) {
                $kept[$rtype][$from][$to] = true;
                $cur = $exist[$rtype][$from][$to] ?? null;
                if ($cur === null) {
                    $ins->execute([$from, $to, $rtype, (float) $strength, 'auto:' . $rtype, $now]);
                    $added++;
                } elseif (abs(((float) $cur['strength']) - ((float) $strength)) > 0.0001) {
                    $upd->execute([(float) $strength, (int) $cur['id']]);
                    $updated++;
                }
            }
        }
    }
    /* 3) 差集清理：本次不再成立的 auto 边（仅清理 auto 来源，人工边不动） */
    foreach ($exist as $rtype => $froms) {
        foreach ($froms as $from => $tos) {
            foreach ($tos as $to => $r) {
                if (isset($kept[$rtype][$from][$to])) { continue; }
                if ((string) $r['source'] !== 'auto') { continue; }
                /* 🔒 归属口径（防越界误删）：只清理【本器自己写的】边（note 前缀 auto:）——
                   他源 auto 边（如 note='共现 N 次' 的历史共现边）不属本器归集面，绝不动。 */
                if (strpos((string) ($r['note'] ?? ''), 'auto:') !== 0) { continue; }
                $del->execute([(int) $r['id']]);
                $cleaned++;
            }
        }
    }
    $cnt = [];
    foreach (['has_flow', 'has_report', 'co_occur'] as $rtype) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM meta_relation WHERE relation_type=?"); $s->execute([$rtype]);
        $cnt[$rtype] = (int) $s->fetchColumn();
    }
    json_out(['ok' => true, 'added' => $added, 'updated' => $updated, 'cleaned' => $cleaned, 'by_type' => $cnt]);
}
if ($path === '/api/appframe/wizard' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }   /* 🔒 S1：放开 developer（老路 09-16 裁决） */
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    $type = (string) ($d['type'] ?? 'business');
    $types = appTypes();
    if (!isset($types[$type])) { json_out(['ok' => false, 'error' => '未知类型']); }
    $code = strtoupper(trim((string) ($d['code'] ?? '')));
    $shortcut = strtoupper(trim((string) ($d['shortcut'] ?? $d['code'] ?? '')));
    $name = trim((string) ($d['name'] ?? ''));
    if (!preg_match('/^[A-Z][A-Z0-9]{3}$/', $shortcut)) { json_out(['ok' => false, 'error' => '指令码需 4 位（域首字母+名称首字母+2 位序号，如 BS01）']); }
    if ($name === '') { json_out(['ok' => false, 'error' => '名称必填']); }
    // 指令码唯一性：APP 与页签共用命名空间（唯一索引兜底 + 友好提示）
    $scA = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE shortcut=?'); $scA->execute([$shortcut]);
    if ($scA->fetchColumn()) { json_out(['ok' => false, 'error' => '指令码已被占用：' . $shortcut]); }
    $scT = $pdo->prepare('SELECT COUNT(*) FROM app_tabs WHERE shortcut=?'); $scT->execute([$shortcut]);
    if ($scT->fetchColumn()) { json_out(['ok' => false, 'error' => '指令码已被页签占用：' . $shortcut]); }
    if (!appCodeValid($code)) { json_out(['ok' => false, 'error' => appCodeHint()]); } /* P2：新建 APP 编码必合规（2026-08-18） */
    $ex = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE code=?'); $ex->execute([$code]);
    if ($ex->fetchColumn()) { json_out(['ok' => false, 'error' => '代号已存在：' . $code]); }
    $entity = trim((string) ($d['entity'] ?? ''));
    $url = trim((string) ($d['url'] ?? ''));
    $pdo->prepare('INSERT INTO app_defs (code,name,icon,intro,domain,type,entity,engine,list_cols,status,shortcut,url,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1,?,?)')
        ->execute([$code, $name, (string) ($d['icon'] ?? $types[$type]['icon']), (string) ($d['intro'] ?? ''), (string) ($d['domain'] ?? ''), $type, $entity, (string) ($d['engine'] ?? ''), '[]', 'draft', $shortcut, $url, $now, $now]);
    $aid = (int) $pdo->lastInsertId();
    /* 页签 */
    $tabs = (array) ($d['tabs'] ?? []);
    if (!$tabs) { $tabs = appTabTemplates($type); }
    $sort = 0;
    foreach ($tabs as $i => $t) {
        $tno = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
        $ftype = (string) ($t['ftype'] ?? 'form');
        $tname = trim((string) ($t['name'] ?? '页签' . $tno));
        $agent = trim((string) ($t['agent'] ?? ''));
        $rid = (int) ($t['report_id'] ?? 0);
        $tshortcut = strtoupper(trim((string) ($t['shortcut'] ?? '')));
        $turl = trim((string) ($t['url'] ?? ''));
        // 挂载解析：表单 code → entity；报表 code → report_id；外部链接 → url
        $mount = trim((string) ($t['mount'] ?? ''));
        $tEntity = (string) ($t['entity'] ?? $entity);
        /* 🔒 N3（基如山 2026-10-14）· 挂接产物对齐校验（写入闸）：
           挂无效产物 ⇒ 拒绝该页签并记 warning（其余合法页签照常落库，不整单失败）。
           由来：#1325 实测可挂出必然空白页签且零警告（app=22 tab01/ta02 空挂样本）。 */
        $warns = $warns ?? [];
        if ($mount !== '') {
            if ($ftype === 'form') {
                $fst = $pdo->prepare('SELECT entity, enabled FROM form_defs WHERE code=?'); $fst->execute([$mount]);
                $frow = $fst->fetch(PDO::FETCH_ASSOC);
                if ($frow === false) { $warns[] = "页签「{$tname}」挂载失败：表单 {$mount} 不存在，已跳过"; continue; }
                if ((int) $frow['enabled'] !== 1) { $warns[] = "页签「{$tname}」挂载失败：表单 {$mount} 未启用，已跳过"; continue; }
                $tEntity = (string) $frow['entity'];
            } elseif ($ftype === 'report') {
                /* 🔒 N3-④（老路 2026-10-15 批）：mount 语义统一为 report_meta.id（report_meta 无 code 列，
                   旧 WHERE code=? 恒无命中 ⇒ 挂接恒失败 ⇒ app=22 tab02 空挂根因，#1326 实锤）。
                   兼容：纯数字按 id 查；非数字（历史存量若传过字符串 code）按 name 精确匹配兜底。 */
                if (ctype_digit((string) $mount)) {
                    $rst = $pdo->prepare('SELECT id FROM report_meta WHERE id=? AND enabled=1'); $rst->execute([(int) $mount]);
                } else {
                    $rst = $pdo->prepare('SELECT id FROM report_meta WHERE name=? AND enabled=1'); $rst->execute([(string) $mount]);
                }
                $ri2 = $rst->fetchColumn();
                if ($ri2 === false) { $warns[] = "页签「{$tname}」挂载失败：报表 {$mount} 不存在或未启用，已跳过"; continue; }
                $rid = (int) $ri2;
            } elseif ($ftype === 'url') {
                $turl = $mount;
            }
        } elseif ($ftype === 'func' && trim($agent) !== '') {
            /* 🔒 N5（2026-10-15）：func 页签带 agent 时校验有效性（N3 写入闸家族同款，#1332 闭环口径：
               挂错也有明确反馈）——无效 agent 拒该页签不整单失败 */
            $agSt = $pdo->prepare('SELECT name FROM agent_defs WHERE code=? AND enabled=1'); $agSt->execute([$agent]);
            if (!$agSt->fetchColumn()) { $warns[] = "页签「{$tname}」挂载失败：智能体 {$agent} 不存在或未启用，已跳过"; continue; }
        } elseif ($ftype === 'report' && $rid <= 0) {
            /* report 型页签无 mount 时必须有显式 report_id，禁挂空 report（空态即盲区样本） */
            $rst2 = $pdo->prepare('SELECT id FROM report_meta WHERE id=? AND enabled=1'); $rst2->execute([$rid]);
            if (!$rst2->fetchColumn()) { $warns[] = "页签「{$tname}」挂载失败：未指定有效报表（report_id={$rid}），已跳过"; continue; }
        }
        if ($ftype === 'url' && $turl === '') { $turl = 'about:blank'; }
        // 页签指令码唯一性（APP/页签共用命名空间）：冲突自动顺延序号
        if ($tshortcut !== '' && preg_match('/^[A-Z][A-Z0-9]{3}$/', $tshortcut)) {
            $trySc = $tshortcut;
            for ($k = 0; $k < 50; $k++) {
                $scT2 = $pdo->prepare('SELECT COUNT(*) FROM app_tabs WHERE shortcut=?'); $scT2->execute([$trySc]);
                $scA2 = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE shortcut=?'); $scA2->execute([$trySc]);
                if (!$scT2->fetchColumn() && !$scA2->fetchColumn()) { break; }
                // 序号 +1 顺延（GP01 → GP02 → …）
                $trySc = substr($trySc, 0, 2) . str_pad((string) ((int) substr($trySc, 2) + 1), 2, '0', STR_PAD_LEFT);
            }
            $tshortcut = $trySc;
        }
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,agent_code,shortcut,url,sort,enabled,created_at,updated_at,info,source_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,1,?,?,?,?)')
            ->execute([$aid, $tno, $tname, (string) ($t['icon'] ?? (($ftype === 'report') ? '📊' : (($ftype === 'func') ? '🤖' : '📝'))), $ftype, $tEntity, $rid, $agent, $tshortcut, $turl, $sort, $now, $now,
                /* 🔒 S2-B：视图参数必须落库（info=JSON）——否则 flow/lineage/kb 等页签拿不到参数而退化空态 */
                json_encode((array) ($t['info'] ?? []), JSON_UNESCAPED_UNICODE), (string) ($t['source_id'] ?? '')]);
        $sort++;
    }
    /* 授权：默认 admin 全权（admin 豁免）+ 可选 grants */
    foreach ((array) ($d['grants'] ?? []) as $g) {
        $pdo->prepare('INSERT INTO app_grants (app_code,scope,target_type,target,mode,tab_no,enabled,created_by,created_at) VALUES (?,?,?,?,?,?,1,?,?)')
            ->execute([$code, (string) ($g['scope'] ?? 'app'), (string) ($g['target_type'] ?? '*'), (string) ($g['target'] ?? ''), (string) ($g['mode'] ?? 'read'), (string) ($g['tab_no'] ?? ''), (string) ($me['username'] ?? ''), $now]);
    }
    /* 河流订阅：event_sub 注册（五步元开发法·步骤⑤） */
    foreach ((array) ($d['events'] ?? []) as $et) {
        $et = trim((string) $et);
        if ($et) {
            $pdo->prepare('INSERT OR IGNORE INTO event_sub (event_type, handler, config_json) VALUES (?,?,?)')
                ->execute([$et, 'MetaWeightHandler', json_encode(['app_code' => $code, 'entity' => $entity])]);
        }
    }
    /* 发布 APP 创建事件 */
    try { require_once __DIR__ . '/../core/EventBus.php'; EventBus::fire('app.create', $code, $aid, ['app_code'=>$code,'name'=>$name,'domain'=>(string)($d['domain']??'')]); } catch (Throwable $e) {}
    json_out(array_merge(['ok' => true, 'app_code' => $code, 'url' => '/appframe.php?code=' . $code], !empty($warns) ? ['warnings' => $warns] : []));
}
/* 🚀 报表发布为 APP / APP 页签（appframe 系） */
if ($path === '/api/appframe/publish' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }   /* 🔒 S1：放开 developer（老路 09-16 裁决） */
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $rid = (int) ($d['report_id'] ?? 0); $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?'); $st->execute([$rid]);
    $rp = $st->fetch(PDO::FETCH_ASSOC);
    if (in_array($action, ['new_app', 'add_tab'], true) && !$rp) { json_out(['ok' => false, 'error' => '报表不存在']); }
    if ($action === 'new_app') {
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $name = trim((string) ($d['app_name'] ?? ''));
        if (!appCodeValid($code)) { json_out(['ok' => false, 'error' => appCodeHint()]); } /* P2：报表型 APP 编码必合规（2026-08-18） */
        if ($name === '') { json_out(['ok' => false, 'error' => 'APP 名称必填']); }
        $ex = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE code=?'); $ex->execute([$code]);
        if ($ex->fetchColumn()) { json_out(['ok' => false, 'error' => 'APP 代号已存在：' . $code]); }
        $pdo->prepare('INSERT INTO app_defs (code,name,icon,intro,domain,entity,list_cols,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,1,?,?)')
            ->execute([$code, $name, (string) ($d['icon'] ?? '📊'), (string) ($d['intro'] ?? ''), (string) ($rp['domain'] ?? ''), '', '[]', $now, $now]); /* 报表型 APP 无主数据实体 → 纯页签驱动 */
        $aid = (int) $pdo->lastInsertId();
        $tabName = trim((string) ($d['tab_name'] ?? $rp['name']));
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,1,1,?,?)')
            ->execute([$aid, '01', $tabName, '📊', 'report', '', $rid, $now, $now]);
        $pdo->prepare('UPDATE report_meta SET app_code=?, tab_code=? WHERE id=?')->execute([$code, '01', $rid]);
        json_out(['ok' => true, 'app_code' => $code, 'tab_code' => '01']);
    }
    if ($action === 'add_tab') {
        /* 🔒 N3：挂接产物对齐校验——报表不可用即拒绝（#1325 空挂零警告修正） */
        if ((int) $rp['enabled'] !== 1) { json_out(['ok' => false, 'error' => '报表不可用：#' . $rid . '（已停用）']); }
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $st2 = $pdo->prepare('SELECT id FROM app_defs WHERE code=?'); $st2->execute([$code]);
        $aid = (int) $st2->fetchColumn();
        if (!$aid) { json_out(['ok' => false, 'error' => 'APP 不存在：' . $code]); }
        $st3 = $pdo->prepare('SELECT MAX(tab_no) m FROM app_tabs WHERE app_id=?'); $st3->execute([$aid]);
        $tabNo = str_pad((string) (((int) $st3->fetchColumn()) + 1), 2, '0', STR_PAD_LEFT);
        $tabName = trim((string) ($d['tab_name'] ?? $rp['name']));
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,(SELECT COUNT(*)+1 FROM app_tabs WHERE app_id=?),1,?,?)')
            ->execute([$aid, $tabNo, $tabName, '📊', 'report', '', $rid, $aid, $now, $now]);
        $pdo->prepare('UPDATE report_meta SET app_code=?, tab_code=? WHERE id=?')->execute([$code, $tabNo, $rid]);
        json_out(['ok' => true, 'app_code' => $code, 'tab_code' => $tabNo]);
    }
    /* 🤖 功能推理型页签：添加智能体页签（ftype=func + agent_code） */
    if ($action === 'add_func') {
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $agentCode = trim((string) ($d['agent_code'] ?? ''));
        $tabName = trim((string) ($d['tab_name'] ?? ''));
        if ($code === '' || $agentCode === '') { json_out(['ok' => false, 'error' => 'APP 代号与智能体必选']); }
        $st2 = $pdo->prepare('SELECT id FROM app_defs WHERE code=?'); $st2->execute([$code]);
        $aid = (int) $st2->fetchColumn();
        if (!$aid) { json_out(['ok' => false, 'error' => 'APP 不存在：' . $code]); }
        $ag = $pdo->prepare('SELECT name FROM agent_defs WHERE code=? AND enabled=1'); $ag->execute([$agentCode]);
        $agName = $ag->fetchColumn();
        if (!$agName) { json_out(['ok' => false, 'error' => '智能体不存在或未启用']); }
        $st3 = $pdo->prepare('SELECT MAX(tab_no) m FROM app_tabs WHERE app_id=?'); $st3->execute([$aid]);
        $tabNo = str_pad((string) (((int) $st3->fetchColumn()) + 1), 2, '0', STR_PAD_LEFT);
        $pdo->prepare('INSERT INTO app_tabs (app_id,tab_no,name,icon,ftype,entity,report_id,agent_code,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,(SELECT COUNT(*)+1 FROM app_tabs WHERE app_id=?),1,?,?)')
            ->execute([$aid, $tabNo, $tabName !== '' ? $tabName : $agName, '🤖', 'func', '', 0, $agentCode, $aid, $now, $now]);
        json_out(['ok' => true, 'app_code' => $code, 'tab_code' => $tabNo, 'agent' => $agentCode]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
/* 📊 报表纯 HTML 视图（APP 页签 iframe 用 · 轻量渲染不含 AG Grid） */
if ($path === '/api/reports/view' && $method === 'GET') {
    $me = currentUser(); if (!$me) { header('Content-Type:text/html;charset=utf-8'); echo '<div style="padding:20px;color:#999">未登录</div>'; exit; }
    $rid = (int) ($_GET['id'] ?? 0);
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM report_meta WHERE id=?'); $st->execute([$rid]);
    $rp = $st->fetch(PDO::FETCH_ASSOC);
    header('Content-Type:text/html;charset=utf-8');
    if (!$rp) { echo '<div style="padding:20px;color:#999">报表不存在</div>'; exit; }
    /* 🔒 N4（2026-10-15）：使用态只读已发布——draft 不出 APP 页签 iframe（X-S5-1 同口径，防草稿外泄；
       DesignAccess 有设计权者例外，设计态预览仍可用） */
    if ((string) ($rp['status'] ?? 'draft') !== 'published') {
        require_once __DIR__ . '/../core/DesignAccess.php';
        if (!DesignAccess::can($me)) { echo '<div style="padding:20px;color:#999">该报表尚未发布（草稿仅设计态可见）—— 请在报表/图表设计器发布后再挂到 APP</div>'; exit; }
    }
    /* 取数 */
        $rows = []; $cols = json_decode((string) ($rp['cols'] ?? '[]'), true) ?: [];
        try {
            $meU = $_SESSION['portal_user'] ?? [];
            if (($rp['source_type'] ?? '') === 'entity' && $rp['entity'] !== '') {
                $ent = (string) $rp['entity'];
                $perm = reportPermClause($pdo, $rp, $meU);
                $where = ' WHERE gr.entity=?'; $wp = [$ent];
                if ($perm !== null) { $where .= ' AND ' . permFieldExpr($perm['field'], 'entity') . $perm['expr']; foreach ($perm['params'] as $pp) { $wp[] = $pp; } }
                $rs = $pdo->prepare('SELECT gr.id, gr.data_json FROM generic_records gr' . $where . ' ORDER BY gr.id DESC LIMIT 500'); $rs->execute($wp);
                foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $rw) {
                    $d = json_decode((string) $rw['data_json'], true) ?: [];
                    $d['_id'] = (int) $rw['id'];
                    $rows[] = $d;
                }
            } elseif (!empty($rp['sql_text'])) {
                $perm = reportPermClause($pdo, $rp, $meU);
                $sqlText = (string) $rp['sql_text'];
                if ($perm !== null) { $sqlText = 'SELECT * FROM (' . $sqlText . ') AS _perm WHERE ' . permFieldExpr($perm['field'], 'sql') . $perm['expr']; }
                $q = $pdo->prepare($sqlText);
                if ($perm !== null) { $pp = 1; foreach ($perm['params'] as $pv) { $q->bindValue($pp++, $pv); } }
                $q->execute();
                $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) { $rows = []; }
    $rows = reportMaskRows($rp, $rows, $meU);
    /* 字典 label */
    $fmap = [];
    if (($rp['source_type'] ?? '') === 'entity') {
        foreach ($pdo->query('SELECT field,dict_key FROM field_meta WHERE entity=' . $pdo->quote((string) $rp['entity']))->fetchAll(PDO::FETCH_ASSOC) as $f) { $fmap[$f['field']] = $f['dict_key']; }
    }
    $agg = json_decode((string) ($rp['ag_opts'] ?? '{}'), true) ?: [];
    $fc = $agg['fieldCfg'] ?? [];
    echo '<!DOCTYPE html><html><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><meta charset="utf-8"><title>' . htmlspecialchars((string) $rp['name']) . '</title>';
    echo '<link rel="stylesheet" href="/assets/appframe-page.css?v=20260818"></head><body>';
    echo '<div style="padding:10px 14px;font-size:13px;font-weight:600">📊 ' . htmlspecialchars((string) $rp['name']) . ' <span style="font-weight:400;color:#999;font-size:11px">' . count($rows) . ' 行 · 报表视图</span></div>';
    if (!$cols && $rows) { $cols = array_keys($rows[0]); }
    $show = array_values(array_filter($cols, function ($c) use ($fc) { $cf = $fc[$c] ?? null; return !(is_array($cf) && isset($cf['visible']) && !$cf['visible']); }));
    echo '<div style="overflow:auto;max-height:70vh"><table><thead><tr>';
    foreach ($show as $c) { $w = $fc[$c]['width'] ?? ''; echo '<th' . ($w ? ' style="min-width:' . (int) $w . 'px"' : '') . '>' . htmlspecialchars((string) $c) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr>';
        foreach ($show as $c) {
            $v = $r[$c] ?? '';
            if ($v !== '' && isset($fmap[$c]) && $fmap[$c] !== '') {
                $dl = $pdo->prepare('SELECT label FROM dict_meta WHERE dict_key=? AND code=?'); $dl->execute([$fmap[$c], $v]);
                $hit = $dl->fetchColumn(); if ($hit) $v = $hit;
            }
            $cf = $fc[$c] ?? [];
            $style = '';
            if (!empty($cf['align'])) $style .= 'text-align:' . $cf['align'] . ';';
            if (!empty($cf['color'])) $style .= 'color:' . $cf['color'] . ';';
            if (!empty($cf['bgColor'])) $style .= 'background:' . $cf['bgColor'] . ';';
            if (!empty($cf['fontSize'])) $style .= 'font-size:' . (int) $cf['fontSize'] . 'px;';
            if (($cf['ftype'] ?? '') === 'currency' && is_numeric($v)) $v = '¥' . number_format((float) $v, 2);
            echo '<td style="' . $style . '">' . htmlspecialchars((string) $v) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody>';
    /* 汇总行 */
    $hasAgg = false; foreach ($fc as $cf) { if (!empty($cf['agg'])) { $hasAgg = true; break; } }
    if ($hasAgg && $rows) {
        echo '<tfoot><tr>';
        foreach ($show as $c) {
            $cf = $fc[$c] ?? []; $a = $cf['agg'] ?? '';
            $vals = array_map(function ($r) use ($c) { return is_numeric($r[$c] ?? null) ? (float) $r[$c] : null; }, $rows);
            $vals = array_filter($vals, function ($x) { return $x !== null; });
            $txt = '';
            if ($a === 'sum') $txt = number_format(array_sum($vals), 2);
            elseif ($a === 'count') $txt = (string) count($rows);
            elseif ($a === 'avg') $txt = $vals ? number_format(array_sum($vals) / count($vals), 2) : '';
            elseif ($a === 'max') $txt = $vals ? number_format(max($vals), 2) : '';
            elseif ($a === 'min') $txt = $vals ? number_format(min($vals), 2) : '';
            echo '<td class="tfoot">' . ($txt !== '' ? ($a === 'count' ? $txt : ($txt . ($a === 'sum' ? '' : ''))) : '') . '</td>';
        }
        echo '</tr></tfoot>';
    }
    echo '</table></div></body></html>';
    exit;
}
/* ✅ 可用 APP 列表（发布用） */
if ($path === '/api/appframe/apps' && $method === 'GET') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $apps = [];
    foreach ($pdo->query('SELECT a.*, (SELECT COUNT(*) FROM app_tabs t WHERE t.app_id=a.id) tabs FROM app_defs a ORDER BY a.id')->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $apps[] = ['id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'domain' => $a['domain'] ?? '', 'type' => $a['type'] ?? 'business', 'icon' => $a['icon'] ?? '📦', 'entity' => (string) ($a['entity'] ?? ''), 'tabs' => (int) $a['tabs']];
    }
    json_out(['ok' => true, 'apps' => $apps]);
}

/* 🏭 APP 引擎 API（配置驱动 APP · 保存记录/赞评/流程流转） */
/* 🔄 APP 生命周期：删除/停用/发布 */
if ($path === '/api/appframe/lifecycle' && $method === 'POST') {
    $me = currentUser(); if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
    $action = (string) ($d['action'] ?? '');
    if (!preg_match('/^[A-Z]{2}$/', $code)) { json_out(['ok' => false, 'error' => '无效代码']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT * FROM app_defs WHERE code=?'); $st->execute([$code]);
    $app = $st->fetch(PDO::FETCH_ASSOC);
    if (!$app) { json_out(['ok' => false, 'error' => 'APP不存在']); }
    $status = (string) ($app['status'] ?? 'draft');
    if ($action === 'delete') {
        if ($status === 'published') { json_out(['ok' => false, 'error' => '已发布APP不可删除，请先停用']); }
        $pdo->prepare('DELETE FROM app_tabs WHERE app_id=?')->execute([$app['id']]);
        $pdo->prepare('DELETE FROM app_grants WHERE app_code=?')->execute([$code]);
        $pdo->prepare('DELETE FROM meta_capability WHERE app_code=?')->execute([$code]);
        $pdo->prepare('DELETE FROM portal_apps WHERE code=?')->execute([$code]);
        $pdo->prepare('DELETE FROM app_defs WHERE id=?')->execute([$app['id']]);
        json_out(['ok' => true, 'action' => 'deleted']);
    }
    if ($action === 'disable') {
        $pdo->prepare("UPDATE app_defs SET enabled=0,status='draft' WHERE code=?")->execute([$code]);
        json_out(['ok' => true, 'action' => 'disabled']);
    }
    if ($action === 'publish') {
        $pdo->prepare("UPDATE app_defs SET enabled=1,status='published' WHERE code=?")->execute([$code]);
        // 发布时同步到portal_apps磁贴
        $has = $pdo->prepare('SELECT COUNT(*) FROM portal_apps WHERE code=?')->execute([$code]);
        $has = (int) $pdo->query("SELECT COUNT(*) FROM portal_apps WHERE code='$code'")->fetchColumn();
        if ($has == 0) {
            $pdo->prepare("INSERT INTO portal_apps (code,name,icon,url,engine,category,roles,sort) VALUES (?,?,?,?,?,?,?,28)")
                ->execute([$code, $app['name'], $app['icon'], '/appframe.php?code='.$code, (string)($app['engine'] ?? ''), (string)($app['domain'] ?? ''), '*']);
        }
        json_out(['ok' => true, 'action' => 'published']);
    }
    json_out(['ok' => false, 'error' => '未知操作: '.$action]);
}
/* 🔄 修改APP业务域 */
if ($path === '/api/appframe/domain' && $method === 'POST') {
    $me = currentUser(); if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
    $domain = trim((string) ($d['domain'] ?? ''));
    $pdo = Database::pdo();
    $pdo->prepare('UPDATE app_defs SET domain=? WHERE code=?')->execute([$domain, $code]);
    $pdo->prepare('UPDATE portal_apps SET category=? WHERE code=?')->execute([$domain, $code]);
    json_out(['ok' => true, 'domain' => $domain]);
}
/* 🔐 APP 授权 API（查询/添加/删除授权） */
if ($path === '/api/appframe/grant' && $method === 'GET') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $code = strtoupper(trim((string) ($_GET['app_code'] ?? '')));
    $pdo = Database::pdo();
    $grants = [];
    if ($code !== '') {
        $gs = $pdo->prepare('SELECT * FROM app_grants WHERE app_code=? ORDER BY id DESC');
        $gs->execute([$code]);
        foreach ($gs->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $grants[] = ['id' => (int) $g['id'], 'app_code' => $g['app_code'], 'scope' => $g['scope'], 'target_type' => $g['target_type'], 'target' => $g['target'], 'mode' => $g['mode'], 'tab_no' => (string) ($g['tab_no'] ?? '')];
        }
    }
    json_out(['ok' => true, 'grants' => $grants]);
}
if ($path === '/api/appframe/grant' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !DesignAccess::can($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }   /* 🔒 S1：放开 developer（老路 09-16 裁决） */
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string) ($d['action'] ?? '');
    $pdo = Database::pdo(); $now = date('Y-m-d H:i:s');
    if ($action === 'del') {
        $pdo->prepare('DELETE FROM app_grants WHERE id=?')->execute([(int) ($d['id'] ?? 0)]);
        json_out(['ok' => true]);
    }
    if ($action === 'add') {
        $code = strtoupper(trim((string) ($d['app_code'] ?? '')));
        $scope = (string) ($d['scope'] ?? 'app');
        $tt = (string) ($d['target_type'] ?? '*');
        $target = trim((string) ($d['target'] ?? ''));
        $mode = (string) ($d['mode'] ?? 'read');
        $tabNo = substr(trim((string) ($d['tab_no'] ?? '')), 0, 2); /* 页签级授权（空=整个 APP） */
        if ($tabNo !== '' && !preg_match('/^\d{2}$/', $tabNo)) { json_out(['ok' => false, 'error' => '页签号格式：2 数字']); }
        if (!in_array($scope, ['app', 'domain'], true) || !in_array($tt, ['*', 'user', 'role'], true) || !in_array($mode, ['read', 'sec', 'write'], true)) { json_out(['ok' => false, 'error' => '参数非法']); }
        if ($tt !== '*' && $target === '') { json_out(['ok' => false, 'error' => '指定用户/角色需填目标']); }
        if ($scope === 'domain') { $code = (string) ($d['domain'] ?? $code); $tabNo = ''; }
        /* P0-4 idempotent dedup (2026-09-28): skip if identical grant exists.
           key = app_code+scope+target_type+target+tab_no+mode; different mode = upgrade, allowed. */
        $dupChk = $pdo->prepare("SELECT id FROM app_grants WHERE app_code=? AND scope=? AND target_type=? AND target=? AND IFNULL(tab_no,'')=? AND mode=? LIMIT 1");
        $dupChk->execute([$code, $scope, $tt, $target, $tabNo, $mode]);
        $dupId = $dupChk->fetchColumn();
        if ($dupId !== false && $dupId !== null) {
            json_out(['ok' => true, 'id' => (int) $dupId, 'duplicated' => true, 'message' => '相同授权已存在·未重复添加']);
        }
        $pdo->prepare('INSERT INTO app_grants (app_code,scope,target_type,target,mode,tab_no,enabled,created_by,created_at) VALUES (?,?,?,?,?,?,1,?,?)')
            ->execute([$code, $scope, $tt, $target, $mode, $tabNo, (string) ($me['username'] ?? ''), $now]);
        json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
    }
    json_out(['ok' => false, 'error' => '未知操作']);
}
/* 🏭 APP 引擎写权限校验（非 admin 需 write 授权） */
function appCanWrite(string $code): bool {
    $u = $_SESSION['portal_user'] ?? null;
    if (!$u) return false;
    if (($u['role'] ?? '') === 'admin') { require_once __DIR__ . '/../core/OpLogService.php'; OpLogService::adminOverride('APP 访问权', 'admin 一票放行'); return true; }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT domain FROM app_defs WHERE code=?'); $st->execute([$code]);
    $domain = (string) $st->fetchColumn();
    $roles = (array) ($u['roles'] ?? []);
    $g = $pdo->prepare("SELECT mode FROM app_grants WHERE enabled=1 AND ((scope='app' AND app_code=?) OR (scope='domain' AND app_code=?)) AND (target_type='*' OR (target_type='user' AND target=?) OR (target_type='role' AND target IN ('" . implode("','", array_map(fn($r) => (string) $r, $roles)) . "'))) AND mode='write' LIMIT 1");
    $g->execute([$code, $domain, (string) ($u['username'] ?? '')]);
    return (bool) $g->fetchColumn();
}

if ($path === '/api/appframe/save' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $appCode = strtoupper(trim((string) ($d['app_code'] ?? '')));
    if (!appCanWrite($appCode)) { json_out(['ok' => false, 'error' => ['code' => 'DENY_WRITE']]); }
    $entity = trim((string) ($d['entity'] ?? '')); $id = (int) ($d['id'] ?? 0);
    $data = (array) ($d['data'] ?? []);
    if ($entity === '') { json_out(['ok' => false, 'error' => '实体为空']); }
    $pdo = Database::pdo();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($id > 0) { $pdo->prepare('UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?')->execute([$json, date('Y-m-d H:i:s'), $id]); }
    else {
        $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES (?,?,?,?,?)')
            ->execute([$entity, $json, (string) ($me['username'] ?? ''), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
    }
    // 🫀 数据河流：保存事件（轨道自生长原料）
    // 🔄 S4 2026-10-08（乙线·老路拍板）：payload 增带 user 供出站路由留痕；entity 已在事件列——OutboundRouteHandler 据 event_sub 订阅触发
    try { require_once __DIR__ . '/../core/EventBus.php'; EventBus::fire('record.save', $entity, $id, ['app_code' => $appCode, 'user' => (string) ($me['username'] ?? '')]); } catch (Throwable $e) {}
    // 🔄 S4 · 出站路由即时入队（事件订阅外显式触发·防 consume 惰性延迟；OutboundRoute 内部自闸：无路由零动作）
    try { require_once __DIR__ . '/../core/OutboundRoute.php'; $or = OutboundRoute::routes(); foreach ($or as $orr) { if (!empty($orr['enabled']) && (string) ($orr['entity'] ?? '') === $entity) { OutboundRoute::enqueueFromRecord($orr, $entity, $id, (string) ($me['username'] ?? 'system')); } } } catch (Throwable $e) {}
    json_out(['ok' => true, 'id' => $id]);
}
if ($path === '/api/appframe/comment' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO app_comments (app_code,entity,record_id,user,rating,comment,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([(string) ($d['app_code'] ?? ''), (string) ($d['entity'] ?? ''), (int) ($d['id'] ?? 0), (string) ($me['username'] ?? ''), (int) ($d['rating'] ?? 0), (string) ($d['comment'] ?? ''), date('Y-m-d H:i:s')]);
    json_out(['ok' => true]);
}
if ($path === '/api/appframe/status' && $method === 'POST') {
    $me = currentUser(); if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $appCode = strtoupper(trim((string) ($d['app_code'] ?? '')));
    if (!appCanWrite($appCode)) { json_out(['ok' => false, 'error' => ['code' => 'DENY_WRITE']]); }
    $entity = trim((string) ($d['entity'] ?? '')); $id = (int) ($d['id'] ?? 0); $to = trim((string) ($d['to_status'] ?? ''));
    if ($entity === '' || $id <= 0 || $to === '') { json_out(['ok' => false, 'error' => '参数不全']); }
    $pdo = Database::pdo();
    $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?'); $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { json_out(['ok' => false, 'error' => '记录不存在']); }
    $data = json_decode((string) $row['data_json'], true) ?: [];
    // 状态字段（字段名含 status）
    $statusField = '';
    $fs = $pdo->prepare('SELECT field FROM field_meta WHERE entity=?'); $fs->execute([$entity]);
    foreach ($fs->fetchAll(PDO::FETCH_ASSOC) as $f) { if (stripos($f['field'], 'status') !== false) { $statusField = $f['field']; break; } }
    if ($statusField === '') { json_out(['ok' => false, 'error' => '实体无状态字段']); }
    $from = (string) ($data[$statusField] ?? '');
    $data[$statusField] = $to;
    $pdo->prepare('UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?')->execute([json_encode($data, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $id]);
    $pdo->prepare('INSERT INTO app_status_logs (app_code,entity,record_id,from_status,to_status,operator,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([(string) ($d['app_code'] ?? ''), $entity, $id, $from, $to, (string) ($me['username'] ?? ''), date('Y-m-d H:i:s')]);
    try { require_once __DIR__ . '/../core/EventBus.php'; EventBus::fire('flow.change', $entity, $id, ['app_code' => $appCode, 'from' => $from, 'to' => $to, 'user' => (string) ($me['username'] ?? '')]); } catch (Throwable $e) {}
    json_out(['ok' => true]);
}

/* 🧰 数据中心清单 API（字段/字典/查询分析 · 8 域分类 · APP/页签代号） */