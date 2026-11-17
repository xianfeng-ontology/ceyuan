<?php
/* 📋 本体业务表单中心：本体驱动表单列表（可检索/可停用） */
session_start();
require_once __DIR__ . '/core/Database.php';
function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
header('Cache-Control: no-store, no-cache, must-revalidate');
/* 本体类型：org=组织资源本体 mat=物料分类本体 equ=设备分类本体 prc=配方工艺本体 qlt=质量检验本体 doc=订单分类本体 kb=知识文档本体 */
$bt = isset($_GET['type']) ? preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $_GET['type']))) : 'org';
$pdo = Database::pdo();
/* ══════════════════════════════════════════════════════════════════════════
 * 🔴 DM-S4/t14 ③：本体类型白名单 ⇒ 改【动态取值】（修用户可见断裂）
 * 由来：改前是【硬编码 7 项】（org/mat/equ/prc/qlt/doc/kb），非名单值强制归 'org'
 *       ⇒ 带 ?type=cip（或 cost/eem/eoee/kpi/mi/mkt/ppd/tms/wo）
 *         ⇒ $bt 被强制为 'org' ⇒ 查不到 ont_type=cip 的表单
 *         ⇒ ★ 10 个业务 ont 的表单在本页【全部不可见】（用户可见断裂）
 * 口径（依 BB02-T6 §3.1 R1 修正 · 禁硬编码）：
 *       以 cat_category 是否存在该 ont_type 为准 ⇒ 不存在才回落 'org'（fail-closed）
 * ⚠️ 范围限定：**只做本文件这一处**（T6 实测 ont 白名单共 8 处/3 套/5 文件，其余 7 处另立；
 *    且 form.php 处属本单 outOfScope）
 * 🔴 P0-5：prepared statement；P0-6：纯查询无副作用
 * ══════════════════════════════════════════════════════════════════════════ */
