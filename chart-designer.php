<?php
/* ============================================================
 * 图表设计器（BT02 · S3 · 掘其用 2026-09-16 独立设计）
 * 三步一贯：① 选数据集（report_meta 三源） ② 配编码（f4grid 四列） ③ 样式与实时预览
 *   · 预览走 /api/reports/preview（F6 已修复 · 只读通道 + QueryExecutor 判据）
 *   · 保存落 report_meta（kind=chart · spec_json · 经 S1 已扩列的 6 字段）
 * 口径：设计态闸 DesignAccess::requirePage（填无漏 P2 平台底座能力 · B.10.8）
 *       交互吸收触感通（三态必现/错误持久/Esc 栈/防重复提交）· 视觉吸收颜如栅（令牌/无内嵌 style/四档宽）
 * 用法：/chart-designer.php           新建图表
 *       /chart-designer.php?id=N      编辑既有数据集（kind=chart/kpi）
 * ============================================================ */
session_start();
require __DIR__ . '/core/Database.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
/* 🔒 设计态准入闸（页面级） */
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('图表设计器');
$pdo = Database::pdo();
$editId = (int) ($_GET['id'] ?? 0);
$rows = [];
foreach ($pdo->query("SELECT id,name,kind,status,published_at,ai_draft_by,ai_review,ai_review_by,ai_review_at,source_type,engine,entity,view_name,sql_text,cols,params,spec_json,spec_ver FROM report_meta ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $r['spec_json'] = json_decode((string) ($r['spec_json'] ?? ''), true) ?: null;
    $r['cols'] = json_decode((string) ($r['cols'] ?? '[]'), true) ?: [];
    $r['params'] = json_decode((string) ($r['params'] ?? '[]'), true) ?: [];
    $rows[] = $r;
}
$sel = null;
foreach ($rows as $r) { if ((int) $r['id'] === $editId) { $sel = $r; break; } }
$counts = ['all' => count($rows), 'table' => 0, 'chart' => 0, 'kpi' => 0];
foreach ($rows as $r) { $k = (string) $r['kind']; if (isset($counts[$k])) { $counts[$k]++; } }
$boot = json_encode(['rows' => $rows, 'sel' => $sel, 'me' => ['username' => (string) ($me['username'] ?? '')]], JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>📊 图表设计 · 策元</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<?php /* 引用链（颜如栅口径）：app-frame → app-modal → center-common → 页 css；令牌由 app-frame @import tokens.css */ ?>
<link rel="stylesheet" href="/assets/app-frame.css?v=<?= is_file(__DIR__.'/assets/app-frame.css') ? filemtime(__DIR__.'/assets/app-frame.css') : '1' ?>">
<link rel="stylesheet" href="/assets/app-modal.css?v=<?= is_file(__DIR__.'/assets/app-modal.css') ? filemtime(__DIR__.'/assets/app-modal.css') : '1' ?>">
<link rel="stylesheet" href="/assets/center-common.css?v=<?= is_file(__DIR__.'/assets/center-common.css') ? filemtime(__DIR__.'/assets/center-common.css') : '1' ?>">
<link rel="stylesheet" href="/assets/chart.css?v=<?= is_file(__DIR__.'/assets/chart.css') ? filemtime(__DIR__.'/assets/chart.css') : '1' ?>">
<script src="/assets/toast.js?v=<?= is_file(__DIR__.'/assets/toast.js') ? filemtime(__DIR__.'/assets/toast.js') : '1' ?>"></script>
<script src="/assets/open-app-tab.js?v=<?= is_file(__DIR__.'/assets/open-app-tab.js') ? filemtime(__DIR__.'/assets/open-app-tab.js') : '1' ?>"></script>
<script src="/assets/chart-render.js?v=<?= is_file(__DIR__.'/assets/chart-render.js') ? filemtime(__DIR__.'/assets/chart-render.js') : '1' ?>"></script>
</head>
<body>
<!-- 顶栏 40px 三段式（颜如栅：左主题 / 中简介 / 右相关 APP） -->
<div class="top">
  <span class="tp-left">📊 图表设计 <b class="tabno">CB00</b></span>
  <span class="tp-sub">选数据集 → 配编码 → 样式与实时预览 —— 产出「图表数据集」（kind=chart），零外网依赖 · 只读取数</span>
  <span class="top-acts">
    <a href="javascript:void(0)" onclick="openAppTab('BT01','报表设计','/sysconfig?app=report')" class="nav-chip up">⬆ 报表设计</a>
  </span>
</div>

<div class="wrap">
  <!-- ① 左栏：数据集（列表三必有：筛选 + 搜索 + （问数入口在报表中心）） -->
  <div class="tree">
    <div class="mc-tree-type-h">📚 数据集 <span class="cnt" id="cr-total"><?= count($rows) ?> 条</span></div>
    <div class="cr-toolbar-search">
      <input id="cr-kw" placeholder="🔍 搜索数据集…" oninput="crFilter()">
      <button class="cr-mini" onclick="crNew()" title="新建（SQL / 视图源）">＋</button>
    </div>
    <div class="mc-tree-cats" id="cr-cats">
      <div class="mc-tree-item on" data-k="all" onclick="crCat(this)">全部 <span class="cnt"><?= $counts['all'] ?></span></div>
      <div class="mc-tree-item" data-k="chart" onclick="crCat(this)">🎨 图表 <span class="cnt"><?= $counts['chart'] ?></span></div>
      <div class="mc-tree-item" data-k="kpi" onclick="crCat(this)">🔢 指标卡 <span class="cnt"><?= $counts['kpi'] ?></span></div>
      <div class="mc-tree-item" data-k="table" onclick="crCat(this)">📋 表格数据源 <span class="cnt"><?= $counts['table'] ?></span></div>
    </div>
    <div id="cr-list" class="cr-list"></div>
  </div>

  <!-- ② 主区 -->
  <div class="main">
    <div class="d-h" id="cr-head">📊 图表设计</div>

    <div class="sec">
      <div class="sec-h">① 数据集配置 <span class="cr-hint-line">（实体源请在「⬆ 报表设计」建好后回此处选图；此处可直接建 SQL / 视图源）</span></div>
      <div class="f4grid">
        <div class="f4i f4s2"><label>数据集名称 *</label><input id="cr-name" placeholder="如：质检六尺-预警采纳率趋势"></div>
        <div class="f4i"><label>数据源</label><select id="cr-src" data-dict="" onchange="crSrcChange()"><option value="sql">SQL 查询</option><option value="view">视图</option><option value="entity">实体</option></select></div>
        <div class="f4i"><label>引擎</label><select id="cr-engine"><option value="ceyuan">策元库</option><option value="zhiwei">智味库</option><option value="xianfeng">工作台库</option></select></div>
        <div class="f4i f4s2" id="cr-entity-wrap"><label>实体</label><input id="cr-entity" placeholder="如 clue / material"></div>
        <div class="f4i f4s2" id="cr-view-wrap" hidden><label>视图名</label><input id="cr-view" placeholder="如 v_active_forms"></div>
        <div class="f4i f4s2"><label>展示列（逗号分隔 · 可留空由服务端推断）</label><input id="cr-cols" placeholder="如 code,name"></div>
        <div class="f4m" id="cr-sql-wrap"><label>SQL（只读 SELECT/WITH）</label><textarea id="cr-sql" rows="3" placeholder="SELECT status, COUNT(*) AS n FROM form_defs GROUP BY status"></textarea></div>
      </div>
      <div class="cr-row">
        <button class="cr-mini cr-mini--p" id="cr-load" onclick="crLoad()">🔄 取数并识别字段</button>
        <span class="cr-hint-line" id="cr-fields">尚未取数</span>
      </div>
    </div>

    <div class="sec">
      <div class="sec-h">② 编码（维度 × 度量）</div>
      <div class="f4grid">
        <div class="f4i f4s2"><label>图表类型</label><select id="cr-type" onchange="crSpecChange()"></select></div>
        <div class="f4i"><label>维度</label><select id="cr-dim" onchange="crSpecChange()"></select></div>
        <div class="f4i"><label>度量</label><select id="cr-measure" onchange="crSpecChange()"></select></div>
        <div class="f4i"><label>度量2（散点/双序列）</label><select id="cr-measure2" onchange="crSpecChange()"></select></div>
        <div class="f4i"><label>聚合</label><select id="cr-agg" onchange="crSpecChange()">
          <option value="sum">求和 sum</option><option value="avg">平均 avg</option><option value="count">计数 count</option>
          <option value="max">最大 max</option><option value="min">最小 min</option></select></div>
        <div class="f4i"><label>排序</label><select id="cr-sort" onchange="crSpecChange()">
          <option value="none">不排序（原序）</option><option value="desc">降序</option><option value="asc">升序</option></select></div>
        <div class="f4i"><label>TopN（0=全部）</label><input id="cr-topn" type="number" min="0" max="50" value="0" oninput="crSpecChange()"></div>
        <div class="f4i"><label>单位</label><input id="cr-unit" placeholder="如 个 / % / 元" oninput="crSpecChange()"></div>
      </div>
      <div class="cr-hint-line" id="cr-accept">—</div>
    </div>

    <div class="sec">
      <div class="sec-h">🤖 AI 助手（草案制）<span class="cr-hint-line">（AI 只出草案 · 人确认才保存 · 生成过程绝不落库）</span></div>
      <div class="f4grid">
        <div class="f4i f4s2"><label>用一句人话描述你想看的图</label><input id="cr-ai-nl" placeholder="如：看各模块留痕条数对比，最多的排前面" onkeydown="if(event.key==='Enter'){event.preventDefault();crAiDraft();}"></div>
        <div class="f4i"><label>&nbsp;</label><button class="cr-mini cr-mini--p" id="cr-ai-go" onclick="crAiDraft()">🤖 生成草案</button></div>
        <div class="f4i"><label>&nbsp;</label><button class="cr-mini" id="cr-ai-pick" onclick="crAiPick()">📐 选型建议</button></div>
      </div>
      <div id="cr-ai-out"></div>
      <div class="cr-row" id="cr-ai-acts" style="display:none">
        <button class="cr-mini cr-mini--p" id="cr-ai-accept" onclick="crAiAccept()">✅ 采纳并填入表单</button>
        <button class="cr-mini" id="cr-ai-reject" onclick="crAiReject()">✕ 丢弃草案</button>
        <span class="cr-hint-line">采纳只填入表单，仍需点「💾 保存为图表数据集」才落库</span>
      </div>
    </div>

    <div class="sec">
      <div class="sec-h">③ 预览与保存 <span class="cr-hint-line">（改动 250ms 防抖后自动预览 · 走只读通道）</span></div>
      <div class="cr-stat" id="cr-stat"></div>
      <div id="cr-preview"></div>
      <div class="cr-row">
        <button class="cr-mini cr-mini--p" id="cr-save" onclick="crSave()">💾 保存为图表数据集</button>
        <button class="cr-mini" id="cr-publish" onclick="crPublish()">🚀 发布</button>
        <button class="cr-mini" id="cr-unpublish" onclick="crUnpublish()">⏸ 下线</button>
        <button class="cr-mini" id="cr-submit-rev" onclick="crSubmitReview()">🧑🤝🧑 提交复核</button>
        <button class="cr-mini" onclick="crViewUse()">👁 使用态查看</button>
        <button class="cr-mini" id="cr-reset" onclick="crReset()">↺ 重置</button>
        <span class="cr-hint-line" id="cr-save-hint"></span>
      </div>
      <div class="cr-hint-line" id="cr-pub-hint"></div>
      <div class="cr-hint-line" id="cr-rev-hint"></div>
    </div>
  </div>
</div>

<script>
window.CR_BOOT = <?= $boot ?>;
</script>
<script>
/* ============ 图表设计器 · S3 交互（三态必现 · Esc 栈 · 防重复提交 · 错误持久） ============ */
var $ = function (id) { return document.getElementById(id); };
var ST = { rows: [], sel: null, cfg: { source_type: 'sql', engine: 'ceyuan', entity: '', view_name: '', sql_text: '', cols: [] }, data: { fields: [], cols: [], rows: [] }, spec: { type: 'line', encode: { dim: '', measure: '', measure2: '', agg: 'sum', sort: 'none', topn: 0 }, title: '', unit: '', note: '' }, cat: 'all', kw: '', editId: 0, busy: false, specFromSaved: false, pendingSpec: null };
/* Esc 栈（触感通 裁决 17：常量数组 · 不为预留建 DOM） */
var ESC_STACK = ['.se-dlg.on', '.cr-panel:not(.hidden)'];
document.addEventListener('keydown', function (e) {
  if (e.key !== 'Escape') { return; }
  for (var i = ESC_STACK.length - 1; i >= 0; i--) {
    var list = document.querySelectorAll(ESC_STACK[i]);
    if (list.length) { list[list.length - 1].classList.remove('on'); return; }
  }
});
function crStat(msg, kind) { var el = $('cr-stat'); el.textContent = msg || ''; el.className = 'cr-stat' + (kind ? ' is-' + kind : ''); }
function crEsc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
/* 🔒 错误文案归一（掘其用 2026-09-16 · 双人走查实测发现）：服务端 error 可能是字符串，
   也可能是对象（历史端点返回 {"code":"DENY"}）—— 直接拼会显示 "[object Object]"，用户看不懂失败原因。
   统一抽出可读文案：字符串原样；对象取 message/error/code；都没有则给兜底 + JSON 片段便于排查。 */
function crErr(e) {
  if (e === null || e === undefined || e === '') { return '未知原因'; }
  if (typeof e === 'string') { return e; }
  if (typeof e === 'object') {
    var m = e.message || e.error || e.msg || e.code || e.reason;
    if (typeof m === 'string' && m !== '') { return m; }
    try { return JSON.stringify(e); } catch (x) { return '未知错误'; }
  }
  return String(e);
}
function crTypeMeta(type) { var t = ChartRender.types().filter(function (x) { return x.type === type; })[0]; return t || { label: type, accept: { dim: [0, 9], measure: [0, 9] } }; }

/* ① 左栏：列表（筛选 + 搜索 · 空态给指引） */
function crRenderList() {
  var host = $('cr-list'); var list = ST.rows.filter(function (r) {
    if (ST.cat !== 'all' && (r.kind || 'table') !== ST.cat) { return false; }
    if (ST.kw && (r.name || '').toLowerCase().indexOf(ST.kw) < 0) { return false; }
    return true;
  });
  if (!list.length) {
    host.innerHTML = '<div class="cr-empty">暂无数据集<span class="cr-hint">可点上方「＋」用 SQL 直接建图，或先去「⬆ 报表设计」建数据源</span></div>';
    return;
  }
  host.innerHTML = list.map(function (r) {
    var k = r.kind === 'chart' ? '🎨' : (r.kind === 'kpi' ? '🔢' : '📋');
    return '<div class="cr-list-item' + (ST.editId === r.id ? ' on' : '') + '" onclick="crPick(' + r.id + ')">' + k + ' ' + crEsc(r.name) +
      '<span class="meta">#' + r.id + ' · ' + crEsc(r.source_type) + '/' + crEsc(r.engine) + ' · ' + crEsc(r.status || 'draft') + ' · v' + (r.spec_ver || 1) + '</span></div>';
  }).join('');
}
function crCat(el) { ST.cat = el.getAttribute('data-k'); document.querySelectorAll('#cr-cats .mc-tree-item').forEach(function (x) { x.classList.toggle('on', x === el); }); crRenderList(); }
function crFilter() { ST.kw = ($('cr-kw').value || '').toLowerCase(); crRenderList(); }
function crNew() { ST.editId = 0; ST.sel = null; ST.specFromSaved = false; ST.pendingSpec = null; ST.data = { fields: [], cols: [], rows: [] }; ST.spec = { type: 'line', encode: { dim: '', measure: '', measure2: '', agg: 'sum', sort: 'none', topn: 0 }, title: '', unit: '', note: '' }; crFillForm(null); crRenderList(); crStat('已切到「新建」：填 SQL/视图 → 取数 → 配编码', ''); crPreviewLocal(); }

/* 数值列判定：真值优先（扫行值）→ ftype → 名称启发式（修：原仅靠名称，致 n/money 等短名漏判） */
function crIsNumeric(f) {
  if (f.ftype === 'number') { return true; }
  var hit = false, ok = true;
  (ST.data.rows || []).slice(0, 40).forEach(function (r) {
    var v = r[f.field];
    if (v === '' || v === null || v === undefined) { return; }
    hit = true; if (!isFinite(parseFloat(v))) { ok = false; }
  });
  if (hit && ok) { return true; }
  return /count|qty|num|amount|price|rate|score|total|sum|avg|pct|ratio|cnt|^n$|比例|数|率|值|量|额/.test(String(f.field));
}

/* 取字段候选并回填下拉（数值列优先置顶；无数值列时才降级「按维度计数」，且不覆盖已保存规格） */
function crFillSelectors() {
  var fields = ST.data.fields || [], cols = ST.data.cols || [];
  var all = fields.length ? fields : cols.map(function (c) { return { field: c, label: c, ftype: 'text' }; });
  var dimOpts = ['<option value="">— 选择 —</option>'];
  var numList = [], otherList = [];
  all.forEach(function (f) {
    dimOpts.push('<option value="' + crEsc(f.field) + '">' + crEsc(f.label || f.field) + '</option>');
    (crIsNumeric(f) ? numList : otherList).push(f);
  });
  /* 度量候选 = 全部列（数值列置顶）——保证已保存 spec 的 measure 一定能回填 */
  var meaOpts = ['<option value="">— 选择 —</option>'].concat(numList.concat(otherList).map(function (f) {
    return '<option value="' + crEsc(f.field) + '">' + crEsc(f.label || f.field) + (crIsNumeric(f) ? '' : '（非数值）') + '</option>';
  }));
  var fallbackCount = false;
  if (!numList.length && !ST.specFromSaved) { fallbackCount = true; $('cr-agg').value = 'count'; }
  ['cr-dim', 'cr-measure2'].forEach(function (id) { var keep = $(id).value; $(id).innerHTML = (id === 'cr-dim' ? dimOpts : ['<option value="">— 无 —</option>'].concat(meaOpts.slice(1))).join(''); $(id).value = keep; });
  var keepM = $('cr-measure').value; $('cr-measure').innerHTML = meaOpts.join(''); $('cr-measure').value = keepM;
  /* 自动择首：维度取第 1 列；度量取首个数值列（无数值列 = 维度列 + count；已载入规格则不覆盖） */
  if (!$('cr-dim').value && dimOpts.length > 1) { $('cr-dim').value = dimOpts[1].match(/value="([^"]*)"/)[1]; }
  if (!$('cr-measure').value && !ST.specFromSaved && meaOpts.length > 1) {
    $('cr-measure').value = numList.length ? numList[0].field : $('cr-dim').value;
  }
  var names = all.map(function (f) { return f.label || f.field; });
  $('cr-fields').textContent = ST.data.rows.length
    ? ('已识别 ' + names.length + ' 个字段（数值列 ' + numList.length + '）· ' + ST.data.rows.length + ' 行' +
       (!numList.length && fallbackCount ? '（无数值列 → 已设为「按维度计数」）' : ''))
    : '未取到数据';
}

/* ② 编码区：契约 accept 校验（禁用 + 说明原因 · 不静默） */
function crSpecChange() {
  var md = crTypeMeta($('cr-type').value);
  ST.spec.type = $('cr-type').value;
  ST.spec.encode = { dim: $('cr-dim').value, measure: $('cr-measure').value, measure2: $('cr-measure2').value, agg: $('cr-agg').value, sort: $('cr-sort').value, topn: parseInt($('cr-topn').value, 10) || 0 };
  ST.spec.unit = $('cr-unit').value; ST.spec.title = $('cr-name').value;
  var dimNeed = md.accept && md.accept.dim ? md.accept.dim : [0, 9];
  var mNeed = md.accept && md.accept.measure ? md.accept.measure : [0, 9];
  var notes = [];
  if (dimNeed[0] === 0) { $('cr-dim').disabled = true; notes.push('该型不需要维度'); } else { $('cr-dim').disabled = false; }
  if (dimNeed[0] > 1) { notes.push('该型需 ≥' + dimNeed[0] + ' 个维度（如雷达图：按维度值的条数计）'); }
  if (mNeed[1] >= 2) { $('cr-measure2').disabled = false; notes.push('该型支持第 2 度量'); } else { $('cr-measure2').disabled = true; }
  $('cr-accept').textContent = '📐 ' + md.label + '（' + (md.group || '') + '）· 维度 ' + dimNeed[0] + '–' + (dimNeed[1] === 9 ? '∞' : dimNeed[1]) + ' · 度量 ' + mNeed[0] + '–' + mNeed[1] + (notes.length ? ' · ' + notes.join('；') : '');
  crPreviewLocal();
}

/* ③ 预览（纯前端重绘 · 不请求） */
function crPreviewLocal() {
  var host = $('cr-preview');
  if (!ST.data.rows.length) { ChartRender.render(host, ST.spec, { rows: [] }, {}); return; }
  ChartRender.render(host, ST.spec, { rows: ST.data.rows }, { subtitle: '预览（' + ST.data.rows.length + ' 行）' });
}

/* 取数（防重复提交 + 错误持久） */
var crTimer = null;
function crLoad(silent) {
  if (ST.busy) { return; }
  if (!$('cr-name').value.trim()) { crStat('⚠ 请先填数据集名称', 'err'); $('cr-name').focus(); return; }
  ST.busy = true; $('cr-load').disabled = true;
  crStat('⏳ 取数中…（只读通道）', '');
  var payload = {
    source_type: $('cr-src').value, engine: $('cr-engine').value,
    entity: $('cr-entity').value.trim(), view_name: $('cr-view').value.trim(),
    sql_text: $('cr-sql').value, cols: ($('cr-cols').value || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean),
    params: [], param_values: {}
  };
  fetch('/api/reports/preview', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j.ok) { crStat('❌ 取数失败：' + crErr(j.error) + ' · 可重试', 'err'); return; }
      ST.data = { fields: j.fields || [], cols: j.cols || [], rows: j.rows || [] };
      crFillSelectors();
      /* 载入规格回填（在选项就绪后应用 dim/measure/measure2 —— 修：原仅回填 type/agg，dim/measure 会丢） */
      if (ST.pendingSpec) {
        var sp = ST.pendingSpec, en = sp.encode || {};
        if (en.dim) { $('cr-dim').value = en.dim; }
        if (en.measure) { $('cr-measure').value = en.measure; }
        if (en.measure2) { $('cr-measure2').value = en.measure2; }
        if (en.agg) { $('cr-agg').value = en.agg; }
        if (en.sort) { $('cr-sort').value = en.sort; }
        if (en.topn !== undefined && en.topn !== null) { $('cr-topn').value = en.topn; }
        ST.pendingSpec = null;
      }
      crSpecChange();
      if (!silent) { crStat('✅ 已取数：' + ST.data.rows.length + ' 行 · ' + (ST.data.fields || []).length + ' 字段', 'ok'); }
    })
    .catch(function (e) { crStat('❌ 取数异常：' + e.message + ' · 可重试', 'err'); })
    .then(function () { ST.busy = false; $('cr-load').disabled = false; });
}
function crDebounced() { if (crTimer) { clearTimeout(crTimer); } crTimer = setTimeout(function () { crLoad(true); }, 250); }

