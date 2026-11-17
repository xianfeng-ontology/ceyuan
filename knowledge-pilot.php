<?php
/* 📚 知识萃取试点（O1–O5）· 策元
   铁律：先问题后经验；先班组后全公司；先流程后系统；示例数据均标注 demo。 */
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
<title>📚 知识萃取试点</title>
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
pre{background:#f7f6f2;padding:10px;border-radius:8px;font-size:11px;overflow:auto;max-height:240px}
.ok{color:#0f6e56}.warn{color:#b8860b}.bad{color:#c0392b}
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><h1>📚 知识萃取试点</h1><span class="sub">先问题后经验 · 先班组后全公司 · 先流程后系统 · 示例数据已标注 demo</span></div>

  <div class="card">
    <b>🎯 四硬指标（O5）</b> <span class="sub">命中率≥80% / 月更新≥10% / 问师傅≤5次/周 / 上岗≤45天</span>
    <div id="metrics" class="grid"></div>
  </div>

  <div class="card">
    <b>📋 班组试点（O3）</b>
    <div id="pilot" class="sub" style="margin-top:6px">加载中…</div>
  </div>

  <div class="card">
    <b>① 新人问题库 + 帕累托前 N（O1）</b> <span class="sub">先拉问题，不先让师傅写经验</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <input id="q" placeholder="新人原话问题（如：酱熬到什么程度转小火？）" style="flex:2;min-width:260px">
      <select id="qsrc"><option value="group_chat">群聊</option><option value="dm">私聊</option><option value="exam">考核错题</option><option value="accident">事故归因</option><option value="manual">手工</option></select>
      <input id="qans" placeholder="参考答案（用于测验判分，关键词用逗号分隔）" style="flex:2;min-width:240px">
      <button class="btn" onclick="addQ()">＋ 录入问题</button>
    </div>
    <div id="pareto" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>② 默会知识采集（O2）</b> <span class="sub">跟拍录音→转写→知识点草稿（AI 只出草稿，人确认）</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <input id="c_master" placeholder="师傅（如：王师傅）" style="min-width:140px">
      <input id="c_proc" placeholder="工序（如：熬酱-转小火）" style="min-width:160px">
    </div>
    <textarea id="c_txt" style="width:100%;margin-top:6px;min-height:70px" placeholder="转写文本（师傅边做边说）：如「现在要转小火了，你看表面出细密的小泡，再大火就糊底了…」"></textarea>
    <div style="margin-top:6px"><button class="btn" onclick="addCapture()">＋ 采集并提取草稿</button></div>
    <div id="drafts" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>③ 入职测验门禁（O4）</b> <span class="sub">抽 10 题，80 分才进车间（按参考答案关键词判分）</span>
    <div style="margin-top:6px"><button class="btn2" onclick="loadQuiz()">抽题</button></div>
    <div id="quiz" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b>④ 查询闭环（O5）</b> <span class="sub">记录“查完是否仍问师傅”，用于算命中率/再问率</span>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <input id="lq" placeholder="查询的问题" style="flex:1;min-width:240px">
      <button class="btn" onclick="logQuery(1)">记命中</button>
      <button class="btn2" onclick="logQuery(0)">记未命中</button>
    </div>
  </div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function loadMetrics(){
  fetch('/api/kb/metrics').then(r=>r.json()).then(function(j){
    var m=j.ok?j:{};
    var hit=m.hit_rate||{}, re=m.re_ask_rate||{}, mu=m.monthly_update_rate||{}, ramp=m.ramp_days||{};
    document.getElementById('metrics').innerHTML =
      '<div class="tile"><b class="'+(hit.value>=80?'ok':'warn')+'">'+hit.value+'%</b><span>查询命中率（'+(hit.raw||'')+'）</span></div>'
      +'<div class="tile"><b class="'+(re.value<=10?'ok':'warn')+'">'+re.value+'%</b><span>查后仍问师傅</span></div>'
      +'<div class="tile"><b class="'+(mu.value>=10?'ok':'warn')+'">'+mu.value+'%</b><span>月更新率</span></div>'
      +'<div class="tile"><b>'+(ramp.value==null?'—':ramp.value)+'</b><span>上岗天数（缺档案）</span></div>';
  }).catch(function(){});
}
function loadPilot(){
  fetch('/api/kb/pilot').then(r=>r.json()).then(function(j){
    var p=j.pilot;
    document.getElementById('pilot').innerHTML = p
      ? '主场景：<b>'+esc(p.name)+'</b>（'+esc(p.team)+'）· 师傅 '+p.masters+' / 新人 '+p.newbies+' · 已进行 '+p.days_elapsed+' 天 · 问题 '+p.questions+' 条 · 基线 '+esc(JSON.stringify(p.baseline))
      : '未建试点（示例数据可先建）';
  }).catch(function(){});
}
function addQ(){
  var q=document.getElementById('q').value.trim(); if(!q){toastMsg('请输入问题');return;}
  fetch('/api/kb/question',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({question:q,source:document.getElementById('qsrc').value,ref_answer:document.getElementById('qans').value.trim(),note:'页面录入'})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?(j.deduped?'已累计频次':'已录入'):(j.error||'失败')); loadPareto(); loadMetrics(); });
}
function loadPareto(){
  fetch('/api/kb/pareto?n=30').then(r=>r.json()).then(function(j){
    var t=j.top||[];
    document.getElementById('pareto').innerHTML='<div class="sub">前 '+t.length+' 问累计覆盖 '+j.coverage+'%（目标前 30 问覆盖 80%）</div>'
      +'<table><tr><th>#</th><th>问题</th><th>频次</th><th>累计%</th><th>来源</th><th>命中</th><th>仍问师傅</th></tr>'
      +t.map(x=>'<tr><td>'+x.rank+'</td><td>'+esc(x.question)+'</td><td>'+x.freq+'</td><td>'+x.cum_pct+'</td><td>'+esc(x.source)+'</td><td>'+(x.hit_by_kb?'✅':'—')+'</td><td>'+(x.still_ask_master?'⚠️':'—')+'</td></tr>').join('')+'</table>';
  }).catch(function(){});
}
function addCapture(){
  var m=document.getElementById('c_master').value.trim(), p=document.getElementById('c_proc').value.trim(), t=document.getElementById('c_txt').value.trim();
  if(!m||!t){toastMsg('师傅与转写文本必填');return;}
  fetch('/api/kb/capture',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({master_name:m,process:p,transcript:t})})
    .then(r=>r.json()).then(function(j){
      if(!j.ok){toastMsg(j.error||'失败');return;}
      document.getElementById('drafts').innerHTML='<b>提取草稿 '+j.count+' 条（待人工确认）：</b><table><tr><th>草稿</th><th>信号词</th></tr>'
        +(j.drafts||[]).map(d=>'<tr><td>'+esc(d.draft)+'</td><td>'+esc(d.signal)+'</td></tr>').join('')+'</table>';
      toastMsg('已采集');
    });
}
function loadQuiz(){
  fetch('/api/kb/pareto?n=10').then(r=>r.json()).then(function(j){
    var t=j.top||[];
    document.getElementById('quiz').innerHTML='<div class="sub">抽 '+t.length+' 题；每题按参考答案关键词判分（≥50% 关键词命中即算对）</div>'
      +t.map((x,i)=>'<div style="margin:6px 0"><b>'+(i+1)+'. '+esc(x.question)+'</b><br><input data-qid="'+x.id+'" placeholder="你的答案" style="width:95%"></div>').join('')
      +'<div style="margin-top:6px"><button class="btn" onclick="submitQuiz()">提交测验</button></div>';
  });
}
function submitQuiz(){
  var ans={}; document.querySelectorAll('#quiz input[data-qid]').forEach(function(el){ ans[el.getAttribute('data-qid')]=el.value; });
  fetch('/api/kb/quiz',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({answers:ans})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?('得分 '+j.score+'（'+j.correct+'/'+j.total+'）'+(j.passed?' 通过':' 未通过')):(j.error||'失败')); loadMetrics(); });
}
function logQuery(hit){
  var q=document.getElementById('lq').value.trim(); if(!q){toastMsg('请输入问题');return;}
  fetch('/api/kb/query-log',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({question:q,hit:hit,re_asked:0})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?'已记录':(j.error||'失败')); loadMetrics(); });
}
loadMetrics(); loadPilot(); loadPareto();
</script>
</body>
</html>
