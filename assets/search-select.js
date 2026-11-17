/**
 * SearchSelect —— 可关键字检索的下拉组件（智味 2026-08-26 · 老路：数据表取数下拉必须可检索，不能 select 拖动）
 * 用法：给 <select> 加 data-searchable="1"，页面加载后调用 SearchSelect.init() 自动升级
 * 或手动：SearchSelect.upgrade(selectEl)
 * 特性：输入关键字过滤（名称/编码）· 上下键+回车选择 · 点击外部关闭 · 保留原 select 的 value 语义
 */
(function (global) {
  var SS = { upgraded: false, registry: [] };

  function escapeHtml(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /** 单个 select 升级为可检索 */
  function upgrade(select) {
    if (!select || select.dataset.ssDone) { return; }
    select.dataset.ssDone = '1';
    var wrap = document.createElement('div');
    wrap.className = 'ss-wrap';
    select.parentNode.insertBefore(wrap, select);
    /* 隐藏原 select（保留 value 语义与 form 提交） */
    select.style.display = 'none';
    wrap.appendChild(select);

    var input = document.createElement('input');
    input.type = 'text';
    input.className = 'ss-input';
    input.placeholder = select.dataset.ssPlaceholder || ('🔍 检索 ' + (select.dataset.ssLabel || '') + '...');
    input.autocomplete = 'off';
    wrap.appendChild(input);

    var list = document.createElement('div');
    list.className = 'ss-list';
    list.style.display = 'none';
    wrap.appendChild(list);

    var selectedLabel = '';

    function render(filter) {
      var kw = (filter || '').toLowerCase().trim();
      var opts = Array.prototype.slice.call(select.options);
      var html = '';
      var shown = 0;
      opts.forEach(function (o) {
        var text = o.text || '';
        var val = o.value || '';
        if (val === '' || val === '0') { return; } /* 跳过占位 option（value 空或 0） */
        var hay = (text + ' ' + val).toLowerCase();
        if (kw !== '' && hay.indexOf(kw) === -1) { return; }
        shown++;
        var on = String(o.value) === String(select.value) ? ' on' : '';
        html += '<div class="ss-item' + on + '" data-v="' + escapeHtml(val) + '">' + escapeHtml(text) + '</div>';
      });
      if (shown === 0) { html = '<div class="ss-empty">无匹配项</div>'; }
      list.innerHTML = html;
      list.style.display = 'block';
    }

    function setValue(val, label) {
      var found = null;
      Array.prototype.forEach.call(select.options, function (o) {
        if (String(o.value) === String(val)) { found = o; }
      });
      if (found) {
        select.value = val;
        selectedLabel = label || found.text;
        input.value = selectedLabel;
        input.dataset.hasVal = '1';
        input.style.color = '';
        /* 触发原 select 的 onchange */
        var evt = document.createEvent('Event');
        evt.initEvent('change', true, true);
        select.dispatchEvent(evt);
        if (typeof select.onchange === 'function') { try { select.onchange(); } catch (e) {} }
      }
    }

    function clearVal() {
      select.value = '';
      selectedLabel = '';
      input.value = '';
      input.dataset.hasVal = '';
      render('');
    }

    /* 初始显示选中项（跳过 value 空/0 的占位 option） */
    if (select.value !== '' && select.value !== '0') {
      var selOpt = null;
      Array.prototype.forEach.call(select.options, function (o) { if (String(o.value) === String(select.value)) { selOpt = o; } });
      if (selOpt) { selectedLabel = selOpt.text; input.value = selOpt.text; input.dataset.hasVal = '1'; }
    }

    input.addEventListener('focus', function () { render(''); });
    input.addEventListener('input', function () { render(input.value); input.dataset.hasVal = ''; });
    input.addEventListener('keydown', function (e) {
      var items = list.querySelectorAll('.ss-item');
      if (items.length === 0) { return; }
      var idx = -1;
      for (var i = 0; i < items.length; i++) { if (items[i].classList.contains('on')) { idx = i; break; } }
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (idx >= 0) { items[idx].classList.remove('on'); }
        idx = (idx + 1) % items.length;
        items[idx].classList.add('on');
        items[idx].scrollIntoView({ block: 'nearest' });
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (idx >= 0) { items[idx].classList.remove('on'); }
        idx = idx <= 0 ? items.length - 1 : idx - 1;
        items[idx].classList.add('on');
        items[idx].scrollIntoView({ block: 'nearest' });
      } else if (e.key === 'Enter') {
        e.preventDefault();
        if (idx >= 0 && items[idx].dataset.v !== undefined) {
          setValue(items[idx].dataset.v, items[idx].textContent);
          hide();
        }
      } else if (e.key === 'Escape') {
        hide();
      } else if (e.key === 'Tab') {
        hide();
      }
    });

    list.addEventListener('mousedown', function (e) {
      var item = e.target.closest ? e.target.closest('.ss-item') : null;
      if (item && item.dataset.v !== undefined) {
        e.preventDefault();
        setValue(item.dataset.v, item.textContent);
        hide();
      }
    });

    function hide() { list.style.display = 'none'; }
    document.addEventListener('mousedown', function (e) {
      var t = e.target;
      var inList = t && t.closest ? list.contains(t) : false;
      if (!wrap.contains(t)) { hide(); return; }
      if (inList) {
        var item = t.closest ? t.closest('.ss-item') : null;
        if (item) { return; } /* 选项行由 list 自己的 mousedown 处理选中 */
        /* 空白/无匹配提示：点在右侧滚动条条带（列表超长出现滚动条）上时允许拖动，不关闭 */
        if (t === list) {
          var hasSB = list.scrollHeight > list.clientHeight + 1;
          if (hasSB) {
            var r = list.getBoundingClientRect();
            if (r.right - e.clientX < 17) { return; }
          }
        }
        hide(); /* 其余空白点击关闭，避免遮挡下一行搜索框 */
      }
    }, true);

    SS.registry.push({ select: select, wrap: wrap, input: input, list: list });
    return wrap;
  }

  /** 页面所有 data-searchable select 升级 */
  function init() {
    if (SS.upgraded) { return; }
    SS.upgraded = true;
    document.querySelectorAll('select[data-searchable="1"]').forEach(function (s) { upgrade(s); });
  }

  /** 动态生成的 select（弹层内）升级 */
  function upgradeDom(root) {
    (root || document).querySelectorAll('select[data-searchable="1"]').forEach(function (s) { upgrade(s); });
  }

  global.SearchSelect = { init: init, upgrade: upgrade, upgradeDom: upgradeDom, registry: SS.registry };
})(window);

