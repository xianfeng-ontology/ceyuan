<?php
/* ============================================================
 * 图表查看（使用态 · S5 发布缝消费端 · 掘其用 2026-09-16 独立设计）
 * 只读【status='published'】的图表数据集（草稿不出现在使用态）
 * 取数走 /api/reports/run?id=N —— 该端点内建：只读通道 + 行级 data_perm + 字段掩码（使用态与设计态同权）
 * 使用态不做设计态闸（不需要设计权）；如需按 APP 授权，可在 portal_apps 为入口配 roles
 * 深链：/chart-view.php?id=N[&p_<字段>=值]（p_ 仅作客户端联动过滤，不改变取数权限面）
 * ============================================================ */
session_start();
require __DIR__ . '/core/Database.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
$pdo = Database::pdo();
$list = [];
foreach ($pdo->query("SELECT id,name,kind,status,published_at,app_code,tab_code,spec_json,spec_ver FROM report_meta WHERE status='published' ORDER BY published_at DESC, id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $r['spec_json'] = json_decode((string) ($r['spec_json'] ?? ''), true) ?: null;
    $list[] = $r;
}
$boot = json_encode(['list' => $list, 'me' => (string) ($me['username'] ?? '')], JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>👁 图表查看 · 策元</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/app-frame.css?v=<?= is_file(__DIR__.'/assets/app-frame.css') ? filemtime(__DIR__.'/assets/app-frame.css') : '1' ?>">
<link rel="stylesheet" href="/assets/app-modal.css?v=<?= is_file(__DIR__.'/assets/app-modal.css') ? filemtime(__DIR__.'/assets/app-modal.css') : '1' ?>">
<link rel="stylesheet" href="/assets/center-common.css?v=<?= is_file(__DIR__.'/assets/center-common.css') ? filemtime(__DIR__.'/assets/center-common.css') : '1' ?>">
<link rel="stylesheet" href="/assets/chart.css?v=<?= is_file(__DIR__.'/assets/chart.css') ? filemtime(__DIR__.'/assets/chart.css') : '1' ?>">
<script src="/assets/toast.js?v=<?= is_file(__DIR__.'/assets/toast.js') ? filemtime(__DIR__.'/assets/toast.js') : '1' ?>"></script>
<script src="/assets/open-app-tab.js?v=<?= is_file(__DIR__.'/assets/open-app-tab.js') ? filemtime(__DIR__.'/assets/open-app-tab.js') : '1' ?>"></script>
<script src="/assets/chart-render.js?v=<?= is_file(__DIR__.'/assets/chart-render.js') ? filemtime(__DIR__.'/assets/chart-render.js') : '1' ?>"></script>
</head>
<body>
<div class="top">
  <span class="tp-left">👁 图表查看 <b class="tabno">CB05</b></span>
  <span class="tp-sub">只显示【已发布】图表（草稿不出现）· 取数走服务端只读通道 + 行级权限 + 字段掩码（与设计态同权）</span>
  <span class="top-acts">
    <a href="javascript:void(0)" onclick="cvGoto('/chart-designer.php')" class="nav-chip up">⬆ 图表设计</a>
    <a href="javascript:void(0)" onclick="openAppTab('BT01','报表设计','/sysconfig?app=report')" class="nav-chip up">⬆ 报表设计</a>
  </span>
</div>

<div class="wrap">
  <div class="tree">
    <div class="mc-tree-type-h">📈 已发布图表 <span class="cnt" id="cv-total"><?= count($list) ?> 个</span></div>
    <div class="cr-toolbar-search"><input id="cv-kw" placeholder="🔍 搜索…" oninput="cvRenderList()"></div>
    <div id="cv-list" class="cr-list"></div>
    <div class="cr-row"><button class="cr-mini" onclick="cvRenderAll()">🗂 全部已发布（看板）</button></div>
  </div>
  <div class="main">
    <div class="d-h" id="cv-head">👁 图表查看</div>
    <div class="sec">
      <div class="sec-h">筛选（联动，可回退）<span class="cr-hint-line" id="cv-hint">点图上元素可过滤</span></div>
      <div class="cr-row" id="cv-crumbs"></div>
      <div class="stat-row"><span class="cr-stat" id="cv-stat"></span></div>
    </div>
    <div class="cr-demo-grid" id="cv-grid"></div>
  </div>
</div>

<script>window.CV_BOOT = <?= $boot ?>;</script>
<script>
var $ = function (id) { return document.getElementById(id); };
var CV = { list: [], sel: [], data: {}, filters: [], kw: '' };
function cvEsc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
function cvStat(m, k) { var el = $('cv-stat'); el.textContent = m || ''; el.className = 'cr-stat' + (k ? ' is-' + k : ''); }
function cvGoto(u) { location.href = u; }
var ESC_STACK = ['.se-dlg.on', '#cv-crumbs .cr-chip'];
document.addEventListener('keydown', function (e) {
  if (e.key !== 'Escape') { return; }
  if (CV.filters.length) { CV.filters.pop(); cvRender(); cvStat('已回退一级筛选'); return; }
  for (var i = ESC_STACK.length - 1; i >= 0; i--) { var l = document.querySelectorAll(ESC_STACK[i]); if (l.length) { l[l.length - 1].classList.remove('on'); return; } }
});
function cvUrlParams() { var o = []; try { new URLSearchParams(location.search).forEach(function (v, k) { if (k.indexOf('p_') === 0 && v) { o.push({ dim: k.slice(2), value: v }); } }); } catch (e) { } return o; }
function cvSyncUrl() { var q = CV.sel.length ? ('?id=' + CV.sel.join(',')) : ''; CV.filters.forEach(function (f) { q += (q.indexOf('?') < 0 ? '?' : '&') + 'p_' + encodeURIComponent(f.dim) + '=' + encodeURIComponent(f.value); }); try { history.replaceState(null, '', '/chart-view.php' + q); } catch (e) { } }

function cvRenderList() {
  var host = $('cv-list');
  var l = CV.list.filter(function (r) { return !CV.kw || (r.name || '').toLowerCase().indexOf(CV.kw) >= 0; });
  if (!l.length) { host.innerHTML = '<div class="cr-empty">暂无已发布图表<span class="cr-hint">在「⬆ 图表设计」保存规格后点「🚀 发布」，即出现在此处</span></div>'; return; }
  host.innerHTML = l.map(function (r) {
    var on = CV.sel.indexOf(r.id) >= 0;
    return '<div class="cr-list-item' + (on ? ' on' : '') + '" onclick="cvPick(' + r.id + ')">' + (on ? '✅' : '📈') + ' ' + cvEsc(r.name) +
      '<span class="meta">#' + r.id + ' · ' + cvEsc(r.kind) + ' · ' + cvEsc(r.spec_json && r.spec_json.type || '') + ' · 发布 ' + cvEsc((r.published_at || '').slice(0, 16)) + (r.tab_code ? (' · ' + cvEsc(r.tab_code)) : '') + '</span></div>';
  }).join('');
  $('cv-total').textContent = CV.list.length + ' 个';
}
function cvPick(id) {
  var i = CV.sel.indexOf(id);
  if (i >= 0) { CV.sel.splice(i, 1); delete CV.data[id]; }
  else { CV.sel.push(id); }
  cvRenderList(); cvLoad();
}
function cvRenderAll() { CV.sel = CV.list.map(function (r) { return r.id; }); cvRenderList(); cvLoad(); }

/* 取数：走 run 端点（服务端内建行级权限 + 字段掩码 + 只读通道） */
function cvLoad() {
  if (!CV.sel.length) { $('cv-grid').innerHTML = '<div class="cr-empty">左侧选一个（或多个）已发布图表<span class="cr-hint">也可点「🗂 全部已发布（看板）」一次铺开</span></div>'; cvStat(''); return; }
  cvStat('⏳ 取数中（服务端只读通道 + 行级权限）…');
  var todo = CV.sel.slice(), done = 0, errs = 0;
  todo.forEach(function (id) {
    fetch('/api/reports/run?id=' + id).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { CV.data[id] = { error: j.error || '取数失败', rows: [] }; errs++; }
      else { CV.data[id] = { rows: j.rows || [], report: j.report || {}, fields: j.fields || [] }; }
      if (++done === todo.length) { cvRender(); if (!errs) { cvStat('✅ 已渲染 ' + CV.sel.length + ' 张（均过一次服务端权限闸）', 'ok'); } else { cvStat('⚠ ' + errs + ' 张取数失败（卡内持久显示原因）', 'err'); } }
    }).catch(function (e) { CV.data[id] = { error: e.message, rows: [] }; if (++done === todo.length) { cvRender(); cvStat('❌ 取数异常：' + e.message, 'err'); } });
  });
}
function cvEmptyState() {
  $('cv-grid').innerHTML = '<div class="cr-empty">暂无已发布图表<span class="cr-hint">在「⬆ 图表设计」保存图表规格后点「🚀 发布」，即出现在此处（草稿不进入使用态）</span></div>';
}
function cvRender() {
  var grid = $('cv-grid');
  if (!CV.sel.length) { return; }
  grid.innerHTML = '';
  CV.sel.forEach(function (id) {
    var r = CV.list.filter(function (x) { return x.id === id; })[0]; if (!r) { return; }
    var d = CV.data[id] || { rows: [] };
    var host = document.createElement('div'); host.id = 'cv-chart-' + id; grid.appendChild(host);
    if (d.error) { var box = document.createElement('div'); host.appendChild(box); ChartRender.card(host, { type: r.spec_json && r.spec_json.type || 'bar', title: r.name }, null, { error: d.error }); return; }
    var rows = d.rows || [];
    var keep = CV.filters.filter(function (f) { return rows.length && (f.dim in rows[0]); });
    if (keep.length) { rows = rows.filter(function (x) { return keep.every(function (f) { return String(x[f.dim]) === String(f.value); }); }); }
    var sp = r.spec_json || {};
    ChartRender.card(host, { type: sp.type || 'bar', encode: sp.encode || {}, title: r.name, unit: sp.unit || '' }, { rows: rows },
      { subtitle: (keep.length ? ('筛选 ' + keep.length + ' 项 · ') : '') + rows.length + ' 行 · 发布 ' + (r.published_at || '').slice(0, 16) });
    var svg = host.querySelector('svg');
    if (svg) {
      svg.style.cursor = 'pointer';
      svg.addEventListener('click', function (ev) {
        var txt = '';
        for (var i = 0, n = ev.target; n && i < 4; i++, n = n.parentNode) { if (n.querySelector && n.querySelector('title')) { txt = n.querySelector('title').textContent; break; } }
        if (!txt || txt.indexOf('：') < 0) { return; }
        var value = txt.split('：')[0], dim = ((sp.encode && sp.encode.dim) || '').trim();
        if (!dim || !value) { return; }
        if (CV.filters.some(function (f) { return f.dim === dim && f.value === value; })) { return; }
        CV.filters.push({ dim: dim, value: value }); cvRender(); cvStat('🔗 联动：' + dim + ' = ' + value);
      });
    }
  });
  $('cv-crumbs').innerHTML = CV.filters.length ? CV.filters.map(function (f, i) { return '<span class="cr-mini cr-chip on" onclick="cvPop(' + i + ')">' + cvEsc(f.dim) + ' = ' + cvEsc(f.value) + ' ✕</span>'; }).join('') : '<span class="cr-hint-line">（无筛选）</span>';
  $('cv-hint').textContent = CV.filters.length ? '点芯片回退 · Esc 逐级弹回' : '点图上元素可过滤';
  cvSyncUrl();
}
function cvPop(i) { CV.filters = CV.filters.slice(0, i); cvRender(); }
/* 启动 */
CV.list = window.CV_BOOT.list || [];
var ids = [];
try { new URLSearchParams(location.search).get('id') && (ids = new URLSearchParams(location.search).get('id').split(',').map(function (s) { return parseInt(s, 10); }).filter(function (v) { return v > 0; })); } catch (e) { }
CV.sel = ids.filter(function (id) { return CV.list.some(function (r) { return r.id === id; }); });
CV.filters = cvUrlParams();
cvRenderList();
/* 首屏三态必现：带 id ⇒ 只看这几张；无 id 但已有发布图表 ⇒ 默认铺开看板；一张都没有 ⇒ 右栏给空态指引（不留空白栏） */
if (CV.sel.length) { cvLoad(); } else if (CV.list.length) { cvRenderAll(); } else { cvEmptyState(); cvStat(''); }
</script>
</body>
</html>
