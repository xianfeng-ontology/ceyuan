<?php
/* ═══════════════════════════════════════════════════════════
   🤖 Agent 任务编排（P0-2 · 2026-10-16 · 基如山位）
   一句话 → LLM 拆解任务卡草案（AI 草案，可增删改卡）→ 人确认 → 逐卡串行执行 → 汇总回显
   铁律：AI 只出草案、执行须人确认；执行零直写业务库；全程留痕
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
<title>🤖 任务编排 · 策元</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}
.top h1{font-size:19px}
.wrap{max-width:960px;margin:0 auto}
.card{background:var(--white,#fff);border:1px solid var(--line,#e8e6df);border-radius:12px;padding:14px 16px;margin-bottom:12px}
.inrow{display:flex;gap:8px}
.inrow input{flex:1;padding:9px 12px;border:1px solid var(--line);border-radius:10px;font-size:13px;outline:none}
.btn-p{padding:9px 18px;background:var(--brand,#0f6e56);color:#fff;border:none;border-radius:10px;cursor:pointer;font-size:13px;white-space:nowrap}
.btn-g{padding:7px 14px;background:#eef0ec;color:#444;border:none;border-radius:10px;cursor:pointer;font-size:12.5px}
.btn-p:disabled,.btn-g:disabled{opacity:.5;cursor:not-allowed}
.draft-tag{display:inline-block;background:#FAEEDA;color:#8A6116;font-size:11px;padding:2px 10px;border-radius:10px;margin-left:8px}
.tcard{border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin-bottom:8px;background:#FBFAF7}
.tcard .seq{font-size:11px;color:var(--sub,#6b6a66);background:var(--cream,#f4f2ec);border-radius:8px;padding:2px 8px}
.tcard input.t-agent{width:180px;padding:5px 8px;border:1px solid var(--line);border-radius:8px;font-size:12px}
.tcard input.t-task{flex:1;padding:5px 8px;border:1px solid var(--line);border-radius:8px;font-size:12px}
.tcard .trow{display:flex;gap:6px;align-items:center;margin-top:6px}
.tcard .del{color:var(--red-2,#a32c2c);cursor:pointer;font-size:12px;background:none;border:none}
.result{border-left:3px solid var(--brand,#0f6e56);padding:8px 12px;margin-bottom:8px;background:#fff;border-radius:0 10px 10px 0;white-space:pre-wrap;font-size:12.5px;line-height:1.7}
.result .rh{color:var(--brand2);font-size:11.5px;margin-bottom:4px}
.result.err{border-color:var(--red-2,#a32c2c);color:var(--red-2,#a32c2c)}
.status{font-size:11px;padding:2px 10px;border-radius:10px;background:#eef0ec;color:#555}
.status.running{background:#FAEEDA;color:#8A6116}
.status.done{background:#E1F5EE;color:#0F6E4A}
.status.paused{background:#FCEBEB;color:#A32C2C}
table{width:100%;border-collapse:collapse;font-size:12px}
th,td{padding:6px 10px;border-top:1px solid var(--line);text-align:left}
th{background:var(--cream,#f4f2ec);color:var(--sub,#6b6a66);font-weight:500}
.empty{padding:14px;color:var(--sub);font-size:12.5px;text-align:center}
</style>
</head>
<body>
<div class="top">
  <h1>🤖 任务编排</h1>
  <span style="font-size:11.5px;color:var(--sub)">一句话 → AI 拆任务卡（草案）→ 你确认 → 逐卡执行 → 汇总回显</span>
  <span style="flex:1"></span>
  <span class="draft-tag">AI 只出草案 · 执行须确认 · 结果不落业务库</span>
</div>
<div class="wrap">
  <div class="card">
    <div class="inrow">
      <input id="orch-q" placeholder="用一句话描述要做的任务，如：把最近的研发笔记做个分类统计，再让配方师出一条调味酱草案" autocomplete="off">
      <button class="btn-p" id="orch-plan">🧠 拆解任务</button>
    </div>
    <div id="orch-hint" style="font-size:11.5px;color:var(--sub);margin-top:6px">拆解结果是 <b>AI 草案</b>：你可以修改任务描述、更换智能体、删除卡片，确认后才开始执行。</div>
  </div>

  <div class="card" id="draft-card" style="display:none">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
      <b style="font-size:14px">📋 任务卡草案</b><span class="draft-tag">AI 草案</span>
      <span style="flex:1"></span>
      <button class="btn-g" onclick="addCard()">＋ 加卡</button>
      <button class="btn-p" id="orch-run">✅ 确认执行</button>
    </div>
    <div id="cards-box"></div>
  </div>

  <div class="card" id="result-card" style="display:none">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
      <b style="font-size:14px">📊 执行结果</b>
      <span id="orch-status" class="status"></span>
      <span style="flex:1"></span>
      <span style="font-size:11px;color:var(--sub)" id="orch-meta"></span>
    </div>
    <div id="results-box"></div>
  </div>

  <div class="card">
    <b style="font-size:14px">📊 基线账</b> <span style="font-size:11px;color:var(--sub)">无基线不标已落地（P0-6 D）</span>
    <div id="stats-box" style="display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:8px"></div>
  </div>

  <div class="card">
    <b style="font-size:14px">📐 治理仪表</b> <span style="font-size:11px;color:var(--sub)">五纠偏指标（口径见每格悬停提示 · 2026-10-23）</span>
    <div id="metrics-box" style="display:grid;grid-template-columns:repeat(6,1fr);gap:8px;margin-top:8px"></div>
  </div>

  <div class="card">
    <b style="font-size:14px">🧭 意图（跨天持有）</b>
    <span style="font-size:11px;color:var(--sub)">目标/约束/成功判据 + 策略门：门内自动推进，出界呼人（AI 用人 v1）</span>
    <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
      <input id="intent-title" placeholder="意图标题（如：每周采购申请预审）" style="flex:2;min-width:220px">
      <input id="intent-next" placeholder="下一步动作（如：预审本周新增采购申请）" style="flex:2;min-width:220px">
      <select id="intent-chain" style="width:120px" title="选择价值链：按链应用默认策略门（低风险自动/高风险呼人）">
        <option value="">（无链）</option>
        <option value="A">链A 审批预审</option>
        <option value="B">链B 质量异常</option>
        <option value="C">链C 跨系统问答</option>
        <option value="D">链D 前台判断</option>
      </select>
      <input id="intent-owner" placeholder="责任人" style="width:100px">
      <label style="font-size:12px;display:flex;align-items:center;gap:4px"><input type="checkbox" id="intent-auto">强制门内自动</label>
      <button onclick="createIntent()">＋ 新建意图</button>
    </div>
    <div id="intent-list" style="margin-top:8px"></div>
  </div>

  <div class="card">
    <b style="font-size:14px">📜 编排台账</b> <span style="font-size:11px;color:var(--sub)">含自动作业异常推送（status=exception 待人工复核）</span>
    <div id="task-list" style="margin-top:8px"></div>
  </div>
</div>
<script>
var AGENTS = [];
var AGENTS_READY = false;
var CURID = 0;
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function toastMsg(m){ if(window.toast) toast(m); else alert(m); }
Promise.all([
  fetch('/api/agents').then(r=>r.json()).catch(function(){return {agents:[]};}),
  fetch('/api/agents/remote?engine=zhiwei').then(r=>r.json()).catch(function(){return {agents:[]};})
]).then(function(rs){
  var local=((rs[0]&&rs[0].agents)||[]).filter(function(a){return +a.enabled===1;});
  var remote=((rs[1]&&rs[1].agents)||[]).map(function(a){
    return Object.assign({},a,{code:a.code+'@zhiwei',name:'[智味] '+(a.name||a.code),enabled:1});
  });
  AGENTS=local.concat(remote);
  AGENTS_READY=true;
}).catch(function(){ AGENTS_READY=true; });

function cardHtml(c,i){
  var known = AGENTS.some(function(a){ return a.code===c.agent_code; });
  var remoteOpt = (!known && c.agent_code) ? '<option value="'+esc(c.agent_code)+'" selected>'+esc((c.agent_name||'🤖')+'（'+c.agent_code+'）')+'</option>' : '';
  var opts = remoteOpt + AGENTS.map(function(a){ return '<option value="'+esc(a.code)+'"'+(a.code===c.agent_code?' selected':'')+'>'+esc((a.icon||'🤖')+' '+a.name+'（'+a.code+'）')+'</option>'; }).join('');
  return '<div class="tcard" data-i="'+i+'">'
    + '<span class="seq">卡 '+(i+1)+'</span>'
    + '<button class="del" onclick="delCard('+i+')">✕ 删除</button>'
    + '<div class="trow"><label style="font-size:11.5px;color:var(--sub)">智能体</label><select class="t-agent" onchange="updCard('+i+',\'agent_code\',this.value)">'+opts+'</select></div>'
    + '<div class="trow"><label style="font-size:11.5px;color:var(--sub)">任务</label><input class="t-task" value="'+esc(c.task||'')+'" oninput="updCard('+i+',\'task\',this.value)"></div>'
    + (c.expect?'<div style="font-size:11px;color:var(--sub);margin-top:4px">预期：'+esc(c.expect)+'</div>':'')
    + '</div>';
}
function renderDraft(cards){
  var box=document.getElementById('cards-box');
  box.innerHTML=cards.map(cardHtml).join('')||'<div class="empty">无卡片 — 点「＋ 加卡」</div>';
  document.getElementById('draft-card').style.display='block';
}
function getCards(){ return (window.ORCH_CARDS||[]); }
window.updCard=function(i,k,v){ getCards()[i][k]=v; };
window.delCard=function(i){ getCards().splice(i,1); renderDraft(getCards()); };
window.addCard=function(){
  var code=(AGENTS[0]||{}).code||''; var name=(AGENTS[0]||{}).name||'';
  getCards().push({seq:getCards().length+1,agent_code:code,agent_name:name,task:'',expect:''});
  renderDraft(getCards());
};

document.getElementById('orch-plan').addEventListener('click',function(){
  var b=this; var q=document.getElementById('orch-q').value.trim();
  if(!AGENTS_READY){toastMsg('智能体清单加载中，请稍候');return;}
  if(!q){toastMsg('请输入任务描述');return;}
  b.disabled=true;b.textContent='⏳ 拆解中…';
  fetch('/api/agent/orchestrate/plan',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({query:q})})
    .then(r=>r.json()).then(j=>{
      b.disabled=false;b.textContent='🧠 拆解任务';
      if(!j.ok){toastMsg(j.error||'拆解失败');return;}
      CURID=j.id; window.ORCH_CARDS=j.cards;
      document.getElementById('orch-hint').innerHTML='拆解来源：'+(j.source==='llm'?'🧠 LLM':'📐 规则降级（A2）')+'（任务 #'+j.id+'）'+(j.dropped&&j.dropped.length?' · 已剔除无效智能体：'+esc(j.dropped.join(',')):'');
      renderDraft(j.cards);
    }).catch(function(){ b.disabled=false;b.textContent='🧠 拆解任务'; toastMsg('网络错误'); });
});
document.getElementById('orch-run').addEventListener('click',function(){
  var b=this; var cards=getCards().filter(c=>c.agent_code&&c.task);
  if(!cards.length){toastMsg('无有效卡片');return;}
  if(!confirm('确认执行 '+cards.length+' 张任务卡？（逐卡串行执行，AI 产出仅回显不落业务库）'))return;
  b.disabled=true;b.textContent='⏳ 执行中…';
  document.getElementById('result-card').style.display='block';
  document.getElementById('results-box').innerHTML='<div class="empty">⏳ 逐卡执行中…（串行，请稍候）</div>';
  fetch('/api/agent/orchestrate/confirm',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:CURID,cards:cards})})
    .then(r=>r.json()).then(j=>{
      b.disabled=false;b.textContent='✅ 确认执行';
      renderResults(j);
      loadList();
    }).catch(function(){ b.disabled=false;b.textContent='✅ 确认执行'; toastMsg('网络错误'); });
});
function renderResults(j){
  var st=document.getElementById('orch-status');
  var cls=j.status==='done'?'done':(j.status==='paused'?'paused':'running');
  st.className='status '+cls; st.textContent=(j.status==='done'?'✅ 全部完成':(j.status==='paused'?'⏸ 中途暂停':'⏳ 执行中'))+' · 执行 '+j.executed+'/'+j.total+' 卡'+(j.chain_ms?' · 耗时 '+(j.chain_ms>=1000?(j.chain_ms/1000).toFixed(1)+'s':j.chain_ms+'ms'):'')+((j.retry_count||0)>0?' · 重试 '+j.retry_count+' 次':'');
  document.getElementById('orch-meta').textContent='任务 #'+CURID+' · AI 产出仅供参考，未写入业务库';
  var box=document.getElementById('results-box');
  /* 🌐 联合摘要行（answer_digest） */
  var dig=j.answer_digest?'<div class="result" style="border-color:var(--brand2,#534AB7)"><div class="rh">🌐 联合/最终结论</div>'+esc(j.answer_digest)+'</div>':'';
  /* 📦 纠偏G：交付物区（可下载 JSON） */
  var del='';
  if(j.deliverable){
    var d=j.deliverable;
    del='<div class="result" style="border-color:var(--brand,#0f6e56)"><div class="rh">📦 交付物 · '+esc(d.type||'')+' · '+esc(String(d.cards_done||0))+'/'+esc(String(d.cards_total||0))+' 卡 · '+esc(String(Math.round((d.chain_ms||0)/100)/10))+'s</div>'
      + (d.summary?esc(d.summary):'（无摘要）')
      + (d.failed_seq?'<div style="font-size:11px;color:var(--amber,#b8860b);margin-top:4px">⏸ 断点：卡 '+d.failed_seq+'（可点「🔁 续做」从该卡继续）</div>':'')
      + '<div style="margin-top:6px"><a class="btn-g" href="/api/agent/orchestrate/deliverable?id='+CURID+'" target="_blank">⬇ 下载交付物</a></div></div>';
  }
  box.innerHTML=del+dig+((j.results||[]).map(function(r){
    var vIssues=(r.validation&&r.validation.issues&&r.validation.issues.length)?('<div style="font-size:11px;color:var(--amber,#b8860b);margin-top:4px">校验：'+esc(r.validation.issues.join('；'))+'</div>'):'';
    var retry=(r.attempts&&r.attempts.length>1)?(' · 尝试 '+r.attempts.length+' 次'):'';
    if(!r.ok) return '<div class="result err">❌ 卡 '+r.seq+'（'+esc(r.agent_code)+'）执行失败'+retry+'：'+esc(r.error||'')+vIssues+'</div>';
    return '<div class="result"><div class="rh">卡 '+r.seq+' · '+esc(r.agent_name||r.agent_code)+' · '+esc(r.model||'')+(r.duration_ms?' · '+(r.duration_ms>=1000?(r.duration_ms/1000).toFixed(1)+'s':r.duration_ms+'ms'):'')+retry+'</div>'+esc(r.answer||'（无输出）')+vIssues+'</div>';
  }).join(''))||'<div class="empty">无结果</div>';
}
/* 🔁 纠偏H：断点续做（从失败卡继续） */
function resumeTask(id){
  if(!confirm('从断点（失败卡）续做任务 #'+id+'？已完成卡的结果会作为上下文。')) return;
  toastMsg('续做中…');
  fetch('/api/agent/orchestrate/resume',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?('续做完成：'+(j.status||'')+(j.retry_count?' · 重试'+j.retry_count:'')):(j.error||'续做失败')); loadList(); loadStats(); loadMetrics(); })
    .catch(function(){toastMsg('网络错误');});
}
function loadList(){
  fetch('/api/agent/orchestrate/list').then(r=>r.json()).then(j=>{
    var ts=j.tasks||[];
    document.getElementById('task-list').innerHTML = ts.length
      ? '<table><tr><th>#</th><th>任务</th><th>状态</th><th>发起</th><th>时间</th></tr>'+ts.map(function(t){
          var c=t.status==='done'?'done':(t.status==='paused'?'paused':(t.status==='running'?'running':(t.status==='exception'?'paused':'')));
          var tag=t.status==='exception'?' <span style="font-size:10px;color:var(--red-2)">🔔 待人工复核</span>':'';
          var failTag=(t.status==='paused'&&t.fail_class)?' <span style="font-size:10px;color:var(--amber,#b8860b)">['+esc(t.fail_class)+']</span>':'';
          var retryTag=((t.retry_count||0)>0)?' <span style="font-size:10px;color:var(--sub)">重试'+t.retry_count+'</span>':'';
          var resumeBtn=t.status==='paused'?' <button class="btn-g" onclick="resumeTask('+t.id+')">🔁 续做</button>':'';
          var evalBtn=t.status==='done'?' <button class="btn-g" onclick="reportOutcome('+t.id+')">📝 结果</button>':'';
          var resolveBtn=t.status==='exception'?' <button class="btn-g" onclick="resolveException('+t.id+')">✅ 复核关闭</button>':'';
          return '<tr><td>'+t.id+'</td><td>'+esc(t.summary)+tag+failTag+retryTag+'</td><td><span class="status '+c+'">'+esc(t.status)+'</span>'+resumeBtn+evalBtn+resolveBtn+'</td><td>'+esc(t.created_by||'')+'</td><td>'+esc((t.created_at||'').slice(0,16))+'</td></tr>';
        }).join('')+'</table>'
      : '<div class="empty">暂无编排任务</div>';
  }).catch(function(){});
}
function resolveException(id){
  if(!confirm('确认该异常已人工复核处理并关闭？')) return;
  fetch('/api/agent/orchestrate/exception/resolve',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,note:'人工复核关闭（orchestrate 台账）'})})
    .then(r=>r.json()).then(j=>{ toastMsg(j.ok?'异常已复核关闭':(j.error||'关闭失败')); loadList(); loadStats(); }).catch(function(){toastMsg('网络错误');});
}

