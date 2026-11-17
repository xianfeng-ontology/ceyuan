<?php
/**
 * routes/entity_modeling.php — 实体建模 API（颜如栅 · 2026-09-15 · EM 线落码）
 * ===========================================================================
 * 端点：
 *   GET  /api/entity-modeling/list            三型分组实体清单
 *   GET  /api/entity-modeling/detail?id=      单实体详情 + 字段清单
 *   GET  /api/entity-modeling/meta            三型定义 + 字段类型清单（供 UI 渲染）
 *   POST /api/entity-modeling/kind            {id, kind}   确认/修改实体类型（仅管理员）
 *   POST /api/entity-modeling/field-add       {id, field_name, field_label, field_type, required, field_len}
 *   POST /api/entity-modeling/field-update    {id, fid, field_label, field_type, required, field_len}
 *   POST /api/entity-modeling/field-delete    {id, fid}
 *
 * 🔐 安全口径（EM-02 §2 / EM-05 P-2）：
 *   · **写闸在服务层强制**（`EntityDefService::enforceWrite`）⇒ **本文件不复制白名单**（单一事实源）
 *   · 但**入口仍先判登录**（未登录 ⇒ NOAUTH），并按 `B.4 P0-5` 全程 prepared statement
 * 纪律：GET 无副作用（P0-6）｜本文件只做参数校验 + 委派服务层
 */
declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/OpLogService.php';
require_once __DIR__ . '/../core/EntityDefService.php';

$__em_json = function (array $d): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
};
/* 🔐 写闸的 **HTTP 语义**在此层落地（服务层只返回结果，不 exit —— 见 EntityDefService::enforceWrite 注释）
   ★ EM-05 §6 P-2：写闸**不跨文件生效** ⇒ 本文件**自带**（不依赖别的页面保护） */
$__em_guard = function (array $r) use ($__em_json): void {
    if (empty($r['ok'])) {
        http_response_code(403);
        $__em_json(['ok' => false, 'error' => (string) ($r['error'] ?? '无权限'), 'guard' => 'EM-EM01']);
    }
};
$__em_me = $_SESSION['portal_user'] ?? null;
/* 🔴🔴 **重大缺陷修复**（颜如栅 2026-09-15 · 老路/基如山报「登录页打不开」· **全站阻塞级 · 我的责任**）
   ══════════════════════════════════════════════════════════════════════════════════════
   ★ **缺陷（我落码时写的）**：登录判定**放在文件顶部** —— 而本文件由 `index.php` **全量 require**
     （L174 挂载），**每个请求都会执行到这一行** ⇒
     · 未登录访问 `/login` ⇒ 在此处就被 `NOAUTH` 拦下 ⇒ **登录页打不开** ⇒ **全站不可用**
   ★ **为何严重**：`routes/*.php` 是**全量 require 的「常驻尾部」**（不是"按 path 分发的处理器入口"）
     ⇒ **文件顶层的任何 `exit`/`json_out` 都等于"拦全站"**。
   ★ **正解（本次）**：**删掉顶层的登录判定** ⇒ **登录校验下沉到各端点内部**
     （与既有 `routes/fields.php` L15 / `routes/form_designer.php` L45 等**同款范式**：端点自校验）。
   ★ **教训**：新增路由文件时，**顶层只放 `require_once` 与工具闭包**；
     **凡"鉴权/校验/输出"一律放端点内**（`if ($path === '…')` 之内）—— 否则**必然拦全站**。
   ══════════════════════════════════════════════════════════════════════════════════════ */
