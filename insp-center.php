<?php
/** 📋 检验批门户（老路 2026-08-15：检验批 APP，SAP inspectionlot_srv 命名）
 * 统计卡 + 检验批列表（批号/物料/批次/类型/数量/判定/决策人）+ 搜索 + 新增入口 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$st = $pdo->prepare('SELECT id, data_json, created_at FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 300');
$st->execute(['insp_master']);
$rows = [];
require_once __DIR__ . '/core/mask-inc.php';
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $d = mask_row('insp_master', $d);   /* 🔐 涉密字段按权限遮蔽（2026-12-03） */
    $rows[] = [
        'id' => (int) $r['id'],
        'code' => (string) ($d['code'] ?? ''),
        'name' => (string) ($d['name'] ?? ''),
        'inspectionlot' => (string) ($d['inspectionlot'] ?? ''),
        'material' => (string) ($d['material'] ?? ''),
        'batch' => (string) ($d['batch'] ?? ''),
        'inspectionlottype' => (string) ($d['inspectionlottype'] ?? ''),
        'inspectionlotorigin' => (string) ($d['inspectionlotorigin'] ?? ''),
        'qty' => (string) ($d['inspectionlotquantity'] ?? ''),
        'unit' => (string) ($d['inspectionlotquantityunit'] ?? ''),
        'status' => (string) ($d['status'] ?? ''),
        'decision' => (string) ($d['inspectionlotusagedecisioncode'] ?? ''),
        'decidedby' => (string) ($d['inspectionlotusagedecidedby'] ?? ''),
        'decidedon' => (string) ($d['inspectionlotusagedecidedon'] ?? ''),
    ];
}
$pending = count(array_filter($rows, fn($r) => $r['status'] === '待检'));
$inspect = count(array_filter($rows, fn($r) => $r['status'] === '在检'));
$pass = count(array_filter($rows, fn($r) => strpos($r['decision'], 'A-') === 0));
$reject = count(array_filter($rows, fn($r) => strpos($r['decision'], 'B-') === 0 || strpos($r['decision'], 'E-') === 0));
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>📋 检验批</title>
<link rel="stylesheet" href="/assets/insp-center.css?v=20260818">
<script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>📋 检验批</h1>
  <span class="sub">SAP inspectionlot_srv 命名 · 检验批号+物料+批次</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/form.php?f=f-batch-master">🏷️ 批次主数据</a>
    <a class="btn btn-g" href="/stock-center.php">📦 库存台账</a>
    <a class="btn btn-g" href="/form.php?f=f-qst-master">🧪 质量标准</a>
    <a class="btn btn-p" href="/form.php?f=f-insp-master">＋ 新增检验批</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n"><?= count($rows) ?></div><div class="t">检验批总数</div></div>
    <div class="card"><div class="n" style="color:#BA7517"><?= $pending ?></div><div class="t">待检</div></div>
    <div class="card"><div class="n" style="color:var(--brand2)"><?= $inspect ?></div><div class="t">在检</div></div>
    <div class="card"><div class="n" style="color:var(--brand)"><?= $pass ?></div><div class="t">已接收(A)</div></div>
    <div class="card"><div class="n" style="color:var(--red-2)"><?= $reject ?></div><div class="t">拒收/报废</div></div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tb tbody','检验批_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 检验批号 / 物料 / 批次 / 名称" oninput="render()">
      <select id="fSt" onchange="render()"><option value="">检验状态·全部</option><option>待检</option><option>在检</option><option>已判定</option><option>已关闭</option></select>
      <select id="fDec" onchange="render()"><option value="">判定·全部</option><option value="A-">A-接收</option><option value="B-">B-拒收</option><option value="C-">C-让步接收</option><option value="D-">D-返工</option><option value="E-">E-报废</option></select>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
      <span id="msg" style="font-size:11.5px;margin-left:6px"></span>
    </div>
    <table>
      <thead><tr><th>检验批号</th><th>物料</th><th>批次</th><th>类型</th><th>来源</th><th>数量</th><th>状态</th><th>判定</th><th>决策人/日期</th><th>操作</th></tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无检验批，点「＋ 新增检验批」开始登记</div>
  </div>
  <div style="margin-top:12px;font-size:11.5px;color:var(--sub)">💡 检验批挂接：物料 → 批次 → 检验执行（取样/检验/数量分配）→ 使用决策（A接收/B拒收/C让步/D返工/E报废 + 后续行动）→ 回写库存质检状态。</div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS = <?= json_encode($rows, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){var c=s==='待检'?'warn':(s==='在检'?'blue':(s==='已判定'?'pur':(s==='已关闭'?'':'stop')));return '<span class="tag '+c+'">'+esc(s||'—')+'</span>';}
