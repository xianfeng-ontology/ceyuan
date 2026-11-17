<?php
/* ============================================================
 * 图表联动看板（BT02 · CB03 预览与联动 · S4 · 掘其用 2026-09-16 独立设计）
 * 能力：多图联动（点击某图某维度值 → 同看板其他图按该值过滤）+ 维度下钻（在筛选结果内按次级维度再聚合）
 *      + 面包屑（可回退 · Esc 逐级弹回）+ 深链（?p_<字段>=值 刷新保持）
 * 安全（S4 核心 · 每层重校验）：
 *   ① 每张图的取数**每次都走服务端** `/api/reports/preview`（只读通道 + QueryExecutor 判据 + 行级 data_perm + 字段掩码）
 *   ② 联动**只在"服务端已按权限过滤后的行"内做**（同一数据集 = 同一权限面）——**不做任何越权放大**：
 *      客户端不切引擎、不传 admin、不跳数据集权限；要新数据就重新向服务端取（重新过闸）
 *   ③ 下钻**在同一筛选结果内换维度聚合**：不新增数据面，故不产生新的越权路径
 *   ④ 深链参数只允许已注册的维度字段（白名单来自各图 spec.encode.dim），非法参数忽略
 * 用法：/chart-board.php?id=A,B,C   （A/B/C = report_meta.id，逗号分隔，2–4 个）
 * ============================================================ */
