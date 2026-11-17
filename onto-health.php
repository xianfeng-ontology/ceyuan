<?php
/* ═══════════════════════════════════════════════════════════
   🧭 本体健康（K1-K5 · 2026-10-24 · 基如山位）
   一页看四件事：一致性校验 / 动作（那一跃）/ 复用率 / 统一指标
   铁律：只读；动作执行 agent 真调并留痕；导出只读
   ═══════════════════════════════════════════════════════════ */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$pdo = Database::pdo();
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$meName = (string) ($user['username'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>🧭 本体健康 · 策元</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}
.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}
.wrap{max-width:1000px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
.card b{font-size:14px}
.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:8px}
.tile{background:#f7f6f2;border-radius:10px;padding:10px;text-align:center}
.tile b{font-size:17px;display:block}
.tile span{font-size:11px;color:#8a8880}
.ok{color:#0f6e56}.warn{color:#b8860b}.bad{color:#c0392b}
.btn{padding:7px 14px;background:#0f6e56;color:#fff;border:none;border-radius:9px;cursor:pointer;font-size:12px}
.btn2{padding:7px 14px;background:#fff;color:#2c2c2a;border:1px solid #d9d6cc;border-radius:9px;cursor:pointer;font-size:12px}
input,select{padding:8px 10px;border:1px solid #d9d6cc;border-radius:9px;font-size:12px}
table{width:100%;border-collapse:collapse;font-size:12px;margin-top:8px}
td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
pre{background:#f7f6f2;padding:10px;border-radius:8px;font-size:11px;overflow:auto;max-height:280px}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><h1>🧭 本体健康</h1><span class="sub">对象有动作 · 关系可遍历 · 指标单实现 · 模型可校验可导出（K1–K5）</span></div>

  <div class="card">
    <b>✅ 一致性校验（K5）</b> <span class="sub">孤儿对象 / 断链关系 / 未实现动作 / 测试残留 / 待裁别名</span>
    <div id="validate-box" class="grid"></div>
    <div id="validate-issues" style="margin-top:8px"></div>
    <div style="margin-top:8px"><button class="btn2" onclick="loadValidate()">重新校验</button></div>
  </div>

  <div class="card">
    <b>⚡ 动作注册表（K1 · 那一跃）</b> <span class="sub">选一个动作执行：agent 类真调并留痕；流程/API 类只返回描述（不代写业务库）</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <select id="act-sel" style="min-width:340px"></select>
      <input id="act-msg" placeholder="给员工的指令（可选）" style="flex:1;min-width:200px">
      <button class="btn" onclick="runAction()">▶ 执行动作</button>
    </div>
    <div id="act-out" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>🔗 关系与复用（K2/K4）</b> <span class="sub">对象被表单/APP/员工/动作/关系引用情况（复用率）</span>
    <div id="reuse-box" class="grid"></div>
    <div style="margin-top:8px;display:flex;gap:6px">
      <input id="trav-e" placeholder="沿关系遍历：实体名（如 sales_order）" style="flex:1">
      <button class="btn2" onclick="traverse()">遍历 2 跳</button>
      <button class="btn" onclick="exportOnto()">⬇ 导出本体包</button>
    </div>
    <pre id="trav-out" style="display:none"></pre>
  </div>

  <div class="card">
    <b>📏 指标单一实现（K3）</b> <span class="sub">来自 metric_defs；computable=公式可自动算</span>
    <div id="metric-box"></div>
  </div>

  <div class="card">
    <b>🧱 主数据第一公里（M1/M5）</b> <span class="sub">物料名称覆盖/重复率/规则库（规则必须带“为什么”）</span>
    <div id="md-box" class="grid"></div>
    <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">
      <input id="md-from" placeholder="同义词/格式：如 电动机" style="min-width:160px">
      <input id="md-to" placeholder="归一为：如 电机" style="min-width:160px">
      <select id="md-level"><option value="eq">等价 eq</option><option value="hyper">上位 hyper</option><option value="hypo">下位 hypo</option><option value="rel">相关 rel</option></select>
      <input id="md-reason" placeholder="为什么（必填）" style="flex:1;min-width:200px">
      <button class="btn" onclick="addRule()">＋ 人裁决加规则</button>
    </div>
    <div id="md-rules" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>🕒 事件流与发现时延（M2/M5）</b> <span class="sub">业务事件/发现时延（P50/P90）；时延=事件→被消费</span>
    <div id="ev-box" class="grid"></div>
    <div style="margin-top:8px;display:flex;gap:6px">
      <select id="tl-e" style="min-width:160px"><option value="sales_order">sales_order</option><option value="purchase_order">purchase_order</option><option value="quality_alert">quality_alert</option><option value="prod_master">prod_master</option></select>
      <input id="tl-id" placeholder="对象 id（generic_records.id）" style="width:160px">
      <button class="btn2" onclick="loadTimeline()">查看对象时间线</button>
    </div>
    <pre id="tl-out" style="display:none"></pre>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function loadValidate(){
  fetch('/api/onto/validate').then(r=>r.json()).then(function(j){
    var c=j.counts||{};
    document.getElementById('validate-box').innerHTML =
      '<div class="tile"><b class="'+(j.pass?'ok':'bad')+'">'+(j.pass?'PASS':'FAIL')+'</b><span>结论</span></div>'
      +'<div class="tile"><b>'+c.entities+'</b><span>对象/实体</span></div>'
      +'<div class="tile"><b>'+c.fields+'</b><span>字段</span></div>'
      +'<div class="tile"><b>'+c.actions+'</b><span>动作</span></div>'
      +'<div class="tile"><b>'+c.relations+'</b><span>关系</span></div>'
      +'<div class="tile"><b class="'+(c.orphan_entity?'warn':'ok')+'">'+c.orphan_entity+'</b><span>孤儿对象</span></div>'
      +'<div class="tile"><b class="'+(c.dangling_relation?'warn':'ok')+'">'+c.dangling_relation+'</b><span>断链关系</span></div>'
      +'<div class="tile"><b class="'+(c.unimplemented_action?'warn':'ok')+'">'+c.unimplemented_action+'</b><span>未实现动作</span></div>';
    var iss=j.issues||{}; var html='';
    if((iss.unimplemented_action||[]).length){ html+='<div style="font-size:12px;color:#b8860b">未实现动作：'+iss.unimplemented_action.map(x=>esc(x.action)+'（'+esc(x.reason)+'）').join('；')+'</div>'; }
    if((iss.orphan_entity||[]).length){ html+='<div style="font-size:12px;color:#b8860b">孤儿对象：'+iss.orphan_entity.map(esc).join('、')+'</div>'; }
    if((iss.alias_pending||[]).length){ html+='<div style="font-size:12px;color:#8a8880">待裁别名 '+iss.alias_pending.length+' 组</div>'; }
    document.getElementById('validate-issues').innerHTML=html;
  }).catch(function(){toastMsg('网络错误');});
}
function loadActions(){
  fetch('/api/onto/actions').then(r=>r.json()).then(function(j){
    var s=document.getElementById('act-sel');
    s.innerHTML=(j.actions||[]).map(a=>'<option value="'+a.id+'">'+esc(a.entity)+' · '+esc(a.action_name)+' ['+esc(a.impl_type)+']</option>').join('');
  });
}
function runAction(){
  var id=+(document.getElementById('act-sel').value||0);
  var msg=(document.getElementById('act-msg').value||'').trim();
  if(!id){toastMsg('请选择动作');return;}
  toastMsg('执行中…');
  fetch('/api/onto/action/run',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,payload:{message:msg}})})
    .then(r=>r.json()).then(function(j){
      document.getElementById('act-out').innerHTML='<pre>'+esc(JSON.stringify(j,null,2))+'</pre>';
      toastMsg(j.ok?'动作完成':(j.error||'失败'));
    }).catch(function(){toastMsg('网络错误');});
}
function loadReuse(){
  fetch('/api/onto/reuse').then(r=>r.json()).then(function(j){
    var ents=j.entities||{}; var keys=Object.keys(ents).sort((a,b)=>ents[b].score-ents[a].score).slice(0,8);
    document.getElementById('reuse-box').innerHTML =
      '<div class="tile"><b class="ok">'+j.reuse_rate+'%</b><span>复用率（有引用/总对象）</span></div>'
      +'<div class="tile"><b>'+j.used+'/'+j.total+'</b><span>被引用对象</span></div>'
      +'<div class="tile"><b>'+keys.length+'</b><span>TOP 展示</span></div>'
      +'<div class="tile"><b>'+(Object.keys(ents).length)+'</b><span>本体对象</span></div>'
      +'<table><tr><th>对象</th><th>字段</th><th>表单</th><th>APP</th><th>员工</th><th>动作</th><th>关系</th></tr>'
      +keys.map(k=>'<tr><td>'+esc(k)+'</td><td>'+ents[k].fields+'</td><td>'+ents[k].forms+'</td><td>'+ents[k].apps+'</td><td>'+ents[k].agents+'</td><td>'+ents[k].actions+'</td><td>'+ents[k].relations+'</td></tr>').join('')+'</table>';
  }).catch(function(){toastMsg('网络错误');});
}
function traverse(){
  var e=(document.getElementById('trav-e').value||'').trim();
  if(!e){toastMsg('请输入实体名');return;}
  fetch('/api/onto/traverse?entity='+encodeURIComponent(e)+'&depth=2').then(r=>r.json()).then(function(j){
    var out=document.getElementById('trav-out'); out.style.display='block';
    out.textContent=JSON.stringify(j,null,2);
  }).catch(function(){toastMsg('网络错误');});
}
function exportOnto(){
  fetch('/api/onto/export',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?('已导出 '+j.version+'（'+JSON.stringify(j.counts)+'）'):(j.error||'导出失败')); })
    .catch(function(){toastMsg('网络错误');});
}
function loadMaster(){
  fetch('/api/master/health').then(r=>r.json()).then(function(j){
    if(!j.ok){ return; }
    document.getElementById('md-box').innerHTML =
      '<div class="tile"><b class="'+(j.name_coverage<50?'bad':'ok')+'">'+j.name_coverage+'%</b><span>名称覆盖率</span></div>'
      +'<div class="tile"><b>'+j.total+'</b><span>物料行</span></div>'
      +'<div class="tile"><b class="'+(j.duplicate_rate>10?'warn':'ok')+'">'+j.duplicate_rate+'%</b><span>重复率</span></div>'
      +'<div class="tile"><b>'+j.md_rules+'</b><span>规则库</span></div>'
      +'<div class="tile"><b>'+j.merge_drafts+'</b><span>合并草案（待裁）</span></div>';
    fetch('/api/master/rules').then(r=>r.json()).then(function(k){
      var rs=(k.rules||[]).slice(0,8);
      document.getElementById('md-rules').innerHTML=rs.length?'<table><tr><th>类型</th><th>从</th><th>到</th><th>级别</th><th>为什么</th></tr>'
        +rs.map(x=>'<tr><td>'+esc(x.kind)+'</td><td>'+esc(x.from_text)+'</td><td>'+esc(x.to_text)+'</td><td>'+esc(x.level)+'</td><td style="font-size:11px;color:#8a8880">'+esc((x.reason||'').slice(0,40))+'</td></tr>').join('')+'</table>':'<div class="sub">暂无规则</div>';
    });
  }).catch(function(){toastMsg('网络错误');});
}
function addRule(){
  var from=(document.getElementById('md-from').value||'').trim();
  var to=(document.getElementById('md-to').value||'').trim();
  var reason=(document.getElementById('md-reason').value||'').trim();
  if(!from||!to||!reason){ toastMsg('从/到/为什么 都要填'); return; }
  fetch('/api/master/rule',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({kind:'synonym',from_text:from,to_text:to,level:document.getElementById('md-level').value,reason:reason})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?'规则已入库':'失败：'+(j.error||'')); loadMaster(); })
    .catch(function(){toastMsg('网络错误');});
}
function loadEvents(){
  fetch('/api/onto/discovery-latency?days=30').then(r=>r.json()).then(function(j){
    var box=document.getElementById('ev-box');
    box.innerHTML='<div class="tile"><b>'+j.business_events_total+'</b><span>业务事件</span></div>'
      +'<div class="tile"><b class="'+(j.samples>0?'ok':'warn')+'">'+(j.p50_min==null?'—':j.p50_min+'min')+'</b><span>发现时延 P50</span></div>'
      +'<div class="tile"><b>'+(j.p90_min==null?'—':j.p90_min+'min')+'</b><span>P90</span></div>'
      +'<div class="tile"><b>'+j.samples+'</b><span>时延样本</span></div>';
  }).catch(function(){});
}
function loadTimeline(){
  var e=document.getElementById('tl-e').value, id=(document.getElementById('tl-id').value||'').trim();
  if(!id){ toastMsg('请输入对象 id'); return; }
  fetch('/api/onto/object-timeline?entity='+encodeURIComponent(e)+'&id='+encodeURIComponent(id)).then(r=>r.json()).then(function(j){
    var out=document.getElementById('tl-out'); out.style.display='block'; out.textContent=JSON.stringify(j,null,2);
  }).catch(function(){toastMsg('网络错误');});
}
function loadMetrics(){
  fetch('/api/onto/metric/list').then(r=>r.json()).then(function(j){
    var ms=j.metrics||[];
    document.getElementById('metric-box').innerHTML='<table><tr><th>指标</th><th>代码</th><th>可自动算</th><th>口径</th></tr>'
      +ms.map(m=>'<tr><td>'+esc(m.name)+'</td><td>'+esc(m.metriccode)+'</td><td>'+(m.computable?'✅':'—')+'</td><td style="font-size:11px;color:#8a8880">'+esc((m.definition||'').slice(0,60))+'</td></tr>').join('')+'</table>';
  }).catch(function(){toastMsg('网络错误');});
}
loadValidate(); loadActions(); loadReuse(); loadMetrics(); loadMaster(); loadEvents();
</script>
</body>
</html>