function decTag(s){var c=s.indexOf('A-')===0?'ok':(s.indexOf('C-')===0?'warn':(s.indexOf('B-')===0||s.indexOf('E-')===0?'stop':'blue'));return '<span class="tag '+c+'">'+esc(s||'—')+'</span>';}
function render(){
  var kw=(document.getElementById('kw').value||'').trim(), fSt=document.getElementById('fSt').value, fDec=document.getElementById('fDec').value;
  var rows=ROWS.filter(function(r){ return (!kw || r.inspectionlot.indexOf(kw)>=0 || r.material.indexOf(kw)>=0 || r.name.indexOf(kw)>=0 || r.batch.indexOf(kw)>=0) && (!fSt || r.status===fSt) && (!fDec || r.decision.indexOf(fDec)===0); });
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    var dcSel='<select id="dc-'+r.id+'" style="padding:2px 4px;border:1px solid #ccc;border-radius:4px;font-size:11.5px"><option value="">判定</option><option value="A">A 接收</option><option value="B">B 拒收</option><option value="C">C 让步</option><option value="D">D 返工</option><option value="E">E 报废</option></select>';
    return '<tr><td><b>'+esc(r.inspectionlot||r.code||'(待编号)')+'</b></td><td>'+esc(r.material)+'</td><td>'+esc(r.batch||'—')+'</td><td>'+esc(r.inspectionlottype||'—')+'</td><td style="font-size:11.5px">'+esc(r.inspectionlotorigin||'—')+'</td><td class="qty">'+esc(r.qty)+' '+esc(r.unit)+'</td><td>'+tag(r.status)+'</td><td>'+decTag(r.decision)+'</td><td>'+esc(r.decidedby||'—')+(r.decidedon?'<br><span style="font-size:11px;color:#888">'+esc((r.decidedon||'').slice(0,10))+'</span>':'')+'</td><td style="white-space:nowrap"><a class="op" href="/form.php?f=f-insp-master&id='+r.id+'">查看</a>'+dcSel+' <a class="op" href="javascript:void(0)" onclick="decide('+r.id+')" style="color:#B06E1B">⇄库存联动</a></td></tr>';
  }).join('');
}
/* 检验→库存联动：判定 A-E → 回写台账质检状态 + 状态凭证（321放行/331冻结） */
function decide(id){
  var r=ROWS.find(function(x){return x.id===id;});
  if(!r) return;
  var dc=document.getElementById('dc-'+id).value;
  if(!dc){toast('请先选择判定（A/B/C/D/E）');return;}
  if(!confirm('判定检验批 '+r.inspectionlot+' 为 '+dc+'？将回写库存质检状态并生成状态凭证')) return;
  var m=document.getElementById('msg');m.textContent='⏳ 联动中...';m.style.color='var(--amber)';
  fetch('/api/matdoc/inspect-decision',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({inspectionlot:r.inspectionlot,decision:dc})}).then(function(res){return res.json();}).then(function(r2){
    if(r2.ok){m.textContent='✅ '+r2.msg;m.style.color='var(--brand)';setTimeout(function(){location.reload();},1200);}
    else{m.textContent='❌ '+r2.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
render();
</script>
</body>
</html>
