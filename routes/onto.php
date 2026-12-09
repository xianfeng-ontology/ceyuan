<?php
/* 本体路由（K1-K5 · 2026-10-24 基如山位）
   GET  /api/onto/validate         本体一致性校验（孤儿/断链/未实现动作/测试残留/待裁别名）
   GET  /api/onto/actions?entity=  对象动作清单
   POST /api/onto/action/run       执行动作（agent 真调+留痕；非 agent 返回描述）
   GET  /api/onto/relations?entity= 关系清单
   GET  /api/onto/traverse?entity=&depth= 沿关系遍历
   GET  /api/onto/reuse            复用率（对象被表单/APP/员工/动作/关系引用）
   POST /api/onto/export           导出本体包 + 版本行
   POST /api/onto/import-dryrun    导入预检（不写库）
   GET  /api/onto/metric/list      指标定义清单（含 computable）
   GET  /api/onto/metric/compute?code= 指标统一计算
   铁律：全部登录闸；只读为主；动作执行不直写业务库。 */
if (str_starts_with($path, '/api/onto') || str_starts_with($path, '/api/master') || str_starts_with($path, '/api/kb') || str_starts_with($path, '/api/quote') || str_starts_with($path, '/api/session') || str_starts_with($path, '/api/harness') || str_starts_with($path, '/api/term') || str_starts_with($path, '/api/mcp') || str_starts_with($path, '/api/pilot') || str_starts_with($path, '/api/layer') || str_starts_with($path, '/api/arch') || str_starts_with($path, '/api/orgview')) {
    $me = currentUser();
    $rawBody = $method === 'POST' ? (string) file_get_contents('php://input') : '';
    /* 🔗 纠偏L1（2026-10-24）：引擎签名双通道——鲜锋部门门面只做 API 引用（不建运行时），
       跨端口会话不共享，故允许 EngineAuth 机器身份（php-cgi 无 getallheaders，从 $_SERVER 取头）。 */
    if (!$me) {
        require_once __DIR__ . '/../core/EngineAuth.php';
        $sig = [];
        foreach ($_SERVER as $k => $v) { if (str_starts_with((string) $k, 'HTTP_X_SIG_')) { $sig[str_replace('_', '-', substr((string) $k, 5))] = $v; } }
        if ($sig && EngineAuth::verify($method, $path, $rawBody, $sig)) {
            $me = ['username' => 'engine:dept', 'role' => 'admin', 'roles' => ['admin'], 'display' => '部门门面'];
        }
    }
    /* T4（2026-10-26）：API 词元（只读、按所有者身份；吊销即 401） */
    if (!$me) {
        $token = (string) ($_SERVER['HTTP_X_API_TOKEN'] ?? '');
        if ($token !== '') {
            require_once __DIR__ . '/../core/TermCatalogService.php';
            $owner = TermCatalogService::verifyToken($token);
            if ($owner !== null) { $me = ['username' => 'token:' . $owner, 'role' => 'viewer', 'roles' => ['viewer'], 'display' => 'API 词元（只读）']; }
        }
    }
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $meName = (string) ($me['username'] ?? '');
    $d = $method === 'POST' ? (json_decode($rawBody, true) ?: []) : [];
    require_once __DIR__ . '/../core/OntoService.php';

    if ($path === '/api/onto/validate' && $method === 'GET') { json_out(OntoService::validate()); }
    if ($path === '/api/onto/actions' && $method === 'GET') { json_out(['ok' => true, 'actions' => OntoService::actions((string) ($_GET['entity'] ?? ''))]); }

    /* 📝 能力问题/验收题（第二篇本体文章 · 差异① · 2026-11-24） */
    if (str_starts_with($path, '/api/onto/competency')) {
        require_once __DIR__ . '/../core/CompetencyService.php';
        if ($path === '/api/onto/competency/list' && $method === 'GET') {
            json_out(CompetencyService::list((int) ($_GET['limit'] ?? 100)));
        }
        if ($path === '/api/onto/competency/triage' && $method === 'GET') {
            json_out(CompetencyService::triageGuide());
        }
        if ($path === '/api/onto/competency/save' && $method === 'POST') {
            json_out(CompetencyService::save($d, $meName));
        }
        if ($path === '/api/onto/competency/check' && $method === 'POST') {
            json_out(CompetencyService::check(
                (int) ($d['id'] ?? 0),
                !empty($d['pass']),
                trim((string) ($d['fail_reason'] ?? '')),
                $meName
            ));
        }
        if ($path === '/api/onto/competency/delete' && $method === 'POST') {
            json_out(CompetencyService::delete((int) ($d['id'] ?? 0), $meName));
        }
        json_out(['ok' => false, 'error' => '未知能力题操作']);
    }

    /* 🏢 部门门面专用（鲜锋只读）：五件套检查 + 编排台账 */
    if ($path === '/api/onto/dept-agents' && $method === 'GET') {
        require_once __DIR__ . '/../core/AgentOnboardService.php';
        json_out(AgentOnboardService::check());
    }
    if ($path === '/api/onto/dept-tasks' && $method === 'GET') {
        require_once __DIR__ . '/../core/OrchestrateService.php';
        json_out(['ok' => true, 'tasks' => OrchestrateService::list((int) ($_GET['limit'] ?? 30))]);
    }
    /* 🧱 纠偏M1（2026-10-24）：主数据第一公里——重复检测/健康度/规则库 */
    if ($path === '/api/master/dups' && $method === 'GET') {
        require_once __DIR__ . '/../core/MasterDataService.php';
        json_out(MasterDataService::duplicates());
    }
    if ($path === '/api/master/health' && $method === 'GET') {
        require_once __DIR__ . '/../core/MasterDataService.php';
        json_out(MasterDataService::health());
    }
    if ($path === '/api/master/rules' && $method === 'GET') {
        require_once __DIR__ . '/../core/MasterDataService.php';
        json_out(MasterDataService::rules());
    }
    if ($path === '/api/master/merge-drafts' && $method === 'GET') {
        require_once __DIR__ . '/../core/MasterDataService.php';
        json_out(MasterDataService::mergeDrafts());
    }
    if ($path === '/api/master/rule' && $method === 'POST') {
        require_once __DIR__ . '/../core/MasterDataService.php';
        json_out(MasterDataService::addRule($d, $meName));
    }
    /* 🛡️ 纠偏N1/N2（2026-10-24）：影子模式（只记不动→一致率→放权） */
    if ($path === '/api/onto/shadow/summary' && $method === 'GET') {
        json_out(OntoService::shadowSummary((int) ($_GET['id'] ?? 0)));
    }
    if ($path === '/api/onto/shadow/record' && $method === 'POST') {
        json_out(OntoService::shadowRecord((int) ($d['action_id'] ?? 0), $d, $meName));
    }
    /* 💰 纠偏N3（2026-10-24）：避免损失账 */
    if ($path === '/api/onto/value' && $method === 'POST') {
        require_once __DIR__ . '/../core/ValueService.php';
        json_out(ValueService::record($d, $meName));
    }
    if ($path === '/api/onto/value/summary' && $method === 'GET') {
        require_once __DIR__ . '/../core/ValueService.php';
        json_out(ValueService::summary((string) ($_GET['period'] ?? '')));
    }
    /* 🕒 纠偏M2（2026-10-24）：对象时间线 + 发现时延 + 业务事件 */
    if ($path === '/api/onto/object-timeline' && $method === 'GET') {
        require_once __DIR__ . '/../core/ObjectTimelineService.php';
        json_out(ObjectTimelineService::timeline((string) ($_GET['entity'] ?? ''), (int) ($_GET['id'] ?? 0)));
    }
    if ($path === '/api/onto/discovery-latency' && $method === 'GET') {
        require_once __DIR__ . '/../core/ObjectTimelineService.php';
        json_out(ObjectTimelineService::discoveryLatency((int) ($_GET['days'] ?? 30)));
    }
    if ($path === '/api/onto/business-events' && $method === 'GET') {
        require_once __DIR__ . '/../core/ObjectTimelineService.php';
        json_out(ObjectTimelineService::businessEvents((int) ($_GET['days'] ?? 30)));
    }
    if ($path === '/api/onto/action/run' && $method === 'POST') {
        $aid = (int) ($d['id'] ?? 0);
        if ($aid <= 0) { json_out(['ok' => false, 'error' => '缺少动作 id']); }
        $payload = (array) ($d['payload'] ?? []);
        if (!empty($d['confirm'])) { $payload['confirm'] = true; }   /* N2：顶层 confirm 传进执行器 */
        json_out(OntoService::actionRun($aid, $payload, $meName));
    }
    if ($path === '/api/onto/relations' && $method === 'GET') { json_out(['ok' => true, 'relations' => OntoService::relations((string) ($_GET['entity'] ?? ''))]); }
    if ($path === '/api/onto/traverse' && $method === 'GET') {
        $e = trim((string) ($_GET['entity'] ?? ''));
        if ($e === '') { json_out(['ok' => false, 'error' => '缺少 entity']); }
        json_out(OntoService::traverse($e, (int) ($_GET['depth'] ?? 2)));
    }
    if ($path === '/api/onto/reuse' && $method === 'GET') { json_out(OntoService::reuse()); }
    if ($path === '/api/onto/aliases' && $method === 'GET') { json_out(['ok' => true, 'aliases' => OntoService::aliases()]); }
    /* 👤 纠偏L3（2026-10-24）：外部主体模型 v1（客户/供应商规则特征） */
    if ($path === '/api/onto/subject' && $method === 'GET') {
        require_once __DIR__ . '/../core/SubjectProfileService.php';
        json_out(SubjectProfileService::profile((string) ($_GET['type'] ?? 'customer'), (string) ($_GET['key'] ?? '')));
    }
    if ($path === '/api/onto/export' && $method === 'POST') { json_out(OntoService::export($meName)); }
    if ($path === '/api/onto/import-dryrun' && $method === 'POST') { json_out(OntoService::importDryRun((array) ($d['package'] ?? []))); }
    if (str_starts_with($path, '/api/onto/metric')) {
        require_once __DIR__ . '/../core/MetricService.php';
        if ($path === '/api/onto/metric/list' && $method === 'GET') { json_out(['ok' => true, 'metrics' => MetricService::list()]); }
        if ($path === '/api/onto/metric/compute' && $method === 'GET') {
            $code = trim((string) ($_GET['code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => '缺少 code']); }
            json_out(MetricService::compute($code));
        }
    }
    /* 📖 T0–T5（2026-10-26）：术语目录/认证/冲突/解析/词元/MCP */
    if (str_starts_with($path, '/api/term/')) {
        require_once __DIR__ . '/../core/TermCatalogService.php';
        if ($path === '/api/term/discover' && $method === 'GET') { json_out(TermCatalogService::discover((int) ($_GET['top'] ?? 50))); }
        if ($path === '/api/term/seed' && $method === 'POST') { json_out(TermCatalogService::seed((int) ($d['top'] ?? 50))); }
        if ($path === '/api/term/list' && $method === 'GET') { json_out(TermCatalogService::list((string) ($_GET['status'] ?? ''))); }
        if ($path === '/api/term/certify' && $method === 'POST') { json_out(TermCatalogService::certify((int) ($d['id'] ?? 0), $meName, $d)); }
        if ($path === '/api/term/conflicts' && $method === 'GET') { json_out(TermCatalogService::conflicts()); }
        if ($path === '/api/term/detect-conflicts' && $method === 'POST') { json_out(TermCatalogService::detectConflicts()); }
        if ($path === '/api/term/resolve-conflict' && $method === 'POST') { json_out(TermCatalogService::resolveConflict((int) ($d['id'] ?? 0), (string) ($d['decision'] ?? ''), $meName)); }
        if ($path === '/api/term/resolve' && $method === 'POST') { json_out(TermCatalogService::resolve((string) ($d['question'] ?? ''), $meName)); }
        if ($path === '/api/term/tokens' && $method === 'GET') { json_out(TermCatalogService::listTokens($meName)); }
        if ($path === '/api/term/token' && $method === 'POST') { json_out(TermCatalogService::createToken((string) ($d['name'] ?? ''), $meName, (int) ($d['ttl_days'] ?? 30))); }
        if ($path === '/api/term/token/revoke' && $method === 'POST') { json_out(TermCatalogService::revokeToken((int) ($d['id'] ?? 0), $meName)); }
        if ($path === '/api/term/stats' && $method === 'GET') { json_out(TermCatalogService::stats()); }
        json_out(['ok' => false, 'error' => '未知术语操作']);
    }
    /* 🔌 T4 MCP（JSON-RPC over HTTP；词元或会话均可） */
    if ($path === '/api/mcp' && $method === 'POST') {
        require_once __DIR__ . '/../core/TermCatalogService.php';
        require_once __DIR__ . '/../core/RateGateService.php';
        /* 🚦 只读限流（2026-12-03）：外部 Agent 打 MCP 最无节制，先在读侧拒（默认 60 次/分钟/主体）。
           主语优先取会话用户，无会话则按 IP；配额走 sys_config（rate:read:mcp）。 */
        $actor = trim((string) $meName);
        if ($actor === '') { $actor = (string) ($_SERVER['REMOTE_ADDR'] ?? 'anon'); }
        if ($gate = RateGateService::guard('mcp', ['username' => $actor], RateGateService::limitFor('read', 'mcp', 60))) {
            http_response_code(429);
            json_out($gate);
        }
        json_out(TermCatalogService::mcp($d, $meName));
    }
    /* 🧩 P0-② 证据链（2026-11-30）：文档→实体抽取 → 人工裁决 → 入图
       默认 local 词典识别，不外发；llm 通道受 CEYUAN_LLM_OUTBOUND 闸门保护。 */
    if (str_starts_with($path, '/api/evidence/')) {
        require_once __DIR__ . '/../core/EvidenceGraphService.php';
        if ($path === '/api/evidence/stats' && $method === 'GET') { json_out(EvidenceGraphService::stats()); }
        if ($path === '/api/evidence/pending' && $method === 'GET') { json_out(['ok' => true, 'rows' => EvidenceGraphService::pending((int) ($_GET['top'] ?? 20))]); }
        if ($path === '/api/evidence/extract' && $method === 'POST') {
            $docId = (int) ($d['doc_id'] ?? 0);
            if ($docId <= 0) { json_out(['ok' => false, 'error' => 'doc_id 必填']); }
            json_out(EvidenceGraphService::extract($docId, (string) ($d['mode'] ?? 'local')));
        }
        if ($path === '/api/evidence/decide' && $method === 'POST') {
            json_out(EvidenceGraphService::decide((int) ($d['id'] ?? 0), (string) ($d['decision'] ?? ''), $meName));
        }
        if ($path === '/api/evidence/promote' && $method === 'POST') {
            json_out(EvidenceGraphService::promote((int) ($d['id'] ?? 0)));
        }
        json_out(['ok' => false, 'error' => '未知证据链操作']);
    }
    /* ⚖️ P1-④ 文档级冲突（2026-11-30）：同指标跨文档取值不同，并列保留、人工裁决 */
    if (str_starts_with($path, '/api/kb-conflict/')) {
        require_once __DIR__ . '/../core/KbConflictService.php';
        if ($path === '/api/kb-conflict/list' && $method === 'GET') { json_out(KbConflictService::list((string) ($_GET['status'] ?? 'open'), (int) ($_GET['top'] ?? 100))); }
        if ($path === '/api/kb-conflict/stats' && $method === 'GET') { json_out(KbConflictService::stats()); }
        if ($path === '/api/kb-conflict/detect' && $method === 'POST') { json_out(KbConflictService::detectFromEvidence((int) ($d['top'] ?? 200))); }
        if ($path === '/api/kb-conflict/add' && $method === 'POST') {
            json_out(KbConflictService::add((string) ($d['subject'] ?? ''), (int) ($d['doc_a'] ?? 0), (string) ($d['value_a'] ?? ''),
                (int) ($d['doc_b'] ?? 0), (string) ($d['value_b'] ?? ''), (string) ($d['note'] ?? ''), $meName));
        }
        if ($path === '/api/kb-conflict/resolve' && $method === 'POST') {
            json_out(KbConflictService::resolve((int) ($d['id'] ?? 0), (string) ($d['decision'] ?? ''), $meName));
        }
        json_out(['ok' => false, 'error' => '未知冲突操作']);
    }
    /* 🕸️ P1-⑥ 跨文档两跳检索（2026-11-30）：每跳留痕，无据显式标注 */
    if ($path === '/api/multihop/search' && $method === 'POST') {
        require_once __DIR__ . '/../core/MultiHopService.php';
        json_out(MultiHopService::search((string) ($d['query'] ?? ''), (int) ($d['top'] ?? 5), $meName));
    }
    /* ✅ P3-⑩ 检索类验收题（2026-11-30）：复用 onto_competency，回测留痕 */
    if (str_starts_with($path, '/api/retrieval-eval/')) {
        require_once __DIR__ . '/../core/RetrievalEvalService.php';
        if ($path === '/api/retrieval-eval/list' && $method === 'GET') {
            json_out(RetrievalEvalService::listing());
        }
        if ($path === '/api/retrieval-eval/seed' && $method === 'POST') {
            json_out(RetrievalEvalService::seed());
        }
        if ($path === '/api/retrieval-eval/run' && $method === 'POST') {
            $code = trim((string) ($d['code'] ?? ''));
            json_out($code !== '' ? RetrievalEvalService::runOne($code) : RetrievalEvalService::runAll());
        }
        json_out(['ok' => false, 'error' => '未知验收题操作']);
    }
    /* 🧠 R1–R5（2026-10-26）：Harness 执行壳 + 六环门 + 路由 */
    if (str_starts_with($path, '/api/harness/')) {
        require_once __DIR__ . '/../core/AgentHarness.php';
        if ($path === '/api/harness/route' && $method === 'POST') { json_out(AgentHarness::route($d)); }
        if ($path === '/api/harness/run' && $method === 'POST') {
            $actor = ['username' => $meName, 'kind' => 'human'];
            $d['text'] = (string) ($d['text'] ?? '');
            if ($d['text'] === '') { json_out(['ok' => false, 'error' => 'text 必填']); }
            json_out(AgentHarness::execute($d, $actor));
        }
        if ($path === '/api/harness/get' && $method === 'GET') { json_out(AgentHarness::get((int) ($_GET['id'] ?? 0))); }
        if ($path === '/api/harness/resume' && $method === 'POST') { json_out(AgentHarness::resume((int) ($d['id'] ?? 0), (string) ($d['token'] ?? ''))); }
        if ($path === '/api/harness/rings' && $method === 'GET') { json_out(AgentHarness::ringsStats()); }
        json_out(['ok' => false, 'error' => '未知 Harness 操作']);
    }
    /* 🧵 K1–K5（2026-10-26）：事件叙事层（会话/摘要卡/回写） */
    if (str_starts_with($path, '/api/session/')) {
        require_once __DIR__ . '/../core/SessionStoryService.php';
        if ($path === '/api/session/list' && $method === 'GET') {
            json_out(SessionStoryService::sessions((string) ($_GET['entity'] ?? ''), (int) ($_GET['id'] ?? 0), (int) ($_GET['gap'] ?? 30)));
        }
        if ($path === '/api/session/summary/enqueue' && $method === 'POST') {
            json_out(SessionStoryService::enqueue((string) ($d['entity'] ?? ''), (int) ($d['id'] ?? 0), $meName));
        }
        if ($path === '/api/session/cards' && $method === 'GET') {
            json_out(SessionStoryService::cards((string) ($_GET['entity'] ?? ''), (int) ($_GET['id'] ?? 0)));
        }
        if ($path === '/api/session/card/confirm' && $method === 'POST') {
            json_out(SessionStoryService::confirmCard((int) ($d['card_id'] ?? 0), $meName, (string) ($d['action'] ?? 'confirm')));
        }
        if ($path === '/api/session/card/writeback' && $method === 'POST') {
            json_out(SessionStoryService::writeback((int) ($d['card_id'] ?? 0), $meName, (int) ($d['flow_id'] ?? 787)));
        }
        if ($path === '/api/session/evidence' && $method === 'GET') { json_out(SessionStoryService::evidenceStats()); }
        if ($path === '/api/session/derived' && $method === 'GET') {
            $eid = (int) ($_GET['event_id'] ?? 0);
            $pdo2 = Database::pdo();
            $st = $pdo2->prepare("SELECT id,subject_type,subject_id,chosen,derived_from,created_at FROM decision_trace WHERE derived_from LIKE ? ORDER BY id DESC LIMIT 20");
            $st->execute(['%' . $eid . '%']);
            $st2 = $pdo2->prepare("SELECT id,entity,entity_id,card_type,title,derived_from,created_at FROM session_cards WHERE derived_from LIKE ? ORDER BY id DESC LIMIT 20");
            $st2->execute(['%' . $eid . '%']);
            json_out(['ok' => true, 'event_id' => $eid, 'traces' => $st->fetchAll(PDO::FETCH_ASSOC), 'cards' => $st2->fetchAll(PDO::FETCH_ASSOC)]);
        }
        json_out(['ok' => false, 'error' => '未知会话操作']);
    }
    /* 💰 纠偏B1–B3（2026-10-24）：非标报价初稿（硬规则 + 人工闸 + 偏差） */
    if (str_starts_with($path, '/api/quote/')) {
        require_once __DIR__ . '/../core/QuoteService.php';
        if ($path === '/api/quote/similar' && $method === 'GET') { json_out(['ok' => true, 'candidates' => QuoteService::similar((string) ($_GET['q'] ?? ''), 5)]); }
        if ($path === '/api/quote/draft' && $method === 'POST') { json_out(QuoteService::draft($d, $meName)); }
        if ($path === '/api/quote/confirm' && $method === 'POST') { json_out(QuoteService::confirm((int) ($d['id'] ?? 0), $d, $meName)); }
        if ($path === '/api/quote/list' && $method === 'GET') { json_out(QuoteService::listDrafts((int) ($_GET['limit'] ?? 30))); }
        if ($path === '/api/quote/deviation' && $method === 'GET') { json_out(QuoteService::deviationStats()); }
        if ($path === '/api/quote/suppliers' && $method === 'GET') { json_out(QuoteService::suppliers()); }
        if ($path === '/api/quote/approve' && $method === 'POST') {
            $role = (string) ($me['role'] ?? '');
            if (!in_array($role, ['admin', 'manager', 'director'], true)) { json_out(['ok' => false, 'error' => '主管及以上才能审批报价']); }
            json_out(QuoteService::approve((int) ($d['id'] ?? 0), $meName, (string) ($d['note'] ?? '')));
        }
        json_out(['ok' => false, 'error' => '未知报价操作']);
    }
    /* 📚 纠偏O1–O5（2026-10-24）：知识萃取试点（问题库/帕累托/采集/查询闭环/测验/四指标） */
    if (str_starts_with($path, '/api/kb/')) {
        require_once __DIR__ . '/../core/KnowledgePilotService.php';
        if ($path === '/api/kb/question' && $method === 'POST') { json_out(KnowledgePilotService::addQuestion($d)); }
        if ($path === '/api/kb/pareto' && $method === 'GET') { json_out(KnowledgePilotService::pareto((int) ($_GET['n'] ?? 30))); }
        if ($path === '/api/kb/capture' && $method === 'POST') { json_out(KnowledgePilotService::addCapture($d, $meName)); }
        if ($path === '/api/kb/query-log' && $method === 'POST') { json_out(KnowledgePilotService::logQuery($d)); }
        if ($path === '/api/kb/quiz' && $method === 'POST') { json_out(KnowledgePilotService::submitQuiz($meName, (array) ($d['answers'] ?? []))); }
        if ($path === '/api/kb/metrics' && $method === 'GET') { json_out(KnowledgePilotService::metrics()); }
        if ($path === '/api/kb/pilot' && $method === 'GET') { json_out(KnowledgePilotService::pilot()); }
        json_out(['ok' => false, 'error' => '未知知识操作']);
    }
    /* P2（2026-10-27）：报价两级审批 */
    if ($path === '/api/quote/approve' && $method === 'POST') {
        require_once __DIR__ . '/../core/QuoteService.php';
        $role = (string) ($me['role'] ?? '');
        if (!in_array($role, ['admin', 'manager', 'director'], true)) { json_out(['ok' => false, 'error' => '主管及以上才能审批报价']); }
        json_out(QuoteService::approve((int) ($d['id'] ?? 0), $meName, (string) ($d['note'] ?? '')));
    }
    /* 🤝 U0–U5 + X1–X4：AI 提效试点 */
    if (str_starts_with($path, '/api/pilot/')) {
        require_once __DIR__ . '/../core/PilotService.php';
        if ($path === '/api/pilot/list' && $method === 'GET') { json_out(PilotService::listPilots()); }
        if ($path === '/api/pilot/summary' && $method === 'GET') { json_out(PilotService::summary()); }
        if ($path === '/api/pilot/detail' && $method === 'GET') { json_out(PilotService::detail((int) ($_GET['id'] ?? 0))); }
        if ($path === '/api/pilot/create' && $method === 'POST') { json_out(PilotService::create($d, $meName)); }
        if ($path === '/api/pilot/contract' && $method === 'POST') { json_out(PilotService::contract((int) ($d['pilot_id'] ?? 0), $d, $meName)); }
        if ($path === '/api/pilot/baseline' && $method === 'POST') { json_out(PilotService::baseline((int) ($d['pilot_id'] ?? 0), $d, $meName)); }
        if ($path === '/api/pilot/mine' && $method === 'GET') { json_out(PilotService::mine($meName)); }
        if ($path === '/api/pilot/baseline/delete' && $method === 'POST') { json_out(PilotService::deleteBaseline((int) ($d['id'] ?? 0), $meName)); }
        if ($path === '/api/pilot/first-win' && $method === 'POST') { json_out(PilotService::firstWin((int) ($d['pilot_id'] ?? 0), $d, $meName)); }
        if ($path === '/api/pilot/first-wins' && $method === 'GET') { json_out(PilotService::firstWins((int) ($_GET['pilot_id'] ?? 0))); }
        if ($path === '/api/pilot/case' && $method === 'POST') { json_out(PilotService::caseCard((int) ($d['pilot_id'] ?? 0), $d, $meName)); }
        if ($path === '/api/pilot/cases' && $method === 'GET') { json_out(PilotService::cases((int) ($_GET['pilot_id'] ?? 0))); }
        if ($path === '/api/pilot/check' && $method === 'POST') { json_out(PilotService::contractCheck((int) ($d['pilot_id'] ?? 0), $d, $meName)); }
        if ($path === '/api/pilot/latest-check' && $method === 'GET') { json_out(['ok' => true, 'check' => PilotService::latestCheck((int) ($_GET['pilot_id'] ?? 0))]); }
        if ($path === '/api/pilot/metric' && $method === 'POST') { json_out(PilotService::metric((int) ($d['pilot_id'] ?? 0), $d)); }
        if ($path === '/api/pilot/decide' && $method === 'POST') { json_out(PilotService::decide((int) ($d['pilot_id'] ?? 0), $d, $meName)); }
        json_out(['ok' => false, 'error' => '未知试点操作']);
    }
    /* 🧱 J1/K1/K2/O1/G2：落地三层 */
    if (str_starts_with($path, '/api/layer/')) {
        require_once __DIR__ . '/../core/LayerService.php';
        if ($path === '/api/layer/cards/gen' && $method === 'POST') { json_out(LayerService::genJobCards()); }
        if ($path === '/api/layer/cards' && $method === 'GET') { json_out(LayerService::jobCards()); }
        if ($path === '/api/layer/card/certify' && $method === 'POST') { json_out(LayerService::certifyCard((string) ($d['agent_code'] ?? ''), $meName)); }
        if ($path === '/api/layer/knowledge/classify' && $method === 'POST') { json_out(LayerService::classifyKnowledge()); }
        if ($path === '/api/layer/knowledge/stats' && $method === 'GET') { json_out(LayerService::knowledgeStats()); }
        if ($path === '/api/layer/knowledge/certify' && $method === 'POST') { json_out(LayerService::certifyKnowledge((int) ($d['id'] ?? 0), (string) ($d['owner'] ?? ''), $meName)); }
        if ($path === '/api/layer/sop/gen' && $method === 'POST') { json_out(LayerService::sopGenerate()); }
        if ($path === '/api/layer/updates/suggest' && $method === 'POST') { json_out(LayerService::suggestUpdates()); }
        if ($path === '/api/layer/updates' && $method === 'GET') { json_out(LayerService::updates()); }
        if ($path === '/api/layer/update/confirm' && $method === 'POST') { json_out(LayerService::confirmUpdate((int) ($d['id'] ?? 0), $meName)); }
        if ($path === '/api/layer/template/export' && $method === 'POST') { json_out(LayerService::exportTemplate((string) ($d['name'] ?? '模板'), $meName)); }
        if ($path === '/api/layer/templates' && $method === 'GET') { json_out(LayerService::templates()); }
        if ($path === '/api/layer/template/dryrun' && $method === 'POST') { json_out(LayerService::importDryRun((array) ($d['pack'] ?? []))); }
        json_out(['ok' => false, 'error' => '未知三层操作']);
    }
    /* 🧭 N1：六层自评 */
    if ($path === '/api/arch/matrix' && $method === 'GET') {
        require_once __DIR__ . '/../core/ArchMatrixService.php';
        json_out(ArchMatrixService::matrix());
    }
    /* 🏢 D 场景组织 */
    if (str_starts_with($path, '/api/orgview/')) {
        require_once __DIR__ . '/../core/OrgService.php';
        if ($path === '/api/orgview/tree' && $method === 'GET') { json_out(OrgService::tree()); }
        if ($path === '/api/orgview/people' && $method === 'GET') { json_out(OrgService::people()); }
        if ($path === '/api/orgview/stats' && $method === 'GET') { json_out(OrgService::stats()); }
        json_out(['ok' => false, 'error' => '未知组织操作']);
    }
    json_out(['ok' => false, 'error' => '未知本体操作']);
}
