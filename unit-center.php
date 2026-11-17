<?php
/** ⚖️ 单位换算工作台（老路 2026-08-15：第二批⑥——SAP 单位换算体系，影响 MRP/配方数量计算）
 * 换算系数：1 fromunit = conversionfactor × tounit；反向自动推导；链式最多 2 跳 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>⚖️ 单位换算 · 策元本体</title>
<link rel="stylesheet" href="/assets/unit-center.css?v=20260818">
<script src="/assets/toast.js"></script><script src="/assets/export-csv.js"></script>
<?php /* 🔴 DM-S4/t14 ②：补缓存令牌（防复燃 F1 假阳性）—— 与 sales-center.php / form-biz-center.php 三页一致
   口径：只改引用行的令牌，**app-modal.js 内容一行未改**。 */ ?>
<script src="/assets/js/app-modal.js?v=<?= @filemtime(__DIR__ . '/assets/js/app-modal.js') ?: '20260913' ?>"></script></head>
<body>
<div class="top">
  <h1>⚖️ 单位换算</h1>
  <span class="sub">SAP 单位换算体系 · 1 源单位 = 系数 × 目标单位 · 反向自动推导 · 链式可达 · 影响 MRP/配方数量计算</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/form.php?f=f-unit-conversion">🧾 换算主数据</a>
    <a class="btn btn-g" href="/mrp-center.php">⚡ MRP 计划层</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" id="cRule">0</div><div class="t">换算规则</div></div>
    <div class="card"><div class="n" style="color:var(--brand2)" id="cUnit">0</div><div class="t">涉及单位</div></div>
    <div class="card"><div class="n" style="color:#BA7517" id="cChain">0</div><div class="t">可链式互换算</div></div>
    <div class="card"><div class="n" style="color:var(--brand)" id="cKnown">0</div><div class="t">单位对（含反向）</div></div>
  </div>
  <div class="panel">
    <div class="sec-t">🔢 单位换算器（直接 / 反向 / 链式自动寻路）</div>
    <div class="conv">
      <div><label style="font-size:11px;color:var(--sub)">数量</label><input id="qty" type="number" step="any" value="1" oninput="convert()"></div>
      <div><label style="font-size:11px;color:var(--sub)">源单位</label><select id="fromU" onchange="convert()"></select></div>
      <div class="eq">=</div>
      <div><label style="font-size:11px;color:var(--sub)">目标单位</label><select id="toU" onchange="convert()"></select></div>
      <div class="res" id="res">—</div>
    </div>
    <div id="convMsg" style="color:var(--sub)">选择单位后实时换算；可跨单位链式换算（如 箱→瓶→mL，最多 2 跳）</div>
  </div>
  <div class="panel">
    <div class="sec-t">➕ 新增换算规则（反向自动推导，无需重复维护）</div>
    <div class="newform">
      <div><label>源单位</label><select id="nFrom"><option>kg</option><option>g</option><option>t</option><option>L</option><option>mL</option><option>个</option><option>箱</option><option>包</option><option>袋</option><option>瓶</option><option>桶</option></select></div>
      <div><label>目标单位</label><select id="nTo"><option>kg</option><option>g</option><option>t</option><option>L</option><option>mL</option><option>个</option><option>箱</option><option>包</option><option>袋</option><option>瓶</option><option>桶</option></select></div>
      <div><label>换算系数（1源 = 系数×目标）</label><input id="nFactor" type="number" step="any" placeholder="如 1000"></div>
      <div><label>说明</label><input id="nRemark" placeholder="如 1箱=12瓶"></div>
      <button class="btn btn-p" onclick="addRule()">➕ 新增</button>
    </div>
    <span id="newMsg" style="font-size:12px;display:block;margin-top:6px"></span>
  </div>
  <div class="panel">
    <div class="bar" style="display:flex;gap:8px;margin-bottom:12px;align-items:center">
      <div class="sec-t" style="margin:0">📋 换算规则</div>
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tb tbody','单位换算_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 单位" style="flex:1;max-width:260px;margin-left:auto;padding:7px 11px;border:1px solid var(--line);border-radius:8px;font-size:12.5px" oninput="render()">
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr><th>源单位</th><th>目标单位</th><th>换算系数</th><th>反向（自动）</th><th>示例</th></tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无换算规则，用上方表单新增（如 kg→g 1000）</div>
  </div>
  <div style="font-size:11.5px;color:var(--sub)">💡 换算逻辑：直接规则（from→to）→ 反向推导（to→from = 1/系数）→ 链式寻路（经中间单位，最多 2 跳，如 箱→瓶→mL）。MRP 计划订单单位已跟随物料基础单位（baseunit），单位换算主数据为跨单位统一计算提供基础。</div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS=[], UNITS=[];
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function load(){
  fetch('/api/unit/list').then(r=>r.json()).then(function(x){
    ROWS=x.rows||[];
    var units={};
    ROWS.forEach(function(r){units[r.fromunit]=1;units[r.tounit]=1;});
    UNITS=Object.keys(units).sort();
    var selF=document.getElementById('fromU'), selT=document.getElementById('toU');
    var curF=selF.value, curT=selT.value;
    selF.innerHTML=UNITS.map(u=>'<option>'+esc(u)+'</option>').join('');
    selT.innerHTML=UNITS.map(u=>'<option>'+esc(u)+'</option>').join('');
    if(curF)selF.value=curF; if(curT)selT.value=curT;
    calcCards(); render(); convert();
  });
}
function calcCards(){
  document.getElementById('cRule').textContent=ROWS.length;
  document.getElementById('cUnit').textContent=UNITS.length;
  var known=ROWS.filter(function(r){return r.reverse!==null;}).length;
  var chain=ROWS.filter(function(r){return r.reverse_steps>1;}).length;
  document.getElementById('cChain').textContent=chain;
  document.getElementById('cKnown').textContent=known+ROWS.length;
}
function render(){
  var kw=(document.getElementById('kw').value||'').trim();
  var rows=ROWS.filter(function(r){return !kw||r.fromunit.indexOf(kw)>=0||r.tounit.indexOf(kw)>=0;});
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    var ex='1 '+esc(r.fromunit)+' = '+esc(r.conversionfactor)+' '+esc(r.tounit);
    return '<tr><td><b>'+esc(r.fromunit)+'</b></td><td>'+esc(r.tounit)+'</td>'+
      '<td style="font-weight:600">'+esc(r.conversionfactor)+'</td>'+
      '<td>'+(r.reverse!==null?'<span class="tag green">1 '+esc(r.tounit)+' = '+esc(r.reverse)+' '+esc(r.fromunit)+(r.reverse_steps>1?'（链式）':'')+'</span>':'<span class="tag">需补充反向</span>')+'</td>'+
      '<td style="font-size:11px;color:var(--sub)">'+ex+'</td></tr>';
  }).join('');
}
function convert(){
  var from=document.getElementById('fromU').value;
  var to=document.getElementById('toU').value;
  var qty=parseFloat(document.getElementById('qty').value);
  var m=document.getElementById('convMsg'), res=document.getElementById('res');
  if(!from||!to){res.textContent='—';return;}
  if(isNaN(qty))qty=0;
  fetch('/api/unit/convert',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({from:from,to:to,quantity:qty})}).then(r=>r.json()).then(function(x){
    if(x.ok){
      res.innerHTML='<span style="color:var(--brand2)">'+x.result+' '+esc(to)+'</span>';
      m.textContent='✅ '+x.msg+(x.steps>1?'（链式 '+esc(x.path)+'）':'');
      m.style.color='var(--brand)';
    }else{
      res.textContent='—';
      m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';
    }
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
function addRule(){
  var from=document.getElementById('nFrom').value;
  var to=document.getElementById('nTo').value;
  var factor=parseFloat(document.getElementById('nFactor').value);
  var remark=document.getElementById('nRemark').value.trim();
  var m=document.getElementById('newMsg');
  if(!factor||factor<=0){toast('请填换算系数（>0）');return;}
  m.textContent='⏳ 新增中...';m.style.color='var(--amber)';
  fetch('/api/unit/create',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({fromunit:from,tounit:to,conversionfactor:factor,remark:remark})}).then(r=>r.json()).then(function(x){
    if(x.ok){m.textContent='✅ '+x.msg;m.style.color='var(--brand)';document.getElementById('nFactor').value='';document.getElementById('nRemark').value='';load();}
    else{m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
load();
</script>
</body>
</html>
