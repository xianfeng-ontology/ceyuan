/* chart-render.js —— 图表渲染器注册表（S2 · 掘其用 2026-09-16 独立设计）
 * 契约：register(type, {label, group, minW, minH, accept:{dim,measure}, render(ctx)})
 * 四条硬约束（见《S2渲染器与S3交互-独立设计定稿》）：
 *   ① 样式零内联：本文件不写任何颜色/字号字面量，只出【类名 + 几何属性 + <title>】
 *   ② 可访问：根 svg 带 role="img" + aria-label；每个数据元素带 <title>（悬浮明细）
 *   ③ 三态统一：loading / empty（给指引）/ error（持久 + 原因）
 *   ④ 自适应：按容器宽度重算（ResizeObserver → rAF 节流），不写死宽高
 * 新增类型 = 注册一个渲染器（平台底座能力 · B.10.8；用户端零后端改动）
 */
(function (global) {
  'use strict';

  var NS = 'http://www.w3.org/2000/svg';
  var REG = {};          // type -> def
  var ORDER = [];        // 注册顺序（供设计器下拉）
  var PALETTE = ['cr-s1', 'cr-s2', 'cr-s3', 'cr-s4', 'cr-s5', 'cr-s6'];

  /* ───────── 基础工具 ───────── */
  function el(name, attrs, cls) {
    var n = document.createElementNS(NS, name);
    if (attrs) { for (var k in attrs) { if (attrs[k] !== null && attrs[k] !== undefined) { n.setAttribute(k, attrs[k]); } } }
    if (cls) { n.setAttribute('class', cls); }
    return n;
  }
  function text(x, y, s, cls, anchor) {
    var t = el('text', { x: x, y: y, 'text-anchor': anchor || 'middle' }, cls || 'cr-tick');
    t.appendChild(document.createTextNode(String(s)));
    return t;
  }
  function tip(node, s) { var t = el('title'); t.appendChild(document.createTextNode(String(s))); node.appendChild(t); return node; }
  function esc(s) { return String(s === null || s === undefined ? '' : s); }
  function clip(s, n) { s = esc(s); return s.length > n ? s.slice(0, n - 1) + '…' : s; }
  function num(v) { var n = parseFloat(v); return isFinite(n) ? n : 0; }
  function fmt(v) {
    var n = num(v);
    if (Math.abs(n) >= 1e8) { return (n / 1e8).toFixed(1) + '亿'; }
    if (Math.abs(n) >= 1e4) { return (n / 1e4).toFixed(1) + '万'; }
    if (Math.abs(n) >= 100) { return String(Math.round(n)); }
    return (Math.round(n * 100) / 100) + '';
  }
  function niceMax(v) {
    if (v <= 0) { return 1; }
    var p = Math.pow(10, Math.floor(Math.log(v) / Math.LN10));
    var m = v / p;
    var step = m <= 1 ? 1 : m <= 2 ? 2 : m <= 2.5 ? 2.5 : m <= 5 ? 5 : 10;
    return step * p;
  }

  /* 聚合（渲染层只做"按已选聚合方式再聚合"，业务聚合在数据集层） */
  function aggregate(rows, e) {
    var dim = e.dim, measure = e.measure, agg = (e.agg || 'sum').toLowerCase();
    if (!measure) { return []; }
    var map = {}, order = [];
    rows.forEach(function (r) {
      var k = esc(r[dim]);
      if (!(k in map)) { map[k] = { dim: k, sum: 0, n: 0, min: null, max: null, vals: [] }; order.push(k); }
      var v = num(r[measure]);
      map[k].sum += v; map[k].n += 1; map[k].vals.push(v);
      map[k].min = (map[k].min === null) ? v : Math.min(map[k].min, v);
      map[k].max = (map[k].max === null) ? v : Math.max(map[k].max, v);
    });
    var out = order.map(function (k) {
      var m = map[k], v;
      if (agg === 'avg') { v = m.n ? m.sum / m.n : 0; }
      else if (agg === 'count') { v = m.n; }
      else if (agg === 'min') { v = m.min || 0; }
      else if (agg === 'max') { v = m.max || 0; }
      else { v = m.sum; }
      return { dim: k, v: v };
    });
    if (e.sort === 'desc') { out.sort(function (a, b) { return b.v - a.v; }); }
    else if (e.sort === 'asc') { out.sort(function (a, b) { return a.v - b.v; }); }
    var top = parseInt(e.topn, 10);
    if (top > 0 && out.length > top) { out = out.slice(0, top); }
    return out;
  }

  /* 坐标系（含左轴标签宽度自适应） */
  function frame(w, h, series, opt) {
    opt = opt || {};
    var padL = opt.padL || 46, padR = opt.padR || 12, padT = opt.padT || 12, padB = opt.padB || 26;
    var maxV = 0, minV = 0;
    series.forEach(function (s) { s.forEach(function (p) { maxV = Math.max(maxV, p.v); minV = Math.min(minV, p.v); }); });
    var top = niceMax(maxV || 1);
    var bottom = minV < 0 ? -niceMax(Math.abs(minV)) : 0;
    var span = (top - bottom) || 1;
    return {
      padL: padL, padR: padR, padT: padT, padB: padB,
      iw: Math.max(20, w - padL - padR), ih: Math.max(20, h - padT - padB),
      top: top, bottom: bottom, span: span,
      y: function (v) { return padT + (top - v) / span * (h - padT - padB); },
      x: function (i, n) { return padL + (n <= 1 ? (w - padL - padR) / 2 : i * (w - padL - padR) / (n - 1)); }
    };
  }
  function axes(g, f, w, h, ticks) {
    ticks = ticks || 4;
    for (var i = 0; i <= ticks; i++) {
      var v = f.bottom + (f.span * i / ticks);
      var y = f.y(v);
      g.appendChild(el('line', { x1: f.padL, y1: y, x2: w - f.padR, y2: y }, 'cr-grid'));
      g.appendChild(text(f.padL - 6, y + 3.5, fmt(v), 'cr-tick', 'end'));
    }
    g.appendChild(el('line', { x1: f.padL, y1: h - f.padB, x2: w - f.padR, y2: h - f.padB }, 'cr-axis'));
  }
  function xLabels(g, f, w, h, list, max) {
    var n = list.length, step = Math.max(1, Math.ceil(n / (max || 7)));
    list.forEach(function (d, i) {
      if (i % step !== 0 && i !== n - 1) { return; }
      g.appendChild(text(f.x(i, n), h - f.padB + 14, clip(d.dim, 8), 'cr-tick'));
    });
  }

  /* ───────── 契约层：三态 + 尺寸 + 兜底 ───────── */
  function shell(container, kindCls) {
    container.innerHTML = '';
    var box = document.createElement('div');
    box.className = 'cr-chart' + (kindCls ? ' ' + kindCls : '');
    container.appendChild(box);
    return box;
  }
  function stateNode(container, cls, msg, hint) {
    var box = document.createElement('div');
    box.className = cls;
    var t = document.createElement('span');
    t.appendChild(document.createTextNode(msg));
    box.appendChild(t);
    if (hint) { var h = document.createElement('span'); h.className = 'cr-hint'; h.appendChild(document.createTextNode(hint)); box.appendChild(h); }
    container.innerHTML = '';
    container.appendChild(box);
    return box;
  }
  function draw(container, type, spec, data, opts) {
    opts = opts || {};
    container.innerHTML = '';
    if (opts.state === 'loading') { return stateNode(container, 'cr-loading', '⏳ 正在加载…'); }
    if (opts.error) { return stateNode(container, 'cr-error', '❌ ' + opts.error + ' · 可重试'); }
    var def = REG[type] || REG.line;
    var rows = (data && data.rows) ? data.rows : [];
    if (!rows.length) { return stateNode(container, 'cr-empty', '暂无数据', '可调整筛选条件，或先在数据集层补齐数据'); }
    var e = spec && spec.encode ? spec.encode : {};
    var box = shell(container, type === 'kpi' ? 'cr-chart--kpi' : '');
    var w = Math.max(def.minW, box.clientWidth || container.clientWidth || 320);
    var h = def.minH;
    var svg = el('svg', { viewBox: '0 0 ' + w + ' ' + h, width: w, height: h, role: 'img' });
    svg.setAttribute('aria-label', (spec && spec.title ? spec.title + '：' : '') + (def.label || type) + '，共 ' + rows.length + ' 行数据');
    box.appendChild(svg);
    try {
      def.render({ svg: svg, w: w, h: h, spec: spec || {}, e: e, rows: rows, aggregate: aggregate, frame: frame, axes: axes, xLabels: xLabels, el: el, text: text, tip: tip, num: num, fmt: fmt, clip: clip, esc: esc, PALETTE: PALETTE, niceMax: niceMax });
    } catch (err) {
      return stateNode(container, 'cr-error', '❌ 渲染失败：' + (err && err.message ? err.message : err) + ' · 可重试');
    }
    return box;
  }

  /* ───────── 九个渲染器 ───────── */
  function cartesian(mode) {
    return function (c) {
      var e = c.e, has2 = !!e.measure2 && c.rows.some(function (r) { return r[e.measure2] !== undefined; });
      var s1 = c.aggregate(c.rows, e);
      var s2 = has2 ? c.aggregate(c.rows, { dim: e.dim, measure: e.measure2, agg: e.agg, sort: e.sort, topn: e.topn }) : [];
      var f = c.frame(c.w, c.h, has2 ? [s1, s2] : [s1]);
      c.axes(c.svg, f, c.w, c.h);
      c.xLabels(c.svg, f, c.w, c.h, s1, mode === 'hbar' ? 99 : 7);
      var n = s1.length;
      s1.forEach(function (d, i) {
        if (i > 0) {
          var x0 = f.x(i - 1, n), y0 = f.y(s1[i - 1].v), x1 = f.x(i, n), y1 = f.y(d.v);
          if (mode === 'line' || mode === 'area') {
            var ln = c.el('line', { x1: x0, y1: y0, x2: x1, y2: y1 }, 'cr-line cr-el');
            c.tip(ln, d.dim + '：' + c.fmt(d.v)); c.svg.appendChild(ln);
          }
        }
        if (mode === 'line' || mode === 'area') {
          var dot = c.el('circle', { cx: f.x(i, n), cy: f.y(d.v), r: 3 }, 'cr-dot cr-el');
          c.tip(dot, d.dim + '：' + c.fmt(d.v)); c.svg.appendChild(dot);
        }
      });
      if (mode === 'bar') {
        var bw = Math.max(6, Math.min(46, (c.w - f.padL - f.padR) / Math.max(1, n) * 0.6));
        s1.forEach(function (d, i) {
          var y = f.y(Math.max(0, d.v)), hh = Math.max(1, Math.abs(f.y(d.v) - f.y(0)));
          var b = c.el('rect', { x: f.x(i, n) - bw / 2, y: y, width: bw, height: hh, rx: 2 }, 'cr-bar ' + (d.v < 0 ? 'cr-bar--neg' : '') + ' cr-el');
          c.tip(b, d.dim + '：' + c.fmt(d.v)); c.svg.appendChild(b);
        });
      }
      if (mode === 'hbar') {
        var rh = Math.min(24, (c.h - f.padT - f.padB) / Math.max(1, n) * 0.7);
        var maxV = Math.max.apply(null, s1.map(function (x) { return x.v; }).concat([1]));
        var barL = 82;
        s1.forEach(function (d, i) {
          var y = f.padT + i * ((c.h - f.padT - f.padB) / Math.max(1, n)) + 3;
          var bw2 = Math.max(2, (c.w - barL - f.padR) * (d.v / maxV));
          var r = c.el('rect', { x: barL, y: y, width: bw2, height: rh, rx: 2 }, 'cr-bar cr-el');
          c.tip(r, d.dim + '：' + c.fmt(d.v)); c.svg.appendChild(r);
          c.svg.appendChild(c.text(barL - 6, y + rh / 2 + 3.5, c.clip(d.dim, 9), 'cr-tick', 'end'));
          c.svg.appendChild(c.text(barL + bw2 + 4, y + rh / 2 + 3.5, c.fmt(d.v), 'cr-tick--strong', 'start'));
        });
      }
      if (mode === 'scatter') {
        var m2 = has2 ? s2 : s1;
        var mx = Math.max.apply(null, s1.map(function (x) { return x.v; }).concat([1]));
        var my = Math.max.apply(null, m2.map(function (x) { return x.v; }).concat([1]));
        s1.forEach(function (d, i) {
          var yv = m2[i] ? m2[i].v : 0;
          var cx2 = f.padL + (d.v / mx) * (c.w - f.padL - f.padR);
          var cy2 = c.h - f.padB - (yv / my) * (c.h - f.padT - f.padB);
          var dot = c.el('circle', { cx: cx2, cy: cy2, r: 4 }, 'cr-dot--2 cr-el');
          c.tip(dot, d.dim + '：' + c.fmt(d.v) + ' / ' + c.fmt(yv)); c.svg.appendChild(dot);
        });
        c.svg.appendChild(c.text(c.w - f.padR, c.h - 4, c.clip(e.measure, 12), 'cr-tick', 'end'));
        c.svg.appendChild(c.text(4, f.padT + 4, c.clip(e.measure2 || e.measure, 12), 'cr-tick', 'start'));
      }
    };
  }

  function pieLike(hole) {
    return function (c) {
      var e = c.e, data = c.aggregate(c.rows, e);
      if (data.length > 6) {
        var head = data.slice(0, 5), rest = data.slice(5).reduce(function (a, b) { return a + b.v; }, 0);
        head.push({ dim: '其他', v: rest }); data = head;
      }
      var total = data.reduce(function (a, b) { return a + b.v; }, 0) || 1;
      var cx = c.w / 2, cy = c.h / 2, r = Math.min(c.w, c.h) / 2 - 12, inner = hole ? r * 0.55 : 0;
      var a0 = -Math.PI / 2;
      data.forEach(function (d, i) {
        var a1 = a0 + (d.v / total) * Math.PI * 2;
        var large = (a1 - a0) > Math.PI ? 1 : 0;
        var p = [
          'M', cx + r * Math.cos(a0), cy + r * Math.sin(a0),
          'A', r, r, 0, large, 1, cx + r * Math.cos(a1), cy + r * Math.sin(a1),
          'L', cx + inner * Math.cos(a1), cy + inner * Math.sin(a1),
          'A', inner, inner, 0, large, 0, cx + inner * Math.cos(a0), cy + inner * Math.sin(a0), 'Z'
        ].join(' ');
        var seg = c.el('path', { d: p }, PALETTE[i % PALETTE.length] + ' cr-el');
        c.tip(seg, d.dim + '：' + c.fmt(d.v) + '（' + Math.round(d.v / total * 100) + '%）');
        c.svg.appendChild(seg);
        var mid = (a0 + a1) / 2;
        if ((d.v / total) > 0.08) {
          c.svg.appendChild(c.text(cx + (r * 0.72) * Math.cos(mid), cy + (r * 0.72) * Math.sin(mid) + 3.5, Math.round(d.v / total * 100) + '%', 'cr-slice-label'));
        }
        a0 = a1;
      });
      if (hole) {
        c.svg.appendChild(c.text(cx, cy + 3, c.fmt(total), 'cr-kpi-val'));
        c.svg.appendChild(c.text(cx, cy + 18, '合计', 'cr-kpi-unit'));
      }
    };
  }

  function radar() {
    return function (c) {
      var e = c.e, data = c.aggregate(c.rows, e);
      var n = data.length, cx = c.w / 2, cy = c.h / 2 + 2, r = Math.min(c.w, c.h) / 2 - 20;
      if (n < 3) { throw new Error('雷达图至少需要 3 个维度'); }
      var maxV = c.niceMax(Math.max.apply(null, data.map(function (d) { return d.v; }).concat([1])));
      for (var ring = 1; ring <= 4; ring++) {
        var rr = r * ring / 4, pts = [];
        for (var i = 0; i < n; i++) { var a = -Math.PI / 2 + i * 2 * Math.PI / n; pts.push((cx + rr * Math.cos(a)) + ',' + (cy + rr * Math.sin(a))); }
        c.svg.appendChild(c.el('polygon', { points: pts.join(' ') }, ring === 4 ? 'cr-radar-grid' : 'cr-radar-web'));
      }
      var poly = [];
      data.forEach(function (d, i) {
        var a = -Math.PI / 2 + i * 2 * Math.PI / n, rr = r * (d.v / maxV);
        poly.push((cx + rr * Math.cos(a)) + ',' + (cy + rr * Math.sin(a)));
        c.svg.appendChild(c.text(cx + (r + 14) * Math.cos(a), cy + (r + 14) * Math.sin(a) + 3.5, c.clip(d.dim, 6), 'cr-tick'));
      });
      var area = c.el('polygon', { points: poly.join(' ') }, 'cr-radar-area cr-el');
      c.tip(area, data.map(function (d) { return d.dim + '：' + c.fmt(d.v); }).join('｜'));
      c.svg.appendChild(area);
      data.forEach(function (d, i) {
        var a = -Math.PI / 2 + i * 2 * Math.PI / n, rr = r * (d.v / maxV);
        var dot = c.el('circle', { cx: cx + rr * Math.cos(a), cy: cy + rr * Math.sin(a), r: 3 }, 'cr-radar-dot cr-el');
        c.tip(dot, d.dim + '：' + c.fmt(d.v)); c.svg.appendChild(dot);
      });
    };
  }

  function kpi() {
    return function (c) {
      var e = c.e, data = c.aggregate(c.rows, e);
      var main = data.length ? data[0].v : 0;
      var unit = (c.spec && c.spec.unit) ? c.spec.unit : '';
      var vt = c.text(12, c.h / 2 - 2, c.fmt(main), 'cr-kpi-val', 'start');
      c.tip(vt, (c.spec && c.spec.title ? c.spec.title + '：' : '') + c.fmt(main) + unit);
      c.svg.appendChild(vt);
      c.svg.appendChild(c.text(12 + String(c.fmt(main)).length * 15 + 4, c.h / 2 - 2, unit, 'cr-kpi-unit', 'start'));
      var note = (c.spec && c.spec.note) ? c.spec.note : '';
      if (note) { c.svg.appendChild(c.text(12, c.h / 2 + 16, note, 'cr-kpi-note', 'start')); }
      if (data.length > 1) {
        var vals = data.slice(0, 12).map(function (d) { return d.v; });
        var mx = Math.max.apply(null, vals.concat([1])), mn = Math.min.apply(null, vals);
        var sp = [], sx0 = c.w - 12 - 90, sy = c.h / 2 + 2, sw = 90, sh = 22;
        vals.forEach(function (v, i) {
          var px = sx0 + (vals.length <= 1 ? sw / 2 : i * sw / (vals.length - 1));
          var py = sy + sh / 2 - ((v - mn) / ((mx - mn) || 1)) * sh;
          sp.push((i === 0 ? 'M' : 'L') + px + ' ' + py);
        });
        c.svg.appendChild(c.el('path', { d: sp.join(' '), fill: 'none' }, 'cr-kpi-spark'));
      }
    };
  }

  /* 注册九型 */
  function register(type, def) { if (!REG[type]) { ORDER.push(type); } REG[type] = def; }
  register('line', { label: '折线图', group: '趋势', minW: 240, minH: 160, accept: { dim: [1, 1], measure: [1, 2] }, render: cartesian('line') });
  register('area', { label: '面积图', group: '趋势', minW: 240, minH: 160, accept: { dim: [1, 1], measure: [1, 1] }, render: cartesian('area') });
  register('bar', { label: '柱状图', group: '对比', minW: 240, minH: 160, accept: { dim: [1, 1], measure: [1, 2] }, render: cartesian('bar') });
  register('hbar', { label: '条形图', group: '对比', minW: 240, minH: 160, accept: { dim: [1, 1], measure: [1, 1] }, render: cartesian('hbar') });
  register('pie', { label: '饼图', group: '构成', minW: 220, minH: 160, accept: { dim: [1, 1], measure: [1, 1] }, render: pieLike(false) });
  register('donut', { label: '环形图', group: '构成', minW: 220, minH: 160, accept: { dim: [1, 1], measure: [1, 1] }, render: pieLike(true) });
  register('radar', { label: '雷达图', group: '分布', minW: 220, minH: 200, accept: { dim: [3, 12], measure: [1, 1] }, render: radar() });
  register('scatter', { label: '散点图', group: '分布', minW: 240, minH: 160, accept: { dim: [1, 1], measure: [2, 2] }, render: cartesian('scatter') });
  register('kpi', { label: '指标卡', group: '汇总', minW: 200, minH: 96, accept: { dim: [0, 1], measure: [1, 1] }, render: kpi() });

  /* ───────── 外部 API ───────── */
  var ChartRender = {
    version: '2026.09.16',
    register: register,
    types: function () { return ORDER.map(function (t) { return { type: t, label: REG[t].label, group: REG[t].group, minW: REG[t].minW, minH: REG[t].minH, accept: REG[t].accept }; }); },
    /* 渲染入口：容器 + {spec, data, state, error} */
    render: function (container, spec, data, opts) {
      if (!container) { return null; }
      var box = draw(container, (spec && spec.type) || 'line', spec, data, opts);
      /* 自适应：ResizeObserver → rAF 节流（只重算，不重建 DPR 相关设置） */
      if (opts && opts.responsive === false) { return box; }
      if (window.ResizeObserver) {
        if (container.__crRO) { container.__crRO.disconnect(); }
        var last = container.clientWidth;
        container.__crRO = new ResizeObserver(function () {
          if (Math.abs(container.clientWidth - last) < 16) { return; }
          last = container.clientWidth;
          window.requestAnimationFrame(function () { draw(container, (spec && spec.type) || 'line', spec, data, {}); });
        });
        container.__crRO.observe(container);
      }
      return box;
    },
    /* 便捷：图卡（标题 + 副标题 + 画布），供设计器与使用态复用 */
    card: function (host, spec, data, opts) {
      if (!host) { return null; }
      host.innerHTML = '';
      var card = document.createElement('div'); card.className = 'cr-card';
      var hd = document.createElement('div'); hd.className = 'cr-hd';
      var t = document.createElement('span'); t.className = 'cr-title'; t.appendChild(document.createTextNode(spec && spec.title ? spec.title : '未命名图表'));
      var s = document.createElement('span'); s.className = 'cr-sub'; s.appendChild(document.createTextNode((opts && opts.subtitle) || ''));
      hd.appendChild(t); hd.appendChild(s); card.appendChild(hd);
      var body = document.createElement('div'); card.appendChild(body); host.appendChild(card);
      ChartRender.render(body, spec, data, opts);
      return card;
    }
  };
  global.ChartRender = ChartRender;
})(window);
