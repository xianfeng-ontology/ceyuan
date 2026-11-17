<?php
/** 📋 盘点工作台（老路 2026-08-15：第二批⑤——盘点单→差异→盘盈亏凭证）
 * 链：建盘点单（账面从台账带出）→ ✏️录入实盘（自动差异）→ 📤差异过账（盘点盈/亏凭证修正台账） */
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
<title>📋 盘点工作台 · 策元本体</title>
<link rel="stylesheet" href="/assets/count-center.css?v=20260818">
<script src="/assets/toast.js"></script><script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>📋 盘点工作台</h1>
  <span class="sub">建盘点单（账面带出）→ ✏️录入实盘 → 自动差异 → 📤盘盈亏凭证过账（台账修正为实盘数）</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/stock-center.php">📊 库存台账</a>
    <a class="btn btn-g" href="/matdoc-center.php">📦 物料异动</a>
    <a class="btn btn-g" href="/sales-center.php">🚚 销售执行台</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" id="cAll">0</div><div class="t">盘点单总数</div></div>
    <div class="card"><div class="n" style="color:#8A8A85" id="cTodo">0</div><div class="t">待盘点</div></div>
    <div class="card"><div class="n" style="color:#BA7517" id="cDiff">0</div><div class="t">已录入待过账</div></div>
    <div class="card"><div class="n" style="color:var(--brand)" id="cDone">0</div><div class="t">已过账</div></div>
  </div>
  <div class="panel" style="background:#EAF3DE">
    <div class="sec-t">🆕 创建盘点单（账面数量自动从库存台账带出）</div>
    <div class="create-box">
      <select id="cLoc"><option value="">选择库存地点 *</option></select>
      <select id="cType">
        <option>周期性盘点</option><option>年度盘点</option><option>抽样盘点</option>
      </select>
      <button class="btn btn-p" onclick="createCount()">📋 一键创建盘点单</button>
      <span class="info" id="cInfo">选择库存地点 → 带出该库位全部物料账面数量 → 创建盘点单</span>
    </div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tb tbody','盘点单_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 盘点单号 / 库位 / 物料" oninput="render()">
      <select id="fSt" onchange="render()">
        <option value="">状态·全部</option>
        <option>待盘点</option><option>已录入</option><option>已过账</option><option>已取消</option>
      </select>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr>
        <th>盘点单</th><th>范围</th><th>账面</th><th>差异</th><th>📋建单</th><th>✏️录入</th><th>📤过账</th><th>操作</th>
      </tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无盘点单，从上方选择库存地点创建</div>
  </div>
  <div style="font-size:11.5px;color:var(--sub)">💡 盘点逻辑：建单时账面数量从台账带出（bookquantity）→ 录入实盘（countedquantity）→ 差异 = 实盘−账面（盘盈+/盘亏−）→ 过账按差异生成「盘点盈」入库 /「盘点亏」出库凭证，台账余额修正为实盘数。SAP 移动类型体系直接挂载（MaterialDocService 共享过账引擎）。</div>
</div>
<!-- 录入弹层 -->
<div class="layer" id="enterLayer">
  <div class="box">
    <h3>✏️ 录入实盘数量 <span id="eNo" style="font-size:12px;color:var(--sub)"></span></h3>
    <table><thead><tr><th>行</th><th>物料</th><th>账面数量</th><th>实盘数量</th><th>差异</th><th>批次/库位</th></tr></thead><tbody id="enterTb"></tbody></table>
    <div class="acts2">
      <button class="btn btn-g" onclick="closeLayer('enterLayer')">取消</button>
      <button class="btn btn-p" onclick="doEnter()">保存实盘</button>
    </div>
    <span id="enterMsg"></span>
  </div>
