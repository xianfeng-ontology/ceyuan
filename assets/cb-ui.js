/* ═══════════════════════════════════════════════════════════
   cbUi 全局 UI 组件库（鲜锋/策元通用）
   - cbUi.toast(msg, type)        全局消息提醒（success/warn/error/info 可定义）
   - cbUi.confirm(opts, cb)       全局确认框（标题/内容/按钮文案/危险色可定义）
   - cbUi.prompt(opts, cb)        全局录入框（单行/多行/占位/提示可定义）
   - cbUi.jsonEditor(opts, cb)    JSON 多行录入编辑器（格式化/AI 辅助可选）
   用法示例：
     cbUi.toast('已保存', 'success');
     cbUi.confirm({title:'停用字段', msg:'停用后该字段灰显保留数据', okText:'停用', danger:true}, function(){ doIt(); });
     cbUi.prompt({title:'新实体编码', value:'ORG_X', hint:'大写字母开头'}, function(v){ if(v!=null) doIt(v); });
     cbUi.jsonEditor({title:'JSON 导入', placeholder:'每行一个字段定义…'}, function(v){ if(v!=null) doIt(v); });
   ═══════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  var esc = function (s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); };

  /* 创建弹层容器（点击遮罩关闭） */
  function box(inner) {
    var d = document.createElement('div');
    d.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.42);display:flex;align-items:center;justify-content:center;z-index:999';
    d.onclick = function (e) { if (e.target === d) d.remove(); };
    var innerWrap = document.createElement('div');
    innerWrap.style.cssText = 'background:#fff;border-radius:14px;padding:18px;width:560px;max-height:92vh;overflow:auto;box-shadow:0 10px 40px rgba(0,0,0,.2)';
    innerWrap.innerHTML = inner;
    d.appendChild(innerWrap);
    document.body.appendChild(d);
    return { shell: d, wrap: innerWrap };
  }
  function closeBtn(onclose) {
    return '<button onclick="' + (onclose || 'this.closest(\'[data-cbui]\').remove()') + '" style="position:absolute;right:14px;top:12px;border:none;background:none;font-size:16px;color:#B4B2A9;cursor:pointer">✕</button>';
  }
  function footer(okText, okBg, onOk, cancelText) {
    return '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">'
      + '<button data-cbui-cancel style="padding:6px 16px;border:1px solid #e5e5e5;border-radius:8px;background:#fff;color:#5F5E5A;cursor:pointer;font-size:12px">' + esc(cancelText || '取消') + '</button>'
      + '<button data-cbui-ok style="padding:6px 16px;border:none;border-radius:8px;background:' + (okBg || '#2e7d32') + ';color:#fff;cursor:pointer;font-size:12px">' + esc(okText || '确定') + '</button></div>';
  }

  window.cbUi = {
    /* ── 全局消息提醒（可定义类型） ── */
    toast: function (msg, type) {
      if (window.toast) { window.toast(msg); return; }
      var colors = { success: '#2e7d32', warn: '#B26A00', error: '#A32D2D', info: '#185FA5' };
      var c = colors[type] || colors.info;
      var t = document.createElement('div');
      t.textContent = msg;
      t.style.cssText = 'position:fixed;top:70px;left:50%;transform:translateX(-50%);background:' + c + ';color:#fff;padding:9px 20px;border-radius:22px;font-size:12.5px;z-index:9999;box-shadow:0 4px 16px rgba(0,0,0,.2);opacity:0;transition:opacity .2s';
      document.body.appendChild(t);
      requestAnimationFrame(function () { t.style.opacity = '1'; });
      setTimeout(function () { t.style.opacity = '0'; setTimeout(function () { t.remove(); }, 250); }, 2200);
    },

    /* ── 全局确认框（标题/内容/按钮文案/危险色可定义） ── */
    confirm: function (opts, cb) {
      var b = box('<div data-cbui style="position:relative">' + closeBtn()
        + '<h3 style="margin:0 0 10px;font-size:14px">' + esc(opts.title || '确认操作') + '</h3>'
        + '<div style="font-size:12.5px;color:#5F5E5A;line-height:1.8">' + esc(opts.msg || '') + '</div>'
        + footer(opts.okText || '确定', opts.danger ? '#A32D2D' : '#2e7d32', '', opts.cancelText)
        + '</div>');
      b.wrap.querySelector('[data-cbui-ok]').onclick = function () { b.shell.remove(); if (typeof cb === 'function') cb(true); };
      b.wrap.querySelector('[data-cbui-cancel]').onclick = function () { b.shell.remove(); if (typeof cb === 'function') cb(false); };
    },

    /* ── 全局录入框（单行/多行/占位/提示可定义） ── */
    prompt: function (opts, cb) {
      var b = box('<div data-cbui style="position:relative">' + closeBtn()
        + '<h3 style="margin:0 0 8px;font-size:14px">' + esc(opts.title || '输入') + '</h3>'
        + (opts.hint ? '<div style="font-size:11px;color:var(--sub);color:#8A877E;margin-bottom:8px;line-height:1.7">' + esc(opts.hint) + '</div>' : '')
        + (opts.multiline
          ? '<textarea data-cbui-input style="width:100%;min-height:180px;padding:9px;border:1px solid #e5e5e5;border-radius:8px;font-size:12px;box-sizing:border-box;font-family:Consolas,monospace;line-height:1.7" placeholder="' + esc(opts.placeholder || '') + '"></textarea>'
          : '<input data-cbui-input value="' + esc(opts.value || '') + '" placeholder="' + esc(opts.placeholder || '') + '" style="width:100%;padding:8px 10px;border:1px solid #e5e5e5;border-radius:8px;font-size:12.5px;box-sizing:border-box">')
        + footer(opts.okText || '确定', '#2e7d32', '', opts.cancelText)
        + '</div>');
      var input = b.wrap.querySelector('[data-cbui-input]');
      var ok = function () { var v = input.value; b.shell.remove(); if (typeof cb === 'function') cb(v); };
      b.wrap.querySelector('[data-cbui-ok]').onclick = ok;
      b.wrap.querySelector('[data-cbui-cancel]').onclick = function () { b.shell.remove(); if (typeof cb === 'function') cb(null); };
      input.focus();
      if (opts.multiline) { input.value = opts.value || ''; input.select && input.select(); }
    },

    /* ── JSON 多行录入编辑器（导入/编辑：格式化 + AI 辅助） ── */
    jsonEditor: function (opts, cb) {
      var b = box('<div data-cbui style="position:relative">' + closeBtn()
        + '<h3 style="margin:0 0 8px;font-size:14px">' + esc(opts.title || 'JSON 编辑') + '</h3>'
        + '<div style="font-size:11px;color:#8A877E;margin-bottom:8px;line-height:1.7">' + esc(opts.hint || '') + '</div>'
        + '<div style="display:flex;gap:6px;margin-bottom:6px">'
        + '<button data-cbui-fmt style="padding:4px 12px;border:1px solid #e5e5e5;border-radius:7px;background:#fff;cursor:pointer;font-size:11.5px">{} 格式化</button>'
        + (opts.ai !== false ? '<button data-cbui-ai style="padding:4px 12px;border:none;border-radius:7px;background:#185FA5;color:#fff;cursor:pointer;font-size:11.5px">🤖 AI 检查修正</button>' : '')
        + '</div>'
        + '<textarea data-cbui-input style="width:100%;min-height:200px;padding:9px;border:1px solid #e5e5e5;border-radius:8px;font-size:11.5px;box-sizing:border-box;font-family:Consolas,monospace;line-height:1.7" placeholder="' + esc(opts.placeholder || '粘贴 JSON 数组…') + '"></textarea>'
        + '<div data-cbui-msg style="font-size:11px;margin-top:6px;color:#185FA5"></div>'
        + footer(opts.okText || '💾 导入', '#2e7d32', '', opts.cancelText)
        + '</div>');
      var ta = b.wrap.querySelector('[data-cbui-input]');
      ta.value = opts.value || '';
      b.wrap.querySelector('[data-cbui-fmt]').onclick = function () {
        try { ta.value = JSON.stringify(JSON.parse(ta.value), null, 1); ta.style.borderColor = '#e5e5e5'; b.wrap.querySelector('[data-cbui-msg]').textContent = '✅ 已格式化'; }
        catch (e) { ta.style.borderColor = '#F09595'; b.wrap.querySelector('[data-cbui-msg]').textContent = '❌ JSON 语法错误：' + e.message; }
      };
      var aiBtn = b.wrap.querySelector('[data-cbui-ai]');
      if (aiBtn) {
        aiBtn.onclick = function () {
          aiBtn.textContent = '🤖 AI 检查中…'; aiBtn.disabled = true;
          fetch('http://127.0.0.1:8082/api/v1/llm/chat', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ model: 'Qwen3.5-Flash', messages: [
              { role: 'system', content: opts.aiSystem || '你是数据检查助手。检查并修正用户给的 JSON（只输出合法 JSON，不要解释、不要 markdown 标记）' },
              { role: 'user', content: ta.value }
            ] })
          }).then(function (r) { return r.json(); }).then(function (j) {
            var out = (j.choices && j.choices[0] && j.choices[0].message && j.choices[0].message.content) || (j.reply) || '';
            out = out.replace(/^```json\s*/, '').replace(/```\s*$/, '').trim();
            if (!out) { b.wrap.querySelector('[data-cbui-msg]').textContent = '⚠️ AI 无返回'; }
            else { try { JSON.parse(out); ta.value = out; ta.style.borderColor = '#e5e5e5'; b.wrap.querySelector('[data-cbui-msg]').textContent = '✅ AI 修正完成'; } catch (e) { b.wrap.querySelector('[data-cbui-msg]').textContent = '⚠️ AI 输出非纯 JSON'; } }
          }).catch(function (e) { b.wrap.querySelector('[data-cbui-msg]').textContent = '❌ AI 调用失败'; })
            .finally(function () { aiBtn.textContent = '🤖 AI 检查修正'; aiBtn.disabled = false; });
        };
      }
      var ok = function () { var v = ta.value; b.shell.remove(); if (typeof cb === 'function') cb(v); };
      b.wrap.querySelector('[data-cbui-ok]').onclick = ok;
      b.wrap.querySelector('[data-cbui-cancel]').onclick = function () { b.shell.remove(); if (typeof cb === 'function') cb(null); };
      ta.focus();
    }
  };
})();
