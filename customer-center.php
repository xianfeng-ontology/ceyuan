<?php
/** 🏪 客户中心（老路 2026-08-27：合作伙伴拆分为 供应商 + 客户 独立 APP）
 * 数据源：cus_master（f-cus-master / CUS），ONT-002 外部组织本体 · 客户 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function cjep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function listCus(PDO $pdo): array {
    $st = $pdo->prepare('SELECT id, data_json, created_at FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 200');
    $st->execute(['cus_master']);
    $out = [];
    require_once __DIR__ . '/core/mask-inc.php';
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        /* 🔐 客户手机号等涉密字段按权限遮蔽（2026-12-03） */
        $d = mask_row('cus_master', $d);
        $row = ['id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'created_at' => (string) $r['created_at']];
        foreach (['name', 'cus_type1', 'cus_type2', 'coop_status', 'credit_grade', 'contact', 'phone'] as $fk) { $row[$fk] = (string) ($d[$fk] ?? ''); }
        $out[] = $row;
    }
    return $out;
}
$cuss = listCus($pdo);
$cok = count(array_filter($cuss, fn($c) => $c['coop_status'] === '正常合作'));
$aa = count(array_filter($cuss, fn($c) => $c['credit_grade'] === 'AA'));
$cater = count(array_filter($cuss, fn($c) => $c['cus_type1'] === '餐饮连锁'));
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>🏪 客户中心</title>
<link rel="stylesheet" href="/assets/partner-center.css?v=20260818">
<script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="top">
  <h1>🏪 客户中心</h1>
  <span class="sub">客户主数据 · 外部组织本体（ONT-002 · EXT_CUS）</span>
  <span style="flex:1"></span>
  <a class="btn btn-g" href="/partner-center.php">🤝 合作伙伴</a>
  <button class="btn btn-g" onclick="location.href='/'">← 返回</button>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n"><?= count($cuss) ?></div><div class="t">客户总数</div></div>
    <div class="card"><div class="n"><?= $cok ?></div><div class="t">正常合作</div></div>
    <div class="card"><div class="n"><?= $aa ?></div><div class="t">AA级信用</div></div>
    <div class="card"><div class="n"><?= $cater ?></div><div class="t">餐饮连锁客户</div></div>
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
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var CUSS = <?= json_encode($cuss, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){ return '<span class="tag '+(s==='正常合作'?'ok':(s==='已终止'||s==='黑名单'?'stop':'warn'))+'">'+esc(s)+'</span>'; }
function filterCus(){
  var kw=(document.getElementById('kw-cus').value||'').trim();
  var rows=CUSS.filter(function(r){ return !kw || r.code.indexOf(kw)>=0 || r.name.indexOf(kw)>=0 || r.cus_type1.indexOf(kw)>=0 || r.contact.indexOf(kw)>=0; });
  var tb=document.getElementById('rows-cus');
  if(!rows.length){ tb.innerHTML='<tr><td colspan="8" class="empty">还没有客户——点「新增客户」创建</td></tr>'; return; }
  tb.innerHTML=rows.map(function(r){ return '<tr><td><b>'+esc(r.code||'(待编号)')+'</b></td><td>'+esc(r.name)+'</td><td>'+esc(r.cus_type1)+'</td><td>'+esc(r.cus_type2)+'</td><td>'+tag(r.coop_status)+'</td><td>'+esc(r.credit_grade)+'</td><td>'+esc(r.contact)+(r.phone?'<br><span style="font-size:11px;color:#888">'+esc(r.phone)+'</span>':'')+'</td><td><a class="op" href="/form.php?f=f-cus-master&id='+r.id+'">查看/编辑</a></td></tr>'; }).join('');
}
filterCus();
</script>
</body>
</html>