</div>
<!-- 详情弹层 -->
<div class="layer" id="detLayer">
  <div class="box">
    <h3>📋 盘点单详情 <span id="dNo" style="font-size:12px;color:var(--sub)"></span></h3>
    <div id="detBody"></div>
    <div class="acts2"><button class="btn btn-g" onclick="closeLayer('detLayer')">关闭</button></div>
  </div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS=[];
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s,c){return '<span class="tag '+(c||'')+'">'+esc(s)+'</span>';}
function step(label,state){var cls=state==='done'?'done':(state==='run'?'run':(state==='stop'?'stop':'todo'));return '<span class="step '+cls+'"><span class="dot"></span>'+esc(label)+'</span>';}
function diffHtml(v){
  var n=parseFloat(v)||0;
  if(Math.abs(n)<0.001)return '<span style="color:#8A8A85">0</span>';
  return n>0?'<span class="diff-plus">盘盈 +'+n+'</span>':'<span class="diff-minus">盘亏 '+n+'</span>';
}
function stages(r){
  var st=r.countingstatus;
  if(st==='已取消')return['stop','stop','stop'];
  return ['done', st==='已过账'?'done':(st==='已录入'?'run':'todo'), st==='已过账'?'done':(st==='已录入'?'run':'todo')];
}
function actBtn(r){
  var a=[], st=r.countingstatus;
  if(st==='待盘点'){ a.push('<a class="op w" href="javascript:void(0)" onclick="openEnter('+r.id+')">✏️ 录入实盘</a>'); }
  if(st==='已录入'){ a.push('<a class="op d" href="javascript:void(0)" onclick="doPost('+r.id+')">📤 差异过账</a>'); }
  if(st!=='已过账'&&st!=='已取消'){ a.push('<a class="op" href="javascript:void(0)" onclick="doCancel('+r.id+')">✖ 取消</a>'); }
  a.push('<a class="op" href="javascript:void(0)" onclick="openDet('+r.id+')">查看</a>');
  return '<div class="acts">'+a.join('')+'</div>';
}
function render(){
  var kw=(document.getElementById('kw').value||'').trim();
  var fSt=document.getElementById('fSt').value;
  var rows=ROWS.filter(function(r){
    if(kw){var hay=r.physicalinventorydocument+r.storagelocation+r.firstmaterial+r.firstmatname;if(hay.indexOf(kw)<0)return false;}
    if(fSt&&r.countingstatus!==fSt)return false;
    return true;
  });
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    var s=stages(r);
    var stTag={ '待盘点':'gray','已录入':'warn','已过账':'ok','已取消':'stop'}[r.countingstatus]||'gray';
    var pgi=r.differencepostingstatus==='已过账'?('<br><span style="font-size:10.5px;color:var(--brand)">凭证 '+esc(r.materialdocument||'')+'</span>'):'';
    return '<tr><td><a class="op" style="font-weight:600" href="javascript:void(0)" onclick="openDet('+r.id+')">'+esc(r.physicalinventorydocument)+'</a>'+
      '<br><span style="font-size:10.5px">'+tag(r.countingstatus,stTag)+'</span></td>'+
      '<td>'+esc(r.storagelocation||'—')+'<br><span style="font-size:11px;color:#888">'+esc(r.inventorycounttype||'')+' · '+r.items+' 行</span></td>'+
      '<td class="qty">'+r.book_total+'</td>'+
      '<td>'+diffHtml(r.diff_total)+'</td>'+
      '<td>'+step('📋建单',s[0])+'</td>'+
      '<td>'+step('✏️录入',s[1])+'</td>'+
      '<td>'+step('📤过账',s[2])+pgi+'</td>'+
      '<td>'+actBtn(r)+'</td></tr>';
  }).join('');
}
function calcCards(){
  document.getElementById('cAll').textContent=ROWS.length;
  document.getElementById('cTodo').textContent=ROWS.filter(r=>r.countingstatus==='待盘点').length;
  document.getElementById('cDiff').textContent=ROWS.filter(r=>r.countingstatus==='已录入').length;
  document.getElementById('cDone').textContent=ROWS.filter(r=>r.differencepostingstatus==='已过账').length;
}
function load(){
  fetch('/api/count/list').then(r=>r.json()).then(function(x){ROWS=x.rows||[];render();calcCards();});
}
function loadLocs(){
  fetch('/api/count/locations').then(r=>r.json()).then(function(x){
    var sel=document.getElementById('cLoc');
    sel.innerHTML='<option value="">选择库存地点 *</option>'+(x.rows||[]).map(function(l){
      return '<option value="'+esc(l.storagelocation)+'">'+esc(l.storagelocation)+'（'+l.materials+' 物料 · 账面合计 '+l.qty+'）</option>';
    }).join('');
  });
}
function doPost(path,body,cb){
  fetch(path,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}).then(r=>r.json()).then(cb)
  .catch(function(){toast('❌ 请求失败');});
}
function createCount(){
  var loc=document.getElementById('cLoc').value;
  if(!loc){toast('请选择库存地点');return;}
  if(!confirm('为库位 '+loc+' 创建盘点单（带出该库位全部物料账面数量）？'))return;
  var m=document.getElementById('cInfo');m.textContent='⏳ 创建中...';m.style.color='var(--amber)';
  doPost('/api/count/create',{storagelocation:loc,inventorycounttype:document.getElementById('cType').value},function(x){
    if(x.ok){m.textContent='✅ '+x.msg;m.style.color='var(--brand)';load();}
    else{m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';}
  });
}
var cur=null;
function openEnter(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;cur=r;
  document.getElementById('eNo').textContent=r.physicalinventorydocument;
  fetch('/api/count/detail?physicalinventorydocument='+encodeURIComponent(r.physicalinventorydocument)).then(r=>r.json()).then(function(x){
    document.getElementById('enterTb').innerHTML=(x.items||[]).map(function(it){
      var def=it.countedquantity!==''&&it.countedquantity!=null?it.countedquantity:it.bookquantity;
      return '<tr><td>'+esc(it.item_no)+'</td><td>'+esc(it.material)+'<br><span style="font-size:10.5px;color:#888">'+esc(it.materialname||'')+'</span></td>'+
        '<td class="qty">'+esc(it.bookquantity)+' '+esc(it.baseunit)+'</td>'+
        '<td><input data-no="'+esc(it.item_no)+'" type="number" step="0.001" value="'+esc(def)+'"></td>'+
        '<td class="diffCell">—</td>'+
        '<td>'+esc(it.batch||'—')+' / '+esc(it.storagelocation||'—')+'</td></tr>';
    }).join('');
    bindDiffCalc();
    document.getElementById('enterMsg').textContent='';
    document.getElementById('enterLayer').style.display='flex';
  });
}
function bindDiffCalc(){
  document.querySelectorAll('#enterTb tr').forEach(function(tr){
    var inp=tr.querySelector('input');
    var book=parseFloat(tr.children[2].textContent)||0;
    inp.addEventListener('input',function(){
      var v=parseFloat(inp.value)||0;
      var d=Math.round((v-book)*1000)/1000;
      var cell=tr.querySelector('.diffCell');
      if(Math.abs(d)<0.001)cell.innerHTML='<span style="color:#8A8A85">0</span>';
      else if(d>0)cell.innerHTML='<span class="diff-plus">盘盈 +'+d+'</span>';
      else cell.innerHTML='<span class="diff-minus">盘亏 '+d+'</span>';
    });
  });
}
function doEnter(){
  if(!cur)return;
  var items=[];
  document.querySelectorAll('#enterTb input').forEach(function(inp){
    items.push({item_no:inp.dataset.no,countedquantity:parseFloat(inp.value)||0});
  });
  var m=document.getElementById('enterMsg');m.textContent='⏳ 保存中...';m.style.color='var(--amber)';
  doPost('/api/count/enter',{physicalinventorydocument:cur.physicalinventorydocument,items:items},function(x){
    if(x.ok){m.textContent='✅ '+x.msg;m.style.color='var(--brand)';setTimeout(function(){closeLayer('enterLayer');load();},700);}
    else{m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';}
  });
}
function doPostCount(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;
  if(!confirm('盘点单 '+r.physicalinventorydocument+' 差异过账？差异合计 '+r.diff_total+'（盘盈入库+/盘亏出库−，台账修正为实盘数）'))return;
  doPost('/api/count/post',{physicalinventorydocument:r.physicalinventorydocument},function(x){
    if(x.ok){toast('✅ '+x.msg);load();}else toast('❌ '+x.msg);
  });
}
function doCancel(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;
  var reason=prompt('取消盘点单 '+r.physicalinventorydocument+' 的原因（选填）：','');
  if(reason===null)return;
  doPost('/api/count/cancel',{physicalinventorydocument:r.physicalinventorydocument,reason:reason||''},function(x){
    if(x.ok){toast('✅ '+x.msg);load();}else toast('❌ '+x.msg);
  });
}
function openDet(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;
  fetch('/api/count/detail?physicalinventorydocument='+encodeURIComponent(r.physicalinventorydocument)).then(r=>r.json()).then(function(x){
    document.getElementById('dNo').textContent=x.physicalinventorydocument;
    var h='<div style="display:grid;grid-template-columns:1fr 1fr;gap:6px 14px;font-size:12px;margin-bottom:10px">'+
      '<span>类型：<b>'+esc(x.inventorycounttype)+'</b></span><span>库位：'+esc(x.storagelocation)+'</span>'+
      '<span>盘点日期：'+esc(x.countdate)+'</span><span>状态：'+esc(x.countingstatus)+' / 差异过账：'+esc(x.differencepostingstatus)+'</span>'+
      (x.materialdocument?'<span>凭证：<b>'+esc(x.materialdocument)+'</b></span>':'')+'</div>';
    h+='<table><thead><tr><th>行</th><th>物料</th><th>账面</th><th>实盘</th><th>差异</th><th>批次/库位</th></tr></thead><tbody>'+
      (x.items||[]).map(function(it){
        return '<tr><td>'+esc(it.item_no)+'</td><td>'+esc(it.material)+'<br><span style="font-size:10.5px;color:#888">'+esc(it.materialname||'')+'</span></td>'+
          '<td>'+esc(it.bookquantity)+' '+esc(it.baseunit)+'</td><td>'+esc(it.countedquantity||'—')+'</td>'+
          '<td>'+diffHtml(it.differencequantity)+'</td>'+
          '<td>'+esc(it.batch||'—')+' / '+esc(it.storagelocation||'—')+'</td></tr>';
      }).join('')+'</tbody></table>';
    document.getElementById('detBody').innerHTML=h;
    document.getElementById('detLayer').style.display='flex';
  });
}
function closeLayer(id){document.getElementById(id).style.display='none';}
load();loadLocs();
</script>
</body>
</html>
