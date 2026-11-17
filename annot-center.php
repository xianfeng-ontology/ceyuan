<?php
/* 🏷 数据标注中心（③ 数据标注 AI 员工 · 老路 2026-08-15）
   AI 自动为本体/单据做类型/属性/特征/行为/风险/标签/类别标注
   范式：AI 出草案(pending) → 人工确认(confirmed)生效 → 台账供 AI 问答注入（活知识图谱） */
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
<title>🏷 数据标注中心 · 策元本体</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/annot-center.css?v=20260818">
</head>
<body>
<div class="wrap">
  <div class="top">
    <div>
      <h1>🏷 数据标注中心（AI 员工自动标注 · 人工确认生效）</h1>
      <div class="sub">数据标注师：自动为本体/单据做 类型/属性/特征/行为/风险/标签/类别 标注 —— AI 只出草案，人工确认才生效，台账供 AI 问答注入（活知识图谱）</div>
    </div>
    <button class="btn btn-gray" onclick="loadItems()">🔄 刷新</button>
  </div>
  <div class="dim-tabs" id="dimTabs"></div>
  <div class="cards">
    <div class="card"><div class="n" id="cTotal">-</div><div class="l">标注总数</div></div>
    <div class="card"><div class="n" id="cPending" style="color:#B26A00">-</div><div class="l">待人工确认</div></div>
    <div class="card"><div class="n" id="cConfirmed" style="color:var(--brand)">-</div><div class="l">已生效标注</div></div>
    <div class="card"><div class="n" id="cRejected" style="color:#888">-</div><div class="l">已驳回</div></div>
  </div>
  <div class="panel">
    <div class="targetbar">
      <b style="font-size:14px">🎯 选择标注对象（<span id="dimName">-</span>）</b>
      <select class="sel" id="targetSel" onchange="loadTargets()"></select>
      <span class="kv" id="targetInfo"></span>
      <span style="flex:1"></span>
      <button class="btn btn-gray" onclick="selectAll('rowck', true)">全选</button>
      <button class="btn btn-gray" onclick="selectAll('rowck', false)">清空</button>
      <button class="btn btn-p" onclick="annotRun()">🤖 数据标注师分析</button>
    </div>
    <div id="rowsBox" style="min-height:70px;color:#999;padding:18px;text-align:center">加载中…</div>
    <div class="msg" id="msg"></div>
  </div>
  <div class="panel">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
      <b style="font-size:14px">📋 标注台账（<span id="ledgerTitle">全部</span>）</b>
      <div>
        <button class="btn btn-gray" onclick="filterLedger('')">全部</button>
        <button class="btn btn-gray" onclick="filterLedger('pending')">待确认</button>
        <button class="btn btn-gray" onclick="filterLedger('confirmed')">已生效</button>
        <button class="btn btn-gray" onclick="filterLedger('rejected')">已驳回</button>
        <button class="btn btn-g" onclick="confirmSel()">✅ 确认所选</button>
        <button class="btn btn-r" onclick="rejectSel()">❌ 驳回所选</button>
      </div>
    </div>
    <div id="ledgerBox" style="min-height:60px;color:#999;padding:18px;text-align:center">加载中…</div>
  </div>
