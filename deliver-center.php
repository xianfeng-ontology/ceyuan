<?php
/** 📦 交付单工作台（老路 2026-08-15：第二批④——拣配→装运→过账，衔接销售发货后）
 * 链：销售订单 → 交付单（DL）→ 🧺拣配 → 🚛装运 → 📤过账发货 PGI（601 凭证）→ 开票 */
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
<title>📦 交付单工作台 · 策元本体</title>
<link rel="stylesheet" href="/assets/deliver-center.css?v=20260818">
<script src="/assets/toast.js"></script><script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>📦 交付单工作台</h1>
  <span class="sub">销售订单 → 交付单 → 🧺拣配 → 🚛装运 → 📤过账发货（PGI · 601）→ 开票</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/sales-center.php">🚚 销售执行台</a>
    <a class="btn btn-g" href="/matdoc-center.php">📦 物料异动</a>
    <a class="btn btn-g" href="/stock-center.php">📊 库存台账</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" id="cAll">0</div><div class="t">交付单总数</div></div>
    <div class="card"><div class="n" style="color:#8A8A85" id="cPick">0</div><div class="t">待拣配</div></div>
    <div class="card"><div class="n" style="color:#BA7517" id="cShip">0</div><div class="t">待装运</div></div>
    <div class="card"><div class="n" style="color:var(--brand2)" id="cPgi">0</div><div class="t">待过账</div></div>
    <div class="card"><div class="n" style="color:var(--brand)" id="cDone">0</div><div class="t">已过账发货</div></div>
  </div>
  <div class="panel" style="background:#EAF3DE">
    <div class="sec-t">🆕 创建交付单（从销售订单生成 · 拣配→装运→过账链起点）</div>
    <div class="create-box">
      <input id="soNo" placeholder="销售订单号 *（如 SO-20260815-003）" onchange="loadSO()">
      <button class="btn btn-g" onclick="loadSO()">📄 读取订单</button>
      <button class="btn btn-p" onclick="createDv()">📦 一键创建交付单</button>
      <span class="info" id="soInfo">输入销售订单号 → 读取行项目 → 创建交付单（DL-日期-流水）</span>
    </div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tb tbody','交付单_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 交付单号 / 订单号 / 客户 / 物料" oninput="render()">
      <select id="fSt" onchange="render()">
        <option value="">状态·全部</option>
        <option>待拣配</option><option>已拣配</option><option>已装运</option>
        <option>已过账</option><option>已取消</option>
      </select>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr>
        <th>交付单</th><th>行项目</th><th>📦建单</th><th>🧺拣配</th><th>🚛装运</th><th>📤过账</th><th>操作</th>
      </tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无交付单，从上方输入销售订单号创建</div>
  </div>
  <div style="font-size:11.5px;color:var(--sub)">💡 交付链：交付单创建（DL，行项目从销售订单带入）→ 🧺拣配（登记拣配量，可部分，≤交付量）→ 🚛装运（装运点/承运商/车牌）→ 📤过账发货 PGI（按拣配量生成 601 凭证扣减台账，回写交付单+销售订单已发货）→ 开票（销售执行台）。已过账不可取消（先冲销凭证）。</div>
</div>
<!-- 拣配弹层 -->
<div class="layer" id="pickLayer">
  <div class="box">
    <h3>🧺 拣配确认 <span id="pDvNo" style="font-size:12px;color:var(--sub)"></span></h3>
    <table><thead><tr><th>行</th><th>物料</th><th>交付量</th><th>拣配量</th><th>库位</th><th>批次</th></tr></thead><tbody id="pickTb"></tbody></table>
    <div class="acts2">
      <button class="btn btn-g" onclick="closeLayer('pickLayer')">取消</button>
      <button class="btn btn-p" onclick="doPick()">确认拣配</button>
    </div>
    <span id="pickMsg"></span>
  </div>
</div>
<!-- 装运弹层 -->
<div class="layer" id="shipLayer">
  <div class="box">
    <h3>🚛 装运登记 <span id="sDvNo" style="font-size:12px;color:var(--sub)"></span></h3>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
      <div><label>装运点</label><input id="sPoint" placeholder="如 上海仓"></div>
      <div><label>装运类型</label><select id="sType"><option>整车</option><option>零担</option><option>快递</option><option>自提</option></select></div>
      <div><label>承运商</label><input id="sCarrier" placeholder="如 顺丰速运"></div>
      <div><label>车牌号</label><input id="sVeh" placeholder="如 沪A12345"></div>
      <div><label>装载日期</label><input id="sDate" type="date"></div>
      <div><label>装载时间</label><input id="sTime" type="time"></div>
    </div>
    <div class="acts2">
      <button class="btn btn-g" onclick="closeLayer('shipLayer')">取消</button>
      <button class="btn btn-p" onclick="doShip()">确认装运</button>
    </div>
    <span id="shipMsg"></span>
  </div>
