<?php
/**
 * 策元 · 本体平台（Portal @8080）
 * 登录即桌面：APP 图标网格（按权限）→ 页签系统（iframe 单主屏）→ 顶部工具条（扫码/待办/命令/头像）
 */

error_reporting(E_ALL & ~E_DEPRECATED);
/* 🛡 2026-09-24 掘其用 · 输出缓冲（配合 json_out 的 ob_end_clean）：
   任何 Warning/Notice 先落进缓冲区，json_out 时统一丢弃 ⇒ **一处 Warning 不再污染整个 JSON 响应**。 */
if (!ob_get_level()) { ob_start(); }

/* 🔒 C-1（表单中心架构链 · C 立单 · 填无漏 2026-09-16）· pretty-path 路由补齐
   问题（实测 4/4）：顶层页面只有 `.php` 路径可用 ⇒ `/flows-admin` `/flow-center` `/form-designer`
        `/entity-modeling` 一律 404（body「404」）—— 对外表现为「页面不存在」的断链。
   口径：白名单映射（仅 GET）；**放在 session/require 之前**分流 —— 目标页自身会 session_start()，
        避免"二次 start"告警污染输出。未命中者行为不变（仍走末尾 404）。
   判据：GET /flows-admin ⇒ 200 且标题「流程管理台」；/flow-center、/flow-designer、/form-designer、/entity-modeling 同理。
   证伪：任一白名单路径仍 404 ⇒ 本修法无效。 */
$__prettyTop = [
    '/flows-admin'     => 'flows-admin.php',
    '/flow-center'     => 'flow-center.php',
    '/flow-designer'   => 'flow-designer.php',
    '/form-designer'   => 'form-designer.php',
    '/entity-modeling' => 'entity-modeling.php',
];
$__pp = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if (isset($__prettyTop[$__pp]) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    require __DIR__ . '/' . $__prettyTop[$__pp];
    exit;
}

/* 🔓 跨引擎只读页通道（2026-09-17 掘其用 · 方案三 S1 · 老路裁定）
   问题：他引擎要"看"策元的能力（如鲜锋嵌策元「本体中心」），若各自重造一份 ⇒ 必然漂移
        （违宪法纠正 #1207：策元=唯一维护方，他引擎只引用）。
   口径：**带 EngineAuth 签名的后端请求 + 命中只读白名单** ⇒ 以只读态放行该页；
        无签名/非白名单/非 GET ⇒ **行为零变化**（仍走下面的 session 登录闸，与改前完全一致）。
   位置：**必须在 session_start() 之前**（沿用上面 C-1 的既有范式）——目标页自身会 session_start()，
        在此之后调用会引发"二次 start"告警污染输出。
   安全（老路三裁）：①签名仅引擎间（绝不下发浏览器）②只放公共只读内容 ③留痕只记首次/异常。
   🔒 白名单默认空 = 谁都不许（在 config/engines.php 的 cross_read_pages 显式开启）。
   判据：白名单空 ⇒ 本闸不介入（现有页面行为逐字不变）；白名单开且带合法签名 ⇒ 放行该页；带错签名/无签名 ⇒ 与关闭时同。
   证伪：白名单为空时，任一页面出现"多一次 302/401/白屏" ⇒ 本闸有副作用，修法无效。 */
require_once __DIR__ . '/core/CrossReadGate.php';
CrossReadGate::dispatchIfCrossRead();

/* 🔐 跨服务器 SSO：票据登录在门户 iframe（跨站）中下发会话 cookie，
   仅对该端点设置 SameSite=None; Secure；其余请求的会话策略逐字不变。 */
if (rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') === '/api/v1/sso/login') {
    @session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true,
                                'httponly' => true, 'samesite' => 'None']);
}
session_start();

/* 🔒 会话超时闸（掘其用 2026-09-22 · 老路令）：让 sys_config.session_timeout 真生效
   —— 原配置项可改但**三引擎均无实现**（"配置中心在撒谎"）。
   口径：读不到配置⇒默认 24h；0=不限；超时⇒清会话+留痕+重定向（AJAX/API 回 401 JSON）。 */
require_once __DIR__ . '/core/SessionGuard.php';

require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';

/* 🔒 会话超时闸（掘其用 2026-09-22）：让 sys_config.session_timeout 真生效。
   ⚠️ **必须放在 Database/Config 加载之后** —— 本闸内部会调 Config::get()，
      若在 Config 就绪前执行，会触发配置缓存被写成空数组，导致**配置中心整页丢失**（P0 教训）。 */
