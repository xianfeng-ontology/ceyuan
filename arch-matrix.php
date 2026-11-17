<?php
/* 🧭 六层自评矩阵（N1 · 只读） */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>🧭 六层自评矩阵</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}.wrap{max-width:1000px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:8px}
.tile{background:#f7f6f2;border-radius:10px;padding:10px}.tile b{font-size:16px;display:block}.tile span{font-size:11px;color:#8a8880}
table{width:100%;border-collapse:collapse;font-size:12px}td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
.bar{height:8px;background:#e8e6df;border-radius:4px;overflow:hidden}.bar i{display:block;height:8px;background:#0f6e56}
.ok{color:#0f6e56}.warn{color:#b8860b}.bad{color:#c0392b}
</style></head><body><div class="wrap">
<div class="top"><h1>🧭 六层自评矩阵</h1><span class="sub">只读 · 每层 1–5 分（能力+真实证据）</span></div>
<div class="card"><b>总评</b><div id="sum" class="grid"></div></div>
<div class="card"><b>六层</b><div id="layers" style="margin-top:8px"></div></div>
<div class="card"><b>前 5 缺口（建议先补）</b><div id="gaps" style="margin-top:8px"></div></div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
fetch('/api/arch/matrix').then(r=>r.json()).then(function(j){
  if(!j.ok){toastMsg(j.error||'失败');return;}
  document.getElementById('sum').innerHTML=
    '<div class="tile"><b class="'+(j.total_score>=18?'ok':'warn')+'">'+j.total_score+'/'+j.max_score+'</b><span>总分</span></div>'
    +'<div class="tile"><b>'+esc(j.level)+'</b><span>成熟度</span></div>'
    +'<div class="tile"><b>'+esc((j.generated_at||'').slice(0,16))+'</b><span>生成时间</span></div>';
  document.getElementById('layers').innerHTML='<table><tr><th>层</th><th>分</th><th></th><th>缺口</th></tr>'
    +j.layers.map(function(l){return '<tr><td>'+l.key+' '+esc(l.name)+'</td><td><b>'+l.score+'</b>/5</td><td><div class="bar"><i style="width:'+(l.score*20)+'%"></i></div></td><td style="font-size:11px">'+l.gaps.map(esc).join('；')+'</td></tr>';}).join('')+'</table>';
  document.getElementById('gaps').innerHTML='<ol style="font-size:13px;margin:6px 0 0 18px">'+j.top_gaps.map(g=>'<li>'+esc(g)+'</li>').join('')+'</ol>';
}).catch(function(){toastMsg('网络错误');});
</script></body></html>
