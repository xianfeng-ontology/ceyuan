/* ═══════════════════════════════════════════════════════════════════════
   F21 本体星图 · 零依赖自绘 SVG 组件（2026-09-07 · 码可溯）
   - 扩展先例：zhiwei radar-chart.js / trend-chart.js 同款手写 SVG 模式，不引任何图表库
   - 数据全链路实时 GET（策元只读 ref API），节点计数零写死（DB==API==徽标三值相等）
   - 色板经 CSS class（starmap.css token）取色，JS 内零硬编码色值
   - 视图：①星图总览（树簇 × 实时层级星点）②单树分层展开（SVG 树）③节点三链路下钻抽屉
   ═══════════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  var API = {
    list: '/api/cat/ref/treelist',
    tree: '/api/cat/ref/tree?type=',
    node: '/api/cat/ref/node?code='
  };
  var TYPE_CN = {
    org: '组织资源', mat: '物料分类', equ: '设备分类', prc: '配方工艺', qlt: '质量检验',
    doc: '订单分类', kb: '知识文档', flv: '风味知识', sen: '品评', sfs: '风味品评融合',
    rdp: '研发项目', geo: '产地区域',
    wo: '生产订单与工单', tms: '物流运输与追溯', ppd: '生产过程数据', mkt: '营销活动与会展',
    mi: '竞品与市场情报', kpi: '企业KPI与目标', eoee: '设备运行与OEE', eem: '能源与环境监测',
    cost: '成本模型', cip: '清洗消毒执行'
  };
  var TYPE_IC = {
    org: '🏢', mat: '📦', equ: '⚙️', prc: '🧪', qlt: '🔬', doc: '📑', kb: '📚',
    sfs: '🧬', rdp: '📋', geo: '🌍', sen: '🗣', flv: '🌿'
  };
  var SKEL_IC = '🧬';
  var S = {
    list: null, mode: 'ov', type: null, meta: null, tree: null, flat: null,
    target: 2, openMore: {}, sel: null, tab: 'fields', detail: null, idx: 0, skelOpen: false
  };

  function typeCn(t) { return TYPE_CN[t] || (t ? String(t).toUpperCase() : t || ''); }
  function typeIc(t) { return TYPE_IC[t] || SKEL_IC; }
  function codeW(code) { return Math.max(20, String(code || '').length * 6 + 8); }

  async function apiGet(url) {
    var r = await fetch(url, { credentials: 'same-origin' });
    if (!r.ok) { throw new Error('HTTP ' + r.status); }
    var j = await r.json();
    if (!j || j.ok === false) { throw new Error((j && j.error) || '接口返回异常'); }
    return j;
  }

  function showLoading(html) {
    var ld = $('sm-loading'); var em = $('sm-empty');
    if (ld) { ld.style.display = 'flex'; ld.innerHTML = html || '⏳ 正在连接本体宇宙…'; }
    if (em) { em.style.display = 'none'; }
  }
  function hideLoading() { var ld = $('sm-loading'); if (ld) { ld.style.display = 'none'; } }

  function setEmpty(html) {
    var em = $('sm-empty');
    if (!em) { return; }
    em.innerHTML = html || '';
    em.style.display = 'flex';
    var ld = $('sm-loading'); if (ld) { ld.style.display = 'none'; }
  }

  /* ═══════════ ① 统计徽标 + 图例 + 骨架区（数据来自 treelist 实时响应） ═══════════ */
  function renderStats() {
    var j = S.list;
    var set = function (id, v) {
      var st = $(id); if (!st) { return; }
      var n = st.querySelector('.sm-n'); if (n) { n.textContent = v; }
      st.setAttribute('data-v', v);
    };
    set('st-total', j.total);
    set('st-fields', j.fieldTotal);
    set('st-trees', j.main.length);
    set('st-skel', j.skeleton.length);
  }

  function renderLegend() {
    var box = $('sm-legend'); if (!box) { return; }
    var html = '<span class="sm-lg-t">🌌 树簇图例</span>';
    S.list.main.forEach(function (m, i) {
      html += '<span class="lg-chip" data-idx="' + i + '" title="点击进入 ' + esc(typeCn(m.type)) + ' 分层展开（' + m.count + ' 节点 · ' + m.fields + ' 字段）">' +
        '<span class="lg-dot" style="background:var(--sm' + i + ')"></span>' +
        typeIc(m.type) + ' ' + esc(typeCn(m.type)) +
        ' <span class="lg-cnt">' + m.count + '</span></span>';
    });
    html += '<span class="lg-chip skel" data-skel="1" title="展开/收起骨架折叠区">' +
      '<span class="lg-dot" style="background:var(--sm-skel)"></span>🗂 骨架 <span class="lg-cnt">' +
      S.list.skeleton.length + '</span></span>';
    box.innerHTML = html;
    box.querySelectorAll('.lg-chip[data-idx]').forEach(function (ch) {
      ch.addEventListener('click', function () { openTree(parseInt(ch.getAttribute('data-idx'), 10)); });
    });
    var sk = box.querySelector('.lg-chip[data-skel]');
    if (sk) { sk.addEventListener('click', function () { toggleSkel(true); }); }
  }

  function renderSkel() {
    var nEl = $('skel-n'); if (nEl) { nEl.textContent = S.list.skeleton.length + ' 型 · 共 ' + S.list.skeleton.length + ' 节点（单节点 · 未长成主树）'; }
    var body = $('skel-body'); if (!body) { return; }
    /* 文案微修复：计数行不再重复根名/固定“1 节点”，只按需显示字段数 */
    var shortName = function (n) {
      return String(n || '').replace(/本体$/u, '').replace(/（.*）$/u, '').trim();
    };
    var html = '';
    S.list.skeleton.forEach(function (m) {
      var root = m.roots && m.roots[0];
      var label = shortName(root ? root.name : typeCn(m.type));
      html += '<span class="skel-chip" data-t="' + esc(m.type) + '" title="骨架型 · 点击分层展开查看（' + esc(label) + '）">' +
        SKEL_IC + ' ' + esc(label) +
        (m.fields > 0 ? '<span class="sk-cnt">' + m.fields + ' 字段</span>' : '') + '</span>';
    });
    body.innerHTML = html;
    body.querySelectorAll('.skel-chip').forEach(function (ch) {
      ch.addEventListener('click', function () { openSkeletonType(ch.getAttribute('data-t')); });
    });
  }

  function toggleSkel(force) {
    var body = $('skel-body'); var arr = $('skel-arr'); if (!body) { return; }
    S.skelOpen = force === true ? true : (force === false ? false : !S.skelOpen);
    body.style.display = S.skelOpen ? 'flex' : 'none';
    if (arr) { arr.textContent = S.skelOpen ? '▴' : '▾'; }
  }

  /* ═══════════ ② 星图总览（树簇 × 实时层级星点，自绘 SVG） ═══════════ */
  function renderOverview() {
    S.mode = 'ov';
    var tb = $('sm-toolbar'); if (tb) { tb.style.display = 'none'; }
    hideLoading();
    var main = S.list.main;
    if (!main.length) { setEmpty('本库暂未有料树（节点&gt;1）——本体数据持续建设中'); return; }
    var svg = $('sm-svg'); if (!svg) { return; }
    var W = 1420, H = 760;
    var cols = Math.ceil(main.length / Math.max(1, Math.round(main.length / 5)));
    var rows = Math.ceil(main.length / cols);
    var cellW = W / cols;
    var rowY = rows > 1 ? [250, 560] : [360];
    var parts = [];
    parts.push('<rect width="' + W + '" height="' + H + '" fill="transparent"></rect>');
    main.forEach(function (m, i) {
      var col = i % cols, row = Math.floor(i / cols);
      var cx = (col + 0.5) * cellW;
      var cy = rowY[row >= rowY.length ? rowY.length - 1 : row] || 250;
      var maxR = Math.min(cellW / 2 - 18, 130);
      var rr = Math.min(maxR, 26 + Math.sqrt(m.count) * 6.5);
      var cl = 'c' + i, sl = 's' + i;
      /* 光晕 */
      parts.push('<circle class="' + cl + ' sm-glow" cx="' + cx + '" cy="' + cy + '" r="' + (rr + 6) + '"></circle>');
      parts.push('<circle class="' + cl + ' sm-glow2" cx="' + cx + '" cy="' + cy + '" r="' + (rr * 0.55) + '"></circle>');
      /* 层级环 + 星点：真实节点数 = m.count（levels 实时分布） */
      var lvKeys = Object.keys(m.levels || {}).map(Number).sort(function (a, b) { return a - b; });
      var maxD = lvKeys.length ? lvKeys[lvKeys.length - 1] : 1;
      var r0 = 12;
      lvKeys.forEach(function (k) {
        var ringR = maxD > 1 ? r0 + (k - 1) * (Math.max(6, rr - r0 - 14)) / Math.max(1, maxD - 1) : rr * 0.6;
        parts.push('<circle class="' + sl + ' sm-ring' + (k > 1 ? ' rl' : '') + '" cx="' + cx + '" cy="' + cy + '" r="' + ringR.toFixed(1) + '" stroke-opacity="' + (0.30 - k * 0.04) + '"></circle>');
        var cnt = m.levels[k] || 0;
        var seg = Math.max(6, Math.floor(ringR * 0.32));
        var cap = Math.max(6, Math.min(cnt, Math.floor((2 * Math.PI * ringR) / Math.max(4, seg))));
        var degCls = k <= 1 ? '' : (k === 2 ? ' sm-deg2' : ' sm-deg3');
        for (var p = 0; p < cap; p++) {
          var a = (p / cap) * Math.PI * 2 + k * 1.17;
          var rdot = ringR * (k === 1 ? 0.9 : 1) + Math.sin(p * 12.9898 + k * 78.233) * 1.5;
          var px = cx + Math.cos(a) * rdot, py = cy + Math.sin(a) * rdot;
          var dr = k === 1 ? 3.6 : (k === 2 ? 2.7 : 1.9);
          parts.push('<circle class="' + cl + degCls + '" cx="' + px.toFixed(1) + '" cy="' + py.toFixed(1) + '" r="' + dr + '"></circle>');
        }
      });
      /* 簇标签 */
      parts.push('<text class="sm-ovlbl" x="' + cx + '" y="' + (cy + rr + 16) + '">' +
        typeIc(m.type) + ' ' + esc(typeCn(m.type)) + ' · ' + m.count + '</text>');
      parts.push('<text class="sm-ovlbl" x="' + cx + '" y="' + (cy + rr + 32) + '" opacity=".7">' +
        m.fields + ' 字段 · ' + m.levels['1'] + ' 簇根 → ' + (maxD) + ' 层</text>');
      /* 可点击热区（整簇 · 置顶保证点击命中） */
      parts.push('<circle class="sm-cur sm-clk" data-idx="' + i + '" cx="' + cx + '" cy="' + cy + '" r="' + (rr + 14) + '" fill="rgba(0,0,0,0)" title="' +
        esc(typeCn(m.type) + ' · ' + m.count + ' 节点 · ' + m.fields + ' 字段 · 点击分层展开') + '"></circle>');
    });
    svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
    svg.setAttribute('width', W);
    svg.setAttribute('height', H);
    svg.innerHTML = parts.join('');
    svg.querySelectorAll('.sm-clk').forEach(function (c) {
      c.addEventListener('click', function () {
        var i = parseInt(c.getAttribute('data-idx'), 10);
        if (!isNaN(i)) { openTree(i); }
      });
    });
  }

  /* ═══════════ ③ 单树分层展开（SVG 树：码+名可读、节点点击下钻） ═══════════ */
  async function openTree(idx) {
    var m = S.list && S.list.main[idx];
    if (!m) { return; }
    S.type = m.type; S.meta = m; S.idx = idx;
    S.tree = null; S.flat = {}; S.sel = null; S.detail = null;
    S.openMore = {};
    S.target = 2;
    var tb = $('sm-toolbar'); if (tb) { tb.style.display = 'flex'; }
    var crumb = $('sm-crumb');
    if (crumb) {
      crumb.innerHTML = '<span>' + typeIc(m.type) + ' ' + esc(typeCn(m.type)) + '</span>' +
        '<span class="crumb-n">' + m.count + ' 节点 · ' + m.fields + ' 字段 · 实时拉取中…</span>';
    }
    closeDrawer(false);
    showLoading('⏳ 正在实时拉取 <b>' + esc(typeCn(m.type)) + '</b> 树（' + m.count + ' 节点）…');
    try {
      var j = await apiGet(API.tree + encodeURIComponent(m.type));
      S.tree = j.tree || [];
      /* flatten */
      S.flat = {};
      var walk = function (node, parent, d) {
        S.flat[node.code] = { code: node.code, name: node.name, parent: parent, depth: d, node: node };
        (node.children || []).forEach(function (c) { walk(c, node.code, d + 1); });
      };
      (S.tree).forEach(function (r) { walk(r, '', 1); });
      renderTreeMeta();
      renderTree();
    } catch (err) {
      setEmpty('❌ 拉取 ' + esc(typeCn(m.type)) + ' 树失败：' + esc(err && err.message ? err.message : err) + '<br>（星图只读，请确认服务正常后刷新重试）');
    }
  }

  function openSkeletonType(t) {
    var m = null;
    (S.list.skeleton || []).forEach(function (x) { if (x.type === t) { m = x; } });
    if (!m) { return; }
    /* 骨架型以 idx = -1 进入单树视图 */
    S.type = m.type; S.meta = m; S.idx = -1;
    S.tree = null; S.flat = {}; S.sel = null; S.detail = null;
    S.openMore = {};
    S.target = 1;
    var tb = $('sm-toolbar'); if (tb) { tb.style.display = 'flex'; }
    var crumb = $('sm-crumb');
    if (crumb) {
      crumb.innerHTML = '<span>' + SKEL_IC + ' ' + esc(typeCn(m.type)) + '（骨架）</span>' +
        '<span class="crumb-n">' + m.count + ' 节点 · ' + m.fields + ' 字段</span>';
    }
    closeDrawer(false);
    showLoading('⏳ 正在实时拉取骨架型 <b>' + esc(typeCn(m.type)) + '</b>…');
    apiGet(API.tree + encodeURIComponent(m.type)).then(function (j) {
      S.tree = j.tree || [];
      S.flat = {};
      var walk = function (node, parent, d) {
        S.flat[node.code] = { code: node.code, name: node.name, parent: parent, depth: d, node: node };
        (node.children || []).forEach(function (c) { walk(c, node.code, d + 1); });
      };
      (S.tree).forEach(function (r) { walk(r, '', 1); });
      renderTreeMeta();
      renderTree();
    }).catch(function (err) {
      setEmpty('❌ 拉取骨架型失败：' + esc(err && err.message ? err.message : err));
    });
  }

  function renderTreeMeta() {
    var crumb = $('sm-crumb');
    var m = S.meta;
    if (!crumb || !m) { return; }
    var maxD = 1;
    Object.keys(S.flat).forEach(function (c) { var d = S.flat[c].depth; if (d > maxD) { maxD = d; } });
    crumb.innerHTML = '<span>' + typeIc(m.type) + ' ' + esc(typeCn(m.type)) + '</span>' +
      '<span class="crumb-n">' + Object.keys(S.flat).length + ' 节点 · ' + m.fields + ' 字段 · 最深层 L' + maxD + '</span>';
    /* 层级按钮 L1..LmaxD —— 最深一层 L(maxD) 可达（F2：叶子层必须可展开浏览/下钻） */
    var lv = $('lv-btns'); if (!lv) { return; }
    var html = '';
    for (var d = 1; d <= maxD; d++) {
      html += '<button class="lv-pill' + (S.target === d ? ' on' : '') + '" data-d="' + d + '">L' + d + '</button>';
    }
    lv.innerHTML = html;
    lv.querySelectorAll('.lv-pill[data-d]').forEach(function (b) {
      b.addEventListener('click', function () { S.target = parseInt(b.getAttribute('data-d'), 10); renderTree(); });
    });
  }

  function renderTree() {
    var m = S.meta; if (!m) { return; }
    hideLoading();
    var svg = $('sm-svg'); if (!svg) { return; }
    var codes = Object.keys(S.flat);
    if (!codes.length) { setEmpty('该本体类型暂无节点数据（空树）'); return; }
    /* 可见行：深度 < target 的行默认展开子级；节点行 ▸/▾ 可对任意子级行做局部展开/收起（F2） */
    var rows = [];
    var kidsShownOf = {};
    var visit = function (node, d) {
      rows.push({ code: node.code, depth: d, kids: (node.children || []).length });
      if (!(node.children || []).length) { return; }
      var showKids = d < S.target || S.openMore[node.code] === true;
      kidsShownOf[node.code] = showKids;
      if (!showKids) { return; }
      (node.children).forEach(function (c) { visit(c, d + 1); });
    };
    (S.tree || []).forEach(function (r) { visit(r, 1); });
    if (!rows.length) { setEmpty('该树无可见节点'); return; }
    var colW = 260, RH = 34;
    var maxD = 1; rows.forEach(function (r) { if (r.depth > maxD) { maxD = r.depth; } });
    var W = 46 + maxD * colW + 30;
    var H = rows.length * RH + 40;
    var parts = [];
    parts.push('<rect width="' + W + '" height="' + H + '" fill="transparent"></rect>');
    var cl = S.idx >= 0 ? ('c' + S.idx) : 'cs';
    var sl = S.idx >= 0 ? ('s' + S.idx) : 'ss';
    var yOf = {};
    rows.forEach(function (r, i) { yOf[r.code] = 20 + i * RH + 17; });
    /* 连线（先画，压在节点下层） */
    rows.forEach(function (r) {
      var f = S.flat[r.code];
      if (!f) { return; }
      var kids = (f.node.children || []).filter(function (c) { return yOf[c.code] !== undefined; });
      if (!kids.length) { return; }
      var d = r.depth;
      var xP = 30 + (d - 1) * colW + 10;
      var spineX = 30 + d * colW - 10;
      var yP = yOf[r.code];
      var ys = kids.map(function (k) { return yOf[k.code]; });
      var yMax = Math.max.apply(null, ys);
      parts.push('<path class="' + sl + ' sm-line1" d="M ' + xP + ' ' + yP + ' H ' + spineX + ' V ' + yMax + '"></path>');
      kids.forEach(function (k) {
        var yK = yOf[k.code];
        parts.push('<path class="' + sl + ' sm-line1" d="M ' + spineX + ' ' + yK + ' H ' + (30 + d * colW + 2) + '"></path>');
      });
    });
    /* 节点行 */
    rows.forEach(function (r) {
      var f = S.flat[r.code];
      var d = r.depth;
      var y = yOf[r.code];
      var x = 30 + (d - 1) * colW;
      var cx = x + 10;
      var kidsLen = (f.node.children || []).length;
      var id = 'sm-r-' + String(f.code).replace(/[^A-Za-z0-9_\-]/g, '_');
      var codeLen = codeW(f.code);
      var budget = Math.max(4, Math.floor((colW - 40 - codeLen - 40) / 12));
      var name = f.name || '';
      var shown = name.length > budget ? name.slice(0, budget) + '…' : name;
      var selCls = S.sel === f.code ? ' sm-sel' : '';
      var arrow = '';
      if (kidsLen && r.depth >= S.target) {
        var open = S.openMore[f.code] === true;
        var ax = x + colW - 26;
        arrow = '<text class="sm-arrow" data-code="' + esc(f.code) + '" x="' + ax + '" y="' + (y + 4) + '" font-size="10.5">' +
          (open ? '▾' : '▸') + '</text>';
      }
      parts.push('<g class="sm-erow' + selCls + '" id="' + id + '" data-code="' + esc(f.code) + '" data-depth="' + d + '" transform="translate(0,0)">' +
        '<rect class="sm-rowbg" x="' + x + '" y="' + (y - 15) + '" width="' + (colW - 18) + '" height="30" rx="15"></rect>' +
        '<circle class="' + cl + (d === 1 ? ' sm-ovroot' : d === 2 ? ' sm-deg' : d === 3 ? ' sm-deg2' : ' sm-deg3') + '" cx="' + cx + '" cy="' + y + '" r="' + (d === 1 ? 9 : 7.5) + '"></circle>' +
        '<text class="sm-tx sm-rowcd" x="' + (cx + 16) + '" y="' + (y + 4) + '" font-size="10.5">' + esc(f.code) + '</text>' +
        '<text class="sm-tn" x="' + (cx + 16 + codeLen + 6) + '" y="' + (y + 4) + '" font-size="11.5">' + esc(shown) + '</text>' +
        arrow +
        '<title>' + esc(f.code + ' · ' + (f.name || '') + ' · 点击下钻字段/挂载/血缘') + '</title></g>');
    });
    svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
    svg.setAttribute('width', W);
    svg.setAttribute('height', H);
    svg.innerHTML = parts.join('');
    svg.querySelectorAll('.sm-erow').forEach(function (g) {
      g.addEventListener('click', function () { onNode(g.getAttribute('data-code')); });
    });
    /* ▸/▾ 局部展开（F2：最深叶层可达，父行可逐步展开到叶子） */
    svg.querySelectorAll('.sm-arrow').forEach(function (t) {
      t.addEventListener('click', function (ev) {
        ev.stopPropagation();
        var code = t.getAttribute('data-code');
        if (S.openMore[code] === true) { delete S.openMore[code]; } else { S.openMore[code] = true; }
        renderTree();
      });
    });
  }

  /* ═══════════ ④ 节点三链路下钻（字段/挂载/血缘，GET 只读） ═══════════ */
  async function onNode(code) {
    if (S.sel === code && S.detail && $('sm-drawer').style.display !== 'none') {
      /* 已选中且抽屉开着 → 直接刷新该节点（等价重选） */
    }
    S.sel = code;
    paintSel();
    var drawer = $('sm-drawer'); if (drawer) { drawer.style.display = 'flex'; }
    var nd = $('dr-node');
    if (nd) { nd.innerHTML = '<div class="dr-title" style="color:var(--sub)">⏳ 正在拉取节点 <b>' + esc(code) + '</b> 三链路数据…</div>'; }
    try {
      var j = await apiGet(API.node + encodeURIComponent(code));
      S.detail = j;
      renderDrHead(j);
      setCounts(j);
      /* F1：节点数据就绪后同步页签可见态（sec-* .on 与 switchTab 同路径），首开抽屉即见内容 */
      switchTab(S.tab);
    } catch (err) {
      if (nd) {
        nd.innerHTML = '<div class="dr-title" style="color:var(--sm-danger)">❌ 节点下钻失败：' + esc(err && err.message ? err.message : err) + '</div>';
      }
    }
  }

  function paintSel() {
    var svg = $('sm-svg'); if (!svg) { return; }
    svg.querySelectorAll('.sm-erow').forEach(function (g) {
      g.classList.toggle('sm-sel', g.getAttribute('data-code') === S.sel);
    });
  }

  function renderDrHead(j) {
    var nd = $('dr-node'); if (!nd) { return; }
    var n = j.node;
    var chips = '<span class="dr-chip on">' + esc(n.code) + '</span>' +
      '<span class="dr-chip">本体 ' + esc(typeCn(n.ont_type)) + '</span>' +
      (n.type ? '<span class="dr-chip">' + esc(n.type) + '</span>' : '') +
      '<span class="dr-chip">' + esc(n.status || 'active') + '</span>';
    var path = (n.path && n.path.length ? n.path.join(' › ') : esc(n.code));
    nd.innerHTML = '<div class="dr-title">' + typeIc(n.ont_type) + ' ' + esc(n.name) + '</div>' +
      '<div class="dr-meta">' + chips + '</div>' +
      '<div class="dr-path">🧭 ' + esc(path) + '</div>' +
      (n.desc ? '<div class="dr-desc">' + esc(n.desc) + '</div>' : '');
  }

  function setCounts(j) {
    var set = function (id, v) { var el = $(id); if (el) { el.textContent = v; } };
    set('c-fields', (j.fields || []).length);
    var mt = j.mounts || {};
    set('c-mounts', (mt.instances || []).length + (mt.refs || []).length + (mt.forms || []).length + (mt.fieldRefs || []).length);
    var lg = j.lineage || {};
    set('c-lineage', (lg.records || []).length + (lg.logs || []).length);
  }

  function switchTab(t) {
    S.tab = t;
    var tabs = document.querySelectorAll('.sm-dr-tab');
    tabs.forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-tab') === t); });
    ['fields', 'mounts', 'lineage'].forEach(function (k) {
      var sec = $('sec-' + k); if (sec) { sec.classList.toggle('on', k === t); }
    });
    if (S.detail) { renderTab(t); }
  }

  function renderTab(t) {
    if (!S.detail) { return; }
    if (t === 'fields') { renderFields(); }
    if (t === 'mounts') { renderMounts(); }
    if (t === 'lineage') { renderLineage(); }
  }

  function renderFields() {
    var sec = $('sec-fields'); if (!sec) { return; }
    var j = S.detail;
    var fs = j.fields || [];
    var total = j.fieldTotal || 0;
    var html = '<div class="sec-h">🧾 字段定义 <span class="sec-n">' + fs.length + ' 项（disabled=0 与引用口径一致）· 全量含停用 ' + total + '</span></div>';
    if (!fs.length) {
      html += '<div class="sm-empty-txt">该节点暂无字段定义——<span class="em">真实数据空态</span>（GEO 产地区域树等未建模字段，属真实状态，不伪造）。<br>可到「分类本体引擎」为该分类补字段后刷新呈现。</div>';
      sec.innerHTML = html; return;
    }
    html += '<table class="sm-table"><colgroup><col style="width:24%"><col style="width:30%"><col style="width:13%"><col style="width:11%"><col style="width:8%"><col style="width:14%"></colgroup>' +
      '<tr><th>字段码</th><th>字段名</th><th>类型</th><th>组</th><th>必填</th><th>枚举/说明</th></tr>';
    fs.forEach(function (f) {
      var en = '';
      if (f.enum && f.enum.length) {
        en = f.enum.slice(0, 4).map(function (v) { return '<span class="type-chip">' + esc(v) + '</span>'; }).join('');
        if (f.enum.length > 4) { en += '<span class="type-chip">+' + (f.enum.length - 4) + '</span>'; }
      } else if (f.desc) { en = '<span style="color:var(--sub)">' + esc(f.desc.length > 40 ? f.desc.slice(0, 40) + '…' : f.desc) + '</span>'; }
      else { en = '<span style="color:var(--warm-gray)">—</span>'; }
      html += '<tr><td><span class="td-code">' + esc(f.code) + '</span></td><td>' + esc(f.name) +
        (f.fk ? '<div style="color:var(--warm-gray);font-size:9.5px">→ ' + esc(f.fk) + '</div>' : '') +
        '</td><td><span class="type-chip">' + esc(f.type || 'text') + '</span></td>' +
        '<td class="f-group">' + esc(f.group || '—') + '</td>' +
        '<td>' + (f.required ? '<span class="req">●必填</span>' : '<span style="color:var(--warm-gray)">—</span>') + '</td>' +
        '<td>' + en + '</td></tr>';
    });
    html += '</table>';
    sec.innerHTML = html;
  }

  function renderMounts() {
    var sec = $('sec-mounts'); if (!sec) { return; }
    var j = S.detail; var mt = j.mounts || {};
    var inst = mt.instances || [], refs = mt.refs || [], forms = mt.forms || [], frefs = mt.fieldRefs || [];
    var n = j.node;
    var html = '<div class="sec-h">📌 挂载（实例 + 域引用 + 业务表单 + 字段互引）</div>';
    html += '<div class="sec-h" style="margin-top:2px">🗄 实例挂载 <span class="sec-n">' + inst.length + '</span></div>';
    if (!inst.length) { html += '<div class="sm-empty-txt">暂无该节点下的业务实例（cat_instance 稀疏为真实状态）。</div>'; }
    else {
      inst.forEach(function (it) {
        html += '<div class="mount-item"><b>' + esc(it.inst_code) + '</b> ' + esc(it.inst_name || '') +
          '<div class="mi-sub">' + esc(it.inst_path || '') + '</div></div>';
      });
    }
    html += '<div class="sec-h">🔗 域引用挂载 <span class="sec-n">' + refs.length + '</span></div>';
    if (!refs.length) { html += '<div class="sm-empty-txt">暂无其它引擎域引用该分类（category_ref_map 命中为空）。</div>'; }
    else {
      refs.forEach(function (r) {
        html += '<div class="mount-item"><b>' + esc(r.domain_type) + '</b><div class="mi-sub">' + esc(r.label || '') + '</div></div>';
      });
    }
    html += '<div class="sec-h">🧾 业务表单挂载 <span class="sec-n">' + forms.length + '</span></div>';
    if (!forms.length) { html += '<div class="sm-empty-txt">暂无启用中的业务表单绑定本分类。</div>'; }
    else {
      forms.forEach(function (f) {
        html += '<div class="mount-item"><b>' + esc(f.name) + '</b> <span class="td-code">' + esc(f.code) + '</span><div class="mi-sub">' + esc(typeCn(f.ont_type)) + '</div></div>';
      });
    }
    html += '<div class="sec-h">🧩 其它分类字段互引本节点 <span class="sec-n">' + frefs.length + '</span></div>';
    if (!frefs.length) { html += '<div class="sm-empty-txt">暂无其它分类字段 fk_ref 指向 ' + esc(n.code) + '。</div>'; }
    else {
      frefs.forEach(function (f) {
        html += '<div class="mount-item"><b>' + esc(f.field_name) + '</b> <span class="td-code">' + esc(f.field_code) + '</span><div class="mi-sub">' + esc(f.category_code + (f.field_group ? ' · ' + f.field_group : '')) + '</div></div>';
      });
    }
    sec.innerHTML = html;
  }

  function renderLineage() {
    var sec = $('sec-lineage'); if (!sec) { return; }
    var j = S.detail; var lg = j.lineage || {};
    var recs = lg.records || [], logs = lg.logs || [];
    var n = j.node;
    var html = '<div class="sec-h">🧬 三链路 · 血缘</div>';
    html += '<div class="sec-h" style="margin-top:2px">↔ 数据血缘（data_lineage）<span class="sec-n">' + recs.length + '</span></div>';
    if (!recs.length) {
      html += '<div class="sm-empty-txt">节点 <b>' + esc(n.code) + ' · ' + esc(n.name) + '</b> 暂无直接关联的数据血缘记录。<br>' +
        '<span class="em">真实数据说明</span>：全局血缘稀疏（现库以业务对象间血缘为主，如配方发布→工艺），随业务积累将自动出现在本页——星图不虚构边。</div>';
    } else {
      recs.forEach(function (r) {
        html += '<div class="lg-item"><span class="td-code">' + esc(r.from_type) + '#' + esc(r.from_id) + '</span> ' + esc(r.from_name || '') +
          ' <span class="lg-arrow">→</span> <span class="lg-arrow">' + esc(r.relation || '') + '</span> → ' +
          '<span class="td-code">' + esc(r.to_type) + '#' + esc(r.to_id) + '</span> ' + esc(r.to_name || '') +
          '<div class="mi-sub"><span class="lg-op">' + esc(r.engine || '') + ' · 操作人 ' + esc(r.operator || '') + ' · ' + esc(r.created_at || '') + '</span></div></div>';
      });
    }
    html += '<div class="sec-h">📜 变更审计（cat_logs · obj_key=' + esc(n.code) + '）<span class="sec-n">' + logs.length + '</span></div>';
    if (!logs.length) {
      html += '<div class="sm-empty-txt">该节点暂无变更审计记录（多数节点未被改写过，属真实状态）。</div>';
    } else {
      logs.forEach(function (l) {
        html += '<div class="lg-item"><b>' + esc(l.action || '') + '</b> <span class="td-code">' + esc(l.obj_key || '') + '</span>' +
          (l.detail ? '<div class="mi-sub">' + esc(l.detail) + '</div>' : '') +
          '<div class="mi-sub"><span class="lg-op">' + esc(l.username || '') + ' · ' + esc(l.created_at || '') + '</span></div></div>';
      });
    }
    sec.innerHTML = html;
  }

  function closeDrawer(resetSel) {
    var drawer = $('sm-drawer');
    if (drawer) { drawer.style.display = 'none'; }
    if (resetSel !== false) { S.sel = null; S.detail = null; paintSel(); }
  }

  /* ═══════════ 启动 ═══════════ */
  function bind() {
    var rBtn = $('btn-refresh');
    if (rBtn) { rBtn.addEventListener('click', boot); }
    var back = $('btn-back');
    if (back) { back.addEventListener('click', function () { goOverview(); }); }
    var skHead = $('sm-skel-head');
    if (skHead) { skHead.addEventListener('click', function () { toggleSkel(); }); }
    var skArr = $('skel-arr');
    if (skArr) { skArr.addEventListener('click', function (ev) { ev.stopPropagation(); toggleSkel(); }); }
    var dClose = $('dr-close');
    if (dClose) { dClose.addEventListener('click', function () { closeDrawer(true); }); }
    document.querySelectorAll('.sm-dr-tab').forEach(function (b) {
      b.addEventListener('click', function () { switchTab(b.getAttribute('data-tab')); });
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') { closeDrawer(true); }
    });
  }

  function goOverview() {
    S.mode = 'ov';
    closeDrawer(true);
    renderOverview();
  }

  async function boot() {
    var svg = $('sm-svg'); if (!svg) { return; }
    closeDrawer(true);
    if (S.mode !== 'ov' || !S.list) {
      /* 首次/刷新：回到总览态 */
      S.mode = 'ov';
    }
    showLoading('⏳ 正在连接本体宇宙 · 实时拉取统计与树清单…');
    try {
      var j = await apiGet(API.list);
      S.list = j;
      renderStats();
      renderLegend();
      renderSkel();
      renderOverview();
    } catch (err) {
      setEmpty('❌ 无法连接策元本体数据（' + esc(err && err.message ? err.message : err) + '）——星图只读消费，请确认服务与登录态后重试。');
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { bind(); boot(); });
  } else {
    bind(); boot();
  }
})();
