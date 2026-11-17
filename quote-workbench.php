<?php
/* 💰 报价初稿工作台（B1–B3）· 策元
   铁律：AI 只出初稿（硬规则计算）；成本会计确认后才可对外；永不自动报价。 */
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
<title>💰 报价初稿工作台</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}.wrap{max-width:1100px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:8px}
.tile{background:#f7f6f2;border-radius:10px;padding:10px;text-align:center}.tile b{font-size:17px;display:block}.tile span{font-size:11px;color:#8a8880}
table{width:100%;border-collapse:collapse;font-size:12px;margin-top:8px}td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
.btn{padding:6px 12px;background:#0f6e56;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:12px}
.btn2{padding:6px 12px;background:#fff;color:#2c2c2a;border:1px solid #d9d6cc;border-radius:8px;cursor:pointer;font-size:12px}
input,textarea,select{border:1px solid #d9d6cc;border-radius:8px;padding:7px;font-size:12px;font-family:inherit}
pre{background:#f7f6f2;padding:10px;border-radius:8px;font-size:11px;overflow:auto;max-height:260px}
.ok{color:#0f6e56}.warn{color:#b8860b}.bad{color:#c0392b}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><h1>💰 报价初稿工作台</h1><span class="sub">AI 只算初稿 · 成本会计确认才对外 · 永不自动报价</span></div>

  <div class="card">
    <b>📊 硬指标（B3）</b>
    <div id="tiles" class="grid"></div>
  </div>

  <div class="card">
    <b>① 生成报价初稿（B2）</b> <span class="sub">原料价/工时费率/损耗/折扣全部来自规则表（规则命中会写入明细）</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <input id="cust" placeholder="客户（示例：客户A）" style="min-width:140px">
      <select id="level"><option value="A">A级（95折）</option><option value="B">B级（97折）</option><option value="C" selected>C级（无折扣）</option></select>
      <input id="req" placeholder="需求描述（如：红油豆瓣酱 定制辣度 礼盒装）" style="flex:2;min-width:240px">
    </div>
    <textarea id="items" style="width:100%;margin-top:6px;min-height:60px" placeholder="明细（每行：物料名,数量）：红油豆瓣酱,200&#10;香菇酱,100"></textarea>
    <div style="margin-top:6px;display:flex;gap:6px;align-items:center">
      <input id="lh" value="2" style="width:90px" placeholder="工时(h)">
      <button class="btn" onclick="genDraft()">🧮 生成初稿</button>
      <span class="sub">无明细时会自动找相似物料候选（需人工核对）</span>
    </div>
    <pre id="out" style="display:none"></pre>
  </div>

  <div class="card">
    <b>② 初稿台账 + 人工确认闸（B2/B3）</b> <span class="sub">确认时填最终价；偏差会入库统计</span>
    <div id="list" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>③ 供应商比价（B5·鲜锋同法）</b> <span class="sub">只列对比，采购经理选完才下单</span>
    <div id="sup" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>④ Q0 单点证据（历史报价）</b> <span class="sub">赢单率/丢失原因/人工耗时/毛利（场景数据）</span>
    <div id="q0" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>⑤ Q4 盲测（去人治证据）</b> <span class="sub">新人用系统 vs 老师傅，|差|≤10% 算达标</span>
    <div id="blind" style="margin-top:8px"></div>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function loadTiles(){
  fetch('/api/quote/deviation').then(r=>r.json()).then(function(d){
    fetch('/api/quote/list?limit=50').then(r=>r.json()).then(function(l){
      var ds=l.drafts||[];
      document.getElementById('tiles').innerHTML=
        '<div class="tile"><b>'+ds.length+'</b><span>初稿</span></div>'
        +'<div class="tile"><b>'+d.confirmed+'</b><span>已确认</span></div>'
        +'<div class="tile"><b class="'+((d.p90_abs||0)<=10?'ok':'warn')+'">'+(d.p90_abs==null?'—':d.p90_abs+'%')+'</b><span>偏差 P90（目标≤10%）</span></div>'
        +'<div class="tile"><b>'+(d.within_10||0)+'%</b><span>≤10% 占比</span></div>';
    });
  });
}
function genDraft(){
  var lines=(document.getElementById('items').value||'').split('\n').filter(Boolean);
  var items=lines.map(function(l){var p=l.split(',');return {name:(p[0]||'').trim(),qty:parseFloat(p[1]||'0')};}).filter(function(x){return x.name&&x.qty>0;});
  fetch('/api/quote/draft',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({customer:document.getElementById('cust').value,level:document.getElementById('level').value,request:document.getElementById('req').value,items:items,labor_hours:parseFloat(document.getElementById('lh').value||'2')})})
    .then(r=>r.json()).then(function(j){
      var out=document.getElementById('out'); out.style.display='block';
      out.textContent=j.ok?JSON.stringify(j,null,2):(j.error||'失败');
      if(j.ok){ loadTiles(); }
    });
}
function loadList(){
  fetch('/api/quote/list?limit=30').then(r=>r.json()).then(function(j){
    var ds=j.drafts||[];
    document.getElementById('list').innerHTML='<table><tr><th>#</th><th>客户</th><th>等级</th><th>需求</th><th>成本</th><th>初稿价</th><th>毛利</th><th>状态</th><th>最终价/偏差</th><th></th></tr>'
      +ds.map(function(q){
        var act = q.status==='draft' ? '<button class="btn" onclick="confirmDraft('+q.id+','+q.quote_price+')">✅ 会计确认</button>'
          : (q.status==='confirmed' ? '<button class="btn" onclick="approveDraft('+q.id+')">🧾 主管审批</button>' : '—');
        return '<tr><td>'+q.id+'</td><td>'+esc(q.customer)+'</td><td>'+esc(q.customer_level)+'</td><td>'+esc((q.request||'').slice(0,18))+'</td><td>'+q.cost_total+'</td><td>'+q.quote_price+'</td><td>'+(q.margin*100).toFixed(1)+'%</td><td>'+esc(q.status)+'</td><td>'+(q.final_price||'—')+(q.deviation!=null?'（'+(q.deviation>0?'+':'')+q.deviation+'%）':'')+'</td><td>'+act+'</td></tr>';
      }).join('')+'</table>';
  });
}
function confirmDraft(id, qp){
  var f=prompt('最终价（初稿 '+qp+'，人工调价后）：', qp); if(f===null) return;
  var r=prompt('改动原因（可空）','')||'';
  fetch('/api/quote/confirm',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,final_price:parseFloat(f),reason:r})})
    .then(x=>x.json()).then(function(j){ toastMsg(j.ok?('已确认，偏差 '+j.deviation+'%'):(j.error||'失败')); loadTiles(); loadList(); });
}
function approveDraft(id){
  var n=prompt('审批意见（必填）：','同意按此价对外（场景）'); if(n===null||!n.trim()){toastMsg('意见必填');return;}
  fetch('/api/quote/approve',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,note:n})})
    .then(x=>x.json()).then(function(j){ toastMsg(j.ok?'已审批通过':(j.error||'失败')); loadTiles(); loadList(); });
}
function loadSup(){
  fetch('/api/quote/suppliers').then(r=>r.json()).then(function(j){
    var s=j.suppliers||[];
    document.getElementById('sup').innerHTML='<table><tr><th>供应商</th><th>料组</th><th>价格指数</th><th>合格率</th><th>交期</th><th>备注</th></tr>'
      +s.map(function(x){return '<tr><td>'+esc(x.supplier)+'</td><td>'+esc(x.material_group)+'</td><td>'+x.price_index+'</td><td>'+x.pass_rate+'%</td><td>'+x.lead_days+'天</td><td>'+esc(x.note)+'</td></tr>';}).join('')+'</table>';
  });
}
function loadQ0(){
  fetch('/api/quote/q0').then(r=>r.json()).then(function(j){
    var losses=(j.lost_reasons||[]).map(x=>esc(x.lost_reason)+'×'+x.n).join('；');
    document.getElementById('q0').innerHTML='<div class="sub">赢单率 <b class="'+(j.win_rate>=50?'ok':'warn')+'">'+j.win_rate+'%</b>（'+j.won+'/'+j.total+'）· 人工耗时均值 <b>'+j.avg_human_hours+'h</b> · 平均毛利 <b>'+j.avg_margin+'%</b> · 丢失原因：'+losses+'</div>'
      +'<div class="sub" style="margin-top:4px">'+esc(j.note)+'</div>';
  });
}
function loadBlind(){
  fetch('/api/quote/blind').then(r=>r.json()).then(function(j){
    var ts=j.tests||[];
    document.getElementById('blind').innerHTML='<div class="sub">系统报价 |差|≤10% 占比 <b class="'+(j.system_within_10>=90?'ok':'warn')+'">'+j.system_within_10+'%</b> · 新人手工 |差|≤10% 占比 <b>'+j.newbie_within_10+'%</b>（'+j.count+' 组）</div>'
      +'<table><tr><th>产品</th><th>老师傅</th><th>新人(手工)</th><th>系统</th><th>新人差%</th><th>系统差%</th></tr>'
      +ts.slice(0,10).map(function(x){return '<tr><td>'+esc(x.product)+'</td><td>'+x.master_price+'</td><td>'+x.newbie_price+'</td><td>'+x.system_price+'</td><td>'+x.diff_master_newbie+'%</td><td>'+x.diff_master_system+'%</td></tr>';}).join('')+'</table>';
  });
}
loadTiles(); loadList(); loadSup(); loadQ0(); loadBlind();
</script>
</body>
</html>
