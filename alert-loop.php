<?php
/**
 * 灵萃最小闭环 · 待确认台（页面，2026-10-27）
 * 用户只做一件事：看 AI 草案 → 点【确认】→ 自动回填智味 → 显示已回填。
 * 安全：未登录跳登录页；所有写操作走 POST API（/api/alert-loop/*），页面不直接碰库。
 */
session_start();
require_once __DIR__ . '/core/Database.php';
/* 独立页不能依赖 index.php 的 currentUser()：直接读会话（与 todo.php 的 cur() 同口径） */
$me = $_SESSION['portal_user'] ?? null;
if (is_string($me)) { try { $me = ['username' => $me]; } catch (Throwable $e) {} }
if (!$me) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>预警处置 · 灵萃最小闭环 · 策元</title>
<link rel="stylesheet" href="/assets/toast.js" type="text/css">
<style>
  body{margin:0;font:14px/1.6 -apple-system,"Microsoft YaHei",sans-serif;background:#f6f7fb;color:#1f2937}
  .head{padding:14px 20px;background:#fff;border-bottom:1px solid #e5e7eb;display:flex;align-items:center;gap:12px}
  .head h1{font-size:16px;margin:0}
  .head .sub{color:#6b7280;font-size:12px}
  .wrap{padding:16px 20px}
  .card{background:#fff;border:1px solid #e5e7eb;border-radius:8px;margin-bottom:14px;overflow:hidden}
  .card h2{font-size:13px;margin:0;padding:10px 14px;background:#f9fafb;border-bottom:1px solid #eef0f4;color:#374151}
  table{width:100%;border-collapse:collapse}
  th,td{padding:8px 12px;text-align:left;border-bottom:1px solid #f1f2f6;font-size:13px;vertical-align:top}
  th{color:#6b7280;font-weight:600;background:#fcfcfd}
  .lv-high{color:#dc2626;font-weight:700}.lv-medium{color:#d97706;font-weight:700}.lv-low{color:#6b7280}
  button{padding:4px 12px;border:1px solid #2563eb;background:#2563eb;color:#fff;border-radius:6px;cursor:pointer;font-size:12px}
  button.ghost{background:#fff;color:#2563eb}
  button:disabled{opacity:.5;cursor:not-allowed}
  .muted{color:#9ca3af;font-size:12px}
  .ok{color:#059669;font-weight:700}.bad{color:#dc2626;font-weight:700}
  .toast{position:fixed;right:16px;bottom:16px;background:#111827;color:#fff;padding:8px 14px;border-radius:6px;opacity:0;transition:.2s}
  .toast.show{opacity:1}
</style>
</head>
<body>
<div class="head">
  <h1>🔔 预警处置 · 灵萃最小闭环</h1>
  <span class="sub">AI 只出草案 · 人点确认才回填 · 回填走智味 API</span>
  <span style="flex:1"></span>
  <a href="/todo.php" style="font-size:12px;color:#2563eb;text-decoration:none">← 回待办</a>
</div>
<div class="wrap">
  <div class="card">
    <h2>待确认（AI 已出草案）</h2>
    <table id="pending"><thead><tr><th>预警</th><th>AI 草案</th><th>否决理由</th><th>操作</th></tr></thead>
      <tbody><tr><td colspan="4" class="muted">加载中…</td></tr></tbody></table>
  </div>
  <div class="card">
    <h2>未处置预警（可让 AI 出草案）</h2>
    <table id="open"><thead><tr><th>#</th><th>级别</th><th>标题</th><th>时间</th><th>操作</th></tr></thead>
      <tbody><tr><td colspan="5" class="muted">加载中…</td></tr></tbody></table>
  </div>
</div>
<div class="toast" id="toast"></div>
<script>
const $ = s => document.querySelector(s);
function toast(m){const t=$('#toast');t.textContent=m;t.classList.add('show');setTimeout(()=>t.classList.remove('show'),2200);}
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}
async function api(url, body){
  const r = await fetch(url, body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{});
  return await r.json();
}
async function load(){
  const j = await api('/api/alert-loop/pending');
  if(!j.ok){ toast('加载失败：'+(j.error&&j.error.code||'')); return; }
  const pb = $('#pending tbody'); pb.innerHTML='';
  if(!j.items.length){ pb.innerHTML='<tr><td colspan="4" class="muted">暂无待确认（先让 AI 出草案）</td></tr>'; }
  j.items.forEach(it=>{
    const a = it.alert||{};
    pb.insertAdjacentHTML('beforeend', `<tr>
      <td>#${it.subject_id} ${esc(a.title||'')}<div class="muted">${esc(a.status||'')}</div></td>
      <td>${esc(it.chosen)}</td>
      <td class="muted">${esc(it.rejected_reason)}</td>
      <td><button onclick="confirmTrace(${it.id},this)">确认并回填</button></td></tr>`);
  });
  const ob = $('#open tbody'); ob.innerHTML='';
  if(!j.open_alerts.length){ ob.innerHTML='<tr><td colspan="5" class="muted">无未处置预警</td></tr>'; }
  j.open_alerts.forEach(a=>{
    ob.insertAdjacentHTML('beforeend', `<tr>
      <td>${a.id}</td><td class="lv-${esc(a.level)}">${esc(a.level)}</td>
      <td>${esc(a.title)}</td><td class="muted">${esc(a.created_at)}</td>
      <td><button class="ghost" onclick="decide(${a.id},this)">让 AI 出草案</button></td></tr>`);
  });
}
async function decide(id, btn){
  btn.disabled=true;
  const j = await api('/api/alert-loop/decide',{alert_id:id});
  if(j.ok){ toast(j.reused?'已有草案，直接确认即可':'草案已生成'); load(); } else { toast('失败：'+(j.error||'')); btn.disabled=false; }
}
async function confirmTrace(id, btn){
  btn.disabled=true; btn.textContent='回填中…';
  const j = await api('/api/alert-loop/confirm',{trace_id:id});
  if(j.ok){ toast('已回填智味（status='+j.status+'）'); load(); }
  else { toast('回填失败：'+(j.error||j.status||'')); btn.disabled=false; btn.textContent='确认并回填'; }
}
load();
</script>
</body>
</html>