/* 端点级登录校验闭包（供各端点首行调用 · 单一事实源）*/
$__em_needLogin = function () use (&$__em_me, $__em_json): void {
    if (!$__em_me) { $__em_json(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
};

$__em = new EntityDefService();
$__em_body = [];
if ($method === 'POST') {
    $__em_body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($__em_body)) { $__em_body = $_POST; }
}

/* ───────────── GET /api/entity-modeling/meta ───────────── */
if ($path === '/api/entity-modeling/meta' && $method === 'GET') {
    $__em_needLogin();
    $__em_json([
        'ok' => true,
        'kinds' => EntityDefService::kindSpecs(),
        'field_types' => $__em->fieldTypes(),
        /* 🆕 二期：业务域清单（复用 domain_role_tpl）*/
        'biz_domains' => $__em->bizDomains(),
        'can_write' => (bool) array_intersect(['admin', 'developer'], (array) ($__em_me['roles'] ?? [$__em_me['role'] ?? ''])),
    ]);
}

/* ───────────── GET /api/entity-modeling/perms?id=&domain= ─────────────
   🆕 二期：字段权限（**带 unconfigured 态**）+ 业务域角色（P-3） */
if ($path === '/api/entity-modeling/perms' && $method === 'GET') {
    $__em_needLogin();
    $id = (int) ($_GET['id'] ?? 0);
    $domain = (string) ($_GET['domain'] ?? '');
    $ent = $__em->get($id);
    if (!$ent) { $__em_json(['ok' => false, 'error' => '实体不存在']); }
    /* 逐字段算权限态（**含 unconfigured**）*/
    $perms = [];
    foreach ($__em->fields($ent) as $f) {
        $perms[$f['name']] = $__em->fieldModeEx((string) $ent['ent_key'], (string) $f['name'], $__em_me);
    }
    /* 业务域角色（未指定域 ⇒ 返回全部域的角色表）*/
    $roles = $domain !== '' ? $__em->domainRoles($domain) : [];
    $mine = $domain !== '' ? $__em->myDomainActions($domain, $__em_me) : [];
    $__em_json(['ok' => true, 'perms' => $perms, 'domain' => $domain,
        'domain_roles' => $roles, 'my_actions' => $mine,
        'my_actions_cn' => $mine, 'entity_domain' => (string) ($ent['biz_domain'] ?? ''),
        /* 🆕 三期：字段权限规则明细（供配置 UI）*/
        'rules' => $__em->fieldPermRules($ent)]);
}

/* ───────────── 🆕 三期：子表主外键 ───────────── */
if ($path === '/api/entity-modeling/subtables' && $method === 'GET') {
    $__em_needLogin();
    $ent = $__em->get((int) ($_GET['id'] ?? 0));
    if (!$ent) { $__em_json(['ok' => false, 'error' => '实体不存在']); }
    $subs = $__em->subTablesOf($ent);
    $__em_json(['ok' => true, 'subtables' => $subs,
        /* 🆕 关联机制推荐（老路口径：主数据用 JSON、业务数据用 table）*/
        'recommend' => $__em->recommendMechanism($ent, count($subs)),
        'forms' => array_map(function ($f) { return ['code' => $f['code'], 'name' => $f['name']]; }, $__em->formsOf($ent))]);
}
if ($path === '/api/entity-modeling/set-sublink' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->setSubLink($__em_me, (int) ($__em_body['id'] ?? 0), (string) ($__em_body['form'] ?? ''),
        (string) ($__em_body['sub_key'] ?? ''), (string) ($__em_body['fk'] ?? ''), (string) ($__em_body['ref'] ?? ''));
    $__em_guard($r);
    $__em_json($r + ['ok' => true]);
}
if ($path === '/api/entity-modeling/clear-sublink' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->clearSubLink($__em_me, (int) ($__em_body['id'] ?? 0), (string) ($__em_body['form'] ?? ''), (string) ($__em_body['sub_key'] ?? ''));
    $__em_guard($r);
    $__em_json($r + ['ok' => true]);
}

/* ───────────── 🆕 三期：字段权限配置 ───────────── */
if ($path === '/api/entity-modeling/set-fieldperm' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->setFieldPerm($__em_me, (int) ($__em_body['id'] ?? 0), (string) ($__em_body['field'] ?? ''),
        (string) ($__em_body['roles'] ?? ''), (string) ($__em_body['mode'] ?? ''));
    $__em_guard($r);
    $__em_json($r + ['ok' => true]);
}
if ($path === '/api/entity-modeling/del-fieldperm' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->delFieldPerm($__em_me, (int) ($__em_body['id'] ?? 0), (int) ($__em_body['rule_id'] ?? 0));
    $__em_guard($r);
    $__em_json($r + ['ok' => true]);
}

/* ───────────── POST /api/entity-modeling/set-domain ─────────────
   🆕 二期：设置实体所属业务域（仅管理员）*/
if ($path === '/api/entity-modeling/set-domain' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->setBizDomain($__em_me, (int) ($__em_body['id'] ?? 0), (string) ($__em_body['domain'] ?? ''));
    $__em_guard($r);
    $__em_json($r + ['ok' => true]);
}

/* ───────────── GET /api/entity-modeling/list ───────────── */
if ($path === '/api/entity-modeling/list' && $method === 'GET') {
    $__em_needLogin();
    $by = $__em->listByKind();
    $counts = [];
    foreach ($by as $k => $arr) { $counts[$k] = count($arr); }
    $__em_json(['ok' => true, 'groups' => $by, 'counts' => $counts,
        'total' => array_sum($counts)]);
}

/* ───────────── GET /api/entity-modeling/detail?id= ───────────── */
if ($path === '/api/entity-modeling/detail' && $method === 'GET') {
    $__em_needLogin();
    $id = (int) ($_GET['id'] ?? 0);
    $ent = $__em->get($id);
    if (!$ent) { $__em_json(['ok' => false, 'error' => '实体不存在']); }
    $ent['kind_label'] = EntityDefService::kindLabel((string) $ent['ent_kind']);
    $ent['field_count'] = $__em->fieldCount($ent);
    $cw = $__em->canWrite($__em_me, $ent);
    /* ⚠️ 一并返回该实体名下的表单（修「表单不存在」—— 实体键 ≠ 表单代号，见 formsOf 注释） */
    $__em_json(['ok' => true, 'entity' => $ent, 'fields' => $__em->fields($ent),
        'forms' => $__em->formsOf($ent),
        'can_write' => $cw['ok'], 'write_reason' => $cw['reason'],
        'kind_spec' => EntityDefService::kindSpecs()[(string) $ent['ent_kind']] ?? null]);
}

/* ───────────── POST /api/entity-modeling/kind ───────────── */
if ($path === '/api/entity-modeling/kind' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->setKind($__em_me, (int) ($__em_body['id'] ?? 0), (string) ($__em_body['kind'] ?? ''));
    $__em_guard($r);   /* 🔒 HTTP 语义闸（B-1 第3层 · 填无漏 2026-09-16）：服务层拒绝 ⇒ 403 */
    $__em_json($r + ['ok' => (bool) ($r['ok'] ?? false)]);
}

/* ───────────── POST /api/entity-modeling/field-add ───────────── */
if ($path === '/api/entity-modeling/field-add' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->addField($__em_me, (int) ($__em_body['id'] ?? 0), $__em_body);
    $__em_guard($r);   /* 🔒 HTTP 语义闸（B-1 第3层 · 填无漏 2026-09-16）：服务层拒绝 ⇒ 403 */
    $__em_json($r + ['ok' => (bool) ($r['ok'] ?? false)]);
}

/* ───────────── POST /api/entity-modeling/field-update ───────────── */
if ($path === '/api/entity-modeling/field-update' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->updateField($__em_me, (int) ($__em_body['id'] ?? 0), (int) ($__em_body['fid'] ?? 0), $__em_body);
    $__em_guard($r);   /* 🔒 HTTP 语义闸（B-1 第3层 · 填无漏 2026-09-16）：服务层拒绝 ⇒ 403 */
    $__em_json($r + ['ok' => (bool) ($r['ok'] ?? false)]);
}

/* ───────────── POST /api/entity-modeling/field-delete ───────────── */
if ($path === '/api/entity-modeling/field-delete' && $method === 'POST') {
    $__em_needLogin();
    $r = $__em->deleteField($__em_me, (int) ($__em_body['id'] ?? 0), (int) ($__em_body['fid'] ?? 0));
    $__em_guard($r);   /* 🔒 HTTP 语义闸（B-1 第3层 · 填无漏 2026-09-16）：服务层拒绝 ⇒ 403 */
    $__em_json($r + ['ok' => (bool) ($r['ok'] ?? false)]);
}
