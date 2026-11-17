<?php
/** 🧭 作业引导中心（老路 2026-08-15：⑨ 语音+引导+决策一体化）
 * 能听能点不手录：输入/语音说人话 → 意图识别 → 业务状态感知 → 步骤引导 → 一键跳转
 */
require_once __DIR__ . '/core/GuideService.php';
$scenes = GuideService::sceneList();
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>🧭 作业引导中心 · 策元</title>
<link rel="stylesheet" href="/assets/guide-center.css?v=20260818">
</head>
<body>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
</script>
<div class="wrap">
  <div class="head">
    <h1>🧭 作业引导中心</h1>
    <span class="tag">说人话 → 系统引导你完成作业 · 全业务链状态感知</span>
  </div>

  <div class="askbar">
    <div class="row1">
      <input id="q" placeholder="说点什么…如：我要发货 / 盘点 / 开票 / 我要做交付单" autocomplete="off" onkeydown="if(event.key==='Enter')ask()">
      <button onclick="ask()">🧭 引导我</button>
    </div>
    <div class="hint">💡 试试说：「我要发货」「盘点」「开票」「退货」「冲销」「查库存」——系统会告诉你当前业务状态、分几步做、每步跳哪。</div>
  </div>

  <div class="scenes" id="scenes"></div>

  <div class="empty" id="empty" style="display:none">💬 输入或语音说出你要做的作业，我带你一步步完成</div>

  <div class="result" id="result"></div>
  <div class="notfound" id="notfound"></div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
var SCENES = <?php echo json_encode($scenes, JSON_UNESCAPED_UNICODE); ?>;
function renderScenes(){
  document.getElementById('scenes').innerHTML = SCENES.map(function(s){
    return '<div class="scene-card" onclick="doScene(\''+s.scene+'\')"><div class="ic">'+s.icon+'</div><div class="nm">'+esc(s.name)+'</div></div>';
  }).join('');
}
function doScene(key){
  var s = SCENES.find(function(x){return x.scene===key;});
  if(!s) return;
  document.getElementById('q').value = s.actions[0];
  ask();
}
function ask(){
  var q = document.getElementById('q').value.trim();
  if(!q) return;
  document.getElementById('empty').style.display='none';
  document.getElementById('notfound').className='notfound';
  document.getElementById('result').className='result';
  fetch('/api/guide/ask',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({text:q})})
    .then(function(r){return r.json();})
    .then(function(d){
      if(!d.ok){
        document.getElementById('notfound').textContent = '💬 ' + (d.msg||'没听懂');
        document.getElementById('notfound').className='notfound show';
        return;
      }
      renderResult(d);
    })
    .catch(function(e){ document.getElementById('notfound').textContent='❌ 服务异常：'+e.message; document.getElementById('notfound').className='notfound show'; });
}
function renderResult(d){
  var st = d.state||{};
  var states = [];
  if(st.so_total!=null) states.push('销售订单 <b>'+st.so_total+'</b> 单');
  if(st.so_by_status && st.so_by_status['已发货']>0) states.push('已发货待开票 <b>'+st.so_by_status['已发货']+'</b>');
  if(st.so_by_status && st.so_by_status['待发货']>0) states.push('待发货 <b>'+st.so_by_status['待发货']+'</b>');
  if(st.delivery_open!=null) states.push('未过账交付单 <b>'+st.delivery_open+'</b>');
  if(st.matdoc_today!=null) states.push('今日凭证 <b>'+st.matdoc_today+'</b> 笔');
  if(st.stock_low!=null) states.push('低库存 <b>'+st.stock_low+'</b> 项');
  var stepsHtml = d.steps.map(function(s){
    return '<div class="step"><div class="no">'+s.step+'</div>'+
      '<div class="info"><div class="nm">'+esc(s.name)+'</div><div class="tip">'+esc(s.tip)+'</div></div>'+
      '<a href="'+esc(s.url)+'" target="_blank">'+esc(s.btn)+' →</a></div>';
  }).join('');
  var adviceHtml = d.advice.length ? '<div class="advice"><b>💡 决策建议</b><ul>' + d.advice.map(function(a){return '<li>'+esc(a)+'</li>';}).join('') + '</ul></div>' : '';
  document.getElementById('result').innerHTML =
    '<div class="r-head"><div class="big-ic">'+d.icon+'</div>'+
      '<div><div class="r-title">'+esc(d.name)+'</div>'+
      '<div class="r-sub">已识别作业 → 共 '+d.steps.length+' 步 · 目标工作台：<a href="'+esc(d.center)+'" target="_blank" style="color:var(--brand)">'+esc(d.center_name)+'</a></div></div></div>'+
    (states.length?'<div class="states">'+states.map(function(s){return '<div class="st">'+s+'</div>';}).join('')+'</div>':'')+
    '<div class="steps">'+stepsHtml+'</div>'+adviceHtml;
  document.getElementById('result').className='result show';
}
renderScenes();
</script>
</body>
</html>
