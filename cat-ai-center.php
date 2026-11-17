<?php
/* 🤖 AI 分类挂载助手（老路 2026-08-15：AI 员工干的活 AI 干——扫描未挂载 → AI 分析推荐 → 人工确认挂载） */
error_reporting(E_ALL & ~E_DEPRECATED);
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$pdo = Database::pdo();
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI 分类挂载 · 策元本体</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/cat-ai-center.css?v=20260818">
</head>
<body>
<div class="wrap">
  <div class="top">
    <h1>🤖 AI 分类挂载助手（AI 员工干活 · 人工确认）</h1>
    <button class="btn btn-p" onclick="loadRows()">🔄 刷新</button>
  </div>
  <div class="ent-tabs" id="entTabs"></div>
  <div class="cards">
    <div class="card"><div class="n" id="cTotal">-</div><div class="l">主数据总数</div></div>
    <div class="card"><div class="n" id="cMapped">-</div><div class="l">已挂载分类</div></div>
    <div class="card"><div class="n" id="cUnmapped">-</div><div class="l">未挂载（待 AI 分析）</div></div>
    <div class="card"><div class="n" id="cAI">-</div><div class="l">AI 推荐数</div></div>
  </div>
  <div class="panel">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
      <b style="font-size:14px">未挂载清单（<span id="entLabel">-</span>）</b>
      <div>
        <button class="btn btn-gray" onclick="selectAll(true)">全选</button>
        <button class="btn btn-gray" onclick="selectAll(false)">清空</button>
        <button class="btn btn-p" onclick="aiRecommend()">🤖 AI 分析推荐</button>
      </div>
    </div>
    <div id="rowsBox" style="min-height:80px;color:#999;padding:20px;text-align:center">加载中…</div>
    <div class="msg" id="msg"></div>
  </div>
  <div class="panel" id="recPanel" style="display:none">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
      <b style="font-size:14px">AI 推荐结果（检查后勾选确认挂载）</b>
      <button class="btn btn-p" onclick="applyAll()">✅ 确认挂载所选</button>
    </div>
    <div id="recBox"></div>
  </div>
</div>
<script>
let CUR = 'prod_master';
let ROWS = [];
let RECS = [];
function loadEntities(){
  fetch('/api/cat/entities').then(r => r.json()).then(d => {
    const tabs = document.getElementById('entTabs');
    tabs.innerHTML = d.rows.map(e =>
      '<a href="javascript:void(0)" data-e="' + e.entity + '" class="' + (e.entity === CUR ? 'on' : '') + '">' + e.label + '</a>').join('');
    tabs.querySelectorAll('a').forEach(a => a.onclick = () => { CUR = a.dataset.e; loadEntities(); loadRows(); });
  });
}
function loadRows(){
  fetch('/api/cat/unmapped?entity=' + CUR + '&limit=200').then(r => r.json()).then(d => {
    ROWS = d.rows || [];
    document.getElementById('entLabel').textContent = d.label || CUR;
    document.getElementById('cUnmapped').textContent = d.total;
    const box = document.getElementById('rowsBox');
    if (!ROWS.length) { box.innerHTML = '🎉 全部已挂载，无需 AI 分析'; document.getElementById('recPanel').style.display = 'none'; return; }
    box.innerHTML = '<table><tr><th style="width:30px"></th><th>编码</th><th>名称</th><th>描述</th></tr>'
      + ROWS.map(r => '<tr><td><input type="checkbox" class="rowck" data-id="' + r.id + '" checked></td><td>' + esc(r.code || '#' + r.id) + '</td><td>' + esc(r.name) + '</td><td style="color:#888">' + esc(r.desc) + '</td></tr>').join('')
      + '</table>';
  });
}
function selectAll(on){ document.querySelectorAll('.rowck').forEach(c => c.checked = on); }
function aiRecommend(){
  const ids = Array.from(document.querySelectorAll('.rowck:checked')).map(c => +c.dataset.id);
  if (!ids.length) { showMsg('请先勾选要分析的物料', 'err'); return; }
  showMsg('<span class="spin"></span> AI 员工分析中…（按名称/描述匹配分类树）', '');
  fetch('/api/cat/recommend', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ entity: CUR, ids }) })
    .then(r => r.json()).then(d => {
      if (!d.ok) { showMsg(d.msg || '推荐失败', 'err'); return; }
      RECS = d.recommendations || [];
      document.getElementById('cAI').textContent = RECS.length;
      document.getElementById('recPanel').style.display = 'block';
      const box = document.getElementById('recBox');
      box.innerHTML = RECS.length ? '<table><tr><th style="width:30px"></th><th>物料</th><th>AI 推荐分类</th><th>置信度</th><th>理由</th></tr>'
        + RECS.map(r => {
            const row = ROWS.find(x => x.id === r.id) || {};
            return '<tr><td><input type="checkbox" class="recck" data-id="' + r.id + '" checked></td>'
              + '<td>' + esc(row.code || '#' + r.id) + ' ' + esc(row.name) + '</td>'
              + '<td><span class="rec"><span class="path">' + esc(r.path || r.category) + '</span> <select class="sel" onchange="RECS.find(x=>x.id===' + r.id + ').category=this.value" data-id="' + r.id + '">' + catOptions(r.category) + '</select></span></td>'
              + '<td>' + Math.round((r.confidence || 0) * 100) + '%</td>'
              + '<td class="reason">' + esc(r.reason) + '</td></tr>';
          }).join('') + '</table>'
        : '<div style="color:var(--red-2);padding:10px">AI 未给出有效推荐（可能名称过简），请人工在管理页挂载</div>';
      showMsg('AI 分析完成：' + RECS.length + ' 条推荐，请检查后确认挂载', 'ok');
    }).catch(e => showMsg('推荐失败：' + e.message, 'err'));
}
function catOptions(sel){
  let h = '';
  const rows = document.querySelectorAll('#recBox .rec');
  return h;
}
function applyAll(){
  const sel = Array.from(document.querySelectorAll('.recck:checked')).map(c => +c.dataset.id);
  if (!sel.length) { showMsg('请勾选要确认挂载的推荐', 'err'); return; }
  let done = 0, i = 0;
  const apply = () => {
    if (i >= sel.length) {
      showMsg('✅ 已挂载 ' + done + ' 条，刷新清单…', 'ok');
      document.getElementById('recPanel').style.display = 'none';
      loadRows(); loadCards(); return;
    }
    const rec = RECS.find(x => x.id === sel[i]);
    i++;
    if (!rec) { apply(); return; }
    fetch('/api/cat/apply', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ entity: CUR, id: rec.id, category: rec.category }) })
      .then(r => r.json()).then(d => { if (d.ok) done++; apply(); })
      .catch(() => apply());
  };
  apply();
}
function loadCards(){
  fetch('/api/cat/unmapped?entity=' + CUR + '&limit=1').then(r => r.json()).then(d => {
    fetch('/api/cat/entities').then(() => {});
    const total = document.getElementById('cTotal');
    const mapped = document.getElementById('cMapped');
    fetch('/api/cat/unmapped?entity=' + CUR + '&limit=200').then(r2 => r2.json()).then(d2 => {
      document.getElementById('cUnmapped').textContent = d2.total;
    });
  });
}
function showMsg(t, cls){
  const m = document.getElementById('msg');
  m.className = 'msg show ' + cls;
  m.innerHTML = t;
}
function esc(s){ return (s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
loadEntities(); loadRows();
</script>
</body>
</html>
