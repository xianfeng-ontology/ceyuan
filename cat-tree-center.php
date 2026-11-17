<?php
/* 🌳 资源分类树管理（8 大资源域逐级展开 · 树形可视化 · 增删改） */
error_reporting(E_ALL & ~E_DEPRECATED);
/* 🔓 跨引擎只读通道（方案三 · 2026-09-17 掘其用）
   本页被 nginx 直连（try_files 命中真实文件 ⇒ 不经过 index.php）⇒ 闸必须在本页内也接一次。
   口径：带 EngineAuth 签名的后端请求 ⇒ 放行只读态；其余情况行为零变化（仍走下面的登录闸）。 */
require_once __DIR__ . '/core/CrossReadGate.php';
CrossReadGate::dispatchIfCrossRead();
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$pdo = Database::pdo();
$user = $_SESSION['portal_user'] ?? null;
/* 只读态（跨引擎引用）无需登录态；非只读态维持原有登录闸 */
if (!CrossReadGate::isReadOnly() && !$user) { header('Location: /login'); exit; }
$domains = ['ORG' => '组织资源', 'ITEM' => '料品', 'PRO' => '工艺配方', 'EQU' => '设备', 'LINE' => '产线', 'QM' => '质检', 'DOC' => '业务单据', 'KB' => '知识文档'];
$cur = (string) ($_GET['domain'] ?? 'ITEM');
$cur = isset($domains[$cur]) ? $cur : 'ITEM';
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>资源分类树 · 策元本体</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/cat-tree-center.css?v=20260818">
<script src="/assets/toast.js"></script></head>
<body>
<div class="wrap">
  <div class="top">
    <h1>🌳 资源分类树管理（8 大资源域 · 逐级展开）</h1>
    <span class="stat">主数据分类挂载 · 能点不录</span>
  </div>
  <div class="dom-tabs">
    <?php foreach ($domains as $k => $v) { $n = $pdo->prepare('SELECT COUNT(*) FROM cat_category WHERE resource_domain=?'); $n->execute([$k]); $cnt = (int) $n->fetchColumn(); ?>
      <a href="?domain=<?= $k ?>" class="<?= $k === $cur ? 'on' : '' ?>"><?= $v ?> <span style="font-size:10.5px;opacity:.7"><?= $cnt ?></span></a>
    <?php } ?>
  </div>
  <div class="panel">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
      <b style="font-size:14px"><?= $domains[$cur] ?> · 分类树</b>
      <?php if (CrossReadGate::isReadOnly()): ?>
        <span style="font-size:12px;color:var(--sub);border:1px solid var(--line);border-radius:8px;padding:4px 10px" title="本页由其他引擎经只读通道引用，内容与策元一致">🔒 只读引用（<?= htmlspecialchars(CrossReadGate::fromEngine() === 'unknown' ? '外部引擎' : CrossReadGate::fromEngine()) ?>）</span>
      <?php else: ?>
        <button class="btn btn-p" onclick="showAdd('','')" style="padding:6px 16px;font-size:12.5px">＋ 新增分类</button>
      <?php endif; ?>
    </div>
    <div id="treeBox">加载中…</div>
    <?php if (!CrossReadGate::isReadOnly()): ?>
    <div id="addBox">
      <input id="f_code" placeholder="编码（如 ITEM_RAW_01_03）">
      <input id="f_name" placeholder="名称（如 蒜蓉类）">
      <select id="f_parent" style="max-width:180px"></select>
      <input id="f_desc" placeholder="说明（可选）" style="flex:1;min-width:120px">
      <button class="btn btn-p" onclick="saveCat()" style="padding:6px 16px">保存</button>
      <button class="btn" onclick="document.getElementById('addBox').style.display='none'" style="padding:6px 14px">取消</button>
      <div class="msg" id="f_msg"></div>
    </div>
    <?php endif; ?>
  </div>
