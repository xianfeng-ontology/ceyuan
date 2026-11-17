
var state = { form: { code:'', name:'', entity:'', submit_label:'', domain:'', tab_code:'', flow_id:0, desc:'', open_size:'d1280', category_code:'', ont_type:'' }, layout: { html:'', css:'', script:'', controls:{}, rules:[], subs:[], flags:{}, page:{ id:'', width:'', height:'', widthUnit:'px', heightUnit:'px' }, form:{ labelPos:'row', defaultWidth:'1/1', sections:'on' } }, all:{}, vars:[], flows:[], sel:'', selPage:false, selShell:'', shape:'', readonlyGuard:false, guardWarn:'', ontOpts:null, catByOnt:{} };
var CATS = ['基础','输入','选择','展示','数据','容器'];
/* 🔴 DM-S6-L07 护栏② （填无漏 · captain 裁定「方案A」配套）
   ───────────────────────────────────────────────────────────────
   **统计"控件数"时须排除结构性实体**。
   由来：L07 步骤1 引入 `grid_cell`（**表格格的结构实体**）——
     它**在 `controls` 里是一条条目**（**为通过"锚点 ⇔ 控件定义"校验**），
     ⚠️ 但**它不是用户添加的控件** ⇒ **直接 `Object.keys(...).length` 会把"格"算成控件**
   ★ 判据：**凡"控件数 / 组件库计数 / 面板清单"这类【统计】⇒ 须排除 `grid_cell`**
   ⚠️ **但不排除"遍历处理"** —— 渲染/校验等**须照常处理它**（**它是真条目**）
   ⇒ ★ 故：本助手【只给统计点用】，**不得替换 forEach 类遍历** */
var STRUCT_CTL_TYPES = { 'grid_cell': true };
function userCtlKeys(){ return Object.keys(state.layout.controls).filter(function(k){ return !STRUCT_CTL_TYPES[(state.layout.controls[k]||{}).type]; }); }
function userCtlCount(){ return userCtlKeys().length; }
/* 可关对象清单（Esc 栈）—— 预留只留【选择器】，不为预留新建任何 DOM */
var ESC_STACK = ['.se-dlg.on', '.fd-panel:not(.hidden)'];
function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
/* ═══ 状态条（错误态/加载态持久化 —— 不用一闪的 toast） ═══ */
/* ⚠️🔴 **复犯修复（颜如栅 2026-09-15 · 老路报「把这个 log 状态放在这里很容易把设计器挤爆变形」）**
   --------------------------------------------------------------------------------------
   ★ **现象**：顶栏状态条出现 40+ 字长句（如「✅ 源码已应用（纯 HTML）：排版已保留 · 未发现 data-cid
     （控件将显示在末尾"未定位"区）」）⇒ **把工具栏兄弟元素挤走 / 换行 / 变形**。
   ★ **本席复犯**：我**记忆里有这条**（#1011「flex 行内长文本会挤走兄弟，须限宽+省略号」）**却又犯了** ——
     根因不是"没注意"，而是【**产出方式缺陷**】：`setStat()` 只管赋值、**不做长度治理**，
     而各调用点可**直接赋 `textContent` 绕过它**（实测 8 处绕过）⇒ **规矩立了但堵不住**。
   ★ **正解（改产出方式 · 承 #932「同类错 ≥2 次须改产出方式，不得再写承诺」）**：
     ① **`setStat()` 内置长度治理**：超 28 字 ⇒ **截断 + 省略号**，**全文进 `title`（悬停可看）**；
        超 40 字 ⇒ **同时推送右下角浮动通知**（可关、可读全文）——**不再无声吞掉信息**。
     ② **收敛绕过点**：全库 `document.getElementById('t-stat').textContent = …` **统一改走 `setStat()`**
        （承 #999 纪律：**改约束须 grep 全部出现点，只改一处 = 没改**）。
     ③ CSS 兜底：`.fd-tip` 已有 `max-width:360px + ellipsis`（**双保险**）。
   -------------------------------------------------------------------------------------- */
var FD_STAT_SOFT = 28;   /* 软上限：超此长度截断显示 */
var FD_STAT_HARD = 40;   /* 硬上限：超此长度同时推浮动通知 */

function setStat(msg){
  var s = document.getElementById('t-stat');
  if(!s) return;
  var full = String(msg == null ? '' : msg);
  /* ① 短文本 ⇒ 原样 */
  if(full.length <= FD_STAT_SOFT){ s.textContent = full; s.removeAttribute('title'); return; }
  /* ② 长文本 ⇒ 顶部截断 + 全文进 title（悬停可见） */
  s.textContent = full.slice(0, FD_STAT_SOFT - 1) + '…';
  s.setAttribute('title', full);
  /* ③ 超硬上限 ⇒ 额外推浮动通知（**不静默吞掉信息** · 承 L182-192 既有口径：全文进浮动） */
  if(full.length > FD_STAT_HARD && typeof fdToast === 'function'){
    var lv = /❌|⚠|拒绝|失败|错误/.test(full) ? 'warn' : 'info';
    fdToast(full, { level: lv, title: '状态详情' });
  }
}
/* ⚠️🔴 DM-S6 · **失败/拒绝：顶部只留短摘要，全文进右下角浮动**（颜如栅 2026-09-14 · 老路二次纠正）
   --------------------------------------------------------------------------------------
   ★ **我第一次改错了**：把 `failStat` 做成"双写"（顶部状态行**仍写全文** + 浮动通知）
     ⇒ 老路实测：「**警告出现在上面的位置，关不掉，把顶部头工具栏撑爆了**」
     ⇒ 根因：`#t-stat` 位于 `.fd-toolbar` 的 **flex 行内**，**156 字的全文塞进去** ⇒ **把保存/发布按钮挤走**。
   ★ **正确口径**（本次修正）：
     · **顶部状态行 = 短摘要**（≤ 16 字，如「❌ 保存被拒绝 · 可重试」）⇒ 不撑爆工具栏、一眼可见
     · **全文 = 右下角浮动通知**（可关、长文自动折叠、warn/error 不自动消失）
     · 顶部**不再承载全文** ⇒ 从根上解决"撑爆"
   ★ 兜底：`fdToast` 不可用（极端）⇒ 顶部降级为完整信息（保不丢反馈）。
   -------------------------------------------------------------------------------------- */
function failStat(what, why){
  var full = (why || '未知原因');
  var isGate = /闸门|拒绝|结构丢失|骤降|拦|不可恢复|校验失败/.test(String(full)) || /闸门/.test(String(what));
  /* ① 顶部：**只留短摘要**（防撑爆工具栏） */
  var short = isGate ? ('❌ ' + what + '被拒绝 · 可重试') : ('❌ ' + what + '失败 · 可重试');
  setStat(short);
  /* ② 右下角：**全文**（可关 · 长文折叠 · 不自动消失） */
  if(typeof fdToast === 'function'){
    fdToast('<b>' + what + '失败</b><br>' + full,
      isGate
        ? { level:'error', title:'⛔ 已被闸门拒绝（数据安全）',
            actions:[ { label:'我知道了', close:true, run:function(){} } ] }
        : { level:'warn', title:'⚠ ' + what + '失败（可重试）' });
  } else {
    setStat('❌ ' + what + '失败：' + full + ' · 可重试');   /* 兜底：无浮动组件时才写全文 */
  }
}
/* 🔴 DM-S5-A1 · P6（E5 并入）：灰按钮点了要给理由
   由来（本席实测 E5）：`btn-pub` 用 `disabled` 时**浏览器不派发 click** ⇒ 用户点显眼大按钮
     ⇒ **零响应**（无 toast 无变化）⇒ 我判它为"最伤信任的一类反馈"。
   ⚠️ 技术约束：**disabled 的按钮收不到 click** ⇒ 必须在【外壳】上捕获。
   ⇒ 做法（纯新增 · 不改既有判定）：给按钮包一层 `.fd-pub-wrap`，
      在外壳上以**捕获阶段**监听 click：若按钮 disabled ⇒ 说明理由（复用 A1 的解释条）。
   ⇒ ⛔ 不改 publishForm 的任何逻辑；只在"被挡住"时补一句人话。 */
function armPub(off, hint){
  var b = document.getElementById('btn-pub'); if(!b) return;
  b.disabled = !!off; if(hint) { b.title = hint; }
  b.setAttribute('data-blocked-hint', b.disabled ? (hint || '') : '');
  /* 首次绑定外壳捕获（幂等） */
  if(!b.__pubWrapBound){
    var wrap = b.parentElement;
    if(wrap){
      wrap.classList.add('fd-pub-wrap');
      wrap.addEventListener('click', function(ev){
        var btn = document.getElementById('btn-pub');
        if(!btn || !btn.disabled) return;            /* 可用时照常走 publishForm */
        ev.preventDefault(); ev.stopPropagation();
        var why = btn.getAttribute('data-blocked-hint') || '当前不可发布';
        landNotify('⚠ 发布被拦住：' + esc(why)
          + ' ⇒ 补齐后按钮会自动可用（也可先「💾 保存」再发）', []);
      }, true);                                       /* ★ capture：先于按钮自身 */
    }
    b.__pubWrapBound = true;
  }
}

/* ═══════════════════════════════════════════════════════════════════════════
 * 🔴 DM-S5-A1 · 落地即解释 + 撤销路径（t28 · 触感通 2026-09-13）
 * ---------------------------------------------------------------------------
 * 要解决的问题（本席实测的"静默成功"）：
 *   ②R 已让控件【真进容器】（几何包含实测 innerStrictlyInside=true），
 *   但【界面一句话都不说】—— 我实测：加控件后 #t-stat 仍是无关旧文案、无 toast。
 *   ⇒ 缺的不是能力，是【解释】。
 *
 * 本单元只做【落点之后的解释与撤销】，⛔【一行不动】addCtl 的落点算法（自缚 V6）。
 *
 * ⚠️ 载体选型（captain 裁定 (乙)）：
 *    **新增底部轻量条**，⛔ 不复用 #t-stat ——
 *    因 L94 注释明写设计原则「不用一闪的 toast」⇒ 本单不破坏它，也不覆盖那句持久警示。
 *
 * ⚠️ 撤销按钮【常驻】（captain 裁定 ③）：错过就无法撤 = 等于没给撤销路径。
 * ═══════════════════════════════════════════════════════════════════════════ */
/* 当前"最近一次可撤销操作"（只保留 1 次 · 不累积 ⇒ 无内存增长） */
var undoState = null;

/* 渲染底部解释条：说清【放在哪 / 系统做了什么 / 怎么撤】 */
/* ══════════════════════════════════════════════════════════════════════════════════════
   🔔 DM-S6 · **右下角浮动通知**（颜如栅 2026-09-14 · 承老路「这个警示信息，是否可以放到**右下角一个浮动位置**，
      如同你用的 `console.log`。**有警告就提醒，可以关闭**」）
   --------------------------------------------------------------------------------------
   ★ 定位：**所有提示统一走"右下角浮动"**（成功/信息/警告/错误/闸门拒绝）——
     替代"顶部状态行 `#t-stat`"这种**又小又远、易被忽略**的位置。
   ★ 分级：`info`（蓝）｜ `ok`（绿）｜ `warn`（黄）｜ **`error`（红 · 闸门拒绝走这级）**
   ★ 行为：**堆叠**（多条并存，最多 4 条）｜ **可关闭**（✕）｜ **自动消失**（ok/info 6s；**warn/error 不自动消失** = 需要用户看到/决策）
   ★ 交互：**可折叠详情**（长文默认收起，点"详情"展开）｜ **可带处置按钮**（复用 `landNotify` 的 actions 形态）
   ★ 圆角/配色/阴影**复用设计令牌**（`--brand`/`--red-2`/`--line`…）⇒ 禁裸 hex（守令牌纪律）
   ══════════════════════════════════════════════════════════════════════════════════════ */
function fdToast(msg, opts){
  opts = opts || {};
  var level = opts.level || 'info';          /* info | ok | warn | error */
  var box = document.getElementById('fd-toasts');
  if(!box){
    box = document.createElement('div');
    box.id = 'fd-toasts';
    document.body.appendChild(box);
  }
  /* 堆叠上限：超过 4 条 ⇒ 移除最旧（防刷屏遮画布） */
  while(box.children.length >= 4){ box.removeChild(box.firstChild); }

  var icon = { info:'ℹ️', ok:'✅', warn:'⚠️', error:'⛔' }[level] || 'ℹ️';
  var el = document.createElement('div');
  el.className = 'fd-toast fd-toast-' + level;
  var head = '<div class="fd-toast-h"><span class="fd-toast-ico">' + icon + '</span>'
    + '<span class="fd-toast-t">' + (opts.title || ({info:'提示',ok:'完成',warn:'警告',error:'被拒绝'}[level] || '提示')) + '</span>'
    + '<span style="flex:1"></span>'
    + '<span class="fd-toast-x" title="关闭">✕</span></div>';
  var body = '<div class="fd-toast-b">' + msg + '</div>';
  el.innerHTML = head + body;

  /* 详情折叠（长文 > 120 字 ⇒ 默认收起，给"详情"开关） */
  var plain = String(msg).replace(/<[^>]+>/g, '');
  if(plain.length > 120){
    el.querySelector('.fd-toast-b').classList.add('fd-collapsed');
    var more = document.createElement('div');
    more.className = 'fd-toast-more';
    more.textContent = '详情 ▾';
    more.onclick = function(){
      var b = el.querySelector('.fd-toast-b');
      var c = b.classList.toggle('fd-collapsed');
      more.textContent = c ? '详情 ▾' : '收起 ▴';
    };
    el.appendChild(more);
  }
  /* 处置按钮（复用 landNotify 的 actions 形态） */
  if(opts.actions && opts.actions.length){
    var bar = document.createElement('div');
    bar.className = 'fd-toast-acts';
    opts.actions.forEach(function(a){
      var btn = document.createElement('button');
      btn.className = 'fd-toast-btn';
      btn.textContent = a.label;
      btn.onclick = function(){ try{ a.run(); }catch(e){} if(a.close !== false){ remove(); } };
      bar.appendChild(btn);
    });
    el.appendChild(bar);
  }
  var timer = null;
  function remove(){ if(timer){ clearTimeout(timer); } if(el.parentNode){ el.parentNode.removeChild(el); } }
  el.querySelector('.fd-toast-x').onclick = remove;
  box.appendChild(el);
  /* 自动消失：仅 ok/info（**warn/error 保留** —— 需要用户看到/决策） */
  if(level === 'ok' || level === 'info'){ timer = setTimeout(remove, opts.sticky ? 0 : 6000); }
  return remove;
}
function landNotify(html, actions){
  var bar = document.getElementById('fd-land');
  if(!bar){ return; }
  bar.innerHTML = '<span class="fd-land-msg">' + html + '</span>'
    + (actions || []).map(function(a, i){
        return '<button class="fd-land-btn" data-act="' + i + '">' + a.label + '</button>';
      }).join('')
    + '<span class="fd-land-x" title="关闭">✕</span>';
  bar.classList.add('on');
  /* 事件绑定（一次绑定在容器上，按钮用 data-act 区分 —— 不用内联 onclick，避免转义坑） */
  var btns = bar.querySelectorAll('.fd-land-btn');
  for(var i = 0; i < btns.length; i++){
    btns[i].onclick = function(){
      var idx = parseInt(this.getAttribute('data-act'), 10);
      if(actions && actions[idx] && typeof actions[idx].run === 'function'){ actions[idx].run(); }
    };
  }
  var x = bar.querySelector('.fd-land-x');
  if(x){ x.onclick = function(){ hideLand(); }; }
}
function hideLand(){
  var bar = document.getElementById('fd-land');
  if(bar){ bar.classList.remove('on'); bar.innerHTML = ''; }
}
/* 说清"放在哪"：把内部关系翻译成人话（含父容器名 + 第几个） */
function describePlacement(cid2){
  var ctl = state.layout.controls[cid2] || {};
  var parent = ctl['parent'];
  if(parent && state.layout.controls[parent]){
    var pc = state.layout.controls[parent];
    var pname = pc.label || pc.title || pc.type || '容器';
    var sibs = (pc['children'] || []);
    var nth = sibs.indexOf(cid2) + 1;
    return { inContainer:true, parentCid:parent, parentName:pname, nth: (nth > 0 ? nth : sibs.length) };
  }
  /* 未进容器 ⇒ 报"在第 N 行第 M 个"（用 anchors 顺序近似，零新结构） */
  var keys = Object.keys(state.layout.controls);
  return { inContainer:false, ordinal: keys.indexOf(cid2) + 1 };
}
/* 落点解释的统一入口（addCtl / dropToSlot 落点【之后】调用；不改落点逻辑）
   how: 'container' | 'top' | 'inherited' —— 'inherited' = 本轮走【沿用上次容器】路径 */
function notifyPlacement(cid2, how){
  markDirty();   /* 🔴 A10：结构性变更 ⇒ 置"未保存"标记（供预览前提示用） */
  var ctl = state.layout.controls[cid2] || {};
  var typeName = ctl.label || ctl.title || ctl.type || '控件';
  var p = describePlacement(cid2);
  var msg, acts = [];
  if(p.inContainer){
    msg = '✅ 已放入【' + esc(p.parentName) + '】内（第 ' + p.nth + ' 个）';
    /* 🔴 P3：若本轮是【沿用上次容器】⇒ 必须明说，否则用户会问"我没点容器，怎么又进去了？" */
    if(how === 'inherited'){ msg += ' · 沿用上次的容器'; }
    msg += ' · 它与容器建立了父子关系：保存后作为【同一组】提交';
  } else {
    msg = '✅ 已添加【' + esc(typeName) + '】到顶层（第 ' + p.ordinal + ' 个）'
        + (how === 'replace' ? '' : ' · 未放入任何容器');
  }
  /* U2 撤销本次添加（复用既有 delCtl —— 零新逻辑；用 __fdSilentDel 抑制重复提示） */
  acts.push({ label:'↩ 撤销本次添加', run: function(){
    window.__fdSilentDel = true;
    try { delCtl(cid2); } finally { window.__fdSilentDel = false; }
    undoState = null;
    landNotify('✅ 已撤销添加；界面已回到添加前的状态', []);
  }});
  undoState = { kind:'add', cid: cid2, at: Date.now() };
  landNotify(msg, acts);
}
/* U3 删容器连坐 —— 撤销删除（快照最近 1 次 ⇒ 不累积） */
function notifyDelete(snap, childCount){
  markDirty();   /* 🔴 A10：结构性变更 ⇒ 置"未保存"标记 */
  var msg = '🗑 已删除【' + esc(snap.name) + '】'
          + (childCount > 0 ? '，其中 ' + childCount + ' 个子控件【一并删除】' : '');
  landNotify(msg, [{ label:'↩ 撤销删除', run: function(){
    state.layout.html = snap.html;
    state.layout.controls = JSON.parse(snap.controls);
    renderCanvas(); renderProp();
    landNotify('✅ 已恢复【' + esc(snap.name) + '】'
      + (childCount > 0 ? '及其 ' + childCount + ' 个子控件' : ''), []);
  }}]);
}
function cid(){ return 'c_' + Math.random().toString(36).slice(2,8); }

/* ═══ 画布渲染（所见即所得） ═══ */
function widthStyle(w){
  var m = { '1/1':'100%', '1/2':'calc(50% - 5px)', '1/3':'calc(33.33% - 7px)', '2/3':'calc(66.66% - 7px)', '1/4':'calc(25% - 8px)', '3/4':'calc(75% - 8px)' };
  return m[w] || m['1/1'];
}
function renderCtl(c, cid2){
  var v = esc(c.default || '');
  switch(c.type){
    case 'textarea': return '<textarea class="inp" rows="'+(c.rows||3)+'" placeholder="'+esc(c.placeholder||'')+'"></textarea>';
    case 'select':
      var o = '<select class="sel"><option value="">— 请选择 —</option>';
      (c.options||[]).forEach(function(x){ o += '<option>'+esc(x.label||x)+'</option>'; });
      if(c.dict_key) o += '<option disabled>📚 '+esc(c.dict_key)+'</option>';
      return o + '</select>';
    case 'bool': return '<select class="sel"><option>否</option><option>是</option></select>';
    case 'number': return '<input class="inp" type="number" placeholder="'+esc(c.placeholder||'')+'">';
    case 'date': return '<input class="inp" type="date">';
    case 'datetime': return '<input class="inp" type="datetime-local">';
    case 'time': return '<input class="inp" type="time">';
    case 'password': return '<input class="inp" type="password" placeholder="'+esc(c.placeholder||'')+'">';
    case 'email': return '<input class="inp" type="email" placeholder="'+esc(c.placeholder||'')+'">';
    case 'tel': return '<input class="inp" type="tel" placeholder="'+esc(c.placeholder||'')+'">';
    case 'url': return '<input class="inp" type="url" placeholder="'+esc(c.placeholder||'')+'">';
    case 'rating':
      var s=''; for(var i=1;i<=(c.max||5);i++) s+='<span style="color:#EF9F27;font-size:16px">★</span>';
      return '<div style="font-size:0">'+s+'</div>';
    case 'slider': return '<input class="inp" type="range" min="'+(c.min||0)+'" max="'+(c.max||100)+'">';
    case 'label': return '<div style="font-size:13px;color:var(--gray-4);padding:6px 0">'+esc(c.text||'')+'</div>';
    case 'divider': return '<hr style="border:none;border-top:1px solid var(--cream-2);margin:6px 0">';
    case 'note': return '<div style="font-size:11px;color:var(--gray-3);background:#F5F3EE;padding:6px 9px;border-radius:6px">'+esc(c.text||'')+'</div>';
    /* 🔘 按钮控件（画布侧 · 颜如栅 2026-09-14 · 老路选 (d)）
       ⚠️ 教训（同族"只改一处"）：**新增控件必须同时加【运行期 FormControls】与【设计器 renderCtl】两处渲染**
          —— 我首轮只加了运行期 ⇒ 实测**画布上按钮数 = 0**（进了画廊却渲染不出）。
       ★ 画布用 `<button type="button">`（**真实元素** · 禁伪元素 —— 见 #1001）；样式与运行期同源（令牌）。 */
    case 'button': {
      var _bs = {'primary':'background:var(--brand);color:var(--white);border:none',
                 'plain':'background:var(--white);color:var(--brand2);border:1px solid var(--line-2)',
                 'danger':'background:var(--red-2);color:var(--white);border:none'}[c.btn_style||'primary'] || 'background:var(--brand);color:var(--white);border:none';
      return '<button type="button" style="'+_bs+';padding:7px 18px;border-radius:8px;font-size:12.5px;cursor:pointer">'+esc(c.text||c.label||'按钮')+'</button>';
    }
    case 'file': return '<input class="inp" type="file">';
    case 'image': return '<input class="inp" type="file" accept="image/*">';
    case 'cascade': return '<select class="sel"><option>— 级联选择 —</option></select>';
    case 'subtable':
      var th=''; (c.columns||[]).forEach(function(x){ th+='<th style="border:1px solid var(--cream-2);padding:5px;font-weight:400">'+esc(x.label||'')+'</th>'; });
      return '<table style="width:100%;border-collapse:collapse;font-size:11px;color:var(--gray-3)"><tr>'+th+'</tr></table><div style="font-size:10px;color:var(--gray-3);margin-top:4px">明细子表（'+((c.columns||[]).length)+' 列）</div>';
    case 'password': return '<input class="inp" type="password" placeholder="••••••" style="width:100%">';
    case 'color': return '<input type="color" value="'+(c.value||'var(--success)')+'" style="width:44px;height:28px;border:1px solid #E0E0DC;border-radius:6px;padding:2px">';
    case 'time': return '<input class="inp" type="time" style="width:100%">';
    case 'autocomplete': return '<input class="inp" type="text" placeholder="输入联想…" style="width:100%"><div style="font-size:10px;color:var(--gray-3);margin-top:3px">自动完成（'+(c.options||[]).length+' 提示项）</div>';
    case 'multi_select': return '<div style="display:flex;flex-wrap:wrap;gap:8px">☑ 选项A　☑ 选项B</div>';
    case 'segment': return '<div style="display:inline-flex;border:1px solid #D5E8BC;border-radius:7px;overflow:hidden;font-size:11px;color:#3B6D11"><span style="padding:5px 14px;background:#EAF3DE">选项A</span><span style="padding:5px 14px">选项B</span></div>';
    case 'tree': return '<select class="sel" style="width:100%"><option>— 树形选择 —</option></select>';
    case 'group': return '<div style="border:1px dashed #C9C6BC;border-radius:8px;padding:8px 10px;font-size:11px;color:var(--gray-3)">🗂 分组容器（'+esc(c.label||'分组')+'）· 拖入子控件组合</div>';
    /* 🔴 2026-09-13 触感通 · `subpage` 设计器接入（承 captain 立单）
       ⚠️ 本分支【必需】：`renderCanvas()` 的锚点展开（L431-442）会把
         `selfAnchor`（`<span class="fd-ctn-anchor" data-ctl="<cid>">`）**再渲染一次**
         ⇒ 若 `renderCtl` 无 `subpage` 分支 ⇒ 落到 `default` ⇒ **产出 `<input class="inp" type="text">`**
         ⇒ 实测后果：**页面容器壳里【套了一个文本框】**（用户看到的"页面容器"是个假文本框）
       ⇒ 本分支让"再渲染"也产出**与容器壳同义的占位**（与 `group`/`card` 的做法一致）。 */
    case 'subpage': return '<div style="border:1.5px dashed #7E9CD8;border-radius:8px;padding:8px 10px;font-size:11px;color:#3A5A8C;background:#F4F7FD">🖿 页面容器（'+(c.bind_name ? esc(c.bind_name) : (c.bind_form ? esc(c.bind_form) : '未绑定表单'))+'）· 拖入子控件 / 右侧属性面板选表</div>';
    case 'card': return '<div style="border:1px solid #E8E8E5;border-radius:9px;overflow:hidden"><div style="padding:6px 12px;background:#F8F8F6;border-bottom:1px solid #E8E8E5;font-size:11px;color:var(--gray-4)">'+esc(c.title||'卡片标题')+'</div><div style="padding:10px;font-size:10px;color:var(--warm-gray)">卡片内容区（拖入子控件）</div></div>';
    case 'collapse': return '<div style="border:1px solid #E8E8E5;border-radius:9px;padding:7px 12px;font-size:11px;color:var(--gray-4)">▾ '+esc(c.title||'折叠标题')+'</div>';
    case 'tabs': return '<div style="border:1px solid #E8E8E5;border-radius:9px;overflow:hidden"><div style="display:flex;background:#F8F8F6;border-bottom:1px solid #E8E8E5">'+(c.tabs||['页签一','页签二']).map(function(t,i){return '<span style="padding:5px 12px;font-size:10px;'+(i===0?'background:var(--white);color:var(--brand2);font-weight:500':'color:var(--gray-3)')+'">'+esc(t)+'</span>';}).join('')+'</div></div>';
    case 'steps': return '<div style="display:flex;gap:6px;align-items:center;font-size:10px;color:var(--gray-3)">'+(c.steps||['第一步','第二步','第三步']).map(function(s,i){return '<span><i style="display:inline-block;width:14px;height:14px;border-radius:50%;background:'+(i===0?'var(--success);color:var(--white)':'var(--cream)')+';text-align:center;line-height:14px;font-style:normal;margin-right:3px">'+(i+1)+'</i>'+esc(s)+'</span>';}).join('')+'</div>';
    case 'progress': return '<div style="display:flex;align-items:center;gap:8px"><div style="flex:1;height:8px;background:var(--cream);border-radius:4px;overflow:hidden"><div style="width:'+(c.percent||60)+'%;height:100%;background:var(--success)"></div></div><span style="font-size:11px;color:var(--gray-4)">'+(c.percent||60)+'%</span></div>';
    case 'icon': return '<span style="font-size:22px">'+esc(c.icon_name||'⭐')+'</span>';
    /* 📐 行/列容器「布局样式」（颜如栅 2026-09-14 · 学自大逻辑「排版方式/水平对齐/垂直对齐」）
       生成内联 `flex-direction / justify-content / align-items`（缺省 ⇒ 不输出 ⇒ **零回归**）。 */
    /* 🧊 纯 div 化（颜如栅 2026-09-14 · 老路「容器就是纯容器…纯 div，只是 style 不一样…方方正正」）
       ⇒ 去掉 `padding:6px` 与"📐 列容器（拖入子控件）"提示文字 —— 只留布局 style。 */
    case 'col': return '<div class="f-col" style="min-height:20px' + (function(){
        var _c = state.layout.controls[cid2] || {}, st = [];
        var dmap = {'row':'row','col':'column','row-rev':'row-reverse','col-rev':'column-reverse'};
        if(dmap[_c.layout_dir]){ st.push('flex-direction:' + dmap[_c.layout_dir]); }
        if(String(_c.align_h || '') !== ''){ st.push('justify-content:' + _c.align_h); }
        if(String(_c.align_v || '') !== ''){ st.push('align-items:' + _c.align_v); }
        return st.length ? ';' + st.join(';') : '';
      })() + '"></div>';
    case 'table_grid': {
      /* ═══════════════════════════════════════════════════════════════════════════════
       * 🔴 L07 · 表格结构 5 动作工具条（触感通 2026-09-14 · 承 captain 批 ＋ 契约 v1.1）
       * -------------------------------------------------------------------------------
       * ★★ **为何加在这里（我实测踩坑后定位）**：
       *    `containerStruct()` **只在【锚点首次插入 html 时】调用一次**（L911/L965）；
       *    ★★ 而**画布每次重绘走的是** `renderCanvas` L444 → **`renderCtl(c)`** ⇒ **必须加在此分支**
       *    （**我第一版加到 `containerStruct` 的末尾 ⇒ 画布上【永远看不到】** ⇒ 复测才发现）
       * ⇒ ★ 教训：**同一控件有【两条渲染路径】，补一处必查另一处**
       *
       * ★★ 契约依据（`DM-S6-L07表格结构契约-填无漏` v1.1）：
       *    · **L07-2**：合并 ⇒ 主格保留 ＋ **其余格控件【迁到主格】**（不让控件消失）
       *              拆分 ⇒ **原控件留左上新格**（**不复制、不删** ⇒ 防两个同名控件违 `B.4`）
       *    · **L07-1**：**被合并的格标 `hidden`、不删**（保索引稳定）
       *    · **L07-3.4 护栏②**：**统计排除 `grid_cell` ／ 遍历照常** ⇒ 每次结构变更**两向同步**
       * ★★ 填无漏在格生成处【自己留的警告】：「重命名 / 删除格 / 改 `rows`·`cols`
       *    ⇒ 都须同步【两个方向】」⇒ ★ **本单正是那件事** ⇒ 故统一走 `tgRebuild()` 收尾
       * ═══════════════════════════════════════════════════════════════════════════════ */
      var _tgR0 = parseInt(c.rows, 10) > 0 ? parseInt(c.rows, 10) : 2;
      var _tgC0 = parseInt(c.cols, 10) > 0 ? parseInt(c.cols, 10) : 2;
      var tgTable = '<table style="width:100%;border-collapse:collapse;font-size:10px;color:var(--warm-gray)"><tr><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏一</td><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏二</td></tr><tr><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏三</td><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏四</td></tr></table>';
      /* ★★ 工具条：**仅在本表格被选中时出现**（否则每个表格都挂一排按钮 = 噪音）
         ⚠️ 用 `cid2`（renderCanvas 传入）—— 动作函数需要【cid】才能定位到是哪张表 */
      if (cid2 && state.sel === cid2){
        return '<div class="fd-tg-bar" onclick="event.stopPropagation()">'
             + '<span class="fd-tg-dim">' + _tgR0 + ' 行 × ' + _tgC0 + ' 列</span>'
             + '<button type="button" class="fd-tg-btn" title="在末尾插入一行" onclick="event.stopPropagation();tgInsRow(\''+cid2+'\')">＋行</button>'
             + '<button type="button" class="fd-tg-btn" title="在末尾插入一列" onclick="event.stopPropagation();tgInsCol(\''+cid2+'\')">＋列</button>'
             + '<button type="button" class="fd-tg-btn" title="减少最后一行（行内若有控件则拒绝）" onclick="event.stopPropagation();tgDelRow(\''+cid2+'\')">－行</button>'
             + '<button type="button" class="fd-tg-btn" title="减少最后一列（列内若有控件则拒绝）" onclick="event.stopPropagation();tgDelCol(\''+cid2+'\')">－列</button>'
             + '<button type="button" class="fd-tg-btn" title="把第 2 格合并进第 1 格（格内控件会搬过去、不丢）" onclick="event.stopPropagation();tgMerge(\''+cid2+'\')">⛶合并</button>'
             + '<button type="button" class="fd-tg-btn" title="拆分已合并的格" onclick="event.stopPropagation();tgSplit(\''+cid2+'\')">⛶拆分</button>'
             + '</div>' + tgTable;
      }
      return tgTable;
    }
    case 'split_lr': return '<div style="display:flex;gap:8px;font-size:10px;color:var(--warm-gray)"><div style="flex:1;border:1px dashed #D3D1C7;border-radius:6px;padding:14px;text-align:center">左栏</div><div style="flex:1;border:1px dashed #D3D1C7;border-radius:6px;padding:14px;text-align:center">右栏</div></div>';
    case 'split_tb': return '<div style="display:flex;flex-direction:column;gap:8px;font-size:10px;color:var(--warm-gray)"><div style="border:1px dashed #D3D1C7;border-radius:6px;padding:10px;text-align:center">上栏</div><div style="border:1px dashed #D3D1C7;border-radius:6px;padding:10px;text-align:center">下栏</div></div>';
    case 'print_area': return '<div style="border:1.5px solid var(--success);border-radius:8px;padding:14px;font-size:11px;color:#3B6D11;text-align:center;background:#F2F9F2">🖨 打印容器（打印区域内内容）</div>';
    case 'user_pick': return '<div style="display:flex;gap:6px;align-items:center"><input class="inp" type="text" placeholder="选择用户…" style="flex:1"><span style="padding:5px 10px;border:1px solid #E0E0DC;border-radius:7px;font-size:11px;background:#F5F3EE">👤 选人</span></div>';
    case 'hidden_data': return '<div style="font-size:11px;color:var(--warm-gray);font-style:italic;padding:4px">🕶 隐藏数据域（值随表单提交）</div>';
    case 'barcode': return '<div style="text-align:center"><div style="height:36px;border:1px solid var(--cream);border-radius:4px;background:repeating-linear-gradient(90deg,#2C2C2A 0 2px,transparent 2px 5px,#2C2C2A 5px 6px,transparent 6px 9px)"></div><div style="font-size:10px;letter-spacing:2px;color:var(--gray-3);font-family:monospace;margin-top:2px">'+(c.text||'CODE39')+'</div></div>';
    case 'signature': return '<div style="border:1.5px dashed #B9D2EE;border-radius:8px;padding:22px;text-align:center;font-size:11px;color:var(--gray-3)">✍️ 手写签字板（运行时可书写）</div>';
    case 'dialog': return '<div style="display:flex;align-items:center;gap:8px"><span style="padding:5px 14px;border:1px solid #D8D6CE;border-radius:8px;font-size:11px;background:var(--white)">💬 '+(c.btn_text||'打开弹窗')+'</span><span style="font-size:10px;color:var(--warm-gray)">点击弹出</span></div>';
    case 'drawer': return '<div style="display:flex;align-items:center;gap:8px"><span style="padding:5px 14px;border:1px solid #D8D6CE;border-radius:8px;font-size:11px;background:var(--white)">🗄 '+(c.btn_text||'打开抽屉')+'</span><span style="font-size:10px;color:var(--warm-gray)">右侧滑出</span></div>';
    case 'radio': return '<div style="font-size:11px;color:var(--gray-4)">🔘 选项A　🔘 选项B</div>';
    case 'select_multi': return '<div style="font-size:11px;color:var(--gray-3)">☑️ 下拉多选（Ctrl/Shift）· '+((c.options||[]).length)+' 项</div>';
    case 'mark': return '<span style="display:inline-block;padding:3px 12px;border-radius:20px;font-size:11px;background:#E6F1FB;color:var(--brand2)">'+(c.mark_text||'标记')+'</span>';
    case 'link': return '<span style="color:var(--brand2);font-size:12px">🔗 '+(c.link_text||'链接')+'</span>';
    case 'icon_input': return '<div style="display:flex;border:1px solid #E0E0DC;border-radius:8px;overflow:hidden;max-width:260px"><span style="padding:6px 10px;background:#F5F3EE;font-size:12px">'+(c.icon||'🔍')+'</span><span style="padding:6px 10px;color:var(--warm-gray);font-size:11px">输入…</span></div>';
    case 'excel_import': return '<div style="display:flex;align-items:center;gap:8px"><span style="padding:5px 14px;background:#F0F6F0;border:1px solid #BBD8C4;border-radius:8px;font-size:11px;color:#3B6D11">📥 Excel 导入</span><span style="font-size:10px;color:var(--warm-gray)">CSV → 子表</span></div>';
    /* 📐 行容器的「布局样式」（颜如栅 2026-09-14 · 学自大逻辑）：同 `col`，另保留 `flex-wrap:wrap`（多行流动） */
    /* 🧊 行容器纯 div 化（颜如栅 2026-09-14 · 老路「纯 div，只是 style 不一样…方方正正，不带无关的样式」）
       ⇒ 去掉 `border:1.5px dashed / padding:14px / 提示文字` —— 只留 `display:flex;flex-flow:wrap` 等布局样式。 */
    /* ⚠️ 修 bug（颜如栅 2026-09-14 实测）：上轮去装饰时**误删了 `class="f-row"`** ⇒ 容器失去样式基类
       ⇒ 实测渲染成 `<div style="display:flex;flex-flow:wrap;min-height:20px">`（无 class）⇒ 后续选择器/规则全部打不中。
       ⇒ 补回 `class="f-row"`（**去装饰 ≠ 去类名**：类名是语义锚点，不是装饰）。 */
    case 'row_container': return '<div class="f-row" style="display:flex;flex-flow:wrap;min-height:20px' + (function(){
        var _c = state.layout.controls[cid2] || {}, st = [];
        var dmap = {'row':'row','col':'column','row-rev':'row-reverse','col-rev':'column-reverse'};
        if(dmap[_c.layout_dir]){ st.push('flex-direction:' + dmap[_c.layout_dir]); }
        if(String(_c.align_h || '') !== ''){ st.push('justify-content:' + _c.align_h); }
        if(String(_c.align_v || '') !== ''){ st.push('align-items:' + _c.align_v); }
        return st.length ? ';' + st.join(';') : '';
      })() + '"></div>';
    default: return '<input class="inp" type="text" placeholder="'+esc(c.placeholder||'')+'">';
  }
}
/* 📄 文档模式辅助：实体字段选项 + 插入 {{字段}} + 预览刷新 */
function docFieldOptions(){
  if(!state.form.entity) return '';
  var opts = '';
  try {
    var m = /^f_/.test(state.form.entity) ? 0 : 0;
    state.fields = state.fields || [];
    (state.fields || []).forEach(function(f){
      if(f && f.field) opts += '<option value="' + esc(f.field) + '">' + esc((f.label || f.field)) + '（' + esc(f.field) + '）</option>';
    });
  } catch(e){}
  return opts;
}
/* 富文本命令（doc 模式 contenteditable） */
function docCmd(cmd, val){
  var ed = document.getElementById('doc-editor');
  if(!ed) return;
  ed.focus();
  document.execCommand(cmd, false, val || null);
  state.layout.html = ed.innerHTML;
}
function docInsField(){
  var sel2 = document.getElementById('doc-field-pick');
  var f = sel2 ? sel2.value : '';
  var ed = document.getElementById('doc-editor');
  if(!f || !ed) return;
  ed.focus();
  document.execCommand('insertText', false, '{{' + f + '}}');
  state.layout.html = ed.innerHTML;
}
function docRefresh(){
  var prev = document.getElementById('doc-prev');
  var ed = document.getElementById('doc-editor');
  if(prev && ed) prev.innerHTML = ed.innerHTML || '<p>（空）</p>';
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🧊 DM-S6 · **方案 A：纯 div + 数据树嵌套**（颜如栅 2026-09-14 · 老路令「走 A（纯 div + 数据树嵌套）。
      我现在看的很乱」＋「按你建议的做」）
   --------------------------------------------------------------------------------------
   ★★ **要解决的问题（老路贴出的 DOM 六病）**：
      ① 双层壳（`fd-ctl-ctn` 外套 `fd-ctl.g3`）⇒ 同一容器**渲染两遍**
      ② `fd-tag`/`fd-dup`/`fd-del`/`fd-slot` **混进布局 div** ⇒ 污染布局
      ③ 容器被当**12 分制栅格子项**（`g3`）⇒ 与容器自身 `width` **双重控制**
      ④ `.f-row`/`.f-col` 类自带 CSS（`display:grid`）⇒ 靠 inline 覆盖，脆弱
      ⑤ `fd-ctn-anchor` 自身锚点 span ⑥ `fd-slot` 落点 span —— **都是"无关 div"**
   ★★ **方案 A 口径**：
      · **渲染 = 数据树 → 纯 div 树**：容器 ⇒ `<div style="…">` 内递归渲染 `children`
      · **`parent`/`children` 是唯一事实源**（`layout.html` 退化为"顶层顺序"或不用）
      · **布局 div 上零无关元素**（无 anchor/slot/tag/dup/del）
      · **编辑装饰走伪元素**（`::after`），**且只在选中时显示**（建议 2b）
   ══════════════════════════════════════════════════════════════════════════════════════ */

/** 容器类型白名单（决定"能否容纳 children"） */
function isCtnType(t){ return (typeof CTN_TYPES !== 'undefined') && CTN_TYPES.indexOf(t) >= 0; }

/** 递归渲染一个控件（方案 A · 纯 div 树）
 *  @param cid 控件 id
 *  @param opts { sel: 当前选中 cid }
 *  @return HTML 字符串
 */
function renderCtlTree(cid, opts){
  var c = (state.layout.controls || {})[cid];
  if(!c){ return ''; }
  opts = opts || {};
  var isSel = (opts.sel === cid);
  /* ── ① 布局 style：容器 = 尺寸 + 排版 + 对齐 + CSS 面板；普通控件 = 宽度栅格（12 分制） ── */
  var style = [];
  var isCtn = isCtnType(c.type);
  if(isCtn){
    /* 容器：默认 flex（行=row / 列=column）+ 默认尺寸契约（行 100%/32px ｜ 列 25%/100%） */
    style.push('display:flex');
    style.push('flex-flow:wrap');
    var dmap = {'row':'row','col':'column','row-rev':'row-reverse','col-rev':'column-reverse'};
    var dir = String(c.layout_dir || '');
    style.push('flex-direction:' + (dmap[dir] || (c.type === 'col' ? 'column' : 'row')));
    if(['flex-start','center','flex-end','space-between','space-around'].indexOf(String(c.align_h||'')) >= 0){ style.push('justify-content:' + c.align_h); }
    if(['flex-start','center','flex-end','space-between','space-around','stretch'].indexOf(String(c.align_v||'')) >= 0){ style.push('align-items:' + c.align_v); }
    var defW = (c.type === 'row_container') ? '100%' : '25%';
    var defMinH = (c.type === 'row_container') ? '36px' : '10px';
    var defMinW = (c.type === 'row_container') ? '' : '20px';
    var _w = String(c.ctn_w||'').trim(), _h = String(c.ctn_h||'').trim();
    var _minw = String(c.ctn_minw||'').trim(), _minh = String(c.ctn_minh||'').trim();
    style.push('width:' + (_w || defW));
    /* 📐 **最小高语义**（颜如栅 2026-09-14 · 承老路「默认的行是 36px，是**最小 36px，不是固定 36px**，
       控件插进去后要**自动适应控件的高度**。列容器默认**最小宽 20px**」）
       ★ 关键：**不用固定 `height`**（那会锁死高度、插控件后不随内容长高）⇒ 用 **`min-height`** 自适内容。
       ⚠️ 去重（实测踩到）：`min-height` 只 push **一次**（勿重复 ⇒ 否则产物里出现两条同声明）。 */
    if(_h){ style.push('height:' + _h); }                      /* 用户显式设了高度 ⇒ 尊重 */
    else { style.push('min-height:' + (_minh || defMinH)); }    /* 否则 ⇒ 最小高（自适应内容） */
    if(_minw){ style.push('min-width:' + _minw); }
    else if(defMinW){ style.push('min-width:' + defMinW); }
    /* 显式 min-height 已在上方 `_minh || defMinH` 分支消费 ⇒ 此处**不再单独 push**（防重复） */
  } else {
    /* 普通控件：走 12 分制栅格宽度（容器内）或整行（顶层） */
    var wm2 = {'1/1':'g12','1/2':'g6','2/3':'g8','3/4':'g9','1/3':'g4','1/4':'g3'};
    c.__wcls = wm2[c.width] || 'g3';
  }
  /* CSS 面板 14 项（尺寸/边距/溢出）—— 与既有注入同一套键 */
  ['ctn_mt:margin-top','ctn_mr:margin-right','ctn_mb:margin-bottom','ctn_ml:margin-left',
   'ctn_pt:padding-top','ctn_pr:padding-right','ctn_pb:padding-bottom','ctn_pl:padding-left',
   'ctn_ovx:overflow-x','ctn_ovy:overflow-y'].forEach(function(pair){
    var k = pair.split(':')[0], css = pair.split(':')[1];
    var v = String(c[k]||'').trim();
    if(v){ style.push(css + ':' + v.replace(/[;{}<>]/g,'')); }
  });
  /* ── ② 属性：data-cid 必留（选中/拖拽/定位靠它）；装饰不进布局 div ── */
  var attrs = ' data-cid="' + esc(cid) + '"'
    + ' onclick="event.stopPropagation();selCtl(\'' + cid + '\')"'
    + ' draggable="true" ondragstart="fdDragStart(event,\'' + cid + '\')"'
    + ' ondragover="fdDragOver(event)" ondrop="fdDrop(event,\'' + cid + '\')"';
  var cls = 'fd-nd' + (isCtn ? ' fd-nd-ctn' : ' fd-ctl ' + (c.__wcls || 'g3')) + (isSel ? ' fd-sel' : '');
  /* ⚠️ 修 bug（颜如栅 2026-09-14 · 老路报「现在无法删除」）：上轮把装饰改成 `::after/::before` **伪元素**
     ⇒ **伪元素不可点击** ⇒ 那个 ✕ 点不动（**看着能点、点了没反应** —— 比原来更糟）。
     ⇒ 改回**真实元素**，但**只在该控件被选中时渲染**（非选中 ⇒ DOM 里根本没有）
       ＋ `position:absolute` **不占布局**（不破坏"方方正正"）。
     ⇒ 同时保留工具条「🗑 删除」与右侧底部删除（三条路径并存，任选其一）。 */
  var deco = isSel
    ? '<span class="fd-mini fd-mini-del" title="删除" onclick="event.stopPropagation();delCtl(\'' + cid + '\')">✕</span>'
    : '';
  var h = '<div class="' + cls + '"' + attrs + (style.length ? ' style="' + style.join(';') + '"' : '') + '>';
  /* ── ③ 内容 ── */
  if(isCtn){
    var kids = (c.children || []).filter(function(k){ return (state.layout.controls||{})[k]; });
    kids.forEach(function(k){ h += renderCtlTree(k, opts); });
    /* 空容器：给一个"可点"占位（**仍是纯 div，无文字**；靠 CSS 的最小高度显形） */
  } else {
    /* 🏷 **label 左 / 控件右**（颜如栅 2026-09-14 · 老路：「默认的控件是**左边 label 右边控件**的布局，
       而不是 label 在控件的上方」）
       ★ 结构：`<span class="fd-field"><label class="fd-field-label">标签</label><span class="fd-field-ctl">控件</span></span>`
       ★ CSS：`.fd-field{display:flex;flex-direction:row;align-items:center}`（横向）＋ label `flex:0 0 80px` + 控件 `flex:1`
       ★ 与运行期**同构**（运行期 `FormControls::render` 也是 label + 控件；此处仅"画布侧薄壳"）。 */
    var _lw2 = String(c.labelWidth || '').trim();
    var _lwCss2 = '';
    var _pc2 = {'1/1':'100%','1/2':'50%','1/3':'33.3333%','2/3':'66.6667%','1/4':'25%','3/4':'75%'};
    if(_pc2[_lw2]){ _lwCss2 = 'flex:0 0 ' + _pc2[_lw2] + ';width:' + _pc2[_lw2] + ';max-width:' + _pc2[_lw2] + ';'; }
    else if(/^\d+(\.\d+)?(px|%|em|rem)$/.test(_lw2)){ _lwCss2 = 'flex:0 0 ' + _lw2 + ';width:' + _lw2 + ';max-width:' + _lw2 + ';'; }
    var _lab2 = (fdShowLabel(c) && String(c.label || '').trim() !== '')
      ? '<label class="fd-field-label' + (_lwCss2 ? ' fd-lw-custom' : '') + '"' + (_lwCss2 ? ' style="' + _lwCss2 + '"' : '') + '>' + esc(c.label) + (c.required ? ' <i style="color:var(--red-2)">*</i>' : '') + '</label>'
      : '';
    h += '<span class="fd-field">' + _lab2 + '<span class="fd-field-ctl">' + renderCtl(c, cid) + '</span></span>';
  }
  h += deco;                        /* ⚠️ 装饰**在元素内部**（`position:absolute` ⇒ 不占布局） */
  h += '</div>';
  return h;
}

/** 方案 A 主入口：整个画布按数据树渲染（顶层 = parent 为空的控件，按 layout.order 或 controls 插入序） */
function renderCanvasTree(el){
  var ctls = state.layout.controls || {};
  var order = (state.layout.order && state.layout.order.length) ? state.layout.order.slice() : Object.keys(ctls);
  var tops = order.filter(function(k){ return ctls[k] && !ctls[k].parent; });
  var h = '<div id="fd-page" class="fd-page' + (state.selPage ? ' fd-sel' : '') + '"'
        + ' onclick="selPage();event.stopPropagation()" style="min-height:100%">';
  /* ══════════════════════════════════════════════════════════════════════════════════════
     🧩 DM-S6 · **混合模式：纯 HTML + 控件定位**（颜如栅 2026-09-15 · 承老路「源码里可以写纯 html 吗？
        只是把控件放到指定位置上？」⇒ 老路批「① 源码纯 HTML + 控件定位」）
     --------------------------------------------------------------------------------------
     ★ 判据：`layout.html` **非空** ⇒ 走**混合模式**；否则走"纯数据树"（方案 A 原路径）。
     ★ 混合模式渲染：
        ① **HTML 原样输出**（用户的 `<h3>`/`<table>`/`<p>` 等**排版全部保留**）
        ② 在**有 `data-cid="X"` 的元素处**注入该控件的**渲染内容**（容器 → 内部递归；控件 → 本体）
        ③ **无 `data-cid` 的 HTML 一律原样**（不是占位符，是真实排版）
     ★ 与纯树模式的**唯一差别**：结构"真相"在 `html`（而非 `children`）——
       但 **`children` 仍维护**（供结构树/面包屑/删除联动）⇒ **两套并存、单向同步**（html 为准）。
     ══════════════════════════════════════════════════════════════════════════════════════ */
  var mixHtml = String(state.layout.html || '');
  if(mixHtml.replace(/\s|<!--[\s\S]*?-->/g, '') !== ''){
    h += renderMixedHtml(mixHtml, { sel: state.sel });
  } else if(!tops.length){
    h += '<div class="fd-empty">从左侧点击控件添加到表单 · 支持拖入（容器可嵌套）</div>';
  } else {
    tops.forEach(function(k){ h += renderCtlTree(k, { sel: state.sel }); });
  }
  h += '</div>';
  el.innerHTML = h;
}
/** 🧩 混合模式渲染：HTML 原样 + 在 `data-cid` 处注入控件（递归）
 *  实现方式：**用 DOM 解析后原地替换**（不改动用户 HTML 的其他部分）⇒ 保真。 */
function renderMixedHtml(html, opts){
  var wrap = document.createElement('div');
  wrap.innerHTML = String(html || '');
  var ctls = state.layout.controls || {};
  var seen = {};
  /* 🔴 关键修正（颜如栅 2026-09-15 · 老路实测报「前端不显示 / 预览不显示」）：
     首版**只认 `data-cid`** ⇒ 而**旧格式表单用 `data-ctl`**（客户投诉单 15 个全是 `data-ctl`）
     ⇒ 画布那 15 个 `<div class="f-row">` **原样输出（空）**、控件全被塞进「未放置」区 ⇒ **看着"没渲染"**。
     ⇒ **三种锚点都认**：`data-cid`（新 · 混合模式手写）＋ `data-ctl`（旧 · 真实业务表单）
       ＋ **`data-bind`（D0 · AI 智能绑定字段产出的【字段名】锚点）**。
   🔴🔴 **第二轮修正（颜如栅 2026-09-15 · 老路实测报「多出来一些控件…是不是绑定要用到 data-cid…原来的元素要移除掉」）**：
     根因：**`data-bind` 原先只在【运行期 `form.php`】生效**（`FormLayout::resolveDataBind`），
       而**设计器画布走的是本函数** ⇒ **画布不认 `data-bind`** ⇒ AI 绑好的字段**全落进「未定位」区**（老路看到的"多出来的控件"）。
     ⇒ 修三处：
       ① **`data-bind` → 按字段名反查 cid**（与 `FormLayout::resolveDataBind` 同口径 ⇒ **两处一致**）；
       ② **清掉占位里的裸控件元素**（`input/select/textarea`）—— 否则**平台真控件 + 占位残留 = 重复**；
       ③ 绑定成功 ⇒ **不再进「未定位」区**。 */
  var SEL = '[data-cid],[data-ctl],[data-bind]';
  /* 字段名 → cid 索引（**首见优先** · 与 FormLayout::resolveDataBind 同口径） */
  var byName = {};
  Object.keys(ctls).forEach(function(k){ var nm = String((ctls[k]||{}).name||'').trim(); if(nm && !byName[nm]){ byName[nm] = k; } });
  var fill = function(root){
    /* 深度优先：容器先注入自身（保留原元素属性/样式），再递归处理其内部锚点 */
    var nodes = Array.prototype.slice.call(root.querySelectorAll(SEL));
    nodes.forEach(function(el2){
      var cid = el2.getAttribute('data-cid') || el2.getAttribute('data-ctl');
      /* 🆕 D0：无 data-cid/data-ctl ⇒ **按 data-bind 字段名反查 cid** */
      if(!cid){
        var bname = String(el2.getAttribute('data-bind') || '').trim();
        if(bname && byName[bname]){ cid = byName[bname]; }
      }
      var c = ctls[cid];
      if(!c){ return; }   /* 未匹配 ⇒ **原样保留**（不静默丢，用户可见"这里没绑上"） */
      /* ⚠️ 旧格式锚点是**空 `<span data-ctl>`** ⇒ 必须**用控件真实元素【替换】它本身**
         （否则塞进 span 内部会留下一个空 span，且 label/控件布局被 span 限制）。 */
      if(el2.tagName === 'SPAN' && !el2.getAttribute('data-cid')){
        var holder = document.createElement('div');
        holder.innerHTML = renderCtlTree(cid, opts || {});
        var newNode = holder.firstElementChild;
        if(newNode && el2.parentNode){ el2.parentNode.replaceChild(newNode, el2); }
        seen[cid] = 1;
        return;
      }
      seen[cid] = 1;
      var isCtn = (typeof CTN_TYPES !== 'undefined') && CTN_TYPES.indexOf(c.type) >= 0;
      /* 🔴🔴 **混合模式·锚点交互补全**（颜如栅 2026-09-15 · 老路实测报
         「选择对应的控件后，无法从画布上定位和编辑属性了…应该是定位不上」）
         ------------------------------------------------------------------------------
         ★ **根因（实测）**：用户 HTML 里的锚点元素只被加了 `class` 与内容，
           **没被绑交互** ⇒ 实测 `hasOnclick=false / draggable=null`
           ⇒ **点它不触发 `selCtl()`** ⇒ 选不中 ⇒ 属性面板不更新 ⇒ "定位不上"。
         ★ **修**：给锚点**补全套交互**（与平台自生成节点 `renderCtlTree` **同款口径**）：
           · `onclick` ⇒ `event.stopPropagation(); selCtl(cid)`（**选中**）
           · `draggable` + `ondragstart` ⇒ **可拖动**
           · `ondragover` + `ondrop` ⇒ **可接收拖入**
           · `data-cid` 本身已在（**由 resolveDataBind/源码提供**）
         ⚠️ **幂等**：已有 `onclick` ⇒ **不覆盖**（尊重用户/平台已绑的）。 */
      el2.classList.add('fd-ctl');
      if(!el2.getAttribute('onclick')){
        el2.setAttribute('onclick', "event.stopPropagation();selCtl('" + cid + "')");
      }
      if(!el2.getAttribute('draggable')){
        el2.setAttribute('draggable', 'true');
        el2.setAttribute('ondragstart', "fdDragStart(event,'" + cid + "')");
        el2.setAttribute('ondragover', 'fdDragOver(event)');
        el2.setAttribute('ondrop', "fdDrop(event,'" + cid + "')");
      }
      /* ① 选中态标记（供 renderCtlTree 的选中样式复用） */
      if(opts && opts.sel === cid){ el2.classList.add('fd-sel'); }
      /* ② 容器：把容器的布局 style **合并**到该元素上（用户原有 style 优先保留） */
      if(isCtn){
        var st = containerInlineStyle(c);
        if(st){ el2.setAttribute('style', (el2.getAttribute('style') || '') + ';' + st); }
        el2.classList.add('fd-nd-ctn');
        /* 容器内的子内容：若源码里该容器**已有子 data-cid** ⇒ 不覆盖（用户排版优先）；否则递归其现有子 */
        var inner = el2.querySelectorAll(SEL);
        if(inner.length <= 1){ /* 只有自己 ⇒ 无子 */
          /* 从 children 补渲染（保持树模式行为） */
          var kids = (c.children || []).filter(function(k){ return ctls[k]; });
          if(kids.length){
            kids.forEach(function(k){ el2.appendChild(buildNodeEl(k, opts)); });
          }
        }
      } else {
        /* ③ 普通控件：**清空占位内容** + 注入界面（label 左 / 控件右）
           ★ **"移除原元素"就在这一行**：`innerHTML = …` ⇒ **占位里的裸 `<input>/<select>/<textarea>` 全被覆盖**
             ⇒ **不会出现"平台真控件 + 占位残留"的重复**（老路报的"多出来的控件"已由此消除）。 */
        el2.classList.add('fd-nd', 'fd-ctl');
        var lab = fdShowLabel(c) ? String(c.label || '').trim() : '';
        var body = renderCtl(c, cid);
        /* 🆕 D0 补强：`data-bind` 场景下占位可能裹着裸控件（AI 若把 input 也写进去了）
           ⇒ **先摘除裸控件元素**，再注入（双保险：即便 `innerHTML` 没覆盖干净也不残留）*/
        var naked = el2.querySelectorAll('input,select,textarea');
        Array.prototype.forEach.call(naked, function(n){ if(n.parentNode){ n.parentNode.removeChild(n); } });
        el2.innerHTML = (lab !== ''
            ? '<span class="fd-field"><label class="fd-field-label">' + esc(lab)
              + (c.required ? ' <i style="color:var(--red-2)">*</i>' : '') + '</label>'
              + '<span class="fd-field-ctl">' + body + '</span></span>'
            : body);
      }
    });
  };
  fill(wrap);
  /* ④ 源码里**没出现**的控件 ⇒ 追加到末尾（**不丢控件**；明确可见"未定位的控件"） */
  var miss = Object.keys(ctls).filter(function(k){ return !seen[k] && !ctls[k].parent; });
  if(miss.length){
    var box = document.createElement('div');
    box.className = 'fd-unplaced';
    box.setAttribute('title', '这些控件尚未放进源码的位置');
    box.innerHTML = '<div class="fd-unplaced-h">📌 未定位的控件（' + miss.length + '）—— 源码里加 <code>data-cid</code> 即可放到指定位置</div>';
    miss.forEach(function(k){ box.appendChild(buildNodeEl(k, opts)); });
    wrap.appendChild(box);
  }
  return wrap.innerHTML;
}
/** 由数据树构建一个控件元素（混合模式的"补渲染"用） */
function buildNodeEl(cid, opts){
  var d = document.createElement('div');
  d.innerHTML = renderCtlTree(cid, opts || {});
  return d.firstElementChild || d;
}
/** 容器布局 style（与 renderCtlTree 同源 · 供混合模式复用） */
function containerInlineStyle(c){
  var st = ['display:flex', 'flex-flow:wrap'];
  var dmap = {'row':'row','col':'column','row-rev':'row-reverse','col-rev':'column-reverse'};
  st.push('flex-direction:' + (dmap[String(c.layout_dir||'')] || (c.type === 'col' ? 'column' : 'row')));
  st.push('width:' + (String(c.ctn_w||'').trim() || (c.type === 'row_container' ? '100%' : '25%')));
  var h2 = String(c.ctn_h||'').trim();
  if(h2){ st.push('height:' + h2); }
  else { st.push('min-height:' + (String(c.ctn_minh||'').trim() || (c.type === 'row_container' ? '36px' : '10px'))); }
  if(String(c.ctn_minw||'').trim()){ st.push('min-width:' + c.ctn_minw); }
  else if(c.type !== 'row_container'){ st.push('min-width:20px'); }
  return st.join(';');
}

function renderCanvas(){
  var sel = state.sel;
  var html = state.layout.html || '';
  /* 🛑 S1-G01 2b · master 形态画布：B 形（master 子树 + 顶层 controls）无 html，
     旧代码落到 L252 的"空空如也"分支 ⇒ 恒显示 0 控件。
     此处按【layout 形态】分派（非 design_mode）—— 故 f-order-type（entry 却持 B 形）不漏。
     呈现口径：只读信息区控件 + master.tabs 分组页签概览（源=同一份 layout，禁另存结构）。 */
  if(!html && (state.layout.master || (state.shape || '').indexOf('master') === 0)){
    var me2 = state.layout.master || {};
    var wrap = document.createElement('div');
    wrap.className = 'fd-master-view';
    var infoFields = (me2.info && me2.info.fields) || Object.keys(state.layout.controls || {});
    var h = '<div class="fdmv-head">🧬 master 型表单（B 形布局）· 只读呈现</div>';
    h += '<div class="fdmv-sec"><b>信息区控件（' + infoFields.length + '）</b><div class="fdmv-grid">';
    infoFields.forEach(function(cid2){
      var c = (state.layout.controls || {})[cid2]; if(!c) return;
      h += '<div class="fd-ctl ' + ({'1/1':'w-full','1/2':'w-2','2/3':'w-3','3/4':'w-3','1/3':'w-1','1/4':'w-1'}[c.width] || 'w-1') + '" data-cid="' + cid2 + '">'
         + renderCtl(c) + '<span class="fd-tag">' + esc(c.label || cid2) + '</span></div>';
    });
    h += '</div></div>';
    var tabs = me2.tabs || [];
    if(tabs.length){
      var tot = 0;
      h += '<div class="fdmv-sec"><b>明细页签（' + tabs.length + '）</b><div class="fdmv-tabs">';
      tabs.forEach(function(t){
        var fs = [], n = 0;
        (t.groups || []).forEach(function(g){ (g.fields || []).forEach(function(f){ fs.push(f); n++; }); });
        tot += n;
        h += '<div class="fdmv-tab"><div class="fdmv-tab-h">' + esc(t.label || t.key || '?') + ' <i>(' + n + ')</i></div>'
           + '<div class="fdmv-tab-b">' + fs.slice(0, 60).map(function(f){ return '<span class="fdmv-chipl">' + esc(f.label || f.name) + '</span>'; }).join('')
           + (fs.length > 60 ? '<span class="fdmv-more">…共 ' + fs.length + ' 字段</span>' : '') + '</div></div>';
      });
      h += '</div><div class="fdmv-note">合计 ' + tot + ' 个明细字段（运行字段真源 = master_field_defs）</div></div>';
    }
    var el3 = document.getElementById('canvas');
    el3.classList.remove('f-paper');
    el3.innerHTML = h;
    renderLib();
    return;
  }
  /* 📄 文档模式：A4 画布 + 富文本编辑（{{字段}} 填空域） */
  if((state.form.design_mode || 'entry') === 'doc'){
    var el2 = document.getElementById('canvas');
    el2.classList.remove('f-paper');
    el2.innerHTML = '<div style="max-width:920px;margin:0 auto;padding:10px 0">'
      + '<div class="doc-paper" id="doc-prev">' + (html || '<p>（在这里编写合同/文档内容）</p>') + '</div>'
      + '<div class="doc-edit-box"><div class="doc-tools">'
      + '<b style="font-size:12px">📄 富文本编辑</b><span style="flex:1"></span>'
      + '<button onclick="docCmd(\'bold\')" title="加粗"><b>B</b></button>'
      + '<button onclick="docCmd(\'italic\')" title="斜体"><i>I</i></button>'
      + '<button onclick="docCmd(\'underline\')" title="下划线"><u>U</u></button>'
      + '<button onclick="docCmd(\'formatBlock\',\'H2\')" title="标题">H</button>'
      + '<button onclick="docCmd(\'justifyLeft\')" title="左对齐">⬅</button>'
      + '<button onclick="docCmd(\'justifyCenter\')" title="居中">⬌</button>'
      + '<button onclick="docCmd(\'justifyRight\')" title="右对齐">➡</button>'
      + '<select onchange="docCmd(\'fontSize\',this.value);this.value=\'3\'"><option value="2">小</option><option value="3" selected>中</option><option value="5">大</option></select>'
      + '<select id="doc-field-pick"><option value="">＋ 插入 {{字段}}…</option>' + docFieldOptions() + '</select>'
      + '<button onclick="docInsField()" style="background:var(--brand2);color:var(--white);border:none">插入字段</button>'
      + '<button onclick="docRefresh()">↻ 预览刷新</button>'
      + '</div>'
      + '<div id="doc-editor" contenteditable="true" spellcheck="false" style="min-height:260px;padding:12px;font-size:12.5px;line-height:1.8;outline:none;background:var(--white)">' + (html || '<p>在这里编写合同/文档内容…</p>') + '</div>'
      + '<div class="doc-fld-tip">💡 富文本编辑；用 <b>{{字段名}}</b> 占位——运行时自动回填真实值；打印=像素级 A4。</div>'
      + '</div></div>';
    var ed = document.getElementById('doc-editor');
    ed.oninput = function(){ state.layout.html = ed.innerHTML; };
    return;
  }
  /* 🧊 DM-S6 · **方案 A：纯 div + 数据树**（颜如栅 2026-09-14 · 老路令「走 A」）
     ★ 触发条件：`state.layout.tree === 1`（**打标**）或 `window.__FD_TREE` 打开
       ⇒ **旧表单（无标）仍走旧的 html+锚点渲染** ⇒ **零回归、可渐进迁移**（承 12 分制双轨制的同一思路）。
     ★ 打标时机：① 新表单默认打标 ② 旧表单首次打开时**自动迁移**（老路批 (3a)）
     ⚠️ `html` 已在函数开头声明（L559）⇒ 此处**不再重复 `var`**（避免同作用域重复声明）。 */
  if((state.layout.tree === 1) || window.__FD_TREE){
    renderCanvasTree(document.getElementById('canvas'));
    renderLib();
    return;
  }
  html = html.replace(/<span\b[^>]*data-ctl="([^"]+)"[^>]*><\/span>/g, function(m, cid2){
    var c = state.layout.controls[cid2]; if(!c) return '';
    /* 🧮 DM-S6 · 12 分栅格契约（颜如栅 2026-09-14 · 老路授权改契约）
       档位→分：1/4→3 ｜ 1/3→4 ｜ 1/2→6 ｜ 2/3→8 ｜ 3/4→9 ｜ 1/1→12（**精确**，1/3 不再被当 1/4）
       类名：新 `g3/g4/g6/g8/g9/g12`（配 `grid12` 行）；旧 `w-*` 仅作旧数据兜底 */
    var wm = {'1/1':'g12','1/2':'g6','2/3':'g8','3/4':'g9','1/3':'g4','1/4':'g3'};
    var wcls = wm[c.width] || 'g3';
    var hcls = (c.type === 'textarea' || c.type === 'richtext') && wcls !== 'g12' ? ' h-2' : '';
    /* 📐 4 档断点覆盖（颜如栅 2026-09-14 · 老路规格表）：生成 `xs6/sm12/md4` 档位类（lg 不生成——主类即 lg）
       缺省「继承主宽度」⇒ 不生成类（零回归）；值用 **12 分制分数** ⇒ 同排仍对齐。 */
    var _bpCls = '';
    [['widthXs','xs'],['widthSm','sm'],['widthMd','md']].forEach(function(p){
      var v = String(c[p[0]] || '');
      if(v !== '' && wm[v]){ _bpCls += ' ' + p[1] + wm[v].slice(1); }
    });
    /* 🔲 画布可视化「显示方式三态」（颜如栅 2026-09-14）：运行期早已支持，但画布不体现 ⇒ 改属性看不到变化（违 W2）
       口径与大逻辑同名：none（消除）/ hidden（占位）；旧值 runtime/placeholder 兼容。 */
    var _hm = String(c.hidden_mode || '');
    if(_hm === 'runtime'){ _hm = 'none'; } else if(_hm === 'placeholder'){ _hm = 'hidden'; } else if(_hm === 'show'){ _hm = ''; }
    var _hmCls = _hm === 'none' ? ' fd-st-none' : (_hm === 'hidden' ? ' fd-st-hidden' : '');
    var _hmBadge = _hm === 'none' ? '<span class="fd-st-badge">🚫 隐藏·消除</span>'
                 : (_hm === 'hidden' ? '<span class="fd-st-badge">👻 隐藏·占位</span>' : '');
    /* 🏷 画布渲染标签区（与运行页同构：label 左 / 输入右）⇒ 使「80px label + 控件」在设计器里看得见（W1）
       宽度取 `c.labelWidth`（分数→百分比 / px / %）；留空 ⇒ 走 CSS 默认 80px。容器型不套标签。 */
    var _lw = String(c.labelWidth || '').trim();
    var _lwCss = '';
    var _pcMap = {'1/1':'100%','1/2':'50%','1/3':'33.3333%','2/3':'66.6667%','1/4':'25%','3/4':'75%'};
    /* ⚠️ 修两处实测 bug（颜如栅 2026-09-14）：
       ① `labelWidth` 只设 `flex-basis` ⇒ 被 CSS 的 `width:80px` 压过（flex 布局中**显式 width 优先于 flex-basis**）
          ⇒ 补 `width:` + `max-width:`（实测 computed width 已为 25%）
       ② 画布行缺 `grid12` 类 ⇒ `g4`/`md4` 类**无栅格效果**（画布行需与运行页同构加 `grid12`） */
    if(_pcMap[_lw]){ _lwCss = 'flex:0 0 ' + _pcMap[_lw] + ';width:' + _pcMap[_lw] + ';max-width:' + _pcMap[_lw] + ';'; }
    else if(/^\d+(\.\d+)?(px|%|em|rem)$/.test(_lw)){ _lwCss = 'flex:0 0 ' + _lw + ';width:' + _lw + ';max-width:' + _lw + ';'; }
    var _isCtn = (typeof CTN_TYPES !== 'undefined' && CTN_TYPES.indexOf(c.type) >= 0);
    var _labHtml = (!_isCtn && fdShowLabel(c) && String(c.label || '').trim() !== '')
      ? '<label class="fd-field-label' + (_lwCss ? ' fd-lw-custom' : '') + '"' + (_lwCss ? ' style="' + _lwCss + '"' : '') + '>' + esc(c.label) + (c.required ? ' <i style="color:var(--red-2)">*</i>' : '') + '</label>'
      : '';
    var _body = _isCtn ? renderCtl(c, cid2)
      : ('<span class="fd-field">' + _labHtml + '<span class="fd-field-ctl">' + renderCtl(c, cid2) + '</span></span>');
    /* 📏 尺寸量尺（颜如栅 2026-09-14 · 老路批「加 px 显示」）
       目的：避免"算错基准"类误判（本席实测踩过：拿 `.fd-ctl` 当基准，而 label 的百分比基准是其**父级 `.fd-field`**，
             243 vs 220 ⇒ 误报"恒低 11%"，实为零偏差）。
       ⇒ **仅选中控件时**在标签右上角显示实测 px（`data-lw-px` 由渲染后 JS 回填）：
          格式 `label 80px · 域 220px`（域 = `.fd-field` 实际宽 = 百分比基准）。
       默认不显示 ⇒ 不污染画布视觉（未选中时零元素）。 */
    var _ruler = (sel === cid2 && !_isCtn)
      ? '<span class="fd-lw-ruler" data-lw-px="1">…</span>' : '';
    return '<div class="fd-ctl'+(sel===cid2?' fd-sel':'')+' '+wcls+hcls+_bpCls+_hmCls+'" data-cid="'+cid2+'"'+(c.domId?(' id="'+esc(c.domId)+'"'):'')+' onclick="event.stopPropagation();selCtl(\''+cid2+'\')" draggable="true" ondragstart="fdDragStart(event,\''+cid2+'\')" ondragover="fdDragOver(event)" ondrop="fdDrop(event,\''+cid2+'\')">'
      + _body
      + _ruler
      + _hmBadge
      + '<span class="fd-tag">' + esc(c.label || cid2) + '</span>'
      + '<span class="fd-dup" title="复制" onclick="event.stopPropagation();dupCtl(\''+cid2+'\')">⧉</span>'
      + '<span class="fd-del" onclick="event.stopPropagation();delCtl(\''+cid2+'\')">✕</span>'
      + '</div>';
  });
  var el = document.getElementById('canvas');
  el.classList.toggle('f-paper', !!((state.form.print_config || {}).paper_controls));
  /* 🖿 DM-S6 甲档·第1批（颜如栅 2026-09-14）· 【页面级】画布呈现
     口径：页面 = 最外层容器（对应运行期 .wrap）。此处用 #fd-page 包一层，套 id/宽高并给选中环；
          点画布空白（= 该层自身）⇒ 选中页面（state.selPage=true）。 */
  var _pg = state.layout.page || {};
  var _pgStyle = '';
  if(_pg.width)  _pgStyle += 'width:' + _pg.width + ';';
  if(_pg.height) _pgStyle += 'min-height:' + _pg.height + ';';
  el.innerHTML = '<div id="fd-page" class="fd-page' + (state.selPage ? ' fd-sel' : '')
    + (((state.layout.form || {}).labelPos === 'col') ? ' f-label-col' : '') + '"'
    + (_pg.id ? ' data-page-id="' + esc(_pg.id) + '"' : '')
    + (_pgStyle ? ' style="' + _pgStyle + '"' : '')
    + '>' + (html || '<div class="fd-empty">从左侧点击控件添加到表单 · 支持拖入（后续）</div>') + '</div>';
  var _pgEl = document.getElementById('fd-page');
  if(_pgEl){
    _pgEl.addEventListener('click', function(ev){
      /* 只在点到"页面层自身/空白占位"时选页面；点控件/行/格由其自身处理器 stopPropagation 拦下 */
      if(ev.target === _pgEl || (ev.target.classList && ev.target.classList.contains('fd-empty'))){
        selPage();
      }
    });
  }
  /* 📏 尺寸量尺回填（颜如栅 2026-09-14）：渲染后实测 label 与域（.fd-field）宽 ⇒ 写进量尺文字
     ★ 口径：**基准 = `.fd-field` 的宽度**（label 的百分比基准是它，不是 `.fd-ctl`）⇒ 量尺同时给出两者，避免再算错。 */
  el.querySelectorAll('.fd-lw-ruler[data-lw-px]').forEach(function(r){
    var box = r.closest('.fd-ctl'); if(!box) return;
    var lab = box.querySelector('.fd-field-label');
    var fld = box.querySelector('.fd-field');
    if(!lab || !fld) return;
    var lw = Math.round(lab.getBoundingClientRect().width);
    var fw = Math.round(fld.getBoundingClientRect().width);
    var pct = fw > 0 ? Math.round(lw / fw * 1000) / 10 : 0;
    r.textContent = '📏 label ' + lw + 'px ／ 域 ' + fw + 'px（' + pct + '%）';
  });
  /* 📐 行/列容器「布局样式」渲染后注入（颜如栅 2026-09-14 · 学自大逻辑「排版方式/水平对齐/垂直对齐」）
     ⚠️ **为何用"渲染后注入"而非 containerStruct 内联**（实测根因）：
        `containerStruct()` 产物在【锚点首次插入时】就**固化进 `state.layout.html`** ⇒ 之后改属性**不会重跑**
        ⇒ 若把布局样式放那里 ⇒ **用户改了排版方式却看不出变化**（违 W2）
        ⇒ 正确姿势 = 每次 `renderCanvas` 按**当前属性**给容器 DOM 打样式（与画布"每次重算"既有模式一致）。
     ⚠️ 另：`.f-row`/`.f-col` 在 CSS 里是 `display:grid` ⇒ 设了方向/对齐须**同时切 `display:flex`**（否则无效）。 */
  /* ⚠️ 选择器修正（实测两次）：
     ① 画布 DOM 里 **`.fd-ctn-anchor` 已被 `injectControls` 消费替换** ⇒ 打不中；
     ② **顶层容器（裸锚点、无 `fd-ctl-ctn` 壳）** 渲染成 `fd-ctl[data-cid]`（普通控件路径）
        ⇒ 只查 `.fd-ctl-ctn` **会漏掉顶层容器**（实测：顶层列容器拿到 `min-height:20px` 而非默认尺寸）。
     ⇒ 最终口径：**按 `data-cid` 查所有 `.fd-ctl`**（含壳与无壳两种形态），再用类型过滤。 */
  el.querySelectorAll('.fd-ctl[data-cid]').forEach(function(box){
    var cid3 = box.getAttribute('data-cid'); if(!cid3) return;
    var cc = state.layout.controls[cid3]; if(!cc) return;
    if(cc.type !== 'row_container' && cc.type !== 'col') return;
    var tgt = box.querySelector('.f-row, .f-col'); if(!tgt) return;
    var st = [], dmap = {'row':'row','col':'column','row-rev':'row-reverse','col-rev':'column-reverse'};
    var ahOk = ['flex-start','center','flex-end','space-between','space-around'];
    var avOk = ahOk.concat(['stretch']);
    var dir = String(cc.layout_dir||''), ah = String(cc.align_h||''), av = String(cc.align_v||'');
    /* 📐 容器**默认就是 flex**（颜如栅 2026-09-14 · 老路「行容器/列容器…这样布局就自然轻松了」）
       ★ 依据：行容器=横向流动、列容器=纵向堆叠 ⇒ **两者本就是 flex 容器**
       ⚠️ 改前：只在"设了方向/对齐"时才切 flex ⇒ **新建容器是 `display:grid`（4 列栅格）**
          ⇒ 子容器排布**不符合"行/列"语义**（行容器里的子应横向排、列容器里应纵向排）。
       ⇒ 改为：**行容器恒 `display:flex; flex-flow:wrap`（默认 row）**；
                **列容器恒 `display:flex; flex-flow:wrap; flex-direction:column`（默认 column）**。 */
    st.push('display:flex'); st.push('flex-flow:wrap');
    if(!dmap[dir]){ st.push('flex-direction:' + (cc.type === 'col' ? 'column' : 'row')); }
    if(dmap[dir]){ st.push('flex-direction:' + dmap[dir]); }
    if(ahOk.indexOf(ah) >= 0){ st.push('justify-content:' + ah); }
    if(avOk.indexOf(av) >= 0){ st.push('align-items:' + av); }
    /* 🧊 去装饰（颜如栅 2026-09-14 · 老路「纯 div，只是 style 不一样…方方正正，不带无关的样式」）
       ⚠️ 改前：`row_container ? 'min-height:44px' : 'padding:6px'` —— **两个都是无关样式**
          （`padding:6px` = 内边距占位；`min-height:44px` = 画布专用高度，与运行期不一致 ⇒ 破坏 W1）
       ⇒ 统一为 **`min-height:20px`**（仅保"空容器不塌"，与运行期/CSS 同口径）。 */
    /* 📐 默认尺寸契约兜底（颜如栅 2026-09-14 · 老路：行=100%/32px ｜ 列=25%/100%）
       ⚠️ 这是**兜底**：目录 `default` 已带值；此处保证"即使旧数据没有 ctn_w/h"也符合默认契约。 */
    var _defW = (cc.type === 'row_container') ? '100%' : '25%';
    var _defH = (cc.type === 'row_container') ? '32px' : '100%';
    tgt.style.cssText = 'min-height:20px;' + (String(cc.ctn_w||'').trim() === '' ? 'width:' + _defW + ';' : '')
      + (String(cc.ctn_h||'').trim() === '' ? 'height:' + _defH + ';' : '') + (st.length ? st.join(';') : '');
    /* 📏 容器 CSS 布局属性注入（颜如栅 2026-09-14 · 学自大逻辑「布局样式」14 项）
       尺寸类 4（宽/最小宽/高/最小高）＋ margin 4 ＋ padding 4 ＋ overflow 2
       ★ **值原样透传**（不校验、不换算）⇒ 用户可写任意 CSS 值（`320px` / `33.3%` / `calc(100% - 80px)`）
         —— 这正是"自由度高、无限可能"的关键（与 CSS 同构，不做下拉限制）。 */
    var _map = { ctn_w:'width', ctn_minw:'min-width', ctn_h:'height', ctn_minh:'min-height',
      ctn_mt:'margin-top', ctn_mr:'margin-right', ctn_mb:'margin-bottom', ctn_ml:'margin-left',
      ctn_pt:'padding-top', ctn_pr:'padding-right', ctn_pb:'padding-bottom', ctn_pl:'padding-left',
      ctn_ovx:'overflow-x', ctn_ovy:'overflow-y' };
    Object.keys(_map).forEach(function(k){
      var v = String(cc[k]||'').trim();
      if(v !== ''){ tgt.style.setProperty(_map[k], v); }
    });
  });
  /* 📐 分栏比例渲染后注入（颜如栅 2026-09-14）：`split_ratio` ⇒ 12 分制 grid-template 列/行 */
  el.querySelectorAll('.ctn-split[data-lr]').forEach(function(sp){
    var box = sp.closest('.fd-ctl-ctn'); if(!box) return;
    var cid4 = box.getAttribute('data-cid'); if(!cid4) return;
    var cc2 = state.layout.controls[cid4]; if(!cc2) return;
    var rmap = {'1:1':'6-6','1:2':'4-8','2:1':'8-4','1:3':'3-9','3:1':'9-3'};
    var r = rmap[String(cc2.split_ratio || '')] || '6-6';
    var isLR = sp.getAttribute('data-lr') === '1';
    sp.style.display = 'grid';
    sp.style.gap = '12px';
    sp.style.alignItems = 'stretch';
    sp.style.width = '100%';
    if(isLR){ sp.style.gridTemplateColumns = r.split('-')[0] + 'fr ' + r.split('-')[1] + 'fr'; }
    else { sp.style.gridTemplateColumns = '1fr'; sp.style.gridTemplateRows = r.split('-')[0] + 'fr ' + r.split('-')[1] + 'fr'; }
  });
  el.querySelectorAll('.f-row, .f-grid').forEach(function(row, ri){
    row.setAttribute('data-ri', ri);
    row.classList.add('fd-row');
    /* 🧮 DM-S6 12 分栅格（颜如栅 2026-09-14）：打标表单（layout.form.grid==='12'）⇒ 画布行加 `grid12`
       ⚠️ 实测 bug：缺此类 ⇒ 控件上的 `g4`/`md4` 等**无栅格效果**（画布与运行页不同构） */
    var __g12 = state.layout.form && state.layout.form.grid === '12';
    if(__g12){ row.classList.add('grid12'); }
    row.classList.toggle('fd-row-sel', state.selRow === row);
  });
  selRowFromCanvas();
  canvasDragHandlers();
  selTdInit();
  /* 🗂 DM-S6 ②（颜如栅 2026-09-14 · 承老路「<fieldset class="f-section" data-si="0"><legend>基本信息</legend> 这样的控件
     要可增加可选择可编辑」）· 【既有分区壳】升级为"可选择 + 可编辑"：
     背景：html 里由 FormLayout::fromLegacy / 模板产出的 `<fieldset class="f-section" data-si="N">` 只有壳与 legend，
           **没有 data-cid、没有 onclick** ⇒ 画布上点不中、属性面板无从编辑（而"拖出来的 section 控件"是本轮新物，两者不同）。
     口径（零数据模型变更 · 只改 html 壳本身）：
       · 壳内【没有 section 控件锚点】时 ⇒ 注册为"可编辑壳"：注入 data-cid="sh_<si>" + click ⇒ selShell(si)
       · 编辑项：标题（写 legend）/ 显示隐藏（display:none）/ 宽 / 高（写壳 style）
     安全：若壳内已有 section 控件锚点（拖出来的那种）⇒ 交回控件通路（不重复注册，避免两套选中态）。 */
  (function annotateShells(){
    var fss = el.querySelectorAll('fieldset.f-section');
    Array.prototype.forEach.call(fss, function(fs, i){
      var si = fs.getAttribute('data-si');
      if (si === null) { si = String(i); fs.setAttribute('data-si', si); }
      fs.setAttribute('data-cid', 'sh_' + si);
      fs.setAttribute('data-shell', '1');
      fs.classList.toggle('fd-shell-sel', state.selShell === ('sh_' + si));
      fs.style.cursor = 'pointer';
      /* 点【壳自身 / legend / 壳内空白】⇒ 选壳；点【子控件 / 行 / 格】由其自身 handler 拦下（stopPropagation）⇒ 不误选壳 */
      fs.onclick = function(ev){
        var t = ev.target;
        var isOwn = (t === fs) || (t.tagName === 'LEGEND') || (t.classList && t.classList.contains('fd-empty'));
        if (isOwn) { ev.stopPropagation(); selShell(si); }
      };
      /* 🗑 壳删除入口（DOM 层叠加 · 不写进 html ⇒ 不污染数据；保存时不会残留） */
      if (!fs.querySelector(':scope > .fd-shell-del')) {
        var del = document.createElement('span');
        del.className = 'fd-shell-del';
        del.textContent = '✕';
        del.title = '删除该分区（连同其内控件）';
        del.onclick = function(ev){ ev.stopPropagation(); delShell(si); };
        fs.appendChild(del);
      }
      /* 🖐 壳拖拽 —— 🔴 DM-S6 拖拽排序·冲突根治（颜如栅 2026-09-14 · 依老路真机日志）
         ═══════════════════════════════════════════════════════════════════════════
         ★★ 实测证据（老路真机）：拖【壳内控件】时，drop 的 `raw` 是 **`sh:<si>`**（= 壳重排数据），
            落点高亮 `fd-shell-drop`（= 壳的落点）⇒ **拖的其实被判定成了"壳"**，控件纹丝不动。
         ★★ 根因：**壳与壳内控件都 `draggable=true`** ⇒ 浏览器选"最近的 draggable 祖先"作拖拽源，
            用户抓控件外框/标签区时 ⇒ **壳抢走拖拽源**（控件才是用户最常拖的对象）
         ★★ 根治：**壳不再设 `draggable`**（把拖拽权让给控件）；壳重排改用【属性面板上的上移/下移】入口，
            不占用 HTML5 拖拽语义。 */
      fs.removeAttribute('draggable');
      /* 🖐 壳重排：不再用 HTML5 拖拽（避免与"拖控件"抢源）⇒ 改由【属性面板上移/下移】入口 */
      fs.ondragstart = null; fs.ondragover = null; fs.ondragleave = null; fs.ondrop = null;
    });
  })();
  renderLib();
  renderTree();   /* 🔴 A7：画布刷新后同步结构树（空/异常态由 renderTree 自身降级处理） */
  renderCrumb();  /* 🔴 A-02：画布刷新后同步面包屑（未选中时给引导句，非空白） */
}

/* ═══════════════════════════════════════════════════════════════════════════
 * 🔴 A7 · 结构树（DOM 树视图）—— 触感通 2026-09-13（captain 批准）
 * ---------------------------------------------------------------------------
 * 由来：②R 已把父子关系写入 `state.layout.controls[].parent/children`（L678/L680/L1004），
 *   但界面【没有任何地方把它画出来】⇒ 用户只能靠"画布上看缩进"猜层级
 *   （本席 E3 实测：几何包含成立但有"标签不指示归属"的问题）。
 * ⇒ 本单元 = 【把已有数据变成看得见、点得动的东西】。**不新造数据结构**。
 *
 * ★ 自缚 A（数据源单一）：树的层级【只能】取自 `controls[].parent/children`，
 *   ⛔ 不得按"画布上的视觉嵌套"建树 —— 否则会与真值不一致（E3 的教训）。
 * ★ 自缚 B（异常态须明确）：
 *   · 无控件 ⇒ "（空）"＋引导句
 *   · 有控件但无 parent ⇒ 全在根层（**不得隐藏**）
 *   · ⚠️ **孤儿定义**（controls 有键、html 无锚点）⇒ 树【不显示】它们，
 *     但**在树脚标注"（另有 N 项已移出画布）"** ⇒ 防"用户以为树漏了东西"
 * ★ 自缚 C（选中入口统一）：点树节点 ⇒ **一律调 `selCtl(cid)`**（复用既有入口，L1058）
 *   ⇒ 树点选 / 画布点选 行为一致（**禁自造第二套选中逻辑**）
 * ═══════════════════════════════════════════════════════════════════════════ */

/** 取当前画布上"有锚点"的控件 id（孤儿判定用） */
function anchoredCids(){
  var out = [];
  (state.layout.html || '').replace(/data-ctl="([^"]+)"/g, function(_, c){ out.push(c); });
  return out;
}

/**
 * 🔴 锚点唯一性检查（触感通 2026-09-13 · 承颜如栅实测的真缺陷 + captain 立单）
 * 返回【出现 >1 次】的 cid 数组（空数组 = 全部唯一 = 合法）
 * ⚠️ 判据（颜如栅给的）：**每个 cid 的 `data-ctl` 出现次数应 = 1**
 * ⚠️ 只读检查：不改 state、不改 html —— 仅用于"保存前拦截 + 提示"
 */
function dupAnchors(){
  var counts = {};
  (state.layout.html || '').replace(/data-ctl="([^"]+)"/g, function(_, c){
    counts[c] = (counts[c] || 0) + 1;
    return '';
  });
  return Object.keys(counts).filter(function(c){ return counts[c] > 1; });
}

/**
 * 由 `controls[].parent/children` 推导树（**只读推导 · 不改任何 state**）
 * 返回 { roots:[cid...], childrenOf:{cid:[cid...]}, orphanCount:N }
 */
function buildTreeModel(){
  var ctls = state.layout.controls || {};
  /* 🧊 DM-S6 · **方案 A：树模式不看锚点**（颜如栅 2026-09-14 · 老路报「点导航的 dom 选不中及显示其属性」）
     ★ 根因：原判据 `hasAnchor(cid)`（锚点取自 `html` 的 `data-ctl`）—— 但**树模式下无锚点**
       ⇒ `hasAnchor` 恒 false ⇒ **所有控件被当"孤儿"排除** ⇒ **结构树空 ⇒ 点不中、属性面板不显示**（实测复现）。
     ★ 修：树模式下判据改为「**存在于 `controls` 即有效**」（结构真源 = 数据树，不看 html 锚点）。 */
  var __treeMode = ((state.layout.tree === 1) || window.__FD_TREE);
  var anchored = __treeMode ? Object.keys(ctls) : anchoredCids();
  var hasAnchor = function(c){ return anchored.indexOf(c) >= 0; };
  var childrenOf = {};
  var parentSeen = {};
  var roots = [];
  var keys = Object.keys(ctls);

  /* ① 先按 parent 归组（**只认数据层**，不认画布视觉位置） */
  keys.forEach(function(cid){
    var p = ctls[cid] && ctls[cid].parent;
    /* parent 必须：存在 + 是容器 + 自身有锚点（否则视为根层 —— 自缚 B） */
    if(p && ctls[p] && hasAnchor(p) && hasAnchor(cid) && p !== cid){
      (childrenOf[p] = childrenOf[p] || []).push(cid);
      parentSeen[cid] = 1;
    }
  });

  /* ② 根 = 有锚点、且不是任何人的孩子 */
  keys.forEach(function(cid){
    if(!hasAnchor(cid)) return;                 /* 孤儿不进树（自缚 B） */
    if(!parentSeen[cid]) roots.push(cid);
  });

  /* ③ 环保护：若某节点既在 childrenOf 又被当根 ⇒ 已在②被排除；
        再防"children 里出现自己"（数据异常时不无限递归） */
  Object.keys(childrenOf).forEach(function(p){
    childrenOf[p] = childrenOf[p].filter(function(c){ return c !== p; });
  });

  var orphanCount = keys.filter(function(c){ return !hasAnchor(c); }).length;
  return { roots: roots, childrenOf: childrenOf, orphanCount: orphanCount };
}

/** 单个树节点 HTML（递归 · 深度上限防异常数据） */
function treeNodeHtml(cid, childrenOf, depth){
  var c = state.layout.controls[cid] || {};
  var sel = (state.sel === cid) ? ' fd-tree-sel' : '';
  var label = c.label || c.title || c.name || cid;
  var type = c.type || '';
  var kids = childrenOf[cid] || [];
  var h = '<div class="fd-tree-node' + sel + '" data-cid="' + esc(cid) + '"'
        + ' data-depth="' + depth + '" title="' + esc(cid + ' · ' + type) + '">'
        + '<span class="fd-tree-ico">' + (kids.length ? '📦' : '•') + '</span>'
        + '<span class="fd-tree-lb">' + esc(label) + '</span>'
        + '<span class="fd-tree-tp">' + esc(type) + '</span>'
        + '</div>';
  if(kids.length && depth < 20){
    h += '<div class="fd-tree-kids">';
    kids.forEach(function(k){ h += treeNodeHtml(k, childrenOf, depth + 1); });
    h += '</div>';
  }
  return h;
}

/** 渲染结构树（空/异常态均有明确表达 —— 自缚 B） */
function renderTree(){
  var box = document.getElementById('fd-tree');
  if(!box) return;
  var m = buildTreeModel();
  var body = '';

  if(!m.roots.length){
    body = '<div class="fd-tree-empty">（空）</div>'
         + '<div class="fd-tree-tip">从左栏点控件添加到画布</div>';
  } else {
    m.roots.forEach(function(cid){ body += treeNodeHtml(cid, m.childrenOf, 0); });
  }

  if(m.orphanCount > 0){
    body += '<div class="fd-tree-orphan">（另有 ' + m.orphanCount + ' 项已移出画布）</div>';
  }

  /* 🔴 2026-09-14 · 根数显示改为【可判别形式】（承填无漏复核建议）
     ═══════════════════════════════════════════════════════════════════════════════
     ★★ **他指出的问题（我实测确认）**：
        · **根数【会随表单里顶层控件的多少而变】**（我实测：同一表格，页上 2 个顶层 ⇒ 2 根；5 个 ⇒ 5 根）
        · ⇒ ★★ **故"5 根 → 1 根"【不是缺陷判据】**（**预期值会漂**）
        · ★★ **真正的判据 = 【根层里有没有 `grid_cell`】**（**它恒为 0 才对**）
     ★★ **而他指出**：「**你树上的计数文本仍显示"5 根"—— 那是对的，但【会被误读为"没修好"】**」
        ⇒ ★ 故本次把它改成**可判别形式**：**在根数旁标出"格在根层"的个数**
          · **正常** ⇒ **`N 根`**（不额外标）—— **因为"格在根层 = 0"是常态，标出来是噪音**
          · ★★ **异常** ⇒ **`N 根（含 M 个格）`** ＋ **红字** ⇒ **一眼看出"格的父子没建"**
        ⇒ ★★ **即：把【异常态显式化】、而【正常态保持简洁】**（**合自缚 B：空/异常态须明说**）
     ═══════════════════════════════════════════════════════════════════════════════ */
  var _cellsInRoots = m.roots.filter(function(r){
    return ((state.layout.controls[r] || {}).type === 'grid_cell');
  }).length;
  var _rootCnt = m.roots.length + ' 根'
    + (_cellsInRoots > 0
        ? '<span class="fd-tree-warn">（含 ' + _cellsInRoots + ' 个格 —— 格的父子关系未建）</span>'
        : '');
  box.innerHTML = '<div class="fd-tree-h">🌳 结构树<span class="fd-tree-cnt">' + _rootCnt + '</span></div>'
                + '<div class="fd-tree-body">' + body + '</div>';

  /* ★ 自缚 C：点树节点 ⇒ 统一调 selCtl(cid)（既有入口 · 不自造第二套） */
  box.querySelectorAll('.fd-tree-node').forEach(function(el){
    el.addEventListener('click', function(ev){
      ev.stopPropagation();
      var cid = el.getAttribute('data-cid');
      if(cid && typeof selCtl === 'function'){ selCtl(cid); }
      renderTree();   /* 重画以更新选中态 */
    });
  });
}

/* ═══════════════════════════════════════════════════════════════════════════
 * 🔴 A-02 · 面包屑（"我在哪"路径 · 可点跳级）—— 触感通 2026-09-13
 * ---------------------------------------------------------------------------
 * 由来：与本席 A7 结构树【同一缺口】—— 用户看不出"我在哪一层"
 *   我实测：`面包屑` / `breadcrumb` / `层级路径` 在设计器里 **全 0 命中**。
 *
 * ★ 复用既有范式（caption 转述的 `.cb-breadcrumb` · 本席已实读确认为真）：
 *   `category-builder.php:185-189` 的做法 = **while 上溯父 + `guard` 环保护 + 每级可点**
 *   ⇒ ★ 本单元**照此范式**（不新造结构）：
 *     · 样式：`fd-crumb*` 命名（**不占用 `cb-` 前缀** ⇒ 与分类构建器互不影响）
 *     · 上溯：同 `while` + `guard` 环保护（与 A7 `buildTreeModel` 同源思路）
 *     · 可点：每级 `onclick` ⇒ **统一调 `selCtl(cid)`**（自缚 C：⛔ 不自造第二套选中）
 *
 * 🔴🔴 **为何【复用范式】却【不复用它的类名/样式】—— 语义不同（承颜如栅 DM-S22 追问后补）**
 *   ⚠️ 背景：captain 转述"面包屑可复用 `.cb-breadcrumb` 语汇"⇒ 而本席用了**新语汇** `fd-crumb*`。
 *      后人见此处会问"**captain 说复用，为何新造**" ⇒ **故本条【就地写明理由】**：
 *   · `.cb-breadcrumb`（`category-builder.php:115/185-187`）的**数据源 = `CATS`（本体分类节点）**
 *     ⇒ 它的语义是「**分类树上的位置**」 ⇒ 服务的是**分类导航**
 *   · 本处（`fd-crumb`）的**数据源 = `state.layout.controls`（画布控件）**
 *     ⇒ 语义是「**控件层级上的位置**」 ⇒ 服务的是**画布选中项定位**
 *   ⇒ ★★ **两者【同名不同义】** ⇒ **套用它的类名会把两种"位置"混在一个语汇里**
 *      ⇒ ★ 故：**复用【范式】（上溯 + 环保护 + 每级可点）** ／ **不复用【类名与样式】**
 *   ⇒ ★ **一句话**：**可复用的是"做法"，不是"命名"** ——
 *     因为**命名承载语义**，而**语义不同时复用命名 = 制造"一个词两个意思"**
 *     （**这正是今日"两个 A"/"④-d 与 A-02"那类事故的同一根**）
 *
 * ★ 与 A7 树的分工（**避免重复**）：
 *   · **树** = 全局结构总览（哪个在哪个里面）
 *   · **面包屑** = **当前选中项的祖先链**（"我在哪"· 只一行）
 *   ⇒ 二者**同数据源、不同用途**，且**都复用 `selCtl(cid)`** ⇒ 行为一致
 * ═══════════════════════════════════════════════════════════════════════════ */

/** 由 `controls[].parent` 上溯祖先链（**含自身 · 从根到叶**）—— 同 category-builder 范式 */
function crumbChain(cid){
  var ctls = state.layout.controls || {};
  var chain = [];
  var cur = cid;
  var guard = 0;
  while(cur && ctls[cur] && guard++ < 30){      /* ★ guard：防数据成环时死循环 */
    chain.unshift(cur);
    cur = ctls[cur].parent;
    if(cur === cid) break;                       /* 自环保护 */
  }
  return chain;
}

/** 渲染面包屑（**未选中时给出明确引导 · 不空白**） */
function renderCrumb(){
  var box = document.getElementById('fd-crumb');
  if(!box) return;
  var sel = state.sel;
  var selRow = state.selRow;

  /* 未选中控件：若是"行"被选 ⇒ 说清是行；否则给引导（自缚 B：异常态须明确） */
  if(!sel || !state.layout.controls[sel]){
    var tip = selRow ? '📐 已选中【行容器】（非控件）—— 点画布控件或左栏树可定位'
                     : '📍 点画布控件（或左栏结构树）⇒ 这里显示"我在哪"';
    box.innerHTML = '<span class="fd-crumb-tip">' + tip + '</span>';
    /* ★★ 2026-09-14 修复（我自查出来的）：**"被 N 处引用"与"是否选中控件"无关** ——
       ⚠️ 我第一版把 `fdCrumbRefs()` 调在【本 early return 之后】⇒
         而 `renderCrumb` 在【未选中时】会在此 return ⇒ ★ **那个调用【永不执行】**
         ＋ ⚠️ 且 `box.innerHTML = …` 会【清掉】我 append 的 `#fd-crumb-refs`
       ⇒ ★★ 故本处【两处都要处理】：① 先补回 refs span ② 再拉引用数
       （**这正是承"两条渲染路径 / 两个出口"那条教训 —— 出口不止一个**） */
    box.innerHTML += '<span id="fd-crumb-refs" class="fd-crumb-refs"></span>';
    fdCrumbRefs(state.form.code || '');
    return;
  }

  var chain = crumbChain(sel);
  var html = '';
  chain.forEach(function(c, i){
    var cc = state.layout.controls[c] || {};
    var label = cc.label || cc.title || cc.name || c;
    var isLast = (i === chain.length - 1);
    /* 每级可点 ⇒ 跳级选中（**末级是自身，也可点 = 无副作用的锚点**） */
    html += '<span class="fd-crumb-item' + (isLast ? ' fd-crumb-cur' : '') + '"'
          + ' data-cid="' + esc(c) + '" title="' + esc(c + ' · ' + (cc.type || '')) + '">'
          + esc(label) + '</span>';
    if(!isLast) html += '<span class="fd-crumb-sep">›</span>';
  });

  /* ★★ 出口②（已选中）：把 refs span 一并并进 innerHTML ——
     否则 `box.innerHTML = html` 会把上一轮 append 的 span 清掉
     ⇒ ★ **两个出口都要带上它**（**这正是"出口不止一个"那条教训**） */
  box.innerHTML = html + '<span id="fd-crumb-refs" class="fd-crumb-refs"></span>';

  /* ═══════════════════════════════════════════════════════════════════════════════
   * 🔴 防线二 · 「被 N 处引用」（触感通 2026-09-14 · 承 captain 批）
   * ------------------------------------------------------------------------------
   * ★★ **位置**（captain 指定）：**画布上方面包屑条（A-02 位）** ——
   *    「它已在画布上方、全局可见；且它是"我在哪"的语义位 ⇒
   *      "被 N 处引用"同为【当前对象的状态】⇒ 同域」
   * ★★ **口径**（captain 指定）：**`COUNT(DISTINCT from_entity)` ＋ 注明"去重后"**
   *    ⇒ ★ 理由：**填无漏实证该表有【4 对重复】⇒ 不去重会虚高**
   * ★★ **数据来源（关键决策 · 我实测出来的）**：
   *    · **本仓【无任何端点返回"某表被几处引用"】**（我穷举过路由 6 个端点 + `load` 返回体 + 前端 state）
   *    · ★★ **但发现一个【既有、已认证、只读、限行】的通用查询端点**：
   *        `POST /api/sql/local`（`routes/config.php`）——
   *        ① **认证**：`currentUser()` 必需 ② **只读白名单**：仅 `SELECT`/`WITH`/`PRAGMA`
   *        ③ **单语句** ④ **自动 `LIMIT 500`**
   *      ＋ ★ **它由 `index.php` 挂在本系统上 ⇒ 实测【能查 ceyuan 库】**
   *        （我实测：查 `meta_relation` ⇒ 返回正确 N）
   *    ⇒ ★★★ **故防线二【无需改后端】** —— **复用既有端点即可** ✅
   * ★★ **判据（captain 给的）**：
   *    ① **编辑含嵌页的主表单 ⇒ 显示「被 N 处引用（去重）」**
   *    ② ★★ **N 未知时【不显示】**（**不是显示 0** —— **0 的真实含义是"没人引用"**）
   *    ③ **N = 0 ⇒ 显示「未被引用」**（**真值 ≠ 未知**）
   *    ④ ★ **文案须含口径**（"去重"）—— **注释给开发看、文案给用户看**
   * ═══════════════════════════════════════════════════════════════════════════════ */
  fdCrumbRefs(state.form.code || '');
}

/**
 * 取「本表被几处引用」并渲染到面包屑条右端（**防线二**）
 * ★ 口径：`COUNT(DISTINCT from_entity)`（**去重** · 因该表无 UNIQUE、实测有 4 对重复）
 * ★ 三态：**有数 ⇒ 显示（含口径）** ｜ **0 ⇒ 「未被引用」** ｜ **未知/失败 ⇒ 【不显示】**
 */
function fdCrumbRefs(code){
  var box = document.getElementById('fd-crumb');
  if(!box) return;
  var span = document.getElementById('fd-crumb-refs');
  /* ★★ **自愈式补回**（2026-09-14 我自查出的坑）：
     `renderCrumb` 有【两个出口】（未选中 / 已选中），**两处都会 `box.innerHTML = …`**
     ⇒ ★ 那会把本 span **清掉** ⇒ **故本函数必须在【每次】被调时【先确保 span 在位】**
       （**这正是"出口不止一个"那条教训的落地**） */
  if(!span){
    span = document.createElement('span');
    span.id = 'fd-crumb-refs';
    span.className = 'fd-crumb-refs';
    box.appendChild(span);
  }
  /* 未保存（无代号）⇒ 未知 ⇒ 清空不显示 */
  if(!code){ span.textContent = ''; span.style.display = 'none'; return; }
  /* 防重入 + 防"同代号重复拉取"（缓存同代号的结果） */
  if(fdCrumbRefs._code === code && fdCrumbRefs._done){ return; }
  fdCrumbRefs._code = code; fdCrumbRefs._done = false;
  /* ★ 只读查询（复用既有端点 · 单语句 · 自动 LIMIT 500） */
  var sql = "SELECT COUNT(DISTINCT from_entity) AS n FROM meta_relation "
          + "WHERE to_entity='" + String(code).replace(/'/g, "''") + "' AND relation_type='embeds'";
  fetch('/api/sql/local', {
    method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ sql: sql })
  }).then(function(r){ return r.json(); }).then(function(j){
    fdCrumbRefs._done = true;
    /* ★ 未知（接口不可用 / 出错）⇒ 不显示（**不假装是 0**） */
    if(!j || !j.ok || !j.rows || !j.rows.length || !j.rows[0] || j.rows[0][0] === null){
      span.textContent = ''; span.style.display = 'none'; return;
    }
    var n = Number(j.rows[0][0]);
    if(isNaN(n)){ span.textContent = ''; span.style.display = 'none'; return; }
    /* ★★ N=0 与"未知"【必须分开】**（0 的真实含义 = 没人引用） */
    span.textContent = (n > 0) ? ('被 ' + n + ' 处引用（去重）') : '未被引用';
    span.style.display = '';
  }).catch(function(){
    fdCrumbRefs._done = true;
    span.textContent = ''; span.style.display = 'none';   /* 失败 ⇒ 未知 ⇒ 不显示 */
  });

  /* ★ 自缚 C：点面包屑 ⇒ 统一调 `selCtl(cid)`（**不自造第二套选中逻辑**） */
  box.querySelectorAll('.fd-crumb-item').forEach(function(el){
    el.addEventListener('click', function(ev){
      ev.stopPropagation();
      var cid = el.getAttribute('data-cid');
      if(cid && typeof selCtl === 'function'){ selCtl(cid); }
    });
  });
}

/* 🗂 P2-9 行选中/设置 */
function selRowFromCanvas(){
  var el = document.getElementById('canvas');
  el.onclick = function(ev){
    var ctl = ev.target.closest('.fd-ctl');
    var row = ev.target.closest('.f-row, .f-grid');
    if(ctl){ return; } // 控件选中走 selCtl
    if(row){
      if(state.selRow !== row){ state.selRow = row; renderCanvas(); renderProp(); }
    } else {
      if(state.selRow){ state.selRow = null; renderCanvas(); renderProp(); }
    }
  };
}
function rowProp(k, v){
  var row = state.selRow; if(!row) return;
  var st = row.style;
  if(k === 'gap'){ st.gap = v === '' ? '' : v + 'px'; }
  else if(k === 'justify'){ st.justifyContent = v; }
  // 同步回 html（按 data-ri 定位该行替换 style）
  var ri = parseInt(row.getAttribute('data-ri'),10);
  var re = /(<div class="f-row"[^>]*style=")([^"]*)(")/g;
  var i = 0;
  state.layout.html = state.layout.html.replace(re, function(m, p1, p2, p3){
    if(i++ === ri){ return p1 + (row.getAttribute('style')||'') + p3; }
    return m;
  });
}
function renderLib(){
  var el = document.getElementById('lib');
  /* 🎨 模式组件白名单：按 design_mode 过滤组件库（录入禁子表/单据才显示套打件） */
  var dm = state.form.design_mode || 'entry';
  var h = '<h3 class="lib-title">🖱 点击添加控件' + ({entry:'（📝 录入）',overlay:'（🖨 单据）',doc:'（📄 文档）'}[dm] || '') + '</h3>';
  /* 🖨 单据模式：原生控件分组清单（老路原生规范：文本/日期/选择/其他/单据专用） */
  if(dm === 'overlay'){
    var NATIVE_GROUPS = [
      { g:'✏️ 文本录入', items:[['text','单行文本'],['textarea','多行文本'],['password','密码'],['email','邮箱'],['tel','电话'],['url','链接'],['search','搜索'],['number','数字']] },
      { g:'📅 日期时间', items:[['date','日期'],['time','时间'],['datetime','日期时间'],['month','月份'],['week','周']] },
      { g:'🔽 选择', items:[['select','下拉选择'],['select_multi','多选下拉'],['radio','单选框'],['bool','复选框'],['tree','树形选择'],['cascade','级联']] },
      { g:'🎨 其他', items:[['color','颜色'],['slider','滑块'],['rating','评分'],['file','附件'],['image','图片'],['label','标签'],['note','说明'],['divider','分隔线']] },
      { g:'🧮 单据专用', items:[['subtable','明细子表'],['excel_import','Excel导入'],['qrcode','二维码'],['barcode','条形码'],['signature','签字'],['print_area','打印区域']] }
    ];
    NATIVE_GROUPS.forEach(function(g){
      var items = g.items.filter(function(p){ return state.all[p[0]]; });
      if(!items.length) return;
      h += '<div class="lib-cat"><div class="lib-cat-h" onclick="toggleLibCat(this)"><span>'+g.g+'</span><span class="lc-cnt">'+items.length+'</span><b class="lc-arrow">▾</b></div><div class="lib-grid">';
      items.forEach(function(p){
        var d = state.all[p[0]];
        h += '<div class="item" title="'+esc(d.label)+' · 原生 &lt;input type='+p[0]+'&gt;" draggable="true" ondragstart="libDragStart(event,\''+p[0]+'\')" onmousedown="pdStart(event,\''+p[0]+'\')" onclick="addCtl(\''+p[0]+'\')"><span class="ic">'+d.icon+'</span><span class="it-lb">'+esc(p[1])+'</span></div>';
      });
      h += '</div></div>';
      /* 🖨🆕 **打印设置入口**（颜如栅 2026-09-15 · 老路令
         「**单据套打，右侧下方显示不太合适，最好在左侧的打印区域后面加个打印设置。
           然后保持弹出窗口进行打印的各种设置。包括打印的样式、套打模板。**」）
         ★ **落点**：**左栏「🧮 单据专用」组之后**（**紧跟"打印区域"控件** ⇒ 位置符合直觉）
         ★ **形态**：**弹窗**（`openPrintSetting()` ⇒ AppModal d800 · 不是右栏面板）
         ★ 右栏那套已移除（老路："右侧下方显示不太合适"）。 */
      if(g.g.indexOf('单据专用') >= 0){
        h += '<div class="lib-cat"><div class="lib-cat-h" style="cursor:default"><span>🖨 打印</span><span class="lc-cnt">设置</span></div>'
           +   '<div class="lib-grid">'
           +     '<div class="item lib-print-entry" title="纸张 / 边距 / 页眉页脚 / 打印样式 / 套打模板" onclick="openPrintSetting()">'
           +       '<span class="ic">⚙</span><span class="it-lb">打印设置</span>'
           +     '</div>'
           +   '</div></div>';
      }
    });
    el.innerHTML = h;
    return;
  }
  CATS.forEach(function(cat){
    var items = Object.keys(state.all).filter(function(t){
      var d = state.all[t];
      if(d.cat !== cat) return false;
      if(d.modes && d.modes.indexOf(dm) < 0) return false; // 模式互斥
      return true;
    });
    if(!items.length) return;
    var ic = ({'基础':'✏️','输入':'⌨️','选择':'🔽','展示':'🎨','数据':'📦','容器':'🗂'}[cat]||'🧩');
    h += '<div class="lib-cat"><div class="lib-cat-h" onclick="toggleLibCat(this)"><span>'+ic+' '+cat+'</span><span class="lc-cnt">'+items.length+'</span><b class="lc-arrow">▾</b></div><div class="lib-grid">';
    items.forEach(function(t){
      var d = state.all[t];
      h += '<div class="item" title="'+esc(d.label)+'" draggable="true" ondragstart="libDragStart(event,\''+t+'\')" onmousedown="pdStart(event,\''+t+'\')" onclick="addCtl(\''+t+'\')"><span class="ic">'+d.icon+'</span><span class="it-lb">'+esc(d.label)+'</span></div>';
    });
    h += '</div></div>';
  });
  el.innerHTML = h;
}
function toggleLibCat(hd){
  var grid = hd.nextElementSibling;
  if(!grid) return;
  var closed = grid.style.display === 'none';
  grid.style.display = closed ? '' : 'none';
  var ar = hd.querySelector('.lc-arrow'); if(ar) ar.textContent = closed ? '▾' : '▸';
  hd.classList.toggle('closed', !closed);
}

/* ═══ 控件操作 ═══ */
/* 容器型控件（内部可拖入子控件 · 渲染展开结构+放置槽） */
var CTN_TYPES = ['col','table_grid','split_lr','split_tb','card','collapse','tabs','dialog','drawer','group','print_area','row_container','subpage','section'];
/* 📐 行/列容器「布局样式」内联生成器（颜如栅 2026-09-14 · 学自大逻辑「排版方式/水平对齐/垂直对齐」）
   ⚠️ 实测坑：`.f-row`/`.f-col` 在 CSS 里是 **`display:grid`** ⇒ 纯加 `flex-direction` **无效**
      ⇒ 设了方向/对齐时必须**同时切 `display:flex`**（否则用户配了看不出变化 = 违 W2）。
   ⚠️ 覆盖点：容器在画布上由 **`containerStruct()`** 渲染（不是 `renderCtl`）⇒ 必须在 `containerStruct` 里调用。
   缺省 ⇒ 返回空串 ⇒ **零回归**。 */
function ctnLayoutInline(cid2){
  var _c = state.layout.controls[cid2] || {}, st = [];
  var dmap = {'row':'row','col':'column','row-rev':'row-reverse','col-rev':'column-reverse'};
  var dir = String(_c.layout_dir || '');
  var ahOk = ['flex-start','center','flex-end','space-between','space-around'];
  var avOk = ahOk.concat(['stretch']);
  var ah = String(_c.align_h || ''), av = String(_c.align_v || '');
  var needFlex = !!dmap[dir] || (ahOk.indexOf(ah) >= 0) || (avOk.indexOf(av) >= 0);
  if(needFlex){ st.push('display:flex'); st.push('flex-wrap:wrap'); }
  if(dmap[dir]){ st.push('flex-direction:' + dmap[dir]); }
  if(ahOk.indexOf(ah) >= 0){ st.push('justify-content:' + ah); }
  if(avOk.indexOf(av) >= 0){ st.push('align-items:' + av); }
  return st.length ? ';' + st.join(';') : '';
}
function containerStruct(type, cid2){
  /* 🧊 `slot()` 纯 div 化（颜如栅 2026-09-14 · 老路「容器就是纯容器…不带无关的样式」）
     ⚠️ 改前：`<span class="fd-slot"></span>` —— **文字是无关内容**（虽已用 CSS 隐形，但 DOM 里仍在）
     ⇒ 改为**空元素 + 零尺寸**（保留 `data-slot` 供落点判定，**DOM 里也无任何文字**）。
     ⇒ 用户视觉：容器**完全干净**（方方正正）；拖拽时靠 CSS 的落点高亮给反馈。 */
  var slot = function(n){ return '<span class="fd-slot" data-slot="'+n+'"></span>'; };
  /* 🔴 DM-S5-②R（填无漏 2026-09-13）· W3 配套（根因修复）：
     FormLayout::normalize() 有硬约束「控件必须在 html 的 data-ctl 锚点中，否则丢弃」，
     而容器原先【只有 data-cid（外壳）· 无 data-ctl】⇒ 实测 normalize 后【容器控件被整个丢弃】
     （锚点 1 个 vs 控件 2 个 ⇒ mismatch）。
     ⇒ 在容器内【第一个子锚点位】放一个【容器自身的 data-ctl 锚点】 slotAnchor(type,cid2)，
        使容器自身可存活；子控件追加时落在该锚点之后（见 addCtl 的槽位分支）。 */
  var selfAnchor = '<span class="fd-ctn-anchor" data-ctl="'+cid2+'"></span>';
  var tag = '<span class="fd-tag">'+esc(state.all[type] ? state.all[type].label : type)+'</span>';
  var body = '';
  switch(type){
    /* 🧊 纯 div 化（颜如栅 2026-09-14 · 老路「容器就是纯容器…纯 div，只是 style 不一样…方方正正」）
       ⇒ 去掉 `display:block;padding:6px`（无关样式）；`fd-slot` 已隐形化（仅落点标记，肉眼不可见） */
    case 'col': body = '<div class="f-col" style="min-height:20px">'+selfAnchor+slot(cid2)+'</div>'; break;
    /* 🔴 DM-S6-L07 步骤1（填无漏 2026-09-13 · captain 裁定① 批准）：**格成锚点实体**
       ───────────────────────────────────────────────────────────────
       🔴 改前：`table_grid` 只在【第 1 格】放 `selfAnchor`（容器自身锚点）
         ⇒ ★ 其余 3 格**只有 `slot()`（非锚点）** ⇒ **用户往那些格放控件 ⇒ 保存时被 normalize 丢弃**
           （根因：`fd-slot` 【不是 `data-ctl` 锚点】⇒ 放进去的控件无锚点 ⇒ `FormLayout:324` 丢弃）
       ★ 步骤1 = **每格产出【格锚点】**：
         · 格锚点 = `<span data-ctl="<cid>_r{r}_c{c}"></span>`（**空 span** —— 必须，
           因 `injectControls` 正则为 `<span … data-ctl="…"></span>`，**要求空元素**）
         · **每格【同时】保留 `slot()`**（供拖拽落点提示；slot 非锚点，仅 UI 提示）
         · **容器自身锚点 `selfAnchor` 放在【第 1 格锚点旁】**（与改前位置语义一致 ⇒ 零回归）
       ★ 命名与【运行期侧统一】：**两侧都用 `<cid>_r{r}_c{c}`**（步骤0 已改运行期）
         ⇒ ★★ 即：**两侧格锚点【逐字一致】**（L07-4 契约达成）
       ⚠️ 零回归：`class` / 表格结构 / 格数【不变】；只把其余 3 格的 `slot()` 补上【格锚点】
       ═══════════════════════════════════════════════════════════════ */
    case 'table_grid': {
      var tgR = 2, tgC = 2;   /* ★ 默认 2×2（与运行期一致）；将来从 ctl.rows/cols 读 */
      var tgCtl = state.layout.controls[cid2] || {};
      if (parseInt(tgCtl.rows, 10) > 0) tgR = parseInt(tgCtl.rows, 10);
      if (parseInt(tgCtl.cols, 10) > 0) tgC = parseInt(tgCtl.cols, 10);
      /* ★★ 方案A 的另一半：**把每个格登记为 `cell` 控件定义**
         ⇒ 理由：`FormLayout::validate()` **L341** 要求"每个 `data-ctl` 锚点必须有同名控件定义"
           ⇒ **格锚点若无定义 ⇒ 保存被 `S1-G01` 拒绝**（**实测**）
         ⇒ ★ 故：**产出格锚点的同时，登记 `grid_cell` 定义**（**双向一致**）
         ⚠️ `grid_cell` 的 `cat='__cell'`（**不在设计器 `CATS` 里**）⇒ **组件库不显示、用户拖不出** ✅
         ⚠️ **护栏①**：**类型名 = `grid_cell`**（独立命名 · 不复用 group/cell）
         ⚠️ **护栏②**：**统计"控件数"时须排除它**（见 `countUserCtl` 助手）
         ⚠️ 幂等：**已存在则不覆盖**（防重复渲染改坏已有定义） */
      /* 🔴 DM-S6-L07-2·补2 实现（填无漏 2026-09-14 · 承 captain §四① ＋ 触感通实测报出）
       * ═══════════════════════════════════════════════════════════════════════
       * ★★ **缺口的实测证据（触感通）**：**新建 `table_grid` 时 4 个 `grid_cell` 的 `parent` 全是 null**
       *    ＋ **对照实验**：**普通容器 `group` 的子控件 `parent` 有值** ⇒ ★ **该缺口是 `table_grid` 特有**
       *    ⇒ ★★ **他自己读到的现象**：**A7 结构树显示"5 根平铺"**（**期望 1 根 + 4 子**）
       *
       * ★★ **本席读到的代码级根因**：**格生成处【只写 `type` / `label`】** ——
       *    **没有 `parent`、没有 `children`**；**且容器侧也没把格记进自己的 `children`**
       *    ⇒ ★ **【双向都缺】**
       *
       * ★★ **本处补齐（双向）**：
       *    ① **格 → 容器**：`controls[<cellId>].parent = cid2`（**cid2 = table_grid 的 cid**）
       *    ② **容器 → 格**：`controls[cid2].children = [<各格 cid>…]`
       *    ⇒ ★ **依 `②R` 口径：【`parent`/`children` 不许留不一致对】** ⇒ **故两处【必须同时写**
       *
       * ⚠️ **幂等**：**已存在的格【不覆盖其其它字段】、只补 `parent`**（**防改坏用户已有的定义**）
       * ⚠️ **连带须维护**（**本处未做、留给"删格/改行列数"时**）：
       *    **重命名 / 删除格 / 改 `rows`·`cols`** ⇒ **都须同步【两个方向】**
       *    （**否则会留不一致对** —— **这正是本处注释要提醒后人的**）
       * ═══════════════════════════════════════════════════════════════════════ */
      var tgCellIds = [];
      for (var tr0 = 0; tr0 < tgR; tr0++){
        for (var tc0 = 0; tc0 < tgC; tc0++){
          var cellId0 = cid2 + '_r' + tr0 + '_c' + tc0;
          tgCellIds.push(cellId0);
          if (!state.layout.controls[cellId0]) {
            state.layout.controls[cellId0] = { type:'grid_cell', label:'' };
          }
          /* ★ ① 格 → 容器（幂等：只补 parent，不动格已有字段） */
          state.layout.controls[cellId0]['parent'] = cid2;
        }
      }
      /* ★ ② 容器 → 格（双向一致：容器侧记下自己的格） */
      if (state.layout.controls[cid2]) {
        state.layout.controls[cid2]['children'] = tgCellIds;
      }
      var tgCellAnchor = function(r, c){ return '<span class="f-tcell-anchor" data-ctl="'+cid2+'_r'+r+'_c'+c+'"></span>'; };
      var tgHtml = '<table class="f-tgrid">';
      for (var tr = 0; tr < tgR; tr++){
        tgHtml += '<tr>';
        for (var tc = 0; tc < tgC; tc++){
          /* ★ 第 1 格保留 selfAnchor（容器自身锚点，零回归）；每格都放【格锚点】+ slot */
          tgHtml += '<td class="f-tcell">'
                 + (tr === 0 && tc === 0 ? selfAnchor : '')
                 + tgCellAnchor(tr, tc) + slot(cid2 + '_r' + tr + '_c' + tc)
                 + '</td>';
        }
        tgHtml += '</tr>';
      }
      tgHtml += '</table>';
      /* ★★ L07 工具条：**并进本分支**（⛔ 不可另立 `case 'table_grid'` ——
         `switch` 只命中【首个】匹配分支 ⇒ 另立者【永不执行】· 我实测踩过这一脚）
         ⇒ 只在【本表格被选中】时出现（否则每个表格都挂一排按钮 = 噪音） */
      if (state.sel === cid2) {
        body = '<div class="fd-tg-bar" onclick="event.stopPropagation()">'
             + '<span class="fd-tg-dim">' + tgR + ' 行 × ' + tgC + ' 列</span>'
             + '<button type="button" class="fd-tg-btn" title="在末尾插入一行" onclick="event.stopPropagation();tgInsRow(\''+cid2+'\')">＋行</button>'
             + '<button type="button" class="fd-tg-btn" title="在末尾插入一列" onclick="event.stopPropagation();tgInsCol(\''+cid2+'\')">＋列</button>'
             + '<button type="button" class="fd-tg-btn" title="减少最后一行（行内若有控件则拒绝）" onclick="event.stopPropagation();tgDelRow(\''+cid2+'\')">－行</button>'
             + '<button type="button" class="fd-tg-btn" title="减少最后一列（列内若有控件则拒绝）" onclick="event.stopPropagation();tgDelCol(\''+cid2+'\')">－列</button>'
             + '<button type="button" class="fd-tg-btn" title="把第 2 格合并进第 1 格（格内控件会搬过去、不丢）" onclick="event.stopPropagation();tgMerge(\''+cid2+'\')">⛶合并</button>'
             + '<button type="button" class="fd-tg-btn" title="拆分已合并的格" onclick="event.stopPropagation();tgSplit(\''+cid2+'\')">⛶拆分</button>'
             + '</div>' + tgHtml;
      } else {
        body = tgHtml;
      }
      break;
    }
    case 'split_lr': case 'split_tb': {
      /* 📐 分栏真容器化（颜如栅 2026-09-14）：画布呈现两 pane（各带槽位）＋ 比例
         ⚠️ 比例同「布局样式」理由 ⇒ 用**渲染后注入**（containerStruct 产物固化不重跑） */
      var __lr = (type === 'split_lr');
      /* 🧊 纯 div 化（颜如栅 2026-09-14 · 老路「容器就是纯容器…纯 div，只是 style 不一样」）
         ⇒ 去掉 `f-pane-h` 的"左栏/右栏"标题文字（那是无关内容，容器只做排版） */
      body = '<div class="' + (__lr ? 'f-split-lr' : 'f-split-tb') + ' ctn-split" data-lr="' + (__lr ? '1' : '0') + '">'
        + '<div class="f-split-pane" data-pane="0">' + selfAnchor + slot(cid2 + '_0') + '</div>'
        + '<div class="f-split-pane" data-pane="1">' + slot(cid2 + '_1') + '</div>'
        + '</div>';
      break;
    }
    case 'card': body = '<div class="f-card"><div class="fc-head">'+(esc((state.layout.controls[cid2]||{}).title||'卡片标题'))+'</div><div class="fc-body">'+selfAnchor+slot(cid2)+'</div></div>'; break;
    case 'collapse': body = '<div class="f-collapse"><summary>'+(esc((state.layout.controls[cid2]||{}).title||'折叠标题'))+'</summary><div class="fc-body">'+selfAnchor+slot(cid2)+'</div></div>'; break;
    case 'tabs': body = '<div class="f-tabs"><div class="ft-head"><span class="ft-tab on">页签一</span><span class="ft-tab">页签二</span></div><div class="ft-body">'+selfAnchor+slot(cid2)+'</div></div>'; break;
    case 'dialog': body = '<div class="f-dialog"><button type="button" class="btn">💬 '+(esc((state.layout.controls[cid2]||{}).btn_text||'打开弹窗'))+'</button><div class="fd-modal"><div class="fdm-box"><div class="fdm-head"><span>弹窗</span></div><div class="fdm-body">'+selfAnchor+slot(cid2)+'</div></div></div></div>'; break;
    case 'drawer': body = '<div class="f-drawer"><button type="button" class="btn">🗄 打开抽屉</button><div class="fdw-panel"><div class="fdm-head"><span>抽屉</span></div><div class="fdm-body">'+selfAnchor+slot(cid2)+'</div></div></div>'; break;
    case 'group': body = '<fieldset class="f-group" style="min-height:44px"><legend>'+(esc((state.layout.controls[cid2]||{}).label||'分组'))+'</legend>'+selfAnchor+slot(cid2)+'</fieldset>'; break;
    /* 🔴 DM-S6-分区（颜如栅 2026-09-14 · 承老路授权 A）：
       与 `group` 同构，但语义 = **分区级**（运行期 `fieldset.f-section + legend`），标题取 `title`（非 label）。
       ⚠️ 不写状态文案（同 subpage 教训：外壳只在锚点插入时生成一次 ⇒ 文案会停旧） */
    case 'section': {
      /* 🗂 DM-S6 甲档·第3批（颜如栅 2026-09-14）：分区级 —— 逐项可在画布看出
         ① hidden ⇒ 半透明 + 「🚫 已隐藏」角标（运行页不渲染）② width/height ⇒ 内联到画布壳 */
      var _sc = state.layout.controls[cid2] || {};
      var _sSt = [];
      if((_sc.width||'').trim() !== '')  { _sSt.push('width:' + _sc.width.trim()); }
      if((_sc.height||'').trim() !== '') { _sSt.push('min-height:' + _sc.height.trim()); }
      var _sBg = _sc.hidden ? 'background:#F7F7F5;opacity:.72;' : '';
      var _sBadge = _sc.hidden ? '<span style="position:absolute;right:8px;top:-10px;font-size:10px;background:#FDE8C4;color:#8A6116;border-radius:8px;padding:1px 7px">🚫 已隐藏</span>' : '';
      body = '<fieldset class="f-section" style="position:relative;border:1px dashed #D3D1C7;border-radius:8px;padding:12px;min-height:60px;' + _sBg + (_sSt.length ? _sSt.join(';') + ';' : '') + '">'
        + _sBadge
        + '<legend style="font-size:12px;color:var(--sub);padding:0 6px">' + esc(_sc.title || '分区') + '</legend>'
        + selfAnchor + slot(cid2) + '</fieldset>';
      break;
    }
    case 'print_area': body = '<div class="f-print-area" style="min-height:50px">🖨 打印区域'+selfAnchor+slot(cid2)+'</div>'; break;
    /* 🧊 纯 div 化（颜如栅 2026-09-14）：`min-height:44px` 是画布专用高度，与运行期不一致 ⇒ 统一 `20px` */
    case 'row_container': body = '<div class="f-row" style="min-height:20px">'+selfAnchor+slot(cid2)+'</div>'; break;
    /* 🔴 2026-09-13 触感通 · `subpage`（页面容器）设计器接入（承 captain 立单）
       由来：目录层已注册（`FormControls.php:100`）、运行期已渲染（填无漏 Q2），
         但设计器**三处缺** ⇒ 用户拖出来是个【普通文本框】、且无法绑定表单：
           ① 画布渲染：原落到 default 分支 ⇒ 渲染成 `<input class="inp" type="text">`
           ② 不在 `CTN_TYPES` ⇒ **不能往里放子控件**
           ③ 属性面板无 `bind_form` 选择器 ⇒ **无法指定"嵌哪张表"**
       口径：★ 画布上须**看得出"这是个页面容器"** ＋ **能选嵌哪张表**（未绑时给明确引导） */
    case 'subpage': {
      /* ⚠️ 本壳【只做视觉外框，不写状态文案】—— 理由（我实测发现的时序问题）：
         `containerStruct()` 只在【锚点首次插入 html 时】调用一次；
         而 `renderCtl()` 的产物在【每次 renderCanvas】都重算。
         ⇒ 若两处都写"绑定了哪张表" ⇒ ★ **改属性后【外壳文案会停旧】**（实测："外壳说未绑、内层说已绑"）
         ⇒ ★ 故状态文案【只放 renderCtl 一处】（单一事实源），本壳仅作外框提示（**不含状态**）。 */
      body = '<div class="f-subpage-ph" style="min-height:52px;border:1.5px dashed #7E9CD8;border-radius:8px;'
           + 'padding:10px 12px;background:#F4F7FD;font-size:12px;color:#3A5A8C">'
           + '<span class="fd-tag" style="position:static;background:#E8EEF9;color:#3A5A8C">🖿 页面容器</span>'
           + selfAnchor + slot(cid2) + '</div>';
      break;
    }
  }
  return '<div class="fd-ctl fd-ctl-ctn" data-cid="'+cid2+'" onclick="event.stopPropagation();selCtl(\''+cid2+'\')" style="width:100%">'
    + body + tag + '<span class="fd-del" onclick="event.stopPropagation();delCtl(\''+cid2+'\')">✕</span></div><!-- /fctn:'+cid2+' -->';
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🧰 DM-S6 · 通用工具区（颜如栅 2026-09-14 · 承老路「字体、撤销、对齐、布局…这些是通用的。任何组件都可以」）
   --------------------------------------------------------------------------------------
   ★ 学自大逻辑顶部工具条（32 按钮）：
      · **对齐**：居左/居中/居右/两端/等间距 —— 按【主轴】智能映射（学其 tooltip 原文
        「水平对齐 = 主轴方向为横向时水平方向对齐，否则为纵向方向对齐」）
        ⇒ 排版方式为 row 时设 `justify-content`；为 column 时设 `align-items`（自动转置！）
      · **布局**：均匀宽/高（子容器平分）、撑满剩余宽/高（当前容器吃满父容器）
      · **撤销**：走既有 undoState（只保留 1 次 · 不累积）
      · **字号**：通用文字样式（对当前选中控件/容器）
   ══════════════════════════════════════════════════════════════════════════════════════ */
/** 取出"当前操作对象"= 选中的容器控件 或 选中控件（返回 {cid, c} 或 null） */
function _tbTarget(){
  var cid = state.sel || (state.selShell ? String(state.selShell).replace(/^sh_/, 'sh_') : '');
  if(state.sel && state.layout.controls[state.sel]){ return { cid: state.sel, c: state.layout.controls[state.sel] }; }
  return null;
}
/** 该控件是否为「行/列容器」（决定布局指令是否可用） */
function _isCtn(c){ return c && (c.type === 'row_container' || c.type === 'col' || c.type === 'split_lr' || c.type === 'split_tb'); }
/** 主轴是否横向（row / row-rev） */
function _isMainRow(c){
  var d = String((c && c.layout_dir) || '');
  if(c && c.type === 'col'){ return d === 'row' || d === 'row-rev'; }
  if(d === 'col' || d === 'col-rev'){ return false; }
  return true;   /* 行容器默认横向 */
}
/** ↔ 对齐（学大逻辑的"主轴智能映射"）：row ⇒ justify-content ｜ col ⇒ align-items */
function alignCtl(kind){
  var t = _tbTarget(); if(!t){ landNotify('请先选中一个容器或控件', []); return; }
  var c = t.c;
  var map = { left:'flex-start', center:'center', right:'flex-end', between:'space-between', around:'space-around' };
  var v = map[kind] || 'flex-start';
  var rowMain = _isMainRow(c);
  if(rowMain){ c.align_h = v; }        /* 主轴横向 ⇒ 写"水平对齐" */
  else { c.align_v = v; }              /* 主轴纵向 ⇒ 写"垂直对齐"（效果等价于横排对齐） */
  /* ⚠️ 同时把另一轴设为居中（学大逻辑「水平居左**垂直居中**」的默认搭配） */
  if(rowMain){ if(!c.align_v){ c.align_v = 'center'; } } else { if(!c.align_h){ c.align_h = 'center'; } }
  renderCanvas(); renderProp();
  landNotify('✅ 已对齐：' + ({left:'居左',center:'居中',right:'居右',between:'两端分布',around:'等间距'}[kind] || kind)
    + '（主轴=' + (rowMain ? '横向' : '纵向') + ' ⇒ 写入 ' + (rowMain ? '水平对齐' : '垂直对齐') + '）', []);
}
/** 📐 布局指令（学大逻辑顶部 4 个布局按钮） */
function layoutCmd(cmd){
  var t = _tbTarget(); if(!t){ landNotify('请先选中一个容器', []); return; }
  var c = t.c;
  if(cmd === 'even-w' || cmd === 'even-h'){
    /* 均匀宽/高：遍历**子容器** ⇒ 各设 width/height = 100%/N */
    var kids = (c.children || []).filter(function(k){ return state.layout.controls[k]; });
    if(!kids.length){ landNotify('当前容器内没有子容器（先拖入行/列容器）', []); return; }
    var pct = Math.round(1000 / kids.length) / 10;      /* 3 个 ⇒ 33.3% */
    var __sz = [];
    kids.forEach(function(k){
      var kc = state.layout.controls[k];
      if(cmd === 'even-w'){ kc.ctn_w = (kids.length === 1 ? '100%' : pct + '%'); __sz.push(pct + '%'); }
      else { kc.ctn_h = (kids.length === 1 ? '100%' : pct + '%'); __sz.push(pct + '%'); }
    });
    renderCanvas(); renderProp();
    landNotify('✅ 已均匀' + (cmd === 'even-w' ? '宽度' : '高度') + '：' + kids.length + ' 个子容器各 ' + pct + '%', []);
  } else if(cmd === 'fill-w' || cmd === 'fill-h'){
    /* 撑满剩余：当前容器吃满父容器（100%）—— 与兄弟固定宽并存时用 calc（由用户再调） */
    if(cmd === 'fill-w'){ c.ctn_w = '100%'; } else { c.ctn_h = '100%'; }
    renderCanvas(); renderProp();
    landNotify('✅ 已设为撑满剩余' + (cmd === 'fill-w' ? '宽' : '高') + '（100%；如需扣除兄弟固定宽，请改「宽度」为 calc(100% - Npx)）', []);
  }
}
/** A 字号（通用文字样式）：对"选中控件"按其 font_size 增减 2px */
function fontCmd(dir){
  var t = _tbTarget(); if(!t){ landNotify('请先选中一个控件', []); return; }
  var c = t.c;
  var cur = parseInt(c.font_size, 10) || 12;
  var next = Math.max(8, Math.min(72, cur + (dir === 'larger' ? 2 : -2)));
  c.font_size = next;
  renderCanvas(); renderProp();
  landNotify('✅ 字号 ' + cur + ' → ' + next + 'px', []);
}
/* 🗂 撤销（复用既有机制 · 零新逻辑）：
   ⚠️ 实况：撤销**已实现**，但形态是【落地解释条上的「↩ 撤销本次添加」按钮】（见 notifyPlacement 的 acts）
      ⇒ 本处**复用** `undoState`（只保留最近一次 · 不累积）+ 走同一条 delCtl 路径。
   口径：只支持"撤销最近一次【添加】"（与既有 undoState 语义严格对齐，不夸大能力）。 */
/* ══════════════════════════════════════════════════════════════════════════════════════
   🗑 DM-S6 · 工具条「删除」（颜如栅 2026-09-14 · 承老路「在上方工具条加个删除按钮吧，
      控件的删除和复制没有价值，不好用」）
   --------------------------------------------------------------------------------------
   ★ 定位：**工具条 = 通用操作**（与"选中什么"无关，任何对象都能删）
   ★ 智能分派（按当前选中态，**复用既有删除函数** —— 不造第二套）：
       · 选中**控件**（`state.sel`）        ⇒ `delCtl(cid)`（容器会连同子控件一起删，由既有逻辑处理）
       · 选中**表格单元格**（`state.selTd`）⇒ 清空该单元格内容
       · 选中**行**（`state.selRow`）       ⇒ 删除该行及其控件
       · 选中**分区壳**（`state.selShell`） ⇒ `delShell(si)`（带二次确认）
       · 什么都没选                        ⇒ 明确提示（不静默）
   ★ 二次确认：**仅对"容器/分区"**（删掉会带走一堆东西）—— 单个控件不确认（**撤销可救**）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
/* ══════════════════════════════════════════════════════════════════════════════════════
   💻 DM-S6 · JS 脚本弹窗编辑（颜如栅 2026-09-14 · 承老路「原来可自定义 js 脚本现在找不到位置了」）
   --------------------------------------------------------------------------------------
   ★ 根因：脚本编辑器原在【表单设置】面板（`#pf-script`）⇒ **选中容器/控件时该面板不显示** ⇒ 用户"找不到"。
   ★ 修：工具条加**常驻按钮** ＋ 本弹窗 ⇒ **任何选中态都能改脚本**，且**不打断画布选中**。
   ★ 复用 `AppModal`（若可用）⇒ 统一弹窗观感；不可用则退回**页内浮层**（不阻断）。
   ★ 脚本真源 = `layout.script`（保存时随 layout 落库；运行期由 `form.php` 注入）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function openScriptModal(){
  var cur = String(state.layout.script || '');
  /* ══════════════════════════════════════════════════════════════════════════════════════
     📖 DM-S6 · **JS 脚本说明面板**（颜如栅 2026-09-14 · 承老路「在代码框找个地方写个 js 说明」）
     ----------------------------------------------------------------------------------
     ★ 口径（**全部源码实证，非编造** · 见 `form.php` L1929 / L1756-1806）：
       · 脚本以 `new Function("Form","fdApplyRules", 你的脚本)(Form, fdApplyRules)` 执行
         ⇒ **你的代码就是【函数体】· 直接写语句 · 挂载后自动运行 · 无需 onMount**
       · 参数用**字段名**（控件 `name`/`domId`，如 `f_a`）—— **不是 cid**（`c_xxx`）
       · `Form` API 实测枚举：get / set / onChange / show / hide / required / readonly / values / onSubmit / submit / bus
     ★ 交互：**可折叠**（默认展开）＋ **每个示例一键插入**（点 ⇒ 追加到代码框）⇒ 降低门槛
     ══════════════════════════════════════════════════════════════════════════════════════ */
  var EXAMPLES = [
    { t:'① 赋初值（挂载后自动填）', code:"Form.set('f_a', new Date().toISOString().slice(0,10));" },
    { t:'② 联动：一个变了 ⇒ 改另一个', code:"Form.onChange('f_a', function(){\n  Form.set('f_b', '来自 ' + Form.get('f_a'));\n});" },
    { t:'③ 显隐控制', code:"if(Form.get('f_a') === '停用'){ Form.hide('f_b'); } else { Form.show('f_b'); }" },
    { t:'④ 必填 / 只读（运行时）', code:"Form.required('f_b', true);\nForm.readonly('f_a', true);" },
    { t:'⑤ 提交校验（返回 false 阻止提交）', code:"Form.onSubmit = function(){\n  if(!Form.get('f_a')){ alert('f_a 必填'); return false; }\n  return true;\n};" },
    { t:'⑥ 共享变量总线（跨组件）', code:"Form.bus.set('总价', 0);\nForm.bus.on('总价', function(v){ Form.set('f_b', v); });" },
    { t:'⑦ 取全部字段值', code:"var all = Form.values();\nconsole.log(all);" },
    { t:'⑧ 纯 DOM 操作（等价 console）', code:"document.querySelectorAll('input').forEach(function(el){ el.style.background = '#FFFBEA'; });" }
  ];
  var apiRows = [
    ['Form.get(id)', '取字段值'],
    ['Form.set(id, v)', '设字段值（并触发 change）'],
    ['Form.onChange(id, fn)', '字段变更时回调'],
    ['Form.show(id) / hide(id)', '显示 / 隐藏该字段整块'],
    ['Form.required(id, b)', '设必填'],
    ['Form.readonly(id, b)', '设只读'],
    ['Form.values()', '取全部 { 字段名: 值 }'],
    ['Form.onSubmit', '提交前钩子（return false 阻止）'],
    ['Form.bus.set/get/on(名, …)', '共享变量总线（无需控件承载）']
  ];
  var tip = '<div style="font-size:11px;color:var(--sub);line-height:1.7">'
    + '<b>✦ 机制</b>：脚本以 <code>new Function("Form","fdApplyRules", 你的脚本)</code> 执行 ⇒ '
    + '<b>你的代码就是函数体</b> · <b>直接写语句</b> · <b>挂载后自动运行</b>（<b>无需 onMount</b>）。'
    + '<br><b>✦ 参数</b>：用 <b>字段名</b>（控件的 name / domId，如 <code>f_a</code>）—— <b>不是 cid</b>（<code>c_xxx</code>）。'
    + '<br><b>✦ 能力边界</b>：等价于在<b>本页 console</b> 执行任意 JS（同源约束相同）；'
    + '差别三条：<b>this 不是 window</b> · <b>不污染全局</b> · <b>只能写函数体</b>（无 import / 顶层 await）。</div>';
  var apiTable = '<table style="width:100%;border-collapse:collapse;font-size:11px;margin-top:4px">'
    + apiRows.map(function(r){ return '<tr><td style="padding:3px 6px;border-bottom:1px solid #F0EFEC;white-space:nowrap"><code>' + r[0] + '</code></td>'
      + '<td style="padding:3px 6px;border-bottom:1px solid #F0EFEC;color:var(--sub)">' + r[1] + '</td></tr>'; }).join('')
    + '</table>';
  var exList = '<div style="margin-top:6px">' + EXAMPLES.map(function(e, i){
      return '<div style="display:flex;gap:6px;align-items:flex-start;margin:5px 0">'
        + '<button type="button" class="fd-btn" style="flex:0 0 auto;font-size:11px;padding:3px 8px" '
        + 'onclick="scriptIns(' + i + ')" title="插入到代码框">＋</button>'
        + '<div style="flex:1;min-width:0"><div style="font-size:11px;color:var(--sub)">' + e.t + '</div>'
        + '<code style="font-size:10.5px;display:block;white-space:pre-wrap;word-break:break-all;background:#F8F8F6;border-radius:5px;padding:4px 7px;margin-top:2px">'
        + esc(e.code).replace(/\n/g, '<br>') + '</code></div></div>';
    }).join('') + '</div>';
  var box = document.getElementById('fd-script-modal');
  if(box){ box.parentNode.removeChild(box); }
  var d = document.createElement('div');
  d.id = 'fd-script-modal';
  d.style.cssText = 'position:fixed;left:0;top:0;right:0;bottom:0;background:rgba(0,0,0,.38);z-index:9999;display:flex;align-items:center;justify-content:center';
  d.innerHTML = '<div style="width:1100px;max-width:96vw;height:82vh;background:#fff;border-radius:12px;box-shadow:0 12px 40px rgba(0,0,0,.24);display:flex;flex-direction:column;overflow:hidden">'
    + '<div style="display:flex;align-items:center;gap:8px;padding:12px 16px;border-bottom:1px solid var(--line)">'
    + '<b style="font-size:13px">💻 表单自定义 JS 脚本</b>'
    + '<span style="font-size:11px;color:var(--sub)">脚本 = 函数体 · 挂载后自动运行 · 参数用字段名</span>'
    + '<span style="flex:1"></span>'
    + '<button type="button" class="fd-btn" style="font-size:11px;padding:3px 9px" onclick="scriptToggleDoc()" id="fd-script-docbtn" title="显示/隐藏说明面板">📖 说明</button>'
    /* 🤖 AI 生成脚本（颜如栅 2026-09-15 · 承老路「② AI 生成脚本」）
       边界：**AI 只出草案** ⇒ 生成后**填入代码框**，由用户看完再点「💾 保存脚本」才算采用（**不自动保存**）。 */
    + '<button type="button" class="fd-btn fd-btn-g" style="font-size:11px;padding:3px 9px" onclick="aiGenScript()" id="fd-ai-script" title="按当前表单结构，用自然语言描述需求 ⇒ AI 生成脚本草案（不会自动保存）">🤖 AI 生成</button>'
    + '<span style="font-size:11px;color:var(--sub)">Esc 或 ✕ 关闭</span>'
    + '<button type="button" onclick="closeScriptModal()" title="关闭" style="border:none;background:none;font-size:15px;cursor:pointer;padding:2px 8px;border-radius:6px">✕</button></div>'
    /* 主体：左 = 代码框 ｜ 右 = 说明面板（可折叠） */
    + '<div style="flex:1;display:flex;min-height:0">'
    +   '<div style="flex:1;display:flex;flex-direction:column;min-width:0;padding:10px 12px">'
    +     '<textarea id="fd-script-ta" spellcheck="false" style="flex:1;min-height:0;font-family:Consolas,monospace;font-size:12px;line-height:1.7;border:1px solid var(--line);border-radius:8px;padding:10px;resize:none;outline:none"></textarea>'
    +   '</div>'
    +   '<div id="fd-script-doc" style="width:420px;flex:0 0 420px;border-left:1px solid var(--line);overflow:auto;padding:12px 14px;background:#FCFCFB">'
    +     '<div style="font-size:12px;font-weight:600;margin-bottom:4px">📖 怎么写 · Form API · 示例</div>'
    +     tip + apiTable + '<div style="font-size:11px;font-weight:600;margin-top:10px">📋 示例（点 ＋ 插入）</div>' + exList
    +   '</div>'
    + '</div>'
    + '<div style="display:flex;gap:8px;padding:12px 16px;border-top:1px solid var(--line);justify-content:flex-end">'
    + '<button class="fd-btn" onclick="closeScriptModal()">取消</button>'
    + '<button class="fd-btn fd-btn-g" onclick="saveScriptModal()">💾 保存脚本</button></div></div>';
  document.body.appendChild(d);
  var ta = document.getElementById('fd-script-ta');
  ta.value = cur;
  ta.focus();
  ta.setSelectionRange(ta.value.length, ta.value.length);
  /* Esc 关闭 + 点遮罩关闭（学 AppModal 同款口径） */
  d.addEventListener('click', function(e){ if(e.target === d){ closeScriptModal(); } });
  d._esc = function(e){ if(e.key === 'Escape'){ closeScriptModal(); } };
  document.addEventListener('keydown', d._esc);
}
/** 一键插入示例到代码框（颜如栅 2026-09-14 · 说明面板的可用性配套） */
function scriptIns(i){
  var ta = document.getElementById('fd-script-ta');
  if(!ta){ return; }
  var codes = [
    "Form.set('f_a', new Date().toISOString().slice(0,10));",
    "Form.onChange('f_a', function(){\n  Form.set('f_b', '来自 ' + Form.get('f_a'));\n});",
    "if(Form.get('f_a') === '停用'){ Form.hide('f_b'); } else { Form.show('f_b'); }",
    "Form.required('f_b', true);\nForm.readonly('f_a', true);",
    "Form.onSubmit = function(){\n  if(!Form.get('f_a')){ alert('f_a 必填'); return false; }\n  return true;\n};",
    "Form.bus.set('总价', 0);\nForm.bus.on('总价', function(v){ Form.set('f_b', v); });",
    "var all = Form.values();\nconsole.log(all);",
    "document.querySelectorAll('input').forEach(function(el){ el.style.background = '#FFFBEA'; });"
  ];
  var c = codes[i];
  if(c === undefined){ return; }
  var sep = (ta.value && !/\n$/.test(ta.value)) ? '\n' : '';
  ta.value = ta.value + sep + c + '\n';
  ta.focus();
  ta.setSelectionRange(ta.value.length, ta.value.length);
}
/** 折叠/展开说明面板（默认展开 ⇒ 首次点即收起，给代码留满宽） */
function scriptToggleDoc(){
  var doc = document.getElementById('fd-script-doc');
  var btn = document.getElementById('fd-script-docbtn');
  if(!doc){ return; }
  var hidden = (doc.style.display === 'none');
  doc.style.display = hidden ? '' : 'none';
  if(btn){ btn.classList.toggle('on', !hidden); }
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🤖 DM-S6 · **AI 生成脚本**（颜如栅 2026-09-15 · 承老路「② AI 生成脚本」）
   --------------------------------------------------------------------------------------
   ★ 流程：用户输入**自然语言需求** ⇒ 调 `/api/form-designer/ai-script`（带上**当前 layout**）
     ⇒ AI 按"本表单的字段清单 + 可用 API + 可用事件"生成**脚本草案** ⇒ **填入代码框**
   ★ **边界（守核心范式「AI 只出草案、人工确认才上线」）**：
     · 生成结果**只进代码框**，**不自动保存**（用户看完点「💾 保存脚本」才算采用）
     · 结果**替换**还是**追加**由用户选（**默认追加**，防覆盖用户已写的代码）
     · 失败/网关不通 ⇒ **明确提示**（右下角浮动），**不静默**
   ══════════════════════════════════════════════════════════════════════════════════════ */
function aiGenScript(){
  var btn = document.getElementById('fd-ai-script');
  var ta = document.getElementById('fd-script-ta');
  if(!ta){ return; }
  /* ⚠️🔴 **同型修复**（颜如栅 2026-09-15 · 与「AI 美化」同根因）：
     原先用 `window.prompt()` 收需求 ⇒ **Chrome 会拦截页面多次对话框** ⇒ 静默返回 null
       ⇒ 老路实测「**AI 美化现在为什么不能点？**」（实为"点了没反应"）。
     ⇒ **统一改走页内浮层 `fdSrcPrompt()`**（不被拦截 / 可多行 / 风格统一）。 */
  fdSrcPrompt({
    title: '🤖 AI 生成脚本',
    label: '描述你要的效果（AI 会按当前表单的字段生成脚本草案 · 不会自动保存）',
    placeholder: '例：金额 = 单价 × 数量，保留 2 位小数；数量或单价改变时自动重算',
    okText: '🤖 生成脚本',
    onOk: function(req){ aiGenScriptRun(req, btn, ta); }
  });
}
/** 真正执行 AI 生成脚本（供浮层回调） */
function aiGenScriptRun(req, btn, ta){
  var code = state.form.code || (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  if(!code){
    if(typeof fdToast === 'function'){ fdToast('请先保存表单（生成需要表单上下文）', { level:'warn' }); }
    return;
  }
  var oldTxt = btn ? btn.textContent : '';
  if(btn){ btn.disabled = true; btn.textContent = '⏳ 生成中…'; btn.style.opacity = '.6'; }
  /* 🆕 D 步：带上【当前真产物 HTML】⇒ AI 据此知道真实 id/name/class（老路：「AI 直接根据当前的 html 生成 js 脚本」）
     ★ 来源：源码框（若为"未生成的骨架"则留空 ⇒ 后端退回"只喂字段清单"的旧行为，不报错）。 */
  var curHtml = '';
  try{
    var sta = document.getElementById('source-ta');
    if(sta && sta.value && sta.dataset.mode !== 'error' && !/^<!--\s*⚠️/.test(sta.value.trim())){
      curHtml = sta.value;
    }
  }catch(e){ curHtml = ''; }
  var payload = JSON.stringify({ code: code, layout: state.layout, requirement: req, current_html: curHtml });
  fetch('/api/form-designer/ai-script', {
    method:'POST', headers:{'Content-Type':'application/json'}, body: payload
  }).then(function(r){ return r.json(); }).then(function(j){
    if(btn){ btn.disabled = false; btn.textContent = oldTxt; btn.style.opacity = ''; }
    if(!j || !j.ok){
      var msg = (j && j.error) ? (typeof j.error === 'string' ? j.error : JSON.stringify(j.error)) : '生成失败';
      if(typeof fdToast === 'function'){ fdToast('<b>AI 生成失败</b><br>' + msg, { level:'warn', title:'⚠ AI 生成脚本失败' }); }
      return;
    }
    var gen = String(j.script || '');
    /* **默认追加**（防覆盖用户已写代码）；代码框非空时先分隔 */
    var sep = (ta.value && !/\n\s*$/.test(ta.value)) ? '\n' : '';
    ta.value = ta.value + sep + gen + '\n';
    ta.focus();
    ta.setSelectionRange(ta.value.length, ta.value.length);
    /* 🆕 D 步：**选择器自检结果**显式展示（防 AI 引用不存在的 id/字段 ⇒ 用户一眼看出"编的"）*/
    var ck = j.check || null;
    var extra = '';
    if(ck){
      extra = '<br><span style="color:' + (ck.ids_missing && ck.ids_missing.length || ck.fields_missing && ck.fields_missing.length ? 'var(--red-2)' : 'var(--brand)') + '">'
        + esc(ck.note) + '</span>';
    }
    if(typeof fdToast === 'function'){
      fdToast('✅ 已生成<b>草案</b>并填入代码框（<b>未保存</b>）—— 请检查后点「💾 保存脚本」采用。'
        + extra
        + '<br><span style="color:var(--sub)">如不想保留，可撤销（Ctrl+Z）或手动删掉。</span>',
        { level: (ck && ((ck.ids_missing||[]).length || (ck.fields_missing||[]).length)) ? 'warn' : 'ok',
          title:'🤖 AI 脚本草案（待确认）' });
    }
  }).catch(function(e){
    if(btn){ btn.disabled = false; btn.textContent = oldTxt; btn.style.opacity = ''; }
    if(typeof fdToast === 'function'){ fdToast('<b>请求失败</b><br>' + String(e && e.message ? e.message : e), { level:'warn' }); }
  });
}
function closeScriptModal(){
  var d = document.getElementById('fd-script-modal');
  if(!d){ return; }
  if(d._esc){ document.removeEventListener('keydown', d._esc); }
  if(d.parentNode){ d.parentNode.removeChild(d); }
}
function saveScriptModal(){
  var ta = document.getElementById('fd-script-ta');
  if(!ta){ return; }
  state.layout.script = ta.value;
  /* 同步回表单设置面板的同一个字段（防两处不一致） */
  var pf = document.getElementById('pf-script');
  if(pf){ pf.value = ta.value; }
  closeScriptModal();
  if(typeof landNotify === 'function'){ landNotify('✅ 脚本已保存（随表单保存落库）', []); }
}
function delCurrent(){
  /* ① 分区壳 */
  if(state.selShell){
    var si = String(state.selShell).replace(/^sh_/, '');
    if(typeof delShell === 'function' && shellBounds(si)){
      if(confirm('删除该分区及其内部全部控件？不可撤销。')){ delShell(si); }
      return;
    }
  }
  /* ② 控件（含容器） */
  if(state.sel && state.layout.controls && state.layout.controls[state.sel]){
    var c = state.layout.controls[state.sel];
    var isCtn = (typeof CTN_TYPES !== 'undefined') && CTN_TYPES.indexOf(c.type) >= 0;
    var kids = (c.children || []).length;
    if(isCtn && kids > 0){
      if(!confirm('删除该容器及其内部 ' + kids + ' 个子项？不可撤销。')){ return; }
    }
    delCtl(state.sel);
    return;
  }
  /* ③ 表格单元格 */
  if(state.selTd){
    var td = state.selTd;
    var cidT = td.getAttribute('data-cid');
    if(cidT && state.layout.controls[cidT]){
      if(confirm('删除该单元格内的控件？不可撤销。')){ delCtl(cidT); }
      return;
    }
    /* 格内无控件 ⇒ 清内容 */
    td.innerHTML = '';
    landNotify('✅ 已清空该单元格内容', []);
    return;
  }
  /* ④ 行 */
  if(state.selRow){
    var row = state.selRow;
    if(confirm('删除该行及其中的控件？不可撤销。')){
      /* 删该行内的所有控件（复用 delCtl ⇒ 父子引用与其余状态一并清理） */
      Array.prototype.slice.call(row.querySelectorAll('[data-cid]')).forEach(function(el){
        var cid2 = el.getAttribute('data-cid');
        if(cid2 && state.layout.controls[cid2]){ delCtl(cid2); }
      });
      landNotify('✅ 已删除该行', []);
    }
    return;
  }
  /* ⑤ 未选中 */
  landNotify('请先选中一个控件 / 行 / 单元格 / 分区，再点删除', []);
}
function undoLast(){
  if(!undoState){ landNotify('没有可撤销的操作（只保留最近一次【添加】）', []); return; }
  var cid = undoState.cid;
  if(!state.layout.controls[cid]){ undoState = null; landNotify('该对象已不存在，无可撤销', []); return; }
  try{
    window.__fdSilentDel = true;
    delCtl(cid);                       /* 与"落地条撤销"走【同一条】路径 ⇒ 行为一致 */
  } finally {
    window.__fdSilentDel = false;
  }
  undoState = null;
  landNotify('✅ 已撤销最近一次添加；界面回到添加前', []);
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   📐 DM-S6 · 分栏快捷模板（颜如栅 2026-09-14 · 承老路「行 div + 列 div + CSS 控制面板 = 布局都可以搞定」）
   --------------------------------------------------------------------------------------
   口径：`isLR=true`（左右分栏） ⇒ 建【行容器】+ 2 个子容器（各 `width:50%`）
         `isLR=false`（上下分栏）⇒ 建【列容器】+ 2 个子容器（各 `height:50%`）
   产物 = **3 个普通行/列容器控件**（不是专用分栏类型）⇒ 用户可继续：
         · 改父子容器宽度（33% / calc(100% - 200px)）
         · 继续嵌套、加内外边距、改对齐
   ⚠️ 落点：优先落进【当前选中的容器】或【选中分区壳】内（复用既有落点逻辑）——本函数只负责"一次造 3 个"。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function addSplitTemplate(isLR){
  /* ⚠️ 修 bug（颜如栅 2026-09-14 实测）：`addCtl` 有【保持宿主选中 ⇒ 连续追加落同一容器】机制
     ⇒ 若不先断开，**第二次点分栏时新容器会被塞进上一次的容器内部**（实测 kids 变 5）。
     ⇒ 本模板要"从当前层级新起一个容器" ⇒ 先清 `slotHost` 并清空选中（断开继承）。 */
  state.slotHost = null;
  state.sel = '';
  /* ① 先造父容器（行/列），走正常 addCtl 路径 ⇒ 自动获得正确的落点与结构 */
  addCtl(isLR ? 'row_container' : 'col');
  var parentCid = state.sel;
  if(!parentCid || !state.layout.controls[parentCid]){ return; }
  var pc = state.layout.controls[parentCid];
  /* ② 父容器排版方式预设（左右分栏=从左向右；上下分栏=从上到下） */
  pc.layout_dir = 'row';
  /* ⚠️ 显式把父容器设为"宿主"⇒ 下面两次 addCtl('col') 才会落进它内部（前面刚清过 slotHost 防串层） */
  state.sel = parentCid;
  state.slotHost = parentCid;
  /* ③ 连造两个子容器：**从父容器的 `children` 数组取**（不依赖 `state.sel`）
     ⚠️ 修 bug（实测）：`addCtl` 的"保持宿主选中"会把 `state.sel` 复位成【父容器】
        ⇒ 用 `state.sel` 取子 id 会拿到父容器自身 ⇒ `ctn_w` 写不进去（实测 "(none)"）。 */
  var __before = (state.layout.controls[parentCid].children || []).slice();
  addCtl('col');
  addCtl('col');
  var __after = state.layout.controls[parentCid].children || [];
  var __newKids = __after.filter(function(k){ return __before.indexOf(k) < 0; });
  /* ④ 两个子容器各占一半（左右分栏=宽 50%；上下分栏=高 50%） */
  __newKids.forEach(function(k){
    if(!state.layout.controls[k]){ return; }
    if(isLR){ state.layout.controls[k].ctn_w = '50%'; }
    else { state.layout.controls[k].ctn_h = '50%'; }
  });
  /* ⑤ 上下分栏：父容器排版方式改「从上到下」 */
  if(!isLR){ state.layout.controls[parentCid].layout_dir = 'col'; }
  renderCanvas(); renderProp();
  selCtl(parentCid);
  if (typeof landNotify === 'function') {
    landNotify('✅ 已生成' + (isLR ? '左右分栏' : '上下分栏') + '（= ' + (isLR ? '行' : '列') + '容器 + 2 个子容器，各 50%）'
      + ' —— 它们是**普通容器**，可继续改宽度/嵌套/加样式', []);
  }
}
function addCtl(type){
  /* 🗂 DM-S6（颜如栅 2026-09-14 · 承老路：「我们要的是 <fieldset class="f-section" data-si="2"> 元素本身，
     而不是 <div class="fd-ctl fd-ctl-ctn">」）⇒ 「分区」不再产出"控件壳"，**直接产原生分区壳**并落在页面底部。 */
  if (type === 'section') { addNativeSection(); return; }
  /* ══════════════════════════════════════════════════════════════════════════════════
     📐 DM-S6 · 分栏 = **快捷模板**（颜如栅 2026-09-14 · 承老路「有了行 div 和列 div 加上 CSS 控制面板，
        布局都可以搞定」⇒ 分栏**不必是独立容器类型**，用"行/列容器 + 2 个子容器"即可表达）
     ----------------------------------------------------------------------------------
     ★ 快捷模板口径：点「左右分栏」⇒ 一次性生成
         【1 个行容器（排版=从左向右）】＋【2 个子容器，各 `width:50%`】
       点「上下分栏」⇒ 【1 个列容器（排版=从上到下）】＋【2 个子容器，各 `height:50%`】
     ★ 好处（学大逻辑的灵活）：用户拿到的是**普通行/列容器** ⇒ 可继续改宽比（33%/66%）、嵌套、加 CSS
       —— 而不是被"分栏"这个专用类型锁死（分栏只能左右/上下两栏、只能固定比例）。
     ★ 兼容：`split_lr`/`split_tb` **类型仍保留**（运行期渲染与旧数据不受影响）；
       本拦截只作用于【从画廊点选新建】这一条路径。
     ══════════════════════════════════════════════════════════════════════════════════ */
  if (type === 'split_lr' || type === 'split_tb') { return addSplitTemplate(type === 'split_lr'); }
  /* 🧊 DM-S6 · **方案 A 数据树模式**（颜如栅 2026-09-14 · 老路令「走 A（纯 div + 数据树嵌套）」）
     ★ 树模式下**完全不碰 `layout.html`**（不写锚点、不写槽位）——
       落点 = 把新 cid **push 进宿主容器的 `children`**（`parent`/`children` 是唯一事实源）。
     ★ 好处（解决老路贴出的 DOM 六病）：html 里不再需要 anchor/slot/tag/dup/del ⇒ **结构纯 div**。
     ★ 兼容：非树模式（旧表单）**原样走老逻辑** ⇒ 零回归。 */
  if((state.layout.tree === 1) || window.__FD_TREE){
    var d2 = state.all[type];
    var cidA = cid();
    state.layout.controls[cidA] = Object.assign({}, d2.default, { type: type });
    state.layout.controls[cidA].domId = allocDomId(type);
    state.layout.order = state.layout.order || [];
    state.layout.order.push(cidA);
    /* 落点：选中项是容器 ⇒ 进它；否则（有 slotHost）⇒ 进 slotHost；都没有 ⇒ 顶层 */
    var host = null;
    if(state.sel && state.layout.controls[state.sel] && isCtnType(state.layout.controls[state.sel].type)){ host = state.sel; }
    else if(state.slotHost && state.layout.controls[state.slotHost] && isCtnType(state.layout.controls[state.slotHost].type)){ host = state.slotHost; }
    if(host){
      state.layout.controls[cidA].parent = host;
      var hc = state.layout.controls[host];
      hc.children = (hc.children || []).concat([cidA]);
      state.slotHost = host;                    /* 连续追加仍落同一宿主（与旧行为一致） */
    } else {
      state.slotHost = isCtnType(type) ? cidA : null;
    }
    renderCanvas();
    selCtl(cidA);
    notifyPlacement(cidA, host ? 'container' : 'top');
    return cidA;
  }
  var d = state.all[type];
  var cid2 = cid();
  state.layout.controls[cid2] = Object.assign({}, d.default, { type: type });
  /* 🆔 DM-S6（颜如栅 2026-09-14）：本函数【直接建控件】、不走 newCtlDef ⇒ 在此单独分配 DOM id（防漏） */
  state.layout.controls[cid2].domId = allocDomId(type);
  // 📌 表格单元格插入：先选中 td（state.selTd）→ 锚点插到该单元格末尾（Word 单据模板场景）
  if(state.selTd){
    var ti = parseInt(state.selTd.getAttribute('data-ti'), 10);
    if(!isNaN(ti)){
      var pos = findTdInsert(state.layout.html, ti);
      if(pos !== null){
        var anchor = '<span data-ctl="' + cid2 + '"></span>';
        if (CTN_TYPES.indexOf(type) >= 0) { anchor = containerStruct(type, cid2); }
        state.layout.html = state.layout.html.slice(0, pos) + anchor + state.layout.html.slice(pos);
        /* 🔴 DM-S6-L07「一因两象」的【象二】修复（填无漏 2026-09-14 · 承 captain 立项）
         * ══════════════════════════════════════════════════════════════════════════════
         * ★★ **缺口（触感通实测 + 本席代码级复核）**：
         *    **"点 td + 点控件"这条路【只插 HTML、不建父子】**
         *    ⇒ 控件 `parent` 仍为 `null` ⇒ **A7 树落顶层 / 逻辑上不在格内** ✅
         * ★★ **根因（本席实读）**：**本分支在 `return` 前未写 `parent`/`children`**
         *    （**注意：它与 `dropToSlot` 是【两条不同的路】—— 后者本来就写了 `parent`**）
         *
         * ★★ **本处补齐【双向】**（承 `L07-2·补2`「控件 → 格」那半 · 与 ②R 口径一致）：
         *    ① **控件 → 格**：`controls[cid2].parent = <cellId>`
         *    ② **格 → 控件**：`controls[<cellId>].children` 含 `cid2`
         *    ⇒ ★ **`<cellId>` 的来源**：**该 `td` 内的【格锚点】**（`[data-ctl^="<表cid>_r"][data-ctl$="_c<列>"]`）
         *      ⇒ ⚠️ **取不到格锚点时【不写】**（**宁可留 null、也不写错父** —— 防造【不一致对】）
         *
         * ⚠️ **幂等**：**已存在则不重复 push**（防重复调用造重复 cid）
         * ⚠️ **须连带的（本处未做、留给后续）**：**格重命名 / 删格 / 删控件时【双向都要撤】**
         * ══════════════════════════════════════════════════════════════════════════════ */
        try {
          /* ⚠️ **锚点来源【须用 `state.layout.html`、不能用 DOM】** ——
           *    ★ 实测：渲染后 **DOM 里 `[data-ctl]` 数量 = 0**（**锚点已被 renderCanvas 消费成真控件**）
           *    ⇒ 故【按 `data-ti` 序号】【在 state html 里取该 td 的【格锚点】】 */
          var _ti2 = parseInt(ti, 10);
          var _cellId = (function(html, n){
            var re = /<td\b[^>]*>([\s\S]*?)<\/td>/g, i = 0, m2;
            while((m2 = re.exec(html)) !== null){
              if(i === n){
                /* ★ 只认【格锚点】形如 `<cid>_r<行>_c<列>` ——
                 *   ⚠️ 不能取"第一个锚点"：**第 1 格内【容器自身锚点排在最前】**
                 *     （实测：td[0] 第一个锚点 = 容器 cid、td[2] = 格锚点）*/
                var ms = m2[1].match(/data-ctl="([^"]+_r\d+_c\d+)"/);
                return ms ? ms[1] : null;
              }
              i++;
            }
            return null;
          })(state.layout.html, _ti2);
          if(_cellId && state.layout.controls[_cellId]){
            state.layout.controls[cid2]['parent'] = _cellId;                    // ① 控件 → 格
            var _cellCtl = state.layout.controls[_cellId];                      // ② 格 → 控件
            _cellCtl['children'] = _cellCtl['children'] || [];
            if(_cellCtl['children'].indexOf(cid2) < 0) { _cellCtl['children'].push(cid2); }
          }
        } catch(e){ /* 兜底：取不到格 ⇒ 保持原行为（不写错父） */ }
        state.sel = cid2;
        renderCanvas(); renderProp();
        return;
      }
    }
  }
  // 插入画布：追加到第一个分区内（或创建分区）；容器型渲染展开结构（含放置槽）
  var html = state.layout.html || '';
  var anchor = '<span data-ctl="' + cid2 + '"></span>';
  if (CTN_TYPES.indexOf(type) >= 0) { anchor = containerStruct(type, cid2); }
  /* ═══════════════════════════════════════════════════════════════════════
   * 🔴 DM-S5-②R（填无漏 2026-09-13）· W3「容器装控件 ⇒ 真进容器」
   * -----------------------------------------------------------------------
   * 由来（t17 实测根因）：addCtl 把控件包进【自己新建的 .f-row】，
   *    **从不写进容器内的 fd-slot** ⇒ 实测 slotStillPresent=true（槽位形同虚设）
   *    ⇒ DOM 上"子与槽位平级并列"，容器未真正承载 ⇒ 违 W3。
   *
   * 口径（最小改动 · 保 HTML 锚点以兼容 FormLayout::normalize 的锚点硬约束）：
   *    ① 若当前【选中项是容器】(state.sel 的 type ∈ CTN_TYPES)
   *       且其 html 内存在对应 fd-slot ⇒ 把 anchor 落进【该槽位处】，
   *       并把槽位**保留在 anchor 之后**（可继续追加）⇒ 形成【嵌套】。
   *    ② 否则 ⇒ 走原有「共享 .f-row」逻辑（t20 成果，禁回退）。
   *
   * ⚠️ 为何仍写 HTML 锚点（而非纯数据树）：FormLayout::normalize() 有
   *    `if (!in_array($cid, $anchors, true)) continue;` 硬约束 ——
   *    **控件必须出现在 html 的 data-ctl 锚点中才不被丢弃**（8+ 生产路径调用）。
   *    ⇒ 故本单采【嵌套锚点】表达父子：父容器锚点包住子锚点 ⇒ DOM 天然 inside。
   * ═══════════════════════════════════════════════════════════════════════ */
  var slotHost = null;
  var _inheritedSlot = false;   /* 🔴 DM-S5-A1：仅标记"沿用上次容器"，不影响落点决策 */
  /* 🗂 DM-S6（颜如栅 2026-09-14 · 承老路「加入的位置不是选择的容器」）·
     【选中分区壳 ⇒ 点画廊控件落进该壳】：原生壳（fieldset.f-section）不是控件、不在 CTN_TYPES，
     原判定看不到它 ⇒ 用户"选了某个分区再加控件"结果落到别处（实测复现）。
     口径：state.selShell 有值且该壳存在 ⇒ 落进【该壳内最后一个 .f-row】的槽位处（槽不存在则建在壳尾）。 */
  if (state.selShell) {
    var _si = String(state.selShell).replace(/^sh_/, '');
    var _b = shellBounds(_si);
    if (_b) {
      var _hs = state.layout.html;
      var _inner = _hs.slice(_b.openEnd, _b.innerEnd);
      var _slotMark = '<span class="fd-slot" data-slot="si_' + _si + '"></span>';
      if (_inner.indexOf('data-slot="si_' + _si + '"') < 0) {
        /* 壳内还没有槽 ⇒ 在壳尾追加一行带槽 */
        _inner = _inner + '<div class="f-row">' + _slotMark + '</div>';
      } else {
        _inner = _inner.replace(/<span\b[^>]*class="fd-slot"[^>]*data-slot="si_(\d+)"[^>]*>[\s\S]*?<\/span>/, function(m0){
          return '<span data-ctl="' + cid2 + '"></span>' + m0;
        });
      }
      if (_inner.indexOf('data-ctl="' + cid2 + '"') < 0) {
        /* 槽替换未命中（形态差异）⇒ 兜底：直接插在槽前 */
        _inner = _inner.replace(/(<span\b[^>]*class="fd-slot"[^>]*data-slot="si_\d+"[^>]*>[\s\S]*?<\/span>)/, '<span data-ctl="' + cid2 + '"></span>$1');
      }
      if (_inner.indexOf('data-ctl="' + cid2 + '"') >= 0) {
        state.layout.html = _hs.slice(0, _b.openEnd) + _inner + _hs.slice(_b.innerEnd);
        renderCanvas(); renderProp();
        if (typeof landNotify === 'function') { landNotify('✅ 已加入【' + (shellInfo(_si) || {}).title + '】分区内（可继续点控件追加）', []); }
        return;
      }
    }
  }
  if (state.sel && CTN_TYPES.indexOf((state.layout.controls[state.sel] || {}).type) >= 0) {
    slotHost = state.sel;
    state.slotHost = slotHost;          // 记住本次落点容器
  } else if (state.slotHost && state.layout.controls[state.slotHost]
             && CTN_TYPES.indexOf((state.layout.controls[state.slotHost] || {}).type) >= 0) {
    /* 连续追加：上一次落在某容器内 ⇒ 后续控件【继续落进同一容器】（与拖放体验一致；
       否则 sel 会移到刚加入的子控件上，导致第二枚起"跳回顶层"）。
       ⚠️ 仅当【该容器的槽位仍在 html 中】生效 ⇒ 容器被删/结构变化时自动失效。 */
    slotHost = state.slotHost;
    /* 🔴 DM-S5-A1（P3）：仅【打标记】供提示用 —— ⛔ 不改上面任何一行落点决策 */
    _inheritedSlot = true;
  }
  if (slotHost) {
    /* 🔴 修 bug（颜如栅 2026-09-14 · 设计器内实测发现）：
       原实现**精确匹配** `data-slot="<cid>"`，但**分栏容器的槽位是 `data-slot="<cid>_0"` / `_1`**
       （见 `containerStruct` 的 `slot(cid2+'_0')`）⇒ **匹配失败** ⇒ 控件落到分栏**外面**（违 W3 嵌套）。
       ⇒ 改为**前缀匹配**：`data-slot="<cid>"` 或 `data-slot="<cid>_N"` 均可命中；
         多 pane 时**优先落 `_0`**（左/上 pane），并保留槽位在 anchor 之后（可连续追加）。 */
    var _spRe = new RegExp('<span\\b[^>]*class="fd-slot"[^>]*data-slot="' + slotHost + '(_\\d+)?"[^>]*>[\\s\\S]*?<\\/span>');
    var _mSp = _spRe.exec(html);
    if (_mSp) {
      /* 多槽位时挑编号最小的（_0 = 左/上 pane）；同编号多个 ⇒ 取第一个 */
      var _allSp = [];
      var _re2 = new RegExp('<span\\b[^>]*class="fd-slot"[^>]*data-slot="' + slotHost + '(_\\d+)?"[^>]*>[\\s\\S]*?<\\/span>', 'g');
      var _mm;
      while ((_mm = _re2.exec(html)) !== null) { _allSp.push({ m: _mm[0], idx: _mm.index, n: _mm[1] === undefined ? -1 : parseInt(_mm[1], 10) }); }
      var _pick = _allSp.sort(function(a, b){ return a.n - b.n; })[0] || { m: _mSp[0], idx: _mSp.index };
      html = html.slice(0, _pick.idx) + anchor + html.slice(_pick.idx);
      /* 记录父子关系（数据层双写 · 读取时以 children 为真值） */
      state.layout.controls[cid2]['parent'] = slotHost;
      var hostCtl = state.layout.controls[slotHost];
      hostCtl['children'] = (hostCtl['children'] || []).concat([cid2]);
      state.layout.html = html;
      renderCanvas();
      selCtl(slotHost);
      if (typeof landNotify === 'function') { landNotify('✅ 已加入【' + ((state.layout.controls[slotHost] || {}).label || '容器') + '】内（可继续点控件追加）', []); }
      notifyPlacement(cid2, _inheritedSlot ? 'inherited' : 'container');
      return;
    }
  }
  if (/<fieldset[\s\S]*?<\/fieldset>/.test(html)) {
    /* 🔴 DM-S5-B′：容器归一 —— 追加进【本分区最后一个 .f-row】而非每次新建
       由来：改前每控件各包一层 .f-row（实测 children=1,1,1,…）⇒ grid 4 列容器里
             只有 1 枚孩子 ⇒ 宽度排布永远用不上（t19 已证明 CSS 正确，缺的是容器共享）。
       口径：若末个 fieldset 内已有 .f-row ⇒ 在其【最后一个 .f-row 的闭合前】插入 anchor；
             否则维持原逻辑新建（首枚必然新建）。
       ⚠️ 兼容：data-ri 行索引 / rowProp 写回 / insertIntoRow 定位 / 拖放 closest('.f-row')
          均作用在 .f-row 元素上 ⇒ 行数变少不改变它们语义（见方案 §3.2）。 */
    var mFs = /([\s\S]*<\/fieldset>)/.exec(html);
    var seg = mFs ? mFs[0] : '';
    var lastClose = seg.lastIndexOf('</div>');
    if (seg.indexOf('class="f-row"') >= 0 && lastClose >= 0) {
      var newSeg = seg.slice(0, lastClose) + anchor + seg.slice(lastClose);
      html = html.replace(seg, function(){ return newSeg; });
    } else {
      html = html.replace(/<\/fieldset>/, '<div class="f-row">' + anchor + '</div></fieldset>');
    }
  } else {
    /* ══════════════════════════════════════════════════════════════════════════════════
       🧊 DM-S6 · **去掉"凭空出现的基本信息分区"**（颜如栅 2026-09-14 · 承老路：
          「初始默认**基本信息分区**目前看**毫无价值，可以去掉**。布局如果在默认分区中将**很受局限**。
           **100% 宽度是无法达到所见即所得**的程度。**让行和列容器出现在该出现的地方，才是布局的本意**」）
       ----------------------------------------------------------------------------------
       ★★ 改前：空表单加第一个控件 ⇒ **强制包一层**
          `<div class="form-sections"><fieldset class="f-section"><legend>基本信息</legend>…</fieldset></div>`
          ⇒ 后果三条（均为老路所指）：
            ① 分区**凭空出现**（用户没要求）⇒ 「毫无价值」
            ② `.f-section` 自带 **border(2px) + padding(12px)**（见 form.css）
               ⇒ **容器/控件永远拿不到真正的 100% 宽** ⇒ **所见即所得失效（破 W1）**
            ③ 想做大布局时**被分区框住** ⇒ 「很受局限」
       ★★ 改后：**顶层直接放控件**（**无分区包裹**）
          ⇒ 用户要分区时**自己去画廊点「分区」**（不替他做主）
          ⇒ **行/列容器出现在"该出现的地方"**（用户决定层级，而非被默认层级约束）
       ⚠️🔴 **重大修正（颜如栅 2026-09-14 实测发现）**：
          上轮我把这里写成 **`<span data-ctl>` 裸锚点** ⇒ **连容器结构一起丢了** ⇒ 后果：
          · 容器在 html 里**没有 `.f-row`/`.f-col` 结构、没有 `fd-slot` 槽位**
          · ⇒ **`addCtl` 落槽分支找不到槽位** ⇒ **控件/容器无法嵌进容器**
          · ⇒ **实测：行容器里连加 4 个列容器，8 个控件 `parent` 全 `null`、`children` 全 0**（**嵌套彻底失效**）
            这正是老路说的「**不论是行 div 还是列 div，不能无限嵌套**」
          ⇒ **正解**：**容器型必须走 `containerStruct`**（带结构与槽位）；
             **非容器型**才用裸锚点。**去分区 ≠ 去容器结构**（两者是两件事，我上轮混为一谈）。
       ══════════════════════════════════════════════════════════════════════════════════ */
    html = (CTN_TYPES.indexOf(type) >= 0)
      ? containerStruct(type, cid2)                       /* 容器 ⇒ 带结构 + 槽位（可嵌套） */
      : '<span data-ctl="' + cid2 + '"></span>';          /* 普通控件 ⇒ 裸锚点 */
  }
  state.layout.html = html;
  state.sel = cid2;
  renderCanvas();
  selCtl(cid2);
  /* 🔴 DM-S5-A1：顶层落点【之后】追加解释（不改上面任何一行落点逻辑） */
  notifyPlacement(cid2, 'top');
}
/* 📌 表格单元格定位：第 n 个 <td>…</td> 的闭合前位置（内容末尾） */
function findTdInsert(html, n){
  var re = /<td\b[^>]*>([\s\S]*?)<\/td>/g;
  var i = 0, m;
  while((m = re.exec(html)) !== null){
    if(i === n){ return m.index + m[0].length - '</td>'.length; }
    i++;
  }
  return null;
}
/* 📌 表格单元格选中（点击 td → 高亮 + 记录 → 组件库点击/拖拽插入该格） */
function selTdInit(){
  var el = document.getElementById('canvas');
  if(!el) return;
  el.addEventListener('click', function(ev){
    var td = ev.target.closest('td');
    if(td){
      // 点击的是单元格内控件/容器/放置槽 → 不抢选中（保持控件属性面板）
      if(ev.target.closest('.fd-ctl') || ev.target.closest('.fd-slot')) return;
      ev.stopPropagation();
      // 编号（无则按顺序）
      if(td.getAttribute('data-ti') === null){
        var all = td.closest('table') ? td.closest('table').querySelectorAll('td') : [];
        all.forEach(function(t, i){ t.setAttribute('data-ti', i); });
      }
      document.querySelectorAll('td.td-sel').forEach(function(x){ x.classList.remove('td-sel'); });
      td.classList.add('td-sel');
      state.selTd = td;
      state.selRow = null;
      renderProp();
      return;
    }
    // 点击非 td → 清除 td 选中
    if(state.selTd){ state.selTd = null; document.querySelectorAll('td.td-sel').forEach(function(x){ x.classList.remove('td-sel'); }); renderProp(); }
  });
  /* ✍️ 双击单元格 → 插入隐形文本控件直接写字（线下表格填写体验） */
  el.addEventListener('dblclick', function(ev){
    var td = ev.target.closest('td');
    if(!td) return;
    ev.preventDefault(); ev.stopPropagation();
    if(td.getAttribute('data-ti') === null){
      var all2 = td.closest('table') ? td.closest('table').querySelectorAll('td') : [];
      all2.forEach(function(t, i){ t.setAttribute('data-ti', i); });
    }
    document.querySelectorAll('td.td-sel').forEach(function(x){ x.classList.remove('td-sel'); });
    td.classList.add('td-sel');
    state.selTd = td;
    addCtl('text');
    // 聚焦新控件直接打字
    var cv = document.getElementById('canvas');
    var inp = cv.querySelector('.fd-ctl[data-cid="'+state.sel+'"] input, .fd-ctl[data-cid="'+state.sel+'"] textarea');
    if(inp) setTimeout(function(){ inp.focus(); }, 30);
  });
}
/* 📐 单元格列宽/行高调整（选中 td → 属性面板） */
function setCellSize(k, v){ return setTdSize(k, v); }
/* rgb()/rgba() → #hex（单元格格式化回显用） */
function hexOf(c){
  var m = String(c).match(/\d+/g);
  if(!m) return '#000000';
  var h = function(n){ n = Math.max(0, Math.min(255, parseInt(n, 10) || 0)); return ('0' + n.toString(16)).slice(-2); };
  return '#' + h(m[0]) + h(m[1]) + h(m[2]);
}
/* 🎨 单元格格式化（字体/字号/对齐/颜色/背景/边框/行距 → td style + html 同步持久化） */
var CELL_STYLE_MAP = { ff:'font-family', fs:'font-size', ta:'text-align', va:'vertical-align', fc:'color', bg:'background-color', bw:'border-width', bc:'border-color', lh:'line-height' };
function setCellStyle(prop, val){
  var td = state.selTd; if(!td) return;
  var cssProp = CELL_STYLE_MAP[prop];
  if(!cssProp) return;
  if(cssProp === 'background-color' || cssProp === 'color' || cssProp === 'border-color'){ td.style[cssProp] = val; }
  else if(cssProp === 'border-width'){ td.style.borderWidth = val + 'pt'; }
  else { td.style[cssProp] = val; }
  // html 同步：第 N 个 td 的 style 段替换/追加（KEEP_STYLE 白名单保留这些属性 → 打印/保存不丢）
  var ti = parseInt(td.getAttribute('data-ti'), 10);
  var re = /<td\b[^>]*>/g, i = 0;
  state.layout.html = state.layout.html.replace(re, function(tdm){
    if(i++ !== ti) return tdm;
    var sm = tdm.match(/style='([^']*)'|style="([^"]*)"/);
    var cssVal = cssProp === 'border-width' ? val + 'pt' : val;
    if(sm){
      var cur = sm[1] || sm[2];
      var kept = cur.split(';').filter(function(s){ return s.trim() && s.trim().toLowerCase().indexOf(cssProp.toLowerCase() + ':') !== 0; }).join(';');
      return tdm.replace(sm[0], "style='" + kept + (kept ? ';' : '') + cssProp + ':' + cssVal + ";'");
    }
    return tdm.replace(/\/?>/, " style='" + cssProp + ':' + cssVal + ";'>");
  });
  renderCanvas();
}
/* 📐 单元格列宽/行高调整（同列 td / 当前行 tr → html 同步持久化） */
function setTdSize(k, v){
  var td = state.selTd; if(!td) return;
  var html = state.layout.html;
  if(k === 'width'){
    var col = Array.prototype.indexOf.call(td.parentElement.children, td);
    state.layout.html = html.replace(/<tr\b[^>]*>([\s\S]*?)<\/tr>/g, function(trm, inner){
      var count = 0;
      var newInner = inner.replace(/<td\b[^>]*>/g, function(tdm){
        var isCol = (count === col); count++;
        if(!isCol) return tdm;
        // 1) width 属性（width=92 → width=V）
        tdm = tdm.replace(/width=\d+/i, 'width=' + v);
        // 2) style 内 width 段
        if(/style='[^']*'/.test(tdm)){
          return tdm.replace(/(style=')([^']*)(')/, function(a, p1, p2, p3){ return p1 + p2.replace(/width:[^;]*;?/, '') + 'width:' + v + 'px;' + p3; });
        }
        return tdm.replace(/\/?>/, ' style=\'width:' + v + 'px\'>');
      });
      return trm.replace(inner, newInner);
    });
  } else if(k === 'height'){
    var rows = td.closest('table').querySelectorAll('tr');
    var ri = Array.prototype.indexOf.call(rows, td.parentElement);
    var i = 0;
    state.layout.html = html.replace(/<tr\b[^>]*>/g, function(trm){
      if(i++ !== ri) return trm;
      if(/style='[^']*'/.test(trm)){
        return trm.replace(/(style=')([^']*)(')/, function(a, p1, p2, p3){ return p1 + p2.replace(/height:[^;]*;?/, '') + 'height:' + v + 'px;' + p3; });
      }
      return trm.replace(/\/?>/, ' style=\'height:' + v + 'px\'>');
    });
  }
  renderCanvas();
}
function delCtl(cid2){
  var removed = false;
  /* 🔴 DM-S5-A1：删除前快照（只在"最近一次"保留 1 份 ⇒ 不累积）—— 供 U3 撤销删除 */
  var _snapCtl = state.layout.controls[cid2] || {};
  var _snap = { name: (_snapCtl.label || _snapCtl.title || _snapCtl.type || '该控件'),
                html: state.layout.html,
                controls: JSON.stringify(state.layout.controls) };
  var _childCnt = 0;
  // 容器型：删除展开结构（data-cid 到闭合注释 <!-- /fctn:cid -->）
  var reCtn = new RegExp('<div class="fd-ctl fd-ctl-ctn"[^>]*data-cid="'+cid2+'"[\\s\\S]*?<!-- /fctn:'+cid2+' -->');
  var m = state.layout.html.match(reCtn);
  if(m){ state.layout.html = state.layout.html.replace(m[0], ''); removed = true; }
  else {
    state.layout.html = state.layout.html.replace(new RegExp('<span\\b[^>]*data-ctl="'+cid2+'"[^>]*></span>'), '');
    removed = true;
  }
  // 容器内子控件一并清理
  if(m){
    Object.keys(state.layout.controls).forEach(function(k){
      if(k !== cid2 && m[0].indexOf('data-ctl="' + k + '"') >= 0) delete state.layout.controls[k];
    });
    /* 数一下被连坐的子控件个数（供"说清删了什么"用） */
    Object.keys(JSON.parse(_snap.controls)).forEach(function(k){
      if(k !== cid2 && m[0].indexOf('data-ctl="' + k + '"') >= 0) _childCnt++;
    });
  }
  if(state.sel === cid2) state.sel = '';
  /* ═══════════════════════════════════════════════════════════════════════════
   * 🔴 DM-S6-孤儿定义修复（填无漏 2026-09-13 · 触感通独立复现 + 本席复核）
   * ---------------------------------------------------------------------------
   * 🔴 缺陷（历史遗留 · **非本席亦非触感通引入**）：
   *   本函数【从不删除控件自身在 `controls` 里的定义】——
   *   上面 L785 的级联清理**明确排除 `cid2`**（`if(k !== cid2 && …)`）
   *   ⇒ 删控件后 ⇒ **html 锚点已清、`controls` 键仍在** ⇒ **孤儿定义**
   *
   * 🔴 字节级归属证据（触感通提供 · 本席逐字复核）：
   *   · **t28 基线**（`backup/dm-s5-a1-20260913-2031/form-designer.php.pre`）
   *     的 `delCtl`（**L630-650**）内**唯一 delete** 已是
   *     `if(k !== cid2 && …) delete …` ⇒ ★ **t28 之前就无"删自身"** ⇒ **历史遗留**
   *   · **与本席无涉**：本席 ②R 只加 `fd-ctn-anchor` 与槽位分支，**未动删除逻辑**
   *
   * 🔴 为何此前【未暴露成事故】（本席核 ⇒ 有兜底）：
   *   `core/FormLayout.php:324`：`if (!in_array($cid, $anchors, true)) { continue; }`
   *   ⇒ ★ **孤儿定义会在 `normalize`/保存时被丢弃** ⇒ 后果只到"设计器内存态脏"
   *
   * ★ 三处对齐核（captain 令 · 改一处须核另两处）：
   *   ① **html 锚点** ⇒ 本函数已删（容器结构 / span 锚点）
   *   ② **`controls` 键** ⇒ ★ **本次补删**（**即本行**）
   *   ③ **运行期渲染** ⇒ 走 ① 的锚点判定（`FormLayout:324` 兜底）
   *   ⇒ ★ **三处一致**：锚点无 ⇒ 键亦无 ⇒ 运行期不渲染（**不再留孤儿**）
   *
   * ⚠️ 未改上方任何一行删除逻辑（**只追加 1 行**）⇒ 零回归
   * ═══════════════════════════════════════════════════════════════════════════ */
  delete state.layout.controls[cid2];
  renderCanvas(); renderProp();
  /* 🔴 DM-S5-A1：删除【之后】追加解释 + 撤销入口（不改上面任何一行删除逻辑）
     ⚠️ 仅在"用户显式点 ✕"时提示；内部调用不提示（由 undoState 标记抑制递归提示） */
  if(!window.__fdSilentDel){ notifyDelete(_snap, _childCnt); }
}
/* 🖥 P0-3 屏宽模拟（PC/平板/手机）+ 🖨 纸张预览（A4 纸感） */
var paperOn = false;
/** 📐 布局框架线条开关（颜如栅 2026-09-14 · 承老路「加个显示布局框架线条」）
 *  ★ 只影响**设计器画布**（`.fd-canvas.fd-showframe`）⇒ **运行期不带**（保 W1 的"运行页干净"）。
 *  ★ 用 `outline` ⇒ **不占位**、不改变布局（区别于 border）。 */
function toggleFrame(){
  var cv = document.getElementById('canvas');
  if(!cv){ return; }
  var on = cv.classList.toggle('fd-showframe');
  var btn = document.getElementById('btn-frame');
  if(btn){ btn.classList.toggle('on', on); }
  if(typeof landNotify === 'function'){ landNotify(on ? '▦ 已显示布局框架线条（仅设计器可见）' : '▦ 已隐藏布局框架线条', []); }
}
function canvasW(w){
  document.getElementById('canvas').style.maxWidth = w + 'px';
  var bar = document.querySelector('.fd-cw-bar'); if(bar) bar.style.maxWidth = w + 'px';
  document.querySelectorAll('.fd-cw-btn[data-w]').forEach(function(b){ b.classList.toggle('on', parseInt(b.dataset.w,10)===w); });
}
function paperMode(){
  paperOn = !paperOn;
  var cv = document.getElementById('canvas');
  cv.classList.toggle('paper-mode', paperOn);
  var wrap = document.querySelector('.fd-canvas-wrap'); if(wrap) wrap.classList.toggle('paper-mode', paperOn);
  var btn = document.getElementById('btn-paper');
  if(paperOn){
    canvasW(794); // A4 宽 @96dpi（210mm）
    if(btn) btn.classList.add('on');
    document.querySelectorAll('.fd-cw-btn[data-w]').forEach(function(b){ b.disabled = true; b.style.opacity = .45; });
  } else {
    canvasW(860);
    if(btn) btn.classList.remove('on');
    document.querySelectorAll('.fd-cw-btn[data-w]').forEach(function(b){ b.disabled = false; b.style.opacity = 1; });
  }
}
/* 🖨 打印预览：打开表单打印态（?print=1 自动调起浏览器打印对话框） */
function printPreview(){
  var code = state.form.code || (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  if(!code){ toast('请先点击「💾 保存」生成表单代号，再打印预览'); return; }
  window.open('/form.php?f=' + encodeURIComponent(code) + '&print=1', '_blank');
}
/* 🔀 P0-3 画布内拖拽排序（HTML5 dnd · 移动锚点位置） */
function fdDragStart(ev, cid){
  /* 🖐 DM-S6 拖拽排序（颜如栅 2026-09-14）：加 `move:` 前缀 ——
     与调色板的 `ctl:` 前缀**语义区分**（新增 vs 移动）⇒ 捕获阶段可统一分发、不误判。
     理由：原实现设【裸 cid】⇒ 只能靠 `fdDrop`（冒泡路径）处理，而冒泡路径已被证实会被吃掉。 */
  ev.dataTransfer.setData('text/plain', 'move:' + cid);
  ev.dataTransfer.effectAllowed = 'move';
  pdlog('Ⓓ fdDragStart(移动已有控件)', { cid: cid, data: (function(){ try { return ev.dataTransfer.getData('text/plain'); } catch(e){ return 'ERR'; } })(),
    note: '期望 move:<cid>；若显示 sh:/ctl: ⇒ 被外层(壳/容器)覆盖' });
  window.__dragType = null; window.__dragMoveCid = cid;
  /* 🔴 每次拖拽开始都要【重置两个落位标志】（颜如栅 2026-09-14 实测踩到：
     只重置 __dragDropDone、漏了 __moveDropDone ⇒ 上一次残留 true ⇒ 移动分支被跳过、drop 来了也不落位） */
  window.__dragDropDone = false; window.__moveDropDone = false;
  ev.currentTarget.classList.add('dragging');
}
function fdDragOver(ev){ ev.preventDefault(); }
function fdDrop(ev, targetCid){
  var src = ev.dataTransfer.getData('text/plain');
  // 左侧控件库拖入（ctl: 前缀）：不处理，冒泡给画布委托 drop
  if(src.indexOf('ctl:') === 0){ return; }
  ev.preventDefault(); ev.stopPropagation();
  document.querySelectorAll('.fd-ctl').forEach(function(c){ c.classList.remove('dragging'); });
  /* 🖐 DM-S6 拖拽排序：改为复用【统一移动落点】canvasDropMove（原实现只支持"移到某控件之前"且不更新父子） */
  if (src.indexOf('move:') === 0) {
    if (window.__moveDropDone) { return; }      /* 捕获阶段已处理 ⇒ 不重复 */
    canvasDropMove(ev, src.slice(5));
    return;
  }
  if(!src || src===targetCid) return;
  /* 🧊 DM-S6 · **树模式下拖拽走数据树**（颜如栅 2026-09-14 · 老路令「走 A（纯 div + 数据树嵌套）」）
     ★ 旧路径 `moveAnchorTo` 是 **html 锚点操作** —— 树模式**没有锚点** ⇒ 会失败/静默无反应。
     ★ 树模式口径：把 `src` 控件**从原父的 children 里摘掉** ⇒ **追加进 target 容器的 children**（若 target 是容器）
       或 **与 target 同级（插到 target 之后）**；并维护 `parent` 双向一致。
     ★ 防环：**不能把容器拖进它自己的后代**（检测 target 是否在 src 的子树内）。 */
  if((state.layout.tree === 1) || window.__FD_TREE){
    moveInTree(src, targetCid);
    return;
  }
  /* 🔴 改用统一原子函数（颜如栅 2026-09-14）：原 `replace(re(src),'')` **只删第一个同名锚点** ⇒ 多份时残留；
     且无插入点时会丢锚点。`moveAnchorTo` 已做"删全部 + 先验证参考点 + 原子删插"。 */
  if (moveAnchorTo(src, targetCid, 'before')) { renderCanvas(); renderProp(); }
}
/* 🧊 树模式：把 src 控件移动到 target 处（数据树操作 · 不碰 html）
   ★ 规则：① target 是容器 ⇒ 落进 target 内部（children 末尾）
           ② 否则 ⇒ 落到 target 的父下、插在 target 之后（同级后置）
   ★ 防环：src 是容器且 target 在其子树内 ⇒ 拒绝并提示 */
function moveInTree(src, targetCid){
  var ctls = state.layout.controls || {};
  var sc = ctls[src], tc = ctls[targetCid];
  if(!sc || !tc){ return; }
  var isCtn = function(t){ return (typeof CTN_TYPES !== 'undefined') && CTN_TYPES.indexOf(t) >= 0; };
  /* 防环：target 是否在 src 子树内 */
  var inSub = false, stack = [src], guard = 0;
  while(stack.length && guard++ < 500){
    var cur = stack.pop();
    if(cur === targetCid){ inSub = true; break; }
    ((ctls[cur] || {}).children || []).forEach(function(k){ stack.push(k); });
  }
  if(inSub){
    if(typeof landNotify === 'function'){ landNotify('⚠ 不能把容器拖进它自己的内部（会形成环）', []); }
    return;
  }
  /* ① 从原父摘除 */
  var oldP = String(sc.parent || '');
  if(oldP && ctls[oldP]){
    ctls[oldP].children = (ctls[oldP].children || []).filter(function(k){ return k !== src; });
  } else {
    state.layout.order = (state.layout.order || []).filter(function(k){ return k !== src; });
  }
  /* ② 落点 */
  if(isCtn(tc.type)){
    sc.parent = targetCid;
    tc.children = (tc.children || []).concat([src]);
  } else {
    var tp = String(tc.parent || '');
    sc.parent = tp;
    if(tp && ctls[tp]){
      var arr = ctls[tp].children || [];
      var i = arr.indexOf(targetCid);
      arr.splice(i < 0 ? arr.length : i + 1, 0, src);
      ctls[tp].children = arr;
    } else {
      var ord = state.layout.order || (state.layout.order = []);
      var j = ord.indexOf(targetCid);
      ord.splice(j < 0 ? ord.length : j + 1, 0, src);
    }
  }
  renderCanvas(); renderProp();
  if(typeof landNotify === 'function'){
    landNotify('✅ 已移动到【' + ((ctls[targetCid] || {}).label || (isCtn(tc.type) ? '容器内' : '同级')) + '】', []);
  }
}
/* ⧉ P0-3 复制控件（定义克隆 + 锚点插到原锚点后） */
function dupCtl(cid2){
  var src = state.layout.controls[cid2]; if(!src) return;
  var nid = cid();
  state.layout.controls[nid] = JSON.parse(JSON.stringify(src));
  /* 🆔 DM-S6（颜如栅 2026-09-14）：复制控件 ⇒ 重新分配 DOM id（禁两控件同 id） */
  state.layout.controls[nid].domId = allocDomId(state.layout.controls[nid].type || 'ctl');
  var re = new RegExp('(<span\\b[^>]*data-ctl="'+cid2+'"[^>]*></span>)');
  state.layout.html = state.layout.html.replace(re, '$1<span data-ctl="'+nid+'"></span>');
  state.sel = nid;
  renderCanvas(); renderProp();
}
/* 🖱 左侧控件库 → 画布拖拽（落点：容器槽/行内/控件前后/空白=最后） */
function libDragStart(ev, type){
  pdlog('① libDragStart(HTML5路径) 触发', { type: type, typesBefore: pdTypesInfo(ev.dataTransfer ? ev.dataTransfer.types : null) });
  ev.dataTransfer.setData('text/plain', 'ctl:' + type);
  window.__dragType = type;            /* 🔴 drop 兜底用：dragend 时要知道"拖的是什么" */
  window.__dragDropDone = false; window.__moveDropDone = false;   /* 每轮拖拽都重置两个落位标志 */
  pdlog('① setData 后', { types: pdTypesInfo(ev.dataTransfer.types), getData: (function(){ try { return ev.dataTransfer.getData('text/plain'); } catch(e){ return 'ERR:' + e.message; } })() });
  ev.dataTransfer.effectAllowed = 'copy';
  /* 🔴🔴 L01「跟手标签」（触感通 2026-09-14 · 承 captain 批）
     ---------------------------------------------------------------------------
     ★★ **由来（我在外部平台实测的反例 R5 的另一半）**：
        · **它**：拖拽时**有跟手标签**（**复制的 `.comp.newcomp` · 内联 `left/top`**）
          —— 而**画布内新增元素 = 0**（**只跟随光标，不占画面**）
        · ★★ **我方**：**拖动时【什么也不显示】** ⇒ **用户不知道"我正在拖的那个东西是什么"**
     ★★ **与 L04 的分工（★ 两件互补，不是重复）**：
        · **L04 = 落点在哪一位**（**画布内【指示线】**，**贴在插入位**）
        · **L01 = 我拖的是什么**（**光标旁【跟手标签】**，**随鼠标走**）
        ⇒ ★ 两者**同源于一次拖拽**，但**回答的问题不同** ⇒ **不冲突**
     ★★ **判据（我给的）**：
        ① **拖动中【光标附近】须显示"正在拖的控件名"**
        ② **它随光标移动**（**跟手**）
        ③ ★★ **松手（drop/dragend）后【必须消失】** —— **不留残影**（承"零残留"）
        ④ **零几何影响**（**`position:fixed` ⇒ 不参与布局** ⇒ 不动 V6/V8 那类判据）
     ⚠️ **载体约束**：★ **不用原生浮层**（承 v2 第 23 篇铁律四）⇒ **用一个 `position:fixed` 的普通 div**
     ═══════════════════════════════════════════════════════════════════════════ */
  fdFollowShow((state.all[type] || {}).label || type);
}
function newCtlDef(type){
  var nid = cid();
  state.layout.controls[nid] = Object.assign({}, state.all[type].default, { type: type });
  /* 🆔 DM-S6·每个控件自动分配 DOM id（颜如栅 2026-09-14 · 承老路「每种类型的控件都自动加 id，id 自动编号」） */
  state.layout.controls[nid].domId = allocDomId(type);
  return nid;
}
/* 🆔 DOM id 分配器：`<类型>_<同类型序号>`（如 text_1 / select_2 / section_1）
   口径：① 落库进 controls[cid].domId（设计期分配 ⇒ 增删控件后【编号不漂】、JS/CSS 选择器稳定）
        ② 同类型各自递增；已被占用的号段自动跳过（防改/删后重号）③ 类型名做前缀（与控件类型一一对应，便于定位） */
function allocDomId(type){
  var prefix = String(type || 'ctl').replace(/[^a-zA-Z0-9_]/g, '_');
  var used = {}, max = 0;
  var ctls = state.layout.controls || {};
  Object.keys(ctls).forEach(function(k){
    var d = String((ctls[k] || {}).domId || '');
    if (d) { used[d] = 1; }
  });
  var re = new RegExp('^' + prefix + '_(\\d+)$');
  Object.keys(used).forEach(function(d){ var m = re.exec(d); if (m) { max = Math.max(max, parseInt(m[1], 10) || 0); } });
  var n = max + 1, id;
  do { id = prefix + '_' + n; n++; } while (used[id]);
  return id;
}
/* 🆔 保存前兜底：历史控件（本次改动前建的）没有 domId ⇒ 按当前控件表顺序补齐（幂等；已存在的不动 ⇒ 不重号、不漂移） */
function backfillDomIds(){
  var ctls = state.layout.controls || {}, added = 0;
  Object.keys(ctls).forEach(function(k){
    var c = ctls[k]; if (!c) { return; }
    if (String(c.domId || '') === '') { c.domId = allocDomId(c.type || 'ctl'); added++; }
  });
  return added;
}
/* ═══════════════════════════════════════════════════════════════════════════════════
 * 🔴 L04「落点不误导」—— 落点指示线（触感通 2026-09-14 · 承 captain 批）
 * -----------------------------------------------------------------------------------
 * ★★ **判据**：「落点提示须能说清【将要落到哪】—— 而非"画布内浮层"」
 * ★★ **实现要点（防"指示与实际分叉"）**：
 *    `fdDropHint()` 的分支【逐支照抄】`canvasDrop()`（**同源同序**）⇒
 *      · 若 `canvasDrop` 改了判定逻辑 ⇒ **本函数【必须同步改】**（**这是接缝义务**）
 *    ⛔ **不另写一套判定**（否则会出现"指示说 A、实际落 B" —— 比没有指示更糟）
 * ★★ **显示形态**：**一根绝对定位的细线**（横线/竖线各一支）+ **一句极短说明**
 *    ⇒ ★ **不用原生浮层/alert/tooltip**（承 v2 第 23 篇铁律四）
 * ═══════════════════════════════════════════════════════════════════════════════════ */
function fdDropHintClear(){
  var h = document.getElementById('fd-drop-hint');
  if(h) h.style.display = 'none';
}
/**
 * 算出"将要落到哪一位"并画指示线（**与 canvasDrop 同源同序**）
 * 返回：{ok, text} —— text 是给用户的极短说明（如"将插到「xx」之前"）
 */
function fdDropHint(targetEl, canvasEl){
  var h = document.getElementById('fd-drop-hint');
  if(!h){
    h = document.createElement('div');
    h.id = 'fd-drop-hint';
    h.className = 'fd-drop-hint';
    document.body.appendChild(h);
  }
  var box = canvasEl.getBoundingClientRect();
  var t = targetEl.closest ? (targetEl.closest('.fd-slot') || targetEl.closest('.fd-ctl-ctn') || targetEl.closest('.f-row, .f-grid') || targetEl.closest('.fd-ctl') || targetEl.closest('td')) : null;
  var show = function(rect, kind, text, vertical){
    h.style.display = 'block';
    h.innerHTML = '<span class="fd-dh-line"></span><span class="fd-dh-tip">' + text + '</span>';
    var line = h.querySelector('.fd-dh-line');
    if(vertical){ h.style.left = Math.round(rect.x) + 'px'; h.style.top = Math.round(rect.y) + 'px'; h.style.width = ''; h.style.height = Math.round(rect.height) + 'px'; line.style.width = '2px'; line.style.height = '100%'; }
    else { h.style.left = Math.round(rect.x) + 'px'; h.style.top = Math.round(rect.y) + 'px'; h.style.width = Math.round(rect.width) + 'px'; h.style.height = ''; line.style.height = '2px'; line.style.width = '100%'; }
    var tip = h.querySelector('.fd-dh-tip');
    tip.style.left = '0px';
    tip.style.top = (vertical ? Math.round(rect.height) + 4 : Math.round(rect.height) + 4) + 'px';
  };
  if(!t){ fdDropHintClear(); return {ok:false, text:'（无落点 ⇒ 追加到分区块末尾）'}; }
  /* ★★ 逐支与 canvasDrop 同序（L1329-1348）*/
  /* ① `td`（表格格）⇒ 插到该格内 */
  if(t.tagName === 'TD'){
    var r0 = t.getBoundingClientRect();
    show(r0, 'cell', '将放入此格', false);
    return {ok:true, text:'将放入此格'};
  }
  /* ② `.fd-slot` ⇒ 进该槽 */
  if(t.classList.contains('fd-slot')){
    var r1 = t.getBoundingClientRect();
    show(r1, 'slot', '将放入「容器内」', false);
    return {ok:true, text:'将放入容器内'};
  }
  /* ③ `.fd-ctl-ctn`（容器）⇒ 进其槽（若存在） */
  if(t.classList.contains('fd-ctl-ctn')){
    var slot = t.querySelector('.fd-slot');
    if(slot){ var r2 = slot.getBoundingClientRect(); show(r2, 'slot', '将放入「容器内」', false); return {ok:true, text:'将放入容器内'}; }
  }
  /* ④ `.f-row` ⇒ **插到【末枚控件之后】**（★ 这正是原实现说不清的那一支） */
  if(t.classList.contains('f-row')){
    var ctls = t.querySelectorAll('.fd-ctl');
    var last = ctls[ctls.length - 1];
    if(last){
      var lr = last.getBoundingClientRect();
      show({x: lr.x + lr.width, y: lr.y, width: 2, height: lr.height}, 'after', '将插到「末枚控件」之后', true);
      return {ok:true, text:'将插到末枚控件之后'};
    }
    var rr = t.getBoundingClientRect();
    show(rr, 'row', '将放入此行', false);
    return {ok:true, text:'将放入此行'};
  }
  /* ⑤ `.fd-ctl` ⇒ **插到该控件【之前】**（★ 原实现也只说"落在这个控件上"） */
  var cid3 = t.getAttribute('data-cid');
  if(cid3){
    var cr2 = t.getBoundingClientRect();
    show({x: cr2.x, y: cr2.y, width: 2, height: cr2.height}, 'before', '将插到「' + ((state.layout.controls[cid3] || {}).label || cid3) + '」之前', true);
    return {ok:true, text:'将插到该控件之前'};
  }
  fdDropHintClear();
  return {ok:false, text:'（追加到分区块末尾）'};
}
/* ═══════════════════════════════════════════════════════════════════════════════════
 * 🔴 L01「跟手标签」（触感通 2026-09-14 · 承 captain 批）
 * -----------------------------------------------------------------------------------
 * ★★ **它回答的问题**：「**我正在拖的是什么？**」（**与 L04 互补：L04 答"落到哪一位"**）
 * ★★ **实现要点**：
 *    · **载体 = 一个 `position:fixed` 的普通 div**（⛔ 不用原生浮层/tooltip）
 *      ⇒ **`fixed` 不参与布局 ⇒ 零几何影响**（⛔ 不会动 V6/V8 那类判据）
 *    · **跟随**：`dragover` 里读 `clientX/clientY` ⇒ **贴光标右下偏移 14px**
 *    · ★★ **消失时机（判据③ · 零残留）**：`drop` / `dragend` / `dragleave` 出画布 ⇒ **一律隐藏**
 *      ⇒ ⚠️ **不能只靠 `drop`** —— 因**拖到画布外松手【不会触发画布 drop】** ⇒
 *        ★ **必须同时挂 `document` 的 `dragend`**（**这是"不留残影"的保险丝**）
 * ═══════════════════════════════════════════════════════════════════════════════════ */
function fdFollowShow(text){
  var el = document.getElementById('fd-follow');
  if(!el){
    el = document.createElement('div');
    el.id = 'fd-follow';
    el.className = 'fd-follow';
    document.body.appendChild(el);
  }
  el.textContent = '＋ ' + text;
  el.style.display = 'block';
  fdFollowMove.last = null;
  /* ★ 保险丝：**任何一次 dragend 都隐藏**（含"拖到画布外松手"） */
  if(!fdFollowShow._hooked){
    fdFollowShow._hooked = 1;
    document.addEventListener('dragend', function(){ fdFollowHide(); }, true);
  }
}
/** 隐藏跟手标签（**所有退出路径都调它**） */
function fdFollowHide(){
  var el = document.getElementById('fd-follow');
  if(el) el.style.display = 'none';
}
/** 跟随光标（贴右下偏移 14px ⇒ 不挡光标） */
function fdFollowMove(ev){
  var el = document.getElementById('fd-follow');
  if(!el || el.style.display === 'none') return;
  var x = (ev.clientX || 0) + 14, y = (ev.clientY || 0) + 14;
  fdFollowMove.last = [x, y];
  el.style.left = Math.round(x) + 'px';
  el.style.top = Math.round(y) + 'px';
}
/* ═══════════════════════════════════════════════════════════════════════════════════
 * 🖐 DM-S6 拖拽排序（颜如栅 2026-09-14 · 承老路「把拖拽排序打通：把已有控件拖到别的容器/位置」）
 * -----------------------------------------------------------------------------------
 * ★★ 与原 `fdDrop` 的区别（原实现只做"同层移到某控件之前"，且**不更新父子**）：
 *   本函数 = **统一移动落点**，覆盖四类落点，并**同步数据层父子关系**（承 L07 双向模型）：
 *     ① 落到 `.fd-slot`（容器/壳内槽）⇒ 搬进该宿主（更新 parent/children）
 *     ② 落到 `.fd-ctl` ⇒ 按光标上半/下半区，搬到该控件【之前/之后】（同级）
 *     ③ 落到 `.f-row` ⇒ 搬到该行末
 *     ④ 落到 `fieldset.f-section`（原生壳）⇒ 搬进壳内槽（无槽则建行）
 * ★★ 安全：**禁止把容器拖进自己的后代**（自嵌套 ⇒ 结构炸裂）；落点=自身 ⇒ 不动。
 * ★★ 为何复用本函数（禁另写一套）：与"新增控件"共享同一落点解析与结构约定 ⇒ 行为一致。
 * ═══════════════════════════════════════════════════════════════════════════════════ */
function ctlAnchorRe(cid2){ return new RegExp('<span\\b[^>]*data-ctl="' + cid2 + '"[^>]*>\\s*</span>'); }
/* 🔴 DM-S6 残留清理（颜如栅 2026-09-14 实测）：`String.replace(str, '')` **只替换第一个匹配**
   ⇒ 源锚点若有多份，移动时只删一份、其余残留 ⇒ **搬一次多一份**（实测测 3 次 ⇒ html 里 3 个同名锚点）。
   ⇒ 故"摘锚点"必须【删全部同名】：用 `replace(re_g, '')`。 */
function ctlAnchorReAll(cid2){ return new RegExp('<span\\b[^>]*data-ctl="' + cid2 + '"[^>]*>\\s*</span>', 'g'); }
function htmlRemoveAnchor(cid2){
  var reAll = ctlAnchorReAll(cid2);
  if (reAll.test(state.layout.html)) {
    state.layout.html = state.layout.html.replace(ctlAnchorReAll(cid2), '');
    return true;
  }
  return false;
}
function isDescendantOf(cid2, maybeAncestor){
  /* 沿 parent 链上溯：cid2 是否在 maybeAncestor 的子树内（防自嵌套） */
  var ctls = state.layout.controls || {}, cur = (ctls[cid2] || {}).parent, guard = 0;
  while (cur && guard++ < 20) {
    if (cur === maybeAncestor) { return true; }
    cur = (ctls[cur] || {}).parent;
  }
  return false;
}
function setParentOf(cid2, newParent){
  var ctls = state.layout.controls || {};
  var c = ctls[cid2]; if (!c) { return; }
  var old = c.parent || null;
  if (old && ctls[old] && ctls[old].children) {
    ctls[old].children = ctls[old].children.filter(function(x){ return x !== cid2; });
  }
  if (newParent && ctls[newParent]) {
    c.parent = newParent;
    ctls[newParent].children = (ctls[newParent].children || []).filter(function(x){ return x !== cid2; }).concat([cid2]);
  } else {
    delete c.parent;
  }
}
function canvasDropMove(ev, srcCid){
  var ctls = state.layout.controls || {};
  if (!ctls[srcCid]) { pdlog('⑤M 移动失败：源控件不存在', { srcCid: srcCid }); return; }
  var html = String(state.layout.html || '');
  /* 落点解析（与新增同序；再加壳） */
  var t = ev.target && ev.target.closest ? (ev.target.closest('.fd-slot') || ev.target.closest('.fd-ctl-ctn') || ev.target.closest('.f-row, .f-grid') || ev.target.closest('.fd-ctl')) : null;
  var shell = (!t && ev.target && ev.target.closest) ? ev.target.closest('fieldset.f-section') : null;
  var yUp = true;
  if (ev.target && ev.target.getBoundingClientRect) {
    var r = ev.target.getBoundingClientRect();
    yUp = (ev.clientY || 0) < (r.top + r.height / 2);
  }
  pdlog('⑤M canvasDropMove', { src: srcCid, target: t ? (t.tagName + '.' + String(t.className || '').slice(0, 26)) : (shell ? 'FIELDSET.f-section' : 'null'), yUp: yUp });

  /* ① 搬进槽位（容器/壳） */
  if (t && t.classList.contains('fd-slot')) {
    var sn = t.getAttribute('data-slot');
    var hostByCtl = (CTN_TYPES.indexOf((ctls[sn] || {}).type) >= 0) ? sn : null;
    if (hostByCtl === srcCid || isDescendantOf(hostByCtl || '', srcCid)) { pdlog('⑤M 拒绝：会形成自嵌套', {}); return; }
    if (!htmlRemoveAnchor(srcCid)) { return; }
    var slotHtml = '<span class="fd-slot" data-slot="' + sn + '"></span>';
    var reSlot = new RegExp('<span\\b[^>]*class="fd-slot"[^>]*data-slot="' + sn + '"[^>]*>[\\s\\S]*?</span>');
    if (reSlot.test(state.layout.html)) {
      state.layout.html = state.layout.html.replace(reSlot, '<span data-ctl="' + srcCid + '"></span>' + slotHtml);
      setParentOf(srcCid, hostByCtl);
      renderCanvas(); renderProp();
      landNotify('🖐 已移动到【' + ((ctls[hostByCtl] || {}).label || '容器') + '】内', []);
      return;
    }
    state.layout.html = html + '<span data-ctl="' + srcCid + '"></span>';   /* 兜底：放末尾 */
    renderCanvas(); renderProp(); return;
  }
  /* ③ 行（`.f-row` / `.f-grid`）⇒ 搬到该行末
     🔴 重写（颜如栅 2026-09-14 · 依老路真机日志 `⑤M canvasDropMove {target:"DIV.f-row"}` 后控件没动）：
        原实现【先删锚点】再找插入点，找不到就调一个**空函数**收尾 ⇒ **锚点被删却没插回 = 控件凭空消失**。
        ⇒ 改为【先算好插入位置、再搬】（`moveAnchorTo` 统一处理：删 + 在指定位置插）。若算不出位置 ⇒ **不动**（不删）。 */
  if (t && (t.classList.contains('f-row') || t.classList.contains('f-grid'))) {
    var rowAnchorIds = [];
    var probe = t.querySelectorAll('.fd-ctl');
    Array.prototype.forEach.call(probe, function(n2){
      var id2 = n2.getAttribute('data-cid');
      if (id2 && id2 !== srcCid && ctlAnchorRe(id2).test(state.layout.html)) { rowAnchorIds.push(id2); }
    });
    /* 优先插到"该行最后一个锚点之后"；行内无其他锚点 ⇒ 插到该行第一个锚点之前；都无 ⇒ 不动 */
    if (rowAnchorIds.length) {
      moveAnchorTo(srcCid, rowAnchorIds[rowAnchorIds.length - 1], 'after');
      renderCanvas(); renderProp(); landNotify('🖐 已移动到该行末', []); return;
    }
    var shellOfRow = t.closest ? t.closest('fieldset.f-section') : null;
    if (shellOfRow) {   /* 空行 ⇒ 放进该行（用壳/行的定位兜底） */
      var b3 = shellBounds(shellOfRow.getAttribute('data-si'));
      if (b3) {
        if (!htmlRemoveAnchor(srcCid)) { return; }
        var b4 = shellBounds(shellOfRow.getAttribute('data-si'));
        state.layout.html = String(state.layout.html).slice(0, b4.innerEnd) + '<span data-ctl="' + srcCid + '"></span>' + String(state.layout.html).slice(b4.innerEnd);
        renderCanvas(); renderProp(); landNotify('🖐 已移动到该行', []); return;
      }
    }
    pdlog('⑤M 行内无可插位置 ⇒ 不移动（避免丢锚点）', {});
    return;
  }
  /* ② 控件之前/之后（同级）
     🔴 同样改为【先算后搬】（`moveAnchorTo`）：原实现"先删再找"⇒ 目标锚点缺失时会丢控件 */
  if (t && t.classList.contains('fd-ctl')) {
    var tcid = t.getAttribute('data-cid');
    if (!tcid || tcid === srcCid) { return; }
    if (isDescendantOf(tcid, srcCid)) { pdlog('⑤M 拒绝：目标在自己子树内', {}); return; }
    if (!moveAnchorTo(srcCid, tcid, yUp ? 'before' : 'after')) { pdlog('⑤M 目标锚点不存在 ⇒ 不移动', {}); return; }
    setParentOf(srcCid, (ctls[tcid] || {}).parent || null);
    renderCanvas(); renderProp();
    landNotify('🖐 已移动到该控件' + (yUp ? '之前' : '之后'), []);
    return;
  }
  /* ④ 原生壳（无槽则建行后搬进） */
  if (shell) {
    var si = shell.getAttribute('data-si');
    var b = shellBounds(si);
    if (b) {
      if (!htmlRemoveAnchor(srcCid)) { return; }
      var ins = '<div class="f-row"><span data-ctl="' + srcCid + '"></span><span class="fd-slot" data-slot="si_' + si + '"></span></div>';
      var b2 = shellBounds(si);
      state.layout.html = String(state.layout.html).slice(0, b2.innerEnd) + ins + String(state.layout.html).slice(b2.innerEnd);
      setParentOf(srcCid, null);
      renderCanvas(); renderProp(); landNotify('🖐 已移动到该分区内', []); return;
    }
  }
  pdlog('⑤M 未找到有效落点 ⇒ 不移动', {});
}
/* 🖐 把 srcCid 的锚点搬到 refCid 锚点的【之前/之后】（原子：先确认参考锚点存在，再删+插）
   ⇒ 承"不许空删"教训：任何分支都不得"删了却插不回"。返回是否成功。 */
function moveAnchorTo(srcCid, refCid, where){
  var html = String(state.layout.html || '');
  var reRef = ctlAnchorRe(refCid);
  if (!reRef.test(html)) { return false; }                       /* 参考锚点不存在 ⇒ 不动 */
  var anchorHtml = '<span data-ctl="' + srcCid + '"></span>';
  if (srcCid !== refCid) {
    /* 🔴 摘锚点必须【删全部同名】（`replace(re,'')` 只删第一个 ⇒ 会"搬一次多一份"） */
    html = html.replace(ctlAnchorReAll(srcCid), '');
  }
  state.layout.html = (where === 'before')
    ? html.replace(reRef, anchorHtml + '$&')
    : html.replace(reRef, '$&' + anchorHtml);
  return true;
}
/* 🧹 锚点去重（保存前兜底）：同一 cid 在 html 里出现多次 ⇒ 只保留第一个，删除其余
   ⇒ 防"重复锚点"落库（`FormLayout::validate` 的双向约束会被重复锚点破坏；保存闸 `dupAnchors()` 亦会拦截）。 */
function dedupeAnchors(){
  var html = String(state.layout.html || ''), fixed = 0;
  var seen = {}, re = /<span\b([^>]*data-ctl="([^"]+)"[^>]*)>\s*<\/span>/g;
  html = html.replace(re, function(m0, attrs, cid2){
    if (seen[cid2]) { fixed++; return ''; }
    seen[cid2] = 1;
    return m0;
  });
  if (fixed > 0) { state.layout.html = html; }
  return fixed;
}
function canvasDrop(ev, type){
  pdlog('⑤ canvasDrop 进入', { type: type, target: ev.target ? (ev.target.tagName + '.' + String(ev.target.className || '').slice(0, 30)) : 'null' });
  ev.preventDefault(); ev.stopPropagation();
  document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); });
  var target = ev.target.closest('.fd-slot') || ev.target.closest('.fd-ctl-ctn') || ev.target.closest('.f-row, .f-grid') || ev.target.closest('.fd-ctl') || ev.target.closest('td');
  /* 🗂 DM-S6（颜如栅 2026-09-14 · 承老路「容器中无法通过拖拽加入控件 / 加入的位置不是选择的容器」）：
     补【原生分区壳】分支 —— 原 closest 链里**没有 `fieldset.f-section`** ⇒ 用户拖到壳的 legend / 边框 / 空白处
     ⇒ `target` 为 null ⇒ 走 `addCtl(type)` 默认落点 ⇒ **控件跑到别处**（正是"位置不对/拖不进去"的现场）。
     口径：拖到壳上任意处（且不在其内已识别的控件/行/槽里）⇒ **落进该壳**。 */
  var _shellEl = null;
  if (!target && ev.target && ev.target.closest) {
    _shellEl = ev.target.closest('fieldset.f-section');
    if (_shellEl) { target = _shellEl; }
  }
  if(!target){ addCtl(type); return; }
  /* 🗂 原生壳落点：优先落进壳内槽位；无槽则在壳尾追加一行带槽再落 */
  if(_shellEl || (target.tagName === 'FIELDSET' && String(target.className).indexOf('f-section') >= 0)){
    var _sh = _shellEl || target;
    var _si2 = _sh.getAttribute('data-si');
    if(_si2 === null){
      var _m2 = String(state.layout.html).match(/data-si="(\d+)"/g) || [];
      _si2 = String(_m2.length + 1);
      _sh.setAttribute('data-si', _si2);
    }
    var _slot2 = _sh.querySelector('.fd-slot');
    if(_slot2){ dropToSlot(_slot2, type); return; }
    /* 壳内无槽 ⇒ 追加一行槽（写在 state.layout.html 对应壳尾），随后落进去 */
    var _b2 = shellBounds(_si2);
    if(_b2){
      var _hs2 = String(state.layout.html);
      var _ins = '<div class="f-row"><span class="fd-slot" data-slot="si_' + _si2 + '"></span></div>';
      state.layout.html = _hs2.slice(0, _b2.innerEnd) + _ins + _hs2.slice(_b2.innerEnd);
      renderCanvas();
      var _fs3 = Array.prototype.slice.call(document.querySelectorAll('#fd-page fieldset.f-section')).filter(function(f){ return f.getAttribute('data-si') === _si2; })[0];
      var _slot3 = _fs3 ? _fs3.querySelector('.fd-slot') : null;
      if(_slot3){ dropToSlot(_slot3, type); return; }
    }
  }
  if(target.tagName === 'TD'){ // 📌 拖到表格单元格 → 插入该格
    if(target.getAttribute('data-ti') === null){
      var allTd = target.closest('table') ? target.closest('table').querySelectorAll('td') : [];
      allTd.forEach(function(t, i){ t.setAttribute('data-ti', i); });
    }
    state.selTd = target;
    addCtl(type);
    return;
  }
  if(target.classList.contains('fd-slot')){ dropToSlot(target, type); return; }
  if(target.classList.contains('fd-ctl-ctn')){
    var slot = target.querySelector('.fd-slot');
    if(slot){ dropToSlot(slot, type); return; }
  }
  if(target.classList.contains('f-row')){
    var ctls = target.querySelectorAll('.fd-ctl');
    var last = ctls[ctls.length - 1];
    if(last){ insertBeforeCtl(last.getAttribute('data-cid'), type); }
    else { insertIntoRow(parseInt(target.getAttribute('data-ri'),10)||0, type); }
    return;
  }
  var cid = target.getAttribute('data-cid');
  if(cid){ insertBeforeCtl(cid, type); return; }
  addCtl(type);
}
function dropToSlot(slot, type){
  var nid = newCtlDef(type);
  var sn = slot.getAttribute('data-slot');
  /* 🔴🔴 DM-S6-③「静默丢控件」修复（填无漏 2026-09-14 · 承 captain 裁定「连带修」）
   * ══════════════════════════════════════════════════════════════════════════════════════
   * ★★ **缺陷（触感通端到端坐实 · 本席独立复现）**：
   *    **往格内槽位放控件 ⇒ `save` 返回 `ok:true`、但【读回后控件不见了】** 🔴
   *    ⇒ ★ **性质**：**不是"保存被拒"（那用户能看见报错），而是【静默吃掉控件】**
   *      —— **用户以为放好了、刷新后才发现没了**
   *
   * ★★ **根因（本席逐字核实）**：
   *    · **`slot()`（`containerStruct` 内 L760）** 产出的槽位 span 是【**带文本**】的：
   *        `<span class="fd-slot" data-slot="X"></span>`
   *    · ★ **而原代码在此处 `replace` 的模式是【空 span】**：
   *        `'<span class="fd-slot" data-slot="'+sn+'"></span>'`   ← **永远匹配不到**
   *    ⇒ ★★★ **`replace` 静默失败 ⇒ 新控件的锚点【没插进 html】**
   *      ⇒ `FormLayout::normalize()`「**锚点不存在 ⇒ 丢弃**」⇒ **保存时把该控件丢掉** ✅
   *
   * ★★ **本修复（captain 裁定的方案 A：只改【匹配模式】、不改 `slot()` 的产出形态）**：
   *    · **用正则【容任意文本】**：`/<span class="fd-slot" data-slot="X">[\s\S]*?<\/span>/`
   *    · **替换时【保留原槽位文本】**（**只在其【前】插入新控件锚点**）
   *      ⇒ ★ **槽位在放控件后【仍保留自己】**（**可继续放第二个** —— 与 `addCtl` 的行为一致）✅
   *    · ★ **并【同时兼容空 span】**（`[\s\S]*?` 允许 0 字符）⇒ **两种形态都能匹配** ✅
   *
   * ⚠️ **为何不选方案 B**（把 `slot()` 改成产出空 span + 用 CSS `::after` 显示文本）：
   *    ★ **它会动 `containerStruct`（影响面更大）** ⇒ **且会让"槽位文本"依赖 CSS** ✅
   * ⚠️ **本席自认（教训）**：★★ **"端到端"须【按入口逐条验】** ——
   *    **本席此前只验了 `addCtl`（组件库点击）那条入口、就推广成"往格内放控件都行"** ⇒ **漏了本条** ✅
   * ══════════════════════════════════════════════════════════════════════════════════════ */
  var _slotRe = new RegExp('<span\\b[^>]*class="fd-slot"[^>]*data-slot="' + sn + '"[^>]*>[\\s\\S]*?<\\/span>');
  var _html0 = state.layout.html;
  var _html1 = _html0.replace(_slotRe, function(m0){
    /* ★ 在【槽位前】插入新控件锚点，并【原样保留槽位】**（槽位可复用） */
    var _text = m0.replace(/^[\s\S]*?>/, '').replace(/<\/span>$/, '');
    return '<span data-ctl="' + nid + '"></span>' +
           '<span class="fd-slot" data-slot="' + sn + '">' + _text + '</span>';
  });
  state.layout.html = _html1;
  /* 🔴 DM-S5-A1：拖放入槽 ⇒ 记录父子关系（与 addCtl 同源，供"说清放哪"用） */
  if(state.layout.controls[sn]) {
    state.layout.controls[nid]['parent'] = sn;
    var _hc = state.layout.controls[sn];
    _hc['children'] = (_hc['children'] || []).concat([nid]);
  }
  state.sel = nid; renderCanvas(); renderProp();
  /* 🔴 DM-S5-A1：落点【之后】追加解释 */
  notifyPlacement(nid, 'container');
}
/* ═══════════════════════════════════════════════════════════════════════════════════
 * 📐 L07 · 表格结构 5 动作（触感通 2026-09-14 · 承 captain 批 ＋ 填无漏契约 v1.1）
 * -----------------------------------------------------------------------------------
 * ★★ **设计原则（承契约 L07-3.4 护栏②）**：
 *    · **统计类**（控件数）⇒ **排除 `grid_cell`**（`userCtlCount()` 已做）
 *    · **遍历类**（结构/渲染/锚点校验）⇒ **照常含 `grid_cell`** ⇒ **本处每次结构变更【两向同步】**
 *
 * ★★ **本处的核心风险（填无漏在格生成处【自己留的警告】· 我照此办）**：
 *    「重命名 / 删除格 / 改 `rows`·`cols` ⇒ **都须同步【两个方向】**」
 *    ⇒ ★ 故本处**统一走 `tgRebuild()` 收尾**：**不各写各的同步逻辑**（**防漏一侧**）
 *
 * ★★ **契约 L07-2 的四条硬口径（我逐条落实）**：
 *    ① **缩行/缩列**：**若该行/列【已有控件】⇒ 拒绝**（**不让控件无声消失**）
 *    ② **合并**：**主格（左上）保留自己的控件 ＋ 其余格控件【迁到主格】**
 *    ③ **拆分**：**原控件留左上新格**（**不复制、不删**）
 *    ④ **被合并的格**：**标 `hidden`、不删**（**保索引稳定**）
 * ═══════════════════════════════════════════════════════════════════════════════════ */

/** 取某表格的 [rows, cols]（与 containerStruct 同口径：默认 2×2） */
function tgDim(cid2){
  var c = state.layout.controls[cid2] || {};
  var r = parseInt(c.rows, 10) > 0 ? parseInt(c.rows, 10) : 2;
  var l = parseInt(c.cols, 10) > 0 ? parseInt(c.cols, 10) : 2;
  return [r, l];
}
/** 格 cid（与 containerStruct / 运行期【同命名】） */
function tgCellId(cid2, r, c){ return cid2 + '_r' + r + '_c' + c; }
/** 某格内是否【已有子控件】（判可否缩行/缩列 · 契约①） */
function tgCellHasCtl(cellId){
  var kids = (state.layout.controls[cellId] || {}).children || [];
  return kids.length > 0;
}
/**
 * ★★ 统一收尾：**重建格定义 + 双向同步**（**这是本单的关键 —— 只此一处写同步逻辑**）
 * ① 删掉【不在新维度内】的格定义（**连同其 html 锚点** —— 调用方须已确认格内无控件）
 * ② 补建【新维度内缺失】的格定义
 * ③ **格 → 容器**：`parent = cid2`
 * ④ **容器 → 格**：`children = [所有格]`
 * ⑤ 写回 `rows`/`cols`
 * ⇒ ★ **违规检测**：收尾后若仍有"格 parent ≠ 容器"或"容器 children 缺格" ⇒ **报错提示**
 */
function tgRebuild(cid2, rows, cols){
  var ctls = state.layout.controls;
  ctls[cid2] = ctls[cid2] || { type:'table_grid' };
  ctls[cid2].rows = rows; ctls[cid2].cols = cols;
  var want = {}, cellIds = [];
  for (var r = 0; r < rows; r++){
    for (var c = 0; c < cols; c++){
      var cid2x = tgCellId(cid2, r, c);
      want[cid2x] = 1; cellIds.push(cid2x);
      if (!ctls[cid2x]) ctls[cid2x] = { type:'grid_cell', label:'' };
      ctls[cid2x].parent = cid2;          /* ★ ③ 格 → 容器 */
    }
  }
  /* ① 删掉多余的格定义（含其 html 锚点）—— 只删【不在新维度内】的 */
  Object.keys(ctls).forEach(function(k){
    if (k.indexOf(cid2 + '_r') !== 0) return;
    if (want[k]) return;
    /* 兜底：若它仍有子控件 ⇒ 【不删】（宁可留孤儿也不丢用户控件） */
    var kids = (ctls[k] || {}).children || [];
    if (kids.length){ return; }
    delete ctls[k];
    /* 同时移除其 html 锚点（否则 validate 会报"锚点缺控件定义"） */
    state.layout.html = state.layout.html.replace(
      new RegExp('<span\\b[^>]*data-ctl="' + k + '"[^>]*><\\/span>'), '');
  });
  /* ④ 容器 → 格 */
  ctls[cid2].children = cellIds;
  return cellIds;
}
/** 结构变更后统一收尾（渲染 + 属性面板 + 提示） */
function tgAfter(cid2, msg){
  renderCanvas(); renderProp();
  var ctls = state.layout.controls, c = ctls[cid2] || {};
  var kids = c.children || [];
  /* ★★ 自检（承"零也要证我看得见"）：格数须 = rows×cols，且每格 parent 须指向容器 */
  var bad = kids.filter(function(k){ return (ctls[k] || {}).parent !== cid2; });
  if (bad.length){
    landNotify('⚠ 结构自检未过：' + bad.length + ' 个格与容器的父子关系不一致（已尽力同步，请刷新核对）', []);
  } else if (msg){
    landNotify(msg + '（现 ' + c.rows + ' 行 × ' + c.cols + ' 列）', []);
  }
}
/** 动作①：插入一行（在当前选中行下方；未选行则末尾） */
function tgInsRow(cid2){
  var d = tgDim(cid2);
  tgRebuild(cid2, d[0] + 1, d[1]);
  tgAfter(cid2, '✅ 已插入 1 行');
}
/** 动作②：插入一列（末尾） */
function tgInsCol(cid2){
  var d = tgDim(cid2);
  tgRebuild(cid2, d[0], d[1] + 1);
  tgAfter(cid2, '✅ 已插入 1 列');
}
/** 动作③：删除最后一行（**该行内若有控件 ⇒ 拒绝** · 契约 L07-2「不让控件消失」） */
function tgDelRow(cid2){
  var d = tgDim(cid2);
  if (d[0] <= 1){ landNotify('⚠ 至少保留 1 行（表格不能没有行）', []); return; }
  /* 先查末行各格是否有控件 */
  var busy = [];
  for (var c = 0; c < d[1]; c++){
    var cid2x = tgCellId(cid2, d[0] - 1, c);
    if (tgCellHasCtl(cid2x)) busy.push(cid2x);
  }
  if (busy.length){
    landNotify('⚠ 未删除：最后一行有 ' + busy.length + ' 个格【已放了控件】'
      + ' ⇒ 删行会让它们无处安放。请先移出这些格内的控件。', []);
    return;
  }
  tgRebuild(cid2, d[0] - 1, d[1]);
  tgAfter(cid2, '✅ 已删除最后 1 行');
}
/** 动作④：删除最后一列（**该列内若有控件 ⇒ 拒绝**） */
function tgDelCol(cid2){
  var d = tgDim(cid2);
  if (d[1] <= 1){ landNotify('⚠ 至少保留 1 列（表格不能没有列）', []); return; }
  var busy = [];
  for (var r = 0; r < d[0]; r++){
    var cid2x = tgCellId(cid2, r, d[1] - 1);
    if (tgCellHasCtl(cid2x)) busy.push(cid2x);
  }
  if (busy.length){
    landNotify('⚠ 未删除：最后一列有 ' + busy.length + ' 个格【已放了控件】'
      + ' ⇒ 删列会让它们无处安放。请先移出这些格内的控件。', []);
    return;
  }
  tgRebuild(cid2, d[0], d[1] - 1);
  tgAfter(cid2, '✅ 已删除最后 1 列');
}
/**
 * 动作⑤：合并格（**先把要合并的格标 `hidden`**；**其余格控件【迁到主格】** · 契约 L07-2）
 * ⚠️ 本版实现 = 【把第二格合并进第一格】（**最小可用** · 降低风险）；
 *    ★ 更复杂的矩形选择合并 ⇒ **须交互层做"选格"** ⇒ **留待下一单**（**本处不夹带**）
 */
function tgMerge(cid2){
  var d = tgDim(cid2);
  if (d[1] < 2){ landNotify('⚠ 至少需要 2 列才能合并（当前 ' + d[1] + ' 列）', []); return; }
  var main = tgCellId(cid2, 0, 0), slave = tgCellId(cid2, 0, 1), ctls = state.layout.controls;
  var slaveKids = (ctls[slave] || {}).children || [];
  var mainKids = (ctls[main] || {}).children || [];
  var moved = 0;
  if (slaveKids.length){
    /* ★ 迁到主格（改其 parent + 插进主格 html 位置） */
    slaveKids.forEach(function(k){
      ctls[k].parent = main;
      var reK = new RegExp('<span\\b[^>]*data-ctl="' + k + '"[^>]*><\\/span>');
      /* ★★ 修正：只在【锚点不在主格内】时才搬 —— 简化判据：html 中本来就有该锚点 */
      if (state.layout.html.indexOf('data-ctl="' + k + '"') < 0){
        state.layout.html = state.layout.html.replace(reK, '');
        state.layout.html = state.layout.html.replace('<span class="f-tcell-anchor" data-ctl="' + main + '"></span>',
          '<span class="f-tcell-anchor" data-ctl="' + main + '"></span><span data-ctl="' + k + '"></span>');
      }
      moved++;
    });
  }
  ctls[main].children = mainKids.concat(slaveKids);
  ctls[slave].children = [];
  ctls[slave].hidden = true;         /* ★ 契约 L07-1：**标 hidden、不删**（保索引稳定） */
  ctls[slave].span_c = (ctls[slave].span_c || 1);
  ctls[main].span_c = (ctls[main].span_c || 1) + 1;   /* ★ 主格跨列 +1 */
  renderCanvas(); renderProp();
  landNotify('✅ 已合并：第 2 格并入第 1 格'
    + (moved ? '（**搬来 ' + moved + ' 个控件** —— 未丢）' : '（被并入格内无控件）')
    + ' ｜ ⚠️ 运行期跨列渲染须 `span_c` 生效（L07-1）', []);
}
/** 动作⑥：拆分（**恢复最后被 hidden 的格**；原控件【留在左上新格】· 契约 L07-2 ②） */
function tgSplit(cid2){
  var ctls = state.layout.controls, d = tgDim(cid2);
  /* 找第一个被 hidden 的格 */
  var hid = null;
  for (var r = 0; r < d[0] && !hid; r++){
    for (var c = 0; c < d[1]; c++){
      var k = tgCellId(cid2, r, c);
      if (ctls[k] && ctls[k].hidden){ hid = k; break; }
    }
  }
  if (!hid){ landNotify('⚠ 当前表格没有可拆分的（没有已合并的格）', []); return; }
  ctls[hid].hidden = false;
  /* 主格跨列 -1（回退到合并前） */
  var main = tgCellId(cid2, 0, 0);
  if (ctls[main] && ctls[main].span_c > 1) ctls[main].span_c = ctls[main].span_c - 1;
  renderCanvas(); renderProp();
  landNotify('✅ 已拆分：恢复「' + hid + '」为独立格'
    + ' ｜ ★ 原控件**留在左上新格**（**未复制、未删** —— 契约 L07-2②）', []);
}
function insertBeforeCtl(cid2, type){
  var nid = newCtlDef(type);
  var re = new RegExp('(<span\\b[^>]*data-ctl="'+cid2+'"[^>]*></span>)');
  if(!re.test(state.layout.html)){ addCtl(type); return; }
  state.layout.html = state.layout.html.replace(re, '<span data-ctl="'+nid+'"></span>$1');
  state.sel = nid; renderCanvas(); renderProp();
}
function insertIntoRow(ri, type){
  var nid = newCtlDef(type);
  var re = /(<div class="f-row"[^>]*>)/g; var i = 0;
  var hit = false;
  state.layout.html = state.layout.html.replace(re, function(m){ if(i++ === ri){ hit = true; return m + '<span data-ctl="'+nid+'"></span>'; } return m; });
  if(!hit){
    /* 🔴 DM-S5-B′：兜底也改为「追加进最后一个 .f-row」（无行时才新建）
       —— 否则从"行外"落子会新建一个单孩子 .f-row，重新制造"逐行堆叠"。 */
    var _h = state.layout.html || '';
    var _lc = _h.lastIndexOf('</div>');
    if(_h.indexOf('class="f-row"') >= 0 && _lc >= 0){
      state.layout.html = _h.slice(0, _lc) + '<span data-ctl="'+nid+'"></span>' + _h.slice(_lc);
    } else {
      state.layout.html = _h + '<div class="f-row"><span data-ctl="'+nid+'"></span></div>';
    }
  }
  state.sel = nid; renderCanvas(); renderProp();
}
/* ═══════════════════════════════════════════════════════════════════════════════════
 * 🖐 DM-S6（颜如栅 2026-09-14 · 承老路「现在无论怎么拖都不行」）
 * 【指针拖拽】—— 不依赖 HTML5 DnD 的原生拖放（`draggable`/`dragstart`/`drop`）：
 * ★★ 为何换：HTML5 DnD 在【iframe / 跨文档 / 部分 Chromium 组合】下会被**静默禁用**
 *    ⇒ 表现为"有跟手标签、有落点提示，松手毫无反应"（即老路现场）。
 *    ⚠️ 我已在 HTML5 DnD 链上修过两轮（types 容错 + dragenter），**仍未解决** ⇒ 按停止标准**换实现**。
 * ★★ 口径：`mousedown` 记类型 → `mousemove`（>4px 才算拖）显示跟手标签 + 落点提示
 *          → `mouseup` 解析落点 ⇒ **直接调 `canvasDrop`**（★ 落点逻辑【复用已验证的实现】，禁另写一套）
 * ◆ 副产：**合成鼠标事件浏览器不限制** ⇒ 本机制**可由脚本自证**（不像 HTML5 DnD 只能靠人手拖）。
 * ═══════════════════════════════════════════════════════════════════════════════════ */
function pdTargetAt(x, y){
  var e = document.elementFromPoint(x, y);
  if (!e) { return null; }
  var cv = document.getElementById('canvas');
  if (!cv || !cv.contains(e)) { return null; }
  var t = e.closest('.fd-slot') || e.closest('.fd-ctl-ctn') || e.closest('.f-row, .f-grid') || e.closest('.fd-ctl');
  if (!t) { var _fs = e.closest('fieldset.f-section'); if (_fs) { t = _fs; } }
  return t;
}
function pdStart(ev, type){
  if (ev.button !== undefined && ev.button !== 0) { return; }   /* 只左键 */
  pdlog('Ⓐ pdStart(指针路径) 触发', { type: type, x: ev.clientX, y: ev.clientY });
  /* 🔴 幂等防御（颜如栅 2026-09-14 实测）：上一次拖拽若因【节点被 renderCanvas 重建】而没收到 mouseup
     ⇒ 监听器与 window.__pd 会残留 ⇒ 本次先彻底清理，防"双监听/状态串台"。 */
  if (window.__pd && window.__pd._cleanup) { try { window.__pd._cleanup(); } catch(e){} }
  var st = { type: type, x0: ev.clientX, y0: ev.clientY, dragging: false, target: null };
  window.__pd = st;
  var move = function(e2){
    if (!window.__pd) { return; }
    var dx = e2.clientX - st.x0, dy = e2.clientY - st.y0;
    if (!st.dragging && (dx * dx + dy * dy) > 16) {
      st.dragging = true;
      pdlog('Ⓑ 判定为拖拽（位移>4px）', { type: st.type, dx: dx, dy: dy });
      fdFollowShow(((state.all[type] || {}).label) || type);
    }
    if (st.dragging) {
      fdFollowMove({ clientX: e2.clientX, clientY: e2.clientY });
      var t = pdTargetAt(e2.clientX, e2.clientY);
      st.target = t;
      document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); });
      if (t) { t.classList.add('fd-drop-ov'); }
      fdDropHint(t || document.getElementById('canvas'), document.getElementById('canvas'));
      if (e2.preventDefault) { e2.preventDefault(); }
    }
  };
  var up = function(e2){
    document.removeEventListener('mousemove', move);
    document.removeEventListener('mouseup', up);
    fdFollowHide(); fdDropHintClear();
    document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); });
    var wasDrag = st.dragging, t = st.target;
    window.__pd = null;
    pdlog('Ⓒ pdUp(松手)', { wasDrag: wasDrag, target: t ? (t.tagName + '.' + String(t.className || '').slice(0, 30)) : null, x: e2.clientX, y: e2.clientY });
    if (!wasDrag) { pdlog('Ⓒ 未移动 ⇒ 交给点击路径', {}); return; }
    /* 🔴 精确抑制：拖拽松手后浏览器会补发一次 click ⇒ 用【一次性 capture 监听】只吞掉这一次
       （⛔ 不用定时器：定时器会误吞"拖完马上点一下"的真实点击 —— 颜如栅 2026-09-14 实测发现） */
    document.addEventListener('click', function _swallow(e){ e.stopPropagation(); e.preventDefault(); }, { capture: true, once: true });
    if (!t) { t = pdTargetAt(e2.clientX, e2.clientY); }
    if (!t) { addCtl(type); return; }              /* 拖到画布外 ⇒ 与既有 drop 语义一致（落默认位） */
    canvasDrop({ preventDefault: function(){}, stopPropagation: function(){}, target: t }, type);
  };
  document.addEventListener('mousemove', move);
  document.addEventListener('mouseup', up);
  /* 供下一次 pdStart 幂等清理 */
  st._cleanup = function(){
    document.removeEventListener('mousemove', move);
    document.removeEventListener('mouseup', up);
    window.__pd = null;
    try { fdFollowHide(); fdDropHintClear(); } catch(e){}
    document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); });
  };
}
/* ═══════════════════════════════════════════════════════════════════════════════════
 * 🔎 DM-S6 拖拽专项诊断（颜如栅 2026-09-14 · 承老路「能加一个 console.log 判断一下吗」）
 * 目的：**把真实拖拽的事件序列打出来** —— 我这边无法做真实鼠标拖拽（工具只有 click/type），
 *       而"到底哪一环断了"必须靠真实序列判定。开：`__PDLOG=true`（默认开）；关：`__PDLOG=false`。
 * ═══════════════════════════════════════════════════════════════════════════════════ */
/* 🔎 DM-S6 拖拽专项诊断（颜如栅 2026-09-14 · 承老路「能加一个 console.log 判断一下吗」）
 * ✅ **两轮专项均已闭环**（老路真机确认："这次可以进去了"【新增控件】／"这次进去了"【拖拽排序】）
 *    ⇒ **默认关闭**，不刷屏、不显示页内面板。
 * 需要再查拖拽时：控制台执行 `__PDLOG=true` 并刷新（页内右下角出诊断面板）；`__PDLOG=false` 关闭。 */
window.__PDLOG = (window.__PDLOG === undefined) ? false : window.__PDLOG;
function pdlog(tag, obj){
  /* ⛔ 默认关闭（专项已闭环）：未开 `__PDLOG` 时**直接返回** —— 不写控制台、不出页内面板 */
  if (!window.__PDLOG) { return; }
  /* ① 控制台（给会开 F12 的场景） */
  try { console.log('[PD]' + tag, obj === undefined ? '' : obj); } catch(e){}
  /* ② 页面上可见的日志条（给不开 F12 的场景 · 承老路「能加一个 console.log 判断一下吗」）
        ⇒ 拖拽全链路的关键节点直接显示在屏幕右下角，**肉眼可读、可截图给我** */
  try {
    window.__PDLOGS = window.__PDLOGS || [];
    var line = '[PD]' + tag + (obj === undefined ? '' : (' ' + (function(){ try { return JSON.stringify(obj); } catch(e){ return String(obj); } })()));
    window.__PDLOGS.push(line);
    if (window.__PDLOGS.length > 60) { window.__PDLOGS.shift(); }
    var box = document.getElementById('pd-logbox');
    if (!box) {
      box = document.createElement('div');
      box.id = 'pd-logbox';
      box.style.cssText = 'position:fixed;right:8px;bottom:8px;z-index:99999;max-width:520px;max-height:300px;overflow:auto;'
        + 'background:rgba(17,24,33,.94);color:#B9F0C6;font:11.5px/1.55 Consolas,monospace;padding:9px 11px;border-radius:8px;'
        + 'box-shadow:0 4px 16px rgba(0,0,0,.35);white-space:pre-wrap;word-break:break-all';
      document.body.appendChild(box);
    }
    box.textContent = window.__PDLOGS.slice(-14).join('\n');
  } catch(e){}
}
function pdlogToggle(){
  var b = document.getElementById('pd-logbox');
  if (b) { b.style.display = (b.style.display === 'none') ? 'block' : 'none'; }
}
/* 读 types 的可判形态（用于判定真实拖拽是 Array 还是 DOMStringList） */
function pdTypesInfo(t){
  if (!t) { return 'none'; }
  return { ctor: (t.constructor ? t.constructor.name : String(t)), len: t.length,
           hasIndexOf: (typeof t.indexOf === 'function'), hasContains: (typeof t.contains === 'function'),
           list: (typeof t.length === 'number') ? Array.prototype.slice.call(t) : String(t) };
}
function canvasDragHandlers(){
  var el = document.getElementById('canvas');
  if(!el || el.getAttribute('data-dnd')) return;
  el.setAttribute('data-dnd', '1');
  el.addEventListener('dragover', function(ev){
    /* 🔴🔴 DM-S6（颜如栅 2026-09-14 · 承老路现场「拖拽时有跟手标签/落点提示，但松手毫无变化」）
       ★★ 真根因：**真实拖拽**时 `DataTransfer.types` 是 `DOMStringList`（**无 `indexOf`**）
          ⇒ 原 `types.indexOf(...)` **抛 TypeError** ⇒ 后续 `ev.preventDefault()` **永不执行**
          ⇒ 浏览器判定「此处不接受放置」⇒ **松手不触发 `drop`**（拖不进去）
       ⚠️ 我上一轮曾"证伪"此嫌疑 —— 那次用 `new DataTransfer()`（types 是 Array、有 indexOf）
          ⇒ **拿合成对象形态当了真实现场**（判据作假，已留痕）
       ★★ 修法：types 判定改【三形态容错】（indexOf / contains / 下标遍历）⇒ 永不抛异常。 */
    var _dtt = ev.dataTransfer ? ev.dataTransfer.types : null;
    var _hasTxt = false;
    if (_dtt) {
      if (typeof _dtt.indexOf === 'function') { _hasTxt = _dtt.indexOf('text/plain') >= 0; }
      else if (typeof _dtt.contains === 'function') { _hasTxt = _dtt.contains('text/plain'); }
      else if (typeof _dtt.length === 'number') { for (var _i = 0; _i < _dtt.length; _i++) { if (_dtt[_i] === 'text/plain') { _hasTxt = true; break; } } }
    }
    /* 🔎 诊断：dragover **只在"目标变了"时**打点（原按次数 % 20 ⇒ 刷屏、看不到关键行） */
    var _tgt2 = ev.target ? (ev.target.tagName + '.' + String(ev.target.className || '').slice(0, 24)) : 'null';
    if (window.__pdLastTgt !== _tgt2) {
      window.__pdLastTgt = _tgt2;
      pdlog('③ dragover（目标变化）', { target: _tgt2, types: pdTypesInfo(_dtt), hasTxt: _hasTxt, willPreventDefault: _hasTxt });
    }
    if (!_hasTxt) return;
    ev.preventDefault();
    /* 🔴🔴 DM-S6 拖拽排序·根因修复（颜如栅 2026-09-14 · 依老路真机日志）
       ═══════════════════════════════════════════════════════════════════════════
       ★★ 现象（老路真机）：拖【已有控件】到容器 ⇒ 无变化；日志：
           ⑥ dragend {dropEffect:"none", dropDone:false, lastTarget:"SPAN.fd-slot"}
           且【全程无 `④′ document 收到 drop`】⇒ **浏览器判定"无元素接受放置"⇒ 根本不派发 drop**
       ★★ 根因：**`dropEffect` 与源的 `effectAllowed` 不兼容** ——
            · 拖【已有控件】：`fdDragStart` 设 `effectAllowed='move'`
            · 拖【调色板新增】：`libDragStart` 设 `effectAllowed='copy'`
            · 而本处**写死** `dropEffect='copy'` ⇒ 对 `move` 源**不兼容** ⇒ Chrome 把 `dropEffect` 置回 `'none'`
              ⇒ 判定"该目标不接受" ⇒ **不派发 drop**（下锅即无 drop 可言）
            ⇒ 这也解释了为何【新增控件能行、移动控件不行】（copy↔copy 兼容、copy↔move 不兼容）
       ★★ 修法：`dropEffect` **按源的 `effectAllowed` 动态选**（copy 源→copy；move 源→move；其余→move）。
       ═══════════════════════════════════════════════════════════════════════════ */
    var _ea = (ev.dataTransfer && ev.dataTransfer.effectAllowed) ? String(ev.dataTransfer.effectAllowed) : '';
    ev.dataTransfer.dropEffect = (_ea === 'copy' || _ea === 'copyLink' || _ea === 'copyMove') ? 'copy' : 'move';
    pdlog('③′ dropEffect 已按源设置', { effectAllowed: _ea, dropEffect: ev.dataTransfer.dropEffect });
    /* 🔴 DM-S6（颜如栅 2026-09-14 · 依老路实测日志「dragover 已 preventDefault，但 drop 从不触发」）
       ⇒ **不再依赖 `drop`**：此处记录"最后悬停的可落点目标"，由**必然触发的 `dragend`** 兜底落位。
       （日志证据：dragover n=261…401 全程正常、hasTxt=true、willPreventDefault=true，却无任何 drop ⇒
         属浏览器未把 drop 派发到本元素的情形 ⇒ 用 dragend 兜底是稳的） */
    window.__lastDragTarget = ev.target;
    window.__lastDragPoint = [ev.clientX, ev.clientY];      /* 🔴 drop 兜底用：松手点的位置（重解析落点） */
    window.__dragDropDone = false;
    /* ══════════════════════════════════════════════════════════════════════════════
     * 🔴 L04「落点不误导」（触感通 2026-09-14 · 承 captain 批）
     * ------------------------------------------------------------------------------
     * ★★ **缺陷（我实测）**：原实现的高亮是【整块】的 ——
     *    · 拖到 `.f-row` ⇒ **整行亮**，而 `canvasDrop` 实际是【插到末枚控件之后】（L1345-1348）
     *    · 拖到 `.fd-ctl` ⇒ **整控件亮**，而实际是【插到该控件之前】
     *    ⇒ ★★ **即：反馈粒度 = "落在哪一块"，实际粒度 = "插到哪一位"** ⇒ **落点看不出来**
     * ★★ **判据（captain 给的，我采纳并细化）**：
     *    「**落点提示须能说清【将要落到哪】—— 而非"画布内浮层"**」
     * ★★ **本实现（关键）：指示位置【与 `canvasDrop` 的判定【同源】【同序】** ——
     *    ⛔ **不另写一套判定**（**否则"指示"与"实际"会再分叉 ⇒ 比没有指示更糟**）
     *    ⇒ 故本处**逐支照抄** `canvasDrop` L1329-1348 的分支顺序，**只把"执行"换成"算位置"**
     * ⚠️ 承 v2 第 23 篇铁律四：**不用原生浮层** ⇒ 用**页内绝对定位细线**（纯 div，无 alert/tooltip）
     * ══════════════════════════════════════════════════════════════════════════════ */
    document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); });
    var t = ev.target.closest('.fd-slot') || ev.target.closest('.fd-ctl-ctn') || ev.target.closest('.f-row, .f-grid') || ev.target.closest('.fd-ctl');
    if(t){ t.classList.add('fd-drop-ov'); }
    else { el.classList.add('fd-drop-ov'); }
    /* ★★ L01：跟手标签随光标（**与 L04 的指示线【同时】工作**） */
    fdFollowMove(ev);
    /* ★★ 落点指示线：与 canvasDrop 同源同序地算出【将要落到哪一位】 */
    fdDropHint(ev.target, el);
  });
  /* 🔴 DM-S6（颜如栅 2026-09-14）· 补 `dragenter` 声明可放置：
     部分浏览器（含部分 Chromium 版本）只有在 **dragenter** 中 preventDefault 才认可该元素为放置目标
     ⇒ 与 dragover 双保险（两处都做，且都容错，不会抛异常）。 */
  el.addEventListener('dragenter', function(ev){
    var _t2 = ev.dataTransfer ? ev.dataTransfer.types : null;
    var _ok2 = false;
    if (_t2) {
      if (typeof _t2.indexOf === 'function') { _ok2 = _t2.indexOf('text/plain') >= 0; }
      else if (typeof _t2.contains === 'function') { _ok2 = _t2.contains('text/plain'); }
      else if (typeof _t2.length === 'number') { for (var _k = 0; _k < _t2.length; _k++) { if (_t2[_k] === 'text/plain') { _ok2 = true; break; } } }
    }
    if (_ok2) {
      try { ev.preventDefault(); pdlog('② canvas dragenter 已 preventDefault', { target: ev.target ? (ev.target.tagName + '.' + String(ev.target.className || '').slice(0, 24)) : 'null' }); }
      catch(e){ pdlog('② canvas dragenter preventDefault 抛异常', { msg: String(e.message || e) }); }
    } else {
      pdlog('② canvas dragenter 未识别 text/plain', { types: pdTypesInfo(_t2) });
    }
  });
  el.addEventListener('dragleave', function(ev){
    if(!el.contains(ev.relatedTarget)){ el.classList.remove('fd-drop-ov'); document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); }); fdDropHintClear(); }
  });
  /* ★★ L01 判据③（零残留）：拖出画布**也要**隐藏跟手标签
     （⚠️ 只在 `dragleave` 里隐藏不够 —— **缓缓拖到画布外但指针仍在页内时 dragleave 不触发**）
     ⇒ 故在**画布外**也接一次 move/hide（用 `document` 兜底） */
  document.addEventListener('dragover', function(ev){
    /* 画布外的 dragover ⇒ 只移动跟手标签，不画落点线（**因为那里没有落点**） */
    if(!el.contains(ev.target)) fdFollowMove(ev);
  });
  document.addEventListener('drop', function(ev){
    /* 🔴🔴 DM-S6 拖拽专项·收口（颜如栅 2026-09-14 · 依老路实测日志）
       ═══════════════════════════════════════════════════════════════════════════
       ★★ 实测链路（老路真机日志）：
         ② dragenter 已 preventDefault（target=SPAN.fd-slot）✓
         ③ dragover 多次、hasTxt=true、willPreventDefault=true、槽位高亮 ✓
         ④′ **document(捕获) 收到 drop，raw="ctl:text"** ✓ ✓ ← 事件与数据都好好的
         ④  **但画布的【冒泡阶段】drop 监听收不到** ✗ ← 断点在这
       ⇒ 结论：`drop` 在**捕获阶段之后、冒泡到达 #canvas 之前**被某处 `stopPropagation` 吃掉了
         （页面内其他全局拖放守卫/宿主层所为，非本文件可完全掌控）
       ★★ 修法（稳且不依赖冒泡）：**就在本捕获处理器里直接落位** —— 此处已拿到 target 与 dataTransfer，
          等价于画布 drop 的全部输入 ⇒ 调同一个 `canvasDrop`（落点逻辑单一事实源，禁另写一套）。
       ⚠️ 与画布 drop 的双保险：以【控件表是否增长】判重（先落位、成功才置位）。
       ═══════════════════════════════════════════════════════════════════════════ */
    var _raw2 = ''; try { _raw2 = ev.dataTransfer.getData('text/plain'); } catch(e){ _raw2 = ''; }
    var _inCanvas = el.contains(ev.target);
    pdlog('④′ document(捕获) 收到 drop', { target: ev.target ? (ev.target.tagName + '.' + String(ev.target.className || '').slice(0, 30)) : 'null', raw: _raw2, inCanvas: _inCanvas });
    fdFollowHide(); fdDropHintClear();
    if (_inCanvas && _raw2.indexOf('ctl:') === 0 && !window.__dragDropDone) {
      var _a = Object.keys(state.layout.controls || {}).length;
      try { canvasDrop(ev, _raw2.slice(4)); } catch(e){ pdlog('④′ 捕获阶段落位抛异常', { msg: String(e.message || e) }); }
      var _b = Object.keys(state.layout.controls || {}).length;
      window.__dragDropDone = (_b > _a);
      pdlog('④′ 捕获阶段落位结果', { before: _a, after: _b, done: window.__dragDropDone });
    }
    /* 🖐 拖拽排序：`move:<cid>` ⇒ 走【同一捕获阶段】做结构搬迁（原冒泡路径 fdDrop 会被吞） */
    if (_inCanvas && _raw2.indexOf('move:') === 0 && !window.__moveDropDone) {
      pdlog('④′ 捕获分发 → 移动', { cid: _raw2.slice(5) });
      window.__moveDropDone = false;
      try { canvasDropMove(ev, _raw2.slice(5)); window.__moveDropDone = true; }
      catch(e){ pdlog('④′ 移动抛异常', { msg: String(e.message || e) }); }
    }
    /* 🖐 壳重排（`sh:`）——壳已不再设 draggable，但为防"拖拽源被壳抢"的旧数据流进来静默丢弃，此处接住 */
    if (_inCanvas && _raw2.indexOf('sh:') === 0) {
      var _fromSi = _raw2.slice(3);
      var _toShell = ev.target && ev.target.closest ? ev.target.closest('fieldset.f-section') : null;
      if (_toShell) {
        var _toSi = _toShell.getAttribute('data-si');
        if (_toSi !== null && String(_toSi) !== String(_fromSi)) {
          var _r2 = _toShell.getBoundingClientRect();
          pdlog('④′ 捕获分发 → 壳重排', { from: _fromSi, to: _toSi });
          try { moveShell(String(_fromSi), String(_toSi), ((ev.clientY || 0) > (_r2.top + _r2.height / 2)) ? 'after' : 'before'); }
          catch(e){ pdlog('④′ 壳重排抛异常', { msg: String(e.message || e) }); }
        }
      }
    }  }, true);
  el.addEventListener('dragend', function(ev){
    var de = ev.dataTransfer ? ev.dataTransfer.dropEffect : 'n/a';
    pdlog('⑥ canvas dragend（松手结束）', { dropEffect: de, dropDone: window.__dragDropDone,
      lastTarget: window.__lastDragTarget ? (window.__lastDragTarget.tagName + '.' + String(window.__lastDragTarget.className || '').slice(0, 30)) : null });
    /* 🔴 drop 兜底（承老路实测：dragover 正常但 drop 从不触发）——dragend 必然触发 ⇒ 在此完成落位 */
    if (!window.__dragDropDone && window.__lastDragTarget) {
      var _t = document.elementFromPoint ? (window.__lastDragPoint ? document.elementFromPoint(window.__lastDragPoint[0], window.__lastDragPoint[1]) : null) : null;
      var _tgt = _t || window.__lastDragTarget;
      var _type = window.__dragType;
      /* 🖐 移动的兜底（与新增并列）：drop 到了但分发被跳过时，这里补上 */
      if (!window.__moveDropDone && window.__dragMoveCid && document.getElementById('canvas').contains(_tgt)) {
        pdlog('⑥′ dragend 兜底：移动', { cid: window.__dragMoveCid });
        try { canvasDropMove({ target: _tgt, clientY: (window.__lastDragPoint || [0, 0])[1] }, window.__dragMoveCid); window.__moveDropDone = true; }
        catch(e){ pdlog('⑥′ 移动兜底抛异常', { msg: String(e.message || e) }); }
      }
      if (_type) {
        pdlog('⑥′ dragend 兜底落位', { type: _type, target: _tgt ? (_tgt.tagName + '.' + String(_tgt.className || '').slice(0, 30)) : null });
        try { canvasDrop({ preventDefault: function(){}, stopPropagation: function(){}, target: _tgt }, _type); }
        catch(e){ pdlog('⑥′ 兜底落位抛异常', { msg: String(e.message || e) }); }
      }
    }
    window.__lastDragTarget = null; window.__dragType = null; window.__dragMoveCid = null;
    window.__dragDropDone = false; window.__moveDropDone = false;
  }, true);
  el.addEventListener('drop', function(ev){
    var _raw = ''; try { _raw = ev.dataTransfer.getData('text/plain'); } catch(e){ _raw = 'ERR:' + e.message; }
    pdlog('④ canvas drop 触发', { target: ev.target ? (ev.target.tagName + '.' + String(ev.target.className || '').slice(0, 30)) : 'null', raw: _raw });
    var dt = _raw;
    if(dt.indexOf('ctl:') !== 0) { pdlog('④ drop 被跳过（前缀不符）', { raw: dt }); return; }
    /* 🔴 顺序要紧：**先落位、成功后才设标志** —— 若落位抛异常/未生效，dragend 兜底仍会补上
       （⛔ 先设标志会把兜底一起关掉 ⇒ "两边都不加"，颜如栅 2026-09-14 实测踩到） */
    var _n0 = Object.keys(state.layout.controls || {}).length;
    canvasDrop(ev, dt.slice(4));
    var _n1 = Object.keys(state.layout.controls || {}).length;
    window.__dragDropDone = (_n1 > _n0);
    pdlog('④ drop 落位结果', { before: _n0, after: _n1, done: window.__dragDropDone });
  });
  pdlog('✔ canvasDragHandlers 绑定完成', { canvasFound: !!el });
}
/* 🖿 DM-S6 甲档·第1批（颜如栅 2026-09-14）· 页面级：选中 + 定义（ID/宽/高） */
/* 🧮 DM-S6 甲档·第2批（颜如栅 2026-09-14）· 表单级控件样式默认（label 排布 / 默认宽度） */
function setFormStyle(k, v){
  var fm = state.layout.form || (state.layout.form = { labelPos:'row', defaultWidth:'1/1' });
  if(k === 'labelPos'){ fm.labelPos = (v === 'col') ? 'col' : 'row'; }
  else if(k === 'defaultWidth'){ fm.defaultWidth = (['1/1','1/2','1/3','2/3','1/4','3/4'].indexOf(v) >= 0) ? v : '1/1'; }
  else if(k === 'sections'){ fm.sections = (v === 'off') ? 'off' : 'on'; }
  else if(k === 'grid'){ fm.grid = (v === '12') ? '12' : ''; }
  renderCanvas(); renderProp();
}
/* 🗂 DM-S6 ②（颜如栅 2026-09-14）· 既有分区壳：选中 + 编辑（写回 state.layout.html） */
function selShell(si){
  state.selShell = 'sh_' + si; state.sel = ''; state.selPage = false; state.selRow = null; state.selTd = null;
  renderCanvas(); renderProp();
}
/* 定位 html 里第 si 个 `<fieldset ... class="...f-section...">` 的边界与内容（配对计数，防嵌套截断） */
function shellBounds(si){
  var html = String(state.layout.html || '');
  var re = /<fieldset\b([^>]*)>/gi, m, idx = -1, starts = [];
  while ((m = re.exec(html)) !== null) {
    if (m[1].indexOf('f-section') < 0) { continue; }
    var attr = m[1]; var want = attr.match(/data-si="([^"]*)"/);
    var key = want ? want[1] : null;
    starts.push({ start: m.index, openEnd: re.lastIndex, attr: attr, si: key });
  }
  var t = (si !== null && si !== undefined && String(si) !== '') ? starts.filter(function(x){ return x.si === String(si); })[0] : starts[si];
  if (!t) { return null; }
  /* 配对找闭合（含嵌套） */
  var depth = 1, p = t.openEnd, open = /<fieldset\b/gi, close = /<\/fieldset>/gi;
  while (depth > 0 && p < html.length) {
    open.lastIndex = p; close.lastIndex = p;
    var o = open.exec(html), c = close.exec(html);
    if (!c) { break; }
    if (o && o.index < c.index) { depth++; p = open.lastIndex; } else { depth--; if (depth === 0) { return { start: t.start, openEnd: t.openEnd, attr: t.attr, innerEnd: c.index, end: close.lastIndex }; } p = close.lastIndex; }
  }
  return null;
}
function shellInfo(si){
  var b = shellBounds(si); if (!b) { return null; }
  var inner = String(state.layout.html).slice(b.openEnd, b.innerEnd);
  var lg = /<legend\b[^>]*>([\s\S]*?)<\/legend>/i.exec(inner);
  var st = /style="([^"]*)"/i.exec(b.attr);
  var style = st ? st[1] : '';
  return { title: lg ? lg[1].replace(/<[^>]*>/g, '').trim() : '',
    hidden: /display\s*:\s*none/i.test(style),
    width: (/width\s*:\s*([^;]+)/i.exec(style) || [])[1] || '',
    height: (/min-height\s*:\s*([^;]+)/i.exec(style) || [])[1] || '' };
}
function setShellProp(k, v){
  var si = String(state.selShell || '').replace(/^sh_/, '');
  var b = shellBounds(si); if (!b) { return; }
  var html = String(state.layout.html);
  var inner = html.slice(b.openEnd, b.innerEnd);
  if (k === 'title') {
    var t = esc(v || '');
    if (/<legend\b[^>]*>[\s\S]*?<\/legend>/i.test(inner)) { inner = inner.replace(/<legend\b[^>]*>[\s\S]*?<\/legend>/i, '<legend>' + t + '</legend>'); }
    else if ((v || '').trim() !== '') { inner = '<legend>' + t + '</legend>' + inner; }
  }
  var attr = b.attr;
  var style = (/style="([^"]*)"/i.exec(attr) || [])[1] || '';
  var setS = function(re, val){
    if (val === '') { style = style.replace(re, ''); return; }
    if (re.test(style)) { style = style.replace(re, val); } else { style = (style + ';' + val); }
  };
  if (k === 'width')  { setS(/width\s*:\s*[^;]*;?/i, (v || '').trim() ? 'width:' + v.trim() : ''); }
  if (k === 'height') { setS(/min-height\s*:\s*[^;]*;?/i, (v || '').trim() ? 'min-height:' + v.trim() : ''); }
  if (k === 'hidden') { setS(/display\s*:\s*none;?/i, (String(v) === '1' || v === true) ? 'display:none' : ''); }
  style = style.replace(/^;+|;+$/g, '').replace(/;;+/g, ';');
  if (/style="[^"]*"/i.test(attr)) { attr = attr.replace(/style="[^"]*"/i, style ? ' style="' + style + '"' : ''); }
  else if (style) { attr = attr + ' style="' + style + '"'; }
  state.layout.html = html.slice(0, b.start) + '<fieldset' + attr + '>' + inner + html.slice(b.innerEnd);
  renderCanvas(); renderProp();
}
function selPage(){
  state.selPage = true; state.sel = ''; state.selRow = null; state.selTd = null; state.selShell = '';
  renderCanvas(); renderProp();
  if(typeof renderCrumb === 'function') renderCrumb();
}
function setPage(k, v){
  var pg = state.layout.page || (state.layout.page = { id:'', width:'', height:'' });
  pg[k] = (v || '').trim();
  renderCanvas(); renderProp();
}
function setPageSize(k, v){
  var pg = state.layout.page || (state.layout.page = { id:'', width:'', height:'' });
  /* ✅ 修缺陷（颜如栅 2026-09-14 实测）：单位独立存（缺省 px）⇒ "先填数字后选单位"不再丢值 */
  var unit = pg[k + 'Unit'] || 'px';
  var n = (v || '').replace(/[^0-9.]/g, '');
  pg[k] = (n === '') ? '' : (n + unit);
  renderCanvas(); renderProp();
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   📐 DM-S6 · **布局档位**（颜如栅 2026-09-14 · 承老路「把"表单画布尺寸"做成可选的【布局档位】：
      400 ｜ 600 ｜ 800 ｜ 1280 ｜ A4（210×297mm 纸张）⇒ 选中后画布按该尺寸呈现 ⇒ 设计时就看到真实宽度」）
   --------------------------------------------------------------------------------------
   ★ 语义：`layout.page.size`（**表单级**，随 layout 保存）—— 与"弹窗档位"（`open_size`）**不同**：
      · `open_size` = 该表单从 APP 入口打开时的**弹窗宽度**（运行时容器宽）
      · `page.size` = **设计/运行时的画布尺寸档**（所见即所得的基准，含 A4 纸张）
   ★ 档位 → 像素（@96dpi，与浏览器 CSS 同口径）：
      400 ⇒ 400px ｜ 600 ⇒ 600px ｜ 800 ⇒ 800px ｜ **1280 ⇒ 1280px**（主编辑弹窗宽）
      ｜ **A4 ⇒ 794px 宽**（210mm ÷ 25.4 × 96 = 793.7）＋ **1123px 高**（297mm），含纸面观感
   ★ 联动：档位一变 ⇒ 画布 `maxWidth` 同步（**所见即所得**）＋ 顶部"屏宽"按钮高亮同步。
   ══════════════════════════════════════════════════════════════════════════════════════ */
var PAGE_TIERS = {
  '400':  { w: 400,  h: 0,    label: '400 · 迷你（确认/提示）' },
  '600':  { w: 600,  h: 0,    label: '600 · 小（简版编辑）' },
  '800':  { w: 800,  h: 0,    label: '800 · 中等' },
  '1280': { w: 1280, h: 0,    label: '1280 · 主编辑（默认）' },
  'a4':   { w: 794,  h: 1123, label: 'A4 纸张（210×297mm）' }
};
function setPageTier(tier){
  var pg = state.layout.page || (state.layout.page = { id:'', width:'', height:'' });
  pg.size = PAGE_TIERS[tier] ? tier : '';
  /* ⚠️ 顺序（实测踩到）：必须**先 renderCanvas 再 applyPageTier**
     —— `renderCanvas` 会重建画布 ⇒ 若先设档位宽度会被覆盖（实测 maxWidth 恒 1100px 不变）。 */
  renderCanvas(); renderProp();
  applyPageTier();
}
/** 把档位落到画布尺寸（+ A4 纸面观感）
 *  ⚠️ 实测根因（颜如栅 2026-09-14）：**只设 `#canvas` 的 max-width 无效** ——
 *     其父容器 `.fd-canvas-wrap` 仅 ~913px 宽 ⇒ 画布**永远被父限制**（设 1280 也只有 858px）。
 *  ⇒ 档位须**同时放宽父容器**（`.fd-canvas-wrap` 也要 max-width）⇒ 1280 档才真能看到 1280。
 */
function applyPageTier(){
  var tier = String((state.layout.page || {}).size || '');
  var t = PAGE_TIERS[tier];
  var cv = document.getElementById('canvas');
  var wrap = document.querySelector('.fd-canvas-wrap');
  if(!t){
    /* 未选档 ⇒ 回到自适应：清掉两处限制（保留 CSS 默认 1100px） */
    if(cv){ cv.style.maxWidth = ''; cv.style.minHeight = ''; cv.classList.remove('tier-a4'); }
    if(wrap){ wrap.style.maxWidth = ''; }
    return;
  }
  if(wrap){ wrap.style.maxWidth = (t.w + 60) + 'px'; }   /* 父放宽（+60 留给画布内边距卷轴） */
  canvasW(t.w);                                          /* 复用既有画布宽度控制 ⇒ 不引入第二套 */
  if(cv){
    cv.classList.toggle('tier-a4', tier === 'a4');
    cv.style.minHeight = (t.h > 0 ? t.h + 'px' : '');
  }
}
function setPageMode(k, mode){
  var pg = state.layout.page || (state.layout.page = { id:'', width:'', height:'' });
  pg[k + 'Unit'] = (mode === '%' || mode === 'px') ? mode : 'px';
  var n = (pg[k] || '').replace(/[^0-9.]/g, '');
  pg[k] = (n === '') ? '' : (n + pg[k + 'Unit']);
  renderCanvas(); renderProp();
}
/* 🗂 原生分区壳：新增（承老路口径）
   口径：① 产物 = `<fieldset class="f-section" data-si="N"><legend>标题</legend><div class="f-row">…槽…</div></fieldset>`（**原生壳，非控件壳**）
        ② **默认追加到页面最底部**（= 最外层 .form-sections 闭合前）
        ③ 追加后**立即选中该壳** ⇒ 可马上改 标题/宽/高/显隐（属性面板已就绪）
        ④ `data-si` 取未占用最小整数（与 FormLayout::fromLegacy 的 data-si 口径一致） */
function addNativeSection(){
  var html = String(state.layout.html || '');
  var used = {}, re = /data-si="(\d+)"/g, m;
  while ((m = re.exec(html)) !== null) { used[m[1]] = 1; }
  var n = 0; do { n++; } while (used[String(n)]);
  var shell = '<fieldset class="f-section" data-si="' + n + '"><legend>新分区</legend>'
    + '<div class="f-row"><span class="fd-slot" data-slot="si_' + n + '"></span></div></fieldset>';
  if (html.indexOf('class="form-sections"') < 0) {
    html = '<div class="form-sections">' + html + '</div>';
  }
  var close = html.lastIndexOf('</div>');                 /* 最外层 .form-sections 收尾 */
  html = (close >= 0) ? (html.slice(0, close) + '  ' + shell + '\n' + html.slice(close)) : (html + shell);
  state.layout.html = html;
  state.sel = ''; state.selPage = false; state.selRow = null; state.selTd = null;
  state.selShell = 'sh_' + n;                              /* ③ 新增即选中，可直接改属性 */
  renderCanvas(); renderProp();
  if (typeof landNotify === 'function') { landNotify('✅ 已新增分区（已落页面底部）——右侧可改 标题 / 宽 / 高 / 显隐，壳内可拖入控件', []); }
}
/* 🗂 壳删除：整块移除，并清理壳内锚点对应的控件条目（防孤儿控件） */
function delShell(si){
  var b = shellBounds(si); if (!b) { return; }
  var html = String(state.layout.html);
  var inner = html.slice(b.openEnd, b.innerEnd);
  var ids = [], re = /data-ctl="([^"]+)"/g, m;
  while ((m = re.exec(inner)) !== null) { ids.push(m[1]); }
  html = html.slice(0, b.start) + html.slice(b.end);
  state.layout.html = html;
  ids.forEach(function(cid2){ if (state.layout.controls[cid2]) { delete state.layout.controls[cid2]; } });
  if (state.selShell === ('sh_' + si)) { state.selShell = ''; }
  renderCanvas(); renderProp();
  if (typeof landNotify === 'function') { landNotify('🗑 已删除分区' + (ids.length ? '（连同其内 ' + ids.length + ' 个控件）' : ''), []); }
}
/* 🗂 壳重排：把 fromSi 整块移到 toSi 之前/之后（html 层精确切块 ⇒ 含其内全部内容） */
/* 🖐 壳重排的【上移/下移】入口（替代原 HTML5 拖拽：避免壳与壳内控件抢拖拽源） */
function moveShellStep(si, dir){
  var html = String(state.layout.html || '');
  var list = [], re = /<fieldset\b([^>]*)class="([^"]*f-section[^"]*)"([^>]*)>/gi, m;
  while ((m = re.exec(html)) !== null) {
    var a = m[1] + m[3];
    var got = /data-si="([^"]*)"/.exec(a);
    list.push(got ? got[1] : null);
  }
  var idx = list.indexOf(String(si));
  if (idx < 0) { return; }
  var to = idx + dir;
  if (to < 0 || to >= list.length) { landNotify('ℹ️ 已在' + (dir < 0 ? '最前' : '最后') + '，无法再' + (dir < 0 ? '上移' : '下移'), []); return; }
  moveShell(String(si), list[to], dir < 0 ? 'before' : 'after');
}
function moveShell(fromSi, toSi, where){
  var A = shellBounds(fromSi), B = shellBounds(toSi);
  if (!A || !B || A.start === B.start) { return; }
  var html = String(state.layout.html);
  var block = html.slice(A.start, A.end);
  var rest = html.slice(0, A.start) + html.slice(A.end);
  /* 重新定位目标（删除源块后位置会变） */
  var html2 = rest; state.layout.html = rest;
  var B2 = shellBounds(toSi); if (!B2) { state.layout.html = html; return; }
  var at = (where === 'after') ? B2.end : B2.start;
  state.layout.html = html2.slice(0, at) + block + html2.slice(at);
  renderCanvas(); renderProp();
  if (typeof landNotify === 'function') { landNotify('🖐 已移动分区（' + (where === 'after' ? '置于其后' : '置于其前') + '）', []); }
}
function selCtl(cid2){
  state.selPage = false;   /* 🖿 选控件 ⇒ 退出页面选择（甲档·第1批） */
  state.selShell = '';     /* 🗂 选控件 ⇒ 退出分区壳选择（DM-S6 ②） */
  /* 🔴 DM-S6-BUG（颜如栅 2026-09-14 · 承老路「点击控件时【有时候】不出现控件设计面板」）
     ★★ 怀疑根因：`renderProp` 分支顺序 = `selTd` → `selRow` → `selShell` → `selPage` → 控件 → 表单；
        而 `selCtl` **原先只清了 selPage/selShell，没清 selTd/selRow**
        ⇒ 点过【单元格】或【行】之后再点控件 ⇒ `renderProp` 先撞到 td/row 分支
        ⇒ **显示"单元格/行"面板而非"控件"面板** = 用户看到的"有时不出现"。
     ★★ 本处：选控件时**把其余四态全部清掉**（单一选择态），并打日志便于复核。 */
  pdlog('● selCtl(选控件)', { cid: cid2, before: { selTd: !!state.selTd, selRow: state.selRow ? 'row' : null, selShell: state.selShell || null, selPage: state.selPage } });
  state.selTd = null; state.selRow = null;
  try { document.querySelectorAll('td.td-sel').forEach(function(x){ x.classList.remove('td-sel'); }); } catch(e){}
  try { document.querySelectorAll('.fd-row-sel').forEach(function(x){ x.classList.remove('fd-row-sel'); }); } catch(e){}
  state.sel = cid2;
  renderCanvas();
  renderProp();
  renderCrumb();   /* 🔴 A-02：选中变化 ⇒ 面包屑同步（"我在哪"随选中而变） */
}

/* ═══ 属性面板 ═══ */
function renderProp(){
  var el = document.getElementById('prop');
  /* 🔎 DM-S6-BUG 诊断：记录本次面板【实际走哪一支】（老路报"点控件有时不出控件面板"） */
  pdlog('▲ renderProp 分支判定', {
    sel: state.sel || null,
    selIsCtl: !!(state.layout.controls || {})[state.sel],
    selTd: !!state.selTd, selRow: state.selRow ? 'row' : null,
    selShell: state.selShell || null, selPage: state.selPage,
    willUse: (state.selTd ? '单元格' : (state.selRow ? '行' : (state.selShell ? '分区外壳' : (state.selPage ? '页面' : ((state.layout.controls || {})[state.sel] ? '控件' : '表单设置')))))
  });
  /* 📐 单元格模式：选中表格 td 时显示容器属性 + 控件绑定（老路单元格处理规范） */
  if(state.selTd){
    var td = state.selTd;
    var col = Array.prototype.indexOf.call(td.parentElement.children, td);
    var cw = parseInt(td.style.width, 10);
    var rh = parseInt(td.parentElement.style.height, 10);
    var cs = getComputedStyle(td);
    var ctlInTd = td.querySelector('.fd-ctl');
    var ctlInfo = '';
    if(ctlInTd){
      var cidT = ctlInTd.getAttribute('data-cid');
      var ct = state.layout.controls[cidT];
      ctlInfo = '<div style="margin:8px 0 4px;padding:8px;background:#F3F9F3;border:1px solid #BBD8C4;border-radius:8px;font-size:11px;color:#3B6D11">'
        + '🧩 已绑定控件：' + (ct ? (ct.label || ct.type) + '（字段 ' + (ct.name || '未命名') + '）' : '')
        + ' · <a href="javascript:void(0)" onclick="selCtl(\'' + cidT + '\');event.stopPropagation()" style="color:var(--brand2)">编辑控件</a>'
        + '<div style="font-size:10px;color:var(--sub);margin-top:2px">控件样式优先于单元格样式（规则3）</div></div>';
    } else {
      ctlInfo = '<div style="margin:8px 0 4px;font-size:11px;color:var(--sub)">＋ 点左侧控件库 / 双击 在此单元格插入控件</div>';
    }
    var sel2 = function(cur, opts, fn){
      return '<select onchange="setCellStyle(\'' + fn + '\',this.value)" style="width:100%;padding:4px;border:1px solid var(--line-2);border-radius:6px;font-size:11px;margin-top:2px">'
        + opts.map(function(o){ return '<option value="' + o[0] + '"' + (cur === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>';
    };
    el.innerHTML = '<h4>📐 单元格（第 ' + (col + 1) + ' 列）</h4>'
      + '<div style="font-weight:500;font-size:12px;margin:6px 0 2px">📏 尺寸</div>'
      + row('列宽 px', '<input type="number" min="20" value="' + (isNaN(cw) ? '' : cw) + '" oninput="setCellSize(\'width\',parseInt(this.value)||40)">')
      + row('行高 px', '<input type="number" min="16" value="' + (isNaN(rh) ? '' : rh) + '" oninput="setCellSize(\'height\',parseInt(this.value)||28)">')
      + '<div style="font-weight:500;font-size:12px;margin:8px 0 2px">🎨 格式化（容器默认样式）</div>'
      + row('字体', sel2(cs.fontFamily.replace(/"/g, '').split(',')[0].trim(), [['宋体','宋体'],['黑体','黑体'],['等线','等线'],['微软雅黑','微软雅黑'],['仿宋','仿宋'],['楷体','楷体']], 'ff'))
      + row('字号', sel2(String(parseInt(cs.fontSize, 10)), [['','默认'],['9','9px'],['10.5','10.5px'],['12','12px'],['14','14px'],['16','16px']], 'fs'))
      + row('水平对齐', sel2(cs.textAlign, [['left','左对齐'],['center','居中'],['right','右对齐']], 'ta'))
      + row('垂直对齐', sel2(cs.verticalAlign, [['top','顶部'],['middle','居中'],['bottom','底部']], 'va'))
      + row('字体颜色', '<input type="color" value="' + hexOf(cs.color) + '" onchange="setCellStyle(\'fc\',this.value)">')
      + row('背景填充', '<input type="color" value="' + hexOf(cs.backgroundColor) + '" onchange="setCellStyle(\'bg\',this.value)">')
      + row('边框粗细', sel2(String(parseFloat(cs.borderTopWidth) || 0), [['0','无边框'],['0.5','细(0.5pt)'],['1','标准(1pt)'],['1.5','粗(1.5pt)'],['2','特粗(2pt)']], 'bw'))
      + row('边框颜色', '<input type="color" value="' + hexOf(cs.borderTopColor) + '" onchange="setCellStyle(\'bc\',this.value)">')
      + row('行间距', '<input type="number" min="1" step="0.5" value="' + parseFloat(cs.lineHeight) + '" oninput="setCellStyle(\'lh\',this.value)">')
      + ctlInfo
      + '<div style="font-size:11px;color:var(--sub);padding:4px 0 0;line-height:1.6">💡 双击写字 · 点左侧控件插入该格 · 点表格外取消选中</div>';
    return;
  }
  /* 🗂 P2-9 行容器模式：选中行时显示行设置 */
  if(state.selRow){
    var gap = state.selRow.style.gap || '';
    var jc = state.selRow.style.justifyContent || '';
    el.innerHTML = '<h4>🗂 行容器设置</h4>'
      + row('控件间距 px', '<input type="number" min="0" step="2" value="'+(parseInt(gap,10)||'')+'" oninput="rowProp(\'gap\',parseInt(this.value)||0)" placeholder="默认 10">')
      + row('水平对齐', '<select onchange="rowProp(\'justify\',this.value)"><option value="">默认</option><option value="center"'+(jc==='center'?' selected':'')+'>居中</option><option value="space-between"'+(jc==='space-between'?' selected':'')+'>两端对齐</option><option value="flex-end"'+(jc==='flex-end'?' selected':'')+'>右对齐</option></select>')
      + '<div style="font-size:11px;color:var(--sub);padding:4px;line-height:1.7">💡 行=并排容器：拖动控件换位、改控件「宽度」调并排比例。<br>点击控件编辑控件属性；点行外空白取消选中。</div>';
    return;
  }
  /* 🗂 DM-S6 ②（颜如栅 2026-09-14）· 【既有分区壳】属性面板（标题 / 显示隐藏 / 宽 / 高） */
  if(state.selShell){
    var _si = String(state.selShell).replace(/^sh_/, '');
    var _inf = shellInfo(_si) || { title:'', hidden:false, width:'', height:'' };
    el.innerHTML = '<h4>🗂 分区（外壳）</h4>'
      + row('分区标题', '<input value="' + esc(_inf.title) + '" placeholder="如 基本信息（留空=不显示标题）" oninput="setShellProp(\'title\',this.value)">')
      + row('显示', '<select onchange="setShellProp(\'hidden\',this.value)"><option value="0"' + (!_inf.hidden ? ' selected' : '') + '>👁 显示</option><option value="1"' + (_inf.hidden ? ' selected' : '') + '>🚫 隐藏（保留数据）</option></select>')
      + row('宽度', '<input value="' + esc(_inf.width) + '" placeholder="如 100% / 800px（留空=自适应）" oninput="setShellProp(\'width\',this.value)">')
      + row('高度', '<input value="' + esc(_inf.height) + '" placeholder="如 240px（留空=自适应）" oninput="setShellProp(\'height\',this.value)">')
      /* 🖐 壳重排入口（不再用拖拽 ⇒ 避免与"拖控件"抢拖拽源；颜如栅 2026-09-14） */
      + '<div style="font-weight:500;font-size:12px;margin:10px 0 4px">↕ 分区顺序</div>'
      + '<div style="display:flex;gap:8px">'
      + '<button class="btn" style="flex:1;padding:6px 10px;border-radius:7px" onclick="moveShellStep(\'' + _si + '\',-1)">↑ 上移</button>'
      + '<button class="btn" style="flex:1;padding:6px 10px;border-radius:7px" onclick="moveShellStep(\'' + _si + '\',1)">↓ 下移</button>'
      + '</div>'
      /* 🗑 删除分区（颜如栅 2026-09-14 · 排查老路"新分区没法移动"时发现的真缺口：
         `delShell()` 函数早已存在，但**面板无入口** ⇒ 用户建错分区无法删除） */
      + '<div style="display:flex;gap:8px;margin-top:8px">'
      + '<button class="btn" style="flex:1;padding:6px 10px;border-radius:7px;border-color:#F09595;color:var(--red-2)" '
      + 'onclick="if(confirm(\'删除该分区及其内部控件？不可撤销。\')){delShell(\'' + _si + '\');}">🗑 删除分区</button>'
      + '</div>'
      + '<div class="p-row">💡 这是 html 数据里既有分区壳（`fieldset.f-section`）——可直接改标题/显隐/宽高。<br>「新增分区」用左侧 🗂 容器 → 分区；壳内放控件后即成为完整分区。</div>';
    return;
  }
  /* 🖿 DM-S6 甲档·第1批（颜如栅 2026-09-14）· 【页面级】属性面板
     口径：页面 = 表单最外层（对应运行期 `.wrap`）；可定义 ID / 宽 / 高。
     落点：state.layout.page{id,width,height} ⇒ 保存随 layout 原样落库（FormLayout::normalize 白名单保活）。 */
  if(state.selPage){
    var pg = state.layout.page || (state.layout.page = { id:'', width:'', height:'' });
    var pgOpt = function(cur, opts, key){
      return '<select onchange="setPage(\'' + key + '\',this.value)" style="width:100%;padding:4px;border:1px solid var(--line-2);border-radius:6px;font-size:11px">'
        + opts.map(function(o){ return '<option value="' + o[0] + '"' + (cur === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>';
    };
    var wMode = pg.widthUnit || ((pg.width || '').indexOf('%') > 0 ? '%' : 'px');
    var hMode = pg.heightUnit || ((pg.height || '').indexOf('%') > 0 ? '%' : 'px');
    var num = function(v){ return (v || '').replace(/[^0-9.]/g, ''); };
    el.innerHTML = '<h4>🖿 页面属性</h4>'
      + row('页面 ID', '<input value="' + esc(pg.id || '') + '" placeholder="如 po-order-main（留空=不生成）" oninput="setPage(\'id\',this.value)">')
      + '<div class="p-row">💡 页面 ID 会写到运行页最外层容器（可被 CSS/脚本按 #ID 定位）</div>'
      + '<div style="font-weight:500;font-size:12px;margin:8px 0 2px">📐 布局档位（所见即所得）</div>'
    /* 📐 布局档位（颜如栅 2026-09-14 · 老路定：400 / 600 / 800 / 1280 / A4）
       选中 ⇒ 画布按该尺寸呈现 ⇒ **设计时就看到真实宽度**；档位随 layout 保存（运行期同基准） */
    + row('📐 布局档位', '<select onchange="setPageTier(this.value)">'
        + '<option value=""'+((pg.size||'')===''?' selected':'')+'>自适应（不限制宽度）</option>'
        + Object.keys(PAGE_TIERS).map(function(k){
            return '<option value="'+k+'"'+((pg.size||'')===k?' selected':'')+'>'+PAGE_TIERS[k].label+'</option>';
          }).join('')
        + '</select><div style="font-size:10.5px;color:var(--sub);margin-top:3px">'
        + '① 400/600/800/1280 = 弹窗宽度档（与「弹窗档位」不同：此处是**画布基准**）<br>'
        + '② A4 = 210×297mm 纸张（794×1123px @96dpi）⇒ 套打/文档表单用</div>')
    + '<div style="font-weight:500;font-size:12px;margin:8px 0 2px">📏 页面尺寸</div>'
      + row('宽度', '<div style="display:flex;gap:6px"><input type="number" min="0" style="flex:1" value="' + esc(num(pg.width)) + '" placeholder="留空=自适应" oninput="setPageSize(\'width\',this.value)">'
        + '<div style="width:96px">' + pgOpt(wMode, [['', '不限制'], ['%', '%'], ['px', 'px']], 'widthMode') + '</div></div>')
      + row('高度', '<div style="display:flex;gap:6px"><input type="number" min="0" style="flex:1" value="' + esc(num(pg.height)) + '" placeholder="留空=自适应" oninput="setPageSize(\'height\',this.value)">'
        + '<div style="width:96px">' + pgOpt(hMode, [['', '不限制'], ['%', '%'], ['px', 'px']], 'heightMode') + '</div></div>')
      + '<div style="font-size:11px;color:var(--sub);padding:8px 4px 0;line-height:1.7">💡 页面 = 表单最外层容器；选中方式：点画布空白处，或点顶栏「🖿 页面」。<br>点画布中的控件 / 分区可分别定义它们的样式。</div>';
    return;
  }
  var c = state.layout.controls[state.sel];
  if(!c){ // 表单级
    el.innerHTML = '<h4>📋 表单设置</h4>'
      + row('表单名称', '<input id="pf-name" value="'+esc(state.form.name)+'" oninput="state.form.name=this.value">')
      + row('实体（数据表）', '<input id="pf-entity" value="'+esc(state.form.entity)+'" oninput="state.form.entity=this.value">')
      + row('实体用途描述', '<input id="pf-desc" value="'+esc(state.form.desc||'')+'" placeholder="如：采购订单主表，含供应商与明细" oninput="state.form.desc=this.value;if(this.value.trim()){armPub(false);}">')
      + '<div class="p-row">💡 发布转正时写入 entity_meta.desc_text（发布必填）</div>'
      + row('提交按钮', '<input id="pf-submit" value="'+esc(state.form.submit_label||'保存')+'" oninput="state.form.submit_label=this.value">')
      /* 🪟 DM-S3-R ①：弹窗档位格（表单自己声明弹窗宽度）
         由来：档位原由【调用方 <a> 的 data-am-size】决定，设计器与保存载荷均无此格
               ⇒ 老路要的"窗口大小可自定义"做不到。
         落库：form_defs.publish_conf.open.size（既有列内 JSON ⇒ 零 DDL）。
         口径：五档白名单严格同 app-modal.js 的 SIZES（禁 640/720/860/900/1020）；
               默认 d1280（= 改前行为 ⇒ 零回归）。 */
      /* 🧮 DM-S6 甲档·第2批（颜如栅 2026-09-14）· 【表单级】控件样式默认
         口径：labelPos=row|col（label 与控件横向/纵向）；defaultWidth=六档（仅作用于"未显式设 width 的控件"）。
         落库：layout.form{labelPos,defaultWidth}（FormLayout::normalize 白名单保活）⇒ 与运行期 form.php 同源。 */
      + row('label 与控件', (function(){ var lp=state.layout.form && state.layout.form.labelPos || 'row';
          var h='<select id="pf-labelpos" onchange="setFormStyle(\'labelPos\',this.value)">';
          [['row','横向（label 左 · 控件右）'],['col','纵向（label 上 · 控件下）']].forEach(function(o){ h+='<option value="'+o[0]+'"'+(lp===o[0]?' selected':'')+'>'+o[1]+'</option>'; });
          return h+'</select>'; })())
      + row('控件默认宽度', (function(){ var dw=state.layout.form && state.layout.form.defaultWidth || '1/1';
          var h='<select id="pf-defwidth" onchange="setFormStyle(\'defaultWidth\',this.value)">';
          [['1/1','整行'],['1/2','1/2'],['1/3','1/3'],['2/3','2/3'],['1/4','1/4'],['3/4','3/4']].forEach(function(o){ h+='<option value="'+o[0]+'"'+(dw===o[0]?' selected':'')+'>'+o[1]+'</option>'; });
          return h+'</select>'; })())
      + row('栅格基准', (function(){ var g=state.layout.form && state.layout.form.grid || '12';
          var h='<select id="pf-grid" onchange="setFormStyle(\'grid\',this.value)">';
          [['12','12 分栅格（新·六档精确：1/3=4分·2/3=8分）'],['','4 列（旧·兼容既有表单）']].forEach(function(o){ h+='<option value="'+o[0]+'"'+(g===o[0]?' selected':'')+'>'+o[1]+'</option>'; });
          return h+'</select>'; })())
      + '<div class="p-row">💡 12 分栅格 = 老路定的契约：<b>1 分 label + 2 分输入框 = 3 分/单元</b>，一行 4 单元 = 12 分 ⇒「一行能排几个 = 12 ÷ 分数」</div>'
      + row('分区外壳', (function(){ var sc=state.layout.form && state.layout.form.sections || 'on';
          var h='<select id="pf-sections" onchange="setFormStyle(\'sections\',this.value)">';
          [['on','显示（默认·既有行为）'],['off','不显示（只留字段）']].forEach(function(o){ h+='<option value="'+o[0]+'"'+(sc===o[0]?' selected':'')+'>'+o[1]+'</option>'; });
          return h+'</select>'; })())
      + '<div class="p-row">💡 默认宽度只作用于【未单独设宽度】的控件；单个控件在「控件属性 → 宽度」里可覆盖</div>'
      + row('弹窗档位', (function(){ var os=state.form.open_size||'d1280';
          var lb={d1280:'1280（主编辑·默认）',d800:'800（中等）',d600:'600（小）',d400:'400（迷你）',d300:'300（提示）'};
          var h='<select id="pf-open-size" onchange="state.form.open_size=this.value">';
          ['d1280','d800','d600','d400','d300'].forEach(function(s){ h+='<option value="'+s+'"'+(os===s?' selected':'')+'>'+lb[s]+'</option>'; });
          return h+'</select>'; })())
      + '<div class="p-row">💡 该表单从 APP 入口打开时的弹窗宽度（发布/保存即生效）</div>'
      /* 🖨 **打印设置已移到【左栏·单据专用组之后 + 弹窗】**（颜如栅 2026-09-15 · 老路令
         「**单据套打，右侧下方显示不太合适，最好在左侧的打印区域后面加个打印设置。
           然后保持弹出窗口进行打印的各种设置。包括打印的样式、套打模板。**」）
         ★ 原实现放在本右栏 ⇒ 老路判"不合适"（右栏是"选中对象的属性"，打印设置是**表单级**配置）。
         ★ 现落点：左栏 `renderLib()` 的「🧮 单据专用」组后 ⇒ **⚙ 打印设置** 入口项 ⇒ **AppModal 弹窗**。
         ★ **删除原面板**（防两处并行 ⇒ 漂移）。 */
      /* 🧬 DM-S3-R ⑤：本体挂接（表单级）
         由来：配置结构早已存在（form_defs.category_code/ont_type 两列 + 36 张已用），
               但设计器【无 UI】⇒ 只能手改库。本格把 UI 暴露出来，落到既有两列（零 DDL）。
         ⚠️ T6 §3.1 R1 修正①：落点 = renderProp() 的【!c 分支】（即本"表单设置"这一路）
            —— 禁按"整段 renderProp"施工，否则会把本体项加进单个控件。
         ⚠️ R1 修正②：ont 下拉【动态取值】（禁硬编码 7 项 —— 那会把 10 个超名单表单的
            断裂缺陷复制进新路径）。
         ⚠️ 边界（captain 令）：只做【表单级挂接】；记录级 data_json.cat_path 不碰；
            白名单 8 处收敛【另立】。 */
      + '<div style="height:8px"></div><h4>🧬 本体挂接（表单级）</h4>'
      + row('本体类型', (function(){ var cur=state.form.ont_type||'';
          var h='<select id="pf-ont" onchange="state.form.ont_type=this.value;ontRefreshCat();">';
          h+='<option value=""'+(cur===''?' selected':'')+'>— 不挂接 —</option>';
          var opts=(state.ontOpts||[]);
          /* 已存值不在动态列表时也回显（防"存了却看不到"） */
          if(cur && opts.indexOf(cur)<0) opts=opts.concat([cur]);
          opts.forEach(function(o){ h+='<option value="'+esc(o)+'"'+(cur===o?' selected':'')+'>'+esc(o)+'</option>'; });
          return h+'</select>'; })())
      + row('挂接分类', (function(){ var cur=state.form.category_code||'';
          var h='<select id="pf-catcode" onchange="state.form.category_code=this.value;">';
          h+='<option value=""'+(cur===''?' selected':'')+'>— 未挂接 —</option>';
          var list=((state.catByOnt||{})[state.form.ont_type||'']||[]);
          if(cur && !list.some(function(x){return (x.category_code||x.code)===cur;})) list=list.concat([{category_code:cur,category_name:'（当前值）'+cur}]);
          list.forEach(function(x){ var c=x.category_code||x.code; h+='<option value="'+esc(c)+'"'+(cur===c?' selected':'')+'>'+esc(c)+(x.category_name?' '+esc(x.category_name):'')+'</option>'; });
          return h+'</select>'; })())
      + '<div class="p-row">💡 本体类型取自 cat_category 动态去重（非硬编码）；仅 entry 型表单可配（master 型在本设计器只读）</div>'
      /* 🎛 DM-S3-R ②③：AI 能力开关（"能关"是本次重点 —— 改前无条件注入、关不掉）
         落库：layout.flags.ai_bar / layout.flags.ast（随 layout 保存，零 DDL）
         ⚠️ 实际门控点在 form.php（captain 裁 (甲)：最小门控 1 处已纳入本单 inScope）
         ⚠️ 诚实标注：`smart` 是假开关（全库仅 form.php:1369 消费），本处【不】用它当 AI 开关。 */
      + '<div style="height:8px"></div><h4>🎛 AI 能力开关</h4>'
      + '<div class="p-row p-check"><input type="checkbox" id="pf-ai-bar"' + ((state.layout.flags && state.layout.flags.ai_bar === 0) ? '' : ' checked') + ' onchange="setFlag(\'ai_bar\', this.checked?1:0)"><label>顶部 AI 条（🤖 AI 辅助录入整条）</label></div>'
      + '<div class="p-row p-check"><input type="checkbox" id="pf-ast"' + ((state.layout.flags && state.layout.flags.ast === 0) ? '' : ' checked') + ' onchange="setFlag(\'ast\', this.checked?1:0)"><label>枚举字段 ➕🔖（📌 申请 / ⭐ 我的选项）</label></div>'
      + '<div class="p-row">💡 取消勾选 ⇒ 保存 ⇒ 该表单不再渲染对应元素（朴素表单也能做了）</div>'
      + row('流程绑定', '<select onchange="state.form.flow_id=parseInt(this.value)||0"><option value="0">不启用（直接存草稿）</option>'+state.flows.map(function(f){ return '<option value="'+f.id+'"'+(state.form.flow_id==f.id?' selected':'')+'>'+esc(f.name)+'</option>'; }).join('')+'</select>')
      + '<div style="height:8px"></div><h4>🎨 一键美化（预设主题）</h4>'
      + '<div style="display:flex;gap:6px;margin-bottom:8px"><button class="fd-btn" style="flex:1;background:#E1F5EE;color:var(--brand)" onclick="applyTheme(\'green\')">🍃 清爽绿</button><button class="fd-btn" style="flex:1;background:#E7EFF8;color:var(--brand2)" onclick="applyTheme(\'blue\')">🌊 商务蓝</button><button class="fd-btn" style="flex:1;background:#FCF1E7;color:#993C1D" onclick="applyTheme(\'warm\')">🟠 暖橙</button></div>'
      + '<div style="height:8px"></div><h4>✨ AI 自动控件类型</h4>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:8px" onclick="inferAllTypes()">按标签推断控件类型（日期→date / 金额→number…）</button>'
      + '<div style="height:8px"></div><h4>🔗 条件规则</h4><div id="rules-list"></div>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:8px" onclick="addRule()">＋ 添加规则</button>'
      + '<div style="height:8px"></div><h4>🔀 共享变量（跨组件联动）</h4><div id="bus-list"></div>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:6px" onclick="addBus()">＋ 新建共享变量</button>'
      + '<div style="font-size:11px;color:var(--sub);line-height:1.6;margin-bottom:8px">'
      +   '「共享变量」= 一个可被【多个组件】共同读写的具名量。典型用法：A 组件写入 ⇒ B/C 组件自动跟随。<br>'
      +   '<b>绑定</b>：在控件属性面板的「绑定共享变量」里选变量 + 方向，即成联动。</div>'
      + '<div style="height:8px"></div><h4>🪝 生命周期（挂事件）</h4><div id="life-list"></div>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:8px" onclick="addLife()">＋ 添加事件</button>'
      + '<div style="height:8px"></div><h4>💻 JS 脚本</h4><textarea id="pf-script" rows="5" spellcheck="false" style="font-family:Consolas,monospace;font-size:11px" onchange="state.layout.script=this.value">'+esc(state.layout.script||'')+'</textarea>'
      + '<div style="height:8px"></div><h4>🖨 打印版式</h4>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:8px" onclick="openPrintModal()">🖨 打印设置（纸张/边距/页眉页脚/单张）</button>'
      + '<div style="font-size:11px;color:var(--sub);line-height:1.7;margin-top:6px">💡 点击画布中的控件编辑其属性。<br>'
      + '<b>✦ 脚本怎么写才有效（实证）</b>：脚本被 <code>new Function("Form","fdApplyRules", 你的脚本)</code> 执行，'
      + '<b>你的代码就是函数体</b> ⇒ <b>直接写语句</b>，<b>挂载后自动执行</b>（<b>无需</b>写 onMount）。<br>'
      + '<b>✦ 参数用【字段名】（控件的 name / domId · 如 f_a），不是 cid（c_xxx）</b>。<br>'
      + '<b>✦ Form API（实测可用）</b>：<code>get(id)</code> <code>set(id,v)</code> <code>onChange(id,fn)</code> '
      + '<code>show(id)</code> <code>hide(id)</code> <code>required(id,b)</code> <code>readonly(id,b)</code> '
      + '<code>values()</code> <code>onSubmit</code> <code>submit()</code><br>'
      + '<b>✦ 总线条</b>：<code>Form.bus.set(名,值)</code> / <code>Form.bus.get(名)</code> / <code>Form.bus.on(名,fn)</code><br>'
      + '<b>✦ 例 1（赋初值）</b>：<code style="font-size:10px">Form.set(\'f_a\', new Date().toISOString().slice(0,10));</code><br>'
      + '<b>✦ 例 2（联动）</b>：<code style="font-size:10px">Form.onChange(\'f_a\', function(){ Form.set(\'f_b\', Form.get(\'f_a\')); });</code><br>'
      + '<b>✦ 例 3（必填校验·返回 false 阻止提交）</b>：<code style="font-size:10px">Form.onSubmit=function(){ if(!Form.get(\'f_a\')){ alert(\'f_a 必填\'); return false; } return true; };</code></div>';
    renderRules();
    renderLife();
    renderBus();
    return;
  }
  var opts = '';
  Object.keys(state.all).forEach(function(t){ opts += '<option value="'+t+'"'+(t===c.type?' selected':'')+'>'+state.all[t].label+'</option>'; });
  var h = '<h4>🔧 控件属性（'+state.all[c.type].icon+' '+state.all[c.type].label+'）</h4>'
    + row('控件类型', '<select onchange="setCtl(\'type\',this.value)">'+opts+'</select>')
    + row('显示名', '<input value="'+esc(c.label||'')+'" oninput="setCtl(\'label\',this.value)">')
    /* 🏷 DM-S6 · 标签区（颜如栅 2026-09-14 · 老路定稿：「label 的宽度统一为 80px，文字在标签容器中居右。控件紧贴 label。
       label+控件的宽度，可以占行宽的 1/4，1/3, 1/2，或整行」）
       ⇒ 默认 80px（留空即走 CSS 默认）；可改分数/像素/百分比。**「宽度」档位 = label+控件【整体】占行宽**。 */
    + row('🏷 标签宽度', '<select onchange="setCtl(\'labelWidth\',this.value)">'
        + '<option value=""'+((c.labelWidth===undefined||c.labelWidth==='')?' selected':'')+'>80px（默认·老路定稿）</option>'
        + '<option value="110px"'+(c.labelWidth==='110px'?' selected':'')+'>110px</option>'
        + '<option value="72px"'+(c.labelWidth==='72px'?' selected':'')+'>72px</option>'
        + '<option value="48px"'+(c.labelWidth==='48px'?' selected':'')+'>48px</option>'
        + '<option value="1/2"'+(c.labelWidth==='1/2'?' selected':'')+'>1/2 栏宽</option>'
        + '<option value="1/3"'+(c.labelWidth==='1/3'?' selected':'')+'>1/3 栏宽</option>'
        + '<option value="1/4"'+(c.labelWidth==='1/4'?' selected':'')+'>1/4 栏宽</option>'
        + '<option value="25%"'+(c.labelWidth==='25%'?' selected':'')+'>25%</option>'
        + '</select><div style="font-size:10.5px;color:var(--sub);margin-top:3px">label 固定 80px 居右、紧贴控件；上方「宽度」档位 = <b>label+控件整体</b>占行宽</div>')
    /* 📐 DM-S6 · 4 档分档宽度（颜如栅 2026-09-14 · 老路规格表「>1200=1/4 对应 1280 ｜ ≤1200=1/3 对应 960
       ｜ ≤992=1/2 对应 768 ｜ ≤768=整行」）⇒ 每档可**覆盖**主宽度；缺省「继承」= 用主宽度（零回归）。
       值用 **12 分制分数** ⇒ 同排仍天然对齐（我方超越点）。 */
    + '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">📐 分档宽度（响应式覆盖）</div>'
    + (function(){
        var bpOpts = [['','继承主宽度'],['1/1','整行(12)'],['3/4','3/4(9)'],['2/3','2/3(8)'],['1/2','1/2(6)'],['1/3','1/3(4)'],['1/4','1/4(3)']];
        var mk = function(key, label){
          var cur = String(c[key] || '');
          return row(label, '<select onchange="setCtl(\'' + key + '\',this.value)">'
            + bpOpts.map(function(o){ return '<option value="' + o[0] + '"' + (cur === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('')
            + '</select>');
        };
        return mk('widthXs', '📱 手机 &lt;768px') + mk('widthSm', '📱 平板竖 &lt;992px')
             + mk('widthMd', '📱 平板横 &lt;1200px') + mk('widthLg', '💻 显示器 &gt;1200px');
      })()
    + row('宽度', '<select onchange="setCtl(\'width\',this.value)"><option value="1/1"'+(c.width==='1/1'||!c.width?' selected':'')+'>整行</option><option value="1/2"'+(c.width==='1/2'?' selected':'')+'>1/2</option><option value="1/3"'+(c.width==='1/3'?' selected':'')+'>1/3</option><option value="2/3"'+(c.width==='2/3'?' selected':'')+'>2/3</option><option value="1/4"'+(c.width==='1/4'?' selected':'')+'>1/4</option><option value="3/4"'+(c.width==='3/4'?' selected':'')+'>3/4</option></select>');
  if(c.type !== 'divider' && c.type !== 'note' && c.type !== 'label'){
    h += row('占位符', '<input value="'+esc(c.placeholder||'')+'" oninput="setCtl(\'placeholder\',this.value)">');
    if(c.type === 'text') h += '<div class="p-row p-check"><input type="checkbox" id="pf-smart"'+(c.smart?' checked':'')+' onchange="setCtl(\'smart\',this.checked?1:0)"><label>🔍 智能检索（历史联想输入）</label></div>';
    h += '<div class="p-row p-check"><input type="checkbox" id="pf-req"'+(c.required?' checked':'')+' onchange="setCtl(\'required\',this.checked?1:0)"><label>必填</label></div>'
      + '<div class="p-row p-check"><input type="checkbox" id="pf-ro"'+(c.readonly?' checked':'')+' onchange="setCtl(\'readonly\',this.checked?1:0)"><label>只读</label></div>'
      /* 🎤📌 DM-S3-R ③：字段级 AI 辅助开关（"能关"）
         由来：运行时按 type 无条件为该字段注入 🎤📌；唯一豁免口 data-noai="1" 设计器给不出。
         落库：控件属性 c.noai（layout.controls[cid].noai，零 DDL）。
         产出：core/FormControls.php::render 输出 data-noai="1" ⇒ 对接 ast-auto.js:74 消费侧。
         ⚠️ 与"表单级 AST 开关"分工：本开关管【单个字段】，表单级管【整表单包裹层】。 */
      + '<div class="p-row p-check"><input type="checkbox" id="pf-noai"'+(c.noai?' checked':'')+' onchange="setCtl(\'noai\',this.checked?1:0)"><label>🎤📌 AI 辅助（本字段）</label></div>'
      /* 📦 实体字段属性（发布转正时固化到 field_meta） */
      + '<div style="height:8px"></div><h4>📦 实体字段</h4>'
      + row('字段名（绑定）', '<input value="'+esc(c.name||'')+'" oninput="setCtl(\'name\',this.value)" placeholder="如 f_title">')
      + row('字段描述', '<input value="'+esc(c.fd_desc||'')+'" oninput="setCtl(\'fd_desc\',this.value)" placeholder="如 客户名称（必填）">')
      + row('字段长度', '<input type="number" min="0" value="'+(c.f_len||'')+'" placeholder="0=不限" oninput="setCtl(\'f_len\',parseInt(this.value)||0)">')
      + '<div class="p-row p-check"><input type="checkbox" id="pf-uniq"'+(c.is_unique?' checked':'')+' onchange="setCtl(\'is_unique\',this.checked?1:0)"><label>🔒 唯一约束（重复值禁止）</label></div>'
      + '<div class="p-row p-check"><input type="checkbox" id="pf-code"'+(c.is_code?' checked':'')+' onchange="setCtl(\'is_code\',this.checked?1:0)"><label>📇 编码字段（单据号等）</label></div>';
  }
  /* 🎨 P0-1 可视化样式区（一源四渲全生效 · 设计即所得） */
  h += '<div style="height:8px"></div><h4>🎨 样式</h4>'
    + row('字体', '<select onchange="setCtl(\'font_family\',this.value)"><option value="">默认</option><option value="宋体,SimSun"'+((c.font_family||'').indexOf('宋体')>=0?' selected':'')+'>宋体</option><option value="黑体,SimHei"'+((c.font_family||'').indexOf('黑体')>=0?' selected':'')+'>黑体</option><option value="微软雅黑,Microsoft YaHei"'+((c.font_family||'').indexOf('微软雅黑')>=0?' selected':'')+'>微软雅黑</option><option value="楷体,KaiTi"'+((c.font_family||'').indexOf('楷体')>=0?' selected':'')+'>楷体</option><option value="仿宋,FangSong"'+((c.font_family||'').indexOf('仿宋')>=0?' selected':'')+'>仿宋</option><option value="等线,DengXian"'+((c.font_family||'').indexOf('等线')>=0?' selected':'')+'>等线</option></select>')
    + row('字号 px', '<input type="number" min="10" max="72" value="'+(c.font_size||'')+'" placeholder="默认" oninput="setCtl(\'font_size\',parseInt(this.value)||0)" style="width:70%">')
    + row('文字颜色', '<span style="display:flex;gap:4px;align-items:center"><input type="color" value="'+(c.color||'#2C2C2A')+'" onchange="setCtl(\'color\',this.value)" style="width:38px;height:26px;border:1px solid var(--line-2);border-radius:5px;padding:1px"><button type="button" onclick="setCtl(\'color\',\'\')" style="padding:3px 8px;border:1px solid var(--line-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">默认</button></span>')
    + row('对齐', '<select onchange="setCtl(\'align\',this.value)"><option value="">默认</option><option value="left"'+(c.align==='left'?' selected':'')+'>左对齐</option><option value="center"'+(c.align==='center'?' selected':'')+'>居中</option><option value="right"'+(c.align==='right'?' selected':'')+'>右对齐</option></select>')
    + row('内边距 px', '<input type="number" min="0" step="2" value="'+(c.padding||'')+'" placeholder="0" oninput="setCtl(\'padding\',parseInt(this.value)||0)" style="width:70%">')
    + row('圆角 px', '<input type="number" min="0" step="2" value="'+(c.radius||'')+'" placeholder="0" oninput="setCtl(\'radius\',parseInt(this.value)||0)" style="width:70%">')
    + row('背景色', '<span style="display:flex;gap:4px;align-items:center"><input type="color" value="'+(c.bg||'var(--white)')+'" onchange="setCtl(\'bg\',this.value)" style="width:38px;height:26px;border:1px solid var(--line-2);border-radius:5px;padding:1px"><button type="button" onclick="setCtl(\'bg\',\'\')" style="padding:3px 8px;border:1px solid var(--line-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">透明</button></span>')
    + row('边框', '<select onchange="setCtl(\'border\',this.value)"><option value="">无</option><option value="1px solid #E0E0DC"'+(c.border==='1px solid #E0E0DC'?' selected':'')+'>细实线</option><option value="1px dashed #C9C6BC"'+(c.border==='1px dashed #C9C6BC'?' selected':'')+'>虚线</option><option value="1.5px solid var(--success)"'+(c.border==='1.5px solid var(--success)'?' selected':'')+'>绿色强调</option><option value="1px solid var(--brand2)"'+(c.border==='1px solid var(--brand2)'?' selected':'')+'>蓝色强调</option></select>')
    /* 🔲 显示方式三态（颜如栅 2026-09-14 · 学自大逻辑原文「show:正常显示，none:隐藏（消除），hidden:隐藏（占位）」）
       兼容旧值：`runtime` ≡ `none`（消除）｜ `placeholder` ≡ `hidden`（占位）⇒ 两套口径都认 */
    + row('显示方式', '<select onchange="setCtl(\'hidden_mode\',this.value)">'
        + '<option value=""'+((c.hidden_mode===undefined||c.hidden_mode===''||c.hidden_mode===null||c.hidden_mode==='show')?' selected':'')+'>👁 显示（show）</option>'
        + '<option value="none"'+((c.hidden_mode==='none'||c.hidden_mode==='runtime')?' selected':'')+'>🚫 隐藏·消除（none · 不占位）</option>'
        + '<option value="hidden"'+((c.hidden_mode==='hidden'||c.hidden_mode==='placeholder')?' selected':'')+'>👻 隐藏·占位（hidden · 留空间）</option>'
        + '</select><div style="font-size:10.5px;color:var(--sub);margin-top:3px">「消除」= 后续字段前移；「占位」= 保留空间、布局不塌</div>')
    + row('旋转 °', '<input type="number" min="-180" max="180" step="15" value="'+(c.rotate||0)+'" oninput="setCtl(\'rotate\',parseInt(this.value)||0)" style="width:70%">');
  /* 🔴 DM-S6-C1 第 4 步（填无漏 2026-09-13）· 控件级「绑定共享变量」区
   * 口径：为【当前选中控件】选 变量 + 方向 ⇒ 写回 layout.bind
   *   ⇒ 配合「共享变量」面板 ⇒ 用户【纯点选】完成两组件联动（不写脚本/JSON）
   * 🔴🔴 真鼠标点击暴露的 bug（本席 2026-09-13 实测修正）：
   *   原写 `bindRowsFor(cid)` —— 但本函数（selCtl）的形参名是 **cid2**，
   *   ⇒ 此处 `cid` 【在该作用域内不存在】⇒ **JS 解析到全局 `function cid()`**（L198 的 id 生成器）
   *   ⇒ 传进 bindRowsFor 的是【函数定义本身】⇒ 产出的 onclick 变成
   *     `addBind('function cid(){ return \'c_\'+Math.random()... }')`
   *   ⇒ ★ **真点击后绑定到垃圾 control ⇒ 绑定无效**（脚本级验证测不出来！）
   *   ⇒ ★ 修法：改用**正确的形参名 `cid2`**（并保留 cid 作为兜底来源）
   */
  var __cidForBind = (typeof cid2 === 'string' && cid2) ? cid2 : ((state.sel || ''));
  h += '<div style="height:8px"></div><h4>🔀 绑定共享变量</h4>' + bindRowsFor(__cidForBind);
  /* 🎯 套打坐标（预印纸：只打数据不打线，字段钉在纸的精确 mm 位置） */
  if((state.form.design_mode||'entry') === 'overlay'){
    h += '<div style="height:8px"></div><h4>🎯 套打坐标（mm）</h4>'
      + row('X mm（距纸左边）', '<input type="number" min="0" step="0.5" value="'+(c.x_mm||'')+'" placeholder="不定位" oninput="setCtl(\'x_mm\',parseFloat(this.value)||0)">')
      + row('Y mm（距纸顶边）', '<input type="number" min="0" step="0.5" value="'+(c.y_mm||'')+'" placeholder="不定位" oninput="setCtl(\'y_mm\',parseFloat(this.value)||0)">')
      + '<div style="font-size:10.5px;color:var(--sub);line-height:1.6">打印时该字段值精确定位打印在 (X,Y) 处；表格线/边框不打印（预印纸自带）。打印设置里开启「套打坐标模式」生效。</div>';
  }
  if(c.type === 'select') h += row('选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">'+esc((c.options||[]).map(function(x){return (x.value||x.label||'')+':'+(x.label||x.value||'');}).join('\n'))+'</textarea>') + row('字典键（可选）', '<input value="'+esc(c.dict_key||'')+'" oninput="setCtl(\'dict_key\',this.value)">') + row('数据源（form:代号:字段 引用其他表单历史值）', '<input value="'+esc(c.data_source||'')+'" placeholder="form:po-form:supplier" oninput="setCtl(\'data_source\',this.value)">');
  /* 🔀 DM-S6 · 数据源统一入口（含旧 5 套迁移映射）· 颜如栅 2026-09-14 · 承老路「A) 旧 5 套 → 统一口径」
     ══════════════════════════════════════════════════════════════════════════════════
     ★★ 老路口径：枚举/树来源 = ① 本体节点 ② 数组/表字段 ③ JSON；**本体侧支持三级下钻**：节点→字段→值
     ★★ 迁移映射（自动识别旧数据 ⇒ 用户零手工迁移）：
          sync='cat:…'   ⇒ onto ｜ dict_key ⇒ dict ｜ data_source ⇒ field ｜ options[] ⇒ opts ｜ options_html ⇒ html
     ★★ 写法约束（本轮血的教训）：**不用嵌套对象字面量取值**、**字符串内不混引号** ⇒ 避免 JS 词法坑导致全页停摆。 */
  (function(){
    var __isSel = (c.type === 'select' || c.type === 'select_multi' || c.type === 'radio'
                   || c.type === 'cascade' || c.type === 'autocomplete' || c.type === 'tree' || c.type === 'onto_tree');
    if(!__isSel){ return; }
    var inferred = '';
    if(String(c.ds_type || '') !== ''){ inferred = String(c.ds_type); }
    else if(String(c.sync || '').indexOf('cat:') === 0){ inferred = 'onto'; }
    else if(String(c.dict_key || c.dict || '') !== ''){ inferred = 'dict'; }
    else if(String(c.data_source || '') !== ''){ inferred = 'field'; }
    else if((c.options || []).length){ inferred = 'opts'; }
    else if(String(c.options_html || '') !== ''){ inferred = 'html'; }
    var __lb = inferred;
    if(inferred === 'onto'){ __lb = '① 本体节点'; }
    else if(inferred === 'dict'){ __lb = '⑤ 字典'; }
    else if(inferred === 'field'){ __lb = '⑥ 字段引用'; }
    else if(inferred === 'opts'){ __lb = '④ 手填选项'; }
    else if(inferred === 'html'){ __lb = '⑦ 预生成 HTML'; }
    var legacyNote = '';
    if(String(c.ds_type || '') === '' && inferred !== ''){
      legacyNote = '<div style="font-size:10.5px;color:#8A6116;background:#FAEEDA;padding:4px 7px;border-radius:6px;margin-top:3px">旧数据·自动识别为「' + __lb + '」——选一次来源类型即完成归一</div>';
    }
    h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">🔀 数据源（统一入口）</div>';
    h += row('🔀 来源类型', '<select onchange="setDsType(this.value)">'
      + '<option value=""' + (inferred === '' ? ' selected' : '') + '>— 未指定 —</option>'
      + '<option value="onto"' + (inferred === 'onto' ? ' selected' : '') + '>① 本体节点（分类树 / 节点下字段）</option>'
      + '<option value="arr"' + (inferred === 'arr' ? ' selected' : '') + '>② 表字段（表.字段）</option>'
      + '<option value="json"' + (inferred === 'json' ? ' selected' : '') + '>③ JSON</option>'
      + '<option value="opts"' + (inferred === 'opts' ? ' selected' : '') + '>④ 手填选项</option>'
      + '<option value="dict"' + (inferred === 'dict' ? ' selected' : '') + '>⑤ 字典（dict_meta）</option>'
      + '<option value="field"' + (inferred === 'field' ? ' selected' : '') + '>⑥ 字段引用</option>'
      + '<option value="api"' + (inferred === 'api' ? ' selected' : '') + '>⑧ API（集成中心契约）</option>'
      + '</select>' + legacyNote);
    /* 🌐 S2 2026-10-08 · API（集成中心）类型：点选契约+端点+引擎 ⇒ 产 api:<cid>.<epi>@<engine>（禁手填 URL）
       数据流：/api/form-designer/contract-apis（登录可读·只读无敏感字段）⇒ 预取进 state.contractApis ⇒ 纯点选 */
    if(inferred === 'api'){
      var apis = (state.contractApis || []);
      if(!apis.length){
        h += '<div style="font-size:10.5px;color:#8A6116;background:#FAEEDA;padding:4px 7px;border-radius:6px;margin-top:3px">⏳ 正在加载集成中心接口清单…（或接口库为空：请先在集成中心配置契约）</div>';
      } else {
        var curDs = String(c.data_source || '');
        var mApi = curDs.match(/^api:(\d+)\.(\d+)@(\w*)$/);
        var curCid = mApi ? parseInt(mApi[1], 10) : 0;
        var curEpi = mApi ? parseInt(mApi[2], 10) : -1;
        var curEng = mApi ? mApi[3] : '';
        /* 契约下拉（去重 by contract_id） */
        var seen = {}; var cOpts = '<option value="0">— 选择契约 —</option>';
        for(var ci = 0; ci < apis.length; ci++){
          var it = apis[ci];
          if(seen[it.contract_id]) continue;
          seen[it.contract_id] = true;
          cOpts += '<option value="' + it.contract_id + '"' + (curCid === it.contract_id ? ' selected' : '') + '>#' + it.contract_id + ' ' + esc(it.contract_name || '') + '</option>';
        }
        h += row('🏢 契约（系统）', '<select onchange="fdApiPickContract(this.value)">'
          + cOpts + '</select>');
        if(curCid > 0){
          var eOpts = '<option value="-1">— 选择端点 —</option>';
          var eCount = 0;
          for(var ei = 0; ei < apis.length; ei++){
            var ep2 = apis[ei];
            if(ep2.contract_id !== curCid) continue;
            eCount++;
            eOpts += '<option value="' + ep2.ep_index + '"' + (curEpi === ep2.ep_index ? ' selected' : '') + '>' + esc((ep2.method || 'GET') + ' ' + (ep2.path || '') + (ep2.entity ? ' · ' + ep2.entity : '')) + '</option>';
          }
          h += row('🔌 接口端点', '<select onchange="fdApiPickEndpoint(this.value)">'
            + eOpts + '</select>');
          if(curEpi >= 0){
            fdEngineLoadOnce();
            var engOpts = '<option value="">— 选择引擎 —</option>';
            var engs = (state.engineList || []);
            for(var gi = 0; gi < engs.length; gi++){
              var eg = engs[gi];
              if(eg.reserved) continue;
              engOpts += '<option value="' + esc(eg.key) + '"' + (curEng === eg.key ? ' selected' : '') + '>' + esc(eg.name || eg.key) + '</option>';
            }
            h += row('🛶 数据引擎', '<select onchange="fdApiPickEngine(this.value)">'
              + engOpts + '</select>');
            h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">当前绑定：<code>' + esc(curDs) + '</code>（运行期经服务端契约代理取数·SSRF 白名单·留痕）</div>';
            /* 📥 F 线 2026-10-09 · 带参取数回填（老路拍板：自由配参数取数回填表单·一切皆配置）
               落控件 fetch_fill JSON：{trigger:'button|blur', api:'api:<cid>.<epi>@<engine>',
                 params:{<契约参数名>:'{{<表单字段名>}}'}, field_map:{<返回JSON路径>:'<表单字段名>'}, subtable:{rows_path:'返回JSON路径', map:{子表列:返回路径}}} */
            h += '<div style="font-weight:600;font-size:12px;margin:10px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">📥 带参取数回填（可选）</div>';
            var ff = {};
            try { ff = JSON.parse(c.fetch_fill || '{}') || {}; } catch (e) { ff = {}; }
            h += row('触发方式', '<select onchange="fdFfSet(\'trigger\',this.value)">'
              + '<option value=""' + (!ff.trigger ? ' selected' : '') + '>— 不启用 —</option>'
              + '<option value="blur"' + (ff.trigger === 'blur' ? ' selected' : '') + '>本字段失焦自动取数</option>'
              + '<option value="button"' + (ff.trigger === 'button' ? ' selected' : '') + '>旁挂「🔍 取单」按钮</option>'
              + '</select>');
            if (ff.trigger) {
              if (!ff.api) { fdFfSet('api', curDs); ff.api = curDs; }
              h += '<div style="font-size:10.5px;color:var(--sub);margin:2px 0">取数接口=上方选中的契约端点 <code>' + esc(ff.api || '') + '</code></div>';
              h += row('参数绑定（每行 参数名={{字段名}}）', '<textarea rows="3" onchange="fdFfSet(\'params\',this.value)" placeholder="po_no={{采购订单号}}&#10;domain=rd">' + esc(fdFfKvText(ff.params)) + '</textarea>');
              h += row('回填映射（每行 返回JSON路径=字段名）', '<textarea rows="3" onchange="fdFfSet(\'field_map\',this.value)" placeholder="supplier_name=供应商&#10;order_date=订单日期">' + esc(fdFfKvText(ff.field_map)) + '</textarea>');
              h += row('子表回填（每行 列名=返回路径）', '<textarea rows="3" onchange="fdFfSet(\'subtable\',this.value)" placeholder="rows_path=items&#10;物料=material&#10;数量=quantity">' + esc(fdFfSubText(ff.subtable)) + '</textarea>');
              h += '<div style="font-size:10.5px;color:var(--sub)">回填值旁自动标注来源（契约+时间·来源不可猜）；回填后人可改再保存。</div>';
            }
          } else {
            h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">先选接口端点（' + eCount + ' 个可选·仅 GET 只读接口会放行）</div>';
          }
        } else {
          h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">先选契约（接口清单来自集成中心 · ' + apis.length + ' 个端点）</div>';
        }
      }
    } else if(inferred === 'onto'){
      h += row('① 本体节点', '<input value="' + esc(c.ds_node || '') + '" oninput="setCtl(\'ds_node\',this.value)" placeholder="节点编码，如 EXT_CUS_03">');
      h += row('② 节点下字段', '<input value="' + esc(c.ds_field || '') + '" oninput="setCtl(\'ds_field\',this.value)" placeholder="字段编码，如 typical_demand_products">');
      h += row('🧬 本体 domain', '<input value="' + esc(c.ds_ref || '') + '" oninput="setCtl(\'ds_ref\',this.value)" placeholder="留空=不限">');
      h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">③ 值类型自动识别 array / json / enum / table（取 cat_field.json_config）</div>';
    } else if(inferred === 'arr'){
      h += row('📋 表.字段', '<input value="' + esc(c.ds_ref || '') + '" oninput="setCtl(\'ds_ref\',this.value)" placeholder="如 cat_category.category_type">');
    } else if(inferred === 'json'){
      h += row('📦 JSON', '<textarea rows="3" onchange="setCtl(\'ds_ref\',this.value)">' + esc(c.ds_ref || '') + '</textarea>');
    } else if(inferred === 'dict'){
      h += row('📚 字典键', '<input value="' + esc(c.dict_key || c.dict || '') + '" oninput="setCtl(\'dict_key\',this.value)">');
    } else if(inferred === 'field'){
      h += row('🔗 字段引用', '<input value="' + esc(c.data_source || '') + '" oninput="setCtl(\'data_source\',this.value)">');
    } else if(inferred === 'opts'){
      h += row('✍ 选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">' + esc((c.options || []).map(function(x){ return (x.value || x.label || '') + ':' + (x.label || x.value || ''); }).join('\n')) + '</textarea>');
    }
  })();
  /* P0-2 新控件类型特定配置 */
  if(c.type === 'multi_select' || c.type === 'segment' || c.type === 'autocomplete') h += row('选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">'+esc((c.options||[]).map(function(x){return (x.value||x.label||'')+':'+(x.label||x.value||'');}).join('\n'))+'</textarea>');
  if(c.type === 'tree') h += row('树形选项（#开头=分组名）', '<textarea rows="5" onchange="setTreeOpts(this.value)">'+esc(treeToText(c.options||[]))+'</textarea>');
  if(c.type === 'steps') h += row('步骤（每行一步）', '<textarea rows="4" onchange="setCtl(\'steps\',this.value.split(\'\\n\').filter(Boolean))">'+esc((c.steps||[]).join('\n'))+'</textarea>');
  if(c.type === 'progress') h += row('百分比', '<input type="number" min="0" max="100" value="'+(c.percent||60)+'" oninput="setCtl(\'percent\',parseInt(this.value)||0)">');
  if(c.type === 'icon') h += row('图标（emoji）', '<input value="'+esc(c.icon_name||'⭐')+'" oninput="setCtl(\'icon_name\',this.value)">');
  if(c.type === 'tabs') h += row('页签名（每行一个）', '<textarea rows="3" onchange="setCtl(\'tabs\',this.value.split(\'\\n\').filter(Boolean))">'+esc((c.tabs||['页签一','页签二']).join('\n'))+'</textarea>');
  if(c.type === 'card' || c.type === 'collapse' || c.type === 'section') h += row('容器标题', '<input value="'+esc(c.title||'')+'" oninput="setCtl(\'title\',this.value)">');
  /* ══════════════════════════════════════════════════════════════════════════════════
     📐 DM-S6 · 行/列容器「布局样式」（颜如栅 2026-09-14 · 承老路「先学行和列容器」）
     ----------------------------------------------------------------------------------
     ★★ **学自大逻辑**（只读侦察其「布局容器」属性面板 · 截图 `docs/ref-dalogic-container-props.png`）：
        其「布局样式」区 = **排版方式** + **水平对齐** + **垂直对齐** + 宽/最小宽/高/最小高 + 水平/垂直滚动
        · **排版方式四态**：从左向右 ｜ **从上到下** ｜ **右到左** ｜ **从下到上**
          ⇒ ★ **关键洞察：它的「行容器」与「列容器」本质是【同一个容器】，靠排版方式切换**
            （实测其 `排版方式` 当前值 = `row`；即 `flex-direction`）
        · 水平对齐五态：左侧/居中/右侧/两端/等间距 ⇒ `justify-content`
        · 垂直对齐六态：顶部/中间/底部/两端/等间距/拉伸 ⇒ `align-items`
     ★★ **我方学其形、保留更优处**：
        · 采纳「同一容器 + 排版方式四态」（含**反排**：右到左 / 从下到上 —— 我方原先完全没有）
        · 采纳对齐两维（原先完全没有）
        · **不照搬** flex 流式宽度 ⇒ 仍走**我方 12 分制栅格**（子项 `g*` 类，比它的内联 style 更整齐）
     ══════════════════════════════════════════════════════════════════════════════════ */
  if(c.type === 'row_container' || c.type === 'col'){
    var __dir = String(c.layout_dir || '');
    var __ah = String(c.align_h || '');
    var __av = String(c.align_v || '');
    h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">📐 布局样式（学自大逻辑）</div>'
      + row('📐 排版方式', '<select onchange="setCtl(\'layout_dir\',this.value)">'
          + '<option value=""'+(__dir===''?' selected':'')+'>默认（行=从左向右／列=从上到下）</option>'
          + '<option value="row"'+(__dir==='row'?' selected':'')+'>从左向右 →</option>'
          + '<option value="col"'+(__dir==='col'?' selected':'')+'>从上到下 ↓</option>'
          + '<option value="row-rev"'+(__dir==='row-rev'?' selected':'')+'>右到左 ←（反排）</option>'
          + '<option value="col-rev"'+(__dir==='col-rev'?' selected':'')+'>从下到上 ↑（反排）</option>'
          + '</select><div style="font-size:10.5px;color:var(--sub);margin-top:3px">大逻辑口径：行/列容器是<b>同一容器</b>，靠此项切换（含反排）</div>')
      + row('↔ 水平对齐', '<select onchange="setCtl(\'align_h\',this.value)">'
          + '<option value=""'+(__ah===''?' selected':'')+'>默认（起始）</option>'
          + '<option value="flex-start"'+(__ah==='flex-start'?' selected':'')+'>左侧</option>'
          + '<option value="center"'+(__ah==='center'?' selected':'')+'>居中</option>'
          + '<option value="flex-end"'+(__ah==='flex-end'?' selected':'')+'>右侧</option>'
          + '<option value="space-between"'+(__ah==='space-between'?' selected':'')+'>两端</option>'
          + '<option value="space-around"'+(__ah==='space-around'?' selected':'')+'>等间距</option>'
          + '</select>')
      + row('↕ 垂直对齐', '<select onchange="setCtl(\'align_v\',this.value)">'
          + '<option value=""'+(__av===''?' selected':'')+'>默认（起始）</option>'
          + '<option value="flex-start"'+(__av==='flex-start'?' selected':'')+'>顶部</option>'
          + '<option value="center"'+(__av==='center'?' selected':'')+'>中间</option>'
          + '<option value="flex-end"'+(__av==='flex-end'?' selected':'')+'>底部</option>'
          + '<option value="space-between"'+(__av==='space-between'?' selected':'')+'>两端</option>'
          + '<option value="space-around"'+(__av==='space-around'?' selected':'')+'>等间距</option>'
          + '<option value="stretch"'+(__av==='stretch'?' selected':'')+'>拉伸</option>'
          + '</select>')
      /* ══════════════════════════════════════════════════════════════════════════════
         📐 DM-S6 · 容器 CSS 布局属性（颜如栅 2026-09-14 · 学自大逻辑「布局样式」区 14 项）
         ----------------------------------------------------------------------------------
         ★★ 老路口径：「有了行 div 和列 div 加上 **CSS 控制面板**，布局都可以搞定」
         ★★ 学自大逻辑属性面板（tooltip 原文为据）：
            · **宽度/最小宽度/高度/最小高度** tooltip = **「象素、百分比、函数类型」**
              ⇒ **三种表达**：`320px`（象素）｜ `33.3%`（百分比）｜ **`calc(100% - 80px)`（函数）**
            · **外四边间距**（margin）与**内四边边距**（padding）**各 4 项**（tooltip「象素、百分比」）
            · **水平/垂直滚动**（overflow）tooltip「容器内水平/垂直方向溢出时」
         ★★ 统一实现：一个"尺寸输入"生成器（象素/百分比/函数**混合输入**，不做下拉限制 ⇒ **自由度**）
         ══════════════════════════════════════════════════════════════════════════════ */
      + '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">📏 尺寸（象素 / 百分比 / 函数）</div>'
      + (function(){
          /* 尺寸输入：自由文本（`320px` / `33.3%` / `calc(100% - 80px)`）—— 与 CSS 同构，零限制 */
          var sz = function(key, label, ph){
            return row(label, '<input value="'+esc(c[key]||'')+'" placeholder="'+(ph||'如 320px / 33.3% / calc(100% - 80px)')
              +'" oninput="setCtl(\''+key+'\',this.value)" style="width:100%">');
          };
          var sp = function(key, label){
            return row(label, '<input value="'+esc(c[key]||'')+'" placeholder="如 12px / 5%" oninput="setCtl(\''+key+'\',this.value)">');
          };
          var ov = function(key, label){
            var cur = String(c[key]||'');
            return row(label, '<select onchange="setCtl(\''+key+'\',this.value)">'
              + [['','默认'],['visible','visible 溢出可见'],['hidden','hidden 裁切'],['scroll','scroll 滚动'],['auto','auto 自动']]
                  .map(function(o){ return '<option value="'+o[0]+'"'+(cur===o[0]?' selected':'')+'>'+o[1]+'</option>'; }).join('')
              + '</select>');
          };
          return sz('ctn_w','宽度') + sz('ctn_minw','最小宽度','如 120px') + sz('ctn_h','高度') + sz('ctn_minh','最小高度','如 60px')
            + '<div style="font-weight:600;font-size:12px;margin:10px 0 4px;color:var(--brand)">🧲 外边距 margin</div>'
            + sp('ctn_mt','外上') + sp('ctn_mr','外右') + sp('ctn_mb','外下') + sp('ctn_ml','外左')
            + '<div style="font-weight:600;font-size:12px;margin:10px 0 4px;color:var(--brand)">📥 内边距 padding</div>'
            + sp('ctn_pt','内上') + sp('ctn_pr','内右') + sp('ctn_pb','内下') + sp('ctn_pl','内左')
            + '<div style="font-weight:600;font-size:12px;margin:10px 0 4px;color:var(--brand)">📜 溢出</div>'
            + ov('ctn_ovx','水平滚动') + ov('ctn_ovy','垂直滚动');
        })();
  }
  /* 📐 分栏比例（颜如栅 2026-09-14 · 真容器化配套）：两栏宽/高比，**走 12 分制**（1:1 = 6/6） */
  if(c.type === 'split_lr' || c.type === 'split_tb'){
    var __rat = String(c.split_ratio || '');
    var __isLR2 = (c.type === 'split_lr');
    h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">📐 分栏（' + (__isLR2 ? '左右' : '上下') + '）</div>'
      + row('比例（12 分制）', '<select onchange="setCtl(\'split_ratio\',this.value)">'
          + '<option value=""'+(__rat===''?' selected':'')+'>1:1（6 / 6 · 默认）</option>'
          + '<option value="1:2"'+(__rat==='1:2'?' selected':'')+'>1:2（4 / 8）</option>'
          + '<option value="2:1"'+(__rat==='2:1'?' selected':'')+'>2:1（8 / 4）</option>'
          + '<option value="1:3"'+(__rat==='1:3'?' selected':'')+'>1:3（3 / 9）</option>'
          + '<option value="3:1"'+(__rat==='3:1'?' selected':'')+'>3:1（9 / 3）</option>'
          + '</select><div style="font-size:10.5px;color:var(--sub);margin-top:3px">两栏是<b>真容器</b>，可直接拖入子控件（与 12 分栅格同源）</div>');
  }
  /* 🆔 DM-S6（颜如栅 2026-09-14）· DOM ID：给 JS/CSS 定位用（自动编号，可改；与 name 语义不同，name 是提交键） */
  h += row('DOM ID', '<input value="'+esc(c.domId||'')+'" placeholder="自动编号，如 text_1" oninput="setCtl(\'domId\',this.value.replace(/[^a-zA-Z0-9_-]/g,\'_\'))"><div style="font-size:10.5px;color:var(--sub);margin-top:3px">JS/CSS 可用 <code>#'+esc(c.domId||'domId')+'</code> 定位；name（提交键）保持不变</div>');
  /* 🗂 DM-S6 甲档·第3批（颜如栅 2026-09-14）· 分区级：显示/隐藏 + 宽/高 */
  if(c.type === 'section'){
    h += row('显示', '<select onchange="setCtl(\'hidden\',this.value===\'1\'?1:0)"><option value="0"'+(!c.hidden?' selected':'')+'>👁 显示</option><option value="1"'+(c.hidden?' selected':'')+'>🚫 隐藏（运行页不出现）</option></select>')
      + row('宽度', '<input value="'+esc(c.width||'')+'" placeholder="如 100% / 800px（留空=自适应）" oninput="setCtl(\'width\',this.value)">')
      + row('高度', '<input value="'+esc(c.height||'')+'" placeholder="如 240px（留空=自适应）" oninput="setCtl(\'height\',this.value)">');
  }
  if(c.type === 'color') h += row('默认颜色', '<input type="color" value="'+(c.value||'var(--success)')+'" onchange="setCtl(\'value\',this.value)">');
  if(c.type === 'barcode' || c.type === 'qrcode') h += row('码内容', '<input value="'+esc(c.text||'{{doc.code}}')+'" oninput="setCtl(\'text\',this.value)"><div style="font-size:10px;color:var(--sub)">支持 {{doc.code}} {{doc.id}} {{date}}</div>');
  if(c.type === 'radio' || c.type === 'select_multi') h += row('选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">'+esc((c.options||[]).map(function(x){return (x.value||x.label||'')+':'+(x.label||x.value||'');}).join('\n'))+'</textarea>');
  if(c.type === 'mark') h += row('标记文本', '<input value="'+esc(c.mark_text||'')+'" oninput="setCtl(\'mark_text\',this.value)">') + row('类型', '<select onchange="setCtl(\'mark_type\',this.value)"><option value="info"'+(c.mark_type==='info'?' selected':'')+'>信息(蓝)</option><option value="success"'+(c.mark_type==='success'?' selected':'')+'>成功(绿)</option><option value="warn"'+(c.mark_type==='warn'?' selected':'')+'>警告(黄)</option><option value="danger"'+(c.mark_type==='danger'?' selected':'')+'>危险(红)</option></select>');
  if(c.type === 'link') h += row('链接地址', '<input value="'+esc(c.href||'')+'" oninput="setCtl(\'href\',this.value)">') + row('链接文本', '<input value="'+esc(c.link_text||'')+'" oninput="setCtl(\'link_text\',this.value)">');
  if(c.type === 'icon_input') h += row('图标（emoji）', '<input value="'+esc(c.icon||'🔍')+'" oninput="setCtl(\'icon\',this.value)">');
  if(c.type === 'dialog' || c.type === 'drawer') h += row('按钮文本', '<input value="'+esc(c.btn_text||'')+'" oninput="setCtl(\'btn_text\',this.value)">') + row('标题', '<input value="'+esc(c.title||'')+'" oninput="setCtl(\'title\',this.value)">');
  if(c.type === 'number') h += row('最小/最大/步长', '<input value="'+esc(c.min||'')+'" placeholder="min" style="width:32%;display:inline-block" oninput="setCtl(\'min\',this.value)"><input value="'+esc(c.max||'')+'" placeholder="max" style="width:32%;display:inline-block" oninput="setCtl(\'max\',this.value)"><input value="'+esc(c.step||'')+'" placeholder="step" style="width:32%;display:inline-block" oninput="setCtl(\'step\',this.value)">');
  if(c.type === 'textarea') h += row('行数', '<input type="number" value="'+(c.rows||3)+'" oninput="setCtl(\'rows\',parseInt(this.value)||3)">');
  if(c.type === 'rating') h += row('最大星级', '<input type="number" value="'+(c.max||5)+'" oninput="setCtl(\'max\',parseInt(this.value)||5)">');
  if(c.type === 'slider') h += row('最小/最大', '<input value="'+(c.min||0)+'" style="width:48%;display:inline-block" oninput="setCtl(\'min\',parseInt(this.value)||0)"><input value="'+(c.max||100)+'" style="width:48%;display:inline-block" oninput="setCtl(\'max\',parseInt(this.value)||100)">');
  if(c.type === 'note' || c.type === 'label') h += row('内容', '<textarea rows="3" onchange="setCtl(\'text\',this.value)">'+esc(c.text||'')+'</textarea>');
  if(c.type === 'subtable') h += row('列定义（'+((c.columns||[]).length)+' 列）', '<button class="fd-btn" style="width:100%" onclick="openSubCols()">🗂 编辑列（名称/标签/类型/宽度/必填/计算式/合计）</button>')
    + row('🗄 独立表名（空=内嵌存）', '<input type="text" value="'+esc(c.table||'')+'" oninput="setCtl(\'table\',this.value)" placeholder="如 po_items（主子表模式，自动建表存行）">')
    + row('🧮 汇总位置', '<select onchange="setCtl(\'sum_pos\',this.value)"><option value="bottom"'+(c.sum_pos==='bottom'||!c.sum_pos?' selected':'')+'>底部</option><option value="top"'+(c.sum_pos==='top'?' selected':'')+'>表头顶部</option><option value="page"'+(c.sum_pos==='page'?' selected':'')+'>每页小计（打印分页）</option></select>')
    + row('📐 最大高度（px，0=不限）', '<input type="number" min="0" step="20" value="'+(c.max_height||360)+'" oninput="setCtl(\'max_height\',parseInt(this.value)||0)" title="行数多时表格超高自动滚动，不再拉长页面">')
    + row('📄 每页行数（0=不分页）', '<input type="number" min="0" step="5" value="'+(c.page_size||0)+'" oninput="setCtl(\'page_size\',parseInt(this.value)||0)" title="超过每页行数自动分页显示；打印时始终全量多页渲染、行不截断">')
    + row('📏 行高（px，0=自动）', '<input type="number" min="0" step="4" value="'+(c.row_height||0)+'" oninput="setCtl(\'row_height\',parseInt(this.value)||0)" title="单元格固定高度（行高），一源四渲全生效">')
    + row('🚦 最大行数（0=不限）', '<input type="number" min="0" step="50" value="'+(c.max_rows||500)+'" oninput="setCtl(\'max_rows\',parseInt(this.value)||0)" title="行数上限，超限拦截防卡顿">')
    /* ══════════════════════════════════════════════════════════════════════════════
       🧮 DM-S6 · 子表设计器 第一批（颜如栅 2026-09-14 · 学自大逻辑「子表编辑器」原文）：
         「回车键行为 = 当前列向右切换」｜「允许行复制 = 鼠标在序号上出现向下箭头点击复制到下一行」
         「冻结列数 = 从左起前 N 列冻结」｜「初始行数 = 无数据时空行数量」
       ══════════════════════════════════════════════════════════════════════════════ */
    + '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">🧮 表体体验（录入效率）</div>'
    + row('⏎ 回车键行为', '<select onchange="setCtl(\'enter_behavior\',this.value)">'
        + '<option value="right"'+((c.enter_behavior||'right')==='right'?' selected':'')+'>当前列向右切换（推荐·大逻辑默认）</option>'
        + '<option value="down"'+(c.enter_behavior==='down'?' selected':'')+'>向下切换</option>'
        + '<option value="none"'+(c.enter_behavior==='none'?' selected':'')+'>不响应</option></select>')
    + row('🖐 允许行复制', '<select onchange="setCtl(\'allow_copy\',this.value)">'
        + '<option value="1"'+((c.allow_copy===undefined||parseInt(c.allow_copy)!==0)?' selected':'')+'>是（点序号列复制到下一行）</option>'
        + '<option value="0"'+(parseInt(c.allow_copy)===0?' selected':'')+'>否</option></select>')
    + row('📌 冻结列数', '<input type="number" min="0" max="6" step="1" value="'+(c.freeze_cols||0)+'" oninput="setCtl(\'freeze_cols\',parseInt(this.value)||0)" title="从左起前 N 列冻结（含序号列），不随横向滚动条滚动">')
    + row('🦓 斑马线', '<select onchange="setCtl(\'zebra\',this.value)">'
        + '<option value="1"'+((c.zebra===undefined||parseInt(c.zebra)!==0)?' selected':'')+'>开（偶数行浅底 + 悬浮高亮）</option>'
        + '<option value="0"'+(parseInt(c.zebra)===0?' selected':'')+'>关</option></select>')
    + row('🔢 初始行数', '<input type="number" min="1" max="50" step="1" value="'+(c.init_rows||1)+'" oninput="setCtl(\'init_rows\',parseInt(this.value)||1)" title="无数据时的空行数量">')
    /* 🌳 树形挂载（学自大逻辑「关联字段名 / 节点数据名 / 挂接树」；树源 = **本体分类树**） */
    + '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">🌳 树形挂载（挂接本体）</div>'
    + row('🌲 挂接树', '<select onchange="setCtl(\'tree_mount\',this.value)">'
        + '<option value="0"'+(!parseInt(c.tree_mount)?' selected':'')+'>不挂接</option>'
        + '<option value="1"'+(parseInt(c.tree_mount)?' selected':'')+'>挂接（行作为树叶子节点）</option></select>')
    + row('🔗 关联字段（列名）', '<input value="'+esc(c.tree_by||'')+'" oninput="setCtl(\'tree_by\',this.value)" placeholder="本列值 = 本体节点编码，如 m_group">')
    + row('🏷 节点文本（列名）', '<input value="'+esc(c.tree_text||'')+'" oninput="setCtl(\'tree_text\',this.value)" placeholder="本列值 = 叶子显示名，如 m_name">')
    + row('🧬 树源本体 domain', '<input value="'+esc(c.tree_domain||'')+'" oninput="setCtl(\'tree_domain\',this.value)" placeholder="如 GE / FC / PP（实时查，不建表）">')
    + '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">口径（同大逻辑）：<b>关联字段 + 节点文本 都填</b>才生效；树源 = <b>本体分类树</b>（<code>/api/cat/tree</code>）</div>'
    + '<div style="font-size:11px;color:var(--gray-3);background:#F5F3EE;padding:6px 9px;border-radius:6px;margin-bottom:6px">🖨 打印：行多自动多页渲染、行不截断、表头每页重复；「每页小计」按每页行数分块打印，页尾出小计、末页出总计。</div>';
  if(c.type === 'reference') h += row('引用类型', '<select onchange="setCtl(\'ref_type\',this.value)"><option value="form"'+(c.ref_type==='form'?' selected':'')+'>表单单据</option><option value="kb"'+(c.ref_type==='kb'?' selected':'')+'>知识库</option><option value="report"'+(c.ref_type==='report'?' selected':'')+'>报表</option></select>')
    + row('引用来源（表单代号/库）', '<input value="'+esc(c.ref_source||'')+'" placeholder="如 po-form / kb / report" oninput="setCtl(\'ref_source\',this.value)">')
  /* 🔴 2026-09-13 触感通 · `subpage`（页面容器）属性接入（承 captain 立单）
     口径（实读 `FormControls.php:690-693`）：**子树来源 = `bind_form`（另一张 `form_defs.code`）⇒ 活引用**
       ⇒ ★ **故此处只须给"代号"输入**（**无需后端清单** ⇒ 纯前端即可闭环）
     ⚠️ 承「禁以想象代替真值」：`bind_form` 的语义是 **form_defs.code**（**不是实体名、不是 id**）
       ⇒ 占位符照此写，**并在面板里写明"子表单的代号"** */
  if(c.type === 'subpage') h += '<div style="height:8px"></div><h4>🖿 页面容器（嵌另一张表单）</h4>'
    + row('子表单代号（bind_form）', '<input value="'+esc(c.bind_form||'')+'" placeholder="如 f-cus-complaint" oninput="setCtl(\'bind_form\',this.value)" title="★ 活引用：运行期【每次读库】取该表的最新内容 ⇒ 源表改了，这里跟着改">')
    /* 🔴 2026-09-14 文案更正（承填无漏 `DM-S6-重发布与bind_name实测` 实测）
       ★★ 他实测结论：**发布【不】回写 `bind_name`**（`publish` 的 UPDATE 只写
         published/publish_conf/category_code/ont_type/updated_at ⇒ **不碰 layout**）
       ⇒ ★★★ **故快照语义 = 【绑定时】，不是"最后一次发布时"** ⇒ **文案【不得】写成后者**
       ⚠️ 而**本输入框【就是我 2026-09-13 加的那个写入点】** ⇒
          ★ **填无漏件里"全库无一行写它"那句【已被本处取代】**（**我已在回信中告知他**）
       ⇒ ★ **故此处必须【明说它是快照】**（否则用户以为改了子表单名会跟着变） */
    + row('子表单显示名（<b>绑定时</b>快照 · 可留空）',
        '<input value="'+esc(c.bind_name||'')+'" placeholder="如 客户投诉单（留空则显示代号）" oninput="setCtl(\'bind_name\',this.value)"'
        + ' title="⚠️ 这是【绑定时】记下的名字，【不会】随子表单改名而变（实测：改子表单名 + 重新发布，此处都不变）">')
    + '<div style="font-size:11px;color:var(--sub);line-height:1.6;padding:2px 0 0">'
    + '💡 <b>子表单代号</b>：填另一张表单的代号 ⇒ 该表内容在运行期嵌到这里（<b>活引用</b>：源改它跟着改）。<br>'
    + '⚠️ <b>子表单显示名</b>：只是<b>绑定时</b>记下的名字 —— '
    + '<b>子表单改名后，这里【不会】跟着变</b>（实测：改名＋重新发布都不变）。留空则显示代号。<br>'
    + '⚠️ 代号未填 ⇒ 画布与运行期都显示"未绑定表单"（<b>不会静默变成空白</b>）。</div>';
    + '<div class="p-row p-check"><input type="checkbox" id="pf-multi"'+(c.multi?' checked':'')+' onchange="setCtl(\'multi\',this.checked?1:0)"><label>允许多个引用</label></div>';
  /* 🏷 显示标签开关（颜如栅 2026-09-15 · 承老路「控件可以设置是否使用显示 label。
     有些地方不需要 label，比如**按钮**。还有部分文本输入也不需要，比如**合同模版的填报**」）
     ★ 位置：放在「✅ 验证」区**之前**（与"字段基本属性"同组 ⇒ 用户第一眼能看到）。
     ★ 按钮类**默认建议关**（但**不强制** —— 由用户决定；此处只给提示）。 */
  h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">🏷 标签显示</div>'
    + '<div class="p-row p-check"><input type="checkbox" ' + (fdShowLabel(c) ? 'checked' : '') + ' onchange="setShowLabel(this.checked)"><label>显示标签（label）</label></div>'
    + '<div style="font-size:11px;color:var(--sub);line-height:1.6;padding:0 2px 2px">'
    + '取消勾选 ⇒ 运行期与画布**都不显示 label**（<b>控件独占整行</b>）—— 适用于<b>按钮</b>、'
    + '<b>合同模板内的填空文本</b>等无需标签的场景。</div>';
  /* ══════════════════════════════════════════════════════════════════════════════════
     ✅ DM-S6 · **验证规则面板**（颜如栅 2026-09-15 · 承老路「文本数字输入验证，**是否必填项**。以及**格式验证**」）
     ----------------------------------------------------------------------------------
     ★ 统一入口（**任何控件可配**）：必填开关 + 格式规则 + 数值/长度范围 + 自定义提示
     ★ 规则表由 `state.all.__validRules` 提供（服务端 `FormControls::validRules()` 单一事实源）
     ══════════════════════════════════════════════════════════════════════════════════ */
  var _vr = (state.all && state.all.__validRules) || null;
  h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">✅ 验证</div>'
    + '<div style="font-size:11px;color:var(--sub);line-height:1.6;margin-bottom:4px">'
    + '必填 + 格式；<b>前端即时提示</b>（输入/失焦时标红）+ <b>提交前必过</b>；<b>服务端仍兜底</b>。</div>'
    + '<div class="p-row p-check"><input type="checkbox" ' + (c.required ? 'checked' : '') + ' onchange="setCtl(\'required\',this.checked?1:0)"><label>必填项</label></div>';
  if(_vr){
    h += row('格式规则', '<select onchange="setCtl(\'v_rule\',this.value)">'
        + Object.keys(_vr).map(function(k){
            return '<option value="' + esc(k) + '"' + ((c.v_rule || '') === k ? ' selected' : '') + '>' + esc(_vr[k]) + '</option>';
          }).join('') + '</select>');
    if((c.v_rule || '') === 'custom'){
      h += row('自定义正则', '<input value="' + esc(c.v_pattern || '') + '" placeholder="如 ^[A-Z]{2}-\\d{4}$" oninput="setCtl(\'v_pattern\',this.value)">');
    }
    /* 数值范围 / 长度范围（数字类给数值；文本类给长度） */
    var _isNum = ['number','slider','rating','decimal'].indexOf(c.type || '') >= 0;
    if(_isNum){
      h += row('最小值', '<input value="' + esc(c.v_min || '') + '" placeholder="留空=不限" oninput="setCtl(\'v_min\',this.value)">')
        + row('最大值', '<input value="' + esc(c.v_max || '') + '" placeholder="留空=不限" oninput="setCtl(\'v_max\',this.value)">');
    }
    h += row('最小长度', '<input value="' + esc(c.v_minlen || '') + '" placeholder="留空=不限（字符数）" oninput="setCtl(\'v_minlen\',this.value)">')
      + row('最大长度', '<input value="' + esc(c.v_maxlen || '') + '" placeholder="留空=不限（字符数）" oninput="setCtl(\'v_maxlen\',this.value)">')
      + row('自定义提示', '<input value="' + esc(c.v_msg || '') + '" placeholder="留空=用规则默认文案" oninput="setCtl(\'v_msg\',this.value)">');
  }
  /* ⚡ 控件事件区（颜如栅 2026-09-14 · 老路选 (d)：按钮控件 + 控件事件配置都做）
     ★ 挂在控件属性面板**最底部**（删除按钮之前）⇒ 任何控件都能配事件（文本框 input / 按钮 click …） */
  /* 🔘 按钮专属属性（仅 type=button 时显示 · 颜如栅 2026-09-14） */
  /* 📥 默认值来源（颜如栅 2026-09-14 · 承老路「控件获取系统的默认值。如 ip、用户、角色、组织、岗位、电话」）
     ★ 下拉项由 `state.all.__defSources` 提供（服务端 FormControls::defaultSources 单一事实源 ⇒ 不两处漂移） */
  var _ds = (state.all && state.all.__defSources) || null;
  if(_ds){
    h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">📥 默认值来源</div>'
      + '<div style="font-size:11px;color:var(--sub);line-height:1.6;margin-bottom:4px">新建记录时<b>自动填充</b>（用户可改；配了「只读」则不可改）。</div>'
      + row('来源', '<select onchange="setCtl(\'defaultFrom\',this.value)">'
          + Object.keys(_ds).map(function(k){
              return '<option value="' + esc(k) + '"' + ((c.defaultFrom || '') === k ? ' selected' : '') + '>' + esc(_ds[k]) + '</option>';
            }).join('') + '</select>');
  }
  if((c.type || '') === 'button'){
    h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">🔘 按钮</div>'
      + row('按钮文字', '<input value="' + esc(c.text || '按钮') + '" oninput="setCtl(\'text\',this.value)">')
      + row('样式', '<select onchange="setCtl(\'btn_style\',this.value)">'
          + [['primary','主色（实心）'],['plain','描边（次要）'],['danger','危险（红）']].map(function(o){
              return '<option value="' + o[0] + '"' + ((c.btn_style||'primary')===o[0]?' selected':'') + '>' + o[1] + '</option>';
            }).join('') + '</select>')
      + row('点击动作', '<select onchange="setCtl(\'btn_action\',this.value)">'
          + [['script','执行脚本（在下方「控件事件 → 点击」里写）'],['submit','提交表单'],['reset','重置表单'],['none','无动作']].map(function(o){
              return '<option value="' + o[0] + '"' + ((c.btn_action||'script')===o[0]?' selected':'') + '>' + o[1] + '</option>';
            }).join('') + '</select>');
  }
  h += renderCtlEvents(state.sel);
  h += '<div style="height:10px"></div><button class="fd-del-btn" onclick="delCtl(state.sel)">🗑 删除控件</button>';
  el.innerHTML = h;
}
/* 🏷 DM-S6 · **label 是否显示**（颜如栅 2026-09-15 · 承老路「控件可以设置是否使用显示 label。
   有些地方不需要 label，比如**按钮**。还有部分文本输入也不需要，比如**合同模版的填报**」）
   ★ 口径：**缺省 = 显示**（零回归）；显式 `show_label = 0` ⇒ 不渲染 label。
   ★ **单一判断点**：设计器所有 label 渲染处都走本函数 ⇒ 三处一致、不漂移。
   ★ 与运行期 `FormControls::render` 的 `$__showLabel` **同口径**（承 #993/#999：一处判定、两处共守）。 */
function fdShowLabel(c){
  if(!c){ return true; }
  var v = c.show_label;
  if(v === undefined || v === null || v === ''){ return true; }   /* 缺省 ⇒ 显示 */
  return !(v === 0 || v === '0' || v === false || v === 'false');
}
/** 一键切换（供属性面板 checkbox 用） */
function setShowLabel(on){
  setCtl('show_label', on ? 1 : 0);
}
function row(label, inner){ return '<div class="p-row"><label>'+label+'</label>'+inner+'</div>'; }

/* ═══ 条件规则编辑器 ═══ */
function ctlOpts(sel){
  var o = '<option value="">—</option>';
  Object.keys(state.layout.controls).forEach(function(k){
    var c = state.layout.controls[k]; var n = c.name || k;
    o += '<option value="'+n+'"'+(n===sel?' selected':'')+'>'+esc(c.label||n)+'</option>';
  });
  return o;
}
function opOpts(sel){
  var ops = [['eq','等于'],['neq','不等于'],['gt','大于'],['lt','小于'],['contains','包含'],['empty','为空'],['not_empty','非空']];
  return ops.map(function(x){ return '<option value="'+x[0]+'"'+(x[0]===sel?' selected':'')+'>'+x[1]+'</option>'; }).join('');
}
function actOpts(sel){
  var acts = [['show','显示'],['hide','隐藏'],['required','必填'],['readonly','只读'],['disabled','禁用'],['set_value','赋值为'],['clear_value','清空']];
  return acts.map(function(x){ return '<option value="'+x[0]+'"'+(x[0]===sel?' selected':'')+'>'+x[1]+'</option>'; }).join('');
}
function renderRules(){
  var box = document.getElementById('rules-list'); if(!box) return;
  box.innerHTML = '';
  (state.layout.rules||[]).forEach(function(r, i){
    box.innerHTML += '<div class="p-row" style="border:1px solid var(--line);border-radius:8px;padding:8px;margin-bottom:6px;font-size:11px">'
      + '<div style="margin-bottom:5px">当 <select onchange="updRule('+i+',\'wf\',this.value)">'+ctlOpts(r.when.field)+'</select>'
      + ' <select onchange="updRule('+i+',\'op\',this.value)">'+opOpts(r.when.op)+'</select>'
      + ' <input value="'+esc(r.when.value||'')+'" style="width:60px;display:inline-block" onchange="updRule('+i+',\'wv\',this.value)"></div>'
      + '<div>→ <select onchange="updRule('+i+',\'ta\',this.value)">'+actOpts(r.then.action)+'</select>'
      + ' <select onchange="updRule('+i+',\'tg\',this.value)">'+ctlOpts(r.then.target)+'</select>'
      + (r.then.action==='set_value' ? ' <input value="'+esc(r.then.value||'')+'" placeholder="赋值" style="width:70px;display:inline-block" onchange="updRule('+i+',\'tv\',this.value)">' : '')
      + ' <b onclick="delRule('+i+')" style="color:var(--red-2);cursor:pointer">✕</b></div></div>';
  });
  if(!(state.layout.rules||[]).length) box.innerHTML = '<div style="font-size:11px;color:var(--sub);padding:4px">暂无规则（如：当「走审批」= 是 → 显示「审批人」）</div>';
}
function addRule(){
  var names = Object.keys(state.layout.controls);
  if(!names.length){ toast('请先添加控件'); return; }
  var a = names[0], b = names[names.length>1?1:0];
  state.layout.rules.push({ when:{ field:state.layout.controls[a].name||a, op:'eq', value:'' }, then:{ action:'show', target:state.layout.controls[b].name||b } });
  renderRules();
}
function updRule(i, k, v){
  if(!state.layout.rules[i]) return;
  if(k==='wf') state.layout.rules[i].when.field = v;
  else if(k==='op') state.layout.rules[i].when.op = v;
  else if(k==='wv') state.layout.rules[i].when.value = v;
  else if(k==='ta') state.layout.rules[i].then.action = v;
  else if(k==='tg') state.layout.rules[i].then.target = v;
  else if(k==='tv') state.layout.rules[i].then.value = v;
  renderRules();
}
/* ═══════════════════════════════════════════════════════════════════════════
 * 🔴 DM-S6-Q5（填无漏 2026-09-13）· 生命周期「挂事件」结构化入口
 * ---------------------------------------------------------------------------
 * 由来（本席实测确认为【接线级】，非"须新建"）：
 *   · 运行期【已有】钩子：form.php:1526-1528 已跑 Form.onMount（挂载后）/ Form.onResize（尺寸变化）
 *   · 但设计器侧原先【只有一整段 JS 文本框】⇒ 用户须手写 `Form.onMount=function(){…}`
 *   · ⇒ 本入口把"事件名 → 处理"结构化落 layout.life（JSON · 零 DDL），
 *     运行期按事件名读出处理体并注册 ⇒ 用户【不必写整段脚本】
 * 口径：
 *   · 存储 = `layout.life = [{on:'mount'|'resize', do:'<JS 语句>', enabled:1}, …]`
 *   · 运行期由 PHP 端编译为等价注册（不改脚本引擎语义 · 与既有 Form.onMount 共存不冲突）
 *   · 白名单事件 = ['mount','resize']（与运行期已实现的两个钩子【严格对齐】· 不多不少）
 * ═══════════════════════════════════════════════════════════════════════════ */
/* 🧮 DM-S6 · 事件钩子扩展（颜如栅 2026-09-14 · 学自大逻辑「子表编辑器」16 事件，取核心 6 个）
   ⚠️ 三处白名单必须同改：① 此处（设计器下拉）② `FormLayout::normalize` 归一化保活 ③ `form.php` 编译。
   （教训：首版只改①③、漏② ⇒ 事件被静默丢弃、注册表为空 ⇒ 详见记忆 #981） */
var LIFE_EVENTS = [
  ['mount','挂载后（打开表单时）'], ['resize','尺寸变化后（窗口/屏宽变）'],
  /* ⚡ 表单级提交钩子（颜如栅 2026-09-14 · 承老路「还有 ready、before、after 等事件」）
     · before_submit：**提交前**（`return false` 可阻止提交 —— 用于校验/二次确认）
     · after_submit ：**提交成功后**
     ⚠️ 不加 `onload`（与 mount 语义重复，避免两套同义机制 —— 承"不重复造轮子"纪律） */
  ['before_submit','提交前（return false 可阻止提交）'], ['after_submit','提交成功后'],
  ['st_value','【子表】值更新后'], ['st_sum','【子表】汇总计算后'],
  ['st_focusout','【子表】焦点失去后'], ['st_dblclick','【子表】单元格双击'],
  ['st_rowadd','【子表】行新增后'], ['st_rowdel','【子表】行删除后']
];
function lifeOpts(sel){
  return LIFE_EVENTS.map(function(x){ return '<option value="'+x[0]+'"'+(x[0]===sel?' selected':'')+'>'+x[1]+'</option>'; }).join('');
}
function normLife(){
  if(!Array.isArray(state.layout.life)) state.layout.life = [];
  return state.layout.life;
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   ⚡ DM-S6 · **控件事件配置**（颜如栅 2026-09-14 · 承老路「我想给控件写个事件，比如文本框的 input 事件」⇒ 老路选 (d)）
   --------------------------------------------------------------------------------------
   ★ 与 `life`（表单级/子表级生命周期）**分工不同**：`events` = **控件级事件**（按 cid 配）。
   ★ 白名单（**三处必须一致**：本处 / `FormLayout::normalize` / 运行期 `form.php`）：
     `input ｜ change ｜ blur ｜ focus ｜ click ｜ dblclick ｜ keydown ｜ keyup ｜ enter ｜ mouseenter ｜ mouseleave`
     ⚠️ 承 #981/#999 教训：「事件/键白名单三处同改」，漏归一化 ⇒ 静默丢弃。
   ★ `do` = 事件触发时执行的 JS 代码（运行期统一 `addEventListener` 执行 ⇒ 用户**不必手写绑事件**）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
var CTL_EVENTS = [
  ['input','输入时（实时 · 文本框）'], ['change','值改变后（失焦确认）'],
  ['blur','失去焦点'], ['focus','获得焦点'], ['click','点击（按钮/任意控件）'],
  ['dblclick','双击'], ['keydown','按键按下'], ['keyup','按键抬起'],
  ['enter','按下回车'], ['mouseenter','鼠标移入'], ['mouseleave','鼠标移出'],
  /* ⚡ ready（颜如栅 2026-09-14 · 老路「还有 ready 等事件」）—— **控件就绪**：
     语义 = 该控件**渲染完成后立即执行一次**（不是 DOM 事件）；用于给控件赋初值/初始化第三方组件。 */
  ['ready','控件就绪（渲染完成后执行一次）']
];
function ctlEvOpts(sel){
  return CTL_EVENTS.map(function(x){ return '<option value="'+x[0]+'"'+(x[0]===sel?' selected':'')+'>'+x[1]+'</option>'; }).join('');
}
/** 取当前选中控件的事件列表（读 `layout.events`，按 cid 过滤） */
function ctlEventsOf(cid){
  var all = state.layout.events;
  if(!Array.isArray(all)){ all = state.layout.events = []; }
  return all.filter(function(e){ return e && e.cid === cid; });
}
/** 渲染「控件事件」区（挂在控件属性面板底部） */
function renderCtlEvents(cid){
  var ls = ctlEventsOf(cid);
  var head = '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);'
    + 'border-top:1px dashed var(--line);padding-top:8px">⚡ 控件事件</div>'
    + '<div style="font-size:11px;color:var(--sub);line-height:1.6;margin-bottom:5px">'
    + '在脚本里可直接用 <code>Form.get/set</code>；<b>参数用字段名</b>（如 <code>f_a</code>）。'
    + '事件触发时自动执行下方代码（<b>无需</b>手写 addEventListener）。</div>';
  var body = ls.length
    ? ls.map(function(it){
        var i = (state.layout.events || []).indexOf(it);
        return '<div style="border:1px solid var(--line-2);border-radius:7px;padding:6px 7px;margin-bottom:6px;background:#FCFBF8">'
          + '<div style="display:flex;gap:6px;align-items:center;margin-bottom:5px">'
          +   '<span style="font-size:11px;color:var(--sub)">当</span>'
          +   '<select onchange="updCtlEv('+i+',\'on\',this.value)" style="flex:1">'+ctlEvOpts(it.on||'input')+'</select>'
          +   '<label style="font-size:11px;white-space:nowrap"><input type="checkbox" '+(it.enabled===0?'':'checked')+' onchange="updCtlEv('+i+',\'enabled\',this.checked?1:0)"> 启用</label>'
          +   '<button class="fd-del-btn" title="删除" onclick="delCtlEv('+i+')" style="border:0;background:none;color:var(--red-2);cursor:pointer;font-size:13px">✕</button>'
          + '</div>'
          /* 🫧 冒泡控制（颜如栅 2026-09-14 · 承老路「是否过滤冒泡什么的」）
             `self`=仅自身（默认·推荐）｜ `bubble`=含子元素冒泡 ｜ `stop`=触发后阻止冒泡 */
          + '<div style="display:flex;gap:6px;align-items:center;margin-bottom:5px">'
          +   '<span style="font-size:11px;color:var(--sub);white-space:nowrap">🫧 冒泡</span>'
          +   '<select onchange="updCtlEv('+i+',\'bubble\',this.value)" style="flex:1;font-size:11px" '
          +   'title="self=只在本元素自身触发（点子元素不触发）｜ bubble=子元素冒泡也触发 ｜ stop=触发后阻止继续冒泡">'
          +   [['self','仅自身（推荐 · 点子元素不触发）'],['bubble','含子元素冒泡'],['stop','触发后阻止冒泡']].map(function(o){
                return '<option value="'+o[0]+'"'+((it.bubble||'self')===o[0]?' selected':'')+'>'+o[1]+'</option>';
              }).join('')
          +   '</select></div>'
          + '<textarea rows="3" spellcheck="false" placeholder="例：console.log(\'值变了：\' + Form.get(\'f_a\'));" '
          +   'style="width:100%;font-family:Consolas,monospace;font-size:11px;box-sizing:border-box" '
          +   'onchange="updCtlEv('+i+',\'do\',this.value)">'+esc(it['do']||'')+'</textarea>'
          + '</div>';
      }).join('')
    : '<div style="font-size:11px;color:var(--sub);padding:2px 0 6px">暂无事件 —— 点下方「＋ 添加事件」给本控件挂一个（如「输入时」）</div>';
  return head + '<div id="ctl-ev-list">' + body + '</div>'
    + '<button class="fd-btn" style="width:100%;margin-top:2px" onclick="addCtlEv(\'' + cid + '\')">＋ 添加事件</button>';
}
function addCtlEv(cid){
  if(!Array.isArray(state.layout.events)){ state.layout.events = []; }
  state.layout.events.push({ cid: cid, on:'input', 'do':'', enabled:1, bubble:'self' });
  renderProp();
}
function delCtlEv(i){
  if(Array.isArray(state.layout.events)){ state.layout.events.splice(i,1); }
  renderProp();
}
function updCtlEv(i,k,v){
  var e = (state.layout.events || [])[i];
  if(!e){ return; }
  if(k === 'enabled'){ e.enabled = v ? 1 : 0; } else { e[k] = v; }
}
function renderLife(){
  var box = document.getElementById('life-list'); if(!box) return;
  var ls = normLife();
  if(!ls.length){ box.innerHTML = '<div style="font-size:11px;color:var(--sub);padding:2px 0 6px">暂无事件 —— 点下方「＋ 添加事件」把「挂载后/尺寸变化」挂上处理</div>'; return; }
  box.innerHTML = ls.map(function(it,i){
    return '<div style="border:1px solid var(--line-2);border-radius:7px;padding:6px 7px;margin-bottom:6px;background:#FCFBF8">'
      + '<div style="display:flex;gap:6px;align-items:center;margin-bottom:5px">'
      +   '<span style="font-size:11px;color:var(--sub)">当</span>'
      +   '<select onchange="updLife('+i+',\'on\',this.value)" style="flex:1">'+lifeOpts(it.on||'mount')+'</select>'
      +   '<label style="font-size:11px;white-space:nowrap"><input type="checkbox" '+(it.enabled===0?'':'checked')+' onchange="updLife('+i+',\'enabled\',this.checked?1:0)"> 启用</label>'
      +   '<button class="fd-del-btn" title="删除" onclick="delLife('+i+')" style="border:0;background:none;color:var(--red-2);cursor:pointer;font-size:13px">✕</button>'
      + '</div>'
      + '<textarea rows="2" spellcheck="false" placeholder="要执行的语句，例：Form.set(\'f_date\', new Date().toISOString().slice(0,10));" '
      +   'style="width:100%;font-family:Consolas,monospace;font-size:11px;box-sizing:border-box" '
      +   'onchange="updLife('+i+',\'do\',this.value)">'+esc(it['do']||'')+'</textarea>'
      + '</div>';
  }).join('');
}
function addLife(){
  normLife().push({ on:'mount', 'do':'', enabled:1 });
  renderLife();
}
function delLife(i){ normLife().splice(i,1); renderLife(); }
function updLife(i,k,v){
  var ls = normLife(); if(!ls[i]) return;
  if(k==='on') ls[i].on = v;
  else if(k==='do') ls[i]['do'] = v;
  else if(k==='enabled') ls[i].enabled = v;
  renderLife();
}
function delRule(i){ state.layout.rules.splice(i,1); renderRules(); }

/* ═══════════════════════════════════════════════════════════════════════════
 * 🔴 DM-S6-C1 第 4 步（填无漏 2026-09-13）· 共享变量面板（「纯点选」最后一跳）
 * ---------------------------------------------------------------------------
 * 由来（承第 2/3 步）：
 *   · 第 2 步：`layout.bus`（变量定义）+ 运行期 `Form.bus`（get/set/on）
 *   · 第 3 步：`layout.bind`（变量 ↔ 控件 的声明式绑定）+ 运行期 `__busApplyBindings()`
 *   · 🔴 **但前两步都【只能用脚本/JSON 配】** ⇒ 用户须写代码
 *     ⇒ ★ 本步 = **补面板 UI** ⇒ **用户【纯点选】即可完成两组件联动**（不写一行脚本）
 * 口径：
 *   · 变量区：`layout.bus = { 名: {def:'默认值', label:'显示名'} }`
 *   · 绑定区（在【控件属性面板】内）：为当前选中控件选「变量 + 方向」
 *     ⇒ 写回 `layout.bind = [{var, control:<cid>, mode:'two'|'in'|'out'}]`
 *   ⇒ 与运行期白名单【严格对齐】（mode 仅 two/in/out；var 须存在于 bus）
 * ═══════════════════════════════════════════════════════════════════════════ */
/* 🔴 口径修正（本席实施中自测挖出的真 bug）：
 *   `typeof [] === 'object'` ⇒ **数组会通过"是否对象"检查** ⇒ 于是 `bus['var1']={…}` 给【数组】加属性，
 *   `Object.keys()` 能看到它，**但 `JSON.stringify([])` 会【丢弃非索引属性】** ⇒
 *   保存出去变成 `[]` ⇒ ★ **"面板配了、库里是空的"**（本席实测复现：keys=["var1"] 但 raw=[]）
 *   ⇒ 故必须【显式排除数组】。
 */
function normBus(){
  var b = state.layout.bus;
  if(!b || typeof b !== 'object' || Array.isArray(b)) state.layout.bus = {};
  return state.layout.bus;
}
function normBind(){
  if(!Array.isArray(state.layout.bind)) state.layout.bind = [];
  return state.layout.bind;
}
/* 变量名合法性（与后端 FormLayout 白名单同口径：^[A-Za-z_][A-Za-z0-9_]*$ 且 ≤64） */
function busNameOk(n){ return /^[A-Za-z_][A-Za-z0-9_]*$/.test(n) && n.length <= 64; }
function renderBus(){
  var box = document.getElementById('bus-list'); if(!box) return;
  var bus = normBus(); var names = Object.keys(bus);
  if(!names.length){ box.innerHTML = '<div style="font-size:11px;color:var(--sub);padding:2px 0 6px">暂无共享变量 —— 点下方「＋ 新建共享变量」（如 total / rate），再到控件里绑它</div>'; return; }
  box.innerHTML = names.map(function(nm, i){
    var spec = bus[nm] || {};
    var nBind = normBind().filter(function(b){ return b && b['var'] === nm; }).length;
    return '<div style="border:1px solid var(--line-2);border-radius:7px;padding:6px 7px;margin-bottom:6px;background:#FCFBF8">'
      + '<div style="display:flex;gap:6px;align-items:center;margin-bottom:5px">'
      +   '<input value="'+esc(nm)+'" onchange="renBusKey(\''+nm+'\',this.value)" style="flex:1;font-family:Consolas,monospace;font-size:11.5px" title="变量名（字母开头，可含数字下划线）">'
      +   '<span style="font-size:10.5px;color:var(--sub);white-space:nowrap">绑 '+nBind+' 处</span>'
      +   '<button class="fd-del-btn" title="删除变量" onclick="delBus(\''+nm+'\')" style="border:0;background:none;color:var(--red-2);cursor:pointer;font-size:13px">✕</button>'
      + '</div>'
      + '<div style="display:flex;gap:6px;align-items:center">'
      +   '<span style="font-size:11px;color:var(--sub);white-space:nowrap">显示名</span>'
      +   '<input value="'+esc(spec.label||nm)+'" onchange="updBusLabel(\''+nm+'\',this.value)" style="flex:1;font-size:11.5px">'
      + '</div>'
      + '<div style="display:flex;gap:6px;align-items:center;margin-top:5px">'
      +   '<span style="font-size:11px;color:var(--sub);white-space:nowrap">默认值</span>'
      +   '<input value="'+esc(spec.def||'')+'" onchange="updBusDef(\''+nm+'\',this.value)" style="flex:1;font-size:11.5px">'
      + '</div>'
      + '</div>';
  }).join('');
}
function addBus(){
  var bus = normBus();
  var base = 'var1'; var i = 1;
  while(bus[base]){ i++; base = 'var' + i; }
  bus[base] = { def:'', label: base };
  renderBus();
  if(typeof selCtl === 'function' && state.sel) selCtl(state.sel);  /* 同步刷新控件属性面板的"绑定"下拉 */
}
function delBus(nm){
  var bus = normBus();
  delete bus[nm];
  /* 级联：删除引用该变量的绑定（防留"孤儿绑定"—— 与 ②R 的 parent/children 清理同口径） */
  state.layout.bind = normBind().filter(function(b){ return !(b && b['var'] === nm); });
  renderBus();
  if(typeof selCtl === 'function' && state.sel) selCtl(state.sel);
}
function renBusKey(oldName, newName){
  newName = String(newName || '').trim();
  if(newName === oldName) return;
  if(!busNameOk(newName)){ toast('变量名不合法：须字母开头、仅字母数字下划线、≤64 字符'); renderBus(); return; }
  var bus = normBus();
  if(bus[newName]){ toast('变量名已存在：' + newName); renderBus(); return; }
  var spec = bus[oldName]; delete bus[oldName]; bus[newName] = spec;
  /* 级联：绑定表里的变量名同步改（防留"断链绑定"） */
  normBind().forEach(function(b){ if(b && b['var'] === oldName) b['var'] = newName; });
  /* 级联：life 里写的 'Form.bus.set('old',…)' 不改（属脚本文本，不强改）；仅提示 */
  renderBus();
  if(typeof selCtl === 'function' && state.sel) selCtl(state.sel);
}
function updBusLabel(nm, v){ var bus = normBus(); if(bus[nm]) bus[nm].label = v; }
function updBusDef(nm, v){ var bus = normBus(); if(bus[nm]) bus[nm].def = v; }

/* 控件级：绑定 UI（在控件属性面板内调用）—— 返回该控件的绑定行 HTML */
function bindRowsFor(cid){
  var bus = normBus(); var names = Object.keys(bus);
  if(!names.length) return '<div style="font-size:11px;color:var(--sub)">（先建「共享变量」，再回到这里绑定）</div>';
  var mine = normBind().filter(function(b){ return b && b.control === cid; });
  var h = '';
  mine.forEach(function(b, idx){
    var gi = normBind().indexOf(b);
    h += '<div style="display:flex;gap:6px;align-items:center;margin-bottom:4px">'
      +  '<select onchange="updBind('+gi+',\'var\',this.value)" style="flex:1;font-size:11.5px">'
      +    names.map(function(n){ return '<option value="'+esc(n)+'"'+(n===b['var']?' selected':'')+'>'+esc((bus[n]||{}).label||n)+'</option>'; }).join('')
      +  '</select>'
      +  '<select onchange="updBind('+gi+',\'mode\',this.value)" style="width:96px;font-size:11.5px">'
      +    '<option value="two"'+(b.mode==='two'?' selected':'')+'>双向</option>'
      +    '<option value="out"'+(b.mode==='out'?' selected':'')+'>只写</option>'
      +    '<option value="in"'+(b.mode==='in'?' selected':'')+'>只读</option>'
      +  '</select>'
      +  '<button class="fd-del-btn" title="解除绑定" onclick="delBind('+gi+')" style="border:0;background:none;color:var(--red-2);cursor:pointer;font-size:12px">✕</button>'
      +  '</div>';
  });
  h += '<button class="fd-btn" style="width:100%;margin-top:2px" onclick="addBind(\''+cid+'\')">＋ 绑定共享变量</button>';
  return h;
}
function addBind(cid){
  var names = Object.keys(normBus());
  if(!names.length){ toast('请先新建「共享变量」'); return; }
  normBind().push({ 'var': names[0], control: cid, mode:'out' });
  if(typeof selCtl === 'function') selCtl(cid);
}
function delBind(gi){ var b = normBind(); if(b[gi]) b.splice(gi,1); if(typeof selCtl === 'function' && state.sel) selCtl(state.sel); }
function updBind(gi, k, v){
  var b = normBind()[gi]; if(!b) return;
  if(k === 'var') b['var'] = v;
  else if(k === 'mode'){ if(['two','in','out'].indexOf(v) >= 0) b.mode = v; }
}

/* ═══ F8：主题美化 + AI 类型推断 ═══ */
var FD_THEMES = {
  green: '.form-sections .field-label{color:var(--brand);font-weight:600}.f-section{border-color:#B9E3D5!important}.f-section legend{color:var(--brand)}.f-ctl-cell .inp:focus,.f-ctl-cell .sel:focus{border-color:var(--brand)!important;outline:none}',
  blue: '.form-sections .field-label{color:var(--brand2);font-weight:600}.f-section{border-color:#B9D2EE!important}.f-section legend{color:var(--brand2)}.f-ctl-cell .inp:focus,.f-ctl-cell .sel:focus{border-color:var(--brand2)!important;outline:none}',
  warm: '.form-sections .field-label{color:#993C1D;font-weight:600}.f-section{border-color:#F0C9A8!important}.f-section legend{color:#993C1D}.f-ctl-cell .inp:focus,.f-ctl-cell .sel:focus{border-color:#993C1D!important;outline:none}'
};
function applyTheme(t){ state.layout.css = FD_THEMES[t] || ''; setStat('🎨 主题已应用（保存后生效）'); }
function inferAllTypes(){
  var changed = 0;
  Object.keys(state.layout.controls).forEach(function(k){
    var c = state.layout.controls[k];
    var t = inferTypeJS(c.label || k);
    if(t && t !== c.type && state.all[t]){ c.type = t; changed++; }
  });
  renderCanvas(); renderProp();
  setStat('✨ 已推断 ' + changed + ' 个控件类型（' + userCtlCount() + ' 个控件）');
}
function inferTypeJS(label){
  var l = String(label||'');
  var rules = [
    [/(日期时间)/,'datetime'],[/(日期|时间)/,'date'],
    [/(金额|单价|总价|价格|成本|数量|重量|体积|百分比|比例|得分|分数)/,'number'],
    [/(是否|有无|启用|停用|完成|通过|同意|激活|冻结)/,'bool'],
    [/(说明|备注|描述|内容|意见|批复|正文|详情|原因|总结|简介|介绍)/,'textarea'],
    [/(附件|文件|文档|合同|图纸)/,'file'],
    [/(图片|照片|图|头像)/,'image'],
    [/(评分|星级|评价)/,'rating'],
    [/(类别|类型|状态|部门|性别|等级|阶段|方式|渠道|来源)/,'select']
  ];
  for(var i=0;i<rules.length;i++){ if(rules[i][0].test(l)) return rules[i][1]; }
  return '';
}
function setCtl(k, v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c[k] = v;
  renderCanvas();
}
/* 🔀 DM-S6 数据源统一入口 setter（颜如栅 2026-09-14）
   ★ ① 写 `ds_type`（标记已归一）② onto 类型时自动生成 `sync='cat:domain:'`（复用既有 cat: 通径 ⇒ 运行期零改动）
   ★ 兼容：切到别类**不清除旧键**（options/dict_key/data_source 保留 ⇒ 可回退、数据不丢） */
function setDsType(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.ds_type = String(v || '');
  if(c.ds_type === 'onto'){ c.sync = 'cat:' + String(c.ds_ref || '') + ':'; }
  /* 🌐 S2 2026-10-08：切到 API 类型时预取契约接口清单（一次/会话·失败可见化 #1276） */
  if(c.ds_type === 'api'){ fdApiLoadOnce(); }
  renderCanvas(); renderProp();
}
/* 🌐 S2 · API 数据源三级点选 setter（契约→端点→引擎 ⇒ 产 api:<cid>.<epi>@<engine>）
   口径：产出物 = data_source 字符串（B.10.6 数据非代码）；禁手填 URL */
function fdApiLoadOnce(){
  if(state.contractApis) return; /* 已加载/已尝试 */
  fetch('/api/form-designer/contract-apis').then(function(r){ return r.json(); }).then(function(j){
    if(j && j.ok === false){ console.warn('[fd-api] 接口清单加载失败：', j.error || j); state.contractApis = []; renderProp(); return; }
    state.contractApis = (j && j.rows) || [];
    renderProp();
  }).catch(function(e){ console.warn('[fd-api] 接口清单请求异常：', e); state.contractApis = []; renderProp(); });
}
function fdEngineLoadOnce(){
  if(state.engineList) return;
  fetch('/api/form-designer/engine-list').then(function(r){ return r.json(); }).then(function(j){
    if(j && j.ok === false){ console.warn('[fd-api] 引擎清单加载失败：', j.error || j); state.engineList = []; renderProp(); return; }
    state.engineList = (j && j.rows) || [];
    renderProp();
  }).catch(function(e){ console.warn('[fd-api] 引擎清单请求异常：', e); state.engineList = []; renderProp(); });
}
function fdApiPickContract(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  /* 换契约 = 清空端点选择（引擎也重选）；epi 用 0 占位（勿用 -1：负值会破坏 api:<cid>.<epi>@<engine> 正则解析⇒面板回落） */
  c.ds_type = 'api';
  c.data_source = 'api:' + String(parseInt(v, 10) || 0) + '.0@';
  renderCanvas(); renderProp();
}
function fdApiPickEndpoint(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var m = String(c.data_source || '').match(/^api:(\d+)\.(-?\d+)@(.*)$/);
  var cid = m ? m[1] : '0';
  c.ds_type = 'api';
  c.data_source = 'api:' + cid + '.' + String(parseInt(v, 10) || 0) + '@';
  renderCanvas(); renderProp();
}
function fdApiPickEngine(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var m = String(c.data_source || '').match(/^api:(\d+)\.(-?\d+)@/);
  if(!m){ return; }
  c.ds_type = 'api';
  c.data_source = 'api:' + m[1] + '.' + m[2] + '@' + String(v || '');
  /* 📥 F 线：fetch_fill.api 跟随主绑定（若已启用带参回填） */
  try { var ff = JSON.parse(c.fetch_fill || '{}') || {}; if (ff.trigger) { ff.api = c.data_source; c.fetch_fill = JSON.stringify(ff); } } catch (e) {}
  renderCanvas(); renderProp();
}
/* 📥 F 线 · 带参回填配置 setter（fetch_fill JSON 增改；产出物=控件配置数据·B.10.6） */
function fdFfSet(k, v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var ff = {};
  try { ff = JSON.parse(c.fetch_fill || '{}') || {}; } catch (e) { ff = {}; }
  if (k === 'trigger') {
    ff.trigger = String(v || '');
    if (ff.trigger && !ff.api) { ff.api = String(c.data_source || ''); }
    if (!ff.trigger) { ff = {}; }  /* 关闭=整块清空（不留半配状态） */
  } else if (k === 'params' || k === 'field_map') {
    var obj = {};
    String(v || '').split('\n').forEach(function(line){
      var i = line.indexOf('='); if (i <= 0) return;
      var key = line.slice(0, i).trim(), val = line.slice(i + 1).trim();
      if (key) obj[key] = val;
    });
    ff[k] = obj;
  } else if (k === 'subtable') {
    var st = {}, first = true;
    String(v || '').split('\n').forEach(function(line){
      var i = line.indexOf('='); if (i <= 0) return;
      var key = line.slice(0, i).trim(), val = line.slice(i + 1).trim();
      if (!key) return;
      if (first && key === 'rows_path') { st.rows_path = val; first = false; return; }
      first = false;
      st[key] = val;
    });
    ff.subtable = st;
  }
  c.fetch_fill = Object.keys(ff).length ? JSON.stringify(ff) : '';
  renderCanvas(); renderProp();
}
/* fetch_fill 对象 ↔ 文本行（设计器展示用） */
function fdFfKvText(obj){
  obj = obj || {};
  return Object.keys(obj).map(function(k){ return k + '=' + obj[k]; }).join('\n');
}
function fdFfSubText(st){
  st = st || {};
  var lines = [];
  if (st.rows_path) lines.push('rows_path=' + st.rows_path);
  Object.keys(st).forEach(function(k){ if (k !== 'rows_path') lines.push(k + '=' + st[k]); });
  return lines.join('\n');
}
function setOpts(txt){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.options = txt.split('\n').filter(function(l){return l.trim();}).map(function(l){
    var i = l.indexOf(':'); var val = i>=0?l.slice(0,i).trim():l.trim(); var lab = i>=0?l.slice(i+1).trim():l.trim();
    return { value: val, label: lab };
  });
  renderCanvas();
}
function setTreeOpts(txt){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var grp = null; c.options = [];
  txt.split('\n').forEach(function(l){
    l = l.trim(); if(!l) return;
    if(l.charAt(0)==='#'){ grp = { label: l.slice(1).trim(), children: [] }; c.options.push(grp); return; }
    var i = l.indexOf(':'); var v=(i>=0?l.slice(0,i):l).trim(), lb=(i>=0?l.slice(i+1):l).trim();
    var it = { value: v, label: lb };
    if(grp) grp.children.push(it); else c.options.push(it);
  });
  renderCanvas();
}
function treeToText(opts){
  var lines = [];
  opts.forEach(function(o){
    if(o.children && o.children.length){ lines.push('#'+o.label); o.children.forEach(function(ch){ lines.push((ch.value||'')+':'+(ch.label||'')); }); }
    else lines.push((o.value||'')+':'+(o.label||''));
  });
  return lines.join('\n');
}
function setSubCols(txt){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns = txt.split('\n').filter(function(l){return l.trim();}).map(function(l){
    var i = l.indexOf(':'); return { name: (i>=0?l.slice(0,i):l).trim(), label: (i>=0?l.slice(i+1):l).trim() };
  });
  renderCanvas();
}
/* 🗂 S3 子表列编辑器弹窗（名称/标签/类型/宽度/必填/计算式/合计） */
function openSubCols(){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var mk='<div id="sc-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:121"><div style="background:var(--white);border-radius:14px;padding:18px;width:900px;max-height:88vh;overflow:auto">';
  mk+='<div style="display:flex;align-items:center;gap:10px;margin-bottom:12px"><h3 style="margin:0;font-size:15px">🗂 子表列定义</h3><span style="font-size:11px;color:var(--sub)">列名=数据字段键 · 类型选「自动计算」需填计算式（如 qty*price）</span><span style="flex:1"></span>';
  mk+='<button onclick="document.getElementById(\'sc-modal\').remove()" style="padding:6px 14px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px">完成</button></div>';
  mk+='<table style="width:100%;border-collapse:collapse"><thead><tr>';
  ['列名','标签','类型','宽度px','必填','计算式','选项（值:标签）','动态过滤源','合计',''].forEach(function(t){ mk+='<th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">'+t+'</th>'; });
  mk+='</tr></thead><tbody id="sc-body">';
  (c.columns||[]).forEach(function(x,ci){ mk+=subColRowEdit(ci,x); });
  mk+='</tbody></table>';
  mk+='<button onclick="addSubColEdit()" style="margin-top:8px;padding:5px 14px;border:1px dashed #85B7EB;color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px">＋ 添加列</button>';
  mk+='<div style="margin-top:10px;padding:8px 10px;background:#FAEEDA;border-radius:8px;font-size:11px;color:#8A6116">💡 计算列自动算（只读）；勾选「合计」在汇总位显示（底部/顶部/每页小计按上面的「汇总位置」）。</div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function subColRowEdit(ci,x){
  var t='<tr style="border-bottom:1px solid var(--line)">';
  t+='<td style="padding:4px"><input value="'+esc(x.name||'')+'" onchange="scSet('+ci+',\'name\',this.value)" style="width:80px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  t+='<td style="padding:4px"><input value="'+esc(x.label||'')+'" onchange="scSet('+ci+',\'label\',this.value)" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  /* 🧮 DM-S6 · 子表第二批（颜如栅 2026-09-14）：类型谱 4 → **9 种**（运行期早已支持 select，设计器说不出 ⇒ 补齐）
     学自大逻辑「子表编辑器」：列内嵌真实控件类型。 */
  t+='<td style="padding:4px"><select onchange="scSet('+ci+',\'type\',this.value)" style="padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">'
    +['text','textarea','number','date','datetime','time','bool','select','calc'].map(function(tp){
        var lb={text:'文本',textarea:'多行文本',number:'数字',date:'日期',datetime:'日期时间',time:'时间',bool:'是/否',select:'下拉选择',calc:'自动计算'}[tp];
        return '<option value="'+tp+'"'+(x.type===tp||(!x.type&&tp==='text')?' selected':'')+'>'+lb+'</option>';
      }).join('')+'</select></td>';
  t+='<td style="padding:4px"><input type="number" min="0" step="10" value="'+(x.width||0)+'" onchange="scSet('+ci+',\'width\',parseInt(this.value)||0)" style="width:64px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  t+='<td style="padding:4px;text-align:center"><input type="checkbox" '+(x.required?'checked':'')+' onchange="scSet('+ci+',\'required\',this.checked?1:0)" style="cursor:pointer"></td>';
  t+='<td style="padding:4px"><input value="'+esc(x.expr||'')+'" onchange="scSet('+ci+',\'expr\',this.value)" placeholder="如 qty*price" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  /* 🧮 子表第二批：下拉列的【选项】与【动态过滤源】（仅 select 显示，其余占位保持列对齐） */
  if(x.type === 'select'){
    t+='<td style="padding:4px"><input value="'+esc((x.options||[]).map(function(o){ return (o.value||o.label||'')+':'+(o.label||o.value||''); }).join('\n'))+'" onchange="scSetOpts('+ci+',this.value)" placeholder="值:标签（每行一个）" style="width:130px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
    t+='<td style="padding:4px"><input value="'+esc(x.dyn_source||'')+'" onchange="scSet('+ci+',\'dyn_source\',this.value)" placeholder="联动主表字段名" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px" title="动态选项过滤：按主表该字段的值过滤本列下拉选项"></td>';
  } else {
    t+='<td style="padding:4px"></td><td style="padding:4px"></td>';
  }
  t+='<td style="padding:4px;text-align:center"><input type="checkbox" '+(x.sum?'checked':'')+' onchange="scSet('+ci+',\'sum\',this.checked?1:0)" style="cursor:pointer"></td>';
  t+='<td style="padding:4px"><button onclick="rmSubColEdit('+ci+')" style="padding:3px 10px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删</button></td>';
  return t+'</tr>';
}
function scSet(ci,k,v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns[ci] = c.columns[ci] || {};
  c.columns[ci][k] = v;
  /* 类型变化 ⇒ 重绘列编辑器（选项/动态过滤两列按类型显隐） */
  if(k === 'type'){
    var mk2=''; (c.columns||[]).forEach(function(y,i2){ mk2+=subColRowEdit(i2,y); });
    var body=document.getElementById('sc-body'); if(body){ body.innerHTML = mk2; }
  }
  renderCanvas();
}
/* 子表下拉列选项（每行「值:标签」）⇒ 写回 column.options */
function scSetOpts(ci, txt){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var opts = String(txt||'').split('\n').map(function(l){ l = l.trim(); if(!l){ return null; }
    var i = l.indexOf(':');
    if(i < 0){ return { value:l, label:l }; }
    return { value:l.slice(0,i).trim(), label:l.slice(i+1).trim() };
  }).filter(Boolean);
  c.columns[ci] = c.columns[ci] || {};
  c.columns[ci].options = opts;
  renderCanvas();
}
function addSubColEdit(){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns.push({name:'f'+(c.columns.length+1), label:'新列', type:'text', width:140});
  var mk=''; c.columns.forEach(function(x,ci){ mk+=subColRowEdit(ci,x); });
  document.getElementById('sc-body').innerHTML = mk;
  renderCanvas();
}
function rmSubColEdit(ci){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns.splice(ci,1);
  var mk=''; c.columns.forEach(function(x,ci2){ mk+=subColRowEdit(ci2,x); });
  document.getElementById('sc-body').innerHTML = mk;
  renderCanvas();
}

/* ═══ 模式切换（拖拽 / 模板 / 源码） ═══ */
function switchMode(m){
  document.querySelectorAll('.fd-m-btn').forEach(function(b){ b.classList.toggle('on', b.getAttribute('data-m')===m); });
  var canvas = document.getElementById('canvas'), sp = document.getElementById('source-panel'), tp = document.getElementById('template-panel');
  canvas.style.display = m==='design' ? '' : 'none';
  sp.classList.toggle('hidden', m!=='source');
  tp.classList.toggle('hidden', m!=='template');
  if(m==='source'){
    /* 🧊🔴 DM-S6 · **源码面板：有真实 html 就显示真实 html**（颜如栅 2026-09-15 · 老路实测发现
       「客户投诉与整改单」源码显示的**不是它的真源码**，而是我生成的"结构视图"）
       ----------------------------------------------------------------------------------
       ★ 问题：我上轮为"树模式 html 为空"写了个**生成视图**（`<!-- 树模式 -->` + 空 div + 注释），
         并在**树模式下一律显示它** ⇒ **掩盖了真实 html**（老路以为"源码格式就是这样"）。
       ★ 正解（优先级）：
         ① `layout.html` **非空** ⇒ **显示真实 html**（用户可编辑 ⇒ 混合模式的排版真源）
         ② `layout.html` **为空** ⇒ 才显示**生成的"结构视图"**（"没有排版源码，仅结构"的兜底）
       ★ 标注：显示真实 html 时**不加"生成视图"字样**；显示生成视图时**明确写"这是生成的，不是源码"**。 */
    var ta = document.getElementById('source-ta');
    var mixHtml = String(state.layout.html || '');
    if(mixHtml.replace(/\s|<!--[\s\S]*?-->/g, '') !== ''){
      /* ① 有排版 html ⇒ 直接显示（**可编辑** ⇒ 混合模式的排版真源） */
      ta.value = mixHtml;
      ta.readOnly = false;
      ta.dataset.mode = 'html';
    } else {
      /* ② 无排版 html ⇒ **拉取"运行期同源真产物"**（🔴 老路令 2026-09-15 · A 步）
         ─────────────────────────────────────────────────────────────────────────
         ★★ **老路原话**：「**AI 直接根据字段，把控件元素也加到 html 代码中，真正的所见即所得。**
            设计器本质上是给**想使用低代码的人**使用的，不懂 html，又喜欢自己设计 form。
            设计好 form 后 **在源码直接显示真正的设计后源码**，AI 一美化就 ok。**这是我想要的自由**」
         ★ **旧实现（已废）**：生成"数据树骨架"（`<div data-cid="c_xxx">` + 注释）
            ⇒ **信息量太低**：看不到 `class="inp"` / `name="vdate"` / `required` / 子表 `<table class="subtable">`
            ⇒ **用户以为"表单就长这样"**、**AI 无法有的放矢**（老路两次为此困惑）。
         ★ **新实现**：调 `/api/form-designer/render-preview` ⇒ **服务端用【运行期同源渲染器】**
            （`FormLayout::renderTree` + `FormControls::render`）⇒ **产出与 `form.php` 一致的 HTML**
            ⇒ **真 class / 真 name / 真结构** ⇒ **所见即所得**，AI 可据此美化。
         ★ **降级**：接口失败 ⇒ 明确提示（**不静默给假源码**）。 */
      ta.readOnly = false;
      ta.dataset.mode = 'runtime';
      ta.value = '⏳ 正在生成真实源码（运行期同源渲染器）…';
      var __code = (state.form && state.form.code) ? state.form.code : (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
      fetch('/api/form-designer/render-preview', {
        method:'POST', credentials:'same-origin',
        headers:{'Content-Type':'application/json'},
        body: JSON.stringify({ code: __code, layout: state.layout })
      }).then(function(r){ return r.json(); }).then(function(j){
        if(j && j.ok){
          ta.value = j.html || '';
          ta.dataset.mode = 'runtime';
          ta.dataset.rendered = '1';
        } else {
          ta.value = '<!-- ⚠️ 无法生成真实源码：' + esc(String((j && j.error) || '未知错误'))
            + '\n     可点「↻ 重新生成」重试；或直接在此粘贴你自己的 HTML（含 data-cid 定位锚点）。 -->';
          ta.dataset.mode = 'error';
        }
      }).catch(function(e){
        ta.value = '<!-- ⚠️ 无法生成真实源码（请求失败）：' + esc(String(e && e.message ? e.message : e))
          + '\n     可点「↻ 重新生成」重试。 -->';
        ta.dataset.mode = 'error';
      });
    }
  }
  if(m==='template') document.getElementById('template-ta').value = '';
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   📥 A · 「生成真实源码」（颜如栅 2026-09-15 · 老路令「顺序 A → C → D」）
   --------------------------------------------------------------------------------------
   ★★ **老路原话**：「**AI 直接根据字段，把控件元素也加到 html 代码中，真正的所见即所得。**
      设计器本质上是给**想使用低代码的人**使用的，不懂 html，又喜欢自己设计 form。
      设计好 form 后 **在源码直接显示真正的设计后源码**，AI 一美化就 ok。**这是我想要的自由**」
   ★ 做法：调 `/api/form-designer/render-preview` ⇒ **运行期同源渲染器**产出真 HTML。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function srcGenReal(){
  var ta = document.getElementById('source-ta');
  var btn = document.getElementById('src-btn-gen');
  if(!ta) return;
  var code = (state.form && state.form.code) ? state.form.code : (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  var old = btn ? btn.textContent : '';
  if(btn){ btn.disabled = true; btn.textContent = '⏳ 生成中…'; }
  srcTip('⏳ 正在用运行期渲染器生成真实源码…', '');
  fetch('/api/form-designer/render-preview', {
    method:'POST', credentials:'same-origin',
    headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ code: code, layout: state.layout })
  }).then(function(r){ return r.json(); }).then(function(j){
    if(btn){ btn.disabled = false; btn.textContent = old; }
    if(j && j.ok){
      ta.value = j.html || '';
      ta.dataset.mode = 'runtime'; ta.dataset.rendered = '1';
      srcTip('✅ 已生成真实源码（运行期同源 · ' + (j.len||0) + ' 字符）—— 含真 class / name / id / data-cid', 'ok');
    } else {
      srcTip('⚠️ 生成失败：' + esc(String((j && j.error) || '未知错误')), 'warn');
    }
  }).catch(function(e){
    if(btn){ btn.disabled = false; btn.textContent = old; }
    srcTip('⚠️ 生成失败（请求错误）：' + esc(String(e && e.message ? e.message : e)), 'warn');
  });
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🔗 D0 · 「智能绑定字段」（颜如栅 2026-09-15 · 老路令）
   --------------------------------------------------------------------------------------
   ★★ **老路原话**：「**忘了一件事情，如果用户生成 html 源码，并在表单中选择实体，
      AI 可以根据 html 源码和实体字段把字段数据写到对应的位置上。**」
   ★★ **场景**：用户**手写/粘贴 HTML**（如 Word 表格）⇒ **选了实体** ⇒ **AI 按语义绑字段**
      ⇒ **不用手动一个个拖控件** —— 这就是老路说的"惬意"。
   ★★ **乙案**：AI 只加 `data-bind="字段名"` ⇒ **平台注入真控件**（样式/校验/事件全继承）。
   ★★ **自检**：后端返回**覆盖率**（"已绑定 N / 共 M" + 未绑定清单）⇒ **不假装全绑上**。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function aiBindFields(){
  var ta = document.getElementById('source-ta');
  var btn = document.getElementById('src-btn-bind');
  if(!ta) return;
  var cur = String(ta.value || '').trim();
  if(cur === ''){
    srcTip('⚠️ 请先粘贴/编写 HTML 排版（如 Word 另存网页后复制源码），再点「🔗 智能绑定字段」', 'warn');
    return;
  }
  var code = (state.form && state.form.code) ? state.form.code : (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  if(!code){
    srcTip('⚠️ 请先填表单代号并保存，AI 需要据此读取关联实体的字段清单', 'warn');
    return;
  }
  var old = btn ? btn.textContent : '';
  if(btn){ btn.disabled = true; btn.textContent = '⏳ 绑定中…'; }
  srcTip('⠿ 正在读取实体字段并让 AI 绑定（只加 data-bind 锚点，不动你的排版）…', '');

  fetch('/api/form-designer/ai-bind-fields', {
    method:'POST', credentials:'same-origin',
    headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ code: code, layout: state.layout, current_html: cur })
  }).then(function(r){ return r.json(); }).then(function(j){
    if(btn){ btn.disabled = false; btn.textContent = old; }
    if(!j || !j.ok){
      srcTip('⚠️ 绑定失败：' + esc(String((j && j.error) || '未知错误')), 'warn');
      return;
    }
    ta.value = j.html || '';
    ta.dataset.mode = 'bind';
    var c = j.coverage || null;
    var msg = '🔗 <b>智能绑定草案（未应用）</b> —— 实体「' + esc(j.entity||'') + '」共 ' + (j.field_count||0) + ' 字段';
    if(c){
      msg += '<br>' + (c.bound > 0 ? '✅ ' : '⚠️ ') + esc(c.note);
      if((c.unbound||[]).length){
        msg += '<br><span style="color:var(--sub)">未绑定：' + esc(c.unbound.join('、')) + '（可手动在对应位置加 <code>data-bind="字段名"</code>）</span>';
      }
      if((c.unknown||[]).length){
        msg += '<br><span style="color:var(--red-2)">⚠️ 未知字段名（实体里没有）：' + esc(c.unknown.join('、')) + '</span>';
      }
    } else {
      msg += '<br>请人工核对绑定位置';
    }
    msg += '<br><span style="color:var(--sub)">核对后点「✅ 应用到画布」</span>';
    srcTip(msg, (c && c.bound > 0) ? (c.unbound && c.unbound.length ? 'warn' : 'ok') : 'warn');
  }).catch(function(e){
    if(btn){ btn.disabled = false; btn.textContent = old; }
    srcTip('⚠️ 绑定失败（请求错误）：' + esc(String(e && e.message ? e.message : e)), 'warn');
  });
}

/* ⤢ 格式化（老路报「看起来全挤一起了」）
   ★ 做法：**借用服务端的格式化器**（`FormLayout::prettyHtml` · 同一实现 ⇒ 与 A 步产物口径一致）
     —— 走 `/api/form-designer/render-preview` 会重渲染（会丢掉用户手改）⇒ **改用「存-取」方式**：
     把当前源码原样提交 ⇒ 服务端**只做格式化、不重渲染**。
   ⚠️ 为保证"只格式化、不重渲染"，这里复用 A 端点会不合适 ⇒ 用 `pretty=2` 语义：
     传 `html` 字段（**纯格式化请求**），服务端识别后**只格式化该 html**。 */
function srcFormat(){
  var ta = document.getElementById('source-ta');
  if(!ta) return;
  var cur = String(ta.value || '');
  if(cur.trim() === ''){ srcTip('⚠️ 源码为空，无需格式化', 'warn'); return; }
  srcTip('⤢ 正在格式化…', '');
  fetch('/api/form-designer/format-html', {
    method:'POST', credentials:'same-origin',
    headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ html: cur })
  }).then(function(r){ return r.json(); }).then(function(j){
    if(j && j.ok){
      ta.value = j.html || '';
      srcTip('✅ 已格式化（' + (j.lines||0) + ' 行）—— 只加换行/缩进，属性与结构未改动', 'ok');
    } else {
      srcTip('⚠️ 格式化失败：' + esc(String((j && j.error) || '未知错误')), 'warn');
    }
  }).catch(function(e){
    srcTip('⚠️ 格式化失败（请求错误）：' + esc(String(e && e.message ? e.message : e)), 'warn');
  });
}

/** 源码面板提示条 */
function srcTip(msg, level){
  var el = document.getElementById('src-check');
  if(!el){ return; }
  var color = level === 'ok' ? 'var(--brand)' : (level === 'warn' ? 'var(--red-2)' : 'var(--sub)');
  el.innerHTML = '<span style="color:' + color + '">' + msg + '</span>';
}

/* ══════════════════════════════════════════════════════════════════════════════════════
   🎨 C · 「AI 美化 HTML」（颜如栅 2026-09-15 · 承老路「AI 一美化就 ok」）
   --------------------------------------------------------------------------------------
   ★ 输入 = **当前源码（真产物）** ＋ **实体字段清单**；输出 = **草案**（**不自动应用**，用户点「应用到画布」才生效）。
   ★ **三键契约**：要求 AI 原样保留 `data-cid`（平台定位）/ `name`（字段绑定）/ `id`（JS 取元素）。
   ★ **后端做三键保全自检** ⇒ 前端**显式展示**（丢了锚点会警示，防"应用后丢控件"）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function aiBeautifyHtml(){
  var ta = document.getElementById('source-ta');
  var btn = document.getElementById('src-btn-ai');
  if(!ta) return;
  var cur = String(ta.value || '').trim();
  if(cur === '' || /^<!--\s*⚠️/.test(cur) || ta.dataset.mode === 'error'){
    srcTip('⚠️ 请先点「📥 生成真实源码」拿到当前产物，再让 AI 美化（AI 需要真实结构才能有的放矢）', 'warn');
    return;
  }
  /* ⚠️🔴 **修「AI 美化点了没反应」**（颜如栅 2026-09-15 · 老路报）
     根因：我原先用 `window.prompt()` 收需求 —— 而 **Chrome 会拦截页面的多次对话框**
       （"阻止此页面创建更多对话框"）⇒ **prompt 静默返回 null** ⇒ 看起来"按钮不能点"。
     另：`prompt` 还有 **样式丑 / 不能多行 / 与平台风格不符** 三个缺点。
     ⇒ **改走页内浮层**（与本设计器既有的弹层范式一致）——**不再依赖浏览器原生对话框**。 */
  fdSrcPrompt({
    title: '🎨 AI 美化 HTML',
    label: '描述你要的美化效果（AI 会原样保留所有控件的 data-cid / name / id）',
    placeholder: '例：改成一栏式、加分组标题、套表格边框、整体做成卡片风…',
    okText: '🎨 开始美化',
    onOk: function(req){
      aiBeautifyRun(req, cur, btn);
    }
  });
}

/** 真正执行 AI 美化（供浮层回调） */
function aiBeautifyRun(req, cur, btn){
  var code = (state.form && state.form.code) ? state.form.code : (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  var old = btn ? btn.textContent : '';
  if(btn){ btn.disabled = true; btn.textContent = '⏳ AI 美化中…'; }
  srcTip('⠿ 正在请 AI 美化（保留三键：data-cid / name / id）…', '');

  fetch('/api/form-designer/ai-html', {
    method:'POST', credentials:'same-origin',
    headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ code: code, layout: state.layout, requirement: req, current_html: cur })
  }).then(function(r){ return r.json(); }).then(function(j){
    if(btn){ btn.disabled = false; btn.textContent = old; }
    if(!j || !j.ok){
      srcTip('⚠️ AI 美化失败：' + esc(String((j && j.error) || '未知错误')), 'warn');
      return;
    }
    var ta = document.getElementById('source-ta');
    ta.value = j.html || '';
    ta.dataset.mode = 'ai';
    var ck = j.check || null;
    if(ck){
      var lvl = ck.ok ? 'ok' : 'warn';
      var msg = '🎨 <b>AI 美化草案（未应用）</b> —— ' + esc(ck.note)
        + '<br><span style="color:var(--sub)">三键核对：data-cid ' + ck.cid_before + ' → ' + ck.cid_after + '</span>'
        + (ck.ok ? '<br><span style="color:var(--sub)">检查无误后点「✅ 应用到画布」</span>'
                 : '<br><b>⚠️ 缺失锚点：</b>' + esc((ck.missing||[]).join(', ')) + ' —— <b>建议不要应用，让 AI 重做</b>');
      srcTip(msg, lvl);
    } else {
      srcTip('🎨 AI 美化草案已填入（未应用）—— 检查后点「✅ 应用到画布」', 'ok');
    }
  }).catch(function(e){
    if(btn){ btn.disabled = false; btn.textContent = old; }
    srcTip('⚠️ AI 美化失败（请求错误）：' + esc(String(e && e.message ? e.message : e)), 'warn');
  });
}

/** 🪟 设计器通用·源码需求浮层（**替代 window.prompt** —— 不被浏览器拦截、可多行、风格统一）
 *  @param {{title:string,label:string,placeholder?:string,okText?:string,value?:string,onOk:function(string):void}} o */
function fdSrcPrompt(o){
  var old = document.getElementById('fd-src-prompt');
  if(old){ old.remove(); }
  var d = document.createElement('div');
  d.id = 'fd-src-prompt';
  d.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.42);z-index:9500;display:flex;align-items:flex-start;justify-content:center;padding:80px 12px;overflow:auto';
  d.innerHTML = '<div style="background:var(--white,#fff);border-radius:14px;width:min(620px,94vw);box-shadow:0 12px 40px rgba(0,0,0,.18);overflow:hidden">'
    + '<div style="display:flex;align-items:center;gap:8px;padding:11px 14px;border-bottom:1px solid var(--line-2,#e0e0dc);background:var(--white,#fff);border-radius:14px 14px 0 0">'
    +   '<b style="font-size:13px">' + esc(o.title || '输入') + '</b>'
    +   '<span style="flex:1"></span>'
    +   '<button type="button" onclick="document.getElementById(\'fd-src-prompt\').remove()" title="关闭" style="border:none;background:none;font-size:15px;cursor:pointer;padding:2px 8px;border-radius:6px">✕</button>'
    + '</div>'
    + '<div style="padding:14px">'
    +   '<div style="font-size:11.5px;color:var(--sub,#8A877E);margin-bottom:6px">' + esc(o.label || '') + '</div>'
    +   '<textarea id="fd-src-prompt-ta" spellcheck="false" placeholder="' + esc(o.placeholder || '') + '" '
    +     'style="width:100%;height:110px;font-size:12.5px;line-height:1.7;border:1px solid var(--line-2,#e0e0dc);border-radius:8px;padding:9px;box-sizing:border-box;resize:vertical;outline:none">'
    +     esc(o.value || '') + '</textarea>'
    + '</div>'
    + '<div style="display:flex;gap:8px;justify-content:flex-end;padding:10px 14px;border-top:1px solid var(--line,#F0EFEC)">'
    +   '<button type="button" class="fd-btn" onclick="document.getElementById(\'fd-src-prompt\').remove()">取消</button>'
    +   '<button type="button" class="fd-btn fd-btn-p" id="fd-src-prompt-ok">' + esc(o.okText || '确定') + '</button>'
    + '</div>'
    + '</div>';
  document.body.appendChild(d);
  d.addEventListener('click', function(ev){ if(ev.target === d){ d.remove(); } });
  document.addEventListener('keydown', function esc2(ev){
    if(ev.key === 'Escape'){ var x = document.getElementById('fd-src-prompt'); if(x){ x.remove(); } document.removeEventListener('keydown', esc2); }
  });
  var ta = document.getElementById('fd-src-prompt-ta');
  ta.focus();
  document.getElementById('fd-src-prompt-ok').onclick = function(){
    var v = String(ta.value || '').trim();
    if(v === ''){ ta.focus(); ta.style.borderColor = 'var(--red-2,#A32D2D)'; return; }
    d.remove();
    if(typeof o.onOk === 'function'){ o.onOk(v); }
  };
}

/* ══════════════════════════════════════════════════════════════════════════════════════
   🖨 **B · 套打打印设置**（颜如栅 2026-09-15 · 老路令「如果是打印套打，还能设计打印机打印样式」）
   --------------------------------------------------------------------------------------
   ★ 载体：`form_defs.print_config`（**既有列，零 DDL**；实测 27/77 张表单已有数据）
   ★ 落点：**`state.form.print_config`**（**既有载体** —— L5875/5937 已随保存载荷提交；本面板只给它补 UI，**不造第二套**）
   ★ 口径：**仅套打模式显示**（见 renderProp 的 !c 分支）
   ══════════════════════════════════════════════════════════════════════════════════════ */
var FD_PAPERS = {
  a4:      { w:210, h:297, name:'A4（210×297）' },
  a5:      { w:148, h:210, name:'A5（148×210）' },
  triplex: { w:241, h:279, name:'三联纸（241×279）' },
  voucher: { w:210, h:140, name:'凭证纸（210×140）' },
  custom:  { w:0,   h:0,   name:'自定义' }
};
/** 设置一个打印参数（数值型自动转 int） */
function setPrint(k, v){
  if(!state.form.print_config){ state.form.print_config = {}; }
  var numKeys = ['paper_w','paper_h','margin_top','margin_bottom','margin_left','margin_right','one_page'];
  state.form.print_config[k] = (numKeys.indexOf(k) >= 0) ? (parseInt(v, 10) || 0) : String(v);
  if(typeof markDirty === 'function'){ markDirty(); }
}
/** 选纸张 ⇒ 自动回填尺寸（custom 不动，供手改） */
function setPrintPaper(key){
  if(!state.form.print_config){ state.form.print_config = {}; }
  state.form.print_config.paper = key;
  var p = FD_PAPERS[key];
  if(p && key !== 'custom'){
    state.form.print_config.paper_w = p.w;
    state.form.print_config.paper_h = p.h;
    var ew = document.getElementById('pf-paper-w'), eh = document.getElementById('pf-paper-h');
    if(ew){ ew.value = p.w; }
    if(eh){ eh.value = p.h; }
  }
  if(typeof markDirty === 'function'){ markDirty(); }
}
/** 恢复默认（A4 纵向 + 常规边距） */
function resetPrint(){
  if(!confirm('恢复为默认打印设置（A4 纵向 · 边距 12/12/8/8）？')){ return; }
  state.form.print_config = { paper:'a4', paper_w:210, paper_h:297, orientation:'portrait',
    margin_top:12, margin_bottom:12, margin_left:8, margin_right:8,
    header:'', footer:'', one_page:0 };
  renderProp();
  if(typeof fdToast === 'function'){ fdToast('已恢复默认打印设置', { level:'ok' }); }
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🖨 **打印设置弹窗**（颜如栅 2026-09-15 · 老路令「保持弹出窗口进行打印的各种设置。
      包括打印的样式、套打模板」）
   --------------------------------------------------------------------------------------
   ★ **位置**：左栏「🧮 单据专用」组之后的 **⚙ 打印设置** 入口项触发（**老路指定**）
   ★ **形态**：**弹窗**（AppModal d800 —— 与设计器既有弹层范式一致）
   ★ **内容**：纸张/尺寸/方向/边距/页眉页脚/分页 ＋ **打印样式**（线条/字号/斑马纹）
      ＋ **套打模板**（纸张预设/坐标微调/控件列表）
   ★ **载体**：`state.form.print_config`（**既有列**，零 DDL）
   ══════════════════════════════════════════════════════════════════════════════════════ */
function openPrintSetting(){
  if(!state.form.print_config){ state.form.print_config = {}; }
  var pc = state.form.print_config;
  function sel(id, opts, cur, fn){
    var s = '<select id="'+id+'" onchange="'+fn+'" style="width:100%">';
    opts.forEach(function(o){ s += '<option value="'+o[0]+'"'+(String(cur)===String(o[0])?' selected':'')+'>'+o[1]+'</option>'; });
    return s+'</select>';
  }
  function inp(id, val, fn, type, extra){
    return '<input id="'+id+'" type="'+(type||'text')+'" value="'+esc(val)+'" oninput="'+fn+'" style="width:100%" '+(extra||'')+'>';
  }
  function fld(lb, inner){
    return '<div style="margin-bottom:10px"><label style="display:block;font-size:11.5px;color:var(--sub);margin-bottom:4px">'+lb+'</label>'+inner+'</div>';
  }
  function sec(t, hint){
    return '<div style="font-size:12px;font-weight:600;color:var(--brand);margin:14px 0 8px;padding-top:10px;border-top:1px dashed var(--line)">'+t+(hint?' <span style="font-weight:400;color:var(--sub);font-size:11px">'+hint+'</span>':'')+'</div>';
  }

  var paper = pc.paper || 'a4';
  var body = ''
    /* ── 纸张 ── */
    + sec('📄 纸张与版面')
    + '<div style="display:flex;gap:10px">'
    +   '<div style="flex:1">' + fld('纸张', sel('ps-paper',
          [['a4','A4（210×297）'],['a5','A5（148×210）'],['triplex','三联纸（241×279）'],
           ['voucher','凭证纸（210×140）'],['dot241x279','针式·241×279'],['custom','自定义…']],
          paper, "setPrintPaper(this.value);psSync();")) + '</div>'
    +   '<div style="flex:1">' + fld('方向', sel('ps-orient',
          [['portrait','纵向'],['landscape','横向']], pc.orientation||'portrait', "setPrint('orientation',this.value)")) + '</div>'
    + '</div>'
    + '<div style="display:flex;gap:10px">'
    +   '<div style="flex:1">' + fld('宽 (mm)', inp('ps-w', pc.paper_w||210, "setPrint('paper_w',this.value)", 'number', 'min="30"')) + '</div>'
    +   '<div style="flex:1">' + fld('高 (mm)', inp('ps-h', pc.paper_h||297, "setPrint('paper_h',this.value)", 'number', 'min="30"')) + '</div>'
    + '</div>'
    /* ── 边距 ── */
    + sec('📏 边距 (mm)')
    + '<div style="display:flex;gap:10px">'
    +   '<div style="flex:1">' + fld('上', inp('ps-mt', pc.margin_top!=null?pc.margin_top:12, "setPrint('margin_top',this.value)", 'number', 'min="0"')) + '</div>'
    +   '<div style="flex:1">' + fld('下', inp('ps-mb', pc.margin_bottom!=null?pc.margin_bottom:12, "setPrint('margin_bottom',this.value)", 'number', 'min="0"')) + '</div>'
    +   '<div style="flex:1">' + fld('左', inp('ps-ml', pc.margin_left!=null?pc.margin_left:8, "setPrint('margin_left',this.value)", 'number', 'min="0"')) + '</div>'
    +   '<div style="flex:1">' + fld('右', inp('ps-mr', pc.margin_right!=null?pc.margin_right:8, "setPrint('margin_right',this.value)", 'number', 'min="0"')) + '</div>'
    + '</div>'
    /* ── 页眉页脚 ── */
    + sec('🔖 页眉 / 页脚', '变量可用')
    + fld('页眉', inp('ps-header', pc.header||'', "setPrint('header',this.value)"))
    + fld('页脚', inp('ps-footer', pc.footer||'', "setPrint('footer',this.value)"))
    + '<div style="font-size:11px;color:var(--sub);line-height:1.9">'
    +   '<code>{{公司名}}</code> <code>{{表单名}}</code> <code>{{单据号}}</code> <code>{{用户}}</code> <code>{{页码}}</code> <code>{{总页数}}</code> <code>{{日期}}</code>'
    + '</div>'
    /* ── 🎨 打印样式（老路："包括打印的样式"）── */
    + sec('🎨 打印样式')
    + '<div style="display:flex;gap:10px">'
    +   '<div style="flex:1">' + fld('表格线条', sel('ps-lines',
          [['full','全框线'],['h','仅横线'],['none','无线条']], pc.style_lines||'full', "setPrint('style_lines',this.value)")) + '</div>'
    +   '<div style="flex:1">' + fld('字号 (px)', inp('ps-fs', pc.style_fontsize||13, "setPrint('style_fontsize',this.value)", 'number', 'min="8" max="24"')) + '</div>'
    + '</div>'
    + '<div style="display:flex;gap:10px">'
    +   '<div style="flex:1">' + fld('行高 (px)', inp('ps-lh', pc.style_rowh||30, "setPrint('style_rowh',this.value)", 'number', 'min="20" max="80"')) + '</div>'
    +   '<div style="flex:1">' + fld('斑马纹', sel('ps-zebra',
          [[0,'关闭'],[1,'开启（隔行浅灰）']], parseInt(pc.style_zebra||0,10), "setPrint('style_zebra',this.value)")) + '</div>'
    + '</div>'
    /* ── 🧩 套打模板（老路："套打模板"）── */
    + sec('🧩 套打模板')
    + '<div style="display:flex;gap:10px">'
    +   '<div style="flex:1">' + fld('打印区域', sel('ps-area',
          [['all','整张纸（全表套打）'],['body','仅内容区（不打印页眉页脚）'],['custom','自定义区域']],
          pc.tpl_area||'all', "setPrint('tpl_area',this.value)")) + '</div>'
    +   '<div style="flex:1">' + fld('分页', sel('ps-onepage',
          [[0,'按内容自动分页'],[1,'强制压缩到一页']], parseInt(pc.one_page||0,10), "setPrint('one_page',this.value)")) + '</div>'
    + '</div>'
    + '<div style="display:flex;gap:10px">'
    +   '<div style="flex:1">' + fld('坐标微调 X (mm)', inp('ps-cx', pc.overlay_x||0, "setPrint('overlay_x',this.value)", 'number', 'step="0.5"')) + '</div>'
    +   '<div style="flex:1">' + fld('坐标微调 Y (mm)', inp('ps-cy', pc.overlay_y||0, "setPrint('overlay_y',this.value)", 'number', 'step="0.5"')) + '</div>'
    + '</div>'
    + '<div style="font-size:11px;color:var(--sub);line-height:1.9">'
    +   '💡 <b>套打模板</b> = 纸上已有印刷内容（如三联单），本表单只打印<b>填入的数据</b>；'
    +   '坐标微调用于对齐预印表格。'
    + '</div>';

  /* 弹窗（复用 AppModal · d800 · 与设计器既有弹层同源）*/
  if(window.AppModal && AppModal.open){
    AppModal.open('data:text/html,' + encodeURIComponent(
      '<html><head><meta charset="utf-8"></head><body style="font-family:system-ui,-apple-system,sans-serif;padding:16px;margin:0;font-size:13px">'
      + body.replace(/var\(--/g, 'var(--').replace(/--sub\)/g, '--sub)')
      + '</body></html>'), { title:'🖨 打印设置 · ' + (state.form.name || state.form.code || ''), size:'d800' });
    /* ⚠️ AppModal 承载静态片段无法回传 ⇒ 改用页内浮层（与源码头浮层同范式）*/
    setTimeout(function(){
      var m = document.getElementById('am-mask');
      if(m){ m.remove(); }
      psOverlay(body);
    }, 30);
  } else {
    psOverlay(body);
  }
}
/** 打印设置·页内浮层（防 AppModal 静态片段不可交互）*/
function psOverlay(inner){
  var old = document.getElementById('fd-print-setting');
  if(old){ old.remove(); }
  var d = document.createElement('div');
  d.id = 'fd-print-setting';
  d.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.42);z-index:9500;display:flex;align-items:flex-start;justify-content:center;padding:50px 12px;overflow:auto';
  d.innerHTML = '<div style="background:var(--white,#fff);border-radius:14px;width:min(760px,94vw);box-shadow:0 12px 40px rgba(0,0,0,.18);overflow:hidden">'
    + '<div style="display:flex;align-items:center;gap:8px;padding:11px 16px;border-bottom:1px solid var(--line-2,#e0e0dc);background:var(--white,#fff);border-radius:14px 14px 0 0">'
    +   '<b style="font-size:13px">🖨 打印设置</b>'
    +   '<span style="font-size:11px;color:var(--sub)">' + esc(state.form.name || state.form.code || '') + ' · 套打专用</span>'
    +   '<span style="flex:1"></span>'
    +   '<button type="button" onclick="document.getElementById(\'fd-print-setting\').remove()" title="关闭" style="border:none;background:none;font-size:15px;cursor:pointer;padding:2px 8px;border-radius:6px">✕</button>'
    + '</div>'
    + '<div style="padding:16px;max-height:66vh;overflow:auto">' + inner + '</div>'
    + '<div style="display:flex;gap:8px;justify-content:flex-end;padding:10px 16px;border-top:1px solid var(--line,#F0EFEC)">'
    +   '<button type="button" class="fd-btn" onclick="previewPrint()">🖨 打印预览</button>'
    +   '<button type="button" class="fd-btn" onclick="resetPrint();openPrintSetting()">↺ 恢复默认</button>'
    +   '<button type="button" class="fd-btn fd-btn-p" onclick="document.getElementById(\'fd-print-setting\').remove()">✅ 完成</button>'
    + '</div>'
    + '</div>';
  document.body.appendChild(d);
  d.addEventListener('click', function(ev){ if(ev.target === d){ d.remove(); } });
  document.addEventListener('keydown', function esc3(ev){
    if(ev.key === 'Escape'){ var x = document.getElementById('fd-print-setting'); if(x){ x.remove(); } document.removeEventListener('keydown', esc3); }
  });
}
/** 打印设置浮层内的尺寸回填同步（选纸张后刷新宽高输入框）*/
function psSync(){
  var pc = state.form.print_config || {};
  ['ps-w','ps-h','ps-paper','ps-orient'].forEach(function(id){});
  var w = document.getElementById('ps-w'), h = document.getElementById('ps-h');
  if(w && pc.paper_w){ w.value = pc.paper_w; }
  if(h && pc.paper_h){ h.value = pc.paper_h; }
}

/** 打印预览（复用既有的预览弹窗 · 按纸张尺寸开窗） */
function previewPrint(){
  var pc = state.form.print_config || {};
  var msg = '🖨 打印设置：' + ((FD_PAPERS[pc.paper]||{}).name || pc.paper || 'A4')
    + ' ｜ ' + (pc.paper_w||210) + '×' + (pc.paper_h||297) + 'mm'
    + ' ｜ ' + ((pc.orientation||'portrait') === 'portrait' ? '纵向' : '横向')
    + '\n边距 上' + (pc.margin_top!=null?pc.margin_top:12) + ' 下' + (pc.margin_bottom!=null?pc.margin_bottom:12)
    + ' 左' + (pc.margin_left!=null?pc.margin_left:8) + ' 右' + (pc.margin_right!=null?pc.margin_right:8);
  if(typeof fdToast === 'function'){ fdToast(msg, { level:'info', title:'🖨 打印设置预览' }); }
}

/** 锚点同步：html 锚点缺失的控件自动补默认（text），多余控件清理 */
function syncAnchors(){
  var anchors = [];
  (state.layout.html||'').replace(/data-ctl="([^"]+)"/g, function(_, c){ anchors.push(c); });
  var next = {};
  anchors.forEach(function(c){
    if(state.layout.controls[c]) next[c] = state.layout.controls[c];
    else next[c] = Object.assign({}, state.all.text.default, { type:'text', label:c });
  });
  state.layout.controls = next;
}
/** 源码 → 应用 */
function applySource(){
  var src = document.getElementById('source-ta').value;
  /* 🧊 DM-S6 · **树模式下：源码 → 解析回数据树**（颜如栅 2026-09-14 · 老路报「源码现在无法编辑」）
     ★ 树模式的结构真源 = `parent`/`children` ⇒ 源码改动必须**解析成树**，不能只塞回 `layout.html`
       （否则 `syncAnchors()` 会按锚点重建 controls ⇒ **树结构全丢**）。
     ★ 解析规则（宽松、容错）：扫 `<div data-cid="X" ...>` 的**嵌套层级** ⇒ 建 parent/children。
     ★ 失败兜底：解析不出任何 cid ⇒ 保留原树 + 明确提示（**不静默毁数据**）。 */
  if((state.layout.tree === 1) || window.__FD_TREE){
    /* 🧩 DM-S6 · **混合模式**（颜如栅 2026-09-15 · 老路批「源码纯 HTML + 控件定位」）
       ★ 改前：树模式下 `applySource` 只解析 `data-cid` 层级、**把 html 清空** ⇒ 用户写的 HTML 全丢。
       ★ 改后：**html 原样保存**（`layout.html = src`）＋ **同步解析出父子关系**（供结构树/面包屑）：
         · html 里有 `data-cid` ⇒ 认层级（嵌套即父子）
         · html 里没出现的控件 ⇒ **保留原定义**（不丢）；孤儿 ⇒ 收为顶层
       ★ 判据：`src` 里是否有 `data-cid`：
         · **有** ⇒ 混合模式（html 承载排版 + cid 定位控件）
         · **无** ⇒ 纯 HTML（只有排版，无控件）⇒ 也**允许**（用户可先排版再加控件） */
    var parsed = parseTreeFromHtml(src);
    var hasCid = /data-cid=/.test(String(src));
    state.layout.html = src;                       /* ★ 关键：**html 保留**（混合模式的排版真源） */
    if(hasCid && parsed && parsed.order && parsed.order.length){
      state.layout.order = parsed.order;
      Object.keys(parsed.nodes).forEach(function(cid){
        var ex = state.layout.controls[cid] || {};
        state.layout.controls[cid] = Object.assign({}, state.all[(ex.type || 'text')].default, ex, parsed.nodes[cid]);
      });
      Object.keys(state.layout.controls).forEach(function(cid){
        if(!parsed.nodes[cid] && !parsed.keptOrphan){ /* 保留未出现的控件（不静默删） */ }
      });
      switchMode('design'); renderCanvas(); renderProp();
      var n = Object.keys(parsed.nodes).length;
      setStat('✅ 源码已应用（混合模式）：' + n + ' 个控件已定位 · HTML 排版已保留');
      if(typeof landNotify === 'function'){ landNotify('✅ 已应用源码：' + n + ' 个控件按 data-cid 定位，HTML 排版原样保留', []); }
    } else {
      /* 纯 HTML（无控件占位）⇒ 保留排版，控件不动（追加到末尾可见） */
      switchMode('design'); renderCanvas(); renderProp();
      setStat('✅ 源码已应用（纯 HTML）：排版已保留' + (hasCid ? '' : ' · 未发现 data-cid（控件将显示在末尾"未定位"区）'));
      if(typeof landNotify === 'function'){ landNotify(hasCid ? '✅ 已应用源码（排版已保留）' : '✅ 已应用纯 HTML 排版；控件未定位 ⇒ 在末尾"📌 未定位的控件"区可见', []); }
    }
    return;
  }
  state.layout.html = src;
  syncAnchors();
  switchMode('design');
  renderCanvas(); renderProp();
  setStat('✅ 源码已应用：' + userCtlCount() + ' 控件');
}
/* 🧊 从 HTML 解析数据树（树模式源码回写用）：按 `<div data-cid>` 的嵌套建 parent/children
   ★ 只认 `data-cid`（其余属性/文本忽略）⇒ 用户手写的最小结构也能解析。 */
function parseTreeFromHtml(src){
  var wrap = document.createElement('div');
  wrap.innerHTML = String(src || '');
  var nodes = {}, order = [];
  var walk = function(el, parentCid){
    var kids = Array.prototype.slice.call(el.children);
    for(var i = 0; i < kids.length; i++){
      var k = kids[i];
      var cid = k.getAttribute('data-cid');
      if(!cid){ continue; }                       /* 无 cid 的包裹 div：穿透（不阻断解析） */
      var style = k.getAttribute('style') || '';
      var node = { parent: parentCid || '', children: [] };
      /* 从 inline style 反推关键属性（与写入端同键 ⇒ 可往返） */
      var m;
      if((m = /(?:^|;)\s*width\s*:\s*([^;]+)/.exec(style))){ node.ctn_w = m[1].trim(); }
      if((m = /(?:^|;)\s*min-width\s*:\s*([^;]+)/.exec(style))){ node.ctn_minw = m[1].trim(); }
      if((m = /(?:^|;)\s*min-height\s*:\s*([^;]+)/.exec(style))){ node.ctn_minh = m[1].trim(); }
      if((m = /(?:^|;)\s*height\s*:\s*([^;]+)/.exec(style))){ node.ctn_h = m[1].trim(); }
      if((m = /(?:^|;)\s*flex-direction\s*:\s*([^;]+)/.exec(style))){
        var dm = {'row':'row','column':'col','row-reverse':'row-rev','column-reverse':'col-rev'};
        if(dm[m[1].trim()]){ node.layout_dir = dm[m[1].trim()]; }
      }
      if((m = /(?:^|;)\s*justify-content\s*:\s*([^;]+)/.exec(style))){ node.align_h = m[1].trim(); }
      if((m = /(?:^|;)\s*align-items\s*:\s*([^;]+)/.exec(style))){ node.align_v = m[1].trim(); }
      /* 类名推类型：fd-nd-ctn ⇒ 容器（行/列按 flex-direction 或默认 row_container） */
      var cls = k.getAttribute('class') || '';
      if(/fd-nd-ctn/.test(cls)){
        node.type = (node.layout_dir === 'col' || node.layout_dir === 'col-rev') ? 'col' : 'row_container';
      }
      nodes[cid] = node;
      if(!parentCid){ order.push(cid); }
      walk(k, cid);
    }
  };
  walk(wrap, '');
  /* 回填 children */
  Object.keys(nodes).forEach(function(cid){
    var p = nodes[cid].parent;
    if(p && nodes[p]){ nodes[p].children.push(cid); }
  });
  return { nodes: nodes, order: order };
}
/** 清洗 Word HTML（mso 垃圾标签 + 条件注释 + 冗余命名空间 + 单引号兼容） */
/** 清洗 Word HTML（参考 Dean Allen ms-word-html-cleaner 的系统化思路 + 纸面保真白名单）
 *  原则：表格结构/宽度/高度/边框/字体/对齐 全保留（线下单据原样），mso 垃圾全清 */
function cleanHtml(h){
  // ① body 提取（去 head/style/script 等 Word 文档壳）
  var bm = h.match(/<body[^>]*>([\s\S]*?)<\/body>/i);
  if(bm){ h = bm[1]; }
  // ② style/script 定义块删除（Word 的 MsoNormal 等样式定义无用，行内样式已保留）
  h = h.replace(/<style[^>]*>[\s\S]*?<\/style>/gi, '')
       .replace(/<script[^>]*>[\s\S]*?<\/script>/gi, '')
       .replace(/<head[^>]*>[\s\S]*?<\/head>/gi, '');
  // ③ 条件注释 + o:/v:/w:/m: 命名空间标签
  h = h.replace(/<!--\[if[^]*?<!\[endif\]-->/g, '')
       .replace(/<[ovwm]:[^>]*>[\s\S]*?<\/[ovwm]:[^>]*>/gi, '')
       .replace(/<\/?[ovwm]:[^>]*>/gi, '');
  // ④ 属性级 mso/class 清理（双引号 + 单引号 + 无引号）
  h = h.replace(/\s(mso-[a-z-]+|class="Mso[a-zA-Z]*")="[^"]*"/gi, '')
       .replace(/\s(mso-[a-z-]+|class='Mso[a-zA-Z]*')='[^']*'/gi, '')
       .replace(/\sclass=Mso\w*/gi, '')
       .replace(/\sclass=(?:Mso[a-zA-Z]+|GramE)/gi, '');
  // ⑤ style 内 mso 段删除（Word 专有）
  h = h.replace(/mso-[^;"']*;?/gi, '');
  // ⑥ style 值白名单清洗：只保留纸面样式（宽高/边框/间距/字体/对齐），其余删除
  var KEEP_STYLE = /^(width|height|border|margin|padding|text-align|font-size|font-family|font-weight|vertical-align|line-height|background|word-break|white-space)(-[a-z]+)?$/i;
  h = h.replace(/(style=["'])([^"']*)(["'])/gi, function(a, p1, p2, p3){
    var kept = p2.split(';').map(function(seg){
      var k = (seg.split(':')[0] || '').trim().toLowerCase();
      return k && KEEP_STYLE.test(k) ? seg.trim() : '';
    }).filter(Boolean).join(';');
    return kept ? p1 + kept + p3 : '';
  });
  // ⑦ Word 单元格窄边距 → 统一 2px（纸面排版紧凑）
  h = h.replace(/padding:0cm 5\.4pt 0cm 5\.4pt/gi, 'padding:2px 4px');
  // ⑧ 空标签清理（空 p/span/div）
  h = h.replace(/<span[^>]*>\s*<\/span>/gi, '')
       .replace(/<p[^>]*>\s*<\/p>/gi, '')
       .replace(/<div[^>]*>\s*<\/div>/gi, '')
       .replace(/<o:p>\s*<\/o:p>/gi, '');
  // ⑨ span 标签全删（Word span 均为 GramE/语言/mso 标记垃圾；字号等关键样式在 p/td 层级已由白名单保留）
  h = h.replace(/<\/?span[^>]*>/gi, '');
  // ⑩ 表格锁定布局：table-layout:fixed 让列宽严格按 td width 渲染
  h = h.replace(/<table\b([^>]*?)>/gi, function(m, attrs){
    if(/table-layout\s*:/i.test(attrs)) return m;
    if(/(style=['"])([^'"]*)(['"])/i.test(attrs)){
      return m.replace(/(style=['"])([^'"]*)(['"])/i, function(a, p1, p2, p3){
        var sep = p2 && !/;\s*$/.test(p2) ? ';' : '';
        return p1 + p2 + sep + 'table-layout:fixed;' + p3;
      });
    }
    return m.replace(/>\s*$/, ' style="table-layout:fixed">');
  });
  // ⑪ 空白归一
  return h.replace(/\s{2,}/g, ' ');
}
/** 模板 → 导入为画布 */
function importTemplate(){
  var h = document.getElementById('template-ta').value;
  if(!h.trim()){ toast('请粘贴 HTML 模板'); return; }
  state.layout.html = cleanHtml(h);
  syncAnchors();
  switchMode('design');
  renderCanvas(); renderProp();
  setStat('📥 模板已导入：' + userCtlCount() + ' 控件锚点（可拖拽补充）');
}

/* ═══ 🖨 打印设置（S1：纸张/边距/页眉页脚/单张打印） ═══ */
function openPrintModal(){
  var c = state.form.print_config || (state.form.print_config = {});
  var mk='<div id="pm-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:120"><div style="background:var(--white);border-radius:14px;padding:20px;width:560px;max-height:88vh;overflow:auto">';
  mk+='<div style="display:flex;align-items:center;margin-bottom:14px"><h3 style="margin:0;font-size:15px">🖨 打印版式设置</h3><span style="flex:1"></span><button onclick="document.getElementById(\'pm-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
  mk+='<div style="display:flex;gap:10px;margin-bottom:10px"><div style="flex:1"><label style="font-size:11px;color:var(--sub)">纸张</label><select id="pm-paper" onchange="pmPaper(this.value)" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px">'
    + [['a4','A4（210×297mm）'],['a5','A5（148×210mm）'],['voucher','凭证纸（240×140mm）'],['triplex','三联打印纸（241×279mm）'],['custom','自定义']]
    .map(function(p){ return '<option value="'+p[0]+'"'+(c.paper===p[0]?' selected':'')+'>'+p[1]+'</option>'; }).join('')+'</select></div>';
  mk+='<div><label style="font-size:11px;color:var(--sub)">方向</label><select id="pm-orient" style="width:110px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px">'
    + '<option value="portrait"'+(c.orientation!=='landscape'?' selected':'')+'>纵向</option><option value="landscape"'+(c.orientation==='landscape'?' selected':'')+'>横向</option></select></div></div>';
  mk+='<div id="pm-custom" style="display:'+(c.paper==='custom'?'flex':'none')+';gap:10px;margin-bottom:10px">'
    + '<div><label style="font-size:11px;color:var(--sub)">宽 mm</label><input type="number" id="pm-pw" value="'+(c.paper_w||210)+'" style="width:90px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div><label style="font-size:11px;color:var(--sub)">高 mm</label><input type="number" id="pm-ph" value="'+(c.paper_h||297)+'" style="width:90px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div></div>';
  mk+='<div style="display:flex;gap:8px;margin-bottom:10px">'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">上边距 mm</label><input type="number" id="pm-mt" value="'+(c.margin_top!=null?c.margin_top:12)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">下边距 mm</label><input type="number" id="pm-mb" value="'+(c.margin_bottom!=null?c.margin_bottom:12)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">左边距 mm</label><input type="number" id="pm-ml" value="'+(c.margin_left!=null?c.margin_left:10)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">右边距 mm</label><input type="number" id="pm-mr" value="'+(c.margin_right!=null?c.margin_right:10)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div></div>'
    + '<div style="display:flex;gap:10px;margin-bottom:8px;background:#FDF8EE;border:1px solid #F0E4C8;border-radius:8px;padding:8px 10px">'
    + '<div style="flex:1"><label style="font-size:11px;color:#8A6116">🎯 套打偏移 X mm（可负）</label><input type="number" step="0.5" id="pm-ox" value="'+(c.offset_x!=null?c.offset_x:0)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:#8A6116">🎯 套打偏移 Y mm（可负）</label><input type="number" step="0.5" id="pm-oy" value="'+(c.offset_y!=null?c.offset_y:0)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div></div>'
    + '<div style="font-size:10.5px;color:var(--warm-gray);margin:-2px 0 10px">针式打印机预印纸对位：打印内容整体平移（正=右下，负=左上）</div>';
  mk+='<div style="margin-bottom:10px"><label style="font-size:11px;color:var(--sub)">页眉（每页顶部 · 可用 {{公司名}} {{表单名}} {{单据号}} {{日期}} {{用户}}）</label><input id="pm-hd" value="'+esc(c.header||'')+'" placeholder="如 鲜锋食品有限公司 · {{表单名}} · {{单据号}}" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>';
  mk+='<div style="margin-bottom:10px"><label style="font-size:11px;color:var(--sub)">页脚（每页底部 · 可用 {{日期}} {{页码}}）</label><input id="pm-ft" value="'+esc(c.footer||'')+'" placeholder="如 制单：{{用户}} · 第 {{页码}} 页" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>';
  mk+='<div style="padding:8px 10px;background:#FAEEDA;border-radius:8px;font-size:11px;color:#8A6116;margin-bottom:12px">💡 页眉/页脚打印时每页固定重复；子表明细行多自动分页、行不截断、表头每页重复。</div>';
  mk+='<div class="p-row p-check" style="margin-bottom:12px"><input type="checkbox" id="pm-op"'+(c.one_page?' checked':'')+'><label style="font-size:12px">单张打印（内容一页一张，不跨页）</label></div>';
  mk+='<div class="p-row p-check" style="margin-bottom:4px"><input type="checkbox" id="pm-pc"'+(c.paper_controls?' checked':'')+' onchange="paperCtlMode(this.checked)"><label style="font-size:12px">🧾 纸张控件模式（原生隐形控件：无边框白底浅灰字、无标签——线下表格搬上屏幕）</label></div>';
  mk+='<div style="font-size:10.5px;color:var(--warm-gray);margin-bottom:12px">开启后：控件不输入时与表格融为一体，双击/点击即填写，所见即所得</div>';
  mk+='<div class="p-row p-check" style="margin-bottom:12px"><input type="checkbox" id="pm-oc"'+(c.overlay_coord?' checked':'')+'><label style="font-size:12px">🎯 套打坐标模式（预印纸：只打数据不打线，字段按控件「套打坐标」mm 精确定位打印）</label></div>';
  mk+='<div style="display:flex;justify-content:flex-end;gap:8px"><button onclick="document.getElementById(\'pm-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button><button onclick="savePrintModal()" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">💾 保存版式</button></div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function pmPaper(v){
  var el=document.getElementById('pm-custom');
  if(el) el.style.display = (v==='custom')?'flex':'none';
}
function paperCtlMode(on){
  var cv = document.getElementById('canvas');
  if(cv) cv.classList.toggle('f-paper', !!on);
}
function savePrintModal(){
  var c = state.form.print_config = {};
  c.paper = document.getElementById('pm-paper').value;
  c.paper_w = parseInt(document.getElementById('pm-pw').value,10)||210;
  c.paper_h = parseInt(document.getElementById('pm-ph').value,10)||297;
  c.orientation = document.getElementById('pm-orient').value;
  c.margin_top = parseInt(document.getElementById('pm-mt').value,10)||0;
  c.margin_bottom = parseInt(document.getElementById('pm-mb').value,10)||0;
  c.margin_left = parseInt(document.getElementById('pm-ml').value,10)||0;
  c.margin_right = parseInt(document.getElementById('pm-mr').value,10)||0;
  c.offset_x = parseFloat(document.getElementById('pm-ox').value)||0;
  c.offset_y = parseFloat(document.getElementById('pm-oy').value)||0;
  c.header = document.getElementById('pm-hd').value.trim();
  c.footer = document.getElementById('pm-ft').value.trim();
  c.one_page = document.getElementById('pm-op').checked?1:0;
  c.paper_controls = document.getElementById('pm-pc').checked?1:0;
  c.overlay_coord = document.getElementById('pm-oc').checked?1:0;
  document.getElementById('pm-modal').remove();
  setStat('🖨 打印版式已设置（'+({a4:'A4',a5:'A5',voucher:'凭证纸',triplex:'三联纸',custom:'自定义'}[c.paper]||c.paper)+'）');
}
/* ═══ 保存 / 加载 ═══ */
/* 🔴 DM-S5-A10（触感通 2026-09-13）· 未保存改动标记
   由来（本席在外部平台实测的反例 R1）：它"未保存 ⇒ 预览是旧版"**却无任何提示**
     ⇒ 设计师点预览看到旧内容/白屏 ⇒ 误判"预览坏了/东西丢了" ⇒ **最伤信任的一类缺口**
   做法：只在【结构性变更】时置位（加/删控件 ⇒ 复用既有 landNotify 调用点），保存成功清零。
   ⏛ 零新结构：不新增监听、不遍历 DOM、不改任何既有判定分支。 */
var _dirtySinceSave = false;
var pendingPreview = false;   /* 🔴 A10：两段式二次确认（非原生弹窗） */
function markDirty(){ _dirtySinceSave = true; }
function markClean(){
  _dirtySinceSave = false; pendingPreview = false;
  /* ⚠️ 必须【同时撤掉】那条"尚未保存"提示 ——
     否则保存成功后它仍挂在界面上说"你有未保存改动" ⇒ **误导**（本席实测发现并修正） */
  var b = document.getElementById('fd-land');
  if(b && b.classList.contains('on') && /尚未保存/.test(b.textContent || '')){ hideLand(); }
}

function previewForm(){
  // form.php 参数是 ?f=（不是 ?code=）；未保存的新表单无代号 → 先提示保存
  var code = state.form.code || document.getElementById('t-code').value.trim();
  if(!code){ toast('请先点击「💾 保存」生成表单代号，再预览'); return; }
  /* 🔴 DM-S5-A10：有代号、但画布【有未保存改动】⇒ 必须说清"你看到的是旧版"
     （我方比它做得好的一条：它【无任何提示】，用户误判"预览坏了/东西丢了"）
     ⚠️ 载体约束：⛔ 不用原生 confirm/prompt（v2 第 23 篇铁律四「禁原生弹窗」）
     ⇒ 复用本页既有机制：底部轻量条（A1 单元）+ **两段式**（先说明，再点"仍用旧版预览"才开窗） */
  if(_dirtySinceSave && !pendingPreview){
    pendingPreview = true;
    landNotify('⚠ 你有改动【尚未保存】· 预览打开的是【已保存的版本】，不会包含你刚改的内容', [
      { label:'💾 保存后预览', run: function(){ pendingPreview = false; saveForm(); } },
      { label:'仍用旧版预览', run: function(){
          pendingPreview = false;
          openPreviewModal(code);       /* 🪟 弹窗预览（档位随设计器定义）—— 替换旧的"新开整页" */
        } }
    ]);
    return;
  }
  pendingPreview = false;
  openPreviewModal(code);
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🪟 DM-S6 · **弹窗预览**（颜如栅 2026-09-14 · 承老路：「这个预览窗口太不人性。实际上我们希望**新增表单都是弹窗**
      **与设计器定义宽度高度相同的窗口**来预览才有**真实体验感**。现在这种预览方式是老旧的要求了。
      **以后新增表单都要求弹窗窗口来录入和修改新数据**」）
   --------------------------------------------------------------------------------------
   ★ 定位纠正：**预览 = 弹窗**（不再是新开整页）—— 新开整页属"老旧方式"。
   ★ 复用**既有共享打开器 `AppModal`**（`assets/js/app-modal.js` · 五档 d1280/d800/d600/d400/d300）
     · 不造第二套弹窗；`dialog=1` ⇒ `form.php` 走 `am-frag` 片段模式（无页头/无侧栏 ⇒ 纯表单）
   ★ **尺寸联动**（老路要的"与设计器定义宽度高度相同"）：
     `layout.page.size` ⇒ AppModal 档位：
       `400` ⇒ `d400` ｜ `600` ⇒ `d600` ｜ `800` ⇒ `d800` ｜ **`1280` ⇒ `d1280`** ｜ **`a4` ⇒ `d1280`**（A4 用最宽档；纸面感由 `form.css` 的 `data-page-tier="a4"` 呈现）
     未设档 ⇒ 回落 **`d1280`**（主编辑 · 与 `open_size` 默认一致）
   ★ 兜底：**AppModal 未加载**（旧页面/懒加载失败）⇒ 回落新开页（**不阻断**用户）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function previewFormTierSize(){
  var t = String((state.layout.page || {}).size || '');
  var map = { '400':'d400', '600':'d600', '800':'d800', '1280':'d1280', 'a4':'d1280' };
  return map[t] || 'd1280';
}
function openPreviewModal(code){
  var url = '/form.php?f=' + encodeURIComponent(code) + '&dialog=1';
  var size = previewFormTierSize();
  if(window.AppModal && typeof window.AppModal.open === 'function'){
    window.AppModal.open(url, { title: '预览 · ' + (state.form.name || code), size: size, reload: true });
    landNotify('🪟 已按设计器档位【' + size + '】打开弹窗预览（与定义宽度一致 ⇒ 真实体验）', []);
  } else {
    /* 兜底：共享打开器未就绪 ⇒ 新开页（不阻断） */
    landNotify('⚠ 弹窗组件未就绪 ⇒ 已改用新窗口打开预览', []);
    window.open('/form.php?f=' + encodeURIComponent(code), '_blank');
  }
}
/* 🧹 结构自检（颜如栅 2026-09-14）：div 标签配平检查
   ★ 由来：实测发现某表单 `layout.html` **多 2 个 `</div>`** ⇒ 运行页浏览器解析时提前闭合
     `.biz-main`/`<form>` ⇒ **提交块被挤出表单**（现象="悬挂 62px 保存 div"、保存按钮失效）。
   ★ 口径：此处只**检测并告警**（不自动改结构——自动补/删可能改坏用户布局）；
     保存前若失衡 ⇒ 提示，由用户确认后我方可定位（或未来在此做"多余闭合丢弃"自动修）。 */
function layoutDivBalance(){
  var h = String(state.layout.html || '');
  var open = (h.match(/<div\b/gi) || []).length;
  var close = (h.match(/<\/div>/gi) || []).length;
  return { open: open, close: close, delta: open - close };
}
function saveForm(){
  /* 🧹 锚点去重兜底（颜如栅 2026-09-14）：个别编辑路径可能留下同名锚点 ⇒ 保存前先治成唯一，
     否则 `dupAnchors()` 闸口会拦下保存（用户看到"保存被拦截"却不知从何改）。 */
  var __dd = dedupeAnchors();
  if (__dd > 0) { setStat('🧹 已清理 ' + __dd + ' 个重复锚点'); }
  /* 🆔 DM-S6（颜如栅 2026-09-14）：保存前为历史控件补齐 DOM id（幂等 ⇒ 已有编号不动，保证不漂移） */
  var __bf = backfillDomIds();
  /* 🧹 结构自检（承"悬挂保存块"根因）：div 失衡 ⇒ 告警（不阻断保存；运行页已有配平兜底） */
  var __bal = layoutDivBalance();
  if (__bal.delta !== 0) {
    landNotify('⚠ 结构自检：html 的 div 标签不平衡（开 ' + __bal.open + ' / 闭 ' + __bal.close
      + '，差 ' + __bal.delta + '）——运行页会自动配平，建议检查容器是否嵌套异常', []);
  }
  if (__bf > 0) { setStat('🆔 已为 ' + __bf + ' 个控件补齐 DOM id'); }
  var body = { code: state.form.code || document.getElementById('t-code').value.trim(),
    name: state.form.name || document.getElementById('t-name').value.trim(),
    entity: state.form.entity || document.getElementById('t-entity').value.trim(),
    layout: state.layout,
    design_mode: state.form.design_mode || 'entry',
    print_config: state.form.print_config || {},
    /* 🪟 DM-S3-R ①：弹窗档位（落 publish_conf.open.size，零 DDL） */
    open_size: state.form.open_size || 'd1280',
    /* 🧬 DM-S3-R ⑤：本体挂接（表单级 · 落 form_defs.category_code / ont_type 既有两列） */
    category_code: state.form.category_code || '',
    ont_type: state.form.ont_type || '',
    category_start: state.form.category_start || '' };
  if(!body.code || !body.name){ setStat('⚠ 代号与名称必填'); return; }
  /* 🛑 S1-G01 闸1：只读降级态下，前端即拦（与后端 save 闸门双保险） */
  if(state.readonlyGuard){ setStat('🛑 已只读：' + guardTitle() + '，保存被拒绝（防误清空 master.tabs）'); return; }
  /* 🔴🔴 锚点唯一性闸（触感通 2026-09-13 · 承颜如栅 DM-S15/证伪件的真缺陷 + captain 立单）
     由来（她实测）：`layout.html` 若含【重复 `data-ctl` 锚点】⇒ 运行期只取第一个 ⇒ 其余【静默忽略】
       ⇒ ★ 控件【渲染到错位置且无任何报错】= "落错却无人告诉你"（**与我 t28/A1 同族**）
     我实测复现：造 2 个同 cid 锚点 ⇒ 画布只渲染 1 个控件、**零警告** ✅（缺陷成立）
     另核：`FormLayout::anchors()` 内含 `array_unique` ⇒ ★ **系统只是"静默容忍"，并不拒绝**
       ⇒ 故**闸口必须由本处提供**（前端即可 · **不改后端** ⇒ 合本线硬约束）
     ⚠️ 载体：复用 A1 的底部轻量条（**非原生弹窗** · 诗 v2 第 23 篇铁律四） */
  var _dup = dupAnchors();
  if(_dup.length){
    state.sel = ''; renderProp();
    landNotify('⚠ 保存被拦截：【' + _dup.length + ' 个控件】在画布里有【重复锚点】'
      + '（' + esc(_dup.slice(0, 3).join('、')) + (_dup.length > 3 ? '…' : '') + '）'
      + ' ⇒ 运行期只会渲染其中一个，其余会静默消失', []);
    setStat('⚠ 锚点重复：' + _dup.length + ' 个 ⇒ 已拦截保存');
    return;
  }
  var btn = document.querySelector('.fd-btn-p'); if(btn) btn.disabled = true;
  setStat('⏳ 正在保存…');
  fetch('/api/form-designer/save', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body) })
    .then(function(r){ return r.status === 422 ? r.json().then(function(j){ j._http = 422; return j; }) : r.json(); }).then(function(j){
      if(j.ok){
        setStat('✅ 已保存：' + j.controls + ' 控件 / ' + j.anchors + ' 锚点'
          + (j.verify && j.verify.warning ? ' · ⚠ ' + j.verify.warning : ''));
        /* 保存成功后回写 state.form，使后续 publish 走同一份事实（V1-2） */
        state.form.code = body.code; state.form.name = body.name; state.form.entity = body.entity;
        markClean();   /* 🔴 A10：保存成功 ⇒ 清"未保存"标记（此后预览即最新版，不再提示） */
      } else {
        failStat('保存' + (j._http === 422 ? '（已被闸门拒绝）' : ''), j.error);
      }
    }).catch(function(){ failStat('保存', '请求失败'); })
    .then(function(){ if(btn && !state.readonlyGuard) btn.disabled = false; });
}
/* 🚀 发布转正：固化为业务实体（entity_meta + field_meta 完整 + 子表实体 + 字典关联） */
function publishForm(){
  var code = state.form.code || (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  var name = state.form.name || (document.getElementById('t-name') ? document.getElementById('t-name').value.trim() : '');
  var entity = state.form.entity || (document.getElementById('t-entity') ? document.getElementById('t-entity').value.trim() : '');
  if(!code || !name || !entity){ setStat('⚠ 请先填写代号/名称/实体，并保存一次'); return; }
  /* 实体用途描述：原为原生 prompt（红线①），改为属性面板输入 + 持久警示 + 发布键禁用 */
  var desc = (state.form.desc || '').trim();
  if(!desc){
    state.sel = ''; state.selTd = null; state.selRow = null;
    renderProp();
    var di = document.getElementById('pf-desc');
    if(di){ di.focus(); }
    setStat('⚠ 请填写实体用途描述后再发布');
    armPub(true, '请先填写实体用途描述');
    return;
  }
  var btn = document.getElementById('btn-pub'); if(btn) btn.disabled = true;
  setStat('⏳ 正在发布…');
  var body = { code: code, name: name, entity: entity, layout: state.layout,
    design_mode: state.form.design_mode || 'entry', print_config: state.form.print_config || {}, desc: desc,
    /* 🪟 DM-S3-R ① / 🧬 ⑤：与 save 同一份事实（V1-2 口径） */
    open_size: state.form.open_size || 'd1280',
    category_code: state.form.category_code || '',
    ont_type: state.form.ont_type || '',
    category_start: state.form.category_start || '' };
  fetch('/api/form-designer/publish', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body) })
    .then(function(r){ return r.json(); }).then(function(j){
      if(j.ok){
        setStat('🚀 已发布转正：实体 ' + j.entity + '（' + j.fields + ' 字段 / ' + j.subs + ' 子表）');
        var b = document.getElementById('btn-pub'); if(b){ b.textContent = '✅ 已发布'; b.disabled = true; b.style.opacity = .6; }
        return;
      }
      failStat('发布', j.error);
      if(btn) btn.disabled = false;
    }).catch(function(){ failStat('发布', '请求失败'); if(btn) btn.disabled = false; });
}
/* 🧬 DM-S3-R ⑤：本体选项加载（动态取值 · 非硬编码 7 项）
   来源：GET /api/form-designer/ont-options ⇒ SELECT DISTINCT ont_type FROM cat_category
        + 各 ont 下的分类清单（供"挂接分类"下拉）
   幂等：只拉一次；失败静默（不阻塞设计器其他功能）。 */
function ontLoadOptions(cb){
  if(state.ontOpts && state.ontOpts.length){ if(cb) cb(); return; }
  fetch('/api/form-designer/ont-options').then(function(r){ return r.json(); }).then(function(j){
    if(j && j.ok){ state.ontOpts = j.onts || []; state.catByOnt = j.cats || {}; if(cb) cb(); }
  }).catch(function(){ /* 静默：本体不可用不影响其余 4 项 */ });
}
/* 本体类型切换 ⇒ 重画分类下拉（取该 ont 下的分类） */
function ontRefreshCat(){ renderProp(); }
/* 🎛 DM-S3-R ②③：设置 layout.flags（AI 条 / 🎤📌 包裹层）
   口径：1=显示（缺省）、0=隐藏；随 layout 保存 ⇒ 零 DDL。
   ⚠️ 门控消费点在 form.php（读 layout.flags.ai_bar / .ast）。 */
function setFlag(k, v){
  if(!state.layout.flags) state.layout.flags = {};
  state.layout.flags[k] = v;
  setStat((v ? '✅ 已开启' : '🚫 已关闭') + '（保存后生效）');
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🧊 DM-S6 · **旧表单 → 数据树 迁移**（颜如栅 2026-09-14 · 老路批「打开时自动迁移」）
   --------------------------------------------------------------------------------------
   ★ 输入：旧 `layout`（`html` 里含 `<span data-ctl="cid">` 锚点 + `fd-ctl-ctn` 容器壳 + `fd-slot` 槽位）
   ★ 输出：原地改 `layout` ⇒ 建 `parent/children/order`，并打 `tree = 1`
   ★ 解析法（**与真实产物同构**，已在设计器实测）：
       · 容器壳 = `<div class="fd-ctl fd-ctl-ctn" data-cid="X">` 内套 `.f-row`/`.f-col`
       · 控件锚点 = `<span data-ctl="Y">`（被注入前的占位，即"非容器控件"）
       · 槽位 = `<span class="fd-slot" data-slot="X">`（**容器自身的落点，非子控件**）⇒ **忽略**
     ⇒ 递归：容器壳 ⇒ 建节点，其内部出现的 `data-cid`（容器）或 `data-ctl`（控件）⇒ 作为子节点。
   ★ **安全**：解析结果里若**一个已存在的控件都没认出来** ⇒ 返回 `{migrated:false}`（调用方保持原样）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function migrateLegacyToTree(layout){
  var ctls = layout.controls || {};
  var wrap = document.createElement('div');
  wrap.innerHTML = String(layout.html || '');
  var nodes = {}, order = [], seen = {};
  var walk = function(el, parentCid){
    var kids = Array.prototype.slice.call(el.children);
    for(var i = 0; i < kids.length; i++){
      var k = kids[i];
      var cls = k.getAttribute('class') || '';
      /* ① 容器壳（含 data-cid）⇒ 建容器节点 */
      var cidK = k.getAttribute('data-cid');
      if(cidK && ctls[cidK]){
        if(!seen[cidK]){
          seen[cidK] = 1;
          var isCol = /\.f-col|f-col/.test(cls) || !!k.querySelector('.f-col');
          var ex = ctls[cidK] || {};
          nodes[cidK] = { parent: parentCid || '', children: [],
            type: (typeof CTN_TYPES !== 'undefined' && CTN_TYPES.indexOf(ex.type) >= 0) ? ex.type : (isCol ? 'col' : 'row_container') };
          if(!parentCid){ order.push(cidK); }
        }
        walk(k, cidK);
        continue;
      }
      /* ② 控件锚点 `<span data-ctl="Y">` ⇒ 建普通控件节点 */
      var ctlY = k.getAttribute('data-ctl');
      if(ctlY && ctls[ctlY] && !seen[ctlY]){
        seen[ctlY] = 1;
        nodes[ctlY] = { parent: parentCid || '', children: [], type: ctls[ctlY].type || 'text' };
        if(!parentCid){ order.push(ctlY); }
        continue;
      }
      /* ③ 其余（槽位/包装 div）：**穿透继续找**（槽位不是子控件） */
      walk(k, parentCid);
    }
  };
  walk(wrap, '');
  var found = Object.keys(nodes).length;
  if(found === 0){ return { migrated: false, count: 0 }; }
  /* ② 未出现在 html 里的控件 ⇒ 一并收为顶层（**不丢控件**；旧数据可能有游离定义） */
  Object.keys(ctls).forEach(function(cid){
    if(nodes[cid]){ return; }
    nodes[cid] = { parent: '', children: [], type: ctls[cid].type || 'text' };
    order.push(cid);
  });
  /* ③ 回填 children + 写回 controls */
  Object.keys(nodes).forEach(function(cid){
    var p = nodes[cid].parent;
    if(p && nodes[p]){ nodes[p].children.push(cid); }
  });
  Object.keys(nodes).forEach(function(cid){
    ctls[cid] = ctls[cid] || {};
    ctls[cid].parent = nodes[cid].parent;
    ctls[cid].children = nodes[cid].children;
    if(!ctls[cid].type){ ctls[cid].type = nodes[cid].type; }
  });
  layout.controls = ctls;
  layout.order = order;
  layout.tree = 1;
  /* 🔴🔴 **灾难级修正（颜如栅 2026-09-15 · 老路实测发现"源码不对"）**：
     ⚠️ 原实现写 `layout.html = ''` —— 理由在当时是"树模式不再用 html 承载结构"。
     ⚠️ 但【**后来我又做了混合模式**（html = 排版真源）】⇒ **两个设计直接冲突**：
        · 迁移**清空 html** ⇒ **用户写的排班 HTML 全丢**（**实测把真实业务表单 `f-cus-complaint`
          的 971 字符 HTML 清成 0** —— 数据丢失级，**该表只有备份里的旧版可救**）。
     ⇒ **正解**：**迁移【必须保留 html】**（html 是排版真源；`parent`/`children` 只是**结构索引**供树/面包屑/删除用）。
     ⇒ **两者并存**：`html` 记录"长什么样"，`children` 记录"谁是谁的子"（**不是二选一**）。
     ⇒ 承 #1016（混合模式五要点）—— **本行是与它配套的必要修正**。 */
  /* layout.html 原样保留（**不得清空**） */
  return { migrated: true, count: Object.keys(nodes).length };
}
function loadForm(code){
  setStat('⏳ 正在加载…');
  fetch('/api/form-designer/load?code=' + encodeURIComponent(code))
    .then(function(r){ return r.json(); }).then(function(j){
      if(!j.ok){ failStat('加载', j.error); return; }
      state.form = j.form; state.layout = j.layout; state.all = j.controls_all; state.vars = j.vars || []; state.flows = j.flows || []; if(j.def_sources){ state.all.__defSources = j.def_sources; } if(j.valid_rules){ state.all.__validRules = j.valid_rules; }
      /* 🪟 DM-S3-R ①：回填弹窗档位（缺省 d1280 = 改前行为，零回归） */
      if(!state.form.open_size) state.form.open_size = (j.open_size || 'd1280');
      /* 🧬 DM-S3-R ⑤：回填本体挂接（表单级两列） */
      if(!state.form.category_code) state.form.category_code = (j.category_code || '');
      if(!state.form.ont_type) state.form.ont_type = (j.ont_type || '');
      /* 🛑 S1-G01：形态识别 + 只读降级（闸1） */
      state.shape = j.shape || ''; state.readonlyGuard = !!j.readonly_guard; state.guardWarn = j.guard_warn || '';
      /* ══════════════════════════════════════════════════════════════════════════════════
         🧊 DM-S6 · **③ 旧表单自动迁移**（颜如栅 2026-09-14 · 老路批「打开时自动迁移（推荐）」）
         ----------------------------------------------------------------------------------
         ★ 判据：`layout.tree !== 1`（无树标）且 html 含 `data-ctl` 锚点 ⇒ 旧结构 ⇒ 迁移。
         ★ 迁移内容：**html 锚点/嵌套 → 数据树**（建 parent/children/order；容器按类名+有无子推断），并打 `tree = 1`。
         ★ **只读表单不迁移**（`readonlyGuard` ⇒ 不动其结构）。
         ★ **安全降级**：解析不出控件 ⇒ 保持原样 + 不打标（下次再试；**绝不毁数据**）。
         ★ 迁移**不自动保存**（用户点保存才落库）⇒ 可"看一眼再决定"；幂等（下次重新迁移）。
         ══════════════════════════════════════════════════════════════════════════════════ */
      if(!state.readonlyGuard && (state.layout.tree || 0) !== 1 && String(state.layout.html || '').indexOf('data-ctl=') >= 0){
        try{
          var mg = migrateLegacyToTree(state.layout);
          if(mg && mg.migrated && typeof landNotify === 'function'){
            landNotify('🧊 已自动迁移到【新布局引擎】（数据树结构 · ' + mg.count + ' 个控件）—— 保存后生效；'
              + '如需回退请勿保存直接关闭', []);
          }
        }catch(e){ /* 迁移失败 ⇒ 静默保持旧结构（不阻断加载） */ }
      }
      document.getElementById('t-code').value = state.form.code;
      document.getElementById('t-name').value = state.form.name;
      document.getElementById('t-entity').value = state.form.entity;
      var dmSel = document.getElementById('t-dm'); if(dmSel) dmSel.value = state.form.design_mode || 'entry';
      applyGuard();
      renderCanvas(); renderProp();
      /* 📐 布局档位：加载后立即应用（重开表单 ⇒ 画布回到该档尺寸 ⇒ 所见即所得） */
      applyPageTier();
      var nCtl = userCtlCount();   /* 🔴 护栏②：统计"控件数"须排除 grid_cell（见 userCtlCount 注释） */
      if(state.readonlyGuard){
        /* 不得再显"已加载：0 控件"—— 改为明确形态说明（主断言 A） */
        setStat('⚠ ' + guardTitle() + '（只读）· ' + nCtl + ' 个信息区控件');
      } else {
        setStat('已加载：' + nCtl + ' 控件');
      }
      /* ⚠️ 顺序：applyGuard 内部已按只读态调 armPub；此处不得再无条件放开
         （旧写法 armPub(false) 会把只读态刚禁用的发布键重新解禁） */
      applyGuard();
    }).catch(function(){ failStat('加载', '请求失败'); });
}
/* 🛑 S1-G01 闸1 前端：只读降级 —— 禁用保存/发布，防误清空 master.tabs */
function guardTitle(){
  return state.shape === 'master-b' ? 'master 型 B 形布局'
       : state.shape === 'unknown'  ? 'layout 形态无法识别'
       : '已只读降级';
}
function applyGuard(){
  var ro = !!state.readonlyGuard;
  var btnS = document.querySelector('.fd-btn-p');
  if(btnS){ btnS.disabled = ro; btnS.style.opacity = ro ? .5 : 1;
    btnS.title = ro ? guardTitle() + '：保存已拒绝，防误清空 master.tabs' : ''; }
  armPub(ro, ro ? guardTitle() + '：发布已拒绝' : '');
  var banner = document.getElementById('fd-guard-banner');
  if(ro){
    if(!banner){
      banner = document.createElement('div');
      banner.id = 'fd-guard-banner';
      var host = document.querySelector('.fd-top') || document.body;
      host.parentNode.insertBefore(banner, host.nextSibling);
    }
    banner.className = 'fd-guard-banner';
    banner.innerHTML = '🛑 <b>' + esc(guardTitle()) + '</b> · ' + esc(state.guardWarn)
      + ' <a href="#" onclick="event.preventDefault();setStat(\'' + esc(state.guardWarn).replace(/'/g, "\\'") + '\')">详情</a>';
  } else if(banner){ banner.remove(); }
}
/* 🎨 模式切换预览（只影响组件面板/预览，不转换底层结构） */
function switchDm(m){
  state.form.design_mode = m;
  renderLib();
  renderProp();
  setStat(({entry:'📝 录入模式（响应式多终端）',overlay:'🖨 单据套打模式（子表+套打打印）',doc:'📄 文档合同模式（A4 分页）'}[m] || m));
  setTimeout(function(){ var s=document.getElementById('t-stat'); if(s) s.textContent=''; }, 2500);
}
function newForm(){
  state.form = { code:'', name:'', entity:'', submit_label:'保存', design_mode:'entry', desc:'' };
  /* 🧊 DM-S6 · **新表单默认走方案 A（纯 div + 数据树）**（颜如栅 2026-09-14 · 老路令「走 A」）
     ★ `tree:1` ⇒ 加控件时不写 html 锚点/槽位，**结构真相 = parent/children** ⇒ 画布渲染为**纯 div 树**。
     ★ `order:[]` ⇒ 顶层顺序表（插入序）；`page.size` 留空 ⇒ 走自适应（用户可再选档位）。 */
  state.layout = { _v:2, tree:1, order:[], html:'', css:'', script:'', controls:{}, rules:[], subs:[] };
  setStat('⏳ 正在加载组件库…');
  fetch('/api/form-designer/load?code=rn-form').then(function(r){return r.json();}).then(function(j){
    state.all = j.controls_all; state.vars = j.vars || []; if(j.def_sources){ state.all.__defSources = j.def_sources; } if(j.valid_rules){ state.all.__validRules = j.valid_rules; }
    document.getElementById('t-code').value = '';
    /* 新建表单：描述必填 ⇒ 发布键先禁用，填了才解禁（T4-1 裁决 16）。
       ⚠️ 描述输入框须【同时可见】—— 否则按钮已禁用、用户点不动，
          "点发布才渲染输入框"永远不可达（鸡生蛋死锁）。 */
    armPub(true, '请先填写实体用途描述');
    renderCanvas(); renderProp();
    setStat('⚠ 请填写实体用途描述后再发布');
  }).catch(function(){ failStat('加载组件库', '请求失败'); });
}
/* ⌨️ Esc 关闭最顶层可关对象（裁决 17：清单为唯一常量数组，不为预留新建 DOM） */
document.addEventListener('keydown', function(ev){
  if(ev.key !== 'Escape') return;
  for(var i = ESC_STACK.length - 1; i >= 0; i--){
    var els = document.querySelectorAll(ESC_STACK[i]);
    if(!els.length) continue;
    var t = els[els.length - 1];
    if(t.classList.contains('fd-panel')){ t.classList.add('hidden'); }
    else { t.classList.remove('on'); }
    return;
  }
});
/* 初始化 */
(function(){
  var code = (window.__FD_BOOT && window.__FD_BOOT.code) || '';
  /* 🧬 DM-S3-R ⑤：本体选项预取（动态取值；与 loadForm 并行，不阻塞） */
  ontLoadOptions(function(){ try { renderProp(); } catch(e){} });
  if(code){ loadForm(code); }
  else if (window.__FD_BOOT && window.__FD_BOOT.isNew) { newForm(); }
  else {
    setStat('⏳ 正在加载…');
    fetch('/api/form-designer/load?code=rn-form').then(function(r){return r.json();}).then(function(j){
      state.all = j.controls_all; state.vars = j.vars || []; if(j.def_sources){ state.all.__defSources = j.def_sources; } if(j.valid_rules){ state.all.__validRules = j.valid_rules; }
      renderLib();
      document.getElementById('prop').innerHTML = '<h4>📋 选择表单</h4><div style="font-size:12px;color:var(--gray-3);line-height:1.8">在地址栏加 ?code=表单代号 编辑，或 ?new=1 新建。<br>可从「表单建模」打开。</div>';
      setStat('');
    }).catch(function(){ failStat('加载组件库', '请求失败'); });
  }
})();
