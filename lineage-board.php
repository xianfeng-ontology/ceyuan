<?php
/**
 * 🕸 血缘复盘（S4-A · 2026-09-19 掘其用）
 * ============================================================================
 * 定位：**全链血缘复盘可视化**（老路 2026-09-12 亲定三大点子之二）。
 *
 * 🔴 为什么是「独立视图」而不是「嵌进本体星图」：
 *   实测发现 —— 本体树节点（`cat_category.category_code` 如 MAT_01）与
 *   边表节点（实体名如 `frm_master`/`app_mat`）**命名空间完全不通**
 *   （边表 32 节点命中 cat_category 0 个；cat_category 300 code 出现在边表 0 个）
 *   ⇒ 在「本体星图」页点节点**永远画不出链**（非"没边"，是"标识不通"）。
 *   ⇒ 本页**绕开该问题：以边表为主体直接出图**。命名空间桥属 B 项，另议。
 *
 * 视图：① 全链图（节点-边网 · 自绘 SVG）② 时间轴复盘（边按时间倒序）
 * 口径：复用平台令牌（**禁裸色值**）；三态必现；**零外网依赖**（自绘，不引图库）。
 */
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/DesignAccess.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
?><!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>🕸 血缘复盘 · 策元</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<style>
/* 全部颜色走令牌，零裸色值（承颜如栅令牌唯一源口径）
   🔒 令牌名以 assets/tokens.css 为准：--brand / --ink / --sub / --line / --bg / --card / --white / --amber / --red-2 / --brand2
   （修正：初版误用 --text / --p —— tokens.css 无此二者，实测核对后改为真名） */
.ck-wrap { padding: 14px 18px 40px; }
.ck-hd { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 4px; }
.ck-hd h2 { margin: 0; font-size: 17px; color: var(--ink); }
.ck-sub { font-size: 12px; color: var(--sub); margin-bottom: 12px; }
.ck-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 10px; }
.ck-tabs { display: flex; gap: 6px; }
.ck-tab { padding: 5px 14px; border: 1px solid var(--line); border-radius: 8px; cursor: pointer; font-size: 12.5px; background: var(--card); color: var(--ink); }
.ck-tab.on { background: var(--brand); color: var(--white); border-color: var(--brand); }
.ck-card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 12px; margin-bottom: 12px; }
.ck-stats { display: flex; gap: 18px; flex-wrap: wrap; font-size: 12.5px; color: var(--ink); }
.ck-stats b { font-size: 17px; color: var(--brand); }
.ck-legend { display: flex; gap: 8px 16px; flex-wrap: wrap; font-size: 12px; color: var(--sub); line-height: 1.9; }
.ck-legend > span { white-space: nowrap; }
.ck-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 4px; vertical-align: middle; }
#ck-svg { width: 100%; height: 560px; background: var(--bg); border: 1px solid var(--line); border-radius: 12px; display: block; }
.ck-tl { max-height: 560px; overflow: auto; }
.ck-item { border-bottom: 1px solid var(--line); padding: 8px 4px; font-size: 12.5px; color: var(--ink); }
.ck-item:last-child { border-bottom: 0; }
.ck-code { font-family: ui-monospace, monospace; font-size: 11.5px; background: var(--bg); border: 1px solid var(--line); border-radius: 5px; padding: 1px 5px; }
.ck-rel { color: var(--brand); font-weight: 600; }
.ck-src { font-size: 11px; color: var(--sub); }
.ck-empty { text-align: center; color: var(--sub); padding: 44px 12px; font-size: 13px; line-height: 1.9; }
.ck-msg { font-size: 12px; color: var(--sub); }
</style>
</head>
<body>
<div class="ck-wrap">
  <div class="ck-hd">
    <h2>🕸 血缘复盘</h2>
    <span class="ck-code" id="ck-badge">全链</span>
    <button class="ck-tab" onclick="ckLoad()">🔄 刷新</button>
  </div>
  <div class="ck-sub">
    以<b>边表为主体</b>直接出图 —— 结构边（<span class="ck-code">meta_relation</span>）＋ 数据流转边（<span class="ck-code">data_lineage</span>）；
    节点标识与本体树不同源，故本页<b>不依赖本体树节点</b>
  </div>

  <div class="ck-card">
    <div class="ck-stats" id="ck-stats">加载中…</div>
    <div class="ck-legend" id="ck-legend" style="margin-top:8px"></div>
  </div>

  <div class="ck-bar">
    <div class="ck-tabs">
      <div class="ck-tab on" id="tab-graph" onclick="ckTab('graph')">🌐 全链图</div>
      <div class="ck-tab" id="tab-time" onclick="ckTab('time')">🕐 时间轴复盘</div>
    </div>
    <span class="ck-msg" id="ck-msg"></span>
  </div>

  <div class="ck-card" id="pane-graph">
    <svg id="ck-svg" xmlns="http://www.w3.org/2000/svg"></svg>
  </div>
  <div class="ck-card" id="pane-time" style="display:none">
    <div class="ck-tl" id="ck-tl"></div>
  </div>
