<?php
/* 🧵 事件叙事层（K1–K5）：会话时间线 + 三张草稿卡 + 人工确认 + 回写流程
   铁律：只读事件；AI 只出草稿；回写须人确认；不自动审批。 */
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
<title>🧵 事件叙事层</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}.wrap{max-width:1100px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
table{width:100%;border-collapse:collapse;font-size:12px}td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
.btn{padding:6px 12px;background:#0f6e56;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:12px}
.btn2{padding:6px 12px;background:#fff;color:#2c2c2a;border:1px solid #d9d6cc;border-radius:8px;cursor:pointer;font-size:12px}
input,select{border:1px solid #d9d6cc;border-radius:8px;padding:7px;font-size:12px}
pre{background:#f7f6f2;padding:10px;border-radius:8px;font-size:11px;overflow:auto;max-height:240px}
.thread{border-left:3px solid #0f6e56;margin:8px 0;padding:4px 0 4px 10px}
.item{font-size:12px;padding:3px 0}.t{color:#8a8880;font-size:11px}
.badge{font-size:10px;background:#eef4f1;color:#0f6e56;padding:1px 6px;border-radius:8px;margin-right:4px}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><h1>🧵 事件叙事层</h1><span class="sub">事件→会话→摘要→三卡草稿→人工确认→回写流程（不做 IM、不做自动审批）</span></div>

  <div class="card">
    <b>① 选对象看会话</b>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <select id="entity">
        <option value="sales_order">销售订单 sales_order</option>
        <option value="purchase_order">采购订单 purchase_order</option>
        <option value="prod_master">物料 prod_master</option>
        <option value="quality_alert">质量预警 quality_alert</option>
        <option value="flow_instances">流程实例 flow_instances</option>
      </select>
      <input id="oid" placeholder="对象 id（generic_records.id / 实例 id）" style="width:240px">
      <input id="gap" value="30" style="width:80px" placeholder="窗口分钟">
      <button class="btn" onclick="loadSessions()">看会话</button>
      <button class="btn2" onclick="enqueue()">异步生成摘要卡</button>
    </div>
    <div id="sessions" style="margin-top:10px"></div>
  </div>

  <div class="card">
    <b>② 摘要卡（草稿）/ 确认 / 回写</b>
    <div id="cards" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>③ 证据率（K5）</b>
    <div id="evidence" class="sub" style="margin-top:6px">—</div>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function args(){return 'entity='+encodeURIComponent(document.getElementById('entity').value)+'&id='+encodeURIComponent(document.getElementById('oid').value);}
function loadSessions(){
  fetch('/api/session/list?'+args()+'&gap='+encodeURIComponent(document.getElementById('gap').value))
    .then(r=>r.json()).then(function(j){
      if(!j.ok){toastMsg(j.error||'失败');return;}
      var s=j.sessions||[];
      document.getElementById('sessions').innerHTML='<div class="sub">会话 '+s.length+' 段（静默>'+j.gap_min+'min 切开）</div>'
        +s.map(function(seg,i){
          return '<div class="thread"><b>会话 '+(i+1)+'</b> <span class="t">'+esc(seg.start)+' → '+esc(seg.end)+'（'+seg.items.length+' 条）</span>'
            +seg.items.map(function(it){return '<div class="item"><span class="badge">'+esc(it.kind)+'/'+esc(it.type)+'</span><span class="t">'+esc(it.at)+'</span> '+(it.by?'<b>'+esc(it.by)+'</b> ':'')+esc(it.summary)+'</div>';}).join('')
            +'</div>';
        }).join('')+ (s.length?'':'<div class="sub">该对象无事件/操作/判断</div>');
      loadCards();
    }).catch(function(){toastMsg('网络错误');});
}
function enqueue(){
  fetch('/api/session/summary/enqueue',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({entity:document.getElementById('entity').value,id:+document.getElementById('oid').value})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?('已入队 #'+j.job_id+'（异步 worker 消费）'):(j.error||'失败')); })
    .catch(function(){toastMsg('网络错误');});
}
function loadCards(){
  fetch('/api/session/cards?'+args()).then(r=>r.json()).then(function(j){
    var cs=j.cards||[];
    document.getElementById('cards').innerHTML=cs.length?'<table><tr><th>类型</th><th>内容</th><th>来源事件</th><th>状态</th><th></th></tr>'
      +cs.map(function(c){
        var act='';
        if(c.status==='draft') act='<button class="btn" onclick="confirmCard('+c.id+',\'confirm\')">✅ 确认</button> <button class="btn2" onclick="confirmCard('+c.id+',\'reject\')">✕ 驳回</button>';
        else if(c.status==='confirmed'&&!c.flow_instance_id&&c.card_type==='task') act='<button class="btn" onclick="writeback('+c.id+')">↩ 回写流程</button>';
        var src=''; try{src=JSON.parse(c.derived_from||'[]').join(',');}catch(e){}
        return '<tr><td>'+esc(c.card_type)+'</td><td>'+esc(c.body)+'<div class="t">'+esc(c.title)+'</div></td><td>'+esc(src)+'</td><td>'+esc(c.status)+(c.flow_instance_id?' #'+c.flow_instance_id:'')+'</td><td>'+act+'</td></tr>';
      }).join('')+'</table>':'<div class="sub">暂无卡片（先点"异步生成摘要卡"，再跑 shell/session-summary-worker.php）</div>';
  }).catch(function(){});
}
function confirmCard(id,action){
  fetch('/api/session/card/confirm',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({card_id:id,action:action})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?('已'+j.status):(j.error||'失败')); loadCards(); });
}
function writeback(id){
  fetch('/api/session/card/writeback',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({card_id:id,flow_id:787})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?('已回写流程 #'+j.flow_instance_id):(j.error||'失败')); loadCards(); });
}
function loadEvidence(){
  fetch('/api/session/evidence').then(r=>r.json()).then(function(j){
    document.getElementById('evidence').textContent='确认卡='+(j.confirmed_cards||0)+' 有来源='+(j.with_derived_from||0)+'（'+(j.derived_rate||0)+'%）· 来源分布='+JSON.stringify(j.source_breakdown||{});
  }).catch(function(){});
}
loadEvidence();
</script>
</body>
</html>
