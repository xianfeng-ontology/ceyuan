<?php
/** 📦 物料异动操作台（老路 2026-08-15：物料凭证过账 → 自动更新库存台账）
 * 异动登记（移动类型/物料/数量/库位/批次）→ 生成凭证 + 过账更新台账余额 */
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
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>📦 物料异动</title>
<link rel="stylesheet" href="/assets/matdoc-center.css?v=20260818">
<script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>📦 物料异动</h1>
  <span class="sub">物料凭证 · 过账自动更新库存台账（SAP material_document_srv 命名）</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/stock-center.php">📦 库存台账</a>
    <a class="btn btn-g" href="/form.php?f=f-mat-doc">🧾 凭证主数据</a>
    <a class="btn btn-g" href="/master-center.php">🧬 物料主数据</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" id="cDoc">0</div><div class="t">凭证总数</div></div>
    <div class="card"><div class="n" id="cToday">0</div><div class="t">今日异动</div></div>
    <div class="card"><div class="n" id="cIn" style="color:var(--brand)">0</div><div class="t">入库量</div></div>
    <div class="card"><div class="n" id="cOut" style="color:var(--red-2)">0</div><div class="t">出库量</div></div>
  </div>
  <div class="panel" style="background:#E6F1FB">
    <div class="sec-t">🔗 订单联动（SAP 标准动作：收货/完工自动生成凭证并过账）</div>
    <div style="display:flex;gap:24px;flex-wrap:wrap">
      <div style="flex:1;min-width:300px">
        <div style="font-size:12px;font-weight:500;margin-bottom:6px;color:var(--brand2)">📥 采购收货（PO → 101 凭证 → 台账+）</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
          <input id="poNo" placeholder="采购订单号 *" onchange="loadPO()"><input id="poMat" placeholder="物料 *" readonly style="background:#F6F5F1">
          <input id="poQty" type="number" placeholder="收货数量 *"><select id="poUnit"><option>kg</option><option>g</option><option>t</option><option>L</option><option>个</option><option>箱</option><option>包</option><option>瓶</option></select>
          <input id="poLoc" placeholder="库存地点"><input id="poBatch" placeholder="批次">
        </div>
        <div style="margin-top:6px;display:flex;gap:6px">
          <button class="btn btn-g" onclick="loadPO()">📄 读取订单</button>
          <button class="btn" style="background:var(--brand2);color:var(--white)" onclick="receivePO()">📥 采购收货</button>
        </div>
        <span id="poMsg" style="font-size:11.5px"></span>
      </div>
      <div style="flex:1;min-width:300px">
        <div style="font-size:12px;font-weight:500;margin-bottom:6px;color:var(--brand2)">🏭 生产完工（MO → 101 凭证 → 台账+）</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
          <input id="moNo" placeholder="生产订单号 *" onchange="loadMO()"><input id="moMat" placeholder="成品物料 *" readonly style="background:#F6F5F1">
          <input id="moQty" type="number" placeholder="完工数量 *"><select id="moUnit"><option>kg</option><option>g</option><option>t</option><option>L</option><option>个</option><option>箱</option><option>包</option><option>瓶</option></select>
          <input id="moLoc" placeholder="库存地点"><input id="moBatch" placeholder="批次">
        </div>
        <div style="margin-top:6px;display:flex;gap:6px">
          <button class="btn btn-g" onclick="loadMO()">📄 读取订单</button>
          <button class="btn" style="background:var(--brand2);color:var(--white)" onclick="confirmProd()">🏭 生产完工</button>
        </div>
        <span id="moMsg" style="font-size:11.5px"></span>
      </div>
    </div>
  </div>
  <div class="panel" style="background:#FDF3E3">
    <div class="sec-t">📤 出库联动（SAP 标准动作：发货/发料自动扣减台账）</div>
    <div style="display:flex;gap:24px;flex-wrap:wrap">
      <div style="flex:1;min-width:300px">
        <div style="font-size:12px;font-weight:500;margin-bottom:6px;color:#B06E1B">🚚 销售发货（SO → 601 凭证 → 台账−）</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
          <input id="soNo" placeholder="销售订单号 *" onchange="loadSO()"><input id="soMat" placeholder="物料 *" readonly style="background:#F6F5F1">
          <input id="soQty" type="number" placeholder="发货数量 *"><select id="soUnit"><option>kg</option><option>g</option><option>t</option><option>L</option><option>个</option><option>箱</option><option>包</option><option>瓶</option></select>
          <input id="soLoc" placeholder="库存地点"><input id="soBatch" placeholder="批次">
        </div>
        <div style="margin-top:6px;display:flex;gap:6px">
          <button class="btn btn-g" onclick="loadSO()">📄 读取订单</button>
          <button class="btn" style="background:#B06E1B;color:var(--white)" onclick="shipSO()">🚚 销售发货</button>
        </div>
        <span id="soMsg" style="font-size:11.5px"></span>
      </div>
      <div style="flex:1;min-width:300px">
        <div style="font-size:12px;font-weight:500;margin-bottom:6px;color:#B06E1B">🧩 生产发料（MO → 261 凭证 → 组件台账−）</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
          <input id="moNo2" placeholder="生产订单号 *" onchange="loadMOComp()"><input id="moMat2" placeholder="组件物料 *" readonly style="background:#F6F5F1">
          <input id="moQty2" type="number" placeholder="发料数量 *"><select id="moUnit2"><option>kg</option><option>g</option><option>t</option><option>L</option><option>个</option><option>箱</option><option>包</option><option>瓶</option></select>
          <input id="moLoc2" placeholder="库存地点"><input id="moBatch2" placeholder="批次">
        </div>
        <div style="margin-top:6px;display:flex;gap:6px">
          <button class="btn btn-g" onclick="loadMOComp()">📄 读取组件</button>
          <button class="btn" style="background:#B06E1B;color:var(--white)" onclick="issueProd()">🧩 生产发料</button>
        </div>
        <span id="mo2Msg" style="font-size:11.5px"></span>
      </div>
    </div>
  </div>
  <div class="panel" style="background:#FBE9E7">
    <div class="sec-t">↩️ 逆向业务（退货 / 冲销——账本完整性，SAP 反向移动类型）</div>
    <div style="display:flex;gap:24px;flex-wrap:wrap">
      <div style="flex:1;min-width:260px">
        <div style="font-size:12px;font-weight:500;margin-bottom:6px;color:var(--red-2)">📤 采购退货（PO → 122 凭证 → 台账−）</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
          <input id="rpNo" placeholder="采购订单号 *"><input id="rpMat" placeholder="物料 *">
          <input id="rpQty" type="number" placeholder="退货数量 *"><input id="rpLoc" placeholder="库存地点">
          <input id="rpBatch" placeholder="批次">
        </div>
        <button class="btn" style="background:var(--red-2);color:var(--white);margin-top:6px" onclick="returnPO()">📤 采购退货</button>
        <span id="rpMsg" style="font-size:11.5px;display:block"></span>
      </div>
      <div style="flex:1;min-width:260px">
        <div style="font-size:12px;font-weight:500;margin-bottom:6px;color:var(--red-2)">📥 销售退货（SO → 653 凭证 → 台账+）</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
          <input id="rsNo" placeholder="销售订单号 *"><input id="rsMat" placeholder="物料 *">
          <input id="rsQty" type="number" placeholder="退货数量 *"><input id="rsLoc" placeholder="库存地点">
          <input id="rsBatch" placeholder="批次">
        </div>
        <button class="btn" style="background:var(--red-2);color:var(--white);margin-top:6px" onclick="returnSO()">📥 销售退货</button>
        <span id="rsMsg" style="font-size:11.5px;display:block"></span>
      </div>
      <div style="flex:1;min-width:260px">
        <div style="font-size:12px;font-weight:500;margin-bottom:6px;color:var(--red-2)">↩️ 凭证冲销（102 冲 101 / 262 冲 261 / 602 冲 601…）</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
          <input id="rvDoc" placeholder="原凭证号 *"><input id="rvReason" placeholder="冲销原因（如 录错/退货）">
        </div>
        <button class="btn" style="background:var(--red-2);color:var(--white);margin-top:6px" onclick="reverseDoc()">↩️ 冲销凭证</button>
        <span id="rvMsg" style="font-size:11.5px;display:block"></span>
      </div>
    </div>
  </div>
  <div class="panel">
    <div class="sec-t">🧾 登记物料异动（保存即过账）</div>
    <div class="row-form">
      <div><label>凭证号 *</label><input id="iDoc" placeholder="如 4900000001"></div>
      <div><label>移动代码</label><select id="iCode"><option>101-收货</option><option>102-冲销收货</option><option>122-退货给供应商</option><option>161-退货收回</option><option>201-领料</option><option>261-生产发料</option><option>311-转储出</option><option>312-转储入</option><option>321-质检放行</option><option>331-质检冻结</option><option>561-期初库存</option><option>601-发货</option><option>602-冲销发货</option><option>653-客户退货</option><option>盘点调整</option></select></div>
      <div><label>物料 *</label><input id="iMat" placeholder="物料编码"></div>
      <div><label>数量 *</label><input id="iQty" type="number" placeholder="数量"></div>
      <div><label>单位</label><select id="iUnit"><option>kg</option><option>g</option><option>t</option><option>L</option><option>个</option><option>箱</option><option>包</option><option>袋</option><option>瓶</option><option>桶</option></select></div>
      <div><label>库存地点</label><input id="iLoc" placeholder="如 11A4"></div>
      <div><label>批次</label><input id="iBatch" placeholder="如 20260127"></div>
      <div><label>备注</label><input id="iNote" placeholder="如 采购收货/领料用途"></div>
    </div>
    <div style="margin-top:10px;display:flex;gap:8px;align-items:center">
      <button class="btn btn-p" onclick="postMove()">📤 登记并过账</button>
      <button class="btn" id="voiceBtn" style="background:#E6F1FB;color:var(--brand2)" onclick="voiceFill()">🎤 语音填单</button>
      <span style="font-size:11px;color:var(--sub)">💡 说「收货 500kg 到 11A4」→ 自动填草案（黄框），核对后过账</span>
      <span id="msg"></span>
    </div>
  </div>
  <div class="panel">
    <div class="bar">
      <div class="sec-t" style="margin:0">🧾 物料凭证流水</div>
      <select id="fCode" style="padding:4px 8px;border:1px solid var(--line-2);border-radius:7px;font-size:12px" onchange="renderDoc()"><option value="">全部移动类型</option><option>101-收货</option><option>102-冲销收货</option><option>122-退货给供应商</option><option>161-退货收回</option><option>201-领料</option><option>261-生产发料</option><option>311-转储出</option><option>312-转储入</option><option>321-质检放行</option><option>331-质检冻结</option><option>561-期初库存</option><option>601-发货</option><option>602-冲销发货</option><option>653-客户退货</option><option>盘点调整</option></select>
      <input type="date" id="fFrom" title="起始日期" onchange="renderDoc()" style="padding:3px 6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px">
      <input type="date" id="fTo" title="截止日期" onchange="renderDoc()" style="padding:3px 6px;border:1px solid var(--line-2);border-radius:7px;font-size:12px">
      <input id="kw" placeholder="搜索 凭证号/物料/备注" style="margin-left:auto" oninput="renderDoc()">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportDoc()">📥 导出</button>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="docCnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr><th>凭证号</th><th>移动代码</th><th>日期</th><th>创建人</th><th>行数</th><th>备注</th><th>操作</th></tr></thead>
      <tbody id="tbDoc"></tbody>
    </table>
    <div class="empty" id="emptyDoc" style="display:none">暂无凭证，登记一笔异动试试（保存即过账）</div>
  </div>
  <div class="panel">
    <div class="bar">
      <div class="sec-t" style="margin:0">📊 库存台账余额（过账联动）</div>
      <input id="kw2" placeholder="搜索 物料/库位/批次" style="margin-left:auto" oninput="renderStock()">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportStock()">📥 导出</button>
    </div>
    <table>
      <thead><tr><th>物料</th><th>工厂</th><th>库存地点</th><th>批次</th><th>当前数量</th><th>质检状态</th></tr></thead>
      <tbody id="tbStock"></tbody>
    </table>
    <div class="empty" id="emptyStock" style="display:none">台账为空</div>
  </div>
  <div style="font-size:11.5px;color:var(--sub)">💡 移动类型决定方向：101收货/321放行/561期初 = 入库（+）；201领料/261生产发料/311转储/331冻结/601发货 = 出库（−）。出库校验库存充足，不足拦截。</div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function inOut(code){return ['101','321','561','盘点盈'].some(k=>code.indexOf(k)===0)?1:-1;}
