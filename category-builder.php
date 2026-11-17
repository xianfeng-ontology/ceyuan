<?php
/* ═══════════════════════════════════════════════════════════
   分类本体引擎 v2（超越版 · 大逻辑组织资源模型）
   - 左树右表：分类树（无限级）+ 基本属性（图标选择器）
   - JSON 多行文本框 ↔ 子表表格 双向动态同步
   - 子表字段：只能修改/停用（⏸ 不删除，保留数据）
   - 字段 jsondata 扩展（枚举/默认/表结构提示）
   ═══════════════════════════════════════════════════════════ */
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/Perm.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
/* 🧬 本体类型（org=组织资源 / mat=物料分类 / equ=设备 / prc=配方工艺 / qlt=质量检验 / doc=订单分类 / kb=知识文档 / flv=风味知识 / sen=品评本体 / rdp=研发项目管理 / sfs=风味品评融合本体 ONT_021F / geo=产地区域本体 GEO）——各类型严格隔离，同引擎多实例 */
$ontType = isset($_GET['type']) ? preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $_GET['type']))) : 'org';
/* geo=产地区域本体（GEO·2026-09-07 N4 放行：仅追加） */
if (!in_array($ontType, ['org', 'mat', 'equ', 'prc', 'qlt', 'doc', 'kb', 'flv', 'sen', 'sfs', 'rdp', 'geo'], true)) { $ontType = 'org'; }
$ONT_NAME = ['org' => '组织资源分类本体', 'mat' => '物料分类本体', 'equ' => '设备分类本体', 'prc' => '配方工艺分类本体', 'qlt' => '质量检验分类本体', 'doc' => '订单分类本体', 'kb' => '知识文档本体', 'flv' => '风味知识本体', 'sen' => '品评本体', 'sfs' => '风味品评本体（ONT_021F 融合）', 'rdp' => '研发项目管理本体', 'geo' => '产地区域本体（GEO）'][$ontType];
/* 防缓存：页面每次拉新（避免旧 JS/CSS 残留） */
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
$pdo = Database::pdo();
$ONT_ST = $pdo->prepare('SELECT COUNT(*) FROM cat_category WHERE ont_type=?'); $ONT_ST->execute([$ontType]);
$ONT_CNT = (int) $ONT_ST->fetchColumn();
$ONT_FLD = (int) $pdo->query('SELECT COUNT(*) FROM cat_field WHERE ont_type="' . $ontType . '"')->fetchColumn();
/* 实际业务域（数据驱动，按当前本体类型隔离）+ 固定顺序（老路定版）+ 中文映射 */
$domRows = $pdo->prepare('SELECT field_group, COUNT(*) c FROM cat_field WHERE ont_type=? GROUP BY field_group'); $domRows->execute([$ontType]);
$domRows = $domRows->fetchAll(PDO::FETCH_ASSOC);
$DOMAIN_CN = ['TY'=>'通用','RD'=>'研发','PO'=>'采购','QM'=>'质量','MM'=>'库存','PP'=>'生产','SD'=>'销售','FC'=>'财务','BS'=>'系统','基本'=>'基本','关键字'=>'关键字'];
$DOMAIN_ORDER = ['TY','RD','PO','QM','MM','PP','SD','FC','BS'];
$byCode = [];
foreach ($domRows as $r) { $byCode[(string) $r['field_group']] = (int) $r['c']; }
$domains = [];
if ($ontType === 'sen') {
    /* 品评本体子表页签：宪法级 7 大业务域（研发/销售/采购/仓储/生产/质量/财务），始终渲染 */
    $SEVEN_DOM = ['RD','SD','PO','MM','PP','QM','FC'];
    foreach ($SEVEN_DOM as $g) {
        $domains[] = ['code' => $g, 'cn' => $DOMAIN_CN[$g] ?? $g, 'count' => $byCode[$g] ?? 0];
    }
    foreach ($byCode as $g => $c) { /* 兼容遗留非业务域 field_group */
        if (!in_array($g, $SEVEN_DOM, true)) { $domains[] = ['code' => $g, 'cn' => $DOMAIN_CN[$g] ?? $g, 'count' => $c]; }
    }
} else {
    foreach ($DOMAIN_ORDER as $g) {
        if (isset($byCode[$g])) { $domains[] = ['code' => $g, 'cn' => $DOMAIN_CN[$g] ?? $g, 'count' => $byCode[$g]]; }
    }
    foreach ($byCode as $g => $c) { /* 未列入固定顺序的域（基本/关键字等）追加尾部 */
        if (!in_array($g, $DOMAIN_ORDER, true)) { $domains[] = ['code' => $g, 'cn' => $DOMAIN_CN[$g] ?? $g, 'count' => $c]; }
    }
}
if (!$domains) { $domains = [['code'=>'TY','cn'=>'通用','count'=>0]]; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>分类本体引擎 · 策元本体平台</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/app-frame.css">
<link rel="stylesheet" href="/assets/category-builder.css?v=20260818">
</head>
<body>
<div class="cb-wrap">
  <!-- 工具栏 -->
  <div class="cb-toolbar">
    <b>🧬 分类本体引擎</b><span style="font-size:11px;color:var(--sub)"><?= $ONT_NAME ?> · <?= (int) $ONT_CNT ?> 模板 · <?= (int) $ONT_FLD ?> 字段 · 双向同步 · 只增改不停删</span>
    <span style="display:inline-flex;gap:4px;margin-left:6px;padding:3px 8px;border:1px solid var(--line-2);border-radius:14px;font-size:10.5px">
      <a href="/category-builder.php?type=org" style="text-decoration:none;color:<?= $ontType === 'org' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'org' ? '600' : '400' ?>">🏢 组织资源</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=mat" style="text-decoration:none;color:<?= $ontType === 'mat' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'mat' ? '600' : '400' ?>">📦 物料分类</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=equ" style="text-decoration:none;color:<?= $ontType === 'equ' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'equ' ? '600' : '400' ?>">⚙️ 设备分类</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=prc" style="text-decoration:none;color:<?= $ontType === 'prc' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'prc' ? '600' : '400' ?>">🧪 配方工艺</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=qlt" style="text-decoration:none;color:<?= $ontType === 'qlt' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'qlt' ? '600' : '400' ?>">🔬 质量检验</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=doc" style="text-decoration:none;color:<?= $ontType === 'doc' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'doc' ? '600' : '400' ?>">📑 订单分类</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=kb" style="text-decoration:none;color:<?= $ontType === 'kb' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'kb' ? '600' : '400' ?>">📚 知识文档</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=sfs" style="text-decoration:none;color:<?= $ontType === 'sfs' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'sfs' ? '600' : '400' ?>">🧬 风味品评融合</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=rdp" style="text-decoration:none;color:<?= $ontType === 'rdp' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'rdp' ? '600' : '400' ?>">📋 研发项目</a>
      <span style="color:var(--line-2)">|</span>
      <a href="/category-builder.php?type=geo" style="text-decoration:none;color:<?= $ontType === 'geo' ? 'var(--brand2)' : 'var(--warm-gray)' ?>;font-weight:<?= $ontType === 'geo' ? '600' : '400' ?>">🌍 产地区域</a>
    </span>
    <span style="flex:1"></span>
    <button class="cb-btn go" onclick="cbSave()" style="display:block" id="btn-save-node">💾 保存节点</button>
    <button class="cb-btn" onclick="cbCopyNode()" id="btn-copy-node" style="display:none">📋 复制</button>
    <button class="cb-btn" onclick="cbExport()" id="btn-export" style="display:none">📤 导出本体</button>
    <button class="cb-btn" onclick="cbImport()" id="btn-import" style="display:none">📥 导入本体</button>
    <button class="cb-btn" onclick="cbDeleteNode()" id="btn-del-node" style="display:none;color:var(--red-2)">🗑 删除实体</button>
    <button class="cb-btn" onclick="cbLogs()" id="btn-logs" style="display:none">📜 审计</button>
    <button class="cb-btn purple" onclick="cbInsight()" id="btn-insight" style="background:#7C3AED;border-color:#7C3AED;color:var(--white)">🤖 本体洞察</button>
    <?php if ($ontType === 'prc'): ?><button class="cb-btn" onclick="cbLinkRules()" title="品类即规则：产品分类 → 配方/工艺分类候选（智味配方问数/编辑联动引用）">🔗 品类联动规则</button><?php endif; ?>
    <a class="cb-btn blue" href="/form-biz-center.php?type=<?= $ontType ?>">📋 业务表单中心</a>
    <button class="cb-btn blue" onclick="cbMakeForm()" id="btn-make-form" style="display:none">🧾 生成业务表单</button>
    <button class="cb-btn blue" onclick="cbAddInstance()">➕ 建实例</button>
    <a class="cb-btn" href="/">🏠</a>
  </div>
  <div class="cb-body">
    <!-- 左：分类树 -->
    <div class="cb-tree">
      <div class="cb-tree-head">🗂 分类树（无限级）<span style="flex:1"></span><button class="cb-btn" style="padding:2px 8px" onclick="cbAddChild()">＋</button></div>
      <div class="cb-tree-search"><input id="cb-kw" placeholder="🔍 名称查找…" oninput="cbFilter()"></div>
      <div class="cb-tree-body" id="cb-tree"></div>
    </div>
    <!-- 右：详情 -->
    <div class="cb-main">
      <div class="cb-breadcrumb" id="cb-breadcrumb">← 左侧选分类节点</div>
      <div id="cb-detail"><div class="cb-panel"><div class="cb-empty">← 左侧选分类节点：定义基本属性、JSON 元数据、业务域字段</div></div></div>
    </div>
  </div>
</div>
<script src="/assets/toast.js?v=20260812"></script>
<script src="/assets/cb-ui.js?v=<?= @filemtime(__DIR__ . '/assets/cb-ui.js') ?: '20260813' ?>"></script>
<script>
var CATS = [];
var ONT_TYPE = '<?= $ontType ?>';
var DOMAINS = <?= json_encode($domains, JSON_UNESCAPED_UNICODE) ?>;
/* 🔐 节点显示权限（部门×角色）：组织树 + 全局角色（admin 配置用） */
var ORGS = <?= json_encode($pdo->query('SELECT id, code, name, org_type FROM orgs WHERE status="active" ORDER BY sort, id')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE) ?>;
var SYSROLES = <?= json_encode($pdo->query('SELECT code, name FROM sys_roles ORDER BY sort, id')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE) ?>;
/* 权限分级（PHP 注入）：读=登录用户；域增改=域管理员/admin；实体=admin */
var ME_ROLES = <?= json_encode($_SESSION['portal_user']['roles'] ?? [], JSON_UNESCAPED_UNICODE) ?>;
var IS_ADMIN = <?= in_array('admin', $_SESSION['portal_user']['roles'] ?? [], true) ? 'true' : 'false' ?>;
var DOM_ADMIN = {TY:'ty_admin',RD:'rd_admin',SD:'sd_admin',PO:'po_admin',MM:'mm_admin',PP:'pp_admin',QM:'qm_admin',FC:'fc_admin'};
function canDom(g){ return IS_ADMIN || ME_ROLES.indexOf(DOM_ADMIN[g]||'!')>=0; }
var curCode = '';
var __curDom = (typeof DOMAINS!=='undefined' && DOMAINS.length) ? DOMAINS[0].code : 'TY';   /* 默认选中第一个业务域页签，防空选 */
var ICONS = [
  ['fa-building','🏢'],['fa-building-o','🏢'],['fa-hospital-alt','🏥'],['fa-hospital-user','🧑‍⚕️'],['fa-industry','🏭'],['fa-cogs','⚙️'],['fa-users','👥'],['fa-user-circle','🧑'],['fa-user','👤'],['fa-truck','🚚'],['fa-shopping-cart','🛒'],['fa-handshake-o','🤝'],['fa-folder','📁'],['fa-folder-open','📂'],['fa-folder-o','📁'],['fa-warehouse','🏬'],['fa-cube','📦'],['fa-cubes','📦'],['fa-flask','🧪'],['fa-search','🔍'],['fa-globe','🌐'],['fa-map-marker','📍'],['fa-phone','📞'],['fa-envelope','✉️'],['fa-money','💰'],['fa-line-chart','📈'],['fa-heartbeat','❤️'],['fa-shield','🛡️'],['fa-key','🔑'],['fa-print','🖨️'],['fa-qrcode','📱'],['fa-star','⭐'],['fa-database','🗄️'],['fa-cloud','☁️'],['fa-laptop','💻'],['fa-cutlery','🍽️'],['fa-coffee','☕'],['fa-gift','🎁'],['fa-medkit','💊'],['fa-tasks','📋'],['fa-sitemap','🗺️'],['fa-balance-scale','⚖️'],['fa-file-text','📄'],['fa-external-link','🔗'],['fa-link','🔗'],['fa-certificate','📜'],['fa-thumbs-up','👍'],['fa-gears','🔧'],['fa-rocket','🚀'],['fa-leaf','🍃'],['fa-wheat','🌾'],['fa-group','👥'],['fa-wrench','🔧'],['fa-flag','🚩'],['fa-trophy','🏆']];
function ico(fa){ var m = ICONS.filter(function(x){return x[0]===fa;})[0]; return m ? m[1] : '🗂'; }
var curCode = '';
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function loadCats(cb){
  fetch('/api/category?type='+ONT_TYPE).then(function(r){return r.json();}).then(function(j){
    CATS = j.categories || [];
    /* 不覆盖 DOMAINS（页面 PHP 注入的结构化域列表含 count；API 返回的是字符串数组） */
    if(cb) cb();
  });
}
/* ═══ 树 ═══ */
function renderTree(){
  var box = document.getElementById('cb-tree'); if(!box) return;
  var children = {};
  CATS.forEach(function(c){ (children[c.parent] = children[c.parent] || []).push(c); });
  children[''] = children[''] || [];
  var open = window.__cbOpen || {};
  function walk(parent, depth){
    var h = '';
    (children[parent]||[]).forEach(function(c){
      var hasChild = (children[c.code]||[]).length > 0;
      var isOpen = open[c.code] !== false;
      var kw = (c.code+' '+c.name+' '+(c.desc||'')).toLowerCase() + ' ' + (c.fields||[]).map(function(f){return (f.field_name||'')+' '+(f.field_code||'');}).join(' ').toLowerCase();
      h += '<div class="t-node'+(curCode===c.code?' on':'')+(c.type==='disabled'?' disabled':'')+'" style="padding-left:'+(6+depth*16)+'px" data-kw="'+esc(kw)+'" onclick="cbPick(\''+c.code+'\')">'
        + '<span class="tw" onclick="event.stopPropagation();'+(hasChild?'cbToggle(\''+c.code+'\')':'')+'">'+(hasChild?(isOpen?'▼':'▶'):'')+'</span>'
        + '<span class="ico" style="color:'+esc(c.color)+'">'+ico(c.icon)+'</span>'
        + '<span class="nm">'+esc(c.name)+'</span><span class="cnt">'+(c.fields||[]).length+'</span>'
        + (IS_ADMIN ? '<span class="t-ops"><span onclick="event.stopPropagation();cbMove(\''+c.code+'\',\'up\')" title="上移">⬆</span><span onclick="event.stopPropagation();cbMove(\''+c.code+'\',\'down\')" title="下移">⬇</span></span>' : '')
        + '</div>';
      if(hasChild && isOpen) h += walk(c.code, depth+1);
    });
    return h;
  }
  box.innerHTML = walk('', 0);
}
function cbToggle(code){ window.__cbOpen = window.__cbOpen || {}; window.__cbOpen[code] = window.__cbOpen[code] === false; renderTree(); }
function cbFilter(){
  var kw = (document.getElementById('cb-kw').value||'').toLowerCase();
  document.querySelectorAll('#cb-tree .t-node').forEach(function(n){ n.style.display = (!kw || (n.dataset.kw||'').indexOf(kw)>=0) ? '' : 'none'; });
}
/* ═══ 详情 ═══ */
function cbPick(code){
  curCode = code;
  renderTree();
  var c = null; CATS.forEach(function(x){ if(x.code===code) c=x; });
  if(!c) return;
  var bread = [];
  var cur = c, guard = 0;
  while(cur && guard++ < 30){ bread.unshift(cur); cur = CATS.filter(function(x){return x.code===cur.parent;})[0]; }
  document.getElementById('cb-breadcrumb').innerHTML = bread.map(function(b,i){
    return '<span class="cb-bcrumb-item" onclick="cbPick(\''+b.code+'\')">'+esc(b.name)+'</span>'+(i<bread.length-1?'<span class="cb-bcrumb-sep">›</span>':'');
  }).join('');
  /* 基本属性（含图标选择器） */
  var prop = '<div class="cb-panel"><div class="cb-panel-h">📐 基本属性<span>'+esc(c.code)+'</span></div><div class="cb-panel-b">'
    + '<div class="cb-prop-grid">'
    + '<div class="cb-prop"><label>项编码（唯一）</label><input id="p_code" value="'+esc(c.code)+'" disabled></div>'
    + '<div class="cb-prop"><label>项名称 *</label><input id="p_name" value="'+esc(c.name)+'"></div>'
    + '<div class="cb-prop"><label>父项（上级对象 → 无限级）</label><select id="p_parent"><option value=""'+(c.parent===''?' selected':'')+'>— （顶级）—</option>'+CATS.filter(function(x){return x.code!==c.code;}).map(function(x){return '<option value="'+esc(x.code)+'"'+(x.code===c.parent?' selected':'')+'>'+esc(x.name)+'</option>';}).join('')+'</select></div>'
    + '<div class="cb-prop"><label>节点序号</label><input id="p_order" type="number" value="'+c.order+'"></div>'
    + '<div class="cb-prop"><label>项图标（全系统统一使用）</label><div class="cb-ico-pick"><div class="preview" id="p_icon_pre" style="background:'+esc(c.color)+';color:var(--white)">'+ico(c.icon)+'</div><input id="p_icon" value="'+esc(c.icon)+'" readonly style="flex:1"><button class="cb-btn" style="padding:2px 8px" onclick="cbIconPick()">🎨 选</button></div></div>'
    + '<div class="cb-prop"><label>项颜色</label><input id="p_color" type="color" value="'+esc(c.color)+'" onchange="document.getElementById(\'p_icon_pre\').style.background=this.value"></div>'
    + '<div class="cb-prop"><label>项类型</label><select id="p_type">'+(ONT_TYPE==='prc'
        ? '<option value="processing"'+(c.type==='processing'?' selected':'')+'>加工</option><option value="assembly"'+(c.type==='assembly'?' selected':'')+'>装配</option>'
        : (ONT_TYPE==='mat'
            ? '<option value="product"'+(c.type==='product'?' selected':'')+'>产品</option><option value="material"'+(c.type==='material'?' selected':'')+'>物料</option>'
            : (ONT_TYPE==='equ'
                ? '<option value="line"'+(c.type==='line'?' selected':'')+'>产线</option><option value="equipment"'+(c.type==='equipment'?' selected':'')+'>设备</option>'
                : (ONT_TYPE==='qlt'
                    ? '<option value="standard"'+(c.type==='standard'?' selected':'')+'>标准</option><option value="record"'+(c.type==='record'?' selected':'')+'>记录</option>'
                    : '<option value="internal"'+(c.type==='internal'?' selected':'')+'>内部组织</option><option value="external"'+(c.type==='external'?' selected':'')+'>外部伙伴</option>'))))+'</select></div>'
    + '<div class="cb-prop"><label>本体类型</label><select id="p_org_type"><option value=""'+(c.org_type===''||!c.org_type?' selected':'')+'>— 未归类 —</option>'+CATS.filter(function(x){return x.parent==='';}).map(function(x){return '<option value="'+esc(x.code)+'"'+(c.org_type===x.code?' selected':'')+'>'+esc(x.name)+'</option>';}).join('')+'</select></div>'
    + '<div class="cb-prop"><label>分类状态</label><select id="p_status"><option value="active"'+(c.status==='active'||!c.status?' selected':'')+'>启用</option><option value="disabled"'+(c.status==='disabled'?' selected':'')+'>禁用</option></select></div>'
    + '<div class="cb-prop full"><label>项描述</label><input id="p_desc" value="'+esc(c.desc)+'"></div>'
    + '</div></div></div>';
  /* JSON 多行文本框（当前节点全字段元数据 · 双向同步） */
  var jsonStr = JSON.stringify((c.fields||[]).map(function(f){ return {sn:f.sort_order, subobjname:f.field_name, subobjcode:f.field_code, datatype:f.data_type, subobjdescription:f.description, jsondata:jsd(f), rowtype:f.field_group, disabled:f.disabled?'Y':'N'}; }), null, 1);
  var jsonBox = '<div class="cb-panel"><div class="cb-panel-h">📄 JSON 元数据编辑器<span>双向动态同步：改 JSON（校验通过）⬇ 同步表格 · 表格改好 ⬆ 同步 JSON · 保存前自动同步</span></div>'
    + '<div class="cb-json-wrap"><div class="cb-json-tip">🔄 双向动态同步：改 JSON →「⬇ 同步表格」；表格改好 →「⬆ 表→JSON」；<b>保存节点时自动先同步表格→JSON</b>。<br>🤖 AI 可参与编写/纠错（点下方按钮）；'+(!IS_ADMIN?'<b style="color:var(--red-2)">🔒 仅管理员可编辑 JSON 区（防非专业误改）</b>':'管理员可编辑 JSON 区')+'</div>'
    + '<div style="display:flex;gap:6px;margin-bottom:6px"><button class="cb-btn" onclick="cbJsonAiFix()">🤖 AI 编写/纠错</button>'+(!IS_ADMIN?'':'<button class="cb-btn" onclick="cbJsonFmt()">{} 格式化</button>')+'</div>'
    + '<textarea id="cb-json" class="cb-json-edit" spellcheck="false"'+(IS_ADMIN?'':' readonly placeholder="🔒 仅管理员可编辑 JSON 元数据（业务域管理员在子表中编辑）"')+'></textarea></div></div>';
  /* 子表表格（12 域页签 · 只能修改/停用） */
  var flds = c.fields || [];
  var groups = {};
  flds.forEach(function(f){ (groups[f.field_group] = groups[f.field_group] || []).push(f); });
  var tabs = '<div class="cb-panel"><div class="cb-panel-h">🧩 子表（业务域字段 · 增改 · 停用/删除走红线）<span>'+flds.length+' 字段</span>'
    + '<button class="cb-btn" style="padding:2px 10px" onclick="cbJsonToTable()">⬇ 同步表格</button>'
    + '<button class="cb-btn" style="padding:2px 10px" onclick="cbTableToJson()">⬆ 表→JSON</button>'
    + (canDom(__curDom) ? '<button class="cb-btn go" style="padding:2px 10px" onclick="cbAddField()">＋ 字段（增加当前域）</button>' : '<span style="font-size:11px;color:var(--warm-gray)">🔒 只读（需 '+(__curDom)+' 域管理员）</span>')
    + (canDom(__curDom) ? '<button class="cb-btn" style="padding:2px 10px" onclick="cbJsonImport()">📥 JSON 导入</button>' : '')
    + (canDom(__curDom) ? '<button class="cb-btn" style="padding:2px 10px;color:#A32D2D;border-color:#A32D2D" onclick="cbRowDel()" title="勾选 1 行后删除；被引用行只能停用">🗑 删除行项目</button>' : '')+'</div>'
    + '<div id="cb-batch-bar" style="display:none;align-items:center;gap:8px;padding:7px 12px;background:#F6F8FA;border-bottom:1px solid var(--line);font-size:11.5px"><span id="cb-batch-n">已选 0 项</span>'
    + '<button class="cb-btn" style="padding:3px 10px" onclick="cbBatch(1)">⏸ 批量停用</button>'
    + '<button class="cb-btn" style="padding:3px 10px" onclick="cbBatch(0)">▶ 批量启用</button>'
    + '<select id="cb-batch-dom" style="padding:3px 8px;border:1px solid var(--line-2);border-radius:6px;font-size:11.5px">'+DOMAINS.map(function(d){return '<option value="'+d.code+'">'+d.cn+'</option>';}).join('')+'</select>'
    + '<button class="cb-btn" style="padding:3px 10px" onclick="cbBatchDom()">↦ 批量改域</button>'
    + '<button class="cb-btn" style="padding:3px 10px" onclick="cbBatchClear()">取消选择</button></div>'
    + '<div class="cb-tabs">'+DOMAINS.map(function(d){return '<button class="cb-tab'+(d.code===__curDom?' on':'')+'" data-code="'+d.code+'" onclick="cbTab(this,\''+d.code+'\')">'+d.cn+'('+(groups[d.code]||[]).length+')</button>';}).join('')+'</div>';
  DOMAINS.forEach(function(d){
    var list = groups[d.code] || [];
    tabs += '<div class="cb-fld-tab" data-g="'+d.code+'"'+(d.code===__curDom?'':' style="display:none"')+'><table class="cb-table"><thead><tr><th style="width:26px"><input type="checkbox" onclick="cbCheckAll(this,\''+d.code+'\')"></th><th style="width:36px">SN</th><th style="width:120px">子项名称</th><th style="width:100px">子项ID</th><th style="width:78px">数据类型</th><th style="width:300px">描述（子项作用/功能）</th><th style="width:150px">数据内容（按类型动态）</th><th style="width:62px">类别</th><th style="width:56px">状态</th></tr></thead><tbody>'
      + (list.length? list.map(function(f){
          var dtype = (['text','array','json','table'].indexOf(f.data_type)>=0) ? f.data_type : 'text';
          return '<tr data-fid="'+f.id+'"'+(f.disabled==1||f.disabled==='1'?' class="disabled"':'')+'>'
            + '<td><input type="checkbox" class="fchk" data-id="'+f.id+'" onchange="cbBatchSync()"></td>'
            + '<td>'+f.sort_order+'</td>'
            + '<td><input value="'+esc(f.field_name)+'" onchange="cbFieldEdit('+f.id+',\'field_name\',this.value)"></td>'
            + '<td><code style="font-size:10px">'+esc(f.field_code)+'</code></td>'
            + '<td><select onchange="cbFieldEdit('+f.id+',\'data_type\',this.value)">'+['text','array','json','table'].map(function(t){return '<option'+(dtype===t?' selected':'')+'>'+t+'</option>';}).join('')+'</select></td>'
            + '<td><input value="'+esc(f.description)+'" onchange="cbFieldEdit('+f.id+',\'description\',this.value)"></td>'
            + '<td>'+(dtype==='table'
                ? '<button class="cb-btn" style="padding:2px 8px;width:100%" onclick="cbTableEdit('+f.id+')">📋 孙表（'+esc(cbCount(f))+' 行）</button>'
                : '<button class="cb-btn" style="padding:2px 8px;width:100%" onclick="cbDataEdit('+f.id+')">📝 '+(dtype==='json'?'JSON':'数组')+'填写</button>')+'</td>'
            + '<td><select style="width:64px" onchange="cbFieldEdit('+f.id+',\'field_group\',this.value)">'+DOMAINS.map(function(dd){return '<option'+(f.field_group===dd.code?' selected':'')+'>'+dd.code+'</option>';}).join('')+'</select></td>'
            + '<td><select style="width:58px" onchange="cbFieldToggle('+f.id+',this.value)"><option value="0"'+(f.disabled==1||f.disabled==='1'?'':' selected')+'>启用</option><option value="1"'+(f.disabled==1||f.disabled==='1'?' selected':'')+'>停用</option></select></td></tr>';
        }).join('') : '<tr><td colspan="8" style="text-align:center;color:var(--warm-gray);padding:14px">暂无字段 — ＋ 字段 或 📥 JSON 导入</td></tr>')
      + '</tbody></table></div>';
  });
  tabs += '</div>';
  /* 实例 */
  var insts = c.instances || [];
  var instBox = '<div class="cb-panel"><div class="cb-panel-h">🏢 实例（模板→具体组织）<span>'+insts.length+'</span></div><div class="cb-panel-b">'
    + (insts.length? insts.map(function(it){ return '<div class="cb-instance"><span>🏢</span><b>'+esc(it.inst_name)+'</b><code style="font-size:10px">'+esc(it.inst_code)+'</code><span style="flex:1;font-size:10.5px;color:var(--sub)">'+esc(it.inst_path)+'</span><button class="cb-btn" style="padding:2px 10px" onclick="location.href=\'/category-instance.php?id='+it.id+'\'">📝 录入属性</button></div>'; }).join('') : '<div class="cb-empty">暂无实例 — 「➕ 建实例」</div>')
    + '</div></div>';
  /* 🔐 节点显示权限（部门×角色交叉配置）：admin 可配置；未配置=公开；子节点自动继承 */
  var perms = c.perms || [];
  var permBox = '';
  if(IS_ADMIN){
    permBox = '<div class="cb-panel"><div class="cb-panel-h">🔐 节点显示权限（部门×角色 · 交叉配置）<span>'+perms.length+' 条授权</span>'
      + '<button class="cb-btn go" style="padding:2px 10px" onclick="cbPermSave()">💾 保存权限</button></div><div class="cb-panel-b" style="padding:10px 14px">'
      + '<div style="display:flex;gap:8px;margin-bottom:10px">'
      + '<select id="np-type" onchange="cbPermType()" style="padding:5px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12px"><option value="dept">🏢 部门</option><option value="role">👤 角色</option></select>'
      + '<select id="np-val" style="flex:1;padding:5px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12px"></select>'
      + '<button class="cb-btn" style="padding:2px 10px" onclick="cbPermAdd()">＋ 添加授权</button></div>'
      + '<div id="np-list">' + (perms.length ? perms.map(function(p){
          var nm = p.perm_type==='dept' ? ((ORGS.filter(function(o){return String(o.id)===String(p.perm_value);})[0]||{}).name || p.perm_value) : ((SYSROLES.filter(function(r){return r.code===p.perm_value;})[0]||{}).name || p.perm_value);
          return '<div class="np-item" data-t="'+esc(p.perm_type)+'" data-v="'+esc(p.perm_value)+'" style="display:flex;align-items:center;gap:8px;padding:5px 10px;background:#F6F8FA;border:1px solid #eee;border-radius:8px;margin-bottom:6px;font-size:12px">'
            + '<span style="padding:1px 8px;border-radius:6px;font-size:10px;background:'+(p.perm_type==='dept'?'#E8F1FB':'#FDEBE8')+';color:'+(p.perm_type==='dept'?'var(--brand2)':'var(--red-2)')+'">'+(p.perm_type==='dept'?'部门':'角色')+'</span>'
            + '<b style="flex:1">'+esc(nm)+'</b><span style="cursor:pointer;color:var(--red-2)" onclick="this.closest(\'.np-item\').remove()">✕</span></div>';
        }).join('') : '<div style="color:var(--warm-gray);font-size:11.5px;padding:6px 2px">未配置 = 全部用户可见（公开）。配置后仅指定部门/角色可见，<b>子节点自动继承隐藏</b>。</div>')
      + '</div></div></div>';
  } else if(perms.length){
    permBox = '<div class="cb-panel"><div class="cb-panel-h">🔐 节点权限<span>🔒 仅授权可见（部门/角色）</span></div></div>';
  }
  /* 🎯 双轨定级表预览（本体子表驱动：sense_scale 人工标准 + machine_scale 机器标准 → 孙表行渲染，本体一处定义前台引用） */
  var dlgPreview = '';
  var flds2 = c.fields || [];
  function cbGetFld(code2){ for (var i2=0;i2<flds2.length;i2++){ if(flds2[i2].field_code===code2 && flds2[i2].disabled!=1) return flds2[i2]; } return null; }
  function cbRows(f2){ try { var v = JSON.parse(f2.json_config||'[]'); return Array.isArray(v)?v:[]; } catch(e){ return []; } }
  var senseF = cbGetFld('sense_scale'), machF = cbGetFld('machine_scale'), dtF = cbGetFld('detect_method');
  if (senseF || machF || dtF) {
    var parts = [];
    if (senseF) {
      var srows = cbRows(senseF);
      if (srows.length) {
        var shtml = srows.map(function(r,i){
          return '<tr><td style="text-align:center;font-weight:700;width:44px">'+(r.code||'').replace('S','')+'</td>'
            + '<td style="max-width:420px">'+esc(r.desc||'')+'</td>'
            + '<td style="max-width:200px;font-size:11px">'+esc(r.data||'—')+'</td></tr>';
        }).join('');
        parts.push('<div class="cb-panel-h" style="border-top:1px solid #eee;border-radius:0">👅 人工辣度评判标准（'+srows.length+' 档 · 人读判据 + 参比锚）</div>'
          + '<table class="cb-table" style="border:1px solid #eee"><thead><tr><th style="width:44px">分</th><th>人感判据</th><th style="width:200px">参比锚</th></tr></thead><tbody>'+shtml+'</tbody></table>');
      }
    }
    if (machF || dtF) {
      var mrows = machF ? cbRows(machF) : [];
      var mrange = mrows.filter(function(r){return /^M\d+$/.test(r.code||'');});
      var dtRows = dtF ? cbRows(dtF) : [];           /* 机器检测方法定义（detect_method）：方法/单位/换算/校准/参比标液——与分级分离 */
      var methodHtml = dtRows.map(function(r){
        return '<div style="padding:2px 0;font-size:11.5px;line-height:1.6"><b style="color:#185fa5">'+esc(r.desc||r.code)+'：</b>'+esc(r.data||'')+'</div>';
      }).join('');
      var mhtml = mrange.map(function(r){
        return '<tr><td style="text-align:center;font-weight:700;width:44px">'+esc(r.code).replace('M','')+'</td>'
          + '<td style="max-width:260px">'+esc(r.desc||'')+'</td>'
          + '<td style="color:var(--brand2)">'+esc(r.data||'')+'</td></tr>';
      }).join('');
      var machParts = [];
      if (mrange.length) {
        machParts.push('<div class="cb-panel-h" style="border-top:1px solid #eee;border-radius:0">🔬 机器辣度分级定义（M1~M9 实测区间 → 档位 · AI 读）</div>'
          + (mhtml ? '<table class="cb-table" style="border:1px solid #eee"><thead><tr><th style="width:44px">分</th><th>档</th><th style="color:var(--brand2)">机器值区间</th></tr></thead><tbody>'+mhtml+'</tbody></table>' : ''));
      }
      if (methodHtml) {
        machParts.push('<div style="background:#F6F8FA;border:1px solid #eee;border-radius:8px;padding:8px 12px;margin:8px 0 0">'
          + '<div style="font-size:11px;color:var(--warm-gray);font-weight:700;margin-bottom:4px">🧪 机器检测方法定义（detect_method）</div>'+methodHtml+'</div>');
      }
      if (machParts.length) parts.push(machParts.join(''));
    }
    if (parts.length) {
      dlgPreview = '<div class="cb-panel" style="border:1px solid var(--brand2,var(--line-2))"><div class="cb-panel-h">📊 双轨定级表<span>'+esc(c.name)+' · 打分参考（人/AI 同源 · 数据即本体子表）</span></div><div class="cb-panel-b" style="padding:4px 14px 12px">'
        + parts.join('')
        + '<div style="font-size:10.5px;color:var(--warm-gray);margin-top:6px">💡 双轨定级 = 本体子表驱动（字段可点「📋 孙表」直接编辑）：👅 sense_scale 人工辣度评判标准（9 档判据）；🔬 machine_scale 机器辣度分级定义（M1~M9 区间→档）；🧪 detect_method 机器检测方法定义（方法/单位/换算/校准/参比标液）——检测方法与分级分离，勿混为一谈。字段停用则该块不显示。</div>'
        + '</div></div>';
    }
  }
  document.getElementById('cb-detail').innerHTML = dlgPreview + prop + permBox + jsonBox + tabs + instBox;
  if(IS_ADMIN) cbPermType();
  document.getElementById('cb-json').value = jsonStr;
}
function jsd(f){ try{ var j = JSON.parse(f.json_config||'{}'); if(typeof j==='string') return j; return JSON.stringify(j); }catch(e){ return f.json_config||''; } }
function cbTab(btn, g){
  __curDom = g;
  document.querySelectorAll('.cb-tab').forEach(function(t){ t.classList.toggle('on', t===btn); });
  document.querySelectorAll('.cb-fld-tab').forEach(function(p){ p.style.display = p.getAttribute('data-g')===g ? '' : 'none'; });
}
/* ═══ 双向同步 ═══ */
function cbJsonToTable(){
  /* JSON → 子表：解析校验 → 按 rowtype 增量落域（只增改，不停用已有） */
  if(!IS_ADMIN){
    var ta0 = document.getElementById('cb-json'); var rows0;
    try { rows0 = JSON.parse(ta0.value); } catch(e){} 
    if(rows0){ var need = false; rows0.forEach(function(r){ if(!canDom(r.rowtype||'TY')) need = true; }); if(need){ toast('🔒 含无权限业务域（需对应域管理员）'); return; } }
  }
  var ta = document.getElementById('cb-json');
  var rows; try { rows = JSON.parse(ta.value); } catch(e){ ta.classList.add('err'); toast('❌ JSON 语法错误：' + e.message); return; }
  ta.classList.remove('err');
  if(!Array.isArray(rows)){ toast('❌ 需为数组'); return; }
  var valid = rows.filter(function(r){ return r.subobjcode && r.subobjname; });
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'json_import', type:ONT_TYPE, category_code:curCode, rows:valid.map(function(r){
    return {subobjname:r.subobjname, subobjcode:r.subobjcode, datatype:r.datatype||'text', subobjdescription:r.subobjdescription||'', jsondata:r.jsondata||'', rowtype:r.rowtype||'TY', is_required:r.is_required||0, is_unique:r.is_unique||0};
  })})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ loadCats(function(){ cbPick(curCode); }); toast('✅ 已同步 ' + (j.imported||0) + ' 个字段（已有字段保留）'); }
    else toast(j.error||'同步失败');
  });
}
/* ═══ 批量操作（checkbox 多选 → 停用/启用/改域） ═══ */
function cbSelIds(){ return [...document.querySelectorAll('.cb-fld-tab:not([style*="display: none"]) .fchk:checked')].map(function(c){ return parseInt(c.getAttribute('data-id')); }); }
function cbBatchSync(){
  var n = cbSelIds().length;
  var bar = document.getElementById('cb-batch-bar');
  if(n > 0){ bar.style.display = 'flex'; document.getElementById('cb-batch-n').textContent = '已选 ' + n + ' 项'; }
  else { bar.style.display = 'none'; }
}
function cbCheckAll(box, g){
  document.querySelectorAll('.cb-fld-tab[data-g="'+g+'"] .fchk').forEach(function(c){ c.checked = box.checked; });
  cbBatchSync();
}
function cbBatch(v){
  var ids = cbSelIds(); if(!ids.length){ cbUi.toast('先勾选字段', 'warn'); return; }
  if(!IS_ADMIN && !canDom(__curDom)){ cbUi.toast('无当前域修改权限', 'error'); return; }
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'field_batch', type:ONT_TYPE, ids:ids, op:'toggle', value:v})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ cbUi.toast('✅ 批量' + (v?'停用':'启用') + ' ' + j.count + ' 个字段', 'success'); loadCats(function(){ cbPick(curCode); }); cbBatchClear(); }
    else cbUi.toast(j.error||'失败', 'error');
  });
}
function cbBatchDom(){
  var ids = cbSelIds(); if(!ids.length){ cbUi.toast('先勾选字段', 'warn'); return; }
  var g = document.getElementById('cb-batch-dom').value;
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'field_batch', type:ONT_TYPE, ids:ids, op:'group', value:g})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ cbUi.toast('✅ 已改到「' + g + '」域 ' + j.count + ' 个', 'success'); loadCats(function(){ cbPick(curCode); }); cbBatchClear(); }
    else cbUi.toast(j.error||'失败', 'error');
  });
}
function cbBatchClear(){
  document.querySelectorAll('.fchk').forEach(function(c){ c.checked = false; });
  var bar = document.getElementById('cb-batch-bar'); if(bar) bar.style.display = 'none';
}
/* ═══ 删除行项目（单选 · 输入大写 OK · 被引用禁删只停用）═══ */
function cbNotice(title, body, okLabel, okFn, cancelLabel){
  cancelLabel = cancelLabel || '取消';
  var mk = '<div id="cb-notice" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:100">'
    + '<div style="background:var(--white);border-radius:14px;padding:18px;width:560px;max-height:88vh;overflow:auto">'
    + '<div style="font-size:14px;font-weight:700;margin-bottom:10px">'+esc(title)+'</div>'
    + '<div style="font-size:12.5px;line-height:1.9;color:#333;white-space:pre-wrap">'+esc(body)+'</div>'
    + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">'
    + '<button class="cb-btn" onclick="document.getElementById(\'cb-notice\').remove()">'+esc(cancelLabel)+'</button>'
    + '<button class="cb-btn" id="cb-notice-ok" style="color:#fff;background:#A32D2D;border-color:#A32D2D">'+esc(okLabel)+'</button>'
    + '</div></div></div>';
  document.body.insertAdjacentHTML('beforeend', mk);
  document.getElementById('cb-notice-ok').onclick = function(){ var m = document.getElementById('cb-notice'); if(m) m.remove(); if(okFn) okFn(); };
}
function cbRefBlocked(refs){
  var lines = (refs && refs.length) ? refs.map(function(x){ return '• ' + x; }).join('\n') : '（未知引用）';
  cbNotice('🚫 已被引用，无法删除',
    '该字段行在其他地方已被引用，删除会断引用——按红线「先查引用，有引用只停用不删」。\n\n引用清单：\n' + lines + '\n\n先解除引用后可再删除。',
    '改为停用（数据保留）', function(){ var ids = cbSelIds(); if(ids.length === 1) cbFieldToggle(ids[0], 1); });
}
function cbRowDelGo(id){
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'field_delete', type:ONT_TYPE, id:id})}).then(function(r){ return r.json(); }).then(function(j){
    if(j.ok){ cbUi.toast('🗑 已删除行项目', 'success'); loadCats(function(){ cbPick(curCode); }); cbBatchClear(); }
    else cbUi.toast(j.error || '删除失败', 'error');
  });
}
function cbRowDel(){
  var ids = cbSelIds();
  if(ids.length !== 1){ cbUi.toast(ids.length ? '删除仅支持单选，请只勾选 1 行' : '请先勾选 1 行要删除的行项目', 'warn'); return; }
  var id = ids[0];
  cbUi.toast('🔍 删除前引用检查…');
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'field_del_check', type:ONT_TYPE, id:id})}).then(function(r){ return r.json(); }).then(function(j){
    if(!j.ok){ cbUi.toast(j.error || '预检失败', 'error'); return; }
    if(j.deletable === false){ cbRefBlocked(j.refs || []); return; }
    cbUi.prompt({title:'🗑 删除行项目', value:'', hint:'⚠️ 删除不可恢复（该字段行将被物理删除，含孙表数据）。\n确认请输入大写 OK：', okText:'确认删除', cancelText:'取消'}, function(v){
      if(v && String(v).trim() === 'OK'){ cbRowDelGo(id); }
      else if(v){ cbUi.toast('需输入大写 OK 才能删除', 'warn'); }
    });
  });
}
/* JSON 区格式化（管理员） */
function cbJsonFmt(){
  var ta = document.getElementById('cb-json');
  try { ta.value = JSON.stringify(JSON.parse(ta.value), null, 1); ta.classList.remove('err'); toast('✅ 已格式化'); }
  catch(e){ ta.classList.add('err'); toast('❌ JSON 语法错误：' + e.message); }
}
/* JSON 区 AI 编写/纠错（任何人可用，管理员可回填） */
function cbJsonAiFix(){
  var ta = document.getElementById('cb-json');
  var txt = ta.value || ta.placeholder || '';
  toast('🤖 AI 检查/编写中…');
  fetch('/api/category', {method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({action:'ai_chat', type:ONT_TYPE, max_tokens:2500,
      system:'你是分类本体元数据助手。用户给你一段字段定义 JSON（数组，每项含 subobjname/subobjcode/datatype/subobjdescription/jsondata/rowtype/disabled）。请：1.检查语法与字段合理性 2.修正错误、补齐必填字段 3.只输出合法 JSON 数组（不要任何解释、不要 markdown 标记）',
      user: txt})
  }).then(function(r){ return r.json(); }).then(function(j){
    if(!j.ok){ toast('❌ ' + (j.error||'AI 失败')); return; }
    var out = (j.content || '').replace(/^```json\s*/,'').replace(/```\s*$/,'').trim();
    if(!out){ toast('⚠️ AI 无返回'); return; }
    var v; try { v = JSON.parse(out); } catch(e){ toast('⚠️ AI 输出非合法 JSON：' + e.message); return; }
    if(!Array.isArray(v)){ toast('⚠️ AI 输出需为数组'); return; }
    if(!IS_ADMIN){ toast('✅ AI 检查完成（' + v.length + ' 项）——管理员可将结果「⬇ 同步表格」应用'); return; }
    ta.value = JSON.stringify(v, null, 1);
    ta.classList.remove('err');
    toast('✅ AI 编写/纠错完成（' + v.length + ' 项）——可「⬇ 同步表格」应用');
  }).catch(function(e){ toast('❌ AI 调用失败：' + e.message); });
}
function cbTableToJson(){
  /* 子表 → JSON：从表格 DOM 实时收集当前值（含未保存修改）→ 填回 textarea */
  var meta = [];
  document.querySelectorAll('.cb-fld-tab').forEach(function(panel){
    panel.querySelectorAll('tbody tr').forEach(function(tr){
      var id = tr.getAttribute('data-fid');
      if(!id) return;
      var f = cbFById(parseInt(id));
      if(!f) return;
      var c2 = tr.querySelector('td:nth-child(2) input');
      var t2 = tr.querySelector('td:nth-child(4) select');
      var d2 = tr.querySelector('td:nth-child(5) input');
      meta.push({sn:f.sort_order, subobjname: c2 ? c2.value : f.field_name, subobjcode:f.field_code,
        datatype: t2 ? t2.value : f.data_type, subobjdescription: d2 ? d2.value : f.description,
        jsondata:jsd(f), rowtype:f.field_group, disabled:f.disabled==1?'Y':'N'});
    });
  });
  if(!meta.length){ var c0 = CATS.filter(function(x){return x.code===curCode;})[0]; if(c0) meta = (c0.fields||[]).map(function(f){ return {sn:f.sort_order, subobjname:f.field_name, subobjcode:f.field_code, datatype:f.data_type, subobjdescription:f.description, jsondata:jsd(f), rowtype:f.field_group, disabled:f.disabled==1?'Y':'N'}; }); }
  document.getElementById('cb-json').value = JSON.stringify(meta, null, 1);
  toast('✅ 已同步到 JSON 区（'+meta.length+' 字段）');
}
/* ═══ 保存/节点 ═══ */
function cbSave(){
  if(!curCode){ toast('先选分类节点'); return; }
  /* ① 保存前自动同步：子表 → JSON 元数据区（保证信息一致） */
  try { cbTableToJson(); } catch(e){}
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
    action:'cat_save', code:curCode,
    name:document.getElementById('p_name').value,
    parent:document.getElementById('p_parent').value,
    order:parseInt(document.getElementById('p_order').value)||0,
    icon:document.getElementById('p_icon').value,
    color:document.getElementById('p_color').value,
    type:document.getElementById('p_type').value,
    org_type:document.getElementById('p_org_type').value,
    status:document.getElementById('p_status').value,
    desc:document.getElementById('p_desc').value
  })}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ loadCats(function(){ cbPick(curCode); renderTree(); }); toast('✅ 已保存'); }
    else toast(j.error||'保存失败');
  });
}
function cbAddChild(){
  cbUi.prompt({title:'新增子分类', value:'ORG_' + Math.random().toString(36).slice(2,6).toUpperCase(), hint:'分类编码：大写字母开头（如 ORG_LOGISTICS）', okText:'下一步'}, function(code){
    if(!code) return;
    cbUi.prompt({title:'子分类名称', value:'新分类模板', hint:'挂载到：' + (curCode || '顶级')}, function(name){
      if(!name) return;
      fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'cat_save', type:ONT_TYPE, code:code.toUpperCase(), name:name, parent:curCode||'', order:999, icon:'fa-folder-o', color:'#67C23A', desc:'', type:'internal', org_type:''})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){ loadCats(function(){ curCode=code.toUpperCase(); cbPick(curCode); renderTree(); }); cbUi.toast('✅ 已新增', 'success'); } else cbUi.toast(j.error||'失败', 'error');
      });
    });
  });
}
/* 节点上移/下移（同父排序） */
function cbMove(code, dir){
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'cat_move', type:ONT_TYPE, code:code, dir:dir})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ loadCats(function(){ renderTree(); if(curCode) cbPick(curCode); }); }
    else cbUi.toast(j.error||'移动失败', 'error');
  });
}
/* 生成业务表单（本体驱动：字段实时来自本体，改本体即改业务表） */
function cbMakeForm(){
  if(!curCode) return;
  var c = CATS.filter(function(x){return x.code===curCode;})[0];
  if(!c) return;
  /* 📤 参数中心发布：选字段子集 + 维护角色（谁维护谁提交） */
  var flds = c.fields || [];
  var groups = {};
  flds.forEach(function(f){ (groups[f.field_group] = groups[f.field_group] || []).push(f); });
  var domOrder = ['TY','RD','PO','QM','MM','PP','SD','FC','BS'];
  var gnames = {TY:'通用',RD:'研发',PO:'采购',QM:'质量',MM:'库存',PP:'生产',SD:'销售',FC:'财务',BS:'系统'};
  var gkeys = domOrder.filter(function(d){ return groups[d]; });
  Object.keys(groups).forEach(function(d){ if(domOrder.indexOf(d) < 0) gkeys.push(d); });
  var body = '<div style="padding:14px 18px">'
    + '<div style="margin-bottom:12px"><label style="font-size:11.5px;color:#444;display:block;margin-bottom:4px">📋 业务表单名称（参数维护单）</label>'
    + '<input id="mf-name" value="' + esc(c.name.replace('模板','') + '参数维护') + '" style="width:100%;padding:7px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12.5px;box-sizing:border-box"></div>'
    + '<div style="margin-bottom:12px"><label style="font-size:11.5px;color:#444;display:block;margin-bottom:4px">🧩 发布字段（只选需要维护的，不选=全部）</label>'
    + '<div style="display:flex;justify-content:space-between;font-size:11px;color:var(--brand2);margin-bottom:6px"><span onclick="mfCheckAll(true)" style="cursor:pointer">✅ 全选</span><span onclick="mfCheckAll(false)" style="cursor:pointer">⬜ 清空</span></div>'
    + '<div style="max-height:230px;overflow:auto;border:1px solid #eee;border-radius:8px;padding:8px 10px">'
    + gkeys.map(function(g){
        var items = groups[g].map(function(f){ return '<label style="display:inline-flex;align-items:center;gap:4px;margin:3px 10px 3px 0;font-size:11.5px;cursor:pointer"><input type="checkbox" class="mf-f" value="' + esc(f.field_code) + '" checked> ' + esc(f.field_name) + '</label>'; }).join('');
        return '<div style="margin-bottom:6px"><b style="font-size:11px;color:' + (g==='TY'?'var(--brand2)':'var(--brand)') + '">' + (gnames[g]||g) + '（' + groups[g].length + '）</b><div>' + items + '</div></div>';
      }).join('')
    + '</div></div>'
    + '<div><label style="font-size:11.5px;color:#444;display:block;margin-bottom:4px">👤 维护角色（勾选谁可在此表单编辑提交；不选=所有登录用户）</label>'
    + '<div style="max-height:120px;overflow:auto;border:1px solid #eee;border-radius:8px;padding:8px 10px">'
    + SYSROLES.map(function(r){ return '<label style="display:inline-flex;align-items:center;gap:4px;margin:3px 10px 3px 0;font-size:11.5px;cursor:pointer"><input type="checkbox" class="mf-r" value="' + esc(r.code) + '"> ' + esc(r.name) + '</label>'; }).join('')
    + '</div><div style="font-size:10.5px;color:var(--warm-gray);margin-top:6px">💡 同一模板可发布多个表单（如：销售域字段→销售专员维护，质量域字段→质检专员维护）</div></div></div>';
  var wrap = document.createElement('div');
  wrap.id = 'mf-modal';
  wrap.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px';
  wrap.innerHTML = '<div style="background:var(--white);border-radius:16px;width:min(760px,94vw);max-height:90vh;display:flex;flex-direction:column;box-shadow:0 20px 60px rgba(0,0,0,.25);overflow:hidden">'
    + '<div style="display:flex;align-items:center;gap:10px;padding:14px 18px;border-bottom:1px solid #eee;background:linear-gradient(135deg,#EFF6FF,#F0FDF4)">'
    + '<b style="flex:1;font-size:14.5px;color:#14532D">📤 参数中心 · 发布业务表单</b>'
    + '<span style="font-size:11px;color:#6B7280">' + esc(c.name) + '（' + esc(c.code) + '）</span>'
    + '<button onclick="document.getElementById(\'mf-modal\').remove()" style="border:1px solid #ddd;background:var(--white);border-radius:8px;padding:3px 10px;cursor:pointer;font-size:12px">✕</button></div>'
    + body
    + '<div style="display:flex;gap:8px;padding:12px 18px;border-top:1px solid #eee">'
    + '<button onclick="mfPublish()" style="flex:1;padding:9px;background:var(--brand2);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:13px">🚀 生成发布</button>'
    + '<button onclick="document.getElementById(\'mf-modal\').remove()" style="flex:1;padding:9px;border:1px solid #ddd;background:var(--white);border-radius:8px;cursor:pointer;font-size:13px">取消</button></div></div>';
  document.body.appendChild(wrap);
}
function mfCheckAll(on){
  document.querySelectorAll('.mf-f').forEach(function(x){ x.checked = !!on; });
}
function mfPublish(){
  var name = document.getElementById('mf-name').value.trim();
  var fields = [...document.querySelectorAll('.mf-f:checked')].map(function(x){ return x.value; });
  var roles = [...document.querySelectorAll('.mf-r:checked')].map(function(x){ return x.value; });
  if(!name){ cbUi.toast('请输入表单名称', 'warn'); return; }
  if(!fields.length){ cbUi.toast('请至少选择一个发布字段', 'warn'); return; }
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'make_form', type:ONT_TYPE, code:curCode, name:name, publish:{fields:fields, roles:roles}})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){
      cbUi.toast('✅ 已发布「' + j.name + '」（' + j.fields + ' 字段' + (j.roles&&j.roles.length ? ' · 维护角色：' + j.roles.join(',') : ' · 全员可维护') + '）', 'success');
      setTimeout(function(){ location.href = '/form.php?f=' + j.code; }, 800);
    }
    else cbUi.toast(j.error||'生成失败', 'error');
  });
}
/* 🔐 节点权限（部门×角色交叉）：类型切换 → 填充下拉 */
function cbPermType(){
  var t = document.getElementById('np-type').value;
  var sel = document.getElementById('np-val');
  var opts = t === 'dept' ? ORGS.map(function(o){ return '<option value="'+o.id+'">🏢 '+esc(o.name)+'（'+esc(o.code)+'）</option>'; })
    : SYSROLES.map(function(r){ return '<option value="'+esc(r.code)+'">👤 '+esc(r.name)+'（'+esc(r.code)+'）</option>'; });
  sel.innerHTML = opts.join('');
}
/* 添加授权（入列表，待保存） */
function cbPermAdd(){
  var t = document.getElementById('np-type').value;
  var v = document.getElementById('np-val').value;
  if(!v){ cbUi.toast('先选择'+ (t==='dept'?'部门':'角色'), 'warn'); return; }
  var list = document.getElementById('np-list');
  if(list.innerHTML.indexOf('未配置 = 全部用户可见') >= 0) list.innerHTML = '';
  if([...list.querySelectorAll('.np-item')].some(function(x){ return x.getAttribute('data-t')===t && x.getAttribute('data-v')===String(v); })){ cbUi.toast('已存在该授权', 'warn'); return; }
  var nm = t==='dept' ? ((ORGS.filter(function(o){return String(o.id)===String(v);})[0]||{}).name || v) : ((SYSROLES.filter(function(r){return r.code===v;})[0]||{}).name || v);
  var div = document.createElement('div');
  div.className = 'np-item'; div.setAttribute('data-t', t); div.setAttribute('data-v', String(v));
  div.style.cssText = 'display:flex;align-items:center;gap:8px;padding:5px 10px;background:#F6F8FA;border:1px solid #eee;border-radius:8px;margin-bottom:6px;font-size:12px';
  div.innerHTML = '<span style="padding:1px 8px;border-radius:6px;font-size:10px;background:'+(t==='dept'?'#E8F1FB':'#FDEBE8')+';color:'+(t==='dept'?'var(--brand2)':'var(--red-2)')+'">'+(t==='dept'?'部门':'角色')+'</span><b style="flex:1">'+esc(nm)+'</b><span style="cursor:pointer;color:var(--red-2)" onclick="this.closest(\'.np-item\').remove()">✕</span>';
  list.appendChild(div);
  cbUi.toast('已加入授权列表 — 点「💾 保存权限」生效', 'info');
}
/* 保存权限（全量覆盖 → 立即生效：非授权用户刷新即看不到节点及子树） */
function cbPermSave(){
  if(!curCode) return;
  var perms = [...document.querySelectorAll('.np-item')].map(function(x){ return {type:x.getAttribute('data-t'), value:x.getAttribute('data-v')}; });
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'node_perm_save', type:ONT_TYPE, category_code:curCode, perms:perms})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ cbUi.toast('✅ 节点权限已保存（' + j.count + ' 条授权）', 'success'); loadCats(function(){ cbPick(curCode); }); }
    else cbUi.toast(j.error||'保存失败', 'error');
  });
}
/* 🤖 本体洞察：AI 分析本体画像 → 总结/问题/建议/预测/计划 五维报告 */
function cbInsight(){
  toast('🔍 收集本体画像…');
  fetch('/api/category?type='+ONT_TYPE+'&insight=1').then(function(r){ return r.json(); }).then(function(j){
    if(!j.ok || !j.insight){ cbUi.toast('获取本体画像失败', 'error'); return; }
    var i = j.insight;
    var o = i.overview || {};
    var head = '🧬 本体洞察 · ' + o.cats + ' 实体 / ' + o.fields + ' 字段 / ' + o.bizForms + ' 业务表单 / ' + o.bizRecords + ' 业务记录 · ' + i.generated_at;
    /* 加载模态 */
    var wrap = document.createElement('div');
    wrap.id = 'insight-modal';
    wrap.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px';
    wrap.innerHTML = '<div style="background:var(--white);border-radius:16px;width:min(860px,96vw);max-height:88vh;display:flex;flex-direction:column;box-shadow:0 20px 60px rgba(0,0,0,.25);overflow:hidden">'
      + '<div style="display:flex;align-items:center;gap:10px;padding:14px 18px;border-bottom:1px solid #eee;background:linear-gradient(135deg,#F5F3FF,#EFF6FF)">'
      + '<b style="flex:1;font-size:14.5px;color:#3B0764">🤖 AI 本体洞察官</b>'
      + '<span style="font-size:11px;color:#6B7280">' + head + '</span>'
      + '<button onclick="document.getElementById(\'insight-modal\').remove()" style="border:1px solid #ddd;background:var(--white);border-radius:8px;padding:3px 10px;cursor:pointer;font-size:12px">✕</button></div>'
      + '<div id="insight-body" style="flex:1;overflow:auto;padding:16px 20px">'
      + '<div id="insight-think" style="text-align:center;padding:36px 0;color:#7C3AED"><div style="font-size:30px;margin-bottom:10px">🧠</div>'
      + '<b id="think-text">AI 正在读取本体画像…</b>'
      + '<div id="think-dots" style="font-size:20px;letter-spacing:3px;margin:6px 0;color:#9CA3AF"><span>·</span><span>·</span><span>·</span></div>'
      + '<div style="font-size:11px;color:var(--warm-gray)">' + o.cats + ' 实体 / ' + o.fields + ' 字段 / ' + o.bizForms + ' 业务表单 · ' + i.generated_at + '</div></div>'
      + '</div></div>';
    document.body.appendChild(wrap);
    /* 思考过程动画：阶段轮换 + 圆点跳动 */
    var thinkSteps = ['🔍 AI 正在读取本体画像…', '🧠 AI 分析实体结构与字段分布…', '⚖️ AI 研判业务域与数据质量…', '📜 AI 追溯审计变更历史…', '✍️ AI 组织五维洞察报告…'];
    var thinkIdx = 0;
    var thinkTimer = setInterval(function(){
      thinkIdx = (thinkIdx + 1) % thinkSteps.length;
      var t = document.getElementById('think-text'); if(t) t.textContent = thinkSteps[thinkIdx];
    }, 2400);
    var dotsTimer = setInterval(function(){
      var ds = document.querySelectorAll('#think-dots span');
      ds.forEach(function(s, idx){ s.style.opacity = idx === (Math.floor(Date.now()/300)%3) ? 1 : 0.25; });
    }, 300);
    window.__thinkStop = function(){ clearInterval(thinkTimer); clearInterval(dotsTimer); };
    /* AI 分析（后端代理：portal 统一网关，模型池路由+降级） */
    fetch('/api/category', {method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({action:'ai_chat', type:ONT_TYPE, max_tokens:3000, system:'你是企业数字员工「本体洞察官」。用户提供分类本体系统的画像 JSON（结构/字段/业务域/实例/业务表单/审计日志）。请按五维输出洞察报告：1.summary=洞察总结（本体现状/规模/结构特点）2.problems=问题缺陷（数据质量/结构/一致性/使用度隐患，务必具体，例如业务域字段分布失衡、命名不规范、残留域代码、实例空缺、孙表多但无业务绑定等）3.suggestions=改善建议（具体可执行、按优先级）4.predictions=分析预测（本体会如何演化/哪些实体将增长/潜在风险）5.plan=下步计划（3-5条，分优先级，呼应建议）。只输出严格 JSON：{"summary":["..."],"problems":["..."],"suggestions":["..."],"predictions":["..."],"plan":["..."]}，不要 markdown 代码块标记、不要任何解释文字。', user: JSON.stringify(i)})
    }).then(function(r){ return r.json(); }).then(function(jj){
      var out = jj.ok ? (jj.content || '') : '';
      var routed = jj.routed || '';
      if(window.__thinkStop) window.__thinkStop();
      if(!jj.ok){ var body = document.getElementById('insight-body'); if(body) body.innerHTML = '<div style="padding:30px;text-align:center;color:var(--red-2)">⚠️ ' + esc(jj.error||'AI 调用失败') + '</div>'; return; }
      out = out.replace(/^```json\s*/,'').replace(/```\s*$/,'').trim();
      var body = document.getElementById('insight-body');
      if(!out){ body.innerHTML = '<div style="padding:30px;text-align:center;color:var(--red-2)">⚠️ AI 无返回（模型可能繁忙，可稍后重试）</div>'; return; }
      var parsed = null; try { parsed = JSON.parse(out); } catch(e){}
      if(parsed && Array.isArray(parsed.summary)){
        var secs = [['📋 洞察总结', parsed.summary || [], '#3B0764'], ['⚠️ 问题缺陷', parsed.problems || [], 'var(--red-2)'], ['💡 改善建议', parsed.suggestions || [], 'var(--brand2)'], ['🔮 分析预测', parsed.predictions || [], 'var(--brand)'], ['🚀 下步计划', parsed.plan || [], '#7C3AED']];
        /* ✍️ 流式打字机：五块逐块出现，每条目逐字打出（数据流式体验） */
        var body2 = body;
        body2.innerHTML = '<div id="insight-type"></div>'
          + '<div style="font-size:10.5px;color:var(--warm-gray);text-align:center;margin:8px 0">🤖 模型：' + esc(routed || '智能路由') + '</div>'
          + '<div style="display:flex;gap:8px;margin-top:6px">'
          + '<button onclick="cbInsight()" style="flex:1;padding:8px;border:1px solid #7C3AED;color:#7C3AED;background:var(--white);border-radius:8px;cursor:pointer;font-size:12.5px">🔄 重新生成</button>'
          + '<button onclick="navigator.clipboard.writeText(JSON.stringify(' + JSON.stringify(parsed) + ',null,1)).then(function(){toast(\'✅ 报告已复制\');})" style="flex:1;padding:8px;border:1px solid var(--brand2);color:var(--brand2);background:var(--white);border-radius:8px;cursor:pointer;font-size:12.5px">📋 复制报告</button></div>';
        var typeBox = document.getElementById('insight-type');
        /* 打字机核心：逐块 → 逐条 → 逐字 */
        var si = 0, li = 0, ci = 0, curLi = null, curText = '';
        var secCard = null, secUl = null;
        function typeStep(){
          if(si >= secs.length) return;
          var sec = secs[si], items = sec[1] || [];
          if(!secCard){
            secCard = document.createElement('div');
            secCard.style.cssText = 'margin-bottom:14px;border:1px solid #eee;border-radius:12px;overflow:hidden;opacity:0;transition:opacity .4s';
            secCard.innerHTML = '<div style="padding:8px 14px;font-size:12.5px;font-weight:600;color:var(--white);background:' + sec[2] + '">' + sec[0] + '<span style="float:right;font-weight:400;font-size:10.5px;opacity:.8">' + items.length + ' 条</span></div>';
            secUl = document.createElement('ul');
            secUl.style.cssText = 'margin:0;padding:10px 14px 10px 30px;font-size:12.5px;color:#374151';
            secCard.appendChild(secUl);
            typeBox.appendChild(secCard);
            setTimeout(function(){ secCard.style.opacity = 1; }, 30);
            if(!items.length){
              var emptyLi = document.createElement('li'); emptyLi.textContent = '（无）';
              emptyLi.style.cssText = 'color:#9CA3AF';
              secUl.appendChild(emptyLi);
              si++; secCard = null; secUl = null;
              setTimeout(typeStep, 350);
              return;
            }
          }
          if(!curLi){
            curLi = document.createElement('li');
            curLi.style.cssText = 'margin-bottom:6px;line-height:1.6';
            secUl.appendChild(curLi);
            curText = String(items[li] || '');
            ci = 0;
          }
          /* 逐字打出（每次 2-3 字符，更像数据流） */
          ci = Math.min(curText.length, ci + 3);
          curLi.textContent = curText.slice(0, ci);
          if(ci >= curText.length){
            li++;
            if(li >= items.length){
              si++; li = 0; secCard = null; secUl = null; curLi = null;
              setTimeout(typeStep, 420);   /* 块间停顿：呼吸感 */
              return;
            }
            curLi = null;
            setTimeout(typeStep, 120);
            return;
          }
          setTimeout(typeStep, 24);
        }
        typeStep();
      } else {
        body.innerHTML = '<div style="white-space:pre-wrap;font-size:12.5px;line-height:1.7;color:#374151">' + esc(out) + '</div>';
      }
    }).catch(function(e){
      var body = document.getElementById('insight-body');
      if(body) body.innerHTML = '<div style="padding:30px;text-align:center;color:var(--red-2)">❌ AI 调用失败：' + esc(e.message) + '</div>';
    });
  }).catch(function(e){ cbUi.toast('❌ 画像获取失败：' + e.message, 'error'); });
}
/* 审计日志（admin） */
function cbLogs(){
  fetch('/api/category?type='+ONT_TYPE+'&logs=1').then(function(r){return r.json();}).then(function(j){
    if(!j.ok || !j.logs){ cbUi.toast('获取日志失败', 'error'); return; }
    var rows = j.logs.map(function(l){ return l.created_at + ' | ' + (l.username||'?') + ' | ' + l.action + ' | ' + l.obj_key + ' | ' + l.detail; });
    cbUi.prompt({title:'📜 本体审计日志（' + j.logs.length + ' 条）', value: rows.join('\n'), multiline:true, okText:'关闭'}, function(){});
  });
}
/* 🔗 品类联动规则管理（2026-08-31 老路：品类即规则 · 产品分类→配方/工艺分类候选 · 智味配方问数/编辑引用） */
function cbLinkRules(){
  if(!IS_ADMIN){ cbUi.toast('仅管理员可维护品类联动规则', 'warn'); return; }
  fetch('/api/category?link_rules=1').then(function(r){return r.json();}).then(function(j){
    if(!j.ok || !j.rules){ cbUi.toast('获取规则失败', 'error'); return; }
    var rules = j.rules;
    var h = '<div style="max-height:420px;overflow-y:auto;border:1px solid #e5e5e5;border-radius:8px">'
      + '<table style="width:100%;border-collapse:collapse;font-size:12px"><thead><tr style="background:#f0faf5;color:#0f6e56">'
      + '<th style="padding:6px 8px;text-align:left">产品分类</th><th style="padding:6px 8px;text-align:left">名称</th>'
      + '<th style="padding:6px 8px;text-align:left">推荐配方分类（优先级）</th><th style="padding:6px 8px;text-align:left">推荐工艺分类（优先级）</th>'
      + '<th style="padding:6px 8px;width:90px">操作</th></tr></thead><tbody>';
    rules.forEach(function(r){
      h += '<tr style="border-bottom:1px solid #f0efec">'
        + '<td style="padding:5px 8px;font-family:monospace;color:#185fa5">' + esc(r.category_code) + '</td>'
        + '<td style="padding:5px 8px">' + esc(r.name || '—') + '</td>'
        + '<td style="padding:5px 8px;font-size:11px">' + (r.formula||[]).map(function(x){return '<span style="display:inline-block;background:#eef7f2;color:#0f6e56;border-radius:8px;padding:1px 6px;margin:1px 2px">'+esc(x)+'</span>';}).join('') + '</td>'
        + '<td style="padding:5px 8px;font-size:11px">' + (r.proc||[]).map(function(x){return '<span style="display:inline-block;background:#e6f1fb;color:#185fa5;border-radius:8px;padding:1px 6px;margin:1px 2px">'+esc(x)+'</span>';}).join('') + '</td>'
        + '<td style="padding:5px 8px"><button class="cb-btn" style="padding:2px 8px" onclick="cbLinkRuleEdit(\'' + r.category_code + '\',\'' + esc(r.name||'') + '\',\'' + (r.formula||[]).join(',') + '\',\'' + (r.proc||[]).join(',') + '\')">✏️</button> '
        + '<button class="cb-btn" style="padding:2px 8px;color:#A32D2D" onclick="cbLinkRuleDel(\'' + r.category_code + '\')">🗑</button></td></tr>';
    });
    if(!rules.length){ h += '<tr><td colspan="5" style="padding:16px;text-align:center;color:#aaa">暂无品类联动规则</td></tr>'; }
    h += '</tbody></table></div>'
      + '<div style="margin-top:10px;font-size:11px;color:#8A877E;line-height:1.7">💡 品类即规则：配方选产品分类后，配方/工艺分类按此联动候选自动带出（优先级顺序）。智味配方问数/编辑引用此规则。</div>';
    var shell = document.createElement('div');
    shell.setAttribute('data-cbui','');
    shell.innerHTML = '<div style="position:relative">'
      + '<button onclick="this.closest(\'[data-cbui]\').remove()" style="position:absolute;right:14px;top:12px;border:none;background:none;font-size:16px;color:#B4B2A9;cursor:pointer">✕</button>'
      + '<h3 style="margin:0 0 10px;font-size:14px">🔗 品类联动规则（' + rules.length + ' 条 · 产品分类 → 配方/工艺分类）</h3>'
      + h
      + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px">'
      + '<button style="padding:6px 16px;border:1px solid #e5e5e5;border-radius:8px;background:#fff;color:#5F5E5A;cursor:pointer;font-size:12px" onclick="cbLinkRuleNew()">➕ 新增规则</button>'
      + '<button data-cbui-cancel style="padding:6px 16px;border:1px solid #e5e5e5;border-radius:8px;background:#fff;color:#5F5E5A;cursor:pointer;font-size:12px">关闭</button></div></div>';
    document.body.appendChild(shell);
    shell.querySelector('[data-cbui-cancel]').onclick = function(){ shell.remove(); };
  });
}
/* 新增规则：输入产品分类编码 + 名称 + 配方/工艺候选（逗号分隔） */
function cbLinkRuleNew(){
  cbUi.prompt({title:'➕ 新增品类联动', value:'CAT_XX_XX', hint:'产品分类编码（须已在产品分类本体中存在）', okText:'下一步'}, function(pc){
    if(pc == null) return;
    pc = String(pc).trim().toUpperCase();
    cbUi.prompt({title:'产品分类名称', value:'', hint:'如：复合调味酱', okText:'下一步'}, function(nm){
      if(nm == null) return;
      cbUi.prompt({title:'推荐配方分类（逗号分隔，优先级顺序）', value:'', hint:'如：FRM_03_04,FRM_03_01', okText:'下一步'}, function(f){
        if(f == null) return;
        cbUi.prompt({title:'推荐工艺分类（逗号分隔，优先级顺序）', value:'', hint:'如：PRC_04_04,PRC_03_01', okText:'保存'}, function(p){
          if(p == null) return;
          cbLinkRuleSave(pc, nm, f, p);
        });
      });
    });
  });
}
/* 编辑规则（参数用 &#39; 避免单引号冲突——直接传数组字符串） */
function cbLinkRuleEdit(pc, name, formula, proc){
  cbUi.prompt({title:'✏️ 编辑品类联动 · ' + pc, value: name, hint:'产品分类名称', okText:'下一步'}, function(nm){
    if(nm == null) return;
    cbUi.prompt({title:'推荐配方分类（逗号分隔）', value: formula, okText:'下一步'}, function(f){
      if(f == null) return;
      cbUi.prompt({title:'推荐工艺分类（逗号分隔）', value: proc, okText:'保存'}, function(p){
        if(p == null) return;
        cbLinkRuleSave(pc, nm, f, p);
      });
    });
  });
}
function cbLinkRuleDel(pc){
  cbUi.confirm({title:'🗑 删除品类联动', msg:'删除「' + pc + '」的品类联动规则？智味将不再按此联动带出配方/工艺分类（回退本地兜底）。', okText:'删除', danger:true}, function(yes){
    if(!yes) return;
    fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'link_rule_del',category_code:pc})})
      .then(function(r){return r.json();}).then(function(j){ if(j.ok){ cbUi.toast('✅ ' + j.msg, 'success'); cbLinkRules(); } else cbUi.toast(j.error||'删除失败', 'error'); });
  });
}
function cbLinkRuleSave(pc, name, formula, proc){
  var fArr = String(formula||'').split(',').map(function(x){return x.trim();}).filter(Boolean);
  var pArr = String(proc||'').split(',').map(function(x){return x.trim();}).filter(Boolean);
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'link_rule_save',category_code:pc,name:name,formula:fArr,proc:pArr})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ cbUi.toast('✅ ' + j.msg, 'success'); cbLinkRules(); } else cbUi.toast(j.error||'保存失败', 'error');
    });
}
/* 删除实体（admin） */
function cbDeleteNode(){
  if(!curCode) return;
  var c = CATS.filter(function(x){return x.code===curCode;})[0];
  var childCnt = CATS.filter(function(x){return x.parent===curCode;}).length;
  cbUi.prompt({title:'🗑 删除实体「' + c.name + '」', value:'', hint:'⚠️ 此操作不可恢复！将删除该实体及全部子表字段（含孙表数据）' + (childCnt ? '。\n还有 ' + childCnt + ' 个子实体挂在其下，将被移到顶级！' : '') + '\n\n请输入大写 OK 确认删除：', okText:'确认删除', cancelText:'取消'}, function(v){
    if(v == null) return;
    if(String(v).trim().toUpperCase() !== 'OK'){ cbUi.toast('❌ 未确认（需输入大写 OK）——已取消删除', 'error'); return; }
    fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'cat_delete', type:ONT_TYPE, code:curCode})}).then(function(r){return r.json();}).then(function(j){
      if(j.ok){ cbUi.toast('✅ 已删除实体', 'success'); curCode=''; loadCats(function(){ if(CATS.length) cbPick(CATS[0].code); renderTree(); }); }
      else cbUi.toast(j.error||'删除失败', 'error');
    });
  });
}
/* 导出本体（全量 JSON 可复制，跨系统复制本体的载体） */
function cbExport(){
  fetch('/api/category?type='+ONT_TYPE+'&export=1').then(function(r){return r.json();}).then(function(j){
    if(j.ok && j.ontology){
      var json = JSON.stringify({version:1, exported_at:j.exported_at, ontology:j.ontology}, null, 1);
      cbUi.jsonEditor({title:'📤 本体导出（' + j.ontology.length + ' 实体）', hint:'全量 JSON（含子表+孙表）。复制保存 → 在其他系统「📥 导入本体」粘贴即可重建。', ai:false, okText:'关闭'}, function(){});
      var ta = document.querySelector('[data-cbui-input]');
      if(ta){ ta.value = json; ta.select(); }
      cbUi.toast('✅ 已导出 ' + j.ontology.length + ' 实体（可复制）', 'success');
    } else cbUi.toast('导出失败', 'error');
  });
}
/* 导入本体（增量合并，code 冲突跳过） */
function cbImport(){
  cbUi.jsonEditor({title:'📥 导入本体', hint:'粘贴「📤 导出本体」的全量 JSON（{version, ontology:[...]}）→ 增量重建：编码已存在的跳过，其余新增。', ai:false, okText:'💾 导入'}, function(txt){
    if(txt == null) return;
    var d; try { d = JSON.parse(txt); } catch(e){ cbUi.toast('❌ JSON 解析失败', 'error'); return; }
    var onto = d.ontology || (Array.isArray(d) ? d : null);
    if(!onto || !Array.isArray(onto)){ cbUi.toast('❌ 需 export 格式（ontology 数组）', 'error'); return; }
    fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'cat_import', type:ONT_TYPE, ontology:onto})}).then(function(r){return r.json();}).then(function(j){
      if(j.ok){ cbUi.toast('✅ 导入 ' + j.categories + ' 实体 / ' + j.fields + ' 字段（跳过 ' + j.skipped + ' 已存在）', 'success'); loadCats(function(){ renderTree(); if(CATS.length) cbPick(CATS[0].code); }); }
      else cbUi.toast(j.error||'导入失败', 'error');
    });
  });
}
function cbCopyNode(){
  if(!curCode) return;
  var c = CATS.filter(function(x){return x.code===curCode;})[0];
  cbUi.prompt({title:'复制实体', value: c.code + '_CP', hint:'复制「' + c.name + '」的全部子表+孙表字段\n默认挂载到本实体后面（排序号 +10）', okText:'开始复制'}, function(code){
    if(!code) return;
    fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'cat_copy', type:ONT_TYPE, source:curCode, new_code:code.toUpperCase(), parent:c.parent})}).then(function(r){return r.json();}).then(function(j){
      if(j.ok){
        cbUi.toast('✅ 已复制实体 ' + j.code + '（' + j.fields + ' 字段含孙表 · 排序 ' + j.order + '）', 'success');
        loadCats(function(){ curCode = j.code; cbPick(j.code); renderTree(); });
      } else cbUi.toast(j.error||'复制失败', 'error');
    });
  });
}
/* ═══ 图标选择器 ═══ */
function cbIconPick(){
  var cur = document.getElementById('p_icon').value;
  var mk = '<div id="ico-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;z-index:99"><div style="background:var(--white);border-radius:14px;padding:16px;width:420px">'
    + '<h3 style="margin:0 0 10px;font-size:13.5px">🎨 选择图标（全系统统一使用）</h3>'
    + '<div class="cb-ico-grid">'+ICONS.map(function(i){ return '<div class="cb-ico-item'+(i[0]===cur?' on':'')+'" title="'+i[0]+'" onclick="cbIconSet(\''+i[0]+'\')"><span style="font-size:16px">'+i[1]+'</span></div>'; }).join('')+'</div>'
    + '<div style="display:flex;justify-content:flex-end;margin-top:10px"><button class="cb-btn" onclick="document.getElementById(\'ico-modal\').remove()">关闭</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend', mk);
}
function cbIconSet(ic){
  document.getElementById('p_icon').value = ic;
  document.getElementById('p_icon_pre').innerHTML = ico(ic);
  document.getElementById('ico-modal').remove();
}
/* ═══ 字段 ═══ */
function cbAddField(){
  var tab = document.querySelector('.cb-tab.on');
  var g = tab ? (tab.getAttribute('data-code')||'TY') : 'TY';
  var gcn = tab ? tab.textContent.replace(/\(\d+\)/,'') : g;
  cbUi.prompt({title:'新增子项字段', value:'新字段', hint:'将增加到业务域：' + g + '（' + gcn + '）', okText:'下一步'}, function(fn){
    if(!fn) return;
    cbUi.prompt({title:'子项ID（小写）', value:'new_field', hint:'数据库字段名，小写字母开头（如 area_manager）', okText:'创建'}, function(fc){
      if(!fc) return;
      fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'field_save', type:ONT_TYPE, category_code:curCode, field_code:fc, field_name:fn, data_type:'text', field_group:g, description:'', sort_order:999})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){ loadCats(function(){ cbPick(curCode); }); cbUi.toast('✅ 已加到「'+gcn+'」域', 'success'); } else cbUi.toast(j.error||'失败', 'error');
      });
    });
  });
}
function cbFieldEdit(id, key, val){
  var c = CATS.filter(function(x){return x.code===curCode;})[0];
  if(!c) return;
  var f = (c.fields||[]).filter(function(x){return x.id===id;})[0];
  if(!f) return;
  var body = {action:'field_save', category_code:curCode, field_code:f.field_code, field_name:f.field_name,
    data_type:f.data_type, description:f.description, field_group:f.field_group, sort_order:f.sort_order,
    is_required:f.is_required, is_unique:f.is_unique, enum_values:[]};
  if(key==='field_name') body.field_name = val;
  if(key==='data_type') body.data_type = val;
  if(key==='description') body.description = val;
  if(key==='jsondata') body.json_config = val;
  if(key==='field_group') body.field_group = val;
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}).then(function(r){return r.json();}).then(function(j){ if(!j.ok) toast(j.error||'保存失败'); });
}
function cbFieldToggle(id, disable){
  /* 停用/启用：不删除，保留数据 */
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'field_toggle', type:ONT_TYPE, id:id, disabled:disable})}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ loadCats(function(){ cbPick(curCode); }); toast(disable?'⏸ 已停用（数据保留）':'✅ 已启用'); } else toast(j.error||'失败');
  });
}
/* ═══ 数据内容编辑器（按类型动态：数组/JSON 弹多行 + AI 检查修正 + 生成 SQL；table 弹孙表）═══ */
function cbFById(id){ var c=CATS.filter(function(x){return x.code===curCode;})[0]; return c ? (c.fields||[]).filter(function(x){return x.id===id;})[0] : null; }
function cbCount(f){ try{ var v=JSON.parse(f.json_config||'[]'); return Array.isArray(v)?v.length:0; }catch(e){ return 0; } }
function cbDataEdit(id){
  var f = cbFById(id); if(!f) return;
  var cur = f.json_config || '';
  var mk = '<div id="data-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:99">'
    + '<div style="background:var(--white);border-radius:14px;padding:18px;width:640px;max-height:92vh;overflow:auto">'
    + '<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><b style="font-size:13.5px">📝 '+esc(f.field_name)+'（'+esc(f.field_code)+'）· 数据内容</b><span style="flex:1"></span>'
    + '<button class="cb-btn" onclick="cbFmt()">{} 格式化</button><button class="cb-btn blue" onclick="cbAiFix()">🤖 AI 检查修正</button><button class="cb-btn warn" onclick="cbGenSql()">🗄 生成 SQL</button></div>'
    + '<div style="font-size:11px;color:var(--sub);margin-bottom:6px">'+(f.data_type==='array'?'💡 数组：每行一个枚举值（下拉选项），一行一个，如：<br>正常运营<br>停产<br>筹建':f.data_type==='json'?'💡 JSON：对象/数组结构，填 JSON 数据':'')+'</div>'
    + '<textarea id="data-ta" class="cb-json-edit" spellcheck="false" style="min-height:220px"></textarea>'
    + '<div id="data-sql" style="display:none;margin-top:8px;background:#F6F8FA;border:1px solid #E5E8EC;border-radius:8px;padding:10px;font-size:11px"><b style="color:var(--brand2)">🗄 生成的 SQL（前端下拉/树可直接使用）：</b><pre id="data-sql-pre" style="white-space:pre-wrap;margin:6px 0 0;font-family:Consolas,monospace;font-size:10.5px;color:#333"></pre></div>'
    + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px"><button class="cb-btn" onclick="document.getElementById(\'data-modal\').remove()">取消</button><button class="cb-btn go" onclick="cbDataSave('+id+')">💾 保存</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend', mk);
  document.getElementById('data-ta').value = cur;
}
function cbFmt(){
  var ta = document.getElementById('data-ta');
  try { var v = JSON.parse(ta.value); ta.value = JSON.stringify(v, null, 2); ta.classList.remove('err'); toast('✅ 已格式化'); }
  catch(e){ ta.classList.add('err'); toast('❌ JSON 语法错误：' + e.message); }
}
function cbAiFix(){
  var ta = document.getElementById('data-ta');
  var txt = ta.value;
  toast('🤖 AI 检查中…');
  fetch('/api/category', {method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({action:'ai_chat', type:ONT_TYPE, max_tokens:2000,
      system:'你是分类本体数据检查助手。用户给你一段 JSON 数据（可能是数组枚举或对象），请：1.检查语法和逻辑错误 2.修正后只输出合法的 JSON（不要任何解释、不要 markdown 代码块标记）',
      user: txt})
  }).then(function(r){ return r.json(); }).then(function(j){
    if(!j.ok){ toast('❌ ' + (j.error||'AI 失败')); return; }
    var out = (j.content || '').replace(/^```json\s*/,'').replace(/```\s*$/,'').trim();
    if(!out) { toast('⚠️ AI 无返回'); return; }
    try { JSON.parse(out); ta.value = out; ta.classList.remove('err'); toast('✅ AI 修正完成'); }
    catch(e){ ta.value = out; toast('⚠️ AI 输出非纯 JSON，已填入（可再格式化）'); }
  }).catch(function(e){ toast('❌ AI 调用失败：' + e.message); });
}
function cbGenSql(){
  var ta = document.getElementById('data-ta');
  var txt = ta.value.trim();
  var sql = '';
  try {
    var v = JSON.parse(txt);
    if (Array.isArray(v)) {
      /* 数组枚举 → SELECT UNION ALL */
      var rows = v.map(function(s,i){ return "  SELECT '" + String(s).replace(/'/g,"''") + "' AS label, '" + String(s).replace(/'/g,"''") + "' AS value" + (i===0?'':'  '); });
      sql = 'SELECT * FROM (\n' + rows.join(' UNION ALL\n') + '\n) t';
    } else if (v && typeof v === 'object') {
      /* 对象 → 键值对 SELECT（value 空/数组时用 label 兜底，保证下拉可用） */
      var rows2 = Object.keys(v).map(function(k,i){
        var val = v[k];
        if (val === null || val === undefined || val === '' || Array.isArray(val) || typeof val === 'object') { val = k; }
        return "  SELECT '" + String(k).replace(/'/g,"''") + "' AS label, '" + String(val).replace(/'/g,"''") + "' AS value";
      });
      sql = 'SELECT * FROM (\n' + rows2.join(' UNION ALL\n') + '\n) t';
    } else { toast('❌ 需为数组或对象'); return; }
  } catch(e){ toast('❌ 请先格式化/修正为合法 JSON'); return; }
  document.getElementById('data-sql').style.display = 'block';
  document.getElementById('data-sql-pre').textContent = sql;
}
function cbDataSave(id){
  var v = document.getElementById('data-ta').value;
  cbFieldEdit(id, 'jsondata', v);
  document.getElementById('data-modal').remove();
  loadCats(function(){ cbPick(curCode); });
  toast('✅ 数据内容已保存');
}
/* table 孙表编辑器（孙项：编码/类型/描述/数据） */
function cbTableEdit(id){
  var f = cbFById(id); if(!f) return;
  var rows = []; try { var v = JSON.parse(f.json_config||'[]'); if(Array.isArray(v)) rows = v; } catch(e){}
  var mk = '<div id="tab-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:99">'
    + '<div style="background:var(--white);border-radius:14px;padding:18px;width:760px;max-height:92vh;overflow:auto">'
    + '<div style="display:flex;align-items:center;gap:8px;margin-bottom:10px"><b style="font-size:13.5px">📋 孙表：'+esc(f.field_name)+'（'+esc(f.field_code)+'）<span style="font-size:11px;color:var(--sub)">子表内容 = 详细表信息：编码/类型/描述/数据</span></b><span style="flex:1"></span>'
    + '<button class="cb-btn go" onclick="cbTabRowAdd()">＋ 行</button></div>'
    + '<table class="cb-table" style="table-layout:auto"><thead><tr><th style="width:40px">#</th><th style="width:130px">编码</th><th style="width:90px">类型</th><th>描述</th><th>数据</th><th style="width:36px"></th></tr></thead><tbody id="tab-tbody">'
    + rows.map(function(r,i){ return cbTabRowHtml(r, i); }).join('')
    + '</tbody></table>'
    + '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px"><button class="cb-btn" onclick="document.getElementById(\'tab-modal\').remove()">取消</button><button class="cb-btn go" onclick="cbTabSave('+id+')">💾 保存孙表</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend', mk);
}
function cbTabRowHtml(r, i){
  return '<tr>'
    + '<td>'+(i+1)+'</td>'
    + '<td><input data-k="code" value="'+esc(r.code||'')+'" style="font-family:Consolas,monospace;font-size:10.5px"></td>'
    + '<td><select data-k="type">'+['text','array','json','table'].map(function(t){return '<option'+(r.type===t?' selected':'')+'>'+t+'</option>';}).join('')+'</select></td>'
    + '<td><input data-k="desc" value="'+esc(r.desc||'')+'"></td>'
    + '<td><input data-k="data" value="'+esc(r.data||'')+'"></td>'
    + '<td><button class="del" onclick="this.closest(\'tr\').remove()">✕</button></td></tr>';
}
function cbTabRowAdd(){
  document.getElementById('tab-tbody').insertAdjacentHTML('beforeend', cbTabRowHtml({code:'',type:'text',desc:'',data:''}, document.querySelectorAll('#tab-tbody tr').length));
}
function cbTabSave(id){
  var rows = [...document.querySelectorAll('#tab-tbody tr')].map(function(tr, i){
    return {code: tr.querySelector('[data-k=code]').value, type: tr.querySelector('[data-k=type]').value, desc: tr.querySelector('[data-k=desc]').value, data: tr.querySelector('[data-k=data]').value};
  });
  cbFieldEdit(id, 'jsondata', JSON.stringify(rows, null, 1));
  document.getElementById('tab-modal').remove();
  loadCats(function(){ cbPick(curCode); });
  toast('✅ 孙表已保存（' + rows.length + ' 行）');
}
function cbJsonImport(){
  cbUi.jsonEditor({
    title: '📥 JSON 导入（多行）',
    hint: '粘贴 JSON 数组，每行一项字段定义（subobjname/subobjcode/datatype/subobjdescription/jsondata/rowtype）。\n按 rowtype 落到对应业务域，已有字段自动跳过。',
    aiSystem: '你是分类本体字段定义助手。检查并修正字段定义 JSON 数组（每项含 subobjname/subobjcode/datatype/subobjdescription/rowtype），补齐缺失必填项，只输出合法 JSON 数组',
    okText: '💾 导入'
  }, function(txt){
    if(txt == null) return;
    var rows; try { rows = JSON.parse(txt); } catch(e){ cbUi.toast('❌ JSON 解析失败：' + e.message, 'error'); return; }
    if(!Array.isArray(rows)){ cbUi.toast('❌ 需为数组', 'error'); return; }
    fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'json_import', type:ONT_TYPE, category_code:curCode, rows:rows})}).then(function(r){return r.json();}).then(function(j){
      if(j.ok){ loadCats(function(){ cbPick(curCode); }); cbUi.toast('✅ 导入 ' + (j.imported||0) + ' 字段', 'success'); } else cbUi.toast(j.error||'失败', 'error');
    });
  });
}
/* ═══ 实例 ═══ */
function cbAddInstance(){
  if(!curCode) return;
  var c = CATS.filter(function(x){return x.code===curCode;})[0];
  cbUi.prompt({title:'创建实例（模板→具体组织）', value: curCode.toLowerCase().replace('org_','') + '-01', hint:'基于模板「' + c.name + '」创建，字段继承模板定义', okText:'下一步'}, function(code){
    if(!code) return;
    cbUi.prompt({title:'实例名称', value: '新' + c.name.replace('模板',''), okText:'创建'}, function(name){
      if(!name) return;
      fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'inst_save', type:ONT_TYPE, category_code:curCode, inst_code:code.toUpperCase(), inst_name:name, parent_id:0, inst_path:c.name+' › '+name, field_values:{}})}).then(function(r){return r.json();}).then(function(j){
        if(j.ok){
          loadCats(function(){ cbPick(curCode); });
          /* 建实例后直接跳属性录入（返回 id） */
          var it = null;
          CATS.forEach(function(x){ if(x.code===curCode) (x.instances||[]).forEach(function(i){ if(i.inst_code===code.toUpperCase()) it=i; }); });
          if(it){ location.href = '/category-instance.php?id=' + it.id; }
          else cbUi.toast('✅ 实例已建', 'success');
        } else cbUi.toast(j.error||'失败', 'error');
      });
    });
  });
}
/* 按钮权限初始化：admin 才显示实体操作 */
if(IS_ADMIN){ ['btn-save-node','btn-copy-node','btn-add-child','btn-export','btn-import','btn-del-node','btn-logs','btn-make-form'].forEach(function(id){ var b=document.getElementById(id); if(b) b.style.display=''; }); }
loadCats(function(){ renderTree(); if(CATS.length) cbPick(CATS[0].code); });
</script>
</body>
</html>