</div>
<!-- 详情弹层 -->
<div class="layer" id="detLayer">
  <div class="box">
    <h3>📦 交付单详情 <span id="dDvNo" style="font-size:12px;color:var(--sub)"></span></h3>
    <div id="detBody"></div>
    <div class="acts2"><button class="btn btn-g" onclick="closeLayer('detLayer')">关闭</button></div>
  </div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS=[];
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s,c){return '<span class="tag '+(c||'')+'">'+esc(s)+'</span>';}
function step(label,state,link){
  var cls=state==='done'?'done':(state==='run'?'run':(state==='stop'?'stop':'todo'));
  var t='<span class="step '+cls+'"><span class="dot"></span>'+esc(label)+'</span>';
  if(link){t='<a href="'+link+'" style="text-decoration:none">'+t+'</a>';}
  return t;
}
function stages(r){
  var st=r.deliverystatus, ps=r.pickingstatus, gs=r.goodsmovementstatus;
  if(st==='已取消'){ return ['stop','stop','stop','stop']; }
  var b='done';                                   /* 建单即完成 */
  var p = st==='已过账'?'done':(ps!=='未拣配'?'run':'todo');
  var s = (st==='已装运'||st==='已过账')?'done':(st==='已拣配'?'run':'todo');
  var g = st==='已过账'?'done':(st==='已装运'?'run':'todo');
  return [b,p,s,g];
}
function actBtn(r){
  var a=[], st=r.deliverystatus;
  if(st==='待拣配'||st==='已拣配'){ a.push('<a class="op w" href="javascript:void(0)" onclick="openPick('+r.id+')">🧺 拣配</a>'); }
  if(st==='已拣配'){ a.push('<a class="op w" href="javascript:void(0)" onclick="openShip('+r.id+')">🚛 装运</a>'); }
  if((st==='已拣配'||st==='已装运')&&r.goodsmovementstatus!=='已过账'){ a.push('<a class="op d" href="javascript:void(0)" onclick="doPgi('+r.id+')">📤 过账发货</a>'); }
  if(st!=='已过账'&&st!=='已取消'){ a.push('<a class="op" href="javascript:void(0)" onclick="doCancel('+r.id+')">✖ 取消</a>'); }
  a.push('<a class="op" href="javascript:void(0)" onclick="openDet('+r.id+')">查看</a>');
  return '<div class="acts">'+a.join('')+'</div>';
}
function render(){
  var kw=(document.getElementById('kw').value||'').trim();
  var fSt=document.getElementById('fSt').value;
  var rows=ROWS.filter(function(r){
    if(kw){var hay=r.delivery+r.salesorder+r.soldtoparty+r.firstmaterial+r.firstmatname;if(hay.indexOf(kw)<0)return false;}
    if(fSt&&r.deliverystatus!==fSt)return false;
    return true;
  });
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    var s=stages(r);
    var itm=esc(r.firstmaterial)+'<br><span style="font-size:11px;color:#888">'+esc(r.firstmatname||'')+' x'+esc(r.firstqty||'—')+' '+esc(r.firstunit||'')+'</span>';
    if(r.items>1)itm+='<br><span style="font-size:10.5px;color:var(--warm-gray)">+'+(r.items-1)+' 行</span>';
    var stTag={ '待拣配':'gray','已拣配':'warn','已装运':'warn','已过账':'ok','已取消':'stop'}[r.deliverystatus]||'gray';
    var pgi=r.goodsmovementstatus==='已过账'?('<br><span style="font-size:10.5px;color:var(--brand)">凭证 '+esc(r.materialdocument||'')+'</span>'):'';
    return '<tr><td><a class="op" style="font-weight:600" href="javascript:void(0)" onclick="openDet('+r.id+')">'+esc(r.delivery)+'</a>'+
      '<br><span style="font-size:11px;color:#888">'+esc(r.soldtoparty||'—')+'</span>'+
      '<br><span style="font-size:10.5px">'+tag(r.deliverystatus,stTag)+'</span></td>'+
      '<td>'+itm+'</td>'+
      '<td>'+step('📦建单',s[0])+'</td>'+
      '<td>'+step('🧺拣配',s[1], r.salesorder?'':'')+'<br><span style="font-size:10.5px;color:#888">'+esc(r.pickingstatus||'')+(r.picked?' ('+esc(r.picked)+')':'')+'</span></td>'+
      '<td>'+step('🚛装运',s[2])+(r.carrier?'<br><span style="font-size:10.5px;color:#888">'+esc(r.carrier)+(r.vehiclenumber?' '+esc(r.vehiclenumber):'')+'</span>':'')+'</td>'+
      '<td>'+step('📤过账',s[3])+pgi+'</td>'+
      '<td>'+actBtn(r)+'</td></tr>';
  }).join('');
}
function calcCards(){
  document.getElementById('cAll').textContent=ROWS.length;
  document.getElementById('cPick').textContent=ROWS.filter(r=>r.deliverystatus==='待拣配').length;
  document.getElementById('cShip').textContent=ROWS.filter(r=>r.deliverystatus==='已拣配').length;
  document.getElementById('cPgi').textContent=ROWS.filter(r=>r.deliverystatus==='已装运').length;
  document.getElementById('cDone').textContent=ROWS.filter(r=>r.goodsmovementstatus==='已过账').length;
}
function load(){
  fetch('/api/delivery/list').then(r=>r.json()).then(function(x){ROWS=x.rows||[];render();calcCards();});
}
function doPost(path,body,cb){
  fetch(path,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}).then(r=>r.json()).then(cb)
  .catch(function(){toast('❌ 请求失败');});
}
/* ── 建单区 ── */
function loadSO(){
  var so=document.getElementById('soNo').value.trim();var m=document.getElementById('soInfo');
  if(!so){toast('请输入销售订单号');return;}
  m.textContent='⏳ 读取中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/so-detail?salesorder='+encodeURIComponent(so)).then(r=>r.json()).then(function(r){
    if(r.ok){m.innerHTML='✅ '+so+'（'+esc(r.soldtoparty||'—')+'·'+esc(r.status||'')+'）共 '+(r.items?r.items.length:0)+' 行，可一键创建交付单';m.style.color='var(--brand)';}
    else{m.textContent='❌ '+(r.msg||'订单不存在');m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 读取失败';m.style.color='var(--red-2)';});
}
function createDv(){
  var so=document.getElementById('soNo').value.trim();
  if(!so){toast('请输入销售订单号');return;}
  if(!confirm('为销售订单 '+so+' 创建交付单？'))return;
  doPost('/api/delivery/create',{salesorder:so},function(x){
    if(x.ok){toast('✅ '+x.msg);document.getElementById('soNo').value='';document.getElementById('soInfo').textContent='输入销售订单号 → 读取行项目 → 创建交付单（DL-日期-流水）';load();}
    else toast('❌ '+x.msg);
  });
}
/* ── 拣配 ── */
var cur=null;
function openPick(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;cur=r;
  document.getElementById('pDvNo').textContent=r.delivery;
  fetch('/api/delivery/detail?delivery='+encodeURIComponent(r.delivery)).then(r=>r.json()).then(function(x){
    document.getElementById('pickTb').innerHTML=(x.items||[]).map(function(it){
      var def=it.pickedquantity&&parseFloat(it.pickedquantity)>0?it.pickedquantity:it.deliveryquantity;
      return '<tr><td>'+esc(it.item_no)+'</td><td>'+esc(it.material)+'<br><span style="font-size:10.5px;color:#888">'+esc(it.materialname||'')+'</span></td>'+
        '<td class="qty">'+esc(it.deliveryquantity)+' '+esc(it.salesunit)+'</td>'+
        '<td><input data-no="'+esc(it.item_no)+'" data-max="'+esc(it.deliveryquantity)+'" type="number" value="'+esc(def)+'"></td>'+
        '<td>'+esc(it.storagelocation||'—')+'</td><td>'+esc(it.batch||'—')+'</td></tr>';
    }).join('');
    document.getElementById('pickMsg').textContent='';
    document.getElementById('pickLayer').style.display='flex';
  });
}
function doPick(){
  if(!cur)return;
  var items=[];
  var errs=[];
  document.querySelectorAll('#pickTb input').forEach(function(inp){
    var no=inp.dataset.no, v=parseFloat(inp.value)||0, mx=parseFloat(inp.dataset.max)||0;
    if(v<0||v>mx+0.001)errs.push('行 '+no+' 超量');
    items.push({item_no:no,pickedquantity:v});
  });
  if(errs.length){toast('❌ '+errs.join('；'));return;}
  var m=document.getElementById('pickMsg');m.textContent='⏳ 拣配中...';m.style.color='var(--amber)';
  doPost('/api/delivery/pick',{delivery:cur.delivery,items:items},function(x){
    if(x.ok){m.textContent='✅ '+x.msg;m.style.color='var(--brand)';setTimeout(function(){closeLayer('pickLayer');load();},700);}
    else{m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';}
  });
}
/* ── 装运 ── */
function openShip(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;cur=r;
  document.getElementById('sDvNo').textContent=r.delivery;
  document.getElementById('sPoint').value=r.shippingpoint||'';
  document.getElementById('sCarrier').value=r.carrier||'';
  document.getElementById('sVeh').value=r.vehiclenumber||'';
  document.getElementById('sDate').value=new Date().toISOString().slice(0,10);
  document.getElementById('sTime').value=new Date().toTimeString().slice(0,5);
  document.getElementById('shipMsg').textContent='';
  document.getElementById('shipLayer').style.display='flex';
}
function doShip(){
  if(!cur)return;
  var m=document.getElementById('shipMsg');m.textContent='⏳ 装运登记中...';m.style.color='var(--amber)';
  doPost('/api/delivery/ship',{delivery:cur.delivery,shippingpoint:document.getElementById('sPoint').value.trim(),
    shippingtype:document.getElementById('sType').value,carrier:document.getElementById('sCarrier').value.trim(),
    vehiclenumber:document.getElementById('sVeh').value.trim(),loadingdate:document.getElementById('sDate').value,
    loadingtime:document.getElementById('sTime').value},function(x){
    if(x.ok){m.textContent='✅ '+x.msg;m.style.color='var(--brand)';setTimeout(function(){closeLayer('shipLayer');load();},700);}
    else{m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';}
  });
}
/* ── 过账 ── */
function doPgi(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;
  if(!confirm('交付单 '+r.delivery+' 过账发货（按拣配量生成 601 凭证扣减台账，销售订单置为已发货）？'))return;
  doPost('/api/delivery/pgi',{delivery:r.delivery},function(x){
    if(x.ok){toast('✅ '+x.msg);load();}else toast('❌ '+x.msg);
  });
}
/* ── 取消 ── */
function doCancel(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;
  var reason=prompt('取消交付单 '+r.delivery+' 的原因（选填）：','');
  if(reason===null)return;
  doPost('/api/delivery/cancel',{delivery:r.delivery,reason:reason||''},function(x){
    if(x.ok){toast('✅ '+x.msg);load();}else toast('❌ '+x.msg);
  });
}
/* ── 详情 ── */
function openDet(id){
  var r=ROWS.find(x=>x.id===id);if(!r)return;
  fetch('/api/delivery/detail?delivery='+encodeURIComponent(r.delivery)).then(r=>r.json()).then(function(x){
    document.getElementById('dDvNo').textContent=x.delivery;
    var h='<div style="display:grid;grid-template-columns:1fr 1fr;gap:6px 14px;font-size:12px;margin-bottom:10px">'+
      '<span>来源订单：<b>'+esc(x.salesorder)+'</b></span><span>客户：'+esc(x.soldtoparty||'—')+'</span>'+
      '<span>状态：'+esc(x.deliverystatus)+' / 拣配：'+esc(x.pickingstatus)+'</span><span>过账：'+esc(x.goodsmovementstatus)+(x.materialdocument?'（凭证 '+esc(x.materialdocument)+'）':'')+'</span>'+
      '<span>装运点：'+esc(x.shippingpoint||'—')+'</span><span>承运：'+esc(x.carrier||'—')+(x.vehiclenumber?' '+esc(x.vehiclenumber):'')+'</span>'+
      '<span>装载：'+esc(x.loadingdate||'—')+'</span><span>交付日期：'+esc(r.deliverydate||'—')+'</span></div>';
    h+='<table><thead><tr><th>行</th><th>物料</th><th>交付量</th><th>拣配量</th><th>过账量</th><th>库位/批次</th></tr></thead><tbody>'+
      (x.items||[]).map(function(it){
        return '<tr><td>'+esc(it.item_no)+'</td><td>'+esc(it.material)+'<br><span style="font-size:10.5px;color:#888">'+esc(it.materialname||'')+'</span></td>'+
          '<td>'+esc(it.deliveryquantity)+' '+esc(it.salesunit)+'</td><td>'+esc(it.pickedquantity)+'</td><td>'+esc(it.goodsissuequantity)+'</td>'+
          '<td>'+esc(it.storagelocation||'—')+' / '+esc(it.batch||'—')+'</td></tr>';
      }).join('')+'</tbody></table>';
    document.getElementById('detBody').innerHTML=h;
    document.getElementById('detLayer').style.display='flex';
  });
}
function closeLayer(id){document.getElementById(id).style.display='none';}
/* ?so= 直达建单 */
(function(){
  var m=location.search.match(/[?&]so=([^&]+)/);
  if(m&&m[1]){document.getElementById('soNo').value=decodeURIComponent(m[1]);loadSO();}
})();
load();
</script>
</body>
</html>
