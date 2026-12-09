<?php
/** 📐 指标口径注册表（老路 2026-08-15：DataAgent 照镜子 ①——解决"像对的答案"）
 * 企业指标统一口径：AI 取数必须按此口径，不得随意选字段；口径冲突以注册表为准 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$rows = [];
require_once __DIR__ . '/core/mask-inc.php';
foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'metric_defs\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $d = mask_row('metric_defs', $d);   /* 🔐 涉密字段按权限遮蔽（2026-12-03） */
    $rows[] = [
        'id' => (int) $r['id'],
        'metriccode' => (string) ($d['metriccode'] ?? ''),
        'name' => (string) ($d['name'] ?? ''),
        'definition' => (string) ($d['definition'] ?? ''),
        'formula' => (string) ($d['formula'] ?? ''),
        'timebasis' => (string) ($d['timebasis'] ?? ''),
        'dependencies' => (string) ($d['dependencies'] ?? ''),
        'dimensions' => (string) ($d['dimensions'] ?? ''),
        'datasource' => (string) ($d['datasource'] ?? ''),
        'status' => (string) ($d['status'] ?? '启用'),
    ];
}
usort($rows, fn($a, $b) => strcmp($a['metriccode'], $b['metriccode']));
$cOn = count(array_filter($rows, fn($r) => $r['status'] === '启用'));
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>📐 指标口径注册表 · 策元本体</title>
<link rel="stylesheet" href="/assets/metric-center.css?v=20260818">
</head>
<body>
<div class="top">
  <h1>📐 指标口径注册表</h1>
  <span class="sub">企业指标统一口径 · AI 取数必须按此口径 · 口径冲突以注册表为准</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/form.php?f=f-metric-defs">➕ 新增指标</a>
    <a class="btn btn-g" href="/sales-center.php">🚚 销售执行台</a>
    <a class="btn btn-g" href="/stock-center.php">📊 库存台账</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n"><?= count($rows) ?></div><div class="t">指标总数</div></div>
    <div class="card"><div class="n" style="color:var(--brand)"><?= $cOn ?></div><div class="t">已启用</div></div>
    <div class="card"><div class="n" style="color:var(--brand2)"><?= count(array_filter($rows, fn($r) => strpos($r['metriccode'], 'REV') === 0 || strpos($r['metriccode'], 'NET') === 0 || strpos($r['metriccode'], 'GROSS') === 0)) ?></div><div class="t">收入/毛利类</div></div>
    <div class="card"><div class="n" style="color:#BA7517"><?= count(array_filter($rows, fn($r) => strpos($r['metriccode'], 'STOCK') === 0 || strpos($r['metriccode'], 'OPEN') === 0)) ?></div><div class="t">库存/履约类</div></div>
  </div>
  <div class="hint">💡 铁律：AI 回答指标类问题必须先查本注册表口径——"收入按什么时间算？毛利看什么？库存可用怎么算？" 未注册指标不得编造口径。口径在 kb_docs（metric:defs）中随 AI 问答自动注入。</div>
  <div class="panel">
    <div class="bar">
      <input id="kw" placeholder="搜索 指标名称 / 编码 / 口径关键词（如 收入、库存、开票）" oninput="render()">
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <div class="mgrid" id="mgrid"></div>
    <div class="empty" id="empty" style="display:none">暂无指标，点「➕ 新增指标」注册第一个口径</div>
  </div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS = <?= json_encode($rows, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function render(){
  var kw=(document.getElementById('kw').value||'').trim();
  var rows=ROWS.filter(function(r){
    if(!kw)return true;
    var hay=r.metriccode+' '+r.name+' '+r.definition+' '+r.formula+' '+r.dimensions;
    return hay.indexOf(kw)>=0;
  });
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('mgrid').innerHTML=rows.map(function(r){
    return '<div class="mcard"><div class="mhead"><span class="mname">'+esc(r.name)+'</span>'+
      '<span class="mcode">'+esc(r.metriccode)+'</span>'+
      '<span class="tag '+(r.status==='启用'?'on':'off')+'">'+esc(r.status)+'</span>'+
      '<span class="tag" style="background:#EAF3DE;color:#3B6D11">'+esc(r.timebasis)+'</span></div>'+
      '<div class="mdef"><b>口径：</b>'+esc(r.definition)+'</div>'+
      (r.formula?'<div class="mdef"><b>公式：</b>'+esc(r.formula)+'</div>':'')+
      '<div class="meta"><span>📦 来源：'+esc(r.datasource||'—')+'</span>'+
      '<span>🧩 维度：'+esc(r.dimensions||'—')+'</span>'+
      (r.dependencies?'<span>🔗 依赖：'+esc(r.dependencies)+'</span>':'')+
      '</div></div>';
  }).join('');
}
render();
</script>
</body>
</html>
