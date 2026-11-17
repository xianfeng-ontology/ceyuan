/* ═══ app-modal.js — AppModal 标准编辑弹窗（共享打开器 · 策元母本）
   ═══════════════════════════════════════════════════════════════════════════
   【由来 · B.5 不重复造轮子 / B.10.7 先查 PMBrain —— 本文件是【回收+补完】，非新造】
     · 壳样式 `assets/app-modal.css`（8,136 B · 五档 d1280/d800/d600/d400/d300 + f4grid）
       **早已建成**，与终极标准 v2 L117/L511/L523 一致 —— 本文件不碰它。
     · `assets/js/app-modal.js` **曾被真正写出来**（2026-08-28 16:05:29 · 2,363 B），
       后遗失（全盘仅存 `backup/rollback-snapshot-20260828-162903/app-modal.js` 一份）。
       ⇒ 本文件**回收其已批准 API**（`AppModal.open/close` + 全站 click 委托 + `data-am="nav"`
          豁免 + `ensureCss()`），**但把宿主壳从自造 `.amask` 归一到共享 `.se-dlg.d1280`**
          （自造壳从未写样式 = 红线⑤「禁复制共享组件」的活标本 · 见 `表单域设计规划-03方案设计`）。
     · 两个**已在引用本文件**的页面（`sales-center.php:22` / `unit-center.php:22`）
       ⇒ 补齐即自动收敛 2 处 404 悬空引用（零改动）。
   ═══════════════════════════════════════════════════════════════════════════
   用法：
     AppModal.open('/form.php?f=rn-form&dialog=1', {title:'新增记录', size:'d1280', reload:true})
     · size ∈ 五档（默认 'd1280'）；reload:true → 关闭后刷新父页（保存后取最新）
     · 页面引入本脚本后，站内 `a[href*="/form.php?f="]` 自动走弹窗（`data-am="nav"` 显式豁免保持跳转）
   ═══════════════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  if (window.AppModal) return;

  /* 五档白名单 —— 与 assets/app-modal.css L15-L19 一一对应（禁 640/720/860/900/1020） */
  var SIZES = { d1280: 1, d800: 1, d600: 1, d400: 1, d300: 1 };
  var cssLoaded = false;

  /* 壳只从【共享 CSS】来：懒加载 app-modal.css（回收自残骸 L7-L13，用法不变） */
  function ensureCss() {
    if (cssLoaded) return;
    cssLoaded = true;
    if (document.querySelector('link[href*="app-modal.css"]')) return; /* 页面已引 ⇒ 不重复加载 */
    var l = document.createElement('link');
    l.rel = 'stylesheet';
    /* ⚠️🔴 **必须带版本号**（颜如栅 2026-09-15 · 排查"改了 CSS 但不生效"时发现）：
       原写法 `l.href='/assets/app-modal.css'` **无版本号** ⇒ 浏览器**强缓存**
       ⇒ **改了 CSS 用户看不到**（实测：服务器已返回新版，页面仍用旧规则 ⇒ 排查绕远路）。
       ⇒ 用 `?v=<脚本自身的版本标识>`：脚本被 `?v=filemtime` 引用（见 form.php/form-designer.php），
         故用**脚本 URL 上的 v** 作为 CSS 的 v ⇒ **两者同版本**，改 CSS 后只要脚本版本变即可（或重启后时间戳变）。
       ⚠️ 兜底：取不到 ⇒ 用 `Date.now()`（**仅首次加载时求值**，不会每次刷新都变）。 */
    var v = '';
    try {
      var me = document.currentScript || (function(){ var s=document.querySelectorAll('script[src*="app-modal.js"]'); return s[s.length-1]; })();
      if (me && me.src) { var mm = /[?&]v=([^&]+)/.exec(me.src); if (mm) { v = mm[1]; } }
    } catch (e) { v = ''; }
    if (!v) { v = String(Date.now()); }
    l.href = '/assets/app-modal.css?v=' + encodeURIComponent(v);
    document.head.appendChild(l);
  }

  /* 弹窗内联样式：遮罩与定位（壳的尺寸/网格一律归共享 CSS，此处不作尺寸声明） */
  function ensureSkin() {
    if (document.getElementById('am-skin')) return;
    var s = document.createElement('style');
    s.id = 'am-skin';
    /* .se-dlg 在 smart-entry.css 里是 flex 居中容器；此处只负责"浮层 + 遮罩"，
       尺寸档位（含 d1280 固定 1280px/flex-shrink:0）由 app-modal.css 声明 —— 不在此私盖。 */
    s.textContent =
      '.am-mask{position:fixed;inset:0;background:rgba(0,0,0,.42);z-index:9000;display:flex;' +
      'align-items:flex-start;justify-content:center;padding:24px 12px;overflow:auto}' +
      '.am-mask>.se-dlg{position:relative;flex-shrink:0}' +
      /* ⚠️🔴 修「预览弹窗上边关闭那里是黑影」（颜如栅 2026-09-15 · 老路报）
         根因：`.am-head` **只有 padding/border，没有 background** ⇒ 背景透明
               ⇒ 露出后面的 `.am-mask`（半透明黑 `rgba(0,0,0,.42)`）⇒ **看着像"黑影"**。
         修：给头部**不透明背景 + 顶部圆角**（与 `.db` 的 14px 圆角对齐 ⇒ 不留直角缺角）。 */
      '.am-head{display:flex;align-items:center;gap:8px;padding:10px 14px;' +
      'background:var(--white,#fff);border-bottom:1px solid var(--line-2,#e0e0dc);' +
      'border-radius:14px 14px 0 0}' +
      '.am-head b{font-size:13px;color:var(--ink,#1f2937)}' +
      '.am-x{margin-left:auto;border:none;background:none;font-size:15px;line-height:1;color:var(--sub,#6b7280);cursor:pointer;padding:4px 6px;border-radius:6px}' +
      '.am-x:hover{background:#f0f2f5;color:var(--ink,#1f2937)}' +
      '.am-frame{display:block;width:100%;border:0;background:#fff;min-height:320px}' +
      /* 🛡 兜底：`.db`（弹窗白卡）背景 —— 正常由 `smart-entry.css`/`center-common.css` 的 `.se-dlg .db` 提供；
         但**若某页缺那两条 CSS** ⇒ `.db` 透明 ⇒ 同样"露遮罩"⇒ 在此兜一层（**不覆盖 **已有规则**，因同选择器后者胜，故用更低优先的 `.am-mask .db` 补位**）。 */
      '.am-mask .db{background:var(--white,#fff);border-radius:14px}' +
      'body.am-lock{overflow:hidden}';
    document.head.appendChild(s);
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  var ID = 'am-mask';

  window.AppModal = {
    /* 当前弹窗配置（供关闭时判定 reload） */
    _cur: null,
    _prevFocus: null,

    open: function (url, opts) {
      opts = opts || {};
      ensureCss();
      ensureSkin();
      window.AppModal.close({ _silent: true });

      var size = String(opts.size || 'd1280');
      if (!SIZES[size]) size = 'd1280'; /* fail-closed：未知档位回落主编辑档 */

      var mask = document.createElement('div');
      mask.id = ID;
      mask.className = 'am-mask';
      /* 🔴 壳 = 共享 .se-dlg + 共享档位类（不写内联宽度、不新造尺寸） */
      mask.innerHTML =
        '<div class="se-dlg ' + size + '">' +
          '<div class="db">' +
            '<div class="dt am-head"><b>' + esc(opts.title || '编辑') + '</b>' +
              '<button type="button" class="am-x" data-am-close="1" title="关闭">✕</button>' +
            '</div>' +
            '<div class="db-body">' +
              '<iframe class="am-frame" name="am-frame" title="' + esc(opts.title || '编辑') + '"' +
              ' src="' + esc(url) + '"' + (opts.frameHeight ? ' style="height:' + esc(opts.frameHeight) + 'px"' : '') + '></iframe>' +
            '</div>' +
          '</div>' +
        '</div>';

      mask.addEventListener('click', function (e) {
        var t = e.target;
        if (t === mask || (t && t.getAttribute && t.getAttribute('data-am-close') === '1')) {
          window.AppModal.close();
        }
      });
      document.addEventListener('keydown', window.AppModal._esc = window.AppModal._esc || function (e) {
        if (e.key === 'Escape' && document.getElementById(ID)) window.AppModal.close();
      });

      window.AppModal._prevFocus = document.activeElement;
      window.AppModal._cur = { reload: !!opts.reload, onClose: opts.onClose };
      document.body.appendChild(mask);
      document.body.classList.add('am-lock');

      /* 弹窗内表单以父页为跳转基准 —— 子页提交后父页刷新取最新 */
      var fr = mask.querySelector('.am-frame');
      if (fr && opts.frameHeight == null) {
        fr.addEventListener('load', function () {
          try {
            var h = fr.contentDocument && fr.contentDocument.documentElement
              ? fr.contentDocument.documentElement.scrollHeight : 0;
            if (h > 0) fr.style.height = Math.min(Math.max(h, 320), window.innerHeight - 120) + 'px';
          } catch (err) { /* 跨域/未授权时静默：保持 min-height */ }
        });
      }
      return mask;
    },

    close: function (opts) {
      opts = opts || {};
      var mask = document.getElementById(ID);
      var cur = window.AppModal._cur;
      if (mask) mask.remove();
      document.body.classList.remove('am-lock');
      window.AppModal._cur = null;
      if (opts._silent) return;
      if (cur && typeof cur.onClose === 'function') { try { cur.onClose(); } catch (e) {} }
      if (cur && cur.reload) { try { location.reload(); } catch (e) {} }
      if (window.AppModal._prevFocus && window.AppModal._prevFocus.focus) {
        try { window.AppModal._prevFocus.focus(); } catch (e) {}
      }
    }
  };

  /* 🪟 DM-S3-R ①：表单自声明档位的缓存解析
     由来：档位原由【调用方 <a data-am-size>】决定 ⇒ 设计器给不出这一格。
     现口径（优先级从高到低）：
       ① 链接显式 data-am-size      （保持既有行为，零回归 —— 向后兼容）
       ② 表单自声明 publish_conf.open.size （设计器"弹窗档位"格 ⇒ 本函数取）
       ③ d1280 兜底
     取法：从 href 的 f=<code> 解析表单代号 ⇒ 查缓存 ⇒ 一次性 GET /api/form-designer/open-size
     边界：只读、不改宿主页；拿不到就回落 d1280（fail-soft，绝不影响打开动作）。 */
  var sizeCache = {};
  function formCodeOf(href) {
    var m = /[?&]f=([^&#]+)/.exec(href || '');
    return m ? decodeURIComponent(m[1]) : '';
  }
  function resolveSize(href, cb) {
    var code = formCodeOf(href);
    if (!code) { cb('d1280'); return; }
    if (sizeCache[code] !== undefined) { cb(sizeCache[code] || 'd1280'); return; }
    try {
      var x = new XMLHttpRequest();
      x.open('GET', '/api/form-designer/open-size?code=' + encodeURIComponent(code), true);
      x.onreadystatechange = function () {
        if (x.readyState !== 4) return;
        var sz = 'd1280';
        try { var j = JSON.parse(x.responseText); if (j && j.ok && SIZES[j.size]) sz = j.size; } catch (err) {}
        sizeCache[code] = sz === 'd1280' ? '' : sz; /* 空串=已知为默认 */
        cb(sz);
      };
      x.send();
    } catch (err) { cb('d1280'); }
  }

  /* 🔁 全站委托（回收自残骸 L44-L52）：站内 form.php 链接自动走弹窗。
     `data-am="nav"` 显式豁免 ⇒ 保持原整页跳转（不动任何现有页面逻辑）。 */
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var a = t.closest('a[href*="/form.php?f="], a[href*="form.php?f="]');
    if (!a) return;
    if (a.getAttribute('data-am') === 'nav') return;
    if (a.target === '_blank' || a.hasAttribute('download')) return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
    var href = a.getAttribute('href');
    if (!href) return;
    var sep = href.indexOf('?') >= 0 ? '&' : '?';
    if (href.indexOf('dialog=') >= 0) return;
    e.preventDefault();
    /* 标题：优先显式 data-am-title，否则用链接文字 */
    var title = a.getAttribute('data-am-title') || (a.textContent || '').replace(/\s+/g, ' ').trim() || '编辑';
    var explicitSize = a.getAttribute('data-am-size') || '';
    var reload = a.getAttribute('data-am-reload') === '1';
    var openWith = function (sz) {
      window.AppModal.open(href + sep + 'dialog=1', { title: title, size: sz, reload: reload });
    };
    /* ① 显式声明优先（零回归）；否则查表单自声明档位 ⇒ 兜底 d1280 */
    if (explicitSize) { openWith(explicitSize); return; }
    resolveSize(href, openWith);
  });
})();
