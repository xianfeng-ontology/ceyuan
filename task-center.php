<?php
/**
 * 任务中心 · 「今天」面（P0 第一刀的前端，2026-12-03）
 * ============================================================================
 * 产品架构 v1 §五「客户端产品骨架」：首屏只放三类 ——
 *   ① 要我做决定的事（wait_confirm）  ② 今天必须完成的事（open/doing）  ③ 已经坏了的事（failed）
 * 不放在首屏的：报表、图表、统计（员工打开工作面是为了"处理"，不是为了"看"）。
 *
 * 数据/写入全部走 API（页面不碰库）：
 *   GET  /api/task/mine?status=      GET /api/task/get?id=
 *   POST /api/task/confirm           POST /api/task/status
 */
session_start();
require_once __DIR__ . '/core/Database.php';
$me = $_SESSION['portal_user'] ?? null;
if (is_string($me)) { $me = ['username' => $me]; }
if (!$me) { header('Location: /login'); exit; }
$user = (string)($me['username'] ?? '');
$isAdmin = in_array((string)($me['role'] ?? ''), ['admin', 'developer'], true);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>任务中心 · 今天 · 策元</title>
<style>
  :root{--bg:#f6f7fb;--card:#fff;--line:#e5e7eb;--ink:#1f2937;--mut:#6b7280;--blue:#2563eb;--red:#dc2626;--amber:#d97706;--green:#059669}
  *{box-sizing:border-box}
  body{margin:0;font:14px/1.6 -apple-system,"Microsoft YaHei",sans-serif;background:var(--bg);color:var(--ink)}
  .head{padding:14px 20px;background:var(--card);border-bottom:1px solid var(--line);display:flex;align-items:center;gap:12px;flex-wrap:wrap}
  .head h1{font-size:16px;margin:0}
  .head .sub{color:var(--mut);font-size:12px}
  .grow{flex:1}
  .btn{padding:5px 12px;border:1px solid var(--blue);background:var(--blue);color:#fff;border-radius:6px;cursor:pointer;font-size:12px}
  .btn.ghost{background:#fff;color:var(--blue)}
  .btn:disabled{opacity:.5;cursor:not-allowed}
  .wrap{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;padding:16px 20px}
  @media(max-width:1100px){.wrap{grid-template-columns:1fr}}
  .col{background:var(--card);border:1px solid var(--line);border-radius:8px;overflow:hidden;display:flex;flex-direction:column;min-height:220px}
  .col h2{font-size:13px;margin:0;padding:10px 14px;background:#f9fafb;border-bottom:1px solid #eef0f4;color:#374151;display:flex;justify-content:space-between}
  .col h2 .n{color:var(--mut);font-weight:400}
  .list{padding:8px;display:flex;flex-direction:column;gap:8px;overflow:auto;max-height:62vh}
  .item{border:1px solid var(--line);border-radius:8px;padding:10px 12px;cursor:pointer;background:#fff}
  .item:hover{border-color:#c7d2fe;box-shadow:0 1px 3px rgba(37,99,235,.08)}
  .item .t{font-weight:600;margin-bottom:4px}
  .item .m{color:var(--mut);font-size:12px;display:flex;gap:10px;flex-wrap:wrap}
  .tag{display:inline-block;padding:1px 7px;border-radius:10px;font-size:11px;border:1px solid var(--line);color:var(--mut)}
  .tag.wait{color:var(--amber);border-color:#fde68a;background:#fffbeb}
  .tag.doing{color:var(--blue);border-color:#bfdbfe;background:#eff6ff}
  .tag.fail{color:var(--red);border-color:#fecaca;background:#fef2f2}
  .empty{color:#9ca3af;font-size:12px;padding:18px;text-align:center}
  .drawer{position:fixed;right:0;top:0;bottom:0;width:460px;max-width:92vw;background:#fff;border-left:1px solid var(--line);transform:translateX(100%);transition:.2s;display:flex;flex-direction:column;box-shadow:-4px 0 16px rgba(0,0,0,.06)}
  .drawer.show{transform:none}
  .drawer .dh{padding:12px 16px;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:8px}
  .drawer .db{padding:14px 16px;overflow:auto;flex:1}
  .kv{display:grid;grid-template-columns:96px 1fr;gap:6px 10px;font-size:13px}
  .kv .k{color:var(--mut)}
  .sec{margin-top:14px;font-size:12px;color:var(--mut);border-top:1px dashed var(--line);padding-top:10px}
  .toast{position:fixed;right:16px;bottom:16px;background:#111827;color:#fff;padding:8px 14px;border-radius:6px;opacity:0;transition:.2s;z-index:99}
  .toast.show{opacity:1}
  .badge{font-size:11px;color:var(--mut)}
</style>
</head>
<body>
<div class="head">
  <h1>任务中心 · 今天</h1>
  <span class="sub"><?= htmlspecialchars($user) ?> · 只做三件事：要你拍板的 / 今天必办的 / 已经坏了的</span>
  <span class="grow"></span>
  <button class="btn ghost" onclick="loadAll()">刷新</button>
  <button class="btn ghost" onclick="newTask()">+ 新建任务</button>
</div>

<div class="wrap">
  <div class="col"><h2>待我确认 <span class="n" id="n-wait">0</span></h2><div class="list" id="col-wait"></div></div>
  <div class="col"><h2>今天必办 <span class="n" id="n-open">0</span></h2><div class="list" id="col-open"></div></div>
  <div class="col"><h2>异常 <span class="n" id="n-fail">0</span></h2><div class="list" id="col-fail"></div></div>
</div>

<div class="drawer" id="drawer">
  <div class="dh"><strong id="d-title">详情</strong><span class="grow"></span>
    <button class="btn ghost" onclick="closeDrawer()">关闭</button></div>
  <div class="db" id="d-body"></div>
</div>
<div class="toast" id="toast"></div>

<script>
const USER = <?= json_encode($user, JSON_UNESCAPED_UNICODE) ?>;
const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
let curTask = null;
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function toast(m, bad){ const t=document.getElementById('toast'); t.textContent=m; t.style.background=bad?'#dc2626':'#111827'; t.classList.add('show'); setTimeout(()=>t.classList.remove('show'),2200); }
async function api(url, opt){ const r=await fetch(url, opt); let j=null; try{ j=await r.json(); }catch(e){} return j||{ok:false,error:'响应不是 JSON'}; }

async function loadAll(){
  for (const st of ['wait_confirm','open','doing','failed']) {
    const j = await api('/api/task/mine?status=' + st + '&limit=50');
    if (j.ok) cache[st] = j.tasks || [];
  }
  render();
}
const cache = {wait_confirm:[], open:[], doing:[], failed:[]};
function itemHtml(t){
  const tag = t.status==='wait_confirm' ? '<span class="tag wait">待确认</span>'
            : t.status==='failed' ? '<span class="tag fail">失败</span>'
            : '<span class="tag doing">' + esc(t.status) + '</span>';
  return `<div class="item" onclick="openTask('${esc(t.task_id)}')">
    <div class="t">${esc(t.title)}</div>
    <div class="m">${tag}<span>${esc(t.kind||'')}</span>${t.biz_no?'<span>'+esc(t.biz_no)+'</span>':''}<span>${esc((t.created_at||'').slice(5,16))}</span></div>
  </div>`;
}
function render(){
  const wait = cache.wait_confirm || [];
  const open = [].concat(cache.open||[], cache.doing||[]);
  const fail = cache.failed || [];
  const put = (id, arr, nid) => {
    const box = document.getElementById(id);
    box.innerHTML = arr.length ? arr.map(itemHtml).join('') : '<div class="empty">没有</div>';
    document.getElementById(nid).textContent = arr.length;
  };
  put('col-wait', wait, 'n-wait');
  put('col-open', open, 'n-open');
  put('col-fail', fail, 'n-fail');
}
async function openTask(id){
  const j = await api('/api/task/get?id=' + encodeURIComponent(id));
  if (!j.ok) { toast(j.error||'读取失败', true); return; }
  curTask = j.task;
  document.getElementById('d-title').textContent = j.task.title || '任务';
  const arts = (j.artifacts||[]).map(a=>`<div class="kv"><span class="k">${esc(a.kind)}</span><span>${esc(a.ref)}</span></div>`).join('') || '<div class="badge">无产物</div>';
  const confs = (j.confirms||[]).map(c=>`<div class="kv"><span class="k">${esc(c.user_name)}</span><span>${esc(c.decision)} ${esc(c.comment||'')} <span class="badge">${esc((c.ts||'').slice(5,16))}</span></span></div>`).join('') || '<div class="badge">未确认</div>';
  document.getElementById('d-body').innerHTML = `
    <div class="kv">
      <span class="k">状态</span><span>${esc(j.task.status)}</span>
      <span class="k">类型</span><span>${esc(j.task.kind)}</span>
      <span class="k">单据</span><span>${esc(j.task.biz_type||'')} ${esc(j.task.biz_no||'')}</span>
      <span class="k">负责人</span><span>${esc(j.task.owner||'')}</span>
      <span class="k">创建</span><span>${esc(j.task.created_at||'')}</span>
      <span class="k">trace</span><span class="badge">${esc(j.task.trace_id||'')}</span>
    </div>
    <div class="sec">产物（${(j.artifacts||[]).length}）</div>${arts}
    <div class="sec">确认记录（${(j.confirms||[]).length}）</div>${confs}
    <div class="sec">操作</div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px">
      <button class="btn" onclick="doConfirm('accept')">确认通过</button>
      <button class="btn ghost" onclick="doConfirm('reject')">驳回</button>
      <button class="btn ghost" onclick="doStatus('doing')">开始处理</button>
      <button class="btn ghost" onclick="doStatus('wait_confirm')">提交待确认</button>
    </div>`;
  document.getElementById('drawer').classList.add('show');
}
function closeDrawer(){ document.getElementById('drawer').classList.remove('show'); }
async function doConfirm(decision){
  if (!curTask) return;
  const comment = decision==='reject' ? (prompt('驳回原因：')||'') : (prompt('确认意见（可空）：')||'');
  const j = await api('/api/task/confirm', {method:'POST',headers:{'Content-Type':'application/json'},
    body: JSON.stringify({task_id:curTask.task_id, decision, comment, idem_key:'ui-'+curTask.task_id+'-'+decision})});
  if (j.ok) { toast('已' + (decision==='accept'?'确认':'驳回')); closeDrawer(); loadAll(); }
  else toast(j.error||'操作失败', true);
}
async function doStatus(to){
  if (!curTask) return;
  const j = await api('/api/task/status', {method:'POST',headers:{'Content-Type':'application/json'},
    body: JSON.stringify({id:curTask.task_id, to, idem_key:'ui-'+curTask.task_id+'-'+to})});
  if (j.ok) { toast('已切换到 ' + to); closeDrawer(); loadAll(); }
  else toast(j.error||'操作失败', true);
}
async function newTask(){
  const title = prompt('任务标题：'); if (!title) return;
  const j = await api('/api/task/create', {method:'POST',headers:{'Content-Type':'application/json'},
    body: JSON.stringify({kind:'manual', title, owner:USER})});
  if (j.ok) { toast('已创建'); loadAll(); } else toast(j.error||'创建失败', true);
}
loadAll();
</script>
</body>
</html>