/* 选数据集 → 回填配置 → 取数 → 预览 */
function crPick(id) {
  var r = ST.rows.filter(function (x) { return x.id === id; })[0]; if (!r) { return; }
  ST.editId = id; ST.sel = r; crFillForm(r); crRenderList();
  var k = r.kind || 'table';
  crStat('已载入 #' + id + '「' + r.name + '」· kind=' + k + (r.spec_ver ? ' · v' + r.spec_ver : '') +
    (k === 'table' ? ' · 📋 table 型：发布走 table 校验（名称+数据源+列配置+试运行，无需图表规格）' : ''), '');
}
function crFillForm(r) {
  $('cr-name').value = r ? (r.name || '') : '';
  $('cr-src').value = r ? (r.source_type || 'sql') : 'sql';
  $('cr-engine').value = r ? (r.engine || 'ceyuan') : 'ceyuan';
  $('cr-entity').value = r ? (r.entity || '') : '';
  $('cr-view').value = r ? (r.view_name || '') : '';
  $('cr-sql').value = r ? (r.sql_text || '') : '';
  $('cr-cols').value = r && r.cols && r.cols.length ? r.cols.join(',') : '';
  $('cr-type').innerHTML = ChartRender.types().map(function (t) { return '<option value="' + t.type + '">' + crEsc(t.label) + '（' + crEsc(t.group) + '）</option>'; }).join('');
  var sp = r && r.spec_json ? r.spec_json : null;
  ST.specFromSaved = !!sp; ST.pendingSpec = sp;
  if (sp) {
    $('cr-type').value = sp.type || 'line';
    $('cr-agg').value = (sp.encode && sp.encode.agg) || 'sum';
    $('cr-sort').value = (sp.encode && sp.encode.sort) || 'none';
    $('cr-topn').value = (sp.encode && sp.encode.topn) || 0;
    $('cr-unit').value = sp.unit || '';
  } else { $('cr-type').value = 'line'; }
  $('cr-save').textContent = r && r.kind === 'chart' ? '💾 保存修改' : '💾 保存为图表数据集';
  $('cr-save-hint').textContent = r ? ('将复用该数据集（#' + r.id + '）配置，仅保存图表规格 spec_json') : '将新建数据集（kind=chart）';
  crSrcChange(true);
  if (r && (r.sql_text || r.view_name || r.entity)) { crLoad(true); }
  else { crFillSelectors(); crSpecChange(); }
}
function crSrcChange(skip) {
  var s = $('cr-src').value;
  $('cr-entity-wrap').hidden = s !== 'entity';
  $('cr-view-wrap').hidden = s !== 'view';
  $('cr-sql-wrap').hidden = s !== 'sql';
  if (s === 'entity') { $('cr-entity').focus(); }
  if (!skip) { crStat('数据源改为 ' + s + '：请填配置后点「取数」', ''); }
}
function crReset() { crFillForm(ST.sel); crStat('已重置为载入时状态', ''); }

