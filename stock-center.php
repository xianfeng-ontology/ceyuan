<?php
/** 📦 库存台账门户（老路 2026-08-15：库存台账单独 APP，SAP material_stock_srv 命名）
 * 统计卡 + 库存列表（物料/工厂/地点/批次/数量/质检状态）+ 搜索 + 新增入口 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$st = $pdo->prepare('SELECT id, data_json, created_at FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 300');
$st->execute(['stock_master']);
$rows = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $rows[] = [
        'id' => (int) $r['id'],
        'code' => (string) ($d['code'] ?? ''),
        'name' => (string) ($d['name'] ?? ''),
        'material' => (string) ($d['material'] ?? ''),
        'plant' => (string) ($d['plant'] ?? ''),
        'storagelocation' => (string) ($d['storagelocation'] ?? ''),
        'batch' => (string) ($d['batch'] ?? ''),
        'inventorystocktype' => (string) ($d['inventorystocktype'] ?? ''),
        'qty' => (string) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? ''),
        'unit' => (string) ($d['materialbaseunit'] ?? ''),
        'quality_status' => (string) ($d['quality_status'] ?? ''),
        'expiry_date' => (string) ($d['expiry_date'] ?? ''),
    ];
}
$totalQty = 0.0;
foreach ($rows as $r) { $totalQty += (float) $r['qty']; }
$matCnt = count(array_unique(array_column($rows, 'material')));
$batchCnt = count(array_unique(array_filter(array_column($rows, 'batch'))));
$pending = count(array_filter($rows, fn($r) => $r['quality_status'] === '待检'));
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>📦 库存台账</title>
<link rel="stylesheet" href="/assets/stock-center.css?v=20260818">
<script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>📦 库存台账</h1>
  <span class="sub">SAP material_stock_srv 命名 · 物料+工厂+库存地点+批次</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/form.php?f=f-batch-master">🏷️ 批次主数据</a>
    <a class="btn btn-g" href="/master-center.php">🧬 物料主数据</a>
    <a class="btn btn-p" href="/form.php?f=f-stock-master">＋ 新增库存</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n"><?= count($rows) ?></div><div class="t">库存记录</div></div>
    <div class="card"><div class="n"><?= number_format($totalQty, 0) ?></div><div class="t">总库存量</div></div>
    <div class="card"><div class="n"><?= $matCnt ?></div><div class="t">物料数</div></div>
    <div class="card"><div class="n"><?= $batchCnt ?></div><div class="t">批次数</div></div>
    <div class="card"><div class="n" style="color:#BA7517"><?= $pending ?></div><div class="t">待检数量</div></div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tb tbody','库存台账_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 物料 / 库存地点 / 批次 / 名称" oninput="render()">
      <select id="fQ" onchange="render()"><option value="">质检状态·全部</option><option>待检</option><option>合格</option><option>不合格</option><option>隔离</option><option>受限</option></select>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr><th>库存编码</th><th>物料</th><th>工厂</th><th>库存地点</th><th>批次</th><th>库存类型</th><th>数量</th><th>质检状态</th><th>保质期到期</th><th>操作</th></tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无库存记录，点「＋ 新增库存」开始登记</div>
  </div>
  <div style="margin-top:12px;font-size:11.5px;color:var(--sub)">💡 库存台账挂接：物料（物料主数据）→ 批次（批次主数据）→ 保质期/质检状态 → 后续接收发存流水与 MRP。</div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS = <?= json_encode($rows, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){var c = s==='合格'?'ok':(s==='待检'?'warn':(s==='不合格'?'stop':(s==='隔离'||s==='受限'?'stop':'blue')));return '<span class="tag '+c+'">'+esc(s||'—')+'</span>';}
function render(){
  var kw=(document.getElementById('kw').value||'').trim(), fq=document.getElementById('fQ').value;
  var rows=ROWS.filter(function(r){ return (!kw || r.code.indexOf(kw)>=0 || r.material.indexOf(kw)>=0 || r.name.indexOf(kw)>=0 || r.storagelocation.indexOf(kw)>=0 || r.batch.indexOf(kw)>=0) && (!fq || r.quality_status===fq); });
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    return '<tr><td><b>'+esc(r.code||'(待编号)')+'</b></td><td>'+esc(r.material)+'</td><td>'+esc(r.plant)+'</td><td>'+esc(r.storagelocation)+'</td><td>'+esc(r.batch||'—')+'</td><td style="font-size:11.5px">'+esc(r.inventorystocktype||'—')+'</td><td class="qty">'+esc(r.qty)+' '+esc(r.unit)+'</td><td>'+tag(r.quality_status)+'</td><td>'+esc((r.expiry_date||'').slice(0,10)||'—')+'</td><td><a class="op" href="/form.php?f=f-stock-master&id='+r.id+'">查看/编辑</a></td></tr>';
  }).join('');
}
render();
</script>
</body>
</html>
