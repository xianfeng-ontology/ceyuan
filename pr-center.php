<?php
/** 📝 采购申请工作台（老路 2026-08-15：第一批①——SAP 采购申请落实 + 极致交互）
 * 需求发起（表单/语音）→ 标准审批链 → 已批准 → 一键转采购订单
 * 交互：物料点选建议 / AI 货源建议（历史 PO 统计）/ 语音"打开采购申请"直达 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$rows = [];
foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'pr_master\' ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $d = json_decode((string) $r['data_json'], true) ?: [];
    $rows[] = [
        'id' => (int) $r['id'],
        'purchaserequisition' => (string) ($d['purchaserequisition'] ?? $d['code'] ?? '(待编号)'),
        'name' => (string) ($d['name'] ?? ''),
        'type' => (string) ($d['purchaserequisitiontype'] ?? ''),
        'status' => (string) ($d['purchaserequisitionstatus'] ?? ($d['status'] ?? '草稿')),
        'requestor' => (string) ($d['requisitionername'] ?? ''),
        'date' => (string) ($d['creationdate'] ?? ''),
        'items' => count((array) ($d['_subs']['items'] ?? [])),
        'po' => (string) ($d['purchasingdocument'] ?? ''),
        'origin' => (string) ($d['purreqnorigin'] ?? ''),
    ];
}
$c1 = count(array_filter($rows, fn($r) => $r['status'] === '草稿'));
$c2 = count(array_filter($rows, fn($r) => $r['status'] === '审批中' || $r['status'] === '已批准'));
$c3 = count(array_filter($rows, fn($r) => $r['status'] === '已转采购订单'));
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>📝 采购申请工作台 · 策元本体</title>
<link rel="stylesheet" href="/assets/pr-center.css?v=20260818">
<script src="/assets/toast.js"></script><script src="/assets/export-csv.js"></script>
<link rel="stylesheet" href="/assets/css/controls.css"><!-- P1 草案态：.ai-draft 样式源（2026-08-18） -->
</head>
<body>
<div class="top">
  <h1>📝 采购申请工作台</h1>
  <span class="sub">需求发起 → 标准审批链 → 已批准 → 一键转采购订单（SAP 采购申请落实）</span>
  <a class="btn btn-p" href="/form.php?f=f-pr-master">＋ 新建采购申请</a>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" style="color:#BA7517"><?= $c1 ?></div><div class="t">草稿</div></div>
    <div class="card"><div class="n" style="color:var(--brand2)"><?= $c2 ?></div><div class="t">审批中/已批准</div></div>
    <div class="card"><div class="n" style="color:var(--brand)"><?= $c3 ?></div><div class="t">已转采购订单</div></div>
    <div class="card"><div class="n"><?= count($rows) ?></div><div class="t">申请总数</div></div>
  </div>
  <div class="panel" style="background:#E6F1FB">
    <div class="sec-t">🎙️ 快速建单（极致交互：语音/点选/建议）</div>
    <div class="quick">
      <input id="qMat" placeholder="物料编码（输入即点选建议）" style="width:220px" oninput="matSuggest()" autocomplete="off">
      <div id="matList"></div>
      <input id="qQty" type="number" placeholder="需求数量 *" style="width:110px">
      <select id="qUnit"><option>kg</option><option>g</option><option>t</option><option>L</option><option>个</option><option>箱</option><option>包</option><option>袋</option><option>瓶</option><option>桶</option></select>
      <input id="qDate" type="date" style="width:140px">
      <input id="qSup" placeholder="供应商（AI 建议 ↓）" style="width:180px" oninput="supSuggest()">
      <select id="qType"><option>标准采购</option><option>生产需求</option><option>委外加工</option><option>紧急采购</option></select>
      <button class="btn btn-b" onclick="quickCreate()">📤 确认提交</button>
    </div>
    <div style="margin-top:8px;font-size:11.5px;color:var(--sub)">💬 语音：说「打开采购申请」直达工作台；在表单页可说「我要填写需求数量」语音录入。AI 货源建议按历史采购频次自动推荐。</div>
    <span id="qkMsg" style="display:block;margin-top:6px"></span>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#tb tbody','采购申请_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索 申请号 / 名称 / 申请人" oninput="render()">
      <select id="fSt" onchange="render()"><option value="">状态·全部</option><option>草稿</option><option>审批中</option><option>已批准</option><option>已转采购订单</option><option>已关闭</option><option>已拒绝</option></select>
      <span style="font-size:11.5px;color:var(--sub)">共 <b id="cnt">0</b> 条</span>
    </div>
    <table>
      <thead><tr><th>申请号</th><th>名称</th><th>类型</th><th>来源</th><th>明细</th><th>申请人</th><th>日期</th><th>状态</th><th>转换</th><th>操作</th></tr></thead>
      <tbody id="tb"></tbody>
    </table>
    <div class="empty" id="empty" style="display:none">暂无采购申请，点「＋ 新建采购申请」开始登记；语音「打开采购申请」也可直达</div>
  </div>
  <div style="margin-top:12px;font-size:11.5px;color:var(--sub)">💡 链路：采购申请（需求）→ 标准审批链（经办→复核→审核→核定）→ 已批准 → <b>一键转采购订单</b> → 采购收货（101）→ 台账+ → SAP 过账。AI 货源建议 = 按物料统计历史采购订单供应商频次。</div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var ROWS = <?= json_encode($rows, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){var c=s==='已批准'?'ok':(s==='已转采购订单'?'pur':(s==='草稿'?'warn':(s==='已拒绝'?'stop':'blue')));return '<span class="tag '+c+'">'+esc(s)+'</span>';}
function render(){
  var kw=(document.getElementById('kw').value||'').trim(), fSt=document.getElementById('fSt').value;
  var rows=ROWS.filter(function(r){return (!kw||r.purchaserequisition.indexOf(kw)>=0||r.name.indexOf(kw)>=0||r.requestor.indexOf(kw)>=0)&&(!fSt||r.status===fSt);});
  document.getElementById('cnt').textContent=rows.length;
  document.getElementById('empty').style.display=rows.length?'none':'block';
  document.getElementById('tb').innerHTML=rows.map(function(r){
    var act='<a class="op" href="/form.php?f=f-pr-master&id='+r.id+'">查看</a>';
    if(r.status==='已批准'){ act+='<a class="op" style="color:var(--amber);font-weight:600" href="javascript:void(0)" onclick="convert('+r.id+')">⇄ 一键转PO</a>'; }
    return '<tr><td><b>'+esc(r.purchaserequisition)+'</b></td><td>'+esc(r.name||'—')+'</td><td>'+esc(r.type||'—')+'</td><td style="font-size:11.5px">'+esc(r.origin||'—')+'</td><td>'+r.items+' 行</td><td>'+esc(r.requestor||'—')+'</td><td>'+esc((r.date||'').slice(0,10))+'</td><td>'+tag(r.status)+'</td><td style="font-size:11.5px">'+esc(r.po||'—')+'</td><td>'+act+'</td></tr>';
  }).join('');
}
function convert(id){
  var r=ROWS.find(function(x){return x.id===id;});
  if(!r) return;
  if(!confirm('将采购申请 '+r.purchaserequisition+' 转为采购订单？明细行将带入 PO')) return;
  fetch('/api/pr/convert-to-po',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({purchaserequisition:r.purchaserequisition})}).then(function(res){return res.json();}).then(function(x){
    if(x.ok){toast('✅ '+x.msg);location.reload();}
    else toast('❌ '+(x.msg||'转换失败'));
  }).catch(function(){toast('❌ 请求失败');});
}
/* 物料点选建议（C6 归一：走统一 reference API，替代页内私有 /api/pr/materials） */
var MATS=[];
function matSuggest(){
  var kw=document.getElementById('qMat').value.trim(), box=document.getElementById('matList');
  if(!kw){box.style.display='none';return;}
  fetch('/api/ref/options?type=material&kw='+encodeURIComponent(kw)).then(function(res){return res.json();}).then(function(r){
    MATS=r.items||[];
    if(!MATS.length){box.style.display='none';return;}
    box.innerHTML=MATS.map(function(m,i){return '<div onclick="pickMat('+i+')">'+esc(m.code)+' · '+esc(m.title)+'</div>';}).join('');
    box.style.display='block';
  });
}
function pickMat(i){
  document.getElementById('qMat').value=MATS[i].code;
  document.getElementById('matList').style.display='none';
  markDraft('qMat'); /* P1 草案态：AI/点选辅助来源字段高亮 */
  supSuggest();
}
/* P1 草案态：辅助来源字段高亮（对齐 matdoc .ai-draft）——手改即清（人工接管） */
function markDraft(id){ var el=document.getElementById(id); if(el) el.classList.add('ai-draft'); }
function clearDraft(id){ var el=document.getElementById(id); if(el) el.classList.remove('ai-draft'); }
['qMat','qSup'].forEach(function(id){
  var el=document.getElementById(id); if(el){
    el.addEventListener('input', function(){ clearDraft(id); }); /* 用户手改=人工接管，清高亮 */
  }
});
/* AI 货源建议 */
function supSuggest(){
  var mat=document.getElementById('qMat').value.trim();
  if(!mat) return;
  fetch('/api/pr/supplier-advice?material='+encodeURIComponent(mat)).then(function(res){return res.json();}).then(function(r){
    var s=document.getElementById('qSup'), m=document.getElementById('qkMsg');
    if(r.ok&&r.advice.length){ s.value=r.advice[0].supplier; markDraft('qSup'); m.textContent='💡 AI 货源建议：'+r.advice.map(function(a){return a.supplier+'('+a.count+'次)';}).join(' · '); m.style.color='var(--brand)'; }
    else{ m.textContent=''; }
  }).catch(function(){});
}
function quickCreate(){
  var mat=document.getElementById('qMat').value.trim(), qty=document.getElementById('qQty').value;
  if(!mat||!qty){toast('请填物料编码与需求数量');return;}
  var m=document.getElementById('qkMsg');m.textContent='⏳ 创建中...';m.style.color='var(--amber)';
  fetch('/api/pr/create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
    material:mat, quantity:qty, unit:document.getElementById('qUnit').value,
    supplier:document.getElementById('qSup').value.trim(), type:document.getElementById('qType').value,
    deliverydate:document.getElementById('qDate').value, origin:'手工'
  })}).then(function(res){return res.json();}).then(function(x){
    /* P1 草案态：成功=人工确认（清高亮落库）；失败=保留草案 */
    if(x.ok){ ['qMat','qSup'].forEach(clearDraft); m.textContent='✅ '+x.msg;m.style.color='var(--brand)';setTimeout(function(){location.reload();},1200); }
    else{m.textContent='❌ '+x.msg;m.style.color='var(--red-2)';}
  }).catch(function(){m.textContent='❌ 请求失败';m.style.color='var(--red-2)';});
}
render();
</script>
</body>
</html>
