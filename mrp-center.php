<?php
/** ⚡ MRP 计划层工作台（老路 2026-08-15：第一批②——销售需求→净需求→计划订单→转生产/采购）
 * 协调中枢：需求汇总 → 运行 MRP（毛需求−可用−已计划=净需求）→ 计划订单（自产/外购）→ 一键转单 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$rows = [];
require_once __DIR__ . '/core/mask-inc.php';
foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'planned_order\' ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $d = mask_row('planned_order', $d);   /* 🔐 涉密字段按权限遮蔽（2026-12-03） */
    $rows[] = [
        'id' => (int) $r['id'],
        'plannedorder' => (string) ($d['plannedorder'] ?? $d['code'] ?? '(待编号)'),
        'name' => (string) ($d['name'] ?? ''),
        'type' => (string) ($d['plannedordertype'] ?? ''),
        'material' => (string) ($d['material'] ?? ''),
        'materialname' => (string) ($d['materialname'] ?? ''),
        'totalquantity' => (string) ($d['totalquantity'] ?? ''),
        'unit' => (string) ($d['baseunit'] ?? ''),
        'start' => (string) ($d['plndorderplannedstartdate'] ?? ''),
        'net' => (string) ($d['netrequirement'] ?? ''),
        'status' => (string) ($d['status'] ?? ''),
        'converted' => (string) ($d['converteddocument'] ?? ''),
        'components' => count((array) ($d['_subs']['components'] ?? [])),
    ];
}
$cProd = count(array_filter($rows, fn($r) => $r['type'] === '生产计划' && strpos($r['status'], '已转') !== 0));
$cPur = count(array_filter($rows, fn($r) => $r['type'] === '采购计划' && strpos($r['status'], '已转') !== 0));
$cConv = count(array_filter($rows, fn($r) => strpos($r['status'], '已转') === 0));
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>⚡ MRP 计划层 · 策元本体</title>
<link rel="stylesheet" href="/assets/mrp-center.css?v=20260818">
<script src="/assets/toast.js"></script><script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>⚡ MRP 计划层</h1>
  <span class="sub">销售需求 → 净需求（−库存−在途−已计划）→ 计划订单 → 转生产/采购（协调中枢）</span>
  <button class="btn btn-p" onclick="runMrp()">⚡ 运行 MRP</button>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" style="color:var(--brand2)"><?= $cProd ?></div><div class="t">生产计划（待转）</div></div>
    <div class="card"><div class="n" style="color:#BA7517"><?= $cPur ?></div><div class="t">采购计划（待转）</div></div>
    <div class="card"><div class="n" style="color:var(--brand)"><?= $cConv ?></div><div class="t">已转单</div></div>
    <div class="card"><div class="n"><?= count($rows) ?></div><div class="t">计划订单总数</div></div>
  </div>
  <div class="panel" style="background:#EAF3DE">
    <div class="sec-t">📊 需求汇总（销售订单 → 库存缺口）</div>
    <table><thead><tr><th>物料</th><th>毛需求</th><th>可用库存</th><th>缺口</th></tr></thead><tbody id="tbDemand"></tbody></table>
    <div class="empty" id="emptyDemand" style="display:none">无销售订单需求</div>
    <div style="margin-top:8px" id="runMsg"></div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tbDemand tbody','MRP计划_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 计划号 / 物料 / 名称" oninput="render()">
      <select id="fSt" onchange="render()"><option value="">状态·全部</option><option>建议</option><option>已确认</option><option>已转生产订单</option><option>已转采购申请</option></select>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr><th>计划号</th><th>类型</th><th>物料</th><th>计划数量</th><th>净需求</th><th>组件</th><th>计划开始</th><th>状态</th><th>转换</th><th>操作</th></tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无计划订单，点「⚡ 运行 MRP」根据销售订单自动生成</div>
  </div>
  <div style="margin-top:12px;font-size:11.5px;color:var(--sub)">💡 MRP 逻辑：毛需求（销售订单行项目）− 可用库存（台账）− 已计划量（未转计划订单）= 净需求 → 自产物料（PRD/WIP 或有配方）生成<b>生产计划</b>（BOM 递归展开组件需求）→ 外购物料（RAW/PKG）生成<b>采购计划</b>（一键转采购申请→审批→转PO）。重跑会清空"建议"计划。</div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS = <?= json_encode($rows, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){var c=s==='建议'?'warn':(s==='已确认'?'blue':(s.indexOf('已转')===0?'ok':'stop'));return '<span class="tag '+c+'">'+esc(s)+'</span>';}
