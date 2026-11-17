<?php
/* 📖 术语中心（T1–T5）：认证/冲突/词元/统计
   铁律：未认证术语不当权威；冲突须人裁决；词元只读、只显示一次。 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>📖 术语中心</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}.wrap{max-width:1100px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:8px}
.tile{background:#f7f6f2;border-radius:10px;padding:10px;text-align:center}.tile b{font-size:17px;display:block}.tile span{font-size:11px;color:#8a8880}
table{width:100%;border-collapse:collapse;font-size:12px}td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
.btn{padding:5px 10px;background:#0f6e56;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:11px}
.btn2{padding:5px 10px;background:#fff;color:#2c2c2a;border:1px solid #d9d6cc;border-radius:8px;cursor:pointer;font-size:11px}
input,select{border:1px solid #d9d6cc;border-radius:8px;padding:6px;font-size:12px}
.ok{color:#0f6e56}.warn{color:#b8860b}.bad{color:#c0392b}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><h1>📖 术语中心</h1><span class="sub">未认证术语不得当权威 · 冲突须人裁决 · 词元只读</span></div>

  <div class="card"><b>统计</b><div id="tiles" class="grid"></div></div>

  <div class="card">
    <b>① 术语认证（T1）</b> <span class="sub">认证须有定义与负责人；认证即升版本</span>
    <div id="terms" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>② 冲突队列（T2）</b> <span class="sub">同词多义/多实体；未裁决不得自动选</span>
    <div id="conflicts" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>③ API 词元（T4）</b> <span class="sub">只显示一次；哈希存储；只读；吊销即生效</span>
    <div style="display:flex;gap:6px;margin-top:8px">
      <input id="tk-name" placeholder="词元名称（如 notebook）" style="flex:1">
      <button class="btn" onclick="newToken()">＋ 新建词元</button>
    </div>
    <pre id="tk-out" style="display:none"></pre>
    <div id="tokens" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>④ MCP（T4）</b> <span class="sub">外部 Agent 用 JSON-RPC 调 /api/mcp（initialize / tools/list / tools/call）</span>
    <pre style="font-size:11px">curl -X POST http://127.0.0.1:8083/api/mcp -H "X-API-Token: ao_..." -H "Content-Type: application/json" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'</pre>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function load(){
  fetch('/api/term/stats').then(r=>r.json()).then(function(j){
    document.getElementById('tiles').innerHTML =
      '<div class="tile"><b>'+j.terms+'</b><span>术语</span></div>'
      +'<div class="tile"><b class="'+(j.certified_rate>=50?'ok':'warn')+'">'+j.certified_rate+'%</b><span>认证率</span></div>'
      +'<div class="tile"><b class="'+(j.open_conflicts?'warn':'ok')+'">'+j.open_conflicts+'</b><span>待裁冲突</span></div>'
      +'<div class="tile"><b>'+j.active_tokens+'</b><span>有效词元</span></div>';
  });
  fetch('/api/term/list?limit=120').then(r=>r.json()).then(function(j){
    var ts=(j.terms||[]).slice(0,40);
    document.getElementById('terms').innerHTML='<table><tr><th>术语</th><th>实体/字段</th><th>定义</th><th>状态</th><th>版本</th><th></th></tr>'
      +ts.map(function(t){
        var act=t.status==='certified'?'—':'<button class="btn" onclick="certify('+t.id+')">✅ 认证</button>';
        return '<tr><td>'+esc(t.term)+'</td><td>'+esc(t.entity||'')+' / '+esc(t.field||'')+'</td><td>'+esc((t.definition||'').slice(0,40))+'</td><td>'+esc(t.status)+'</td><td>'+t.version+'</td><td>'+act+'</td></tr>';
      }).join('')+'</table>';
  });
  fetch('/api/term/conflicts').then(r=>r.json()).then(function(j){
    var cs=j.conflicts||[];
    document.getElementById('conflicts').innerHTML=cs.length?'<table><tr><th>术语</th><th>候选</th><th>状态</th><th></th></tr>'
      +cs.map(function(c){
        var act=c.status==='open'?'<button class="btn" onclick="resolve('+c.id+')">裁决</button>':'—';
        return '<tr><td>'+esc(c.term)+'</td><td style="font-size:11px">'+esc((c.candidates_json||'').slice(0,90))+'</td><td>'+esc(c.status)+'</td><td>'+act+'</td></tr>';
      }).join('')+'</table>':'<div class="sub">无冲突</div>';
  });
  fetch('/api/term/tokens').then(r=>r.json()).then(function(j){
    var ts=j.tokens||[];
    document.getElementById('tokens').innerHTML=ts.length?'<table><tr><th>名称</th><th>范围</th><th>创建</th><th>过期</th><th>吊销</th><th></th></tr>'
      +ts.map(function(t){return '<tr><td>'+esc(t.name)+'</td><td>'+esc(t.scope)+'</td><td>'+esc(t.created_at)+'</td><td>'+esc(t.expires_at||'—')+'</td><td>'+(t.revoked_at?esc(t.revoked_at):'—')+'</td><td>'+(t.revoked_at?'':('<button class="btn2" onclick="revoke('+t.id+')">吊销</button>'))+'</td></tr>';}).join('')+'</table>':'<div class="sub">暂无</div>';
  });
}
function certify(id){
  var def=prompt('业务定义（必填）：',''); if(def===null) return;
  var owner=prompt('负责人（必填）：','admin'); if(owner===null) return;
  fetch('/api/term/certify',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,definition:def,owner:owner})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?('已认证 v'+j.version):(j.error||'失败')); load(); });
}
function resolve(id){
  var d=prompt('裁决（如：以财务口径为准/拆为两个术语）',''); if(d===null||!d.trim()) return;
  fetch('/api/term/resolve-conflict',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,decision:d})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?'已裁决':(j.error||'失败')); load(); });
}
function newToken(){
  var n=(document.getElementById('tk-name').value||'').trim()||'notebook';
  fetch('/api/term/token',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({name:n,ttl_days:30})})
    .then(r=>r.json()).then(function(j){ if(!j.ok){toastMsg(j.error||'失败');return;} var o=document.getElementById('tk-out'); o.style.display='block'; o.textContent='词元（只显示一次）：'+j.token; load(); });
}
function revoke(id){
  fetch('/api/term/token/revoke',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?'已吊销':(j.error||'失败')); load(); });
}
load();
</script>
</body>
</html>
