<?php
/* 🧬 跨引擎本体提议审核中心（2026-08-31 老路：智味提议 → 策元管理员审核 → 生效）
   智味是源头：业务发现分类缺失/错误 → 提交提议 → 本页审核 → 通过写入本体（自学习自增长） */
error_reporting(E_ALL & ~E_DEPRECATED);
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$pdo = Database::pdo();
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$isAdmin = in_array('admin', (array) ($user['roles'] ?? [$user['role'] ?? '']), true);
$meName = (string) ($user['name'] ?? $user['display'] ?? $user['username']);
$ONT_CN = ['mat' => '物料分类本体', 'prc' => '配方工艺分类本体', 'qlt' => '质量检验本体', 'flv' => '风味知识本体', 'rdp' => '研发项目管理本体', 'equ' => '设备分类本体', 'org' => '组织资源本体', 'geo' => '产地区域分类本体'];
$ACT_CN = ['add_node' => '新增分类', 'rename_node' => '改名分类'];
$ST_CN = ['pending' => '待审核', 'approved' => '已通过', 'rejected' => '已驳回'];
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>🧬 本体提议审核 · 策元</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<style>
body{margin:0;font-family:'Microsoft YaHei',sans-serif;background:#f4f5f7;color:#333}
.top{display:flex;align-items:center;gap:10px;padding:14px 22px;background:#fff;border-bottom:1px solid #e5e7eb;position:sticky;top:0;z-index:10}
.top h1{font-size:16px;margin:0;color:#0f6e56}
.top .sub{font-size:11.5px;color:#9ca3af}
.top .adm{margin-left:auto;font-size:11.5px;color:#666}
.wrap{max-width:1180px;margin:18px auto;padding:0 14px}
.tabs{display:flex;gap:6px;margin-bottom:12px}
.tab{padding:5px 14px;border-radius:18px;font-size:12px;background:#fff;border:1px solid #e5e7eb;cursor:pointer;color:#555;text-decoration:none}
.tab.on{background:#0f6e56;color:#fff;border-color:#0f6e56}
table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;font-size:12px;box-shadow:0 1px 3px rgba(0,0,0,.06)}
th{background:#f0faf5;color:#0f6e4a;padding:8px 10px;text-align:left;font-size:11.5px}
td{border-bottom:1px solid #f1f3f5;padding:8px 10px;vertical-align:top}
.badge{display:inline-block;padding:1px 8px;border-radius:10px;font-size:10.5px}
.badge.pending{background:#fef3c7;color:#b45309}.badge.approved{background:#d1fae5;color:#0f6e4a}.badge.rejected{background:#fee2e2;color:#dc2626}
.btn{padding:4px 12px;border:none;border-radius:7px;font-size:11.5px;cursor:pointer}
.btn-ok{background:#0f6e56;color:#fff}.btn-no{background:#dc2626;color:#fff;margin-left:6px}
input.op{width:130px;padding:3px 7px;border:1px solid #d0d5dd;border-radius:6px;font-size:11.5px}
.opinion{width:150px;padding:3px 7px;border:1px solid #d0d5dd;border-radius:6px;font-size:11px}
.empty{color:#bbb;text-align:center;padding:30px;font-size:12.5px}
.hint{font-size:11px;color:#9ca3af;margin:10px 2px}
</style>
</head>
<body>
<div class="top">
  <h1>🧬 跨引擎本体提议审核中心</h1>
  <span class="sub">智味（源头）发现分类缺失/错误 → 提议 → 管理员审核 → 写入本体生效 · 自学习自增长</span>
  <span class="adm">👤 <?= htmlspecialchars($meName, ENT_QUOTES, 'UTF-8') ?> · <?= $isAdmin ? '管理员' : '只读' ?></span>
</div>
<div class="wrap">
  <div class="tabs">
    <a class="tab on" href="/proposal-review.php">📥 全部提议</a>
  </div>
  <div id="box"><div class="empty">⏳ 加载中…</div></div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
var IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
var ONT = <?= json_encode($ONT_CN, JSON_UNESCAPED_UNICODE) ?>;
var ACT = <?= json_encode($ACT_CN, JSON_UNESCAPED_UNICODE) ?>;
var ST = <?= json_encode($ST_CN, JSON_UNESCAPED_UNICODE) ?>;
function load(){
  fetch('/api/onto/proposal').then(r=>r.json()).then(function(j){
    var box=document.getElementById('box');
    if(!j||!j.ok){box.innerHTML='<div class="empty">加载失败</div>';return;}
    var rows=j.list||[];
    var st=j.stats||[];
    var statHtml='<div class="hint">统计：'+(st.map(function(s){return (ST[s.status]||s.status)+' '+s.c;}).join(' · ')||'暂无')+'</div>';
    if(!rows.length){box.innerHTML=statHtml+'<div class="empty">暂无本体提议</div>';return;}
    var h=statHtml+'<table><thead><tr><th>#</th><th>本体</th><th>动作</th><th>父级</th><th>建议编码</th><th>名称/说明</th><th>原因</th><th>来源</th><th>状态</th><th>审核</th></tr></thead><tbody>';
    rows.forEach(function(p){
      var sts='<span class="badge '+p.status+'">'+(ST[p.status]||p.status)+'</span>';
      var review='';
      if(p.status==='pending'&&IS_ADMIN){
        review='<input class="op" id="code_'+p.id+'" value="'+esc(p.node_code)+'" placeholder="编码" style="margin-bottom:4px;display:block">'
          +'<input class="opinion" id="op_'+p.id+'" placeholder="审核意见（驳回必填）">'
          +'<div style="margin-top:5px"><button class="btn btn-ok" onclick="review('+p.id+',\'approve\')">✅ 通过并生效</button>'
          +'<button class="btn btn-no" onclick="review('+p.id+',\'reject\')">✖ 驳回</button></div>';
      }else{
        review='<span style="font-size:11px;color:#999">'+(p.review_opinion?('意见：'+esc(p.review_opinion)):'')+'<br>'+esc(p.reviewed_by||'')+' '+esc(p.reviewed_at||'')+'</span>';
      }
      h+='<tr><td>'+p.id+'</td><td>'+(ONT[p.ont_type]||p.ont_type)+'</td><td>'+(ACT[p.action]||p.action)+'</td>'
        +'<td style="font-size:11px">'+esc(p.parent_code)+'</td><td style="font-size:11px">'+esc(p.node_code)+'</td>'
        +'<td><b>'+esc(p.node_name)+'</b>'+(p.description?'<div style="font-size:10.5px;color:#888;margin-top:2px">'+esc(p.description)+'</div>':'')+'</td>'
        +'<td style="font-size:11px;color:#8a5a00">'+esc(p.reason)+'</td>'
        +'<td style="font-size:11px">'+esc(p.source_engine)+'<br><span style="color:#999">'+esc(p.proposer_name)+' '+esc(p.created_at||'').slice(0,16)+'</span></td>'
        +'<td>'+sts+'</td><td>'+review+'</td></tr>';
    });
    box.innerHTML=h+'</tbody></table>';
  });
}
function review(id,result){
  var opinion=document.getElementById('op_'+id).value.trim();
  var node_code=document.getElementById('code_'+id).value.trim();
  if(result==='reject'&&!opinion){alert('驳回必须填写审核意见');return;}
  if(result==='approve'&&!node_code){alert('请填写分类编码（如 CAT_01_02_04 / PRC_02_07）');return;}
  fetch('/api/onto/proposal/review',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,result:result,opinion:opinion,node_code:node_code})})
    .then(r=>r.json()).then(function(j){
      if(j.ok){alert(j.msg);load();}else{alert(j.error||'操作失败');}
    });
}
load();
</script>
</body>
</html>