/* 保存（防重复提交 · 落 report_meta · kind=chart） */
function crSave() {
  if (ST.busy) { return; }
  var name = $('cr-name').value.trim();
  if (!name) { crStat('⚠ 请填数据集名称', 'err'); $('cr-name').focus(); return; }
  var e = ST.spec.encode;
  if (!e.measure) { crStat('⚠ 请选择度量（数值列）', 'err'); $('cr-measure').focus(); return; }
  var body = {
    action: ST.editId > 0 ? 'update' : 'add', id: ST.editId || 0, name: name,
    source_type: $('cr-src').value, engine: $('cr-engine').value, entity: $('cr-entity').value.trim(),
    view_name: $('cr-view').value.trim(), sql_text: $('cr-sql').value,
    cols: ($('cr-cols').value || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean),
    kind: 'chart', status: (ST.sel && ST.sel.status) || 'draft',
    spec_json: { type: ST.spec.type, encode: e, unit: $('cr-unit').value, title: name, note: '' }
  };
  ST.busy = true; $('cr-save').disabled = true; crStat('⏳ 保存中…', '');
  fetch('/api/reports', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j.ok) { crStat('❌ 保存失败：' + crErr(j.error) + ' · 可重试', 'err'); return; }
      crStat('✅ 已保存 #' + j.id + ' · 正在载入…', 'ok');
      setTimeout(function () { location.href = '/chart-designer.php?id=' + j.id; }, 700);
    })
    .catch(function (err) { crStat('❌ 保存异常：' + err.message + ' · 可重试', 'err'); })
    .then(function () { ST.busy = false; $('cr-save').disabled = false; });
}

