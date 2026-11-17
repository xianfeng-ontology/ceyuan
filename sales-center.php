<?php
/** 🚚 销售订单执行台（老路 2026-08-15：第一批③——订单→生产→发货→开票全链状态，一键触达）
 * 每单四环节状态灯：📋订单 → 🏭生产 → 🚚发货 → 🧾开票；一键开生产/发货/开票，全链链接直达 */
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
<title>🚚 销售订单执行台 · 策元本体</title>
<link rel="stylesheet" href="/assets/sales-center.css?v=20260818">
<script src="/assets/toast.js"></script><script src="/assets/export-csv.js"></script>
<?php /* 🔴 DM-S4/t14 ②：补缓存令牌（防复燃 F1 假阳性）
   由来：本轮 F1 假阳性（"档位配了不生效"）的根因之一就是【此处无令牌 ⇒ 浏览器跑旧缓存】。
        不补 ⇒ 下一个人还会踩（读到旧版 app-modal.js ⇒ 行为与源码不符 ⇒ 误判）。
   口径：与 form-biz-center.php 三页一致；只改引用行的令牌，**app-modal.js 内容一行未改**。 */ ?>
<script src="/assets/js/app-modal.js?v=<?= @filemtime(__DIR__ . '/assets/js/app-modal.js') ?: '20260913' ?>"></script>
</head>
<body>
<div class="top">
  <h1>🚚 销售订单执行台</h1>
  <span class="sub">📋订单 → 🏭生产 → 🚚发货 → 🧾开票 全链状态 · 一键触达</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/form.php?f=f-sales-order">➕ 新建销售订单</a>
    <a class="btn btn-g" href="/matdoc-center.php">📦 物料异动</a>
    <a class="btn btn-g" href="/mrp-center.php">⚡ MRP 计划层</a>
    <a class="btn btn-g" href="/stock-center.php">📊 库存台账</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" id="cAll">0</div><div class="t">销售订单总数</div></div>
    <div class="card"><div class="n" style="color:#7A4FA3" id="cProd">0</div><div class="t">待生产 / 生产中</div></div>
    <div class="card"><div class="n" style="color:#BA7517" id="cShip">0</div><div class="t">待发货</div></div>
    <div class="card"><div class="n" style="color:var(--brand2)" id="cBill">0</div><div class="t">已发货待开票</div></div>
    <div class="card"><div class="n" style="color:var(--brand)" id="cDone">0</div><div class="t">全链闭环（已开票）</div></div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tb tbody','销售订单_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 订单号 / 客户 / 物料" oninput="render()">
      <select id="fSt" onchange="render()">
        <option value="">状态·全部</option>
        <option>新建</option><option>已确认</option><option>生产中</option>
        <option>已发货</option><option>已退货</option><option>已关闭</option>
      </select>
      <select id="fStage" onchange="render()">
        <option value="">全链阶段·全部</option>
        <option value="待生产">待生产</option>
        <option value="待发货">待发货</option>
        <option value="待开票">待开票</option>
        <option value="已闭环">已闭环</option>
      </select>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr>
        <th>销售订单</th><th>行项目</th><th>📋 订单</th><th>🏭 生产</th><th>🚚 发货</th><th>🧾 开票</th><th>操作</th>
      </tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无销售订单，点「➕ 新建销售订单」开单（或去 MRP 计划层转单）</div>
  </div>
  <div class="panel">
    <div class="bar">
      <div class="sec-t" style="margin:0">🧾 开票记录</div>
      <input id="kw2" placeholder="搜索 发票号 / 订单号" style="margin-left:auto;max-width:260px" oninput="renderInv()">
    </div>
    <table>
      <thead><tr><th>发票号</th><th>销售订单</th><th>客户</th><th>开票日期</th><th>金额</th><th>状态</th><th>开票人</th></tr></thead>
      <tbody id="tbInv"></tbody>
    </table>
    <div class="empty" id="emptyInv" style="display:none">暂无开票记录</div>
  </div>
  <div style="font-size:11.5px;color:var(--sub)">💡 全链逻辑：销售订单确认 → 自产物料一键开生产订单（BOM 组件展开）→ 生产完工入库（101）→ 销售发货（601 凭证扣台账）→ 开票（sales_invoice，回写订单开票状态）。外购物料走 MRP → 采购申请 → 收货（101）后发货。发货/退货/完工在「📦 物料异动」完成。</div>
