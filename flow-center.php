<?php
/* ══════════════════════════════════════════════════════════════════════════
 * N2 2026-10-13 · 流程中心定位重构（老路令「按推荐继续」）
 * --------------------------------------------------------------------------
 * 定位：流程中心 = 流程的「设计院 + 台账」，不是「收发室」
 *   ① 设计院：流程库台账（状态/版本/挂接表单数/节点链概览）+ 编排入口 + 模板/克隆
 *   ② 管理：启用/停用、版本标识、类型路由预览（N3）
 *   ③ 申请发起与审批执行 = 平移保留为子页签（不删能力·老路口径）
 * 页面结构（5 页签）：
 *   🏛 流程台账（设计院主台账）｜🚀 发起与执行（原流程库能力平移）｜🧩 模板与克隆｜📊 监控统计｜🧭 分工原则
 * 数据面：flow_defs.form_codes（N1）/status/version/flow_kind + 既有 nodes/edges
 * ══════════════════════════════════════════════════════════════════════════ */
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/Perm.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('流程中心');
$pdo = Database::pdo();
$isDesigner = false;
try { $isDesigner = DesignAccess::can($me); } catch (Throwable $e) { $isDesigner = (($me['role'] ?? '') === 'admin'); }

/* ── 台账数据（设计院主视图） ── */
$flows = [];
foreach ($pdo->query('SELECT * FROM flow_defs ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC) as $f) {
    $ns = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY step, id');
    $ns->execute([$f['id']]);
    $nodes = $ns->fetchAll(PDO::FETCH_ASSOC);
    $formCodes = json_decode((string) ($f['form_codes'] ?? '[]'), true) ?: [];
    $formNames = [];
    if ($formCodes) {
        $in = implode(',', array_fill(0, count($formCodes), '?'));
        $fs = $pdo->prepare("SELECT code, name FROM form_defs WHERE code IN ($in)");
        $fs->execute(array_values($formCodes));
        foreach ($fs->fetchAll(PDO::FETCH_ASSOC) as $fr) { $formNames[] = ['code' => (string) $fr['code'], 'name' => (string) $fr['name']]; }
    }
    /* 发起入口表单：有挂接表单 → 主单（首个）；无 → 表单中心 */
    $entryForm = $formNames ? $formNames[0] : null;
    /* 实例统计（台账观测列） */
    $st = $pdo->prepare("SELECT COUNT(*) total, SUM(status='pending') pending, SUM(status='approved') approved, SUM(status='draft') draft, SUM(status='rejected') rejected FROM flow_instances WHERE flow_id=?");
    $st->execute([$f['id']]);
    $stat = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $flows[] = [
        'id' => (int) $f['id'], 'name' => (string) $f['name'], 'biz_type' => (string) $f['biz_type'],
        'description' => (string) ($f['description'] ?? ''), 'enabled' => (int) $f['enabled'],
        'created_by' => (string) $f['created_by'], 'created_at' => (string) $f['created_at'],
        'status' => (string) ($f['status'] ?? 'published'), 'version' => (int) ($f['version'] ?? 1),
        'kind' => (string) ($f['flow_kind'] ?? 'basic'),
        'form_codes' => $formCodes, 'forms' => $formNames, 'entry_form' => $entryForm,
        'nodes' => array_map(function ($n) { return ['name' => (string) ($n['node_name'] ?? ''), 'role' => (string) ($n['role_key'] ?? ''), 'type' => (string) ($n['node_type'] ?? 'approve'), 'form_code' => (string) ($n['form_code'] ?? '')]; }, $nodes),
        'stat' => ['total' => (int) ($stat['total'] ?? 0), 'pending' => (int) ($stat['pending'] ?? 0), 'approved' => (int) ($stat['approved'] ?? 0), 'draft' => (int) ($stat['draft'] ?? 0), 'rejected' => (int) ($stat['rejected'] ?? 0)],
        'design_url' => '/flow-designer.php?fid=' . (int) $f['id'],
        'run_url' => $entryForm ? ('/form.php?f=' . urlencode($entryForm['code'])) : '/sysconfig?app=form',
    ];
}
/* ── 模板：可克隆的流程（published·有节点） ── */
$templates = array_values(array_filter($flows, fn($f) => $f['status'] === 'published' && $f['nodes']));
/* ── 全局统计（监控页签） ── */
$gStat = ['instances' => 0, 'pending' => 0, 'approved' => 0, 'draft' => 0, 'rejected' => 0];
try {
    $g = $pdo->query("SELECT COUNT(*) t, SUM(status='pending') p, SUM(status='approved') a, SUM(status='draft') d, SUM(status='rejected') r FROM flow_instances")->fetch(PDO::FETCH_ASSOC) ?: [];
    $gStat = ['instances' => (int) ($g['t'] ?? 0), 'pending' => (int) ($g['p'] ?? 0), 'approved' => (int) ($g['a'] ?? 0), 'draft' => (int) ($g['d'] ?? 0), 'rejected' => (int) ($g['r'] ?? 0)];
} catch (Throwable $e) { }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>流程中心 · 策元</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/app-frame.css?v=<?= @filemtime(__DIR__ . '/assets/app-frame.css') ?: '20260812' ?>">
<link rel="stylesheet" href="/assets/flow-center.css?v=<?= @filemtime(__DIR__ . '/assets/flow-center.css') ?: '20260916' ?>">
<script src="/assets/toast.js"></script></head>
<body>
<div class="fc-wrap">
  <div class="appf">
    <div class="appf-side">
      <div class="as-head">🏛 流程中心 <span style="flex:1"></span><a href="/todo.php" style="font-size:10.5px;color:var(--brand2);font-weight:400">⏳ 待办中心 →</a></div>
      <div class="as-bar"><input class="as-s" id="fc-kw" placeholder="🔍 检索流程（名称/表单/类型）…" oninput="fcFilter()"></div>
      <div class="as-list" id="fc-list"></div>
      <div style="padding:8px 10px;font-size:10.5px;color:var(--sub);border-top:1px solid var(--line)">
        <?= $isDesigner ? '✅ 您有流程设计权（可编排/克隆/发布）' : '👁 只读模式（设计需流程设计角色）' ?>
      </div>
    </div>
    <div class="appf-main" style="flex:1;min-width:0">
      <div class="appf-tabs">
        <a class="appf-tab on" data-i="0" onclick="fcTab(0)">🏛 流程台账<span class="at-code">FLC01</span></a>
        <a class="appf-tab" data-i="1" onclick="fcTab(1)">🚀 发起与执行<span class="at-code">FLC02</span></a>
        <a class="appf-tab" data-i="2" onclick="fcTab(2)">🧩 模板与克隆<span class="at-code">FLC03</span></a>
        <a class="appf-tab" data-i="3" onclick="fcTab(3)">📊 监控统计<span class="at-code">FLC04</span></a>
        <a class="appf-tab" data-i="4" onclick="fcTab(4)">🧭 分工原则<span class="at-code">FLC05</span></a>
      </div>

      <!-- ① 流程台账（设计院主视图） -->
      <div class="appf-pane on"><div id="fc-detail" class="empty">← 左侧选流程，查看台账（状态/版本/挂接表单/节点链/实例统计）</div></div>

      <!-- ② 发起与执行（原能力平移保留） -->
      <div class="appf-pane">
        <div class="rule-box">
          <b>🚀 发起与执行</b><br>
          · <b>发起</b>：在左侧选流程 → 「🚀 发起流程」打开其挂接表单（保存即进入流程）。<br>
          · <b>审批</b>：单据页审批区 ✅通过 / ❌驳回；流转轨迹 = 节点链高亮 + 批复时间线。<br>
          · <b>我的待办</b>：⏳ 待办中心（右上角进入）——脚下看：我要处理什么。<br>
          · 本页签为原「流程库」能力的平移保留（设计与管理主视图见「🏛 流程台账」）。
        </div>
        <div id="fc-run-list" style="margin-top:10px"></div>
      </div>

      <!-- ③ 模板与克隆 -->
      <div class="appf-pane">
        <div class="rule-box">
          <b>🧩 模板与克隆</b><br>
          · <b>模板</b> = 已发布且有节点的流程（下表）。<br>
          · <b>克隆</b> = 复制模板生成新流程（B.10.2 配置动作·不动代码）；克隆后到「流程编排器」改节点/审批人/表单挂接。<br>
          <?php if (!$isDesigner): ?><span style="color:var(--red-2)">· ⚠️ 克隆需流程设计角色权限。</span><?php endif; ?>
        </div>
        <div id="fc-tpl-list" style="margin-top:10px"></div>
      </div>

      <!-- ④ 监控统计 -->
      <div class="appf-pane">
        <div class="rule-box"><b>📊 流程实例监控</b><br>全平台流程实例状态分布（实时只读）。</div>
        <div id="fc-monitor" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:10px"></div>
        <div style="margin-top:14px"><a class="fc-btn fc-line" href="/flows-admin.php">🔧 进入流程管理台（节点/实例/移交/催办）→</a></div>
      </div>

      <!-- ⑤ 分工原则 -->
      <div class="appf-pane">
        <div class="rule-box">
          <b>🧭 流程中心定位（2026-10-13 重构）</b><br>
          1. <b>流程中心 = 流程的设计院 + 台账</b>：设计（编排器/模板/克隆）、管理（状态/版本/挂接）、观测（监控）三域。<br>
          2. <b>申请发起与审批执行</b> = 各业务表单的「流转过程」面板 + 待办中心（本中心提供入口）。<br>
          3. <b>一个流程可挂多个表单</b>（N1）：台账里「🧩 挂接表单」配置；节点级分工在编排器节点属性「📄 节点表单」。<br>
          4. <b>类型路由</b>（N3）：按表单类型/域/选项自动选流程。<br>
          5. <b>AI 流程草案</b>（N4）：AI 依历史流程生成草案 → 人确认后发布（AI 只出草案铁律）。
        </div>
      </div>
    </div>
  </div>
</div>
<script>
var FLOWS = <?= json_encode($flows, JSON_UNESCAPED_UNICODE) ?>;
var TPL = <?= json_encode($templates, JSON_UNESCAPED_UNICODE) ?>;
var GSTAT = <?= json_encode($gStat, JSON_UNESCAPED_UNICODE) ?>;
var IS_DESIGNER = <?= json_encode($isDesigner) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function fcTab(i){
  document.querySelectorAll('.appf-tab').forEach(function(t,j){t.classList.toggle('on',j===i);});
  document.querySelectorAll('.appf-pane').forEach(function(p,j){p.classList.toggle('on',j===i);});
}
function fStatChip(s){
  return '<span style="font-size:10px;color:var(--sub)">实例 '+s.total+'（待 '+s.pending+' · 草 '+s.draft+' · 过 '+s.approved+' · 驳 '+s.rejected+'）</span>';
}
function fFormsChip(f){
  if(!f.forms || !f.forms.length){ return '<span style="font-size:10px;color:var(--sub)">未挂接表单</span>'; }
  return f.forms.map(function(x){return '<span style="font-size:10px;background:#F2FAF5;border:1px solid #BFDCCD;border-radius:10px;padding:1px 8px">🧩 '+esc(x.name)+'</span>';}).join(' ');
}
/* ── 左侧清单（台账视角：状态徽标+版本+表单数） ── */
function fcRenderSide(){
  var box=document.getElementById('fc-list'); if(!box) return;
  if(!FLOWS.length){ box.innerHTML='<div class="empty">暂无流程定义</div>'; return; }
  box.innerHTML=FLOWS.map(function(f){
    var stColor = f.status==='published' ? 'var(--brand)' : (f.status==='draft' ? '#8A6116' : 'var(--gray-3)');
    var stTxt = f.status==='published' ? '已发布' : (f.status==='draft' ? '草稿' : '已归档');
    return '<div class="fc-list-item'+(window.__fcCur===f.id?' on':'')+'" data-kw="'+esc((f.name+' '+f.biz_type+' '+f.kind+' '+f.form_codes.join(' ')).toLowerCase())+'" onclick="fcPick('+f.id+')">'
      + '<div class="fc-li-t">🔄 '+esc(f.name)+' <span style="font-size:10px;color:'+stColor+'">'+stTxt+' v'+f.version+'</span>'
      + ' <span style="font-size:10px;color:'+(f.enabled?'var(--brand)':'var(--red-2)')+'">'+(f.enabled?'启用':'停用')+'</span></div>'
      + '<div class="fc-li-s">🧩 '+f.form_codes.length+' 表单 · '+f.nodes.length+' 节点 · '+esc(f.created_by)+'</div></div>';
  }).join('');
}
/* ── 台账详情（设计院主视图） ── */
function fcPick(id){
  window.__fcCur=id;
  document.querySelectorAll('#fc-list .fc-list-item').forEach(function(x){x.classList.toggle('on',(x.getAttribute('onclick')||'').indexOf(String(id))>=0);});
  var f=null; FLOWS.forEach(function(x){if(x.id===id)f=x;});
  var box=document.getElementById('fc-detail'); if(!box||!f) return;
  var h='<div style="padding:14px">'
    + '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px"><b style="font-size:15px">🔄 '+esc(f.name)+'</b>'
    + '<span style="font-size:10px;padding:2px 10px;border-radius:12px;background:'+(f.status==='published'?'#E1F5EE;color:var(--brand)':'#FAEEDA;color:#8A6116')+'">'+(f.status==='published'?'已发布':'草稿')+' v'+f.version+'</span>'
    + '<span style="font-size:10px;padding:2px 10px;border-radius:12px;background:'+(f.enabled?'#E1F5EE;color:var(--brand)':'#FCEBEB;color:var(--red-2)')+'">'+(f.enabled?'启用':'停用')+'</span>'
    + '<span style="font-size:10px;color:var(--sub)">'+esc(f.kind)+' · '+esc(f.biz_type||'—')+'</span></div>'
    + '<div class="fc-meta">发起人 '+esc(f.created_by)+' · '+esc(f.created_at.slice(0,10))+'</div>'
    + '<div style="font-size:12px;color:var(--sub);margin:6px 0">'+esc(f.description||'（未填写描述）')+'</div>'
    + '<div style="margin:6px 0"><b style="font-size:12px">🧩 挂接表单（'+f.form_codes.length+'）</b> '+fFormsChip(f)+'</div>'
    + '<div class="fc-chain">'+f.nodes.map(function(n,i){return '<span class="fc-node">'+(i+1)+' '+esc(n.name||n.role)+'（'+esc(n.role)+'）'+(n.form_code?' ·📄'+esc(n.form_code):'')+'</span>'+(i<f.nodes.length-1?'<span class="fc-arrow">→</span>':'');}).join('')+'</div>'
    + '<div style="margin:6px 0">'+fStatChip(f.stat)+'</div>'
    + '<div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap">'
    + (IS_DESIGNER ? '<a class="fc-btn fc-line" href="'+esc(f.design_url)+'">🛠 编排设计</a><button class="fc-btn fc-line" onclick="fcClone('+f.id+')">🧩 克隆</button>' : '')
    + '<a class="fc-btn fc-go" href="'+esc(f.run_url)+'">🚀 发起流程</a>'
    + '<button class="fc-btn fc-line" onclick="fcToggle('+f.id+', this)">'+(f.enabled?'⏸ 停用':'▶ 启用')+'</button>'
    + '</div></div>';
  box.innerHTML=h;
}
function fcFilter(){
  var kw=(document.getElementById('fc-kw').value||'').toLowerCase();
  document.querySelectorAll('#fc-list .fc-list-item').forEach(function(it){it.style.display=(!kw||(it.dataset.kw||'').indexOf(kw)>=0)?'':'none';});
}
/* ── 发起与执行（平移） ── */
function fcRenderRun(){
  var box=document.getElementById('fc-run-list'); if(!box) return;
  var runnable=FLOWS.filter(function(f){return f.enabled && f.entry_form;});
  if(!runnable.length){ box.innerHTML='<div class="empty">暂无可发起的流程（需要：启用 + 挂接表单）</div>'; return; }
  box.innerHTML='<div style="font-size:12px;color:var(--sub);margin-bottom:6px">可发起流程（'+runnable.length+'）</div>'
    + runnable.map(function(f){return '<div class="fc-list-item" style="cursor:default"><div class="fc-li-t">'+esc(f.name)+'</div><div class="fc-li-s">'+fFormsChip(f)+'</div><div style="margin-top:4px"><a class="fc-btn fc-go" style="font-size:11px;padding:3px 10px" href="'+esc(f.run_url)+'">🚀 打开发起</a></div></div>';}).join('');
}
/* ── 模板与克隆 ── */
function fcRenderTpl(){
  var box=document.getElementById('fc-tpl-list'); if(!box) return;
  if(!TPL.length){ box.innerHTML='<div class="empty">暂无模板（已发布且有节点的流程）</div>'; return; }
  box.innerHTML='<div style="font-size:12px;color:var(--sub);margin-bottom:6px">模板（'+TPL.length+'）</div>'
    + TPL.map(function(f){return '<div class="fc-list-item" style="cursor:default"><div class="fc-li-t">'+esc(f.name)+' <span style="font-size:10px;color:var(--sub)">v'+f.version+' · '+f.nodes.length+' 节点 · 🧩 '+f.form_codes.length+' 表单</span></div>'
      + '<div style="margin-top:4px">'+(IS_DESIGNER?'<button class="fc-btn fc-line" style="font-size:11px;padding:3px 10px" onclick="fcClone('+f.id+')">🧩 克隆生成新流程</button> <a class="fc-btn fc-line" style="font-size:11px;padding:3px 10px" href="'+esc(f.design_url)+'">🛠 编排</a>':'<span style="font-size:11px;color:var(--sub)">需流程设计角色</span>')+'</div></div>';}).join('');
}
function fcClone(id){
  if(!IS_DESIGNER){ toast('需流程设计角色', 1); return; }
  var f=null; FLOWS.forEach(function(x){if(x.id===id)f=x;});
  var name = window.prompt('新流程名称（克隆自「'+(f?f.name:'')+'”）：', (f?f.name:'')+' 副本');
  if(!name){ return; }
  fetch('/api/flows/clone', {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id,name:name})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ toast('✅ 已克隆为新流程 #'+j.flow_id+'（草稿态·请到编排器完善后发布）'); setTimeout(function(){location.reload();}, 800); }
      else { toast('克隆失败：'+(j.error||'未知'), 1); }
    }).catch(function(e){ toast('网络异常：'+e.message, 1); });
}
function fcToggle(id, btn){
  if(!IS_DESIGNER){ toast('需流程设计角色', 1); return; }
  fetch('/api/flows/toggle', {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ toast(j.enabled?'▶ 已启用':'⏸ 已停用'); setTimeout(function(){location.reload();}, 600); }
      else { toast('操作失败：'+(j.error||'未知'), 1); }
    }).catch(function(e){ toast('网络异常：'+e.message, 1); });
}
/* ── 监控 ── */
function fcRenderMonitor(){
  var box=document.getElementById('fc-monitor'); if(!box) return;
  var items=[['实例总数',GSTAT.instances,'#333'],['待处理',GSTAT.pending,'#8A6116'],['草稿',GSTAT.draft,'#666'],['已通过',GSTAT.approved,'var(--brand)'],['已驳回',GSTAT.rejected,'var(--red-2)']];
  box.innerHTML=items.map(function(x){return '<div style="border:1px solid var(--line);border-radius:8px;padding:10px 16px;min-width:110px"><div style="font-size:10.5px;color:var(--sub)">'+x[0]+'</div><div style="font-size:22px;font-weight:600;color:'+x[2]+'">'+x[1]+'</div></div>';}).join('');
}
(function(){ fcRenderSide(); fcRenderRun(); fcRenderTpl(); fcRenderMonitor(); if(FLOWS.length) fcPick(FLOWS[0].id); })();
</script>
</body>
</html>