session_start();
require __DIR__ . '/core/Database.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('图表联动看板');
$pdo = Database::pdo();
$ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['id'] ?? ''))), function ($v) { return $v > 0; }));
$ids = array_slice(array_unique($ids), 0, 4);
$rows = [];
foreach ($pdo->query("SELECT id,name,kind,status,source_type,engine,entity,view_name,sql_text,cols,params,spec_json,spec_ver FROM report_meta ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $r['spec_json'] = json_decode((string) ($r['spec_json'] ?? ''), true) ?: null;
    $r['cols'] = json_decode((string) ($r['cols'] ?? '[]'), true) ?: [];
    $r['params'] = json_decode((string) ($r['params'] ?? '[]'), true) ?: [];
    $rows[] = $r;
}
$boot = json_encode(['rows' => $rows, 'ids' => $ids], JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🔗 图表联动看板 · 策元</title>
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
  <span class="tp-left">🔗 图表联动看板 <b class="tabno">CB03</b></span>
  <span class="tp-sub">点某图某值 → 同看板各图联动过滤；可在筛选结果内换维度下钻；面包屑可回退 · 每层取数都过服务端权限闸</span>
  <span class="top-acts">
    <a href="javascript:void(0)" onclick="cbOpenDesigner()" class="nav-chip up">⬆ 图表设计</a>
    <a href="javascript:void(0)" onclick="openAppTab('BT01','报表设计','/sysconfig?app=report')" class="nav-chip up">⬆ 报表设计</a>
  </span>
</div>

<div class="wrap">
  <div class="tree">
    <div class="mc-tree-type-h">📚 加入看板 <span class="cnt" id="cb-picked">0 / 4</span></div>
    <div class="cr-toolbar-search"><input id="cb-kw" placeholder="🔍 搜索数据集…" oninput="cbFilter()"></div>
    <div id="cb-list" class="cr-list"></div>
    <div class="cr-row"><button class="cr-mini cr-mini--p" onclick="cbReload()">🔄 重新取数（过服务端闸）</button></div>
  </div>

  <div class="main">
    <div class="d-h">🔗 联动看板</div>
    <div class="sec">
      <div class="sec-h">
        筛选链（面包屑）
        <span class="cr-hint-line" id="cb-crumb-hint">未设筛选：点任一图上的元素即可联动</span>
      </div>
      <div class="cr-row" id="cb-crumbs"></div>
      <div class="cr-row">
        <label class="cr-hint-line">下钻维度（在筛选结果内换维度聚合）</label>
        <select class="cr-mini" id="cb-drill" onchange="cbRender()"></select>
        <button class="cr-mini" onclick="cbClear()">✕ 清除筛选</button>
        <span class="cr-hint-line" id="cb-stat"></span>
      </div>
    </div>
    <div class="cr-demo-grid" id="cb-grid"></div>
  </div>
</div>

<script>window.CB_BOOT = <?= $boot ?>;</script>
<script>
/* ============ S4 联动看板：联动 / 下钻 / 面包屑 / 深链 / 每层重校验 ============ */
var $ = function (id) { return document.getElementById(id); };
var CB = { all: [], picked: [], data: {}, spec: {}, filters: [], drillDim: '', kw: '' };
function cbEsc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
/* 严格数值判据：只有"纯数字串"才算数值列（修：parseFloat 会把 2026-08-11 当数字 ⇒ 日期被误当度量） */
function cbIsNum(v) { return /^-?\d+(\.\d+)?$/.test(String(v === null || v === undefined ? '' : v).trim()); }
function cbColIsNum(rows, c) { var hit = false; (rows || []).slice(0, 30).forEach(function (r) { var v = r[c]; if (v === '' || v === null || v === undefined) { return; } hit = true; if (!cbIsNum(v)) { return; } }); for (var i = 0; i < Math.min((rows || []).length, 30); i++) { var v2 = rows[i][c]; if (v2 !== '' && v2 !== null && v2 !== undefined && !cbIsNum(v2)) { return false; } } return hit; }
/* 点击命中：向上最多 3 层找 <title>（修：原只看自身/父级，点到网格线/轴线时取不到明细 ⇒ 联动不触发） */
/* 列质量：非空计数 + 去重值（修：全空列/常量列被当维度 ⇒ 图无意义、联动取不到值） */
function cbColNonEmpty(rows, c) { var n = 0; (rows || []).slice(0, 60).forEach(function (r) { var v = r[c]; if (v !== '' && v !== null && v !== undefined) { n++; } }); return n; }
function cbColDistinct(rows, c) { var s = {}; (rows || []).slice(0, 60).forEach(function (r) { var v = r[c]; if (v !== '' && v !== null && v !== undefined) { s[String(v)] = 1; } }); return Object.keys(s); }
/* 选维度：优先"非空 + 去重值 2–20 个"的文本列（分类语义），其次任一非空列 */
function cbPickDim(cols, rows) {
  var text = [], other = [];
  (cols || []).forEach(function (c) {
    if (cbColIsNum(rows, c)) { return; }
    var ne = cbColNonEmpty(rows, c); if (!ne) { return; }
    var d = cbColDistinct(rows, c);
    (d.length >= 2 && d.length <= 20 ? text : other).push({ c: c, ne: ne, k: d.length });
  });
  text.sort(function (a, b) { return b.ne - a.ne || a.k - b.k; });
  if (text.length) { return text[0].c; }
  other.sort(function (a, b) { return b.ne - a.ne; });
  if (other.length) { return other[0].c; }
  return (cols || [])[0] || '';
}
function cbTitleOf(node) {
  for (var i = 0, n = node; n && i < 4; i++, n = n.parentNode) {
    if (n.querySelector && n.querySelector('title')) { return n.querySelector('title').textContent; }
  }
  return '';
}
function cbStat(m) { $('cb-stat').textContent = m || ''; }
function cbOpenDesigner() { var q = CB.picked.length ? ('?id=' + CB.picked[0]) : ''; location.href = '/chart-designer.php' + q; }

/* Esc：逐级弹回筛选（触感通口径 · 常量栈不为预留建 DOM） */
var ESC_STACK = ['.se-dlg.on', '#cb-crumbs .cr-chip'];
document.addEventListener('keydown', function (e) {
  if (e.key !== 'Escape') { return; }
  if (CB.filters.length) { CB.filters.pop(); cbRender(); cbStat('已回退一级筛选'); return; }
  for (var i = ESC_STACK.length - 1; i >= 0; i--) { var l = document.querySelectorAll(ESC_STACK[i]); if (l.length) { l[l.length - 1].classList.remove('on'); return; } }
});

/* 左栏：可加入看板的数据集 */
function cbRenderList() {
  var host = $('cb-list');
  var list = CB.all.filter(function (r) { return !CB.kw || (r.name || '').toLowerCase().indexOf(CB.kw) >= 0; });
  if (!list.length) { host.innerHTML = '<div class="cr-empty">无匹配数据集<span class="cr-hint">可先去「⬆ 图表设计」建图表数据集</span></div>'; return; }
  host.innerHTML = list.map(function (r) {
    var on = CB.picked.indexOf(r.id) >= 0;
    return '<div class="cr-list-item' + (on ? ' on' : '') + '" onclick="cbToggle(' + r.id + ')">' + (on ? '✅' : '＋') + ' ' + cbEsc(r.name) +
      '<span class="meta">#' + r.id + ' · ' + cbEsc(r.source_type) + '/' + cbEsc(r.engine) + ' · ' + (r.spec_json ? ('图：' + cbEsc(r.spec_json.type)) : '未配图') + '</span></div>';
  }).join('');
  $('cb-picked').textContent = CB.picked.length + ' / 4';
}
function cbFilter() { CB.kw = ($('cb-kw').value || '').toLowerCase(); cbRenderList(); }
function cbToggle(id) {
  var i = CB.picked.indexOf(id);
  if (i >= 0) { CB.picked.splice(i, 1); delete CB.data[id]; }
  else { if (CB.picked.length >= 4) { cbStat('最多 4 张图（避免一屏塞满）'); return; } CB.picked.push(id); }
  cbRenderList(); cbLoadAll();
}
/* 深链：?id=A,B 只带数据集；筛选参数允许 ?p_<字段>=值（白名单见下） */
function cbInitFromUrl() {
  var out = [];
  try {
    new URLSearchParams(location.search).forEach(function (v, k) {
      if (k.indexOf('p_') === 0 && v) { out.push({ dim: k.slice(2), value: v }); }
    });
  } catch (e) { }
  return out;
}
function cbSyncUrl() {
  var q = '?id=' + CB.picked.join(',');
  CB.filters.forEach(function (f) { q += '&p_' + encodeURIComponent(f.dim) + '=' + encodeURIComponent(f.value); });
  try { history.replaceState(null, '', '/chart-board.php' + q); } catch (e) { }
}

/* 取数：每张图各走一次服务端（重新过闸 · 不缓存跨权限面） */
function cbLoadAll() {
  if (!CB.picked.length) { $('cb-grid').innerHTML = '<div class="cr-empty">从左栏选 2–4 个数据集加入看板<span class="cr-hint">建议选同一维度字段（如 category）才能联动</span></div>'; return; }
  cbStat('⏳ 取数中（逐图过服务端只读通道）…');
  var todo = CB.picked.slice(), done = 0;
  todo.forEach(function (id) {
    var r = CB.all.filter(function (x) { return x.id === id; })[0]; if (!r) { return; }
    var sp = r.spec_json || {};
    var body = { source_type: r.source_type || 'entity', engine: r.engine || 'ceyuan', entity: r.entity || '', view_name: r.view_name || '', sql_text: r.sql_text || '', cols: r.cols || [], params: r.params || [], param_values: {} };
    fetch('/api/reports/preview', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (x) { return x.json(); })
      .then(function (j) {
        if (!j.ok) { CB.data[id] = { error: j.error || '取数失败', rows: [] }; }
        else {
          var dim = (sp.encode && sp.encode.dim) || cbPickDim(j.cols, j.rows) || '';
          var numField = null;
          (j.fields || []).forEach(function (f) { if (!numField && cbColIsNum(j.rows, f.field)) { numField = f.field; } });
          CB.data[id] = { rows: j.rows || [], fields: j.fields || [], cols: j.cols || [], error: null };
          CB.spec[id] = { type: sp.type || 'bar', dim: dim, measure: (sp.encode && sp.encode.measure) || numField || dim, agg: (sp.encode && sp.encode.agg) || (numField ? 'sum' : 'count'), title: r.name, unit: sp.unit || '' };
        }
        if (++done === todo.length) { cbBuildDrillOptions(); cbRender(); }
      })
      .catch(function (e) { CB.data[id] = { error: e.message, rows: [] }; if (++done === todo.length) { cbBuildDrillOptions(); cbRender(); } });
  });
}
function cbReload() { CB.data = {}; cbLoadAll(); }

/* 下钻维度候选：各图字段中的文本列（去重） */
function cbBuildDrillOptions() {
  var seen = {}, opts = ['<option value="">— 不下钻（按各图自身维度）—</option>'];
  CB.picked.forEach(function (id) {
    var d = CB.data[id] || {};
    (d.cols || []).forEach(function (c) {
      if (seen[c]) { return; }
      if (cbColIsNum(d.rows, c)) { return; }                  /* 数值列不作下钻维度 */
      if (cbColDistinct(d.rows, c).length < 2) { return; }    /* 全空/常量列不作维度 */
      seen[c] = 1; opts.push('<option value="' + cbEsc(c) + '">' + cbEsc(c) + '</option>');
    });
  });
  $('cb-drill').innerHTML = opts.join('');
  $('cb-drill').value = seen[CB.drillDim] ? CB.drillDim : '';
  CB.drillDim = $('cb-drill').value;
}

/* 联动过滤：只作用在"服务端已按权限过滤后的行"内（同数据集=同权限面，无放大） */
function cbFilterRows(id, rows) {
  var keep = CB.filters.filter(function (f) {
    return rows.length && (f.dim in rows[0]) && CB.data[id].cols.indexOf(f.dim) >= 0;
  });
  if (!keep.length) { return rows; }
  return rows.filter(function (r) { return keep.every(function (f) { return String(r[f.dim]) === String(f.value); }); });
}

/* 渲染：每图一卡 + 点击联动 */
function cbRender() {
  var grid = $('cb-grid');
  if (!CB.picked.length) { return; }
  grid.innerHTML = '';
  var totalShown = 0, errs = 0;
  CB.picked.forEach(function (id) {
    var r = CB.all.filter(function (x) { return x.id === id; })[0];
    var d = CB.data[id] || { rows: [] }, sp = CB.spec[id] || { type: 'bar' };
    var host = document.createElement('div'); host.className = 'cb-host'; host.id = 'cb-chart-' + id; grid.appendChild(host);
    if (d.error) {
      host.innerHTML = '<div class="cr-hd"><span class="cr-title">' + cbEsc(r.name) + '</span><span class="cr-sub">取数失败</span></div>';
      var box = document.createElement('div'); host.appendChild(box);
      ChartRender.render(box, { type: sp.type }, null, { error: d.error });
      errs++; return;
    }
    var rows = cbFilterRows(id, d.rows || []);
    var spec = { type: sp.type, encode: { dim: CB.drillDim && (d.cols || []).indexOf(CB.drillDim) >= 0 ? CB.drillDim : sp.dim, measure: sp.measure, agg: sp.agg }, title: r.name, unit: sp.unit };
    ChartRender.card(host, spec, { rows: rows }, { subtitle: (CB.filters.length ? '联动中（' + CB.filters.length + ' 项筛选）' : '联动就绪') + ' · ' + rows.length + ' 行' });
    totalShown += rows.length;
    /* 点击元素 → 取 <title> 里的"值："前段 → 作为联动筛选（对同名字段的其他图生效） */
    var svg = host.querySelector('svg');
    if (svg) {
      svg.style.cursor = 'pointer';
      svg.addEventListener('click', function (ev) {
        var txt = cbTitleOf(ev.target);
        if (!txt || txt.indexOf('：') < 0) { return; }
        var value = txt.split('：')[0];
        var dim = (spec.encode.dim || '').trim();
        if (!dim || !value) { return; }
        if (CB.filters.some(function (f) { return f.dim === dim && f.value === value; })) { return; }
        CB.filters.push({ dim: dim, value: value });
        cbRender(); cbStat('🔗 联动：' + dim + ' = ' + value + '（各图按同名字段过滤）');
      });
    }
  });
  /* 面包屑 + 深链 + 提示 */
  $('cb-crumbs').innerHTML = CB.filters.length
    ? CB.filters.map(function (f, i) { return '<span class="cr-mini cr-chip on" onclick="cbPop(' + i + ')" title="点击回退到这一级">' + cbEsc(f.dim) + ' = ' + cbEsc(f.value) + ' ✕</span>'; }).join('')
    : '<span class="cr-hint-line">（无筛选）</span>';
  $('cb-crumb-hint').textContent = CB.filters.length ? ('已联动 ' + CB.filters.length + ' 项 · 点芯片可回退 · Esc 逐级弹回') : '未设筛选：点任一图上的元素即可联动';
  cbSyncUrl();
  if (errs) { cbStat('⚠ ' + errs + ' 张图取数失败（已在卡内持久显示原因，可点「重新取数」重试）'); }
  else { cbStat('✅ 已渲染 ' + CB.picked.length + ' 张图 · 共 ' + totalShown + ' 行（每图各过一次服务端权限闸）'); }
}
function cbPop(i) { CB.filters = CB.filters.slice(0, i); cbRender(); cbStat('已回退到第 ' + (i) + ' 级'); }
function cbClear() { CB.filters = []; cbRender(); cbStat('已清除全部筛选'); }

/* 启动 */
CB.all = window.CB_BOOT.rows || []; CB.picked = (window.CB_BOOT.ids || []).filter(function (id) { return CB.all.some(function (r) { return r.id === id; }); });
CB.filters = cbInitFromUrl();
cbRenderList();
if (CB.picked.length) { cbLoadAll(); } else { cbRender(); }
</script>
</body>
</html>
