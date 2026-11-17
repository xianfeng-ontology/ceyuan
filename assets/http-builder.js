/* 🛠 集成工作台前端 · 完整重建版（2026-09-29 掘其用）
   ── 一个 IIFE 包含全部段：v1 构建器（hbAdd/hbAuth/发送/存契约）+ v2 五功能（发布/管理/Hook/调度）+ 接口库（lib）
   ── 教训：移段操作曾把 v1 核心截掉（hbAdd/hbAuth 丢失）⇒ 页面加载即 ReferenceError ⇒ 全部按钮死 */
(function () {
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function post(url, d) { return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(d || {}) }).then(function (r) { return r.json(); }); }
  function get(url) { return fetch(url).then(function (r) { return r.json(); }); }


  /* ════ v1 · 构建器内 4 小标签（Query/请求头/正文/身份验证）════ */
  document.querySelectorAll('.tabs button').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.tabs button').forEach(function (x) { x.classList.remove('on'); });
      document.querySelectorAll('.pane').forEach(function (x) { x.classList.remove('on'); });
      b.classList.add('on');
      var p2 = document.querySelector('.pane[data-p="' + b.dataset.t + '"]');
      if (p2) { p2.classList.add('on'); }
    });
  });

  /* ════ 标签切换（懒加载）════ */
  var loaded = {};
  document.querySelectorAll('#hbtabs button').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('#hbtabs button').forEach(function (x) { x.classList.remove('on'); });
      document.querySelectorAll('.pane2').forEach(function (x) { x.classList.remove('on'); });
      b.classList.add('on');
      var w = document.querySelector('.pane2[data-w="' + b.dataset.t + '"]');
      if (w) { w.classList.add('on'); }
      var t = b.dataset.t;
      if (t === 'mgr' && !loaded.mgr) { mgrLoad(); loaded.mgr = 1; }
      if (t === 'hook' && !loaded.hook) { hkLoad(); loaded.hook = 1; }
      if (t === 'sched' && !loaded.sched) { scLoad(); loaded.sched = 1; }
      if (t === 'lib' && !loaded.lib) { libLoad(); loaded.lib = 1; }
    });
  });

  /* ════ v1 · 请求构建器 ════ */
  window.hbAdd = function (kind) {
    var box = $(kind === 'q' ? 'qrows' : 'hrows');
    if (!box) { return; }
    var row = document.createElement('div');
    row.className = 'kv';
    row.innerHTML = '<input type="text" class="k" placeholder="名称">' +
      '<input type="text" class="v" placeholder="值">' +
      '<button class="btn gray sm" title="删除">✕</button>';
    row.querySelector('button').addEventListener('click', function () { row.remove(); });
    box.appendChild(row);
  };
  window.hbAuth = function () {
    var t = $('atype') ? $('atype').value : 'none', h = '';
    if (t === 'bearer') {
      h = '<label class="fld">Token 环境变量名</label><input type="text" id="a-token_env" placeholder="XF_SAP_TOKEN">';
    } else if (t === 'basic') {
      h = '<div class="grid2"><div><label class="fld">用户名环境变量</label><input type="text" id="a-username_env" placeholder="XF_API_USER"></div>' +
          '<div><label class="fld">密码环境变量</label><input type="text" id="a-password_env" placeholder="XF_API_PASS"></div></div>';
    } else if (t === 'api_key') {
      h = '<div class="grid2"><div><label class="fld">Key 头名</label><input type="text" id="a-api_key_header" value="X-API-Key"></div>' +
          '<div><label class="fld">Token 环境变量名</label><input type="text" id="a-token_env" placeholder="XF_API_KEY"></div></div>';
    }
    var ap = $('apane'); if (ap) { ap.innerHTML = h; }
  };
  window.hbAdd('q'); window.hbAdd('h'); window.hbAuth();

  function gather() {
    var urlEl = $('url'); var mEl = $('method');
    if (!urlEl || !mEl) { return null; }
    var url = urlEl.value.trim();
    var qs = [];
    document.querySelectorAll('#qrows .kv').forEach(function (r) {
      var k = r.querySelector('.k').value.trim(), v = r.querySelector('.v').value.trim();
      if (k) { qs.push(encodeURIComponent(k) + '=' + encodeURIComponent(v)); }
    });
    if (qs.length) { url += (url.indexOf('?') >= 0 ? '&' : '?') + qs.join('&'); }
    var headers = [];
    document.querySelectorAll('#hrows .kv').forEach(function (r) {
      var k = r.querySelector('.k').value.trim(), v = r.querySelector('.v').value.trim();
      if (k) { headers.push({ key: k, value: v }); }
    });
    var auth = { type: $('atype').value };
    ['token_env', 'username_env', 'password_env', 'api_key_header'].forEach(function (f) {
      var el = $('a-' + f); if (el && el.value.trim()) { auth[f] = el.value.trim(); }
    });
    return { method: mEl.value, url: url, headers: headers, body_type: $('btype').value, body: $('body').value, auth: auth };
  }

  var sendBtn = $('send');
  if (sendBtn) {
    sendBtn.addEventListener('click', function () {
      var d = gather();
      if (!d || !d.url) { toast('请先填 URL', 1); return; }
      sendBtn.disabled = true; sendBtn.textContent = '发送中…';
      post('/api/httpbuilder/send', d)
        .then(function (j) {
          sendBtn.disabled = false; sendBtn.textContent = '发送';
          var meta = $('respmeta'), body = $('respbody'), hdrs = $('respheaders');
          if (j && j.status !== undefined) {
            var ok = j.status >= 200 && j.status < 400;
            meta.innerHTML = '<span class="st ' + (ok ? 'ok">● ' : 'bad">● ') + j.status + '</span> · ' + j.ms + ' ms';
            var txt = typeof j.body === 'string' ? j.body : JSON.stringify(j.body, null, 2);
            try { txt = JSON.stringify(JSON.parse(txt), null, 2); } catch (e) { }
            body.style.textAlign = 'left'; body.style.padding = '0'; body.style.color = '#222';
            body.innerHTML = '<pre class="out">' + esc(txt || '(空响应)') + '</pre>';
            var hs = (j.headers || []).filter(function (x) { return x && x.indexOf('HTTP/') !== 0; });
            hdrs.innerHTML = '<div class="hdr">响应头</div><pre class="out" style="max-height:120px">' + esc(hs.join('\n')) + '</pre>';
            window.__hbLast = { req: d, resp: j };
            if (!j.ok) { toast('请求完成但状态 ' + j.status, 1); } else { toast('成功 · ' + j.ms + 'ms'); }
          } else {
            meta.textContent = '';
            body.style.textAlign = 'left';
            body.innerHTML = '<pre class="out">' + esc((j && j.error && j.error.message) || (j && j.error) || '请求失败') + '</pre>';
            toast('请求失败', 1);
          }
        })
        .catch(function (e) { sendBtn.disabled = false; sendBtn.textContent = '发送'; toast('网络异常：' + e.message, 1); });
    });
  }

  var saveBtn = $('save');
  if (saveBtn) {
    saveBtn.addEventListener('click', function () {
      if (!window.__hbLast || !window.__hbLast.req) { toast('请先发送一次成功的请求', 1); return; }
      var name = ($('srcnew') && $('srcnew').value.trim()) || ($('srcname') ? $('srcname').value : '');
      if (!name) { toast('请填源系统名', 1); return; }
      var d = window.__hbLast.req;
      var contract = {
        base_url: d.url.split('?')[0].replace(/\/[^\/]*$/, ''),
        path: d.url.replace(/^https?:\/\/[^\/]+/, ''),
        method: d.method, query: [], headers: d.headers,
        body_type: d.body_type, body: d.body, auth: d.auth,
        last_response: { status: window.__hbLast.resp.status, ms: window.__hbLast.resp.ms }
      };
      post('/api/httpbuilder/save-contract', { source_name: name, contract: contract })
        .then(function (j) {
          if (j.ok) { toast('已存为契约 #' + j.id + '（' + name + '）'); }
          else { toast((j.error && j.error.message) || '保存失败', 1); }
        })
        .catch(function (e) { toast('网络异常：' + e.message, 1); });
    });
  }

  /* ════ v2 · 📤 发布 ════ */
  var pubBtn = $('pub-go');
  if (pubBtn) {
    pubBtn.addEventListener('click', function () {
      var code = ($('pub-code') || {}).value || '', sql = ($('pub-sql') || {}).value || '';
      if (!code.trim() || !sql.trim()) { toast('编码与 SQL 必填', 1); return; }
      pubBtn.disabled = true;
      post('/api/httpbuilder/publish', { code: code.trim(), sql: sql })
        .then(function (j) {
          pubBtn.disabled = false;
          var box = $('pub-result');
          if (j.ok) {
            box.innerHTML = '<div class="pubok">✅ 已发布<br>路径：<b>' + esc(j.path) + '</b><br>' +
              '对方 Token（<b style="color:#b91c1c">只显示这一次</b>）：<br><b>' + esc(j.token) + '</b><br>' +
              '调用：GET ' + esc(j.path) + '?token=&lt;token&gt; 或头 X-API-Token<br>' + esc(j.note || '') + '</div>';
            loaded.mgr = 0;
          } else { box.innerHTML = '<div class="pubok" style="background:#fde8ef;border-color:#f5c2d1">❌ ' + esc((j.error && j.error.message) || j.error || '失败') + '</div>'; }
        })
        .catch(function (e) { pubBtn.disabled = false; toast('网络异常：' + e.message, 1); });
    });
  }

  /* ════ v2 · 📋 管理 + token 重置 ════ */
  window.mgrLoad = function () {
    var box = $('mgr-list'); if (!box) { return; }
    get('/api/httpbuilder/published').then(function (j) {
      if (!j.ok) { box.textContent = '加载失败：' + JSON.stringify(j); return; }
      $('mgr-n').textContent = j.total;
      if (!j.rows.length) { box.innerHTML = '<div class="hint">还没有已发布的 API —— 去「📤 发布」发一个</div>'; return; }
      var h = '<table style="width:100%;border-collapse:collapse;font-size:12.5px"><thead><tr>' +
        '<th style="text-align:left;padding:6px">编码</th><th style="text-align:left;padding:6px">对外路径</th>' +
        '<th style="text-align:left;padding:6px">状态</th><th style="text-align:left;padding:6px">行限</th>' +
        '<th style="text-align:left;padding:6px">发布时间</th><th style="padding:6px">操作</th></tr></thead><tbody>';
      j.rows.forEach(function (r) {
        h += '<tr><td style="padding:6px;border-top:1px solid #eee"><b>' + esc(r.code) + '</b>' +
          '<div style="font-size:11px;color:#888780;font-family:Consolas,monospace;max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="' + esc(r.sql) + '">' + esc(r.sql) + '</div></td>' +
          '<td style="padding:6px;border-top:1px solid #eee;font-family:Consolas,monospace">' + esc(r.path) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee"><span class="st ok">● ' + esc(r.status) + '</span></td>' +
          '<td style="padding:6px;border-top:1px solid #eee">' + r.row_limit + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee">' + esc(r.created_at) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee;text-align:center"><button class="btn gray sm" onclick="tkReset(\'' + esc(r.code) + '\')">重置 token</button></td></tr>';
      });
      box.innerHTML = h + '</tbody></table>';
    }).catch(function (e) { box.textContent = '加载异常：' + e.message; });
  };
  window.tkReset = function (code) {
    if (!confirm('重置 ' + code + ' 的 token？旧 token 立即失效。')) { return; }
    post('/api/httpbuilder/publish-reset', { code: code }).then(function (j) {
      if (j.ok) {
        if ($('pub-result')) { $('pub-result').innerHTML = ''; }
        alert('新 token（只显示这一次）：\n\n' + j.token);
      } else { toast((j.error && j.error.message) || '失败', 1); }
    }).catch(function (e) { toast('网络异常：' + e.message, 1); });
  };

  /* ════ v2 · 🪝 Webhook ════ */
  var hkBtn = $('hk-create');
  if (hkBtn) {
    hkBtn.addEventListener('click', function () {
      var code = ($('hk-code') || {}).value || '';
      if (!code.trim()) { toast('请填编码', 1); return; }
      post('/api/httpbuilder/hook-create', { code: code.trim() }).then(function (j) {
        var box = $('hk-result');
        if (j.ok) {
          box.innerHTML = '<div class="pubok">✅ Hook 已创建<br>接收地址：<b>POST ' + esc(j.path) + '</b><br>' +
            'Secret（<b style="color:#b91c1c">只显示这一次</b>·配到服务器环境变量 XF_HOOK_' + esc(code.trim().toUpperCase()) + '）：<br><b>' + esc(j.secret) + '</b><br>' +
            '对方请求头：X-Hook-Ts=Unix秒 · X-Hook-Sign=HMAC-SHA256(secret, ts+\'.\'+body)</div>';
          hkLoad();
        } else { box.innerHTML = '<div class="pubok" style="background:#fde8ef">❌ ' + esc((j.error && j.error.message) || '失败') + '</div>'; }
      }).catch(function (e) { toast('网络异常：' + e.message, 1); });
    });
  }
  window.hkLoad = function () {
    var box = $('hk-list'); if (!box) { return; }
    get('/api/httpbuilder/hook-list').then(function (j) {
      if (!j.ok) { box.textContent = '加载失败：' + JSON.stringify(j); return; }
      if (!j.rows.length) { box.innerHTML = '<div class="hint">暂无 Hook —— 上面创建一个</div>'; return; }
      var h = '<table style="width:100%;border-collapse:collapse;font-size:12.5px"><thead><tr><th style="text-align:left;padding:6px">编码</th><th style="text-align:left;padding:6px">接收地址</th><th style="text-align:left;padding:6px">收件箱</th><th style="text-align:left;padding:6px">创建/更新</th></tr></thead><tbody>';
      j.rows.forEach(function (r) {
        h += '<tr><td style="padding:6px;border-top:1px solid #eee"><b>' + esc(r.code) + '</b></td>' +
          '<td style="padding:6px;border-top:1px solid #eee;font-family:Consolas,monospace">POST /api/hook/' + esc(r.code) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee">' + r.inbox_count + ' 条</td>' +
          '<td style="padding:6px;border-top:1px solid #eee">' + esc(r.updated_at) + '</td></tr>';
      });
      box.innerHTML = h + '</tbody></table>';
    }).catch(function (e) { box.textContent = '加载异常：' + e.message; });
  };

  /* ════ v2 · ⏰ 调度（母本在策元·引擎适配）════ */
  window.scLoad = function () {
    var cbox = $('sc-cid'), lbox = $('sc-list');
    if (!cbox || !lbox) { return; }
    var engine = (location.port === '8080') ? 'xianfeng' : (location.port === '8082' ? 'zhiwei' : 'ceyuan');
    if (engine !== 'ceyuan') {
      lbox.innerHTML = '<div class="hint" style="font-size:12.5px;color:#444;line-height:1.9">调度引擎的<b>母本在策元</b>（B.10.5：能力母本唯一·他引擎 API 引用不复制）。<br>请到 <b>策元 · /http-builder.php</b> → 「⏰ 同步调度」操作。</div>';
      return;
    }
    get('/api/integration/list').then(function (j) {
      if (j.ok) {
        var cur = cbox.value;
        cbox.innerHTML = '<option value="">— 选契约 —</option>' + (j.contracts || []).map(function (c) {
          return '<option value="' + c.id + '">' + esc(c.source_name) + ' #' + c.id + '</option>';
        }).join('');
        if (cur) { cbox.value = cur; }
      }
    });
    get('/api/erp/schedules').then(function (j) {
      if (!j.ok) { lbox.textContent = '加载失败：' + JSON.stringify(j); return; }
      var rows = j.rows || [];
      if (!rows.length) { lbox.innerHTML = '<div class="hint" style="margin-top:10px">暂无调度 —— 上面创建</div>'; return; }
      var h = '<table style="width:100%;border-collapse:collapse;font-size:12.5px;margin-top:10px"><thead><tr>' +
        '<th style="text-align:left;padding:6px">名称</th><th style="text-align:left;padding:6px">cron</th>' +
        '<th style="text-align:left;padding:6px">状态</th><th style="text-align:left;padding:6px">上次</th>' +
        '<th style="padding:6px">操作</th></tr></thead><tbody>';
      rows.forEach(function (r) {
        h += '<tr><td style="padding:6px;border-top:1px solid #eee"><b>' + esc(r.name || ('#' + r.id)) + '</b></td>' +
          '<td style="padding:6px;border-top:1px solid #eee;font-family:Consolas,monospace">' + esc(r.cron) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee">' + (r.status === '启用' ? '<span class="st ok">● 启用</span>' : '<span class="st bad">○ ' + esc(r.status) + '</span>') + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee;font-size:11.5px;color:#888780">' + esc((r.last_run_at || '-') + ' ' + (r.last_status || '')) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee;text-align:center;white-space:nowrap">' +
          '<button class="btn gray sm" onclick="scRun(' + r.id + ')">执行</button> ' +
          '<button class="btn gray sm" onclick="scToggle(' + r.id + ',\'' + esc(r.status) + '\')">' + (r.status === '启用' ? '停用' : '启用') + '</button> ' +
          '<button class="btn gray sm" onclick="scDel(' + r.id + ')">删</button></td></tr>';
      });
      lbox.innerHTML = h + '</tbody></table>';
    }).catch(function (e) { lbox.textContent = '加载异常：' + e.message; });
  };
  var scBtn = $('sc-create');
  if (scBtn) {
    scBtn.addEventListener('click', function () {
      var cid = parseInt(($('sc-cid') || {}).value || '0', 10);
      var cron = ($('sc-cron') || {}).value || '';
      if (!cid || !cron.trim()) { toast('契约与 cron 必填', 1); return; }
      post('/api/erp/schedule', { contract_id: cid, name: ($('sc-name') || {}).value || '', cron: cron.trim(), note: '集成工作台创建' })
        .then(function (j) { if (j.ok) { toast('调度已创建'); scLoad(); } else { toast(j.msg || '创建失败', 1); } })
        .catch(function (e) { toast('网络异常：' + e.message, 1); });
    });
  }
  window.scRun = function (id) { post('/api/erp/schedule-run', { id: id }).then(function (j) { toast(j.ok ? '已触发执行' : (j.msg || '失败'), j.ok ? 0 : 1); scLoad(); }); };
  window.scToggle = function (id, s) { post('/api/erp/schedule-toggle', { id: id, status: s === '启用' ? '停用' : '启用' }).then(function (j) { toast(j.ok ? '已切换' : (j.msg || '失败'), j.ok ? 0 : 1); scLoad(); }); };
  window.scDel = function (id) { if (!confirm('删除该调度？')) return; post('/api/erp/schedule-delete', { id: id }).then(function (j) { toast(j.ok ? '已删除' : (j.msg || '失败'), j.ok ? 0 : 1); scLoad(); }); };

  /* ════ 📥 接口库（契约既有接口→回填构建器·可编辑）════ */
  window.libLoad = function () {
    var box = $('lib-list'); if (!box) { return; }
    get('/api/httpbuilder/contract-apis').then(function (j) {
      if (!j.ok) { box.textContent = '加载失败：' + JSON.stringify(j); return; }
      if (!j.rows.length) { box.innerHTML = '<div class="hint">契约里还没有接口</div>'; return; }
      var h = '<table style="width:100%;border-collapse:collapse;font-size:12.5px"><thead><tr>' +
        '<th style="text-align:left;padding:6px">所属契约</th><th style="text-align:left;padding:6px">接口</th>' +
        '<th style="text-align:left;padding:6px">方法</th><th style="text-align:left;padding:6px">路径</th>' +
        '<th style="padding:6px">操作</th></tr></thead><tbody>';
      j.rows.forEach(function (r, i) {
        h += '<tr><td style="padding:6px;border-top:1px solid #eee"><b>' + esc(r.contract_name) + '</b>' +
          '<div style="font-size:11px;color:#888780">' + esc(r.doc_type) + ' · ' + esc(r.status) + '</div></td>' +
          '<td style="padding:6px;border-top:1px solid #eee">' + esc(r.entity || ('端点#' + r.ep_index)) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee;font-weight:600">' + esc(r.method) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee;font-family:Consolas,monospace">' + esc(r.path) + '</td>' +
          '<td style="padding:6px;border-top:1px solid #eee;text-align:center;white-space:nowrap">' +
          '<button class="btn sm" onclick="libInto(' + i + ')">📥 载入</button> ' +
          '<button class="btn gray sm" onclick="libSave(' + i + ')">💾 存回契约</button></td></tr>';
      });
      box.innerHTML = h + '</tbody></table>' +
        '<div class="hint">「📥 载入」回填左侧构建器（可改方法/路径/参数后发送试测）；「💾 存回契约」把左侧当前编辑写回该契约该接口。</div>';
      window.__libRows = j.rows;
    }).catch(function (e) { box.textContent = '加载异常：' + e.message; console.warn('[lib]', e); });
  };
  window.libInto = function (i) {
    var r = (window.__libRows || [])[i]; if (!r) { return; }
    document.querySelectorAll('#hbtabs button').forEach(function (x) { x.classList.toggle('on', x.dataset.t === 'build'); });
    document.querySelectorAll('.pane2').forEach(function (x) { x.classList.remove('on'); });
    var w = document.querySelector('.pane2[data-w="build"]'); if (w) { w.classList.add('on'); }
    var mEl = $('method'), uEl = $('url');
    if (mEl) { mEl.value = r.method; }
    if (uEl) { uEl.value = r.path; }
    var qbox = $('qrows');
    if (qbox) {
      qbox.innerHTML = '';
      (r.params || []).forEach(function (p) {
        var name = p.name || p.key || '', val = p.value != null ? String(p.value) : (p.sample != null ? String(p.sample) : '');
        if (!name) { return; }
        window.hbAdd('q');
        var last = qbox.lastChild;
        if (last) { last.querySelector('.k').value = name; last.querySelector('.v').value = val; }
      });
      if (!(r.params || []).length) { window.hbAdd('q'); }
    }
    window.__libCur = r;
    toast('已载入：' + (r.entity || r.path) + '（可编辑后发送·或存回契约）');
  };
  window.libSave = function (i) {
    var r = (window.__libRows || [])[i]; if (!r) { return; }
    if (!window.__hbLast || !window.__hbLast.req) { toast('请先在构建器里发送一次（确认编辑后的请求可用）', 1); return; }
    var req = window.__hbLast.req;
    var path = req.url, params = [];
    var qi = req.url.indexOf('?');
    if (qi >= 0) {
      path = req.url.slice(0, qi);
      req.url.slice(qi + 1).split('&').forEach(function (kv) {
        if (!kv) { return; }
        var a = kv.split('=');
        params.push({ name: decodeURIComponent(a[0] || ''), value: decodeURIComponent(a[1] || '') });
      });
    }
    post('/api/httpbuilder/save-contract-endpoint', {
      contract_id: r.contract_id, ep_index: r.ep_index,
      method: req.method, path: path, params: params,
      entity: r.entity || ('端点#' + r.ep_index)
    }).then(function (j) {
      if (j.ok) { toast('已存回契约 #' + r.contract_id + ' endpoints[' + r.ep_index + ']'); libLoad(); }
      else { toast((j.error && j.error.message) || '失败', 1); }
    }).catch(function (e) { toast('网络异常：' + e.message, 1); });
  };

  /* ════ 🔄 S4 2026-10-08 · 出站（表单提交推送）：路由配置 + 队列放行（乙线·老路拍板）════ */
  /* 全部在主 IIFE 内（get/post/toast/$/esc 可达）；fetch 链带 .catch 可见化（#1276） */
  function obLoadRoutes() {
    get('/api/outbound/routes').then(function (j) {
      if (!j.ok) { toast('路由加载失败：' + ((j.error && j.error.message) || JSON.stringify(j.error || j)), 1); return; }
      var box = document.getElementById('ob-routes'); if (!box) { return; }
      var rows = j.rows || [];
      if (!rows.length) { box.innerHTML = '<div style="font-size:12px;color:var(--sub);padding:6px 0">尚无出站路由——上方填实体+契约后「➕ 保存路由」</div>'; return; }
      var h = '<table style="width:100%;font-size:12px;border-collapse:collapse">';
      rows.forEach(function (r, i) {
        h += '<tr style="border-bottom:1px solid var(--line)"><td style="padding:6px 4px"><b>' + esc(r.entity || '') + '</b></td>'
          + '<td style="padding:6px 4px">契约#' + esc(String(r.contract_id || '')) + '.' + esc(String(r.ep_index || 0)) + '</td>'
          + '<td style="padding:6px 4px;max-width:280px;overflow:hidden;text-overflow:ellipsis">' + esc(Object.keys(r.target_field_map || {}).map(function (k) { return k + '←' + r.target_field_map[k]; }).join(', ')) + '</td>'
          + '<td style="padding:6px 4px">' + (r.enabled ? '<span style="color:#1B7F4D">启用</span>' : '<span style="color:#999">停用</span>') + '</td>'
          + '<td style="padding:6px 4px;white-space:nowrap">'
          + '<button class="btn gray" style="padding:2px 8px;font-size:11px" onclick="obToggle(' + i + ')">' + (r.enabled ? '停用' : '启用') + '</button> '
          + '<button class="btn gray" style="padding:2px 8px;font-size:11px" onclick="obDel(' + i + ')">删除</button></td></tr>';
      });
      h += '</table>';
      box.innerHTML = h;
    }).catch(function (e) { toast('路由请求异常：' + e.message, 1); });
  }
  window.obToggle = function (i) { post('/api/outbound/routes', { action: 'toggle', index: i }).then(function (j) { if (j.ok) { obLoadRoutes(); } else { toast('失败：' + ((j.error && j.error.message) || '未知'), 1); } }).catch(function (e) { toast('异常：' + e.message, 1); }); };
  window.obDel = function (i) { if (!confirm('确认删除该出站路由？')) { return; } post('/api/outbound/routes', { action: 'delete', index: i }).then(function (j) { if (j.ok) { obLoadRoutes(); toast('已删除'); } else { toast('失败：' + ((j.error && j.error.message) || '未知'), 1); } }).catch(function (e) { toast('异常：' + e.message, 1); }); };
  function obSaveRoute() {
    var entity = (document.getElementById('ob-entity') || {}).value || '';
    var cid = parseInt((document.getElementById('ob-contract') || {}).value || '0', 10);
    var epi = parseInt((document.getElementById('ob-ep') || {}).value || '0', 10);
    var mapRaw = (document.getElementById('ob-map') || {}).value || '';
    if (!entity || !cid) { toast('实体与出向契约 id 必填', 1); return; }
    var map = {};
    try { map = JSON.parse(mapRaw || '{}'); } catch (e) { toast('字段映射不是合法 JSON：' + e.message, 1); return; }
    if (!Object.keys(map).length) { toast('字段映射不可为空（如 {"supplier":"supplier"}）', 1); return; }
    post('/api/outbound/routes', { action: 'save', route: { entity: entity, contract_id: cid, ep_index: epi, target_field_map: map, enabled: 1 } }).then(function (j) {
      if (j.ok) { toast('出站路由已保存'); obLoadRoutes(); document.getElementById('ob-map').value = ''; }
      else { toast('保存失败：' + ((j.error && j.error.message) || j.error || '未知'), 1); }
    }).catch(function (e) { toast('异常：' + e.message, 1); });
  }
  var __obSel = {};
  function obLoadQueue() {
    get('/api/outbound/queue?limit=50').then(function (j) {
      if (!j.ok) { toast('队列加载失败：' + ((j.error && j.error.message) || '未知'), 1); return; }
      var box = document.getElementById('ob-queue'); if (!box) { return; }
      var rows = j.rows || [];
      document.getElementById('ob-qstat').textContent = 'XF_OUTBOUND_ENABLED=' + (j.enabled ? '1（发送开启）' : '0（发送关闭·仅入队）') + ' · 共 ' + rows.length + ' 条';
      if (!rows.length) { box.innerHTML = '<div style="font-size:12px;color:var(--sub);padding:6px 0">队列为空</div>'; return; }
      var h = '<table style="width:100%;font-size:12px;border-collapse:collapse"><tr style="color:var(--sub)"><th style="text-align:left;padding:4px">选</th><th style="text-align:left;padding:4px">id</th><th style="text-align:left;padding:4px">来源</th><th style="text-align:left;padding:4px">类型</th><th style="text-align:left;padding:4px">状态</th><th style="text-align:left;padding:4px">时间</th><th style="text-align:left;padding:4px">操作</th></tr>';
      rows.forEach(function (r) {
        var color = r.status === 'success' ? '#1B7F4D' : (r.status === 'failed' ? '#B3261E' : (r.status === 'pending' ? '#8A6116' : '#666'));
        h += '<tr style="border-bottom:1px solid var(--line)">'
          + '<td style="padding:5px 4px">' + (r.status === 'pending' ? '<input type="checkbox" class="ob-ck" data-id="' + r.id + '">' : '') + '</td>'
          + '<td style="padding:5px 4px">' + r.id + '</td>'
          + '<td style="padding:5px 4px">' + esc(r.source_doc || '') + ' <span style="color:var(--sub)">' + esc(r.source_entity || '') + '#' + (r.source_id || '') + '</span></td>'
          + '<td style="padding:5px 4px">' + esc(r.movement_type || '') + '</td>'
          + '<td style="padding:5px 4px;color:' + color + '"><b>' + esc(r.status || '') + '</b>' + (r.retries ? ' (重试' + r.retries + ')' : '') + (r.error ? '<div style="font-size:10px;max-width:220px;overflow:hidden;text-overflow:ellipsis" title="' + esc(r.error) + '">' + esc(r.error.slice(0, 60)) + '</div>' : '') + '</td>'
          + '<td style="padding:5px 4px;font-size:10px;color:var(--sub)">' + esc((r.created_at || '').slice(5, 16)) + (r.sent_at ? '<br>发:' + esc(r.sent_at.slice(5, 16)) : '') + '</td>'
          + '<td style="padding:5px 4px">' + (r.status === 'pending' ? '<button class="btn" style="padding:2px 8px;font-size:11px" onclick="obSend(' + r.id + ')">放行发送</button>' : (r.status === 'failed' ? '<button class="btn gray" style="padding:2px 8px;font-size:11px" onclick="obSend(' + r.id + ')">重试</button>' : '')) + '</td></tr>';
      });
      h += '</table>';
      box.innerHTML = h;
    }).catch(function (e) { toast('队列请求异常：' + e.message, 1); });
  }
  window.obSend = function (id) {
    if (!confirm('确认放行发送队列 #' + id + '？（发送前确认·R4）')) { return; }
    post('/api/outbound/approve', { id: id }).then(function (j) {
      if (j.ok) { toast('已发送：' + (j.msg || ('HTTP ' + j.http))); obLoadQueue(); }
      else { toast('发送失败：' + (j.error || '未知') + (j.retries ? '（重试 ' + j.retries + '/3）' : ''), 1); obLoadQueue(); }
    }).catch(function (e) { toast('异常：' + e.message, 1); });
  };
  /* 标签切换到 ob 时懒加载（同 lib 段先例） */
  document.querySelectorAll('#hbtabs button').forEach(function (b) {
    b.addEventListener('click', function () {
      if (b.dataset.t === 'ob') { obLoadRoutes(); obLoadQueue(); }
    });
  });
  var obSaveBtn = document.getElementById('ob-save'); if (obSaveBtn) { obSaveBtn.addEventListener('click', obSaveRoute); }
  var obRefreshBtn = document.getElementById('ob-refresh'); if (obRefreshBtn) { obRefreshBtn.addEventListener('click', obLoadQueue); }
  var obBatchBtn = document.getElementById('ob-batch'); if (obBatchBtn) { obBatchBtn.addEventListener('click', function () {
    var ids = [...document.querySelectorAll('.ob-ck:checked')].map(function (c) { return parseInt(c.dataset.id, 10); });
    if (!ids.length) { toast('未勾选任何 pending 条目', 1); return; }
    if (!confirm('确认批量放行 ' + ids.length + ' 条？（发送前确认·R4）')) { return; }
    post('/api/outbound/approve', { action: 'batch', ids: ids }).then(function (j) {
      if (j.ok) { toast('批量完成：成功 ' + j.done.ok + ' / 失败 ' + j.done.fail); obLoadQueue(); }
      else { toast('批量失败：' + ((j.error && j.error.message) || '未知'), 1); }
    }).catch(function (e) { toast('异常：' + e.message, 1); });
  }); }
})();

  /* ════ 🔗 外部对接合并入口：?load=<contract_id>:<ep_index> 自动载入（2026-09-29 老路令：两处接口库合并）════ */
  (function () {
    var m = location.search.match(/[?&]load=(\d+):(\d+)/);
    if (!m) { return; }
    var cid = parseInt(m[1], 10), idx = parseInt(m[2], 10);
    /* 切到构建器标签 */
    document.querySelectorAll("#hbtabs button").forEach(function (x) { x.classList.toggle("on", x.dataset.t === "build"); });
    document.querySelectorAll(".pane2").forEach(function (x) { x.classList.remove("on"); });
    var w = document.querySelector(".pane2[data-w=\"build\"]"); if (w) { w.classList.add("on"); }
    /* 等 contract-apis 数据 → 定位 → 回填 */
    fetch("/api/httpbuilder/contract-apis").then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { toast("载入失败：契约接口清单不可用", 1); return; }
      var hit = null;
      (j.rows || []).forEach(function (r) { if (r.contract_id === cid && r.ep_index === idx) { hit = r; } });
      if (!hit) { toast("未找到接口 " + cid + ":" + idx, 1); return; }
      window.__libRows = j.rows;
      /* 找到该行在 rows 里的下标（libInto 按下标取） */
      var i = (j.rows || []).indexOf(hit);
      /* 应回填到构建器表单 */
      var mEl = document.getElementById("method"), uEl = document.getElementById("url");
      if (mEl) { mEl.value = hit.method; }
      if (uEl) { uEl.value = hit.path; }
      var qbox = document.getElementById("qrows");
      if (qbox) {
        qbox.innerHTML = "";
        (hit.params || []).forEach(function (p) {
          var name = p.name || p.key || "", val = p.value != null ? String(p.value) : (p.sample != null ? String(p.sample) : "");
          if (!name) { return; }
          window.hbAdd("q");
          var last = qbox.lastChild;
          if (last) { last.querySelector(".k").value = name; last.querySelector(".v").value = val; }
        });
        if (!(hit.params || []).length) { window.hbAdd("q"); }
      }
      /* 标记当前编辑目标（供 libSave 用） */
      window.__libCur = hit;
      window.__libRowsLoaded = true;
      /* 把 rows 下标暴露给接口库（libSave(i) 复用） */
      window.__libFocusIndex = i;
      toast("已从外部对接载入：" + (hit.entity || hit.path) + "（编辑后可「💾 存回契约」）");
    }).catch(function (e) { toast("载入异常：" + e.message, 1); });
  })();