<?php
/** 🧬 配方管理门户（老路 2026-08-14：配方保密最高级 · 单独 APP · 打开需二次密码验证 · 操作审计留痕）
 *  二次验证：输入登录密码（Argon2id 比对）→ session 解锁 30 分钟 → 审计 frm_access_log */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$uname = (string) ($user['username'] ?? '');

$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$pdo = Database::pdo();
$err = '';

/* 解锁动作（POST act=unlock：输入登录密码二次验证） */
if (($_POST['act'] ?? '') === 'unlock') {
    $pwd = (string) ($_POST['pwd'] ?? '');
    $st = $pdo->prepare("SELECT password FROM portal_users WHERE username=? AND status IN ('active',1)"); $st->execute([$uname]);
    $hash = $st->fetchColumn();
    if ($hash !== false && $pwd !== '' && password_verify($pwd, (string) $hash)) {
        $_SESSION['frm_unlocked'] = time();
        $pdo->prepare('INSERT INTO frm_access_log (username, action, detail, ip, created_at) VALUES (?,?,?,?,datetime("now","localtime"))')
            ->execute([$uname, 'unlock', '配方管理二次密码验证通过', $ip]);
    } else {
        $err = '密码不正确，无法解锁配方管理';
        $pdo->prepare('INSERT INTO frm_access_log (username, action, detail, ip, created_at) VALUES (?,?,?,?,datetime("now","localtime"))')
            ->execute([$uname, 'unlock_fail', '二次密码验证失败', $ip]);
    }
}
/* 锁定动作 */
if (($_GET['act'] ?? '') === 'lock') {
    unset($_SESSION['frm_unlocked']);
    $pdo->prepare('INSERT INTO frm_access_log (username, action, detail, ip, created_at) VALUES (?,?,?,?,datetime("now","localtime"))')
        ->execute([$uname, 'lock', '手动锁定配方管理', $ip]);
}
/* 复制另存（新版本草稿）：POST act=copy&id=xxx */
if (($_POST['act'] ?? '') === 'copy' && !empty($_POST['id'])) {
    $id = (int) $_POST['id'];
    $src = $pdo->prepare('SELECT * FROM generic_records WHERE id=? AND entity="frm_master"'); $src->execute([$id]);
    $row = $src->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $d = json_decode((string) $row['data_json'], true) ?: [];
        $d['version'] = ($d['version'] ?? 'V1.0');
        $ver = (float) substr($d['version'], 1);
        $d['version'] = 'V' . number_format($ver + 0.1, 1);
        $d['status'] = '草稿'; $d['approval_status'] = '初始化';
        $d['copy_source'] = (string) ($d['code'] ?? '');
        $d['name'] = (string) ($d['name'] ?? '') . '（复制）';
        $d['code'] = ''; /* 新号自动生成 */
        $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES ("frm_master",?,?,datetime("now","localtime"))')
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $uname]);
        $pdo->prepare('INSERT INTO frm_access_log (username, action, detail, ip, created_at) VALUES (?,?,?,?,datetime("now","localtime"))')
            ->execute([$uname, 'copy', '复制另存配方 ' . ($d['copy_source'] ?? '') . ' → 新版本 ' . $d['version'], $ip]);
        header('Location: /form.php?f=f-frm-master'); exit;
    }
}

$unlocked = !empty($_SESSION['frm_unlocked']) && (time() - (int) $_SESSION['frm_unlocked']) < 1800;

