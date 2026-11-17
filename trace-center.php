<?php
/** 🔍 批次追溯链门户（老路 2026-08-15：一键从物料/批次追根溯源）
 * 库存余额 + 凭证流水（因）→ 台账状态（果）+ 上游构成（配方/BOM）+ 下游去向（生产/销售）
 * 数据链路：物料凭证(mat_doc) → 关联单据(PO/MO/SO/INSP) → 配方(frm) → 生产组件(prod_order) */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$page = '批次追溯';
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>🔍 批次追溯链 · 策元本体</title>
<link rel="stylesheet" href="/assets/trace-center.css?v=20260818">
<script src="/assets/toast.js"></script><script src="/assets/export-csv.js"></script>
</head>
<body>
<div class="wrap">
  <div class="top">
    <h1>🔍 批次追溯链</h1>
    <span class="sub">一键追根：成品 → 内容物 → 原料，凭证/单据/配方全链联动</span>
  </div>
  <div class="bar">
    <input class="inp" id="mat" placeholder="物料编码 *（如 RAW-0001 / WIP-0001 / PRD-0001）" style="width:260px">
    <input class="inp" id="batch" placeholder="批次（可选，如 20260815）" style="width:160px">
    <button class="btn" onclick="trace()">🔍 追溯</button>
    <button class="btn g" onclick="document.getElementById('mat').value='';document.getElementById('batch').value='';document.getElementById('res').innerHTML=''">清空</button>
    <span id="msg" style="font-size:12px;color:var(--sub)"></span>
  </div>
  <div id="res"></div>
  <div class="hint">💡 链路：物料凭证（因·流水）→ 库存台账（果·余额）→ 关联单据（采购/生产/销售/检验）→ 配方 BOM（构成关系）→ 生产组件（去向）。</div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s,cls){return '<span class="tag '+(cls||'')+'">'+esc(s||'—')+'</span>';}
function dirTag(t){return String(t||'').indexOf('321')===0||['101','561','312','602','653','161','202','262','332'].some(function(k){return String(t).indexOf(k)===0;})?'<span class="tag ok">入+</span>':'<span class="tag stop">出−</span>';}
function trace(){
  var mat=document.getElementById('mat').value.trim(),batch=document.getElementById('batch').value.trim();
  if(!mat){toast('请输入物料编码');return;}
  var m=document.getElementById('msg');m.textContent='⏳ 追溯中...';
  fetch('/api/matdoc/trace?material='+encodeURIComponent(mat)+'&batch='+encodeURIComponent(batch)).then(function(r){return r.json();}).then(function(r){
    m.textContent='';
    if(!r.ok){document.getElementById('res').innerHTML='<div class="panel empty">❌ '+(r.msg||'查询失败')+'</div>';return;}
    render(r);
  }).catch(function(){m.textContent='❌ 请求失败';});
}
function render(r){
  var h='';
  /* ① 库存余额 */
  h+='<div class="panel"><div class="sec-t">📊 库存余额（物料 '+esc(r.material)+(r.batch?' / 批次 '+esc(r.batch):'')+'）</div>';
  if(r.stocks.length){
    h+='<div class="grid">'+r.stocks.map(function(s){
      var q=parseFloat(s.qty)||0;
      var c=q>0?'ok':'stop';
      return '<div class="card"><div class="n" style="color:'+(q>0?'var(--ok)':'var(--stop)')+'">'+q+' '+esc(s.unit)+'</div><div class="t">'+esc(s.storagelocation||'—')+(s.batch?' · 批次 '+esc(s.batch):'')+' · '+tag(s.quality_status,(s.quality_status==='合格'?'ok':(s.quality_status==='待检'?'warn':'stop')))+'</div></div>';
    }).join('')+'</div>';
  }else{h+='<div class="empty">台账无此物料'+(r.batch?'批次':'')+'记录</div>';}
  h+='</div>';
  /* ② 追溯链（上游 ← 本物料 ← 下游） */
  h+='<div class="panel"><div class="sec-t">🧬 追溯链（上游构成 ← 本物料 → 下游去向）</div><div class="chain">';
  var ups=r.upstream||[],downs=r.downstream||[];
  if(!ups.length&&!downs.length){h+='<span class="empty" style="padding:10px">无构成/去向关系（纯采购或手工异动物料）</span>';}
  else{
    ups.slice(0,4).forEach(function(u){
      h+='<div class="node up"><b>'+esc(u.material)+'</b><small>'+esc(u.name)+'<br>'+esc(u.kind)+' ×'+esc(u.qty)+'</small></div><span class="arrow">←</span>';
    });
    h+='<div class="node cur"><b>'+esc(r.material)+'</b><small>'+(r.batch?'批次 '+esc(r.batch):'当前物料')+'</small></div>';
    downs.slice(0,4).forEach(function(d){
      h+='<span class="arrow">→</span><div class="node down"><b>'+esc(d.material)+'</b><small>'+esc(d.name)+'<br>'+esc(d.kind)+' '+esc(d.no||'')+'</small></div>';
    });
  }
  h+='</div></div>';
  /* ③ 凭证流水 */
  h+='<div class="panel"><div class="sec-t">🧾 物料凭证流水（'+r.docs.length+' 笔）<button class="btn" style="padding:2px 10px;font-size:11px;margin-left:8px" onclick="exportTable(\'#trace-docs\',\'追溯凭证_'+esc(r.material)+'.csv\')">📥 导出</button></div>';
  if(r.docs.length){
    h+='<table id="trace-docs"><thead><tr><th>日期</th><th>凭证号</th><th>移动</th><th>方向</th><th>数量</th><th>批次</th><th>说明</th><th>参考单据</th><th>状态</th></tr></thead><tbody>'+r.docs.map(function(d){
      return '<tr><td>'+esc(d.date)+'</td><td><b>'+esc(d.materialdocument)+'</b></td><td>'+esc(d.goodsmovementtype)+'</td><td>'+dirTag(d.goodsmovementtype)+'</td><td class="qty">'+esc(d.qty)+' '+esc(d.unit)+'</td><td>'+esc(d.batch||'—')+'</td><td style="font-size:11.5px">'+esc(d.text||'—')+'</td><td>'+esc(d.reference||'—')+'</td><td>'+tag(d.status,d.status==='已冲销'?'stop':'ok')+'</td></tr>';
    }).join('')+'</tbody></table>';
  }else{h+='<div class="empty">无凭证流水（数据未通过物料凭证过账）</div>';}
  h+='</div>';
  /* ④ 关联单据 */
  h+='<div class="panel"><div class="sec-t">📄 关联单据（'+r.refs.length+'）</div>';
  if(r.refs.length){
    h+='<table><thead><tr><th>类型</th><th>单号</th><th>名称</th><th>关键信息</th><th>状态</th></tr></thead><tbody>'+r.refs.map(function(x){
      var extra=x.supplier?('供应商 '+esc(x.supplier)):(x.soldtoparty?('售达方 '+esc(x.soldtoparty)):(x.decision?('判定 '+esc(x.decision)):(x.material?('物料 '+esc(x.material)):'—')));
      return '<tr><td>'+tag(x.type,'blue')+'</td><td><b>'+esc(x.no)+'</b></td><td>'+esc(x.name||'—')+'</td><td>'+extra+'</td><td>'+tag(x.status)+'</td></tr>';
    }).join('')+'</tbody></table>';
  }else{h+='<div class="empty">无关联单据</div>';}
  h+='</div>';
  document.getElementById('res').innerHTML=h;
}
</script>
</body>
</html>