/* 🚀 S5 发布缝：发布/下线（发布前四项校验在服务端 · 试运行不过则拒绝） + 使用态入口 */
function crPubState() {
  var r = ST.sel || null;
  var st = r ? (r.status || 'draft') : 'draft';
  $('cr-pub-hint').textContent = ST.editId
    ? ('当前状态：' + (st === 'published' ? ('已发布（' + (r.published_at || '').slice(0, 16) + '）') : '草稿（未在使用态出现）') + ' · 发布后可在「👁 使用态查看」见到')
    : '尚未保存：请先「💾 保存为图表数据集」，再发布';
  /* 🧑🤝🧑 第二人复核状态（老路 2026-09-16 裁 ①）：只有 AI 草案（有起草人）才受此闸约束 */
  var by = r ? (r.ai_draft_by || '') : '';
  var rv = r ? (r.ai_review || '') : '';
  if (!ST.editId) { $('cr-rev-hint').textContent = ''; return; }
  if (!by) { $('cr-rev-hint').textContent = '🧑🤝🧑 本条非 AI 草案（手工设计）—— 不受"第二人复核"闸约束，可直接发布'; return; }
  var map = { '': '未提交复核（发布会被拒）', 'pending': '⏳ 待第二人复核（发布会被拒，等**另一个人**复核）', 'approved': '✅ 已通过第二人复核（可发布）', 'rejected': '✕ 已被退回（请修改后重新提交复核）' };
  $('cr-rev-hint').textContent = '🧑🤝🧑 AI 草案 · 起草人 ' + by + ' · 复核态：' + (map[rv] || rv) + (rv === 'approved' ? ('（复核人 ' + (r.ai_review_by || '') + ' · ' + (r.ai_review_at || '').slice(0, 16) + '）') : '');
  $('cr-submit-rev').style.display = (rv === 'approved') ? 'none' : '';
}
function crSubmitReview() {
  if (ST.editId <= 0) { crStat('⚠ 请先保存数据集，再提交复核', 'err'); return; }
  if (ST.busy) { return; }
  ST.busy = true; $('cr-submit-rev').disabled = true;
  fetch('/api/reports', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'ai_review', op: 'submit', id: ST.editId }) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j.ok) { crStat('❌ 提交复核失败：' + crEsc(crErr(j.error)), 'err'); return; }
      crStat('✅ 已提交复核 —— 请找**另一个人**点「🧑🤝🧑 复核」（复核人不得是起草人本人）', 'ok');
      setTimeout(function () { location.reload(); }, 900);
    })
    .catch(function (e) { crStat('❌ 提交异常：' + crEsc(e.message), 'err'); })
    .then(function () { ST.busy = false; $('cr-submit-rev').disabled = false; });
}
function crPublish() {
  if (ST.editId <= 0) { crStat('⚠ 请先保存数据集，再点「🚀 发布」', 'err'); return; }
  if (ST.busy) { return; }
  ST.busy = true; $('cr-publish').disabled = true; crStat('⏳ 发布中（服务端四项校验 + 试运行）…', '');
  fetch('/api/reports', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'publish', id: ST.editId }) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j.ok) { crStat('❌ 发布失败：' + crErr(j.error), 'err'); return; }
      var w = j.widget || {};
      crStat('✅ 已发布（status=' + j.status + ' · ' + (j.published_at || '') + '）· 发布缝：' + w.widget_type + '#' + w.ref_id, 'ok');
      setTimeout(function () { location.reload(); }, 900);
    })
    .catch(function (e) { crStat('❌ 发布异常：' + e.message, 'err'); })
    .then(function () { ST.busy = false; $('cr-publish').disabled = false; });
}
function crUnpublish() {
  if (ST.editId <= 0) { return; }
  fetch('/api/reports', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'unpublish', id: ST.editId }) })
    .then(function (r) { return r.json(); })
    .then(function (j) { crStat(j.ok ? '⏸ 已下线（使用态不再显示）' : ('❌ 下线失败：' + crErr(j.error)), j.ok ? '' : 'err'); if (j.ok) { setTimeout(function () { location.reload(); }, 800); } });
}
function crViewUse() { location.href = '/chart-view.php' + (ST.editId ? ('?id=' + ST.editId) : ''); }

