<?php
/** 🤝 合作伙伴门户（老路 2026-08-14：供应商+客户放 1 个 APP）
 * 双 tab：供应商主数据（f-sup-master / SUP）/ 客户主数据（f-cus-master / CUS） */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* 读取两个主数据列表 */
function listMaster(PDO $pdo, string $entity, array $fields): array {
    $st = $pdo->prepare('SELECT id, data_json, created_by, created_at FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 200');
    $st->execute([$entity]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $row = ['id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'created_at' => (string) $r['created_at']];
        foreach ($fields as $fk) { $row[$fk] = (string) ($d[$fk] ?? ''); }
        $out[] = $row;
    }
    return $out;
}
$sups = listMaster($pdo, 'sup_master', ['name', 'sup_type1', 'sup_type2', 'coop_status', 'grade', 'contact', 'phone']);
$cuss = listMaster($pdo, 'cus_master', ['name', 'cus_type1', 'cus_type2', 'coop_status', 'credit_grade', 'contact', 'phone']);
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>🤝 合作伙伴</title>
<link rel="stylesheet" href="/assets/partner-center.css?v=20260818">
<script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>🤝 合作伙伴</h1>
  <span class="sub">供应商 × 客户 · 外部组织统一管理（ONT-002 外部组织本体）</span>
  <span style="flex:1"></span>
  <button class="btn btn-g" onclick="location.href='/'">← 返回</button>
</div>
<div class="wrap">
  <div class="tabs">
    <button class="on" id="tab-sup" onclick="showTab('sup')">🏭 供应商（<?= count($sups) ?>）</button>
    <button id="tab-cus" onclick="showTab('cus')">🏪 客户（<?= count($cuss) ?>）</button>
  </div>

  <div class="sec on" id="sec-sup">
    <div class="cards">
      <div class="card"><div class="n"><?= count($sups) ?></div><div class="t">供应商总数</div></div>
      <?php $ok = count(array_filter($sups, fn($s) => $s['coop_status'] === '正常合作')); $a = count(array_filter($sups, fn($s) => $s['grade'] === 'A级')); $risk = count(array_filter($sups, fn($s) => $s['grade'] === 'D级')); ?>
      <div class="card"><div class="n"><?= $ok ?></div><div class="t">正常合作</div></div>
      <div class="card"><div class="n"><?= $a ?></div><div class="t">A级供应商</div></div>
      <div class="card"><div class="n"><?= $risk ?></div><div class="t">D级(待淘汰)</div></div>
    </div>
    <div class="panel">
      <div class="bar">
        <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#rows-sup tbody','合作伙伴_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw-sup" placeholder="搜索供应商…" onkeydown="if(event.key==='Enter')filterSup()">
        <select id="f-st-sup" onchange="filterSup()" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px"><option value="">状态·全部</option><option>正常合作</option><option>暂停合作</option><option>已终止</option></select>
        <button class="btn btn-g" onclick="filterSup()">🔍</button>
        <span style="flex:1"></span>
        <a class="btn btn-p" href="/form.php?f=f-sup-master">＋ 新增供应商</a>
      </div>
      <table><thead><tr><th>编码</th><th>名称</th><th>一级分类</th><th>二级分类</th><th>状态</th><th>评级</th><th>联系人</th><th>操作</th></tr></thead>
      <tbody id="rows-sup"></tbody></table>
    </div>
  </div>

  <div class="sec" id="sec-cus">
    <div class="cards">
      <div class="card"><div class="n"><?= count($cuss) ?></div><div class="t">客户总数</div></div>
      <?php $cok = count(array_filter($cuss, fn($c) => $c['coop_status'] === '正常合作')); $aa = count(array_filter($cuss, fn($c) => $c['credit_grade'] === 'AA')); ?>
      <div class="card"><div class="n"><?= $cok ?></div><div class="t">正常合作</div></div>
      <div class="card"><div class="n"><?= $aa ?></div><div class="t">AA级信用</div></div>
      <div class="card"><div class="n"><?= count(array_filter($cuss, fn($c) => $c['cus_type1'] === '餐饮连锁')) ?></div><div class="t">餐饮连锁客户</div></div>
    </div>
    <div class="panel">
      <div class="bar">
        <input id="kw-cus" placeholder="搜索客户…" onkeydown="if(event.key==='Enter')filterCus()">
        <button class="btn btn-g" onclick="filterCus()">🔍</button>
        <span style="flex:1"></span>
        <a class="btn btn-p" href="/form.php?f=f-cus-master">＋ 新增客户</a>
      </div>
      <table><thead><tr><th>编码</th><th>名称</th><th>一级分类</th><th>二级分类</th><th>状态</th><th>信用</th><th>联系人</th><th>操作</th></tr></thead>
      <tbody id="rows-cus"></tbody></table>
    </div>
  </div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var SUPS = <?= json_encode($sups, JSON_UNESCAPED_UNICODE) ?>;
var CUSS = <?= json_encode($cuss, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){ return '<span class="tag '+(s==='正常合作'?'ok':(s==='已终止'||s==='黑名单'||s==='淘汰'?'stop':'warn'))+'">'+esc(s)+'</span>'; }
function showTab(t){
  document.getElementById('tab-sup').className = t==='sup'?'on':'';
  document.getElementById('tab-cus').className = t==='cus'?'on':'';
  document.getElementById('sec-sup').className = t==='sup'?'sec on':'sec';
  document.getElementById('sec-cus').className = t==='cus'?'sec on':'sec';
}
function filterSup(){
  var kw=(document.getElementById('kw-sup').value||'').trim();
  var st=document.getElementById('f-st-sup')?document.getElementById('f-st-sup').value:'';
  var rows=SUPS.filter(function(r){
    if(kw && r.code.indexOf(kw)<0 && r.name.indexOf(kw)<0 && r.sup_type1.indexOf(kw)<0 && r.contact.indexOf(kw)<0) return false;
    if(st && r.coop_status!==st) return false;
    return true;
  });
  var tb=document.getElementById('rows-sup');
  if(!rows.length){ tb.innerHTML='<tr><td colspan="8" class="empty">还没有供应商——点「新增供应商」创建</td></tr>'; return; }
  tb.innerHTML=rows.map(function(r){ return '<tr><td><b>'+esc(r.code||'(待编号)')+'</b></td><td>'+esc(r.name)+'</td><td>'+esc(r.sup_type1)+'</td><td>'+esc(r.sup_type2)+'</td><td>'+tag(r.coop_status)+'</td><td>'+esc(r.grade)+'</td><td>'+esc(r.contact)+(r.phone?'<br><span style="font-size:11px;color:#888">'+esc(r.phone)+'</span>':'')+'</td><td><a class="op" href="/form.php?f=f-sup-master&id='+r.id+'">查看/编辑</a></td></tr>'; }).join('');
}
function filterCus(){
  var kw=(document.getElementById('kw-cus').value||'').trim();
  var rows=CUSS.filter(function(r){ return !kw || r.code.indexOf(kw)>=0 || r.name.indexOf(kw)>=0 || r.cus_type1.indexOf(kw)>=0 || r.contact.indexOf(kw)>=0; });
  var tb=document.getElementById('rows-cus');
  if(!rows.length){ tb.innerHTML='<tr><td colspan="8" class="empty">还没有客户——点「新增客户」创建</td></tr>'; return; }
  tb.innerHTML=rows.map(function(r){ return '<tr><td><b>'+esc(r.code||'(待编号)')+'</b></td><td>'+esc(r.name)+'</td><td>'+esc(r.cus_type1)+'</td><td>'+esc(r.cus_type2)+'</td><td>'+tag(r.coop_status)+'</td><td>'+esc(r.credit_grade)+'</td><td>'+esc(r.contact)+(r.phone?'<br><span style="font-size:11px;color:#888">'+esc(r.phone)+'</span>':'')+'</td><td><a class="op" href="/form.php?f=f-cus-master&id='+r.id+'">查看/编辑</a></td></tr>'; }).join('');
}
filterSup(); filterCus();
</script>
</body>
</html>