/* 样式：随本文件注入一次 */
(function () {
  if (document.getElementById('ss-style')) { return; }
  var st = document.createElement('style');
  st.id = 'ss-style';
  st.textContent = [
    '.ss-wrap{position:relative;width:100%}',
    '.ss-input{width:100%;box-sizing:border-box;padding:6px 9px;border:1px solid #e0e0dc;border-radius:7px;font-size:13px;background:#fff url(data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIxMCIgaGVpZ2h0PSI2IiB2aWV3Qm94PSIwIDAgMTAgNiI+PHBhdGggZD0iTTAgMGw1IDYgNS02eiIgZmlsbD0iIzk5OWJiYiIvPjwvc3ZnPg==) no-repeat right 8px center;padding-right:26px}',
    '.ss-input:focus{border-color:#185fa5;outline:none}',
    '.ss-list{position:absolute;top:calc(100% + 2px);left:0;right:0;z-index:20000;background:#fff;border:1px solid #e0e0dc;border-radius:8px;box-shadow:0 6px 18px rgba(15,23,42,.14);max-height:240px;overflow-y:auto;pointer-events:auto}',
    '.ss-item{pointer-events:auto;padding:7px 10px;font-size:12.5px;cursor:pointer;border-bottom:1px solid #f5f5f2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
    '.ss-item:hover{background:#f0f5fb}',
    '.ss-item.on{background:#e6f1fb;color:#185fa5}',
    '.ss-empty{pointer-events:none;padding:10px;font-size:12px;color:#aaa;text-align:center}'
  ].join('');
  document.head.appendChild(st);
})();