/* ============ 🤖 S6 AI 草案三件（草案制 · 人确认才落地） ============ */
var AI = { spec: null, datasetId: 0, why: '', adjustments: [], shown: false, kind: '' };
function crAiOut(html, cls) { $('cr-ai-out').innerHTML = '<div class="cr-stat' + (cls ? ' is-' + cls : '') + '" id="cr-ai-msg">' + html + '</div>'; }
function crAiActs(show) { $('cr-ai-acts').style.display = show ? 'flex' : 'none'; }
/* 白名单 = 左栏数据集 + 其字段（字段取当前已取数的字段；未取数则用数据集 cols）
   ⚠️ 字段类型由 crIsNumeric() 按真实数据判定后回传 —— 数据集 cols 里往往没有类型（AI 选型/兜底都依赖它） */
function crAiFields() {
  var fs = (ST.data.fields && ST.data.fields.length) ? ST.data.fields : (ST.data.cols || []).map(function (c) { return { field: c, label: c }; });
  return fs.map(function (f) { return { field: f.field, label: f.label || f.field, type: crIsNumeric(f) ? 'number' : 'text' }; });
}
function crAiSources() {
  var mine = crAiFields();
  return ST.rows.map(function (r) {
    return { id: r.id, name: r.name, kind: r.kind || 'table', cols: (ST.editId === r.id && mine.length) ? mine : (r.cols || []).map(function (c) { return { field: c, label: c, type: '' }; }) };
  });
}
function crAiBusy(b) { ['cr-ai-go', 'cr-ai-pick'].forEach(function (id) { $(id).disabled = b; }); }
function crAiLog(event, extra) {
  var body = { action: 'ai_log', event: event, id: ST.editId || 0, type: (AI.spec && AI.spec.type) || '', why: AI.why || '' };
  if (extra) { for (var k in extra) { body[k] = extra[k]; } }
  try { fetch('/api/reports', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }); } catch (e) { }
}
function crAiDraft() {
  var nl = $('cr-ai-nl').value.trim();
  if (!nl) { crAiOut('⚠ 请先用一句人话描述你想看的图', 'err'); $('cr-ai-nl').focus(); return; }
  if (ST.busy) { return; }
  ST.busy = true; crAiBusy(true);
  crAiOut('⏳ AI 生成草案中（白名单锚定 · 不合格项会被服务端拒绝并如实告知）…');
  fetch('/api/reports', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'draft', nl: nl, sources: crAiSources() }) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j.ok) { AI.shown = false; crAiActs(false); crAiOut('❌ 生成失败：' + crEsc(crErr(j.error)), 'err'); return; }
      AI.spec = j.spec || null; AI.datasetId = j.dataset_id || 0; AI.why = j.why || ''; AI.adjustments = j.adjustments || []; AI.shown = true; AI.kind = 'draft';
      var h = [];
      if (j.degraded) { h.push('<b>⚠ ' + crEsc(crErr(j.error)) + '</b>'); }
      else if (j.usable === false) { h.push('<b>⚠ 草案不完整（' + crEsc((j.unusable_why || []).join('、')) + '）—— 建议换个说法重试，或直接手工配置</b>'); }
      else { h.push('✅ 草案已生成' + (j.model ? '（' + crEsc(j.model) + '）' : '') + ' · 置信度 ' + Math.round((j.confidence || 0) * 100) + '%'); }
      h.push('📌 数据集：#' + AI.datasetId + '「' + crEsc(j.dataset_name || '') + '」');
      var sp = AI.spec || {};
      var md = crTypeMeta(sp.type || 'bar');
      h.push('📊 建议：<b>' + crEsc(md.label || sp.type) + '</b> · 维度 <b>' + crEsc((sp.encode || {}).dim || '（无）') + '</b> · 度量 <b>' + crEsc((sp.encode || {}).measure || '（无）') + '</b> · 聚合 ' + crEsc((sp.encode || {}).agg || ''));
      if (AI.why) { h.push('💡 理由：' + crEsc(AI.why)); }
      if (AI.adjustments.length) { h.push('<b>🔒 服务端校验纠正 ' + AI.adjustments.length + ' 处</b>（未静默采用）：' + AI.adjustments.map(crEsc).join('；')); }
      crAiOut(h.join('<br>'), j.degraded ? 'err' : 'ok');
      crAiActs(true);
      crAiLog('draft', { edited: false });
    })
    .catch(function (e) { crAiActs(false); crAiOut('❌ 生成异常：' + crEsc(e.message) + ' · 可重试', 'err'); })
    .then(function () { ST.busy = false; crAiBusy(false); });
}
function crAiPick() {
  var fields = crAiFields();
  if (!fields.length) { crAiOut('⚠ 请先「🔄 取数并识别字段」（选型建议需要字段清单）', 'err'); return; }
  crAiBusy(true);
  crAiOut('⏳ 正在给选型建议…');
  fetch('/api/reports', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'pick', fields: fields, intent: $('cr-ai-nl').value.trim() }) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j.ok) { crAiOut('❌ 选型失败：' + crEsc(crErr(j.error)), 'err'); return; }
      var ss = j.suggestions || [];
      if (!ss.length) { crAiOut('— 暂无建议', 'err'); return; }
      crAiOut((j.degraded ? '<b>⚠ ' + crEsc(crErr(j.error)) + '</b><br>' : '📐 选型建议（点一下即套用该型）：<br>')
        + ss.map(function (s, i) { return '<span class="cr-mini cr-chip" onclick="crAiUseType(' + i + ')" data-t="' + crEsc(s.type) + '">' + crEsc(s.label) + '（匹配 ' + Math.round((s.fit || 0) * 100) + '%）</span> ' + crEsc(s.why); }).join('<br>'), j.degraded ? 'err' : 'ok');
      AI.pickList = ss;
    })
    .catch(function (e) { crAiOut('❌ 选型异常：' + crEsc(e.message), 'err'); })
    .then(function () { crAiBusy(false); });
}
function crAiUseType(i) {
  var s = (AI.pickList || [])[i]; if (!s) { return; }
  $('cr-type').value = s.type; crSpecChange();
  crStat('✅ 已套用建议图型：' + s.label, 'ok');
}
function crAiAccept() {
  if (!AI.spec || AI.editId === undefined) { }
  if (!AI.shown) { return; }
  var sp = AI.spec, en = sp.encode || {};
  $('cr-type').value = sp.type || 'bar';
  $('cr-agg').value = en.agg || 'sum';
  $('cr-sort').value = en.sort || 'none';
  $('cr-topn').value = en.topn || 0;
  $('cr-unit').value = sp.unit || '';
  if (sp.title) { $('cr-name').value = sp.title; }
  ST.specFromSaved = false;
  /* 选项就绪后回填 dim/measure（与"载入已保存规格"同一时序，避免选项未就绪而丢值） */
  crFillSelectors();
  if (en.dim) { $('cr-dim').value = en.dim; }
  if (en.measure) { $('cr-measure').value = en.measure; }
  if (en.measure2) { $('cr-measure2').value = en.measure2; }
  crSpecChange();
  var changed = !(en.dim === (ST.spec.encode || {}).dim && en.measure === (ST.spec.encode || {}).measure && (sp.type || '') === ST.spec.type);
  crAiLog('accept', { edited: !!changed });
  crAiOut('✅ 草案已填入表单（<b>尚未落库</b>）—— 请核对后点「💾 保存为图表数据集」', 'ok');
  crAiActs(false);
  crStat('✅ 已采纳 AI 草案（人确认环节：请检查维度/度量后保存）', 'ok');
}
function crAiReject() {
  crAiLog('reject', {});
  AI.spec = null; AI.shown = false;
  crAiActs(false);
  crAiOut('✕ 已丢弃草案（未写入任何数据）', '');
}

/* 启动 */
ST.rows = (window.CR_BOOT.rows || []); ST.editId = (window.CR_BOOT.sel && window.CR_BOOT.sel.id) || 0; ST.sel = window.CR_BOOT.sel || null;
$('cr-type').innerHTML = ChartRender.types().map(function (t) { return '<option value="' + t.type + '">' + crEsc(t.label) + '（' + crEsc(t.group) + '）</option>'; }).join('');
crRenderList(); crFillForm(ST.sel); crSrcChange(true); crPubState();
['cr-name', 'cr-cols', 'cr-sql', 'cr-view', 'cr-entity'].forEach(function (id) { $(id).addEventListener('input', crDebounced); });
crStat(ST.sel ? ('已载入 #' + ST.sel.id + '「' + ST.sel.name + '」') : '新建：从左栏选一个数据集，或填 SQL 直接建图', ST.sel ? 'ok' : '');
</script>
</body>
</html>