</div>
<script>
let DIMS = [];
let CUR_DIM = 'attribute';
let CUR_TARGET = 'raw_master';
let ROWS = [];
let LEDGER = [];
let LEDGER_FILTER = 'pending';
function loadDims(){
  fetch('/api/annot/dimensions').then(r => r.json()).then(d => {
    DIMS = d.rows || [];
    const box = document.getElementById('dimTabs');
    box.innerHTML = DIMS.map(x => '<a href="javascript:void(0)" data-t="' + x.annot_type + '" class="' + (x.annot_type === CUR_DIM ? 'on' : '') + '">' + x.icon + ' ' + x.name + '</a>').join('');
    box.querySelectorAll('a').forEach(a => a.onclick = () => { CUR_DIM = a.dataset.t; loadDims(); loadTargets(); loadItems(); });
    loadTargets();
  });
}
function loadTargets(){
  const cur = DIMS.find(x => x.annot_type === CUR_DIM);
  document.getElementById('dimName').textContent = cur ? cur.name : CUR_DIM;
  fetch('/api/annot/targets').then(r => r.json()).then(d => {
    const sel = document.getElementById('targetSel');
    sel.innerHTML = d.rows.map(t => '<option value="' + t.target_type + '">' + t.label + '（' + t.count + '）</option>').join('');
    sel.value = CUR_TARGET;
    loadRows();
  });
}
function loadRows(){
  const t = document.getElementById('targetSel').value; CUR_TARGET = t;
  fetch('/api/annot/targets').then(r => r.json()).then(d => {
    const tt = d.rows.find(x => x.target_type === t);
    document.getElementById('targetInfo').textContent = tt ? '共 ' + tt.count + ' 条目标' : '';
  });
  /* 目标数据（标注专用接口） */
  fetch('/api/annot/targets-data?target_type=' + t + '&limit=100').then(r => r.json()).then(d => {
    ROWS = d.rows || [];
    const box = document.getElementById('rowsBox');
    if (!ROWS.length) { box.innerHTML = '该实体暂无数据'; return; }
    box.innerHTML = '<table><tr><th style="width:30px"></th><th>编码</th><th>名称</th><th>摘要</th></tr>'
      + ROWS.map(r => '<tr><td><input type="checkbox" class="rowck" data-id="' + r.id + '" checked></td><td>' + esc(r.code || '#' + r.id) + '</td><td>' + esc(r.name) + '</td><td style="color:#888">' + esc(String(r.desc || '').slice(0, 50)) + '</td></tr>').join('')
      + '</table>';
  }).catch(() => { document.getElementById('rowsBox').innerHTML = '加载失败，请刷新'; });
}
function selectAll(cls, on){ document.querySelectorAll('.' + cls).forEach(c => c.checked = on); }
function annotRun(){
  const ids = Array.from(document.querySelectorAll('.rowck:checked')).map(c => +c.dataset.id);
  if (!ids.length) { showMsg('请先勾选要标注的目标', 'err'); return; }
  if (ids.length > 20) { showMsg('一次最多标注 20 条，请减少勾选', 'err'); return; }
  showMsg('<span class="spin"></span> 数据标注师分析中…（按维度自动标注，AI 只出草案）', '');
  fetch('/api/annot/run', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ target_type: CUR_TARGET, ids, annot_type: CUR_DIM }) })
    .then(r => r.json()).then(d => {
      if (!d.ok) { showMsg(d.msg || '标注失败', 'err'); return; }
      showMsg(d.msg, 'ok');
      loadItems();
    }).catch(e => showMsg('标注失败：' + e.message, 'err'));
}
function loadItems(){
  fetch('/api/annot/items?status=' + LEDGER_FILTER + '&annot_type=' + CUR_DIM + '&limit=200').then(r => r.json()).then(d => {
    document.getElementById('cTotal').textContent = (d.stats.pending || 0) + (d.stats.confirmed || 0) + (d.stats.rejected || 0);
    document.getElementById('cPending').textContent = d.stats.pending || 0;
    document.getElementById('cConfirmed').textContent = d.stats.confirmed || 0;
    document.getElementById('cRejected').textContent = d.stats.rejected || 0;
    LEDGER = d.rows || [];
    const box = document.getElementById('ledgerBox');
    if (!LEDGER.length) { box.innerHTML = '暂无标注记录'; return; }
    box.innerHTML = '<table><tr><th style="width:30px"></th><th>目标</th><th>标注</th><th>值</th><th>置信</th><th>理由</th><th>状态</th><th>时间</th></tr>'
      + LEDGER.map(r => '<tr><td><input type="checkbox" class="lgck" data-id="' + r.id + '"' + (r.status !== 'pending' ? ' disabled' : '') + '></td>'
        + '<td>' + esc(r.target_label || r.target_type + '#' + r.target_id) + '</td>'
        + '<td>' + esc(r.key) + '</td>'
        + '<td style="max-width:220px">' + esc(r.value) + '</td>'
        + '<td class="conf">' + Math.round((r.confidence || 0) * 100) + '%</td>'
        + '<td style="color:#888;max-width:260px">' + esc(r.reason) + '</td>'
        + '<td><span class="badge b-' + r.status + '">' + { pending: '待确认', confirmed: '已生效', rejected: '已驳回' }[r.status] + '</span></td>'
        + '<td style="color:#888">' + esc((r.confirmed_at || r.created_at || '').slice(5, 16)) + '</td></tr>').join('')
      + '</table>';
  });
}
function filterLedger(s){ LEDGER_FILTER = s; document.getElementById('ledgerTitle').textContent = { '': '全部', pending: '待确认', confirmed: '已生效', rejected: '已驳回' }[s]; loadItems(); }
function confirmSel(){
  const ids = Array.from(document.querySelectorAll('.lgck:checked')).map(c => +c.dataset.id);
  if (!ids.length) { showMsg('请勾选要确认的标注', 'err'); return; }
  fetch('/api/annot/confirm', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ids }) })
    .then(r => r.json()).then(d => { showMsg(d.msg, d.ok ? 'ok' : 'err'); if (d.ok) loadItems(); });
}
function rejectSel(){
  const ids = Array.from(document.querySelectorAll('.lgck:checked')).map(c => +c.dataset.id);
  if (!ids.length) { showMsg('请勾选要驳回的标注', 'err'); return; }
  fetch('/api/annot/reject', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ids }) })
    .then(r => r.json()).then(d => { showMsg(d.msg, d.ok ? 'ok' : 'err'); if (d.ok) loadItems(); });
}
function showMsg(t, cls){
  const m = document.getElementById('msg');
  m.className = 'msg show ' + cls;
  m.innerHTML = t;
}
function esc(s){ return (s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
loadDims(); loadItems();
</script>
</body>
</html>