</div>
<script>
const DOM = <?= json_encode($cur, JSON_UNESCAPED_UNICODE) ?>;
/* 🔒 只读态（跨引擎引用）：隐藏行内编辑入口 + 阻断写函数（双保险 · 承 S2 只读态渲染） */
const READONLY = <?= CrossReadGate::isReadOnly() ? 'true' : 'false' ?>;
function _blocked(){ toast('只读引用：本页由其他引擎引用，内容与策元一致，请在策元本体中心维护'); return false; }
function loadTree(){
  fetch('/api/cat/tree?domain=' + DOM).then(r => r.json()).then(d => {
    const box = document.getElementById('treeBox');
    let total = 0;
    const rd = (nodes, depth) => {
      let h = '';
      nodes.forEach(n => {
        total++;
        const has = n.children && n.children.length > 0;
        const ops = READONLY ? '' :
          ('<span class="ops"><a onclick="showAdd(\'' + n.code + '\',\'' + n.name.replace(/'/g, "\\'") + '\')">✎ 加子</a>'
          + '<a class="del" onclick="delCat(\'' + n.code + '\')">✕ 删</a></span>');
        h += '<div class="tree-row' + (has ? '' : ' leaf') + '" style="padding-left:' + (depth * 22) + 'px">'
          + '<span class="nm" onclick="pick(\'' + n.code + '\')">' + (has ? '▾ ' : '· ') + n.name
          + ' <span class="cc">' + n.code + '</span></span>' + ops + '</div>';
        if (has) h += rd(n.children, depth + 1);
      });
      return h;
    };
    box.innerHTML = (d.tree || []).length ? rd(d.tree, 0) + '<div class="stat" style="margin-top:10px">共 ' + total + ' 个分类</div>' : (READONLY ? '（该域暂无可展示的分类）' : '（空，点击右上角新增）');
  }).catch(() => document.getElementById('treeBox').innerHTML = '加载失败');
}
function pick(code){
  fetch('/api/cat/path?code=' + code).then(r => r.json()).then(d => {
    toast('分类路径：' + (d.path || code));
  });
}
function showAdd(parent, pname){
  if (READONLY) { _blocked(); return; }
  const box = document.getElementById('addBox');
  box.style.display = 'block';
  document.getElementById('f_code').value = '';
  document.getElementById('f_name').value = '';
  document.getElementById('f_desc').value = '';
  document.getElementById('f_msg').textContent = '';
  const sel = document.getElementById('f_parent');
  sel.innerHTML = '<option value="">（根级）</option>';
  fetch('/api/cat/tree?domain=' + DOM).then(r => r.json()).then(d => {
    const fill = nodes => { nodes.forEach(n => { sel.innerHTML += '<option value="' + n.code + '"' + (n.code === parent ? ' selected' : '') + '>' + '　'.repeat(0) + n.name + '</option>'; if (n.children) fill(n.children); }); };
    fill(d.tree || []);
  });
  if (parent) document.getElementById('f_msg').textContent = '父级：' + (pname || parent);
}
function saveCat(){
  if (READONLY) { _blocked(); return; }   /* 🔒 只读态：写函数直接阻断（双保险） */
  const body = { code: document.getElementById('f_code').value.trim(), name: document.getElementById('f_name').value.trim(),
    parent: document.getElementById('f_parent').value, domain: DOM, desc: document.getElementById('f_desc').value.trim() };
  if (!body.code || !body.name) { document.getElementById('f_msg').textContent = '编码与名称必填'; return; }
  fetch('/api/cat/save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
    .then(r => r.json()).then(d => {
      document.getElementById('f_msg').textContent = d.msg;
      if (d.ok) { setTimeout(() => { document.getElementById('addBox').style.display = 'none'; loadTree(); }, 700); }
    });
}
function delCat(code){
  if (READONLY) { _blocked(); return; }   /* 🔒 只读态：写函数直接阻断（双保险） */
  if (!confirm('确认删除分类 ' + code + '？')) return;
  fetch('/api/cat/delete', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ code }) })
    .then(r => r.json()).then(d => { toast(d.msg); if (d.ok) loadTree(); });
}
loadTree();
</script>
</body>
</html>
