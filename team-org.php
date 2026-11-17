<?php
/* 🏢 组织与团队（D 场景：复合调味品代工） */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>🏢 组织与团队</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
.top{display:flex;align-items:center;gap:10px;margin-bottom:14px}.top h1{font-size:19px;margin:0}
.sub{font-size:12px;color:#8a8880}.wrap{max-width:1100px;margin:0 auto}
.card{background:#fff;border:1px solid #e8e6df;border-radius:12px;padding:14px 16px;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:8px}
.tile{background:#f7f6f2;border-radius:10px;padding:10px;text-align:center}.tile b{font-size:17px;display:block}.tile span{font-size:11px;color:#8a8880}
table{width:100%;border-collapse:collapse;font-size:12px}td,th{border-bottom:1px solid #eee;padding:6px;text-align:left}
.dept{font-weight:600;background:#f7f6f2}
</style></head><body><div class="wrap">
<div class="top"><h1>🏢 组织与团队</h1><span class="sub">复合调味品代工 · 场景杜撰-20261027（不是真实员工）</span></div>
<div class="card"><b>规模</b><div id="tiles" class="grid"></div></div>
<div class="card"><b>部门与人员</b><div id="tree" style="margin-top:8px"></div></div>
<div class="card"><b>登录账号（场景）</b><div class="sub" style="margin-top:6px">密码统一 demo123：王秀兰(wangxl 成本主管) / 张伟(zhangw 成本会计) / 刘建国(liujg 采购经理) / 陈国良(chengl 总经理) / 周敏(zhoum 副总) / 李国强(ligq 品控经理)</div></div>
</div>
<script>
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
fetch('/api/orgview/stats').then(r=>r.json()).then(function(j){
  document.getElementById('tiles').innerHTML='<div class="tile"><b>'+j.depts+'</b><span>部门</span></div><div class="tile"><b>'+j.employees+'</b><span>员工</span></div><div class="tile"><b>'+j.accounts+'</b><span>登录账号</span></div><div class="tile"><b>'+j.named_owners+'</b><span>Agent 实名 owner</span></div>';
});
fetch('/api/orgview/tree').then(r=>r.json()).then(function(j){
  var os=(j.orgs||[]).filter(o=>o.people&&o.people.length);
  document.getElementById('tree').innerHTML=os.map(function(o){
    return '<table><tr class="dept"><td colspan="4">'+esc(o.name)+'（'+esc(o.code)+'）</td></tr><tr><th>工号</th><th>姓名</th><th>岗位</th><th>层级</th></tr>'
      +o.people.map(function(p){return '<tr><td>'+esc(p.emp_no)+'</td><td>'+esc(p.name)+'</td><td>'+esc(p.title)+'</td><td>'+esc(p.level)+'</td></tr>';}).join('')+'</table><div style="height:8px"></div>';
  }).join('');
});
</script></body></html>
