<?php
/** 🏭 供应商中心（老路 2026-08-27：合作伙伴拆分为 供应商 + 客户 独立 APP）
 * 数据源：sup_master（f-sup-master / SUP），ONT-002 外部组织本体 · 供应商 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function sjep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function listSup(PDO $pdo): array {
    $st = $pdo->prepare('SELECT id, data_json, created_at FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 200');
    $st->execute(['sup_master']);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $row = ['id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'created_at' => (string) $r['created_at']];
        foreach (['name', 'sup_type1', 'sup_type2', 'coop_status', 'grade', 'contact', 'phone'] as $fk) { $row[$fk] = (string) ($d[$fk] ?? ''); }
        $out[] = $row;
    }
    return $out;
}
$sups = listSup($pdo);
$ok = count(array_filter($sups, fn($s) => $s['coop_status'] === '正常合作'));
$a = count(array_filter($sups, fn($s) => $s['grade'] === 'A级'));
$risk = count(array_filter($sups, fn($s) => $s['grade'] === 'D级'));
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>🏭 供应商中心</title>
<link rel="stylesheet" href="/assets/partner-center.css?v=20260818">
<script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>🏭 供应商中心</h1>
  <span class="sub">供应商主数据 · 外部组织本体（ONT-002 · EXT_SUP）</span>
  <span style="flex:1"></span>
  <a class="btn btn-g" href="/partner-center.php">🤝 合作伙伴</a>
  <button class="btn btn-g" onclick="location.href='/'">← 返回</button>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n"><?= count($sups) ?></div><div class="t">供应商总数</div></div>
    <div class="card"><div class="n"><?= $ok ?></div><div class="t">正常合作</div></div>
    <div class="card"><div class="n"><?= $a ?></div><div class="t">A级供应商</div></div>
    <div class="card"><div class="n"><?= $risk ?></div><div class="t">D级(待淘汰)</div></div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#rows-sup tbody','供应商_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw-sup" placeholder="搜索供应商…" onkeydown="if(event.key==='Enter')filterSup()">
      <select id="f-st-sup" onchange="filterSup()" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px"><option value="">状态·全部</option><option>正常合作</option><option>暂停合作</option><option>已终止</option></select>
      <button class="btn btn-g" onclick="filterSup()">🔍</button>
      <span style="flex:1"></span>
      <a class="btn btn-p" href="/form.php?f=f-sup-master">＋ 新增供应商</a>
    </div>
    <table><thead><tr><th>编码</th><th>名称</th><th>一级分类</th><th>二级分类</th><th>状态</th><th>评级</th><th>联系人</th><th>操作</th></tr></thead>
    <tbody id="rows-sup"></tbody></table>
  </div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var SUPS = <?= json_encode($sups, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){ return '<span class="tag '+(s==='正常合作'?'ok':(s==='已终止'||s==='黑名单'||s==='淘汰'?'stop':'warn'))+'">'+esc(s)+'</span>'; }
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
filterSup();
</script>
</body>
</html>