SessionGuard::enforce();
require_once __DIR__ . '/core/ModelRouter.php';
require_once __DIR__ . '/app/Services/LlmClient.php';
require_once __DIR__ . '/app/Services/DocFetcher.php';
require_once __DIR__ . '/app/Services/IntegrationBrainService.php';
require_once __DIR__ . '/app/Services/TransformService.php';
require_once __DIR__ . '/app/Services/ChangePackageService.php';
require_once __DIR__ . '/app/Services/LineageService.php';
require_once __DIR__ . '/app/Services/SuperviseService.php';
require_once __DIR__ . '/app/Services/ExternalInboxService.php';
require_once __DIR__ . '/app/Services/QueryStudioService.php';

/* 动态引擎地址：按访问协议+Host 推导（http 8080/8082/8083，https 8443/8442/8441）
 * HTTPS 访问（如 https://10.2.64.58:8443）→ 引擎也用 https（摄像头等安全 API 可用） */
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 8443
    || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
$entryHost = (string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1'), PHP_URL_HOST);
$entryHost = $entryHost !== '' ? $entryHost : '127.0.0.1';
/* ===== 三平台环境配置（服务器配置文件 platforms.ini，默认 http；勿在前端改） ===== */
$PLATFORMS = [];
/* 2026-12-01 dev 隔离：XF_PLATFORMS_CONFIG 由 nginx 按 server 注入，
   未注入时沿用生产 platforms.ini，行为不变。 */
$_pfEnv = getenv('XF_PLATFORMS_CONFIG');
$platformsIni = ($_pfEnv !== false && $_pfEnv !== '') ? $_pfEnv : 'D:/wnmp/config/platforms.ini';
if (is_file($platformsIni) && ($pcfg = parse_ini_file($platformsIni, true))) {
    $proto = strtolower((string) ($pcfg['global']['protocol'] ?? 'http')) === 'https' ? 'https' : 'http';
    foreach (['xianfeng', 'zhiwei', 'ceyuan', 'zhushi', 'lingcui'] as $pk) {
        if (isset($pcfg[$pk])) {
            $ph = (string) ($pcfg[$pk]['host'] ?? '127.0.0.1');
            $hp = (int) ($pcfg[$pk]['http_port'] ?? 0);
            $sp = (int) ($pcfg[$pk]['https_port'] ?? 0);
            if ($hp > 0 || $sp > 0) {
                $PLATFORMS[$pk] = ['host' => $ph, 'http_port' => $hp, 'https_port' => $sp,
                    'port' => $proto === 'https' ? $sp : $hp, 'proto' => $proto,
                    'base' => $proto . '://' . $ph . ':' . ($proto === 'https' ? $sp : $hp)];
            }
        }
    }
}
foreach (['xianfeng', 'zhiwei', 'ceyuan'] as $pk) {
    if (empty($PLATFORMS[$pk])) {
        $def = ['xianfeng' => 8080, 'zhiwei' => 8082, 'ceyuan' => 8083][$pk];
        $PLATFORMS[$pk] = ['host' => '127.0.0.1', 'http_port' => $def, 'https_port' => $def + 440, 'port' => $def, 'proto' => 'http', 'base' => 'http://127.0.0.1:' . $def];
    }
}
/* ===== 跨服务器互信：对端基址由系统外 D:/wnmp/config/cross-sso.ini 注入 ===== */
require_once __DIR__ . '/core/CrossSso.php';
$PEER_BASE = [];      // 服务端专网通道（内部 API 调用，10.2.0.0/24）
$PEER_PUBLIC = [];    // 浏览器对外入口（iframe / 门户跳转，10.2.64.0/24）
if (CrossSso::enabled()) {
    foreach (CrossSso::peers() as $pk) {
        $b = CrossSso::peerBase($pk);
        if ($b === '') continue;
        $PEER_BASE[$pk] = $b;
        $PEER_PUBLIC[$pk] = CrossSso::publicBase($pk);
        $p = parse_url($b);
        $scheme = (string) ($p['scheme'] ?? 'http');
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        $PLATFORMS[$pk] = array_merge($PLATFORMS[$pk] ?? [], [
            'host' => (string) ($p['host'] ?? '127.0.0.1'), 'proto' => $scheme,
            'port' => $port, 'http_port' => $scheme === 'https' ? 80 : $port,
            'https_port' => $scheme === 'https' ? $port : 443, 'base' => $b,
        ]);
    }
}
$selfEngine = CrossSso::self() !== '' ? CrossSso::self() : basename(__DIR__);
/* 浏览器地址：本引擎跟随入口 Host；对端用对外发布基址，
   绝不能把 10.2.0.0/24 专网 IP 下发到浏览器。 */
$ENGINES = [];
foreach (['zhiwei', 'ceyuan'] as $pk) {
    if ($pk !== $selfEngine && isset($PEER_BASE[$pk])) {
        $ENGINES[$pk] = $PEER_PUBLIC[$pk] ?: $PEER_BASE[$pk];
    } else {
        $ENGINES[$pk] = ($isHttps ? 'https' : 'http') . '://' . $entryHost . ':'
            . ($isHttps ? $PLATFORMS[$pk]['https_port'] : $PLATFORMS[$pk]['http_port']);
    }
}
/* 兼容前端历史别名 plm（= 智味 / PLM 引擎，拆分部署下指向对端） */
$ENGINES['plm'] = $ENGINES['zhiwei'];
/* 服务端内部调用引擎地址（本引擎回环 + 对端签名通道） */
$ENGINE_INTERNAL = ['zhiwei' => $PLATFORMS['zhiwei']['base'], 'ceyuan' => $PLATFORMS['ceyuan']['base']];

$DB = null;
function db(): PDO
{
    return Database::pdo();
}

function json_out(array $d): void
{
    /* 🛡 2026-09-24 掘其用 · 治本防线：JSON 响应前【清空一切已产生的输出】
       ── 根因：任何 PHP Warning/Notice/Deprecation 若已 echo 出去（常混在 JSON 前），
          前端 r.json() 会**解析整个响应体失败** ⇒ 一处 Warning 就能让整页/整个桌面挂掉。
          实例：`/api/apps` 因 portal_apps 缺 domain 列抛 Warning ⇒ 「桌面加载失败」+ **桌面 APP 全带不出来**。
       ── 修法：`ob_clean()` 丢弃缓冲区里已有的杂输出（若有缓冲）；无缓冲时用 ob_start 兜一层。 */
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function currentUser(): ?array
{
    $u = $_SESSION['portal_user'] ?? null;
    // 兼容：补充多角色列表（session 无 roles 时按单 role 兜底）
    if ($u && empty($u['roles'])) {
        $u['roles'] = [$u['role']];
    }
    return $u;
}

/** 多角色判断：用户任一角色命中即放行；'*' 表示所有人 */
function hasRole(array $u, string $role): bool
{
    return $role === '*' || in_array($role, (array) ($u['roles'] ?? [$u['role'] ?? '']), true);
}
/** 用户是否管理员（任一角色含 admin） */
function isAdmin(array $u): bool
{
    return in_array('admin', (array) ($u['roles'] ?? [$u['role'] ?? '']), true);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if ($path === '') {
    $path = '/';
}

/* ==================== 路由分发（2026-08-10 巨石拆分：32 域 → routes/ 按原顺序 require） ==================== */
/* 🔐 跨服务器互信路由置顶：SSO 票据登录 / 签名体检（先于通用路由匹配） */
require __DIR__ . "/routes/ods.php";          /* 📦 T3：ODS 只读摘要（本机 2026-12-01，回拉时保留） */
require __DIR__ . "/routes/evidence.php";   /* 🔎 S2：证据层（本机 2026-12-01，回拉时保留） */
require __DIR__ . '/routes/cross_sso.php';
require __DIR__ . '/routes/auth.php';
require __DIR__ . '/routes/security.php';
require __DIR__ . '/routes/security_center.php';
require __DIR__ . '/routes/form_designer.php';
require __DIR__ . '/routes/knowledge.php';
require __DIR__ . '/routes/reference.php';
require __DIR__ . '/routes/bills.php';
require __DIR__ . '/routes/node_form.php';
require __DIR__ . '/routes/contracts.php';
require __DIR__ . '/routes/expiry.php';
require __DIR__ . '/routes/users.php';
require __DIR__ . '/routes/engine.php';
require __DIR__ . '/routes/recipe_push.php';
require __DIR__ . '/routes/pilot_feedback.php'; /* YZ02 M2 中试反馈中继发送（码可溯 t5 · 2026-09-09） */
require __DIR__ . '/routes/cat_ref.php';
require __DIR__ . '/routes/graph_ref.php'; /* 🔗 S5 图谱/血缘只读外挂库 /api/graph/ref/*（2026-09-19 掘其用·老路令"当鲜锋的 API 外挂只读库"）*/
require __DIR__ . '/routes/onto_proposal.php';
require __DIR__ . '/routes/org.php';
require __DIR__ . '/routes/emps.php';
require __DIR__ . '/routes/assistant.php';
require __DIR__ . '/routes/integration.php';
require __DIR__ . '/routes/sandbox.php';
require __DIR__ . '/routes/config.php';
require __DIR__ . '/routes/sql_page.php';
require __DIR__ . '/routes/health.php';
require __DIR__ . '/routes/reportstudio.php';
require __DIR__ . '/routes/lineage.php';
require __DIR__ . '/routes/publish.php';
require __DIR__ . '/routes/reportstudio_page.php';
require __DIR__ . '/routes/models.php';
require __DIR__ . '/routes/agents.php';
require __DIR__ . '/routes/decision.php';   /* ⚖️ G2：运行期决策唯一写入口（basis_ref 强制） */
require __DIR__ . '/routes/alert_loop.php';   /* 🔔 灵萃最小闭环：预警→草案→人确认→回填（2026-10-27） */
require __DIR__ . '/routes/ref_read.php';   /* 📖 G1：跨引擎只读引用（表名白名单、只读、签名/会话鉴权） */
require __DIR__ . '/routes/ref_write.php';  /* ✍️ G1：跨引擎写入（表/列白名单、insert/update、幂等、审计） */
require __DIR__ . '/routes/task.php';       /* 🧩 P0：任务域（task/artifact/confirm + 幂等键，客户端平台第一刀） */
require __DIR__ . '/routes/policy.php';     /* 🔒 第2件：动作二维四象限（能否自动验证 × 能否恢复） */
require __DIR__ . '/routes/undo.php';       /* ↩️ 第3件：单动作回退 + 停止开关 */
require __DIR__ . '/routes/acl.php';        /* 🔐 第4件：AI 取数权限交集（ACL + 代问交集） */
require __DIR__ . '/routes/onto.php';   /* 🧭 战略复盘四 K1-K5：本体动作/关系/复用/校验/指标（2026-10-24） */
require __DIR__ . '/routes/evolve.php';
require __DIR__ . '/routes/ai_gateway.php';
require __DIR__ . '/routes/forms.php';
require __DIR__ . '/routes/ontology.php';
require __DIR__ . '/routes/flows.php';
require __DIR__ . '/routes/ask.php';
require __DIR__ . '/routes/backup.php';
require __DIR__ . '/routes/label_check.php';
require __DIR__ . '/routes/label_sync.php';
require __DIR__ . '/routes/nutrition.php';
require __DIR__ . '/routes/vector.php';
require __DIR__ . '/routes/docx.php';
require __DIR__ . '/routes/material_match.php';
require __DIR__ . '/routes/insight.php';
require __DIR__ . '/routes/recipe_calc.php';
require __DIR__ . '/routes/matdoc.php';
require __DIR__ . '/routes/pr.php';
require __DIR__ . '/routes/mrp.php';
require __DIR__ . '/routes/so.php';
require __DIR__ . '/routes/delivery.php';
require __DIR__ . '/routes/count.php';
require __DIR__ . '/routes/unit.php';
require __DIR__ . '/routes/erp.php';
require __DIR__ . '/routes/outbound.php';
require __DIR__ . '/routes/guide.php';
require __DIR__ . '/routes/frm.php';
require __DIR__ . '/routes/reports.php';
require __DIR__ . '/routes/appframe.php';
require __DIR__ . '/routes/devcenter.php';
require __DIR__ . '/routes/fields.php';
/* 🧬 EM 线落码（颜如栅 2026-09-15 · 老路全权授权）：实体建模 API
   —— 挂载顺序说明：放在 `entities.php` **之前**（`entities.php` 也管 /api/entities*，
      两者路径前缀不同、不冲突；本行在前保证 /api/entity-modeling/* 优先命中）。 */
require __DIR__ . '/routes/entity_modeling.php';
require __DIR__ . '/routes/dicts.php';
require __DIR__ . '/routes/entities.php';
require __DIR__ . '/routes/apps_manage.php';
require __DIR__ . '/routes/features.php';
require __DIR__ . '/routes/shortcut.php';
require __DIR__ . '/routes/category.php';
require __DIR__ . '/routes/cat-ai.php';
require __DIR__ . '/routes/annot.php';
require __DIR__ . '/routes/assist.php';
require __DIR__ . '/routes/enum_prop.php';
require __DIR__ . '/routes/enum_personal.php';
require __DIR__ . '/routes/col_pref.php';
require __DIR__ . '/routes/master_smart.php';
require __DIR__ . '/routes/smart.php';
require __DIR__ . '/routes/voice.php';
require __DIR__ . '/routes/chat.php';
require __DIR__ . '/routes/out.php';
require __DIR__ . '/routes/sysconfig.php';
require __DIR__ . '/routes/dbadmin.php';   /* 🗄 查询分析器（2026-09-23 掘其用 · 四道闸·仅超管） */
require __DIR__ . '/routes/prompts.php';
require __DIR__ . '/routes/sysconfig_page.php';
require __DIR__ . '/routes/prompts_page.php';
require __DIR__ . '/routes/lineage_page.php';
require __DIR__ . '/routes/sandbox_page.php';
require __DIR__ . '/routes/doc.php';
require __DIR__ . '/routes/kb.php';
require __DIR__ . '/routes/desktop.php';


http_response_code(404);
echo '404';