</div>

<script>
/* 🎨 令牌取色（禁裸色值）：从 CSS 变量读，读不到给兜底
   🔒 令牌名以 assets/tokens.css 为准（--brand/--ink/--sub/--line/--card/--bg/--white/--amber/--red-2） */
var CK_TOKENS = (function () {
  var cs = getComputedStyle(document.documentElement);
  var g = function (n, d) { var v = cs.getPropertyValue(n); return (v && v.trim()) ? v.trim() : d; };
  return {
    line: g('--line', '#e5e7eb'), sub: g('--sub', '#6b7280'), text: g('--ink', '#1f2937'),
    card: g('--card', '#ffffff'), bg: g('--bg', '#f6f7f9'), p: g('--brand', '#0f6e56'),
    white: g('--white', '#ffffff')
  };
})();
/* 边分类配色（structural 用品牌色；其余走 tokens.css 已有的语义色，不改令牌定义） */
var CK_CLASS_COLOR = {
  structural: getComputedStyle(document.documentElement).getPropertyValue('--brand').trim() || '#0f6e56',
  constraint: getComputedStyle(document.documentElement).getPropertyValue('--amber').trim() || '#854f0b',
  causal: getComputedStyle(document.documentElement).getPropertyValue('--red-2').trim() || '#a32d2d',
  temporal: getComputedStyle(document.documentElement).getPropertyValue('--brand2').trim() || '#185fa5'
};

var CK_DATA = null, CK_TAB = 'graph';
function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

function ckTab(t) {
  CK_TAB = t;
  $('tab-graph').classList.toggle('on', t === 'graph');
  $('tab-time').classList.toggle('on', t === 'time');
  $('pane-graph').style.display = (t === 'graph') ? '' : 'none';
  $('pane-time').style.display = (t === 'time') ? '' : 'none';
  if (t === 'graph') { ckDraw(); }
}

function ckLoad() {
  $('ck-stats').textContent = '加载中…';
  $('ck-msg').textContent = '';
  fetch('/api/lineage/board', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j || !j.ok) { ckError((j && j.error && j.error.message) || '接口未返回 ok'); return; }
      CK_DATA = j;
      ckStats(); ckLegend(); ckDraw(); ckTimeline();
      if (j.note) { $('ck-msg').textContent = j.note; }
    })
    .catch(function (e) { ckError('请求失败：' + e.message); });
}

function ckError(msg) {
  $('ck-stats').innerHTML = '';
  $('ck-legend').innerHTML = '';
  $('ck-svg').innerHTML = '<g><text x="50%" y="200" text-anchor="middle" fill="' + CK_TOKENS.sub + '" font-size="13">⚠ 加载失败：' + esc(msg) + '</text></g>';
  $('ck-msg').textContent = msg;
}

function ckStats() {
  var s = CK_DATA.stats || {};
  $('ck-stats').innerHTML =
    '<span>节点 <b>' + (s.nodes || 0) + '</b></span>' +
    '<span>边 <b>' + (s.edges || 0) + '</b></span>' +
    '<span>数据流转边 <b>' + (s.flow || 0) + '</b></span>' +
    '<span>结构边 <b>' + (s.struct || 0) + '</b></span>';
}