function tagDir(code){return inOut(code)>0?'<span class="tag in">入库+</span>':'<span class="tag out">出库−</span>';}
function callApi(path, body, okMsg, errId){
  var m=document.getElementById(errId||'msg');
  if(m){m.textContent='⏳ 处理中...';m.style.color='var(--amber)';}
  fetch(path,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}).then(r=>r.json()).then(function(r){
    if(m){m.textContent=r.ok?('✅ '+r.msg):('❌ '+r.msg);m.style.color=r.ok?'var(--brand)':'var(--red-2)';}
    if(r.ok){loadDoc();loadStock();}
  }).catch(function(e){if(m){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';}});
}
function receivePO(){
  var po=document.getElementById('poNo').value.trim(), mat=document.getElementById('poMat').value.trim(), qty=document.getElementById('poQty').value;
  if(!po||!mat||!qty){toast('请填采购订单号/物料/收货数量');return;}
  callApi('/api/matdoc/receive-po',{purchaseorder:po,items:[{item_no:'1',material:mat,quantity:qty,unit:document.getElementById('poUnit').value,storagelocation:document.getElementById('poLoc').value.trim(),batch:document.getElementById('poBatch').value.trim(),goodsmovementtype:'101-收货'}]},null,'poMsg');
}
function confirmProd(){
  var mo=document.getElementById('moNo').value.trim(), mat=document.getElementById('moMat').value.trim(), qty=document.getElementById('moQty').value;
  if(!mo||!mat||!qty){toast('请填生产订单号/成品物料/完工数量');return;}
  callApi('/api/matdoc/confirm-prod',{manufacturingorder:mo,material:mat,quantity:qty,unit:document.getElementById('moUnit').value,storagelocation:document.getElementById('moLoc').value.trim(),batch:document.getElementById('moBatch').value.trim()},null,'moMsg');
}
function loadPO(){
  var po=document.getElementById('poNo').value.trim();var m=document.getElementById('poMsg');
  if(!po){toast('请先输入采购订单号');return;}
  m.textContent='⏳ 读取中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/po-detail?purchaseorder='+encodeURIComponent(po)).then(r=>r.json()).then(function(r){
    if(r.ok&&r.items.length){
      document.getElementById('poMat').value=r.items[0].material;
      document.getElementById('poQty').value=r.items[0].quantity;
      document.getElementById('poUnit').value=r.items[0].unit||'kg';
      m.textContent='✅ '+po+'（'+r.supplier+'·'+r.status+'）共'+r.items.length+'行，已带出第1行';
      m.style.color='var(--brand)';
    }else{m.textContent='❌ '+(r.msg||'订单无明细');m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 读取失败';m.style.color='var(--red-2)';});
}
function loadMO(){
  var mo=document.getElementById('moNo').value.trim();var m=document.getElementById('moMsg');
  if(!mo){toast('请先输入生产订单号');return;}
  m.textContent='⏳ 读取中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/mo-detail?manufacturingorder='+encodeURIComponent(mo)).then(r=>r.json()).then(function(r){
    if(r.ok){
      document.getElementById('moMat').value=r.material;
      document.getElementById('moQty').value=r.totalquantity;
      document.getElementById('moUnit').value=r.productionunit||'kg';
      m.textContent='✅ '+mo+'（'+r.material+' x'+r.totalquantity+'·'+r.status+'）';
      m.style.color='var(--brand)';
    }else{m.textContent='❌ '+(r.msg||'读取失败');m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 读取失败';m.style.color='var(--red-2)';});
}
/* ── v3：销售发货（SO→601）── */
function loadSO(){
  var so=document.getElementById('soNo').value.trim();var m=document.getElementById('soMsg');
  if(!so){toast('请先输入销售订单号');return;}
  m.textContent='⏳ 读取中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/so-detail?salesorder='+encodeURIComponent(so)).then(r=>r.json()).then(function(r){
    if(r.ok){
      document.getElementById('soMat').value=(r.items&&r.items[0])?r.items[0].material:'';
      document.getElementById('soQty').value=(r.items&&r.items[0])?r.items[0].quantity:'';
      document.getElementById('soUnit').value=(r.items&&r.items[0])?r.items[0].unit:'kg';
      m.textContent='✅ '+so+'（售达方 '+r.soldtoparty+'·'+r.status+'）';
      m.style.color='var(--brand)';
    }else{m.textContent='❌ '+(r.msg||'读取失败');m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 读取失败';m.style.color='var(--red-2)';});
}
function shipSO(){
  var so=document.getElementById('soNo').value.trim(),mat=document.getElementById('soMat').value.trim(),qty=document.getElementById('soQty').value;
  if(!so||!mat||!qty){toast('请填销售订单号/物料/发货数量');return;}
  var m=document.getElementById('soMsg');m.textContent='⏳ 发货中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/ship-so',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({salesorder:so,items:[{item_no:'1',material:mat,quantity:qty,unit:document.getElementById('soUnit').value,storagelocation:document.getElementById('soLoc').value.trim(),batch:document.getElementById('soBatch').value.trim(),goodsmovementtype:'601-发货'}]})}).then(r=>r.json()).then(function(r){
    if(r.ok){m.textContent='✅ '+r.msg;m.style.color='var(--brand)';loadDoc();loadStock();}
    else{m.textContent='❌ '+r.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
/* ── v3：生产发料（MO→261，带出组件）── */
function loadMOComp(){
  var mo=document.getElementById('moNo2').value.trim();var m=document.getElementById('mo2Msg');
  if(!mo){toast('请先输入生产订单号');return;}
  m.textContent='⏳ 读取组件...';m.style.color='var(--amber)';
  fetch('/api/matdoc/mo-detail?manufacturingorder='+encodeURIComponent(mo)).then(r=>r.json()).then(function(r){
    if(r.ok){
      var c=(r.components&&r.components[0])?r.components[0]:{};
      document.getElementById('moMat2').value=c.material||'';
      document.getElementById('moQty2').value=c.componentquantity||'';
      document.getElementById('moUnit2').value=c.componentunit||'kg';
      m.textContent='✅ '+mo+' 组件'+(r.components?r.components.length:0)+'项：'+c.material+' x'+(c.componentquantity||'');
      m.style.color='var(--brand)';
    }else{m.textContent='❌ '+(r.msg||'读取失败');m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 读取失败';m.style.color='var(--red-2)';});
}
function issueProd(){
  var mo=document.getElementById('moNo2').value.trim(),mat=document.getElementById('moMat2').value.trim(),qty=document.getElementById('moQty2').value;
  if(!mo||!mat||!qty){toast('请填生产订单号/组件物料/发料数量');return;}
  var m=document.getElementById('mo2Msg');m.textContent='⏳ 发料中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/issue-prod',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({manufacturingorder:mo,items:[{item_no:'1',material:mat,quantity:qty,unit:document.getElementById('moUnit2').value,storagelocation:document.getElementById('moLoc2').value.trim(),batch:document.getElementById('moBatch2').value.trim(),goodsmovementtype:'261-生产发料'}]})}).then(r=>r.json()).then(function(r){
    if(r.ok){m.textContent='✅ '+r.msg;m.style.color='var(--brand)';loadDoc();loadStock();}
    else{m.textContent='❌ '+r.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
/* ── v3：逆向（采购退货/销售退货/凭证冲销）── */
function returnPO(){
  var po=document.getElementById('rpNo').value.trim(),mat=document.getElementById('rpMat').value.trim(),qty=document.getElementById('rpQty').value;
  if(!po||!mat||!qty){toast('请填采购订单号/物料/退货数量');return;}
  var m=document.getElementById('rpMsg');m.textContent='⏳ 退货中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/return-po',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({purchaseorder:po,items:[{item_no:'1',material:mat,quantity:qty,unit:'kg',storagelocation:document.getElementById('rpLoc').value.trim(),batch:document.getElementById('rpBatch').value.trim(),goodsmovementtype:'122-退货给供应商'}]})}).then(r=>r.json()).then(function(r){
    if(r.ok){m.textContent='✅ '+r.msg;m.style.color='var(--brand)';loadDoc();loadStock();}
    else{m.textContent='❌ '+r.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
function returnSO(){
  var so=document.getElementById('rsNo').value.trim(),mat=document.getElementById('rsMat').value.trim(),qty=document.getElementById('rsQty').value;
  if(!so||!mat||!qty){toast('请填销售订单号/物料/退货数量');return;}
  var m=document.getElementById('rsMsg');m.textContent='⏳ 退货中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/return-so',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({salesorder:so,items:[{item_no:'1',material:mat,quantity:qty,unit:'kg',storagelocation:document.getElementById('rsLoc').value.trim(),batch:document.getElementById('rsBatch').value.trim(),goodsmovementtype:'653-客户退货'}]})}).then(r=>r.json()).then(function(r){
    if(r.ok){m.textContent='✅ '+r.msg;m.style.color='var(--brand)';loadDoc();loadStock();}
    else{m.textContent='❌ '+r.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
function reverseDoc(){
  var doc=document.getElementById('rvDoc').value.trim(),reason=document.getElementById('rvReason').value.trim();
  if(!doc){toast('请填原凭证号');return;}
  var m=document.getElementById('rvMsg');m.textContent='⏳ 冲销中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/reverse',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({materialdocument:doc,reason:reason||'冲销'})}).then(r=>r.json()).then(function(r){
    if(r.ok){m.textContent='✅ '+r.msg;m.style.color='var(--brand)';loadDoc();loadStock();}
    else{m.textContent='❌ '+r.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
function postMove(){
  var body={act:'post',materialdocument:document.getElementById('iDoc').value.trim(),goodsmovementcode:document.getElementById('iCode').value,materialdocumentheadertext:document.getElementById('iNote').value.trim(),
    items:[{item_no:'1',material:document.getElementById('iMat').value.trim(),quantity:document.getElementById('iQty').value,unit:document.getElementById('iUnit').value,storagelocation:document.getElementById('iLoc').value.trim(),batch:document.getElementById('iBatch').value.trim(),goodsmovementtype:document.getElementById('iCode').value}]};
  var m=document.getElementById('msg');m.textContent='⏳ 过账中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/post',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}).then(r=>r.json()).then(function(r){
    if(r.ok){m.textContent='✅ '+r.msg;m.style.color='var(--brand)';loadDoc();loadStock();}
    else{m.textContent='❌ '+r.msg;m.style.color='var(--red-2)';}
  }).catch(function(e){m.textContent='❌ 请求失败：'+e.message;m.style.color='var(--red-2)';});
}
var DOCS=[],STOCKS=[];
function loadDoc(){
  fetch('/api/matdoc/list').then(r=>r.json()).then(function(r){
    DOCS=r.rows||[];renderDoc();calcCards();
  });
}
function renderDoc(){
  var kw=(document.getElementById('kw').value||'').trim();
  var code=document.getElementById('fCode').value;
  var fFrom=document.getElementById('fFrom').value, fTo=document.getElementById('fTo').value;
  var rows=DOCS.filter(function(r){
    if(kw && r.materialdocument.indexOf(kw)<0 && r.text.indexOf(kw)<0) return false;
    if(code && r.goodsmovementcode!==code) return false;
    var d=(r.documentdate||'').slice(0,10);
    if(fFrom && d<fFrom) return false;
    if(fTo && d>fTo) return false;
    return true;
  });
  document.getElementById('docCnt').textContent=rows.length;
  document.getElementById('emptyDoc').style.display=rows.length?'none':'block';
  document.getElementById('tbDoc').innerHTML=rows.map(function(r){
    return '<tr><td><b>'+esc(r.materialdocument)+'</b></td><td>'+tagDir(r.goodsmovementcode)+' '+esc(r.goodsmovementcode)+'</td><td>'+esc((r.documentdate||'').slice(0,10))+'</td><td>'+esc(r.createdbyuser)+'</td><td>'+r.items+' 行</td><td>'+esc(r.text||'—')+'</td><td><a class="op" href="/form.php?f=f-mat-doc&id='+r.id+'">查看</a></td></tr>';
  }).join('');
}
function exportDoc(){
  var rows=DOCS.filter(function(r){
    var code=document.getElementById('fCode').value;
    if(code && r.goodsmovementcode!==code) return false;
    return true;
  }).map(function(r){return {materialdocument:r.materialdocument,goodsmovementcode:r.goodsmovementcode,documentdate:(r.documentdate||'').slice(0,10),createdbyuser:r.createdbyuser,items:r.items,text:r.text||''};});
  exportCSV(rows,[{key:'materialdocument',label:'凭证号'},{key:'goodsmovementcode',label:'移动类型'},{key:'documentdate',label:'日期'},{key:'createdbyuser',label:'创建人'},{key:'items',label:'行数'},{key:'text',label:'备注'}],'物料凭证_'+new Date().toISOString().slice(0,10)+'.csv');
}
function loadStock(){
  fetch('/api/matdoc/stock').then(r=>r.json()).then(function(r){STOCKS=r.rows||[];renderStock();});
}
function renderStock(){
  var kw=(document.getElementById('kw2').value||'').trim();
  var rows=STOCKS.filter(function(r){return !kw||r.material.indexOf(kw)>=0||r.storagelocation.indexOf(kw)>=0||r.batch.indexOf(kw)>=0;});
  document.getElementById('emptyStock').style.display=rows.length?'none':'block';
  document.getElementById('tbStock').innerHTML=rows.map(function(r){
    var q=parseFloat(r.qty)||0;
    return '<tr><td><b>'+esc(r.material)+'</b></td><td>'+esc(r.plant||'—')+'</td><td>'+esc(r.storagelocation||'—')+'</td><td>'+esc(r.batch||'—')+'</td><td style="font-weight:600">'+q+' '+esc(r.unit)+'</td><td>'+esc(r.quality_status||'—')+'</td></tr>';
  }).join('');
}
function exportStock(){
  exportCSV(STOCKS.map(function(r){return {material:r.material,plant:r.plant||'',storagelocation:r.storagelocation||'',batch:r.batch||'',qty:r.qty,unit:r.unit||'',quality_status:r.quality_status||''};}),[{key:'material',label:'物料'},{key:'plant',label:'工厂'},{key:'storagelocation',label:'库存地点'},{key:'batch',label:'批次'},{key:'qty',label:'数量'},{key:'unit',label:'单位'},{key:'quality_status',label:'质检状态'}],'库存台账_'+new Date().toISOString().slice(0,10)+'.csv');
}
function calcCards(){
  document.getElementById('cDoc').textContent=DOCS.length;
  var today=new Date().toISOString().slice(0,10);
  var t=DOCS.filter(r=>(r.documentdate||'').slice(0,10)===today).length;
  document.getElementById('cToday').textContent=t;
  var inn=0,out=0;
  DOCS.forEach(function(r){inOut(r.goodsmovementcode)>0?inn++:out++;});
  document.getElementById('cIn').textContent=inn;document.getElementById('cOut').textContent=out;
}
/* 一键触达：销售执行台 ?so=xxx 直达发货 */
function initFromUrl(){
  var m=location.search.match(/[?&]so=([^&]+)/);
  if(m&&m[1]){
    document.getElementById('soNo').value=decodeURIComponent(m[1]);
    loadSO();
  }
}
/* 🎤 语音填单（C1 草案态 · 2026-08-17）：AI/语音只出草案，人工确认才过账（核心范式） */
function voiceFill() {
  var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  if (!SR) { toast('当前浏览器不支持语音识别，请用 Chrome/Edge'); return; }
  var btn = document.getElementById('voiceBtn');
  var rec = new SR();
  rec.lang = 'zh-CN';
  rec.interimResults = false;
  btn.textContent = '🎤 聆听中…'; btn.style.background = '#FDF3E3';
  rec.onresult = function (ev) {
    var text = (ev.results[0][0].transcript || '').trim();
    btn.textContent = '🎤 语音填单'; btn.style.background = '#E6F1FB';
    if (!text) { toast('未听清，请重试'); return; }
    var qty = (text.match(/(\d+(?:\.\d+)?)\s*(?:kg|公斤|千克|克|吨|箱|包|个|瓶|袋)/i) || [])[1];
    var loc = (text.match(/(?:到|至|库位|地点)\s*([A-Za-z0-9\-]{2,})/i) || [])[1];
    var mat = (text.match(/[A-Za-z]{2,4}-\d{5,}/i) || [])[0];
    var filled = 0;
    if (qty) { document.getElementById('iQty').value = qty; markDraft('iQty'); filled++; }
    if (loc) { document.getElementById('iLoc').value = loc; markDraft('iLoc'); filled++; }
    if (mat) { document.getElementById('iMat').value = mat; markDraft('iMat'); filled++; }
    if (!filled) { document.getElementById('iNote').value = text; markDraft('iNote'); filled++; }
    toast('🎤 语音草案已填入（黄框），请核对后点「登记并过账」');
  };
  rec.onerror = function () { btn.textContent = '🎤 语音填单'; btn.style.background = '#E6F1FB'; toast('语音识别失败'); };
  rec.onend = function () { btn.textContent = '🎤 语音填单'; btn.style.background = '#E6F1FB'; };
  rec.start();
}
function markDraft(id) { var el = document.getElementById(id); if (el) { el.classList.add('ai-draft'); } }
/* P1-b 增强（2026-08-18）：手改单字段即时清高亮（人工接管，对齐 pr-center 行为粒度） */
['iQty','iLoc','iMat','iNote'].forEach(function(id){
  var el = document.getElementById(id); if (el) {
    el.addEventListener('input', function () { el.classList.remove('ai-draft'); });
  }
});
/* 过账 = 人工确认：清除草案高亮 */
var _origPostMove = postMove;
postMove = function () { document.querySelectorAll('.ai-draft').forEach(function (e) { e.classList.remove('ai-draft'); }); return _origPostMove.apply(this, arguments); };
loadDoc();loadStock();initFromUrl();
</script>
</body>
</html>