/* 📊 P0-6 D 基线账：自动化率/时效/异常拦截（OrchestrateService::stats 聚合） */
function loadStats(){
  fetch('/api/agent/orchestrate/stats').then(r=>r.json()).then(j=>{
    if(!j.ok){ return; }
    var s=j.stats||{};
    document.getElementById('stats-box').innerHTML =
      '<div class="tcard" style="margin:0;text-align:center"><b style="font-size:18px;color:var(--brand,#0f6e56)">'+s.auto_rate+'%</b><div style="font-size:11px;color:var(--sub)">自动化率（链无人工介入完成占比）</div></div>'
      +'<div class="tcard" style="margin:0;text-align:center"><b style="font-size:18px">'+(s.avg_ms>=1000?(s.avg_ms/1000).toFixed(1)+'s':s.avg_ms+'ms')+'</b><div style="font-size:11px;color:var(--sub)">平均链时效</div></div>'
      +'<div class="tcard" style="margin:0;text-align:center"><b style="font-size:18px;color:'+(s.exceptions>0?'var(--amber,#b8860b)':'var(--brand,#0f6e56)')+'">'+s.exceptions+'</b><div style="font-size:11px;color:var(--sub)">异常拦截</div></div>'
      +'<div class="tcard" style="margin:0;text-align:center"><b style="font-size:18px">'+s.resolved+'/'+s.exceptions+'</b><div style="font-size:11px;color:var(--sub)">已复核/待复核</div></div>';
  }).catch(function(){});
}
/* 📐 纠偏②（2026-10-23）：价值链四指标（口径随值返回——禁无口径报数） */
function loadMetrics(){
  fetch('/api/agent/orchestrate/metrics').then(r=>r.json()).then(function(j){
    if(!j.ok){ return; }
    var m=j.metrics||{};
    function tile(key,label,color){
      var o=m[key]||{value:0}; var v=o.value; var raw=o.raw?(' ('+o.raw+')'):'';
      var unit=(key==='avg_ms')?(v>=1000?(v/1000).toFixed(1)+'s':v+'ms'):(v+((o.unit)||''));
      return '<div class="tcard" style="margin:0;text-align:center" title="'+(o.definition||'')+'"><b style="font-size:18px;color:'+(color||'inherit')+'">'+unit+'</b><div style="font-size:11px;color:var(--sub)">'+label+raw+'</div></div>';
    }
    var fc=m.fail_classes&&m.fail_classes.value?m.fail_classes.value:{};
    var fcTxt=Object.keys(fc).length?Object.keys(fc).map(function(k){return k+'×'+fc[k];}).join(' · '):'无';
    document.getElementById('metrics-box').innerHTML =
        tile('completion_rate','完成率（闭环北极星）','var(--brand,#0f6e56)')
      + tile('auto_complete_rate','自动完成率（阈值≥75%）','var(--brand,#0f6e56)')
      + tile('takeover_rate_threshold','接管率（阈值<20%）','var(--amber,#b8860b)')
      + tile('mau_rate','月活跃率（阈值≥70%）','var(--brand,#0f6e56)')
      + tile('value_total','避免损失合计（元）')
      + tile('shadow_actions','影子覆盖动作数')
      + tile('eval_coverage','评估覆盖率（结果回填）')
      + tile('task_outcome_rate','链路结果回填率')
      + tile('retry_success_rate','重试成功率')
      + tile('resume_rate','续做成功率')
      + tile('active_day_rate','常态化（14天活跃率）')
      + tile('agent_coverage','活跃员工率')
      + tile('accept_rate','建议采纳率')
      + tile('avg_ms','平均链时效')
      + tile('owner_coverage','问责覆盖率','var(--red-2,#c0392b)')
      + '<div style="grid-column:1/-1;font-size:11px;color:var(--sub);margin-top:4px">失败分类：'+esc(fcTxt)+' · 生成 '+esc(j.generated_at||'')+'</div>';
  }).catch(function(){});
}