function ckLegend() {
  var cls = CK_DATA.classes || [], byC = CK_DATA.edges_by_class || {};
  var h = '';
  cls.forEach(function (c) {
    var n = (byC[c.code] || []).length;
    h += '<span><i class="ck-dot" style="background:' + (CK_CLASS_COLOR[c.code] || CK_TOKENS.sub) + '"></i>' + esc(c.label || c.code) + ' <b>' + n + '</b></span>';
  });
  /* 来源图例（实线=数据流转边 / 虚线=结构边） */
  h += '<span><i class="ck-dot" style="background:' + CK_TOKENS.p + '"></i>实线＝数据流转边</span>';
  h += '<span><i class="ck-dot" style="background:' + CK_TOKENS.sub + '"></i>虚线＝结构边</span>';
  $('ck-legend').innerHTML = h;
}

/* ────────── 全链图：自绘 SVG（圆环布局 + 边）────────── */
function ckDraw() {
  if (!CK_DATA) { return; }
  var svg = $('ck-svg');
  var W = svg.clientWidth || 900, H = 560;
  svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
  var nodes = CK_DATA.nodes || [], edges = CK_DATA.edges || [];

  if (!nodes.length) {
    /* 空态（三态必现之一）· 承 star-map.js 既有口径「不虚构边」 */
    svg.innerHTML = '<g><text x="' + (W / 2) + '" y="' + (H / 2 - 14) + '" text-anchor="middle" fill="' + CK_TOKENS.sub + '" font-size="14">📭 暂无可展示的血缘边</text>' +
      '<text x="' + (W / 2) + '" y="' + (H / 2 + 12) + '" text-anchor="middle" fill="' + CK_TOKENS.sub + '" font-size="12">随业务运行（如生成标准 BOM、线索转知识）将自动生长 —— 本页不虚构边</text></g>';
    return;
  }

  /* 环形布局：按节点数分环（度数高的靠内）
     🔧 2026-09-19 修正（J0 像素复核发现重叠）：
        ① 内环半径 0.20→0.26、外环 0.40→0.46（拉开层距）
        ② 单环节点过多时自动分多环（原来 2 环装 32 个 ⇒ 内环 16 个挤成一团）
        ③ 节点标签首尾节点错开（奇数下移），边标签只对「跨度足够长」的边绘制并加白底避让 */
  var cx = W / 2, cy = H / 2;
  var deg = {};
  edges.forEach(function (e) { deg[e.from] = (deg[e.from] || 0) + 1; deg[e.to] = (deg[e.to] || 0) + 1; });
  nodes.forEach(function (n) { n._d = deg[n.key] || 0; });
  var sorted = nodes.slice().sort(function (a, b) { return b._d - a._d; });
  var N = sorted.length;
  /* 环数：节点少则 1 环，多则按每环 ≤12 个自动增环 */
  var RINGS = Math.max(1, Math.min(4, Math.ceil(N / 12)));
  var R0 = Math.min(W, H) * 0.26, RStep = Math.min(W, H) * 0.20 / RINGS;
  var pos = {};
  var perRing = Math.ceil(N / RINGS);
  sorted.forEach(function (n, i) {
    var ring = Math.min(RINGS - 1, Math.floor(i / perRing));
    var k = i - ring * perRing;
    var cnt = Math.min(perRing, N - ring * perRing);
    var ang = (Math.PI * 2 * k) / Math.max(1, cnt) - Math.PI / 2;
    var R = R0 + ring * RStep;
    pos[n.key] = { x: cx + R * Math.cos(ang), y: cy + R * Math.sin(ang), n: n, ang: ang };
  });

  var out = '';
  /* 边（先画，压在节点下） */
  edges.forEach(function (e) {
    var a = pos[e.from], b = pos[e.to];
    if (!a || !b) { return; }
    var col = CK_CLASS_COLOR[e.class] || CK_TOKENS.p;
    var dash = (e.src === 'struct') ? ' stroke-dasharray="5 4"' : '';
    out += '<line x1="' + a.x.toFixed(1) + '" y1="' + a.y.toFixed(1) + '" x2="' + b.x.toFixed(1) + '" y2="' + b.y.toFixed(1) +
      '" stroke="' + col + '" stroke-width="' + ((e.src === 'struct') ? 1.2 : 1.8) + '" stroke-opacity="0.75"' + dash + '></line>';
  });
  /* 节点 + 节点标签（奇数节点标签下移一档，减少相邻重叠） */
  var labelSlots = [];
  Object.keys(pos).forEach(function (k, idx) {
    var p = pos[k], n = p.n;
    var r = 7 + Math.min(9, n._d * 1.6);
    var isStruct = (n.type === 'flow' && n.id === '') || (n.type || '').indexOf('form:') === 0 || (n.type || '').indexOf('flow:') === 0 || (n.type || '').indexOf('report:') === 0 || n.type === 'frm_master';
    out += '<circle cx="' + p.x.toFixed(1) + '" cy="' + p.y.toFixed(1) + '" r="' + r.toFixed(1) + '" fill="' + (isStruct ? CK_TOKENS.card : CK_TOKENS.p) +
      '" stroke="' + (isStruct ? CK_TOKENS.sub : CK_TOKENS.p) + '" stroke-width="1.6"></circle>';
    var lbl = n.type + (n.id ? ('#' + n.id) : '');
    var ly = p.y + r + 12 + ((idx % 2) ? 11 : 0);   /* 交错两档 */
    out += '<text x="' + p.x.toFixed(1) + '" y="' + ly.toFixed(1) + '" text-anchor="middle" font-size="10.5" fill="' + CK_TOKENS.text + '">' + esc(lbl) + '</text>';
    if (n.hits > 1) { out += '<text x="' + p.x.toFixed(1) + '" y="' + (ly + 10).toFixed(1) + '" text-anchor="middle" font-size="9" fill="' + CK_TOKENS.sub + '">×' + n.hits + '</text>'; }
    labelSlots.push({ x: p.x, y: ly, r: r });
  });
  /* 边标签：仅对跨度足够长（>110px）的边绘制，且避开节点标签 —— 治重叠 */
  edges.forEach(function (e) {
    var a = pos[e.from], b = pos[e.to];
    if (!a || !b) { return; }
    var dist = Math.sqrt(Math.pow(a.x - b.x, 2) + Math.pow(a.y - b.y, 2));
    if (dist < 110) { return; }
    var mx = (a.x + b.x) / 2, my = (a.y + b.y) / 2;
    /* 与已画节点标签冲突则跳过（简化避让：距离 < 26px 视为冲突） */
    for (var i = 0; i < labelSlots.length; i++) {
      var dy = Math.abs(labelSlots[i].y - my), dx = Math.abs(labelSlots[i].x - mx);
      if (dy < 12 && dx < labelSlots[i].r + 26) { return; }
    }
    var col = CK_CLASS_COLOR[e.class] || CK_TOKENS.p;
    var tw = String(e.relation).length * 5.4 + 6;
    out += '<rect x="' + (mx - tw / 2).toFixed(1) + '" y="' + (my - 12).toFixed(1) + '" width="' + tw.toFixed(1) + '" height="13" rx="6" fill="' + CK_TOKENS.card + '" fill-opacity="0.85"></rect>';
    out += '<text x="' + mx.toFixed(1) + '" y="' + (my - 2).toFixed(1) + '" text-anchor="middle" font-size="9.5" fill="' + col + '">' + esc(e.relation) + '</text>';
  });
  svg.innerHTML = out;
}