/* 配方列表与统计 */
$recs = []; $stat = ['total' => 0, 'published' => 0, 'draft' => 0, 'audit' => 0];
if ($unlocked) {
    $st = $pdo->prepare('SELECT id, data_json, created_by, created_at FROM generic_records WHERE entity="frm_master" ORDER BY id DESC LIMIT 200');
    $st->execute();
    require_once __DIR__ . '/core/mask-inc.php';
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $d = mask_row('frm_master', $d);   /* 🔐 涉密字段按权限遮蔽（2026-12-03） */
        $recs[] = ['id' => $r['id'], 'code' => (string) ($d['code'] ?? ''), 'name' => (string) ($d['name'] ?? ''), 'type' => (string) ($d['formula_type'] ?? ''),
            'version' => (string) ($d['version'] ?? ''), 'status' => (string) ($d['status'] ?? ''), 'rel_product' => (string) ($d['rel_product'] ?? ''),
            'by' => (string) $r['created_by'], 'at' => (string) $r['created_at']];
    }
    $stat['total'] = count($recs);
    foreach ($recs as $r) {
        if ($r['status'] === '已发布') $stat['published']++;
        if ($r['status'] === '草稿') $stat['draft']++;
        if (in_array($r['status'], ['待审'], true)) $stat['audit']++;
    }
}
function jef(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<script src="/assets/toast.js"></script>
<meta charset="utf-8">
<title>🧬 配方管理</title>
<link rel="stylesheet" href="/assets/frm-center.css?v=20260818">
<script src="/assets/export-csv.js"></script>
</head>
<body>
<?php if (!$unlocked): ?>
<div class="lock-box">
  <h2>🧬 配方管理 · 二次密码验证</h2>
  <div class="tip">配方属最高保密数据（加工配方涉密 · 出入审计留痕）。<br>请输入你的<b>登录密码</b>解锁，30 分钟内免重复验证，解锁与操作均有留痕。</div>
  <?php if ($err): ?><div class="err">⚠ <?= jef($err) ?></div><?php endif; ?>
  <form method="post">
    <input type="hidden" name="act" value="unlock">
    <input type="password" name="pwd" placeholder="登录密码" autofocus autocomplete="current-password">
    <div style="display:flex;gap:8px;margin-top:10px">
      <button class="btn btn-p" style="flex:1" type="submit">🔓 解锁配方管理</button>
      <button class="btn btn-g" type="button" onclick="location.href='/'">返回</button>
    </div>
  </form>
</div>
<?php else: ?>
<div class="top">
  <h1>🧬 配方管理</h1>
  <span class="sub">配方 = 生产/采购/库存/研发/销售协调运作的基础 · 已解锁（30 分钟）</span>
  <span style="flex:1"></span>
  <a class="btn btn-p" href="/form.php?f=f-frm-master">＋ 新建配方</a>
  <a class="btn btn-g" href="/frm-center.php?act=lock">🔒 锁定</a>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n"><?= $stat['total'] ?></div><div class="t">配方总数</div></div>
    <div class="card"><div class="n"><?= $stat['published'] ?></div><div class="t">已发布</div></div>
    <div class="card"><div class="n"><?= $stat['draft'] ?></div><div class="t">草稿</div></div>
    <div class="card"><div class="n"><?= $stat['audit'] ?></div><div class="t">待审</div></div>
  </div>
  <div class="panel">
    <div class="bar">
      <button class="btn" style="padding:4px 12px;font-size:12px" onclick="exportTable('#rows tbody','配方_'+new Date().toISOString().slice(0,10)+'.csv')">📥 导出</button> <input id="kw" placeholder="搜索配方号 / 名称 / 产品…" onkeydown="if(event.key==='Enter')filter()">
      <select id="f-status" onchange="filter()" style="padding:6px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px"><option value="">状态·全部</option><option>草稿</option><option>待审</option><option>已发布</option></select>
      <button class="btn btn-g" onclick="filter()">🔍 搜索</button>
      <button class="btn btn-g" onclick="document.getElementById('kw').value='';filter()">清空</button>
      <span style="flex:1"></span>
      <button class="btn btn-g" onclick="location.reload()">🔄 刷新</button>
    </div>
    <table>
      <thead><tr><th>配方号</th><th>配方名称</th><th>类型</th><th>关联产品</th><th>版本</th><th>状态</th><th>创建人</th><th>创建时间</th><th>操作</th></tr></thead>
      <tbody id="rows"></tbody>
    </table>
    <div class="hint">💡 复制另存 = 一键生成新版本草稿（V+0.1），原版本保留可查；审批链：初始化→提交→授权→审核→核定；已发布配方可"生成标准BOM"（多级递归展开到原料）。</div>
  </div>
  <div class="panel" style="margin-top:14px">
    <div class="bar">
      <b style="font-size:13.5px">📦 标准 BOM 清单</b>
      <span style="flex:1"></span>
      <button class="btn btn-g" onclick="loadBoms()">🔄 刷新</button>
    </div>
    <table>
      <thead><tr><th>配方号</th><th>配方名称</th><th>版本</th><th>BOM 行数</th><th>生成人</th><th>生成时间</th><th>操作</th></tr></thead>
      <tbody id="bom-rows"><tr><td colspan="7" class="empty">加载中…</td></tr></tbody>
    </table>
    <div class="hint" id="bom-detail" style="display:none"></div>
  </div>
</div>
<script>
/* portal 桌面 iframe 嵌入检测：嵌入时隐藏自身顶栏（老路 2026-08-15 防桌面嵌套） */
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
var DATA = <?= json_encode($recs, JSON_UNESCAPED_UNICODE) ?>;
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s){
  var c = s==='已发布'?'pub':(s==='草稿'?'draft':'audit');
  return '<span class="tag '+c+'">'+esc(s)+'</span>';
}
function filter(){
  var kw=document.getElementById('kw').value.trim();
  var st=document.getElementById('f-status')?document.getElementById('f-status').value:'';
  var rows=DATA.filter(function(r){
    if(kw && r.code.indexOf(kw)<0 && r.name.indexOf(kw)<0 && r.rel_product.indexOf(kw)<0 && r.type.indexOf(kw)<0) return false;
    if(st && r.status!==st) return false;
    return true;
  });
  var tb=document.getElementById('rows');
  if(!rows.length){ tb.innerHTML='<tr><td colspan="9" class="empty">还没有配方——点右上「新建配方」创建第一条</td></tr>'; return; }
  tb.innerHTML=rows.map(function(r){
    return '<tr>'
      +'<td><b>'+esc(r.code||'(待编号)')+'</b></td>'
      +'<td>'+esc(r.name)+'</td>'
      +'<td>'+esc(r.type)+'</td>'
      +'<td>'+esc(r.rel_product||'')+'</td>'
      +'<td>'+esc(r.version)+'</td>'
      +'<td>'+tag(r.status)+'</td>'
      +'<td>'+esc(r.by)+'</td>'
      +'<td>'+esc((r.at||'').slice(5,16))+'</td>'
      +'<td><a class="op" href="/form.php?f=f-frm-master&id='+r.id+'">查看/编辑</a>'
      +'<a class="op" href="javascript:void(0)" onclick="copy('+r.id+')">复制另存</a>'
      +(r.status==='已发布'?'<a class="op" href="javascript:void(0)" onclick="genBom('+r.id+')">生成标准BOM</a>':'')
      +'</td>'
      +'</tr>';
  }).join('');
}
function genBom(id){
  if(!confirm('生成标准 BOM？（按配方组件多级递归展开到原料）')) return;
  fetch('/api/frm/gen-bom',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(j){
      if(j&&j.ok){ toast('✅ 标准 BOM 已生成：'+j.lines+' 行'); loadBoms(); }
      else toast(j&&j.error||'生成失败');
    }).catch(function(){toast('网络错误');});
}
function loadBoms(){
  fetch('/api/frm/boms').then(function(r){return r.json();}).then(function(j){
    if(!j||!j.ok){ toast('BOM 加载失败'); return; }
    var tb=document.getElementById('bom-rows');
    if(!j.rows||!j.rows.length){ tb.innerHTML='<tr><td colspan="7" class="empty">还没有生成 BOM——对已发布配方点「生成标准BOM」</td></tr>'; return; }
    tb.innerHTML=j.rows.map(function(b){
      return '<tr>'
        +'<td><b>'+esc(b.formula_code||'')+'</b></td>'
        +'<td>'+esc(b.formula_name)+'</td>'
        +'<td>'+esc(b.version)+'</td>'
        +'<td>'+b.lines+' 行</td>'
        +'<td>'+esc(b.generated_by)+'</td>'
        +'<td>'+esc((b.generated_at||'').slice(0,16))+'</td>'
        +'<td><a class="op" href="javascript:void(0)" onclick="showBom('+b.id+')">查看层级</a></td>'
        +'</tr>';
    }).join('');
  }).catch(function(){toast('网络错误');});
}
function showBom(id){
  fetch('/api/frm/bom?id='+id).then(function(r){return r.json();}).then(function(j){
    if(!j||!j.ok){ toast('加载失败'); return; }
    var b=j.bom, rows=b.bom||[];
    var html='<div style="padding:10px;background:#FAF9F6;border-radius:8px;font-size:12px"><b>'+esc(b.formula_code)+'</b> · '+esc(b.formula_name)+' · 版本 '+esc(b.version)+' · 共 '+b.total_lines+' 行</div>';
    html+='<table style="margin-top:8px"><thead><tr><th>层级</th><th>料号</th><th>品名</th><th>数量</th><th>单位</th><th>类型</th><th>来源</th></tr></thead><tbody>';
    rows.forEach(function(r){
      html+='<tr><td>L'+r.level+'</td><td>'+esc(r.code)+'</td><td>'+(r.level>1?'└ ':'' )+esc(r.name)+'</td><td>'+r.qty+'</td><td>'+esc(r.unit)+'</td><td>'+esc(r.type)+'</td><td style="font-size:11px;color:#888">'+esc(r.source)+'</td></tr>';
    });
    html+='</tbody></table>';
    var d=document.getElementById('bom-detail');
    d.innerHTML=html; d.style.display='block';
    d.scrollIntoView({behavior:'smooth',block:'nearest'});
  }).catch(function(){toast('网络错误');});
}
loadBoms();
function copy(id){
  if(!confirm('复制另存为新的版本草稿（原版本保留）？')) return;
  var f=document.createElement('form'); f.method='post';
  var a=document.createElement('input'); a.type='hidden'; a.name='act'; a.value='copy';
  var b=document.createElement('input'); b.type='hidden'; b.name='id'; b.value=id;
  f.appendChild(a); f.appendChild(b); document.body.appendChild(f); f.submit();
}
filter();
</script>
<?php endif; ?>
</body>
</html>