/* 🧭 纠偏A/C（2026-10-23）：意图列表 + 新建 + 推进 + 放行 + 轨迹 */
function createIntent(){
  var t=document.getElementById('intent-title').value.trim();
  var n=document.getElementById('intent-next').value.trim();
  var o=document.getElementById('intent-owner').value.trim()||'待指派';
  var auto=document.getElementById('intent-auto').checked;
  var chain=(document.getElementById('intent-chain')||{}).value||'';
  if(!t){ toastMsg('请填意图标题'); return; }
  var body={title:t,next_action:n,owner:o,chain:chain};
  if(auto){ body.checkpoint_policy={auto_confirm:true,interval_hours:24}; }
  fetch('/api/intent/create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})
    .then(r=>r.json()).then(j=>{
      toastMsg(j.ok?('意图已创建 #'+j.id+(chain?(' · 链'+chain):'')):(j.error||'创建失败'));
      if(j.ok){ document.getElementById('intent-title').value=''; document.getElementById('intent-next').value=''; loadIntents(); }
    }).catch(function(){toastMsg('网络错误');});
}
function loadIntents(){
  fetch('/api/intent/list?limit=20').then(r=>r.json()).then(function(j){
    var its=(j.intents||[]);
    document.getElementById('intent-list').innerHTML = its.length
      ? '<table><tr><th>#</th><th>链</th><th>意图</th><th>状态</th><th>下一步</th><th>下次</th><th>操作</th></tr>'+its.map(function(it){
          var op='<button class="btn-g" onclick="advanceIntent('+it.id+')">▶ 推进</button>';
          if(it.state==='waiting_human'){ op='<button class="btn-g" onclick="resumeIntent('+it.id+')">✅ 放行</button>'; }
          op+=' <button class="btn-g" onclick="showTraces('+it.id+')">🧭 轨迹</button>';
          op+=' <button class="btn-g" onclick="showAssets('+it.id+')">🧾 资产</button>';
          return '<tr><td>'+it.id+'</td><td>'+esc(it.chain||'—')+'</td><td>'+esc(it.title)+'</td><td>'+esc(it.state)+'</td><td>'+esc(it.next_action||'')+'</td><td>'+esc((it.next_run_at||'').slice(5,16))+'</td><td>'+op+'</td></tr>';
        }).join('')+'</table>'
      : '<div class="empty">暂无意图（新建一个：目标+下一步，门内自动推进）</div>';
  }).catch(function(){});
}
function advanceIntent(id){
  toastMsg('推进中…');
  fetch('/api/intent/advance',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(r=>r.json()).then(function(j){
      var msg = j.ok ? (j.queued ? '已入队：调度器后台执行（intent-tick）' : ('已推进：'+(j.state||j.final||'')+(j.task_id?' · 任务#'+j.task_id:''))) : (j.error||'推进失败');
      toastMsg(msg); loadIntents(); loadList(); loadStats(); loadMetrics();
    })
    .catch(function(){toastMsg('网络错误');});
}
function resumeIntent(id){
  fetch('/api/intent/resume',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,note:'人工放行（orchestrate 意图卡）'})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?'已放行，下一轮自动推进':(j.error||'放行失败')); loadIntents(); }).catch(function(){toastMsg('网络错误');});
}
function showTraces(id){
  fetch('/api/intent/traces?id='+id).then(r=>r.json()).then(function(j){
    var ts=(j.traces||[]);
    if(!ts.length){ toastMsg('该意图暂无轨迹'); return; }
    alert(ts.map(function(t){ return '#'+t.id+' ['+t.subject_type+'] '+t.chosen+(t.rejected_reason?' ｜ 否：'+t.rejected_reason:'')+(t.outcome?' ｜ 结果：'+String(t.outcome).slice(0,60):''); }).join('\n'));
  }).catch(function(){toastMsg('网络错误');});
}
/* 🧾 纠偏J：任务资产（意图下的任务+轨迹+交付物） */
function showAssets(intentId){
  fetch('/api/agent/orchestrate/assets?intent_id='+intentId).then(r=>r.json()).then(function(j){
    var ts=(j.tasks||[]);
    if(!ts.length){ toastMsg('该意图暂无任务资产'); return; }
    alert(ts.map(function(t){
      var dl=t.deliverable&&t.deliverable.summary?(' ｜ 交付：'+String(t.deliverable.summary).slice(0,50)):'';
      return '#'+t.id+' '+t.status+'（重试'+(t.retry_count||0)+'/续做'+(t.resumed_count||0)+'）'+dl+' ｜ 轨迹'+((t.traces||[]).length)+'条';
    }).join('\n'));
  }).catch(function(){toastMsg('网络错误');});
}

/* 📝 纠偏L2：结果回填（Evals）——把“做完”变成“做对了” */
function reportOutcome(id){
  var outcome=prompt('这条链做完后，业务上发生了什么？（如：3 张卡点单已人工处置，无延期）');
  if(outcome===null) return;
  if(!outcome.trim()){ toastMsg('结果描述不能为空'); return; }
  var metric=prompt('可量化指标（可选，如：交付准时率 92%）')||'';
  fetch('/api/agent/orchestrate/outcome',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({task_id:id,outcome:outcome,metric:metric})})
    .then(r=>r.json()).then(function(j){ toastMsg(j.ok?'结果已回填（评估覆盖率+1）':(j.error||'回填失败')); loadMetrics(); })
    .catch(function(){toastMsg('网络错误');});
}

loadList();
loadStats();
loadMetrics();
loadIntents();
</script>
</body>
</html>