$btValid = false;
try {
    $stBt = $pdo->prepare('SELECT 1 FROM cat_category WHERE ont_type=? LIMIT 1');
    $stBt->execute([$bt]);
    $btValid = (bool) $stBt->fetchColumn();
} catch (Throwable $e) { $btValid = false; }
if (!$btValid) { $bt = 'org'; }
/* 类型显示名：7 项内置名之外，动态 ont 取 cat_category 中的中文名（保真、不硬编码） */
$BT_NAME = ['org' => '组织资源', 'mat' => '物料分类', 'equ' => '设备分类', 'prc' => '配方工艺', 'qlt' => '质量检验', 'doc' => '订单分类', 'kb' => '知识文档'][$bt] ?? '';
if ($BT_NAME === '') {
    try {
        $stBn = $pdo->prepare('SELECT category_name FROM cat_category WHERE ont_type=? AND category_name<>"" ORDER BY LENGTH(category_code) LIMIT 1');
        $stBn->execute([$bt]);
        $BT_NAME = (string) ($stBn->fetchColumn() ?: $bt);
    } catch (Throwable $e) { $BT_NAME = $bt; }
}
$forms = $pdo->prepare("SELECT * FROM form_defs WHERE COALESCE(ont_type,'org')=? AND (category_code != '' OR sub_tables != '' OR code_format != '{}') ORDER BY id DESC"); $forms->execute([$bt]);
$forms = $forms->fetchAll(PDO::FETCH_ASSOC);
$catName = [];
foreach ($pdo->query('SELECT category_code, category_name FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $c) { $catName[$c['category_code']] = $c['category_name']; }
$stat = [];
$myRoles = (array) ($_SESSION['portal_user']['roles'] ?? []);
$myAdmin = in_array('admin', $myRoles, true);
$mineCnt = 0;
foreach ($forms as $f) {
    $st = $pdo->prepare('SELECT COUNT(*) c FROM cat_field WHERE category_code=?'); $st->execute([$f['category_code']]);
    $er = $pdo->prepare('SELECT COUNT(*) FROM generic_records WHERE entity=?'); $er->execute([(string) $f['entity']]);
    /* 待我维护：publish_conf.roles 命中我的角色（admin 全命中；空角色配置=全员） */
    $pc = json_decode((string) ($f['publish_conf'] ?? '{}'), true) ?: [];
    $pr = array_values(array_filter(array_map('strval', (array) ($pc['roles'] ?? [])), fn ($x) => $x !== ''));
    $mine = $myAdmin || !$pr || (bool) array_intersect($pr, $myRoles);
    if ($mine) { $mineCnt++; }
    $stat[$f['id']] = ['fields' => (int) $st->fetchColumn(), 'records' => (int) $er->fetchColumn(), 'roles' => $pr, 'mine' => $mine];
}
/* 待我维护置顶 */
usort($forms, fn ($a, $b) => (int) ($stat[$b['id']]['mine'] ?? 0) <=> (int) ($stat[$a['id']]['mine'] ?? 0));
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<meta charset="UTF-8">
<title>📋 本体业务表单中心 · 策元</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/assets/form-biz-center.css?v=20260818">
<script src="/assets/toast.js"></script>
<?php /* 🔴 DM-S4/t14 ①：挂共享弹窗打开器 ⇒ 与「DB 驱动自动出现」合体
   由来：本页是【DB 驱动入口】（列表由 form_defs 渲染 ⇒ 新表单自动出现、零代码），
        但改前【不挂 app-modal.js】⇒ 点「📝 打开表单」只能整页跳转、不弹窗。
        app-modal.js 自带全站 click 委托（a[href*="/form.php?f="] ⇒ AppModal.open(href+'&dialog=1')）
        ⇒ 挂上后「自动出现」＋「点开弹窗」自动合体。
   ⚠️ 缓存令牌 `?v=filemtime`：与 sales-center.php / unit-center.php 三页一致。
      无令牌会读到旧缓存 —— 这正是本轮 F1 假阳性的根因（下一个人还会踩）⇒ 必须带令牌。 */ ?>
<script src="/assets/js/app-modal.js?v=<?= @filemtime(__DIR__ . '/assets/js/app-modal.js') ?: '20260913' ?>"></script></head>
<body>
<div class="wrap">
  <a class="back" href="/category-builder.php?type=<?= $bt ?>">← 返回分类本体</a>
  <div class="head">
    <h1>📋 <?= $BT_NAME ?> · 本体业务表单中心</h1>
    <span class="sub">本体驱动 · 字段实时同步（本体改 → 表单即变）</span>
  </div>
  <div class="type-switch">
    <a class="<?= $bt === 'org' ? 'on' : '' ?>" href="/form-biz-center.php?type=org">🏢 组织资源</a>
    <a class="<?= $bt === 'mat' ? 'on' : '' ?>" href="/form-biz-center.php?type=mat">📦 物料分类</a>
    <a class="<?= $bt === 'equ' ? 'on' : '' ?>" href="/form-biz-center.php?type=equ">⚙️ 设备分类</a>
    <a class="<?= $bt === 'prc' ? 'on' : '' ?>" href="/form-biz-center.php?type=prc">🧪 配方工艺</a>
    <a class="<?= $bt === 'qlt' ? 'on' : '' ?>" href="/form-biz-center.php?type=qlt">🔬 质量检验</a>
    <a class="<?= $bt === 'doc' ? 'on' : '' ?>" href="/form-biz-center.php?type=doc">📑 订单分类</a>
    <a class="<?= $bt === 'kb' ? 'on' : '' ?>" href="/form-biz-center.php?type=kb">📚 知识文档</a>
    <?php
    /* 🔴 DM-S4/t14 ③（续）：7 项内置之外的 ont 也渲成可点页签
       —— 否则即便后端放行，用户在本页【也点不到】?type=cip（仍属"不可见"）
       口径：动态取 cat_category 的 ont（去重）；已在内置 7 项里的不重复渲；
            仅渲【本库确有该 ont】且【该 ont 下有可见表单】的，避免出空页签。
       🔴 P0-5 prepared；P0-6 纯查询。 */
    $__BT_BUILTIN = ['org', 'mat', 'equ', 'prc', 'qlt', 'doc', 'kb'];
    try {
        $stMore = $pdo->prepare(
            'SELECT c.ont_type, (SELECT category_name FROM cat_category c2 WHERE c2.ont_type=c.ont_type AND c2.category_name<>"" ORDER BY LENGTH(c2.category_code) LIMIT 1) nm,'
            . ' (SELECT COUNT(*) FROM form_defs f WHERE COALESCE(f.ont_type,"org")=c.ont_type AND (f.category_code<>"" OR f.sub_tables<>"[]" OR f.code_format<>"{}")) fc'
            . ' FROM cat_category c WHERE c.ont_type<>"" GROUP BY c.ont_type HAVING fc>0 ORDER BY c.ont_type'
        );
        $stMore->execute();
        foreach ($stMore->fetchAll(PDO::FETCH_ASSOC) as $__m) {
            $__ot = (string) $__m['ont_type'];
            if (in_array($__ot, $__BT_BUILTIN, true)) { continue; }
            $__nm = (string) ($__m['nm'] !== '' ? $__m['nm'] : $__ot);
            echo '<a class="' . ($bt === $__ot ? 'on' : '') . '" href="/form-biz-center.php?type=' . je($__ot) . '">🧬 ' . je($__nm) . '</a>';
        }
    } catch (Throwable $e) { /* 动态页签失败不影响主列表 */ }
    ?>
  </div>
  <div class="stats">
    <div class="stat"><b><?= count($forms) ?></b>个业务表单</div>
    <div class="stat"><b><?= $mineCnt ?></b>待你维护</div>
    <div class="stat"><b><?= count(array_filter($forms, fn ($f) => (int) ($f['enabled'] ?? 1) === 1)) ?></b>启用中</div>
    <div class="stat"><b><?= array_sum(array_column($stat, 'records')) ?></b>业务记录</div>
  </div>
  <div class="search-bar">
    <input id="kw" placeholder="🔍 检索：表单名称 / 编码 / 绑定模板…" oninput="flt()">
  </div>
  <div class="grid" id="grid">
    <?php foreach ($forms as $f): $on = (int) ($f['enabled'] ?? 1) === 1; $s = $stat[$f['id']] ?? ['fields' => 0, 'records' => 0, 'roles' => [], 'mine' => false]; ?>
    <div class="card<?= $on ? '' : ' off' ?><?= !empty($s['mine']) ? ' mine' : '' ?>" data-kw="<?= je(mb_strtolower($f['name'] . ' ' . $f['code'] . ' ' . ($catName[$f['category_code']] ?? '') . ' ' . $f['category_code'])) ?>">
      <div class="t">
        <b><?= je($f['name']) ?><?= !empty($s['mine']) ? ' <span class="badge mine-b" style="background:#FDEBE8;color:var(--red-2)">👤 待你维护</span>' : '' ?></b>
        <span class="badge <?= $on ? 'on' : 'off' ?>"><?= $on ? '● 启用' : '○ 已停用' ?></span>
      </div>
      <div class="code"><?= je($f['code']) ?></div>
      <div class="meta">
        <?php if (!empty($f['category_code'])): ?>
        🧬 绑定模板：<b><?= je($catName[$f['category_code']] ?? $f['category_code']) ?></b>（<?= je($f['category_code']) ?>）<br>
        <?php else: ?>
        🧬 独立主数据（通用主表 + 业务域子表）<br>
        <?php endif; ?>
        📊 字段 <b><?= (int) $s['fields'] ?></b> · 记录 <b><?= (int) $s['records'] ?></b> · 创建 <?= je(mb_substr((string) $f['created_at'], 0, 10)) ?><br>
        <?php $pc = json_decode((string) ($f['publish_conf'] ?? '{}'), true) ?: []; $pf = (array) ($pc['fields'] ?? []); $pr = (array) ($pc['roles'] ?? []); ?>
        📤 发布字段 <b><?= count($pf) ?></b> 项<?= $pr ? ' · 👤 维护角色：<b>' . je(implode(' / ', $pr)) . '</b>' : ' · 全员可维护' ?>
      </div>
      <div class="ops">
        <a class="go" href="/form.php?f=<?= je($f['code']) ?>">📝 打开表单</a>
        <button class="<?= $on ? 'warn' : '' ?>" onclick="tg(<?= (int) $f['id'] ?>, this)"><?= $on ? '⏸ 停用' : '▶ 启用' ?></button>
      </div>
    </div>
    <?php endforeach; ?>
    <?php if (!$forms): ?>
    <div class="empty" style="grid-column:1/-1"><div class="big">🧬</div>还没有本体驱动业务表单<br>分类本体选模板 → 工具栏「🧾 生成业务表单」</div>
    <?php endif; ?>
  </div>
</div>
<script>
function flt(){
  var kw = document.getElementById('kw').value.trim().toLowerCase();
  document.querySelectorAll('.card').forEach(function(c){
    c.style.display = !kw || c.getAttribute('data-kw').indexOf(kw) >= 0 ? '' : 'none';
  });
}
function tg(id, btn){
  fetch('/api/forms', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'toggle', id:id})})
    .then(function(r){ return r.json(); })
    .then(function(j){
      if(j.ok){ location.reload(); }
      else toast(j.error || '操作失败');
    }).catch(function(){ toast('网络错误'); });
}
</script>
</body>
</html>
