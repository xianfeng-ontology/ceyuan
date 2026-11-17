<?php
/* 🧱 落地三层（J1/K1/K2/O1/G2）：岗位卡/三类知识/SOP/闭环回写/模板包 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>🧱 落地三层</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}.wrap{max-width:1100px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(5,1fr);gap:8px;margin-top:8px}
.tile{background:#f7f6f2;border-radius:10px;padding:10px;text-align:center}.tile b{font-size:17px;display:block}.tile span{font-size:11px;color:#8a8880}
table{width:100%;border-collapse:collapse;font-size:12px}td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
.btn{padding:5px 10px;background:#0f6e56;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:11px}
.btn2{padding:5px 10px;background:#fff;color:#2c2c2a;border:1px solid #d9d6cc;border-radius:8px;cursor:pointer;font-size:11px}
input{border:1px solid #d9d6cc;border-radius:8px;padding:6px;font-size:12px}
.ok{color:#0f6e56}.warn{color:#b8860b}
</style></head><body><div class="wrap">
<div class="top"><h1>🧱 落地三层</h1><span class="sub">岗位卡 · 三类知识 · SOP知识化 · 闭环回写 · 模板包</span></div>

<div class="card"><b>总览</b><div id="tiles" class="grid"></div></div>

<div class="card"><b>J1 岗位卡</b> <span class="sub">无卡不上线（认证须职责/权限/验收/owner 齐）</span>
  <div style="margin-top:8px;display:flex;gap:6px"><button class="btn" onclick="genCards()">生成/刷新草稿卡</button><span class="sub">生成后逐张认证</span></div>
  <div id="cards" style="margin-top:8px"></div>
</div>

<div class="card"><b>K1 三类知识 / K2 SOP</b> <span class="sub">CRM/产品/SOP；SOP 从流程生成</span>
  <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">
    <button class="btn" onclick="classify()">分类知识</button>
    <button class="btn" onclick="sopGen()">生成 SOP 知识</button>
    <span class="sub" id="kstats"></span>
  </div>
  <div id="kclasses" style="margin-top:8px"></div>
</div>

<div class="card"><b>O1 闭环最后一环</b> <span class="sub">outcome→知识更新草稿→人确认入库</span>
  <div style="margin-top:8px;display:flex;gap:6px"><button class="btn" onclick="suggest()">生成更新草稿</button><span class="sub">AI 只出草稿</span></div>
  <div id="updates" style="margin-top:8px"></div>
</div>

<div class="card"><b>G2 可复制</b> <span class="sub">场景模板包（只导能力，不导数据）</span>
  <div style="margin-top:8px;display:flex;gap:6px">
    <input id="tpl-name" placeholder="模板名（如：采购预审场景）" style="flex:1">
    <button class="btn" onclick="exportTpl()">导出模板</button>
  </div>
  <div id="templates" style="margin-top:8px"></div>
</div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function load(){
  fetch('/api/layer/cards').then(r=>r.json()).then(function(j){
    var cs=j.cards||[]; var cert=cs.filter(c=>c.status==='certified').length;
    document.getElementById('tiles').innerHTML='<div class="tile"><b>'+cs.length+'</b><span>岗位卡</span></div><div class="tile"><b>'+(cs.length-cert)+'</b><span>待认证</span></div><div class="tile"><b>'+cert+'</b><span>已认证</span></div><div class="tile"><b id="kcert">—</b><span>知识认证</span></div><div class="tile"><b id="kupd">—</b><span>待确认更新</span></div>';
    document.getElementById('cards').innerHTML='<table><tr><th>员工</th><th>职责</th><th>权限域</th><th>动作</th><th>风险</th><th>验收</th><th>状态</th><th></th></tr>'
      +cs.slice(0,20).map(function(c){return '<tr><td>'+esc(c.agent_code)+'</td><td>'+esc((c.duty||'').slice(0,26))+'</td><td>'+esc(c.permission_scope)+'</td><td>'+esc((c.actions_json||'[]').slice(0,30))+'</td><td>'+esc(c.risk_max)+'</td><td>'+esc((c.accept_metric||'').slice(0,18))+'</td><td>'+esc(c.status)+'</td><td>'+(c.status==='certified'?'—':'<button class="btn2" onclick="certCard(\''+esc(c.agent_code)+'\')">认证</button>')+'</td></tr>';}).join('')+'</table>';
  });
  fetch('/api/layer/knowledge/stats').then(r=>r.json()).then(function(j){
    document.getElementById('kstats').textContent='总 '+j.total+' 认证 '+j.certified+'（'+j.certified_rate+'%）';
    document.getElementById('kclasses').innerHTML='<table><tr><th>类</th><th>条数</th></tr>'+Object.keys(j.by_class||{}).map(k=>'<tr><td>'+esc(k)+'</td><td>'+j.by_class[k]+'</td></tr>').join('')+'</table>';
    document.getElementById('kcert').textContent=j.certified;
  });
  fetch('/api/layer/updates').then(r=>r.json()).then(function(j){
    var us=j.drafts||[]; var pend=us.filter(u=>u.status==='draft').length;
    document.getElementById('kupd').textContent=pend;
    document.getElementById('updates').innerHTML=us.length?'<table><tr><th>标题</th><th>状态</th><th></th></tr>'+us.slice(0,15).map(u=>'<tr><td>'+esc(u.title)+'</td><td>'+esc(u.status)+'</td><td>'+(u.status==='draft'?'<button class="btn" onclick="confirmUpd('+u.id+')">确认入库</button>':'—')+'</td></tr>').join('')+'</table>':'<div class="sub">暂无</div>';
  });
  fetch('/api/layer/templates').then(r=>r.json()).then(function(j){
    var ts=j.templates||[];
    document.getElementById('templates').innerHTML=ts.length?'<table><tr><th>#</th><th>名称</th><th>创建</th></tr>'+ts.map(t=>'<tr><td>'+t.id+'</td><td>'+esc(t.name)+'</td><td>'+esc(t.created_at)+'</td></tr>').join('')+'</table>':'<div class="sub">暂无模板</div>';
  });
}
function post(path,body,cb){fetch(path,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body||{})}).then(r=>r.json()).then(function(j){toastMsg(j.ok?('完成 '+(j.generated!==undefined?'生成'+j.generated:'')+(j.cards!==undefined?'卡'+j.cards:'')+(j.drafts!==undefined?'草稿'+j.drafts:'')+(j.kb_id?'入库#'+j.kb_id:'')):(j.error||'失败'));load();if(cb)cb(j);});}
function genCards(){post('/api/layer/cards/gen');}
function certCard(code){post('/api/layer/card/certify',{agent_code:code});}
function classify(){post('/api/layer/knowledge/classify');}
function sopGen(){post('/api/layer/sop/gen');}
function suggest(){post('/api/layer/updates/suggest');}
function confirmUpd(id){post('/api/layer/update/confirm',{id:id});}
function exportTpl(){var n=(document.getElementById('tpl-name').value||'').trim()||'场景模板';post('/api/layer/template/export',{name:n});}
load();
</script></body></html>
