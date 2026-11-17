<?php
/* 🤝 AI 提效试点（U0–U5）：五问→契约→基线→三层指标→决策
   铁律：五问答不全不立项；契约不签不采集；无基线不算提效；不公开个人耗时。 */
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
<title>🤝 AI 提效试点</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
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
input,textarea,select{border:1px solid #d9d6cc;border-radius:8px;padding:6px;font-size:12px;font-family:inherit}
textarea{width:100%;min-height:48px}
.ok{color:#0f6e56}.warn{color:#b8860b}.bad{color:#c0392b}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><h1>🤝 AI 提效试点</h1><span class="sub">五问 → 契约 → 基线 → 三层指标 → 决策（每步硬门槛）</span></div>

  <div class="card"><b>进度</b><div id="tiles" class="grid"></div></div>

  <div class="card">
    <b>① U0 五问决策单</b> <span class="sub">答不全不立项</span>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-top:8px">
      <input id="p-title" placeholder="试点标题（如：评审前检查清单）">
      <input id="p-why" placeholder="为什么做（解决什么问题）">
      <input id="p-step" placeholder="AI 改了哪一步（具体动作）">
      <input id="p-dec" placeholder="谁有最后决定权（业务方）">
      <input id="p-err" placeholder="出错谁接（第一发现人/责任人）">
      <input id="p-time" placeholder="省下的时间怎么分（学习/质量/新任务）">
      <select id="p-level"><option value="tool">目标：工具层</option><option value="process" selected>目标：流程层</option><option value="business">目标：业务层</option></select>
    </div>
    <div style="margin-top:6px"><button class="btn" onclick="createPilot()">＋ 立项（过五问）</button></div>
  </div>

  <div class="card">
    <b>② U1 使用契约 / U3 基线 / U4 指标 / U5 决策</b>
    <div id="list" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>③ 详情</b>
    <div id="detail" class="sub" style="margin-top:6px">点某行的「详情」</div>
  </div>

  <div class="card">
    <b>④ 我的数据（X1）</b> <span class="sub">仅你可见；删除后汇总不再计入</span>
    <div id="mine" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>⑤ 10 分钟首胜（X2）</b> <span class="sub">选一件小事，10 分钟内看到第一次帮助</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <input id="fw-pilot" placeholder="试点 id" style="width:90px">
      <input id="fw-task" placeholder="任务（如：整理这份文档）" style="flex:1;min-width:180px">
      <input id="fw-min" placeholder="耗时(分)" style="width:90px">
      <input id="fw-result" placeholder="结果（如：已生成提纲）" style="flex:1;min-width:180px">
      <button class="btn" onclick="firstWin()">＋ 记首胜</button>
    </div>
    <div id="wins" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>⑥ 新能力案例卡（X3·业务层）</b> <span class="sub">以前做不到→现在怎么做→用户得到什么→证据</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <input id="cc-pilot" placeholder="试点 id" style="width:90px">
      <input id="cc-before" placeholder="以前做不到什么" style="flex:1;min-width:160px">
      <input id="cc-now" placeholder="现在怎么做" style="flex:1;min-width:160px">
      <input id="cc-value" placeholder="用户得到什么" style="flex:1;min-width:160px">
      <input id="cc-ev" placeholder="证据" style="flex:1;min-width:160px">
      <button class="btn" onclick="addCase()">＋ 案例卡</button>
    </div>
    <div id="cases" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>⑦ 契约兑现检查（X4）</b> <span class="sub">时间/质量/学习 计划 vs 实际（实际≥计划80% 才 pass；未 pass 不得扩容）</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <input id="ck-pilot" placeholder="试点 id" style="width:90px">
      <input id="ck-tp" placeholder="时间计划%" style="width:100px">
      <input id="ck-ta" placeholder="时间实际%" style="width:100px">
      <input id="ck-qp" placeholder="质量计划%" style="width:100px">
      <input id="ck-qa" placeholder="质量实际%" style="width:100px">
      <input id="ck-lp" placeholder="学习计划%" style="width:100px">
      <input id="ck-la" placeholder="学习实际%" style="width:100px">
      <button class="btn" onclick="checkContract()">＋ 兑现检查</button>
    </div>
    <div id="check" style="margin-top:8px"></div>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
let CUR=null;
function load(){
  fetch('/api/pilot/summary').then(r=>r.json()).then(function(j){
    document.getElementById('tiles').innerHTML =
      '<div class="tile"><b>'+j.pilots+'</b><span>立项</span></div>'
      +'<div class="tile"><b>'+j.contracted+'</b><span>契约已签</span></div>'
      +'<div class="tile"><b>'+j.baselined+'</b><span>有基线</span></div>'
      +'<div class="tile"><b>'+j.running+'</b><span>有指标</span></div>'
      +'<div class="tile"><b>'+j.decided+'</b><span>已决策</span></div>';
  });
  fetch('/api/pilot/list').then(r=>r.json()).then(function(j){
    var ps=j.pilots||[];
    document.getElementById('list').innerHTML=ps.length?'<table><tr><th>#</th><th>标题</th><th>目标层</th><th>状态</th><th>契约</th><th>基线/指标</th><th>决策</th><th></th></tr>'
      +ps.map(function(p){return '<tr><td>'+p.id+'</td><td>'+esc(p.title)+'</td><td>'+esc(p.level_target)+'</td><td>'+esc(p.status)+'</td><td>'+(p.signed_at?'✅':'—')+'</td><td>'+p.baselines+'/'+p.metrics+'</td><td>'+esc(p.decision||'—')+'</td><td><button class="btn2" onclick="detail('+p.id+')">详情</button> <button class="btn2" onclick="contract('+p.id+')">契约</button> <button class="btn2" onclick="baseline('+p.id+')">基线</button> <button class="btn2" onclick="metric('+p.id+')">指标</button> <button class="btn" onclick="decide('+p.id+')">决策</button></td></tr>';}).join('')+'</table>':'<div class="sub">暂无试点</div>';
  });
}
function createPilot(){
  fetch('/api/pilot/create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
    title:v('p-title'),why:v('p-why'),which_step:v('p-step'),decision_owner:v('p-dec'),error_owner:v('p-err'),time_split:v('p-time'),level_target:v('p-level')
  })}).then(r=>r.json()).then(function(j){toastMsg(j.ok?'已立项 #'+j.id:(j.error||'失败'));load();});
}
function v(id){return (document.getElementById(id).value||'').trim();}
function contract(id){
  var ts=prompt('时间归属：省下的时间怎么分（学习/质量/新任务）','学习30%|质量40%|新任务30%'); if(ts===null) return;
  var ah=prompt('考核不变：试点期不以 AI 使用量考核','试点期考核口径不变'); if(ah===null) return;
  var jg=prompt('岗位保障：不因试点裁员/转岗优先','不因试点裁员；转岗优先'); if(jg===null) return;
  var er=prompt('错误责任：第一发现人/责任人/纠正流程','第一发现人=使用者；责任人=业务主管；纠正流程=登记→复核→回滚'); if(er===null) return;
  var dr=prompt('数据边界：最小化/可查可删/不外发','最小必要；员工可查可删；不外发'); if(dr===null) return;
  var so=prompt('业务方签字人','admin'); if(so===null) return;
  var sh=prompt('HR/法务签字人','admin'); if(sh===null) return;
  fetch('/api/pilot/contract',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({pilot_id:id,time_share:ts,appraisal_hold:ah,job_guard:jg,error_rule:er,data_rule:dr,signed_by_owner:so,signed_by_hr:sh})})
    .then(r=>r.json()).then(function(j){toastMsg(j.ok?(j.signed?'契约已签':'已存草稿（未签不采集）'):(j.error||'失败'));load();});
}
function baseline(id){
  var task=prompt('任务（匿名，不点名）','评审前检查'); if(task===null) return;
  var min=prompt('基线：平均耗时（分钟）','60'); if(min===null) return;
  var om=prompt('基线：遗漏/问题数','3'); if(om===null) return;
  var rv=prompt('基线：评审时长（分钟）','45'); if(rv===null) return;
  var rw=prompt('基线：返工次数','2'); if(rw===null) return;
  fetch('/api/pilot/baseline',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({pilot_id:id,task:task,minutes_before:+min,omissions_before:+om,review_min_before:+rv,rework_before:+rw,source:'匿名汇总'})})
    .then(r=>r.json()).then(function(j){toastMsg(j.ok?'基线已录':(j.error||'失败'));load();});
}
function metric(id){
  var stage=prompt('层级：tool/process/business','process'); if(stage===null) return;
  var name=prompt('指标名（如：遗漏数）','遗漏数'); if(name===null) return;
  var b=prompt('试点前','3'); if(b===null) return;
  var a=prompt('试点后','1'); if(a===null) return;
  fetch('/api/pilot/metric',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({pilot_id:id,stage:stage,name:name,before_v:+b,after_v:+a})})
    .then(r=>r.json()).then(function(j){toastMsg(j.ok?'指标已录':(j.error||'失败'));load();});
}
function decide(id){
  var d=prompt('决策：expand/adjust/stop','adjust'); if(d===null) return;
  var r=prompt('理由（按预登记指标说明）',''); if(r===null||!r.trim()){toastMsg('理由必填');return;}
  fetch('/api/pilot/decide',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({pilot_id:id,decision:d,reason:r})})
    .then(r2=>r2.json()).then(function(j){toastMsg(j.ok?'已决策：'+j.decision:(j.error||'失败'));load();});
}
function loadMine(){
  fetch('/api/pilot/mine').then(r=>r.json()).then(function(j){
    var it=j.items||[];
    document.getElementById('mine').innerHTML=it.length?'<table><tr><th>#</th><th>试点</th><th>任务</th><th>耗时</th><th>时间</th><th></th></tr>'
      +it.map(function(x){return '<tr><td>'+x.id+'</td><td>'+esc(x.pilot_title||'')+'</td><td>'+esc(x.task)+'</td><td>'+x.minutes_before+'分</td><td>'+esc(x.at)+'</td><td><button class="btn2" onclick="delBase('+x.id+')">删除</button></td></tr>';}).join('')+'</table>':'<div class="sub">你还没有提交过基线</div>';
  });
}
function delBase(id){
  if(!confirm('删除后汇总不再计入，确定？')) return;
  fetch('/api/pilot/baseline/delete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(r=>r.json()).then(function(j){toastMsg(j.ok?'已删除':(j.error||'失败'));loadMine();load();});
}
function firstWin(){
  fetch('/api/pilot/first-win',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({pilot_id:+document.getElementById('fw-pilot').value,task:document.getElementById('fw-task').value,minutes:+document.getElementById('fw-min').value,result:document.getElementById('fw-result').value})})
    .then(r=>r.json()).then(function(j){toastMsg(j.ok?(j.within_10min?'首胜已记（≤10min）':'首胜已记（>10min，需优化）'):(j.error||'失败'));load();loadWins();});
}
function loadWins(){
  var pid=+document.getElementById('fw-pilot').value||0; if(!pid) return;
  fetch('/api/pilot/first-wins?pilot_id='+pid).then(r=>r.json()).then(function(j){
    var ws=j.wins||[];
    document.getElementById('wins').innerHTML=ws.length?'<table><tr><th>任务</th><th>耗时</th><th>结果</th><th>时间</th></tr>'
      +ws.map(function(w){return '<tr><td>'+esc(w.task)+'</td><td>'+w.minutes+'分</td><td>'+esc(w.result)+'</td><td>'+esc(w.at)+'</td></tr>';}).join('')+'</table>':'<div class="sub">暂无首胜记录</div>';
  });
}
function addCase(){
  fetch('/api/pilot/case',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({pilot_id:+document.getElementById('cc-pilot').value,before_impossible:document.getElementById('cc-before').value,now_how:document.getElementById('cc-now').value,user_value:document.getElementById('cc-value').value,evidence:document.getElementById('cc-ev').value})})
    .then(r=>r.json()).then(function(j){toastMsg(j.ok?'案例卡已存':(j.error||'失败'));loadCases();load();});
}
function loadCases(){
  var pid=+document.getElementById('cc-pilot').value||0; if(!pid) return;
  fetch('/api/pilot/cases?pilot_id='+pid).then(r=>r.json()).then(function(j){
    var cs=j.cases||[];
    document.getElementById('cases').innerHTML=cs.length?'<table><tr><th>以前做不到</th><th>现在怎么做</th><th>用户得到</th><th>证据</th></tr>'
      +cs.map(function(c){return '<tr><td>'+esc(c.before_impossible)+'</td><td>'+esc(c.now_how)+'</td><td>'+esc(c.user_value)+'</td><td>'+esc(c.evidence)+'</td></tr>';}).join('')+'</table>':'<div class="sub">暂无案例卡</div>';
  });
}
function checkContract(){
  fetch('/api/pilot/check',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({pilot_id:+document.getElementById('ck-pilot').value,time_planned:+document.getElementById('ck-tp').value,time_actual:+document.getElementById('ck-ta').value,quality_planned:+document.getElementById('ck-qp').value,quality_actual:+document.getElementById('ck-qa').value,learning_planned:+document.getElementById('ck-lp').value,learning_actual:+document.getElementById('ck-la').value})})
    .then(r=>r.json()).then(function(j){toastMsg(j.ok?('兑现检查：'+j.verdict):(j.error||'失败'));loadCheck();load();});
}
function loadCheck(){
  var pid=+document.getElementById('ck-pilot').value||0; if(!pid) return;
  fetch('/api/pilot/latest-check?pilot_id='+pid).then(r=>r.json()).then(function(j){
    var c=j.check;
    document.getElementById('check').innerHTML=c?('最近一次：<b class="'+(c.verdict==='pass'?'ok':'bad')+'">'+esc(c.verdict)+'</b>（时间 '+c.time_actual+'/'+c.time_planned+' 质量 '+c.quality_actual+'/'+c.quality_planned+' 学习 '+c.learning_actual+'/'+c.learning_planned+'）'):'<div class="sub">暂无兑现检查</div>';
  });
}
function detail(id){
  fetch('/api/pilot/detail?id='+id).then(r=>r.json()).then(function(j){
    if(!j.ok){toastMsg(j.error||'失败');return;}
    var d=document.getElementById('detail'); d.className='';
    d.innerHTML='<pre style="font-size:11px;background:#f7f6f2;padding:8px;border-radius:8px;max-height:260px;overflow:auto">'+esc(JSON.stringify(j,null,2))+'</pre>';
  });
}
load(); loadMine();
</script>
</body>
</html>