/* ────────── 时间轴复盘 ────────── */
function ckTimeline() {
  if (!CK_DATA) { return; }
  var tl = CK_DATA.timeline || [];
  if (!tl.length) {
    $('ck-tl').innerHTML = '<div class="ck-empty">📭 暂无血缘事件<br>随业务运行将自动出现 —— 本页不虚构记录</div>';
    return;
  }
  var h = '';
  tl.forEach(function (e) {
    var col = CK_CLASS_COLOR[e.class] || CK_TOKENS.p;
    h += '<div class="ck-item">' +
      '<span class="ck-code">' + esc(e.from) + '</span> ' +
      '<span class="ck-rel" style="color:' + col + '">→ ' + esc(e.relation) + ' →</span> ' +
      '<span class="ck-code">' + esc(e.to) + '</span>' +
      '<div class="ck-src">' + (e.at ? esc(e.at) : '（无时间）') + ' · ' + (e.src === 'flow' ? '数据流转边' : '结构边') + (e.engine ? (' · ' + esc(e.engine)) : '') + (e.operator ? (' · ' + esc(e.operator)) : '') + '</div>' +
      (e.note ? '<div class="ck-src">' + esc(e.note) + '</div>' : '') +
      '</div>';
  });
  $('ck-tl').innerHTML = h;
}

window.addEventListener('resize', function () { if (CK_TAB === 'graph') { ckDraw(); } });
ckLoad();
</script>
</body>
</html>