function typeTag(t){return t==='生产计划'?'<span class="tag blue">'+esc(t)+'</span>':'<span class="tag warn">'+esc(t)+'</span>';}
function render(){
  var kw=(document.getElementById('kw').value||'').trim(), fSt=document.getElementById('fSt').value;
  var rows=ROWS.filter(function(r){return (!kw||r.plannedorder.indexOf(kw)>=0||r.material.indexOf(kw)>=0||r.name.indexOf(kw)>=0)&&(!fSt||r.status===fSt);});
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    var act='<a class="op" href="/form.php?f=f-planned-order&id='+r.id+'">查看</a>';
    if(r.status==='建议'||r.status==='已确认'){ act+='<a class="op" style="color:var(--amber);font-weight:600" href="javascript:void(0)" onclick="convert('+r.id+')">⇄ 转'+(r.type==='生产计划'?'生产':'采购')+'</a>'; }
    return '<tr><td><b>'+esc(r.plannedorder)+'</b></td><td>'+typeTag(r.type)+'</td><td>'+esc(r.material)+'<br><span style="font-size:11px;color:#888">'+esc(r.materialname||'')+'</span></td><td class="qty" style="font-weight:600">'+esc(r.totalquantity)+' '+esc(r.unit)+'</td><td>'+esc(r.net||'—')+'</td><td>'+r.components+' 行</td><td>'+esc((r.start||'').slice(0,10))+'</td><td>'+tag(r.status)+'</td><td style="font-size:11.5px">'+esc(r.converted||'—')+'</td><td>'+act+'</td></tr>';
  }).join('');
}
function runMrp(){
  var m=document.getElementById('runMsg');m.textContent='⏳ MRP 计算中（需求汇总→净需求→BOM 展开）...';m.style.color='var(--amber)';
  fetch('/api/mrp/run',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'}).then(function(res){return res.json();}).then(function(x){
    if(x.ok){
      m.innerHTML='✅ '+x.msg+'<div class="detail">'+Object.keys(x.detail||{}).map(function(k){
        var d=x.detail[k];return '<b>'+esc(k)+'</b> 毛需求 '+d.gross+' − 可用 '+d.avail+' − 已计划 '+d.planned+' = <b>净需求 '+d.net+'</b>';
      }).join('<br>')+'</div>';
      m.style.color='var(--brand)';
      setTimeout(function(){location.reload();},1500);
    }else{m.textContent='❌ '+(x.msg||'MRP 运行失败');m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
function convert(id){
  var r=ROWS.find(function(x){return x.id===id;});
  if(!r) return;
  var t=r.type==='生产计划'?'生产订单':'采购申请';
  if(!confirm('将计划订单 '+r.plannedorder+' 转为'+t+'？')) return;
  fetch('/api/mrp/convert',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({plannedorder:r.plannedorder})}).then(function(res){return res.json();}).then(function(x){
    if(x.ok){toast('✅ '+x.msg);location.reload();}
    else toast('❌ '+(x.msg||'转换失败'));
  }).catch(function(){toast('❌ 请求失败');});
}
function loadDemand(){
  fetch('/api/mrp/demand').then(function(res){return res.json();}).then(function(x){
    var rows=x.rows||[];
    document.getElementById('emptyDemand').style.display=rows.length?'none':'block';
    document.getElementById('tbDemand').innerHTML=rows.map(function(r){
      return '<tr><td><b>'+esc(r.material)+'</b></td><td>'+esc(r.gross)+'</td><td>'+esc(r.available)+'</td><td style="color:'+(r.gap>0?'var(--red-2)':'var(--brand)')+';font-weight:600">'+esc(r.gap)+'</td></tr>';
    }).join('');
  });
}
render(); loadDemand();
</script>
</body>
</html>