</div>
<!-- 开票弹层 -->
<div id="billLayer">
  <div id="billBox">
    <h3>🧾 开票确认</h3>
    <label>销售订单</label><input id="bSo" readonly style="background:#F6F5F1">
    <label>开票日期</label><input id="bDate" type="date" value="">
    <label>开票金额（¥，默认订单净额）</label><input id="bAmt" type="number" step="0.01">
    <div class="bill-actions">
      <button class="btn btn-g" onclick="closeBill()">取消</button>
      <button class="btn btn-p" onclick="doBill()">确认开票</button>
    </div>
    <span id="bMsg" style="font-size:11.5px;display:block;margin-top:8px"></span>
  </div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS=[], INVS=[];
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s,c){return '<span class="tag '+(c||'')+'">'+esc(s)+'</span>';}
function orderTag(st){
  var m={'新建':'gray','已确认':'blue','生产中':'warn','已发货':'ok','已退货':'stop','已关闭':'gray'};
  return tag(st, m[st]||'');
}
/* 环节灯：done=绿 / run=橙(当前环节) / todo=灰 */
function step(k,label,state,link,linkText){
  var cls=state==='done'?'done':(state==='run'?'run':(state==='stop'?'stop':'todo'));
  var t='<span class="step '+cls+'"><span class="dot"></span>'+esc(label)+'</span>';
  if(link){t='<a href="'+link+'" style="text-decoration:none" title="点击触达">'+t+'</a>';}
  if(linkText&&state==='done'){t+='<span style="font-size:11px;color:var(--brand2);margin-left:2px">'+esc(linkText)+'</span>';}
  return t;
}
function stageOf(r){
  if(r.bill.done) return '已闭环';
  if(r.ship.done) return '待开票';
  if(r.prod.done) return '待发货';
  return '待生产';
}
function actBtn(r){
  var a=[];
  var st=r.status;
  if(st==='新建'||st==='已确认'){ a.push('<a class="op" href="javascript:void(0)" onclick="confirmSO('+r.id+')">✅ 确认</a>'); }
  if(!r.prod.done && !['已发货','已退货','已关闭'].includes(st)){
    a.push('<a class="op w" href="javascript:void(0)" onclick="createProd('+r.id+')">🏭 一键开生产</a>');
  }
  if(r.prod.done && !r.ship.done && !['已发货','已退货','已关闭'].includes(st)){
    a.push('<a class="op w" href="javascript:void(0)" onclick="goShip(\''+esc(r.salesorder)+'\')">🚚 直接发货</a>');
    a.push('<a class="op" href="/deliver-center.php?so='+encodeURIComponent(r.salesorder)+'">📦 交付单</a>');
  }
  if(r.ship.done && !r.bill.done){ a.push('<a class="op d" href="javascript:void(0)" onclick="openBill('+r.id+')">🧾 开票</a>'); }
  a.push('<a class="op" href="/form.php?f=f-sales-order&id='+r.id+'">查看</a>');
  return '<div class="acts">'+a.join('')+'</div>';
}
function render(){
  var kw=(document.getElementById('kw').value||'').trim();
  var fSt=document.getElementById('fSt').value, fStg=document.getElementById('fStage').value;
  var rows=ROWS.filter(function(r){
    if(kw){ var hay=r.salesorder+r.soldtoparty+r.firstmaterial+r.firstmatname; if(hay.indexOf(kw)<0) return false; }
    if(fSt&&r.status!==fSt) return false;
    if(fStg&&stageOf(r)!==fStg) return false;
    return true;
  });
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    var itm=esc(r.firstmaterial)+'<br><span style="font-size:11px;color:#888">'+esc(r.firstmatname||'')+' x'+esc(r.firstqty||'—')+' '+esc(r.firstunit||'')+'</span>';
    if(r.items>1) itm+='<br><span style="font-size:10.5px;color:var(--warm-gray)">+'+ (r.items-1) +' 行</span>';
    /* 生产环节 */
    var prod;
    if(r.prod.done) prod=step('p','🏭生产','done','/form.php?f=f-prod-order&id='+r.prod.id,r.prod.no);
    else prod=step('p','🏭生产', stageOf(r)==='待生产'?'run':'todo');
    /* 发货环节 */
    var ship;
    if(r.ship.done) ship=step('s','🚚发货','done', r.ship.id?'/form.php?f=f-mat-doc&id='+r.ship.id:null, r.ship.no);
    else ship=step('s','🚚发货', stageOf(r)==='待发货'?'run':'todo');
    /* 开票环节 */
    var bill;
    if(r.bill.done) bill=step('b','🧾开票','done',null,r.bill.no+(r.bill.amt?' ¥'+r.bill.amt:''));
    else bill=step('b','🧾开票', stageOf(r)==='待开票'?'run':'todo');
    var stageCls={ '待生产':'warn','待发货':'warn','待开票':'blue','已闭环':'ok' }[stageOf(r)]||'gray';
    return '<tr><td><a class="op" style="font-weight:600" href="/form.php?f=f-sales-order&id='+r.id+'">'+esc(r.salesorder)+'</a>'+
      '<br><span style="font-size:11px;color:#888">'+esc(r.soldtoparty||'—')+'</span>'+
      '<br>'+tag(stageOf(r),stageCls)+'</td>'+
      '<td>'+itm+'</td>'+
      '<td>'+orderTag(r.status)+'<div class="steprow">'+step('o','📋订单','done')+'</div><span style="font-size:10.5px;color:#888">'+esc(r.salesorderdate||'')+'</span></td>'+
      '<td>'+prod+'</td><td>'+ship+'</td><td>'+bill+'</td>'+
      '<td>'+actBtn(r)+'</td></tr>';
  }).join('');
}
function calcCards(){
  var all=ROWS.length;
  var prod=ROWS.filter(r=>stageOf(r)==='待生产'&&r.status!=='已关闭').length;
  var ship=ROWS.filter(r=>stageOf(r)==='待发货').length;
  var bill=ROWS.filter(r=>stageOf(r)==='待开票').length;
  var done=ROWS.filter(r=>stageOf(r)==='已闭环').length;
  document.getElementById('cAll').textContent=all;
  document.getElementById('cProd').textContent=prod;
  document.getElementById('cShip').textContent=ship;
  document.getElementById('cBill').textContent=bill;
  document.getElementById('cDone').textContent=done;
}
function load(){
  fetch('/api/so/board').then(r=>r.json()).then(function(x){
    ROWS=x.rows||[]; render(); calcCards();
  });
  fetch('/api/so/invoices').then(r=>r.json()).then(function(x){
    INVS=x.rows||[]; renderInv();
  });
}
function renderInv(){
  var kw=(document.getElementById('kw2').value||'').trim();
  var rows=INVS.filter(r=>!kw||r.invoice.indexOf(kw)>=0||r.salesorder.indexOf(kw)>=0);
  document.getElementById('emptyInv').style.display=rows.length?'none':'block';
  document.getElementById('tbInv').innerHTML=rows.map(function(r){
    return '<tr><td><b>'+esc(r.invoice)+'</b></td><td><a class="op" href="/form.php?f=f-sales-order&id='+(ROWS.find(x=>x.salesorder===r.salesorder)||{}).id+'">'+esc(r.salesorder)+'</a></td>'+
      '<td>'+esc(r.soldtoparty||'—')+'</td><td>'+esc(r.invoicedate||'')+'</td>'+
      '<td style="font-weight:600">¥'+esc(r.invoicetotalamount||'0')+'</td>'+
      '<td>'+tag(r.paymentstatus, r.paymentstatus==='已收款'?'ok':'warn')+'</td>'+
      '<td>'+esc(r.createdbyuser||'')+'</td></tr>';
  }).join('');
}
function doPost(path,body,cb){
  fetch(path,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}).then(r=>r.json()).then(function(x){
    cb(x);
  }).catch(function(){toast('❌ 请求失败');});
}
function confirmSO(id){
  var r=ROWS.find(x=>x.id===id); if(!r) return;
  if(!confirm('确认销售订单 '+r.salesorder+' 吗？（已确认后进入生产/发货链）')) return;
  doPost('/api/so/confirm',{salesorder:r.salesorder},function(x){
    if(x.ok){toast('✅ '+x.msg);load();} else toast('❌ '+x.msg);
  });
}
function createProd(id){
  var r=ROWS.find(x=>x.id===id); if(!r) return;
  if(!confirm('为销售订单 '+r.salesorder+' 一键开生产订单？（自产物料自动展开 BOM 组件）')) return;
  doPost('/api/so/create-prod',{salesorder:r.salesorder},function(x){
    if(x.ok){toast('✅ '+x.msg);load();} else toast('❌ '+x.msg);
  });
}
function goShip(so){
  if(!confirm('跳转到物料异动台，准备为 '+so+' 做销售发货（601）？')) return;
  location.href='/matdoc-center.php?so='+encodeURIComponent(so);
}
function openBill(id){
  var r=ROWS.find(x=>x.id===id); if(!r) return;
  document.getElementById('bSo').value=r.salesorder;
  document.getElementById('bDate').value=new Date().toISOString().slice(0,10);
  document.getElementById('bAmt').value=r.totalnetamount||'';
  document.getElementById('bMsg').textContent='';
  document.getElementById('billLayer').style.display='flex';
}
function closeBill(){ document.getElementById('billLayer').style.display='none'; }
function doBill(){
  var so=document.getElementById('bSo').value.trim();
  var amt=parseFloat(document.getElementById('bAmt').value)||0;
  var date=document.getElementById('bDate').value;
  if(amt<=0){toast('请填开票金额');return;}
  var m=document.getElementById('bMsg'); m.textContent='⏳ 开票中...'; m.style.color='var(--amber)';
  doPost('/api/so/bill',{salesorder:so,invoicenetamount:amt,invoicedate:date},function(x){
    if(x.ok){m.textContent='✅ '+x.msg;m.style.color='var(--brand)';setTimeout(function(){closeBill();load();},800);}
    else{m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';}
  });
}
load();
</script>
</body>
</html>
