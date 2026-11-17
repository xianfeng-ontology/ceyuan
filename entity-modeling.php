<?php
/**
 * entity-modeling.php — 表单实体建模（颜如栅 · 2026-09-15 · EM 线落码）
 * ===========================================================================
 * 定位（老路定调）：表单中心三件套之二 —— ①表单设计器 ②**表单实体建模** ③对应流程
 * 职责（老路原话）：「**增加修改字段都在表单实体建模中**（有**主表唯一，子表可多个**），
 *                   **可以单独的设置权限（表单和字段）**」
 *
 * 布局（承本席记忆 #602「主区布局·选中实体详情卡+流程条+操作区·禁主区重复列表」）：
 *   顶栏 40px 三段式（左 返回+标题 / 中 三型页签 / 右 刷新+新建）
 *   左栏四序：搜索 → ＋新建 → **三型筛选** → 实体列表
 *   主区：选中实体的「详情卡 + 字段表 + 操作区」
 *
 * 规范（B.2 APP v2）：
 *   · 顶栏 40px 三段式 ✓ ｜ 引用链 app-frame→app-modal→center-common→页面专属→smart-entry ✓
 *   · 令牌：禁裸 hex（用 var(--brand) 等）✓ ｜ 弹窗走 AppModal 五档 ✓
 * 纪律：本页**只读展示 + 调 API**；**写操作全部走服务端写闸**（不在此页复制白名单 —— EM-05 F3）
 */
declare(strict_types=1);
/* ⚠️🔴 **必须自己 session_start()**（颜如栅 2026-09-15 · L5 实测发现）
   根因：本页是**独立入口**（不经 `index.php` 的 `session_start()`）
     ⇒ 少了此行 ⇒ `$_SESSION` 恒为空 ⇒ **无脑跳 /login**（实测：API 200 但页面 opaqueredirect）。
   参照：`master-fields.php` L4 也是自己 `session_start()`（**独立入口的既有范式**）。 */
session_start();
/* ⚠️ 显式声明 charset（承 master-fields.php L38 既有范式）
   —— 仅有 `<meta charset>` 时，个别渲染路径（首字节缓冲/代理）仍可能按 Latin-1 解析 ⇒ **中文出方块**（实测）。 */
header('Content-Type: text/html; charset=utf-8');
require_once __DIR__ . '/core/Database.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
/* 🔒 设计态准入闸（B-1 第2层页面准入 · 填无漏 2026-09-16 · 平台底座能力 B.10.8） */
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('表单实体建模');
$isAdmin = (bool) array_intersect(['admin', 'developer'], (array) ($me['roles'] ?? [$me['role'] ?? '']));
$assetV = fn(string $p): string => (string) (@filemtime(__DIR__ . '/' . $p) ?: '1');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>🧬 表单实体建模 · 策元</title>
<!-- 引用链（B.2 v2 第23篇 L513-514 硬契约）：app-frame → app-modal → center-common → 页面专属 → smart-entry -->
<link rel="stylesheet" href="/assets/app-frame.css?v=<?= $assetV('assets/app-frame.css') ?>">
<link rel="stylesheet" href="/assets/app-modal.css?v=<?= $assetV('assets/app-modal.css') ?>">
<link rel="stylesheet" href="/assets/center-common.css?v=<?= $assetV('assets/center-common.css') ?>">
<link rel="stylesheet" href="/assets/css/controls.css?v=<?= $assetV('assets/css/controls.css') ?>">
<link rel="stylesheet" href="/assets/entity-modeling.css?v=<?= $assetV('assets/entity-modeling.css') ?>">
<script src="/assets/toast.js?v=<?= $assetV('assets/toast.js') ?>"></script>
<script src="/assets/js/app-modal.js?v=<?= $assetV('assets/js/app-modal.js') ?>"></script>
</head>
<body data-user="<?= htmlspecialchars((string) ($me['username'] ?? ''), ENT_QUOTES) ?>">

<!-- ─────────── 顶栏 40px 三段式（左返回/中页签/右动作）─────────── -->
<div class="em-top">
  <div class="em-top-l">
    <a class="em-back" href="/sysconfig?app=form">‹ 表单中心</a>
    <span class="em-title">🧬 表单实体建模</span>
    <span class="em-badge">三段式 · 与设计器/流程平级</span>
  </div>
  <div class="em-top-c">
    <span class="em-tabs" id="em-kind-tabs"></span>
  </div>
  <div class="em-top-r">
    <span class="em-stat" id="em-stat">⏳ 加载中…</span>
    <button class="em-btn" onclick="emReload()" title="重新加载">↻ 刷新</button>
  </div>
</div>

<!-- ─────────── 主体：左栏实体列表 + 主区详情 ─────────── -->
<div class="em-wrap">
  <aside class="em-left">
    <div class="em-search"><input id="em-q" placeholder="🔍 搜索实体名 / 代号…" oninput="emFilter()"></div>
    <div class="em-leftstat" id="em-leftstat"></div>
    <div class="em-list" id="em-list"><div class="em-empty">⏳ 加载中…</div></div>
  </aside>

  <main class="em-main" id="em-main">
    <div class="em-placeholder">
      <div class="em-ph-icon">🧬</div>
      <div class="em-ph-t">从左侧选择一个实体</div>
      <div class="em-ph-d">实体分三型 —— <b>主数据</b>（受保护）／<b>业务</b>（按域分权）／<b>管理</b>（自定义审批）。<br>
        类型决定它的<b>流程模式</b>、<b>权限模型</b>与<b>字段可改性</b>。</div>
    </div>
  </main>
</div>

<script>
var EM = { meta:null, groups:{}, counts:{}, cur:null, detail:null, perms:{}, permMeta:null, subs:[], formsOfEnt:[], subRec:null, kindFilter:'master', q:'' };

/* ═══════════ 工具 ═══════════ */
function emEsc(s){ return String(s==null?'':s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function emFetch(url, opt){
  return fetch(url, opt).then(function(r){ return r.json().then(function(j){ return {http:r.status, j:j}; }); });
}

/* ═══════════ 加载 ═══════════ */
function emReload(){
  document.getElementById('em-stat').textContent = '⏳ 加载中…';
  Promise.all([ emFetch('/api/entity-modeling/meta'), emFetch('/api/entity-modeling/list') ])
  .then(function(res){
    var m = res[0], l = res[1];
    if(!m.j.ok){ emFail('元数据', m.j.error); return; }
    if(!l.j.ok){ emFail('实体清单', l.j.error); return; }
    EM.meta = m.j; EM.groups = l.j.groups; EM.counts = l.j.counts;
    renderTabs(); emFilter();
    document.getElementById('em-stat').textContent =
      '共 ' + l.j.total + ' 个实体 ｜ ' + (m.j.can_write ? '✅ 可维护' : '🔒 只读（需管理员）');
  }).catch(function(e){ emFail('加载', e.message); });
}
function emFail(what, why){
  document.getElementById('em-stat').textContent = '❌ ' + what + '失败';
  if(window.toast){ toast(what + '失败：' + (why||'未知')); }
}

/* ═══════════ 三型页签（顶栏中段）═══════════ */
function renderTabs(){
  var ks = EM.meta.kinds;
  var order = ['master','biz','mgr','unknown'];
  var h = '';
  order.forEach(function(k){
    var s = ks[k]; if(!s) return;
    var n = (EM.counts[k]||0);
    h += '<button class="em-tab' + (EM.kindFilter===k?' on':'') + '" data-k="' + k + '" onclick="emSetKind(\'' + k + '\')" title="' + emEsc(s.desc) + '">'
       + s.icon + ' ' + emEsc(s.label) + ' <i>' + n + '</i></button>';
  });
  document.getElementById('em-kind-tabs').innerHTML = h;
}
function emSetKind(k){ EM.kindFilter = k; renderTabs(); emFilter(); }

/* ═══════════ 左栏列表（含三型差异化底色）═══════════ */
function emFilter(){
  var all = EM.groups[EM.kindFilter] || [];
  var q = EM.q.toLowerCase();
  var rows = all.filter(function(e){
    if(!q) return true;
    return (e.ent_key||'').toLowerCase().indexOf(q) >= 0 || (e.ent_name||'').toLowerCase().indexOf(q) >= 0;
  });
  var spec = EM.meta.kinds[EM.kindFilter] || {};
  document.getElementById('em-leftstat').innerHTML =
    spec.icon + ' <b>' + emEsc(spec.label) + '</b> · ' + rows.length + ' 个' +
    '<div class="em-spec-line">' + emEsc(spec.flow) + '</div>';
  var h = '';
  if(!rows.length){
    h = '<div class="em-empty">' + spec.icon + ' 该型下暂无实体' +
        (EM.kindFilter==='unknown' ? '<br><span class="em-dim">（从三轨收口而来，待确认类型）</span>' : '') + '</div>';
  } else {
    rows.forEach(function(e){
      h += '<div class="em-item' + (EM.cur==e.id?' on':'') + '" onclick="emOpen(' + e.id + ')">'
         +   '<div class="em-item-t">' + emEsc(e.ent_name || e.ent_key) + '</div>'
         +   '<div class="em-item-s">' + emEsc(e.ent_key) + ' · ' + e.field_count + ' 字段'
         +     '<span class="em-track em-track-' + emEsc(e.track) + '">' + emEsc(e.track) + '</span></div>'
         + '</div>';
    });
  }
  document.getElementById('em-list').innerHTML = h;
  document.getElementById('em-q').value = EM.q;
}
document.getElementById('em-q').addEventListener('input', function(){ EM.q = this.value; emFilter(); });

/* ═══════════ 主区：详情卡 + 字段表 + 操作区 ═══════════ */
function emOpen(id){
  EM.cur = id;
  emFilter();
  emFetch('/api/entity-modeling/detail?id=' + id).then(function(r){
    if(!r.j.ok){ emFail('详情', r.j.error); return; }
    EM.detail = r.j;
    /* 🆕 二期：并行取字段权限态（含 unconfigured）—— 取不到不影响主流程 */
    var dom = (r.j.entity && r.j.entity.biz_domain) ? r.j.entity.biz_domain : '';
    fetch('/api/entity-modeling/perms?id=' + id + (dom ? '&domain=' + encodeURIComponent(dom) : ''), {credentials:'same-origin'})
      .then(function(x){ return x.json(); }).then(function(p){ EM.perms = p.perms || {}; EM.permMeta = p; renderMain(r.j); })
      .catch(function(){ EM.perms = {}; renderMain(r.j); });
    /* 🆕 三期：并行取子表（含主外键声明）*/
    fetch('/api/entity-modeling/subtables?id=' + id, {credentials:'same-origin'})
      .then(function(x){ return x.json(); }).then(function(s){ EM.subs = s.subtables || []; EM.formsOfEnt = s.forms || []; EM.subRec = s.recommend || null; renderMain(r.j); })
      .catch(function(){ EM.subs = []; renderMain(r.j); });
    renderMain(r.j);
  }).catch(function(e){ emFail('详情', e.message); });
}

function renderMain(d){
  var e = d.entity, ks = d.kind_spec || {}, cw = d.can_write;
  var h = '';

  /* ① 详情卡 */
  h += '<div class="em-card">'
    +  '<div class="em-card-h">'
    +    '<span class="em-kind-chip em-kind-' + emEsc(e.ent_kind) + '">' + (ks.icon||'') + ' ' + emEsc(e.kind_label) + '</span>'
    +    '<b class="em-card-t">' + emEsc(e.ent_name || e.ent_key) + '</b>'
    +    '<code class="em-card-k">' + emEsc(e.ent_key) + '</code>'
    +    '<span class="em-grow"></span>'
    +    (cw ? '<span class="em-lock em-ok">✅ 可维护</span>' : '<span class="em-lock em-no" title="' + emEsc(d.write_reason||'') + '">🔒 ' + emEsc(d.write_reason||'只读') + '</span>')
    +  '</div>'
    +  '<div class="em-card-b">'
    +    '<div class="em-kv"><span>所在轨</span><b>' + emEsc(e.track) + '</b></div>'
    +    '<div class="em-kv"><span>轨内键</span><code>' + emEsc(e.track_key) + '</code></div>'
    +    '<div class="em-kv"><span>字段数</span><b>' + e.field_count + '</b></div>'
    +    '<div class="em-kv"><span>保护等级</span><b>' + (parseInt(e.protect_level,10)===1 ? '🔒 受保护' : '普通') + '</b></div>'
    +  '</div>';

  /* ② 类型说明条（三型差异 —— 让"类型意味着什么"一眼可见）*/
  h += '<div class="em-flowspec em-fs-' + emEsc(e.ent_kind) + '">'
    +  '<div class="em-fs-row"><span>流程模式</span><b>' + emEsc(ks.flow||'—') + '</b><em>' + emEsc(ks.flow_setter||'') + '</em></div>'
    +  '<div class="em-fs-row"><span>权限模型</span><b>' + emEsc(ks.who||'—') + '</b></div>'
    +  '<div class="em-fs-row"><span>字段可改性</span><b>' + emEsc(ks.field_editable||'—') + '</b></div>'
    +  '<div class="em-fs-desc">' + emEsc(ks.desc||'') + '</div>'
    + '</div>';

  /* 🆕 二期 · 业务域（**仅业务型有意义**；老路：「业务（定义业务域，业务域角色：起草-提交-复核-核定，可一人兼多）」）
     ★ 底座复用 `domain_role_tpl`（32 行 = 8 域 × 4 级），**不新造域**（EM-01 §8.3 红线③） */
  if(e.ent_kind === 'biz' || e.ent_kind === 'unknown'){
    var dom = e.biz_domain || '';
    h += '<div class="em-domain">'
      +   '<div class="em-domain-h"><b>🗺 业务域</b>'
      +     (dom ? '<span class="em-kind-chip em-kind-biz">' + emEsc(dom) + '</span>' : '<span class="em-dim">未指定</span>')
      +     (cw ? '<span class="em-grow"></span><select id="em-dom-sel" class="em-domsel" onchange="emSetDomain(this.value)">'
            + '<option value="">— 选择业务域 —</option>'
            + Object.keys(EM.meta.biz_domains||{}).map(function(k){ return '<option value="' + emEsc(k) + '"' + (k===dom?' selected':'') + '>' + emEsc(k) + '</option>'; }).join('')
            + '</select>' : '')
      +   '</div>';
    if(dom && EM.permMeta && (EM.permMeta.domain_roles||[]).length){
      h += '<div class="em-domain-roles">';
      (EM.permMeta.domain_roles||[]).forEach(function(r){
        var on = (EM.permMeta.my_actions||[]).filter(function(a){ return (r.actions||[]).indexOf(a) >= 0; }).length > 0;
        h += '<span class="em-dr' + (on?' on':'') + '" title="业务域角色：' + emEsc(r.action_raw) + '">'
          +   '<b>' + emEsc(r.level_name) + '</b> <em>' + (r.actions||[]).join('/') + '</em></span>';
      });
      h += '</div>'
        +  '<div class="em-dim" style="font-size:10.5px;margin-top:5px">'
        +    '🔵 高亮 = 我（' + (EM.meta.can_write ? '管理员' : '当前用户') + '）在该域可执行的动作：'
        +    ((EM.permMeta.my_actions||[]).length ? emEsc(EM.permMeta.my_actions.join('、')) : '<b>无</b>')
        +  '</div>';
    } else if(!dom){
      h += '<div class="em-dim" style="font-size:11px">指定业务域后，将按 <b>域 + 角色</b> 分权（起草／提交／复核／核定；同一人可兼多角色）。</div>';
    } else {
      h += '<div class="em-dim" style="font-size:11px">该域角色模板待加载…</div>';
    }
    h += '</div>';
  }

  /* ③ 类型确认（未确认时最显眼）*/
  if(e.ent_kind === 'unknown'){
    h += '<div class="em-alert">'
      +  '<b>❓ 该实体类型尚未确认</b> —— 确认前：<i>流程/权限/保护等级均不生效</i>，且<b>非管理员不可改字段</b>。'
      +  (cw ? '<div class="em-alert-a" id="em-kindact">'
            +   '<button class="em-btn em-btn-p" onclick="emSetKindOf(' + e.id + ',\'master\')">🔒 设为「主数据」</button>'
            +   '<button class="em-btn em-btn-b" onclick="emSetKindOf(' + e.id + ',\'biz\')">🧾 设为「业务」</button>'
            +   '<button class="em-btn em-btn-g" onclick="emSetKindOf(' + e.id + ',\'mgr\')">📋 设为「管理」</button>'
            + '</div>' : '<div class="em-alert-a em-dim">需管理员确认类型</div>')
      + '</div>';
  }

  /* ④ 字段表（三必有：字段名 / 显示名 / 类型 / 长度 / 必填 / 操作）*/
  h += '<div class="em-sec">'
    +  '<div class="em-sec-h"><b>📇 字段清单</b><span class="em-dim">' + d.fields.length + ' 个 · 真源 = ' + emEsc(e.track) + ' 轨</span>'
    +    '<span class="em-grow"></span>'
    +    (cw ? '<button class="em-btn em-btn-p" onclick="emAddField()">＋ 新增字段</button>' : '')
    +  '</div>';
  if(!d.fields.length){
    h += '<div class="em-empty">该实体暂无字段' + (cw ? ' —— 点「＋ 新增字段」开始定义' : '') + '</div>';
  } else {
    h += '<table class="em-tbl"><thead><tr>'
      +  '<th>字段名</th><th>显示名</th><th>类型</th><th>长度</th><th>必填</th><th>字段权限</th>' + (cw ? '<th style="width:120px">操作</th>' : '')
      +  '</tr></thead><tbody>';
    d.fields.forEach(function(f){
      var pm = (EM.perms && EM.perms[f.name]) ? EM.perms[f.name] : null;
      /* 🔴 P-3：字段权限态 —— **unconfigured 显示为"空心灰点 + ⚠未配置"**
         （EM-05 F2：现原语无此态 ⇒ "没设防"与"已允许"长得一样 ⇒ 安全误判；本版补上） */
      var permCell;
      if(!pm){
        permCell = '<span class="em-dim">—</span>';
      } else if(pm.mode === 'unconfigured'){
        /* 🔴 P-3：**未配置必须可点开配置**（把"看见没设防"变成"能立刻设防"）—— EM-04 §4.5
           ⚠️ L5 实测修正（颜如栅 2026-09-15）：区分「库里没配过」与「配了但不对我命中」——
             实测踩到：管理员配了规则给 clerk 而自己是 admin ⇒ 仍显示 unconfigured
             ⇒ 他会误以为"没配成功"（**体验缺陷**）。
             ⇒ 用 `has_any_rule` 分两种显示：「○ 未配置」vs「◐ 已配（不含我）」。 */
        if(pm.has_any_rule){
          permCell = '<span class="em-perm em-perm-other' + (cw?' em-perm-click':'') + '"'
            + (cw ? ' onclick="emPermEdit(\'' + emEsc(f.name) + '\')" title="已配规则，但当前用户不在适用角色内 —— 点击查看/修改"' : ' title="已配规则但不适用当前用户"')
            + '>◐ 已配（不含我）</span>';
        } else {
          permCell = '<span class="em-perm em-perm-un' + (cw?' em-perm-click':'') + '"'
            + (cw ? ' onclick="emPermEdit(\'' + emEsc(f.name) + '\')" title="点击配置该字段权限"' : ' title="尚未配置字段权限 —— 运行期按默认(可写)走"')
            + '>○ 未配置</span>';
        }
      } else {
        var map = { write:'✏ 可写', read:'👁 只读', mask:'••• 掩码', hidden:'🚫 隐藏' };
        permCell = '<span class="em-perm em-perm-' + pm.mode + (cw?' em-perm-click':'') + '"'
          + (cw ? ' onclick="emPermEdit(\'' + emEsc(f.name) + '\')" title="点击修改该字段权限"' : '')
          + '>' + (map[pm.mode] || pm.mode) + '</span>';
      }
      h += '<tr>'
        +  '<td><code>' + emEsc(f.name) + '</code></td>'
        +  '<td>' + emEsc(f.label) + '</td>'
        +  '<td><span class="em-type">' + emEsc(f.type) + '</span></td>'
        +  '<td>' + (f.len ? emEsc(f.len) : '<span class="em-dim">不限</span>') + '</td>'
        +  '<td>' + (f.required ? '<span class="em-req">必填</span>' : '<span class="em-dim">—</span>') + '</td>'
        +  '<td>' + permCell + '</td>'
        +  (cw ? '<td><button class="em-mini" onclick="emEditField(' + f.id + ')">改</button>'
               +  '<button class="em-mini em-mini-d" onclick="emDelField(' + f.id + ',\'' + emEsc(f.name) + '\')">删</button></td>' : '')
        +  '</tr>';
    });
    h += '</tbody></table>';
  }
  h += '</div>';

  /* 🆕 三期 · 子表主外键（老路：「有**主表唯一，子表可多个**」）
     ★★ **关联机制必须说明白**（老路令：「**(a)，要把机制说明白，是通过 json 还是 table**。关联子表。
        一般情况下**主数据用 json 问题不大**。数据定死后不怎么增长，
        但是**业务数据可能几十上百条子表行，就需要用 table**。」）
     ⇒ 每条子表**显式标注**：走 **JSON 内嵌**（存 `_subs.<key>`，无外键，靠同一记录）还是
       **独立表**（`parent_id` → 主记录 id，**真外键**），**并按实体类型给推荐 + 理由**。 */
  if(EM.subs && EM.subs.length){
    var rec = EM.subRec || null;
    h += '<div class="em-sec">'
      +  '<div class="em-sec-h"><b>📑 子表（' + EM.subs.length + '）</b>'
      +    '<span class="em-dim">结构真源 = form_defs.sub_tables</span></div>';
    /* 推荐条（按老路口径）*/
    if(rec && rec.rec !== '?'){
      h += '<div class="em-mech-tip em-mech-' + (rec.level==='warn'?'warn':'ok') + '">'
        +   '<b>' + (rec.rec==='table' ? '🟢' : '🔵') + ' ' + emEsc(rec.title) + '</b>'
        +   '<div class="em-mech-why">' + emEsc(rec.why) + '</div>'
        + '</div>';
    } else if(rec){
      h += '<div class="em-mech-tip em-mech-info"><b>❓ ' + emEsc(rec.title) + '</b>'
        +  '<div class="em-mech-why">' + emEsc(rec.why) + '</div></div>';
    }
    EM.subs.forEach(function(s, i){
      var isTable = s.mechanism === 'table';
      var recWant = rec ? rec.rec : '?';
      var mismatch = (recWant === 'table' && !isTable) || (recWant === 'json' && isTable);
      h += '<div class="em-sub">'
        +   '<div class="em-sub-h">'
        +     '<b>' + emEsc(s.sub_name) + '</b>'
        +     '<code class="em-dim">' + emEsc(s.sub_key) + '</code>'
        +     '<span class="em-dim">· ' + s.cols + ' 列 · 表单「' + emEsc(s.form_name) + '」</span>'
        +     '<span class="em-grow"></span>'
        /* ★ 机制徽标（本版核心）*/
        +     (isTable
              ? '<span class="em-mech em-mech-table" title="独立表 + parent_id 外键">🗄 独立表</span>'
              : '<span class="em-mech em-mech-json" title="嵌在主记录的 _subs 里，无外键">🧩 JSON 内嵌</span>')
        +     (mismatch ? '<span class="em-mech em-mech-mis" title="与当前实体类型的推荐不一致">⚠ 与推荐不符</span>' : '')
        +     (cw ? '<button class="em-mini" onclick="emSubEdit(' + i + ')">' + (s.declared ? '改关联' : '声明关联') + '</button>' : '')
        +     (cw && s.declared ? '<button class="em-mini em-mini-d" onclick="emSubClear(' + i + ')">清</button>' : '')
        +   '</div>'
        /* ★ 关联说明（讲明白"靠什么关联"）*/
        +   '<div class="em-rel">'
        +     (isTable
              ? '🔗 <b>关联方式</b>：独立表 <code>' + emEsc(s.table_name || '(未命名)') + '</code>'
                + ' ← <code>parent_id</code> = 主记录 <code>generic_records.id</code>（<b>真外键</b>）'
                + (s.table_exists === false ? ' <span class="em-mech em-mech-mis">表尚未建立（首次保存时自动建）</span>' : '')
                + (s.table_row_count ? ' <span class="em-dim">· 现 ' + s.table_row_count + ' 行</span>' : '')
              : '🔗 <b>关联方式</b>：子表行嵌在主记录 JSON 里 —— <code>data_json → <b>' + emEsc(s.json_path) + '</b></code>'
                + '（<b>无外键</b>，靠"同一条记录"关联）')
        +   '</div>'
        /* 主外键声明（仅 table 机制下才有意义）*/
        +   '<div class="em-rel ' + (isTable ? '' : 'em-dim') + '">'
        +     (s.declared
              ? '🔑 <b>主外键声明</b>：<code>' + emEsc(s.fk) + '</code> → 本实体 <code>' + emEsc(s.ref) + '</code>'
              : (isTable
                  ? '🔑 <b>主外键声明</b>：<span class="em-perm em-perm-un">○ 未声明</span>（可选 —— 平台已用 <code>parent_id</code> 兜底关联）'
                  : '🔑 <b>主外键声明</b>：<span class="em-dim">JSON 机制无需外键</span>'))
        +   '</div>'
        +   '<div class="em-sub-cols">'
        +     (s.cols_list||[]).map(function(c){ return '<span class="em-col">' + emEsc(c.label||c.field) + (c.required?' <i>*</i>':'') + '</span>'; }).join('')
        +   '</div>'
        + '</div>';
    });
    h += '<div class="em-dim em-note">'
      +  '🧩 <b>JSON 内嵌</b>：子表行存在主记录的 <code>_subs.&lt;键&gt;</code> 里 —— <b>适合行数少、定死不变的</b>（主数据）。<br>'
      +  '🗄 <b>独立表</b>：子表独占一张表，用 <code>parent_id</code> 指回主记录 —— <b>适合几十上百行</b>（业务数据：采购明细、会计分录）。<br>'
      +  '📌 <b>主表唯一</b>（每个子表一组关联）·<b>子表可多个</b>。切换机制：在设计器里给子表控件配 <code>table</code> 属性。</div>'
      + '</div>';
  }

  /* ⑤ 操作区（颜如栅 2026-09-15 · 老路实测报）：
        原实现直接 `form-designer.php?code=<ent_key>` —— 但 **ent_key 是"实体键"不是"表单代号"**
        （实测 `form_defs.entity == entity_def.ent_key`，且**一对多**，例 `custom_form_52` ⇒ 3 张表单）
        ⇒ 跳过去必报「表单不存在」。
        **正解**：先按实体列出其名下表单 —— 0 张 ⇒ 提示；1 张 ⇒ 直达；多张 ⇒ 列出让用户选。 */
  var forms = d.forms || [];
  h += '<div class="em-sec">'
    +  '<div class="em-sec-h"><b>🛠 操作</b><span class="em-dim">该实体名下 ' + forms.length + ' 张表单</span></div>';
  if(!forms.length){
    h += '<div class="em-empty">该实体暂无表单 —— 去 <b>① 表单设计器</b> 新建时选它作为实体</div>';
  } else if(forms.length === 1){
    h += '<div class="em-acts">'
      +  '<a class="em-btn em-btn-p" href="/form-designer.php?code=' + encodeURIComponent(forms[0].code) + '" target="_blank">🖱 去设计器「' + emEsc(forms[0].name) + '」</a>'
      +  '</div>';
  } else {
    h += '<div class="em-acts em-acts-col">';
    forms.forEach(function(f){
      h += '<a class="em-btn" href="/form-designer.php?code=' + encodeURIComponent(f.code) + '" target="_blank">🖱 ' + emEsc(f.name)
        +  ' <code class="em-dim">' + emEsc(f.code) + '</code></a>';
    });
    h += '</div>';
  }
  h += '<div class="em-acts">'
    +    '<a class="em-btn" href="/flow-center.php" target="_blank">🔀 对应流程</a>'
    +    '<button class="em-btn" onclick="emOpen(' + e.id + ')">↻ 重新加载</button>'
    +  '</div>'
    +  '<div class="em-dim em-note">💡 <b>设计器只做「控件 ↔ 实体字段关联」</b>；<b>字段增删改都在本页</b>（老路定调）。'
    +    '<br>📌 <b>实体键 ≠ 表单代号</b>：一个实体可有多张表单（本实体 ' + forms.length + ' 张）。</div>'
    + '</div>';

  h += '</div>';
  document.getElementById('em-main').innerHTML = h;
}

/* ═══════════ 写操作（全部走服务端写闸）═══════════ */
function emPost(path, body, okMsg){
  return emFetch(path, {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body)})
  .then(function(r){
    if(r.j.ok){ if(window.toast){ toast(okMsg||'✅ 已保存'); } emReload(); if(EM.cur){ emOpen(EM.cur); } }
    else { if(window.toast){ toast('❌ ' + (typeof r.j.error==='string'?r.j.error:JSON.stringify(r.j.error))); } }
    return r.j;
  });
}
function emSetKindOf(id, kind){
  var names = EM.meta.kinds[kind] || {};
  if(!confirm('确认把该实体设为「' + (names.label||kind) + '」？\n\n流程模式：' + (names.flow||'') + '\n字段可改性：' + (names.field_editable||''))) return;
  emPost('/api/entity-modeling/kind', {id:id, kind:kind}, '✅ 已设为「' + (names.label||kind) + '」');
}
/** 🆕 二期：设置业务域（复用 domain_role_tpl，不新造域） */
function emSetDomain(dom){
  if(!EM.cur) return;
  if(dom === '' && !confirm('清空该实体的业务域？')){ return; }
  emPost('/api/entity-modeling/set-domain', {id: EM.cur, domain: dom}, dom ? ('✅ 已设为「' + dom + '」域') : '✅ 已清空业务域');
}

/* ═══════════ 🆕 三期：子表主外键 ═══════════ */
function emLoadSubs(cb){
  if(!EM.cur || !EM.permMeta) return;
  fetch('/api/entity-modeling/subtables?id=' + EM.cur, {credentials:'same-origin'})
    .then(function(r){ return r.json(); })
    .then(function(j){ EM.subs = j.subtables || []; EM.formsOfEnt = j.forms || []; if(cb) cb(); })
    .catch(function(){ EM.subs = []; if(cb) cb(); });
}
function emSubEdit(i){
  var s = (EM.subs||[])[i];
  if(!s) return;
  var html = '<div style="padding:4px 2px">'
    + '<div class="em-f"><label>子表</label><input value="' + emEsc(s.sub_name) + '（' + emEsc(s.sub_key) + '· 表单 ' + emEsc(s.form) + '）" disabled></div>'
    + '<div class="em-f2">'
    +   '<div><label>子表侧 <b>外键字段</b></label><input id="sl-fk" value="' + emEsc(s.fk||'') + '" placeholder="如 order_no"></div>'
    +   '<div><label>本实体侧 <b>主键字段</b></label><input id="sl-ref" value="' + emEsc(s.ref||'') + '" placeholder="如 po_no"></div>'
    + '</div>'
    + '<div class="em-dim" style="font-size:11px;margin-top:6px">'
    +   '💡 含义：子表 <code>' + emEsc(s.sub_key) + '</code> 的 <b>外键</b> 指向【本实体】的 <b>主键</b>。'
    +   '<br>📌 主表唯一（每个子表一组对应）· 子表可多个。'
    + '</div></div>';
  emOverlay('🔗 声明主外键 · ' + s.sub_name, html, function(){
    var fk = (document.getElementById('sl-fk').value||'').trim();
    var ref = (document.getElementById('sl-ref').value||'').trim();
    if(!fk || !ref){ if(window.toast){ toast('❌ 外键与主键都要填'); } return false; }
    emPost('/api/entity-modeling/set-sublink', {id: EM.cur, form: s.form, sub_key: s.sub_key, fk: fk, ref: ref}, '✅ 已声明 ' + fk + ' → ' + ref);
    return true;
  });
}
function emSubClear(i){
  var s = (EM.subs||[])[i]; if(!s) return;
  if(!confirm('清除子表「' + s.sub_name + '」的主外键声明？')) return;
  emPost('/api/entity-modeling/clear-sublink', {id: EM.cur, form: s.form, sub_key: s.sub_key}, '✅ 已清除声明');
}

/* ═══════════ 🆕 三期：字段权限配置 ═══════════ */
function emPermEdit(fieldName){
  if(!EM.cur) return;
  var pm = (EM.perms||{})[fieldName] || {mode:'unconfigured'};
  var rules = (EM.permMeta && EM.permMeta.rules) ? EM.permMeta.rules.filter(function(r){ return r.field === fieldName; }) : [];
  var opts = [['write','✏ 可写（默认可编辑）'],['read','👁 只读（能看不能改）'],['mask','••• 掩码（显示后 4 位）'],['hidden','🚫 隐藏（不可见）']];
  var html = '<div style="padding:4px 2px">'
    + '<div class="em-f"><label>字段</label><input value="' + emEsc(fieldName) + '" disabled></div>'
    + '<div class="em-f"><label>适用范围（角色，逗号分隔；<b>留空 = 所有人</b>）</label>'
    +   '<input id="fp-roles" placeholder="如 user,clerk 或留空=所有人"></div>'
    + '<div class="em-f"><label>权限</label><select id="fp-mode">'
    +   opts.map(function(o){ return '<option value="' + o[0] + '"' + (o[0]===pm.mode?' selected':'') + '>' + o[1] + '</option>'; }).join('')
    + '</select></div>';
  if(rules.length){
    html += '<div class="em-f"><label>已有规则</label><div style="font-size:11.5px;line-height:2">';
    rules.forEach(function(r){
      html += '<span class="em-perm em-perm-' + r.mode + '" style="margin-right:6px">'
        + emEsc(r.roles === '' ? '所有人' : r.roles) + ' = ' + emEsc(r.mode) + '</span>'
        + '<button class="em-mini em-mini-d" onclick="emPermDel(' + r.id + ',\'' + emEsc(fieldName) + '\')">删</button><br>';
    });
    html += '</div></div>';
  } else {
    html += '<div class="em-dim" style="font-size:11px">该字段目前 <b>○ 未配置</b> —— 运行期按默认（可写）走。</div>';
  }
  html += '<div class="em-dim" style="font-size:11px;margin-top:6px">⚠️ <b>未配置 ≠ 已允许</b>：本页只做配置；未配置时运行期仍按旧默认。</div></div>';
  emOverlay('🔐 字段权限 · ' + fieldName, html, function(){
    emPost('/api/entity-modeling/set-fieldperm', {
      id: EM.cur, field: fieldName,
      roles: (document.getElementById('fp-roles').value||'').trim(),
      mode: document.getElementById('fp-mode').value
    }, '✅ 已配置 ' + fieldName);
    return true;
  });
}
function emPermDel(ruleId, fieldName){
  if(!confirm('删除该权限规则？（删除后回到「○ 未配置」）')) return;
  var ov = document.getElementById('em-ov'); if(ov) ov.remove();
  emPost('/api/entity-modeling/del-fieldperm', {id: EM.cur, rule_id: ruleId}, '✅ 已删除规则');
}
function emAddField(){
  if(!EM.detail){ return; }
  var rows = EM.detail.fields;
  var opts = Object.keys(EM.meta.field_types).map(function(k){ return '<option value="' + emEsc(k) + '">' + emEsc(EM.meta.field_types[k]) + '</option>'; }).join('');
  var html = '<div style="padding:4px 2px">'
    + '<div class="em-f"><label>字段名（英文/数字/下划线）</label><input id="nf-name" placeholder="如 f_title"></div>'
    + '<div class="em-f"><label>显示名（中文）</label><input id="nf-label" placeholder="如 投诉标题"></div>'
    + '<div class="em-f2"><div><label>字段类型</label><select id="nf-type">' + opts + '</select></div>'
    +   '<div><label>长度（0=不限）</label><input id="nf-len" type="number" min="0" value="0"></div></div>'
    + '<div class="em-f"><label><input type="checkbox" id="nf-req"> 必填</label></div>'
    + '<div class="em-dim" style="margin-top:6px">💡 新增后，去设计器把控件绑定到该字段名即可。</div>'
    + '</div>';
  if(window.AppModal && AppModal.open){
    AppModal.open('data:text/html,' + encodeURIComponent('<html><body style="font-family:system-ui;padding:14px">' + html + '</body></html>'), {title:'＋ 新增字段', size:'d800'});
    /* ⚠️ AppModal 承载静态片段时无法回传 ⇒ 改用页内浮层（更可靠）*/
    setTimeout(function(){ if(document.getElementById('am-mask')){ AppModal.close({_silent:true}); } emInlineAddField(html); }, 50);
  } else { emInlineAddField(html); }
}
function emInlineAddField(html){
  emOverlay('＋ 新增字段', html, function(){
    var name = (document.getElementById('nf-name').value||'').trim();
    var label = (document.getElementById('nf-label').value||'').trim();
    if(!name){ toast('❌ 字段名不能为空'); return false; }
    emPost('/api/entity-modeling/field-add', {
      id: EM.cur, field_name: name, field_label: label,
      field_type: document.getElementById('nf-type').value,
      required: document.getElementById('nf-req').checked ? 1 : 0,
      field_len: parseInt(document.getElementById('nf-len').value||'0',10)
    }, '✅ 已新增字段 ' + name);
    return true;
  });
}
function emEditField(fid){
  var f = null;
  (EM.detail.fields||[]).forEach(function(x){ if(x.id===fid) f = x; });
  if(!f) return;
  var opts = Object.keys(EM.meta.field_types).map(function(k){
    return '<option value="' + emEsc(k) + '"' + (k===f.type?' selected':'') + '>' + emEsc(EM.meta.field_types[k]) + '</option>';
  }).join('');
  var html = '<div style="padding:4px 2px">'
    + '<div class="em-f"><label>字段名（<b>不可改</b> —— 改名会断控件绑定）</label><input value="' + emEsc(f.name) + '" disabled></div>'
    + '<div class="em-f"><label>显示名</label><input id="ef-label" value="' + emEsc(f.label) + '"></div>'
    + '<div class="em-f2"><div><label>字段类型</label><select id="ef-type">' + opts + '</select></div>'
    +   '<div><label>长度（0=不限）</label><input id="ef-len" type="number" min="0" value="' + (f.len||0) + '"></div></div>'
    + '<div class="em-f"><label><input type="checkbox" id="ef-req"' + (f.required?' checked':'') + '> 必填</label></div>'
    + '</div>';
  emOverlay('✏️ 修改字段', html, function(){
    emPost('/api/entity-modeling/field-update', {
      id: EM.cur, fid: fid,
      field_label: (document.getElementById('ef-label').value||'').trim(),
      field_type: document.getElementById('ef-type').value,
      required: document.getElementById('ef-req').checked ? 1 : 0,
      field_len: parseInt(document.getElementById('ef-len').value||'0',10)
    }, '✅ 已修改字段');
    return true;
  });
}
function emDelField(fid, name){
  if(!confirm('确认删除字段「' + name + '」？\n\n⚠️ 若该字段已被表单控件绑定，服务端会拒绝并提示引用数。')) return;
  emPost('/api/entity-modeling/field-delete', {id: EM.cur, fid: fid}, '✅ 已删除字段 ' + name);
}

/* ═══════════ 页内浮层（不依赖 AppModal 回传）═══════════ */
function emOverlay(title, body, onOk){
  var old = document.getElementById('em-ov'); if(old) old.remove();
  var d = document.createElement('div');
  d.id = 'em-ov'; d.className = 'em-ov';
  d.innerHTML = '<div class="em-ov-box">'
    + '<div class="em-ov-h"><b>' + emEsc(title) + '</b><span class="em-grow"></span>'
    +   '<button class="em-x" onclick="document.getElementById(\'em-ov\').remove()">✕</button></div>'
    + '<div class="em-ov-b">' + body + '</div>'
    + '<div class="em-ov-f"><button class="em-btn" onclick="document.getElementById(\'em-ov\').remove()">取消</button>'
    +   '<button class="em-btn em-btn-p" id="em-ov-ok">💾 保存</button></div>'
    + '</div>';
  document.body.appendChild(d);
  d.addEventListener('click', function(ev){ if(ev.target === d) d.remove(); });
  document.getElementById('em-ov-ok').onclick = function(){ if(onOk() !== false){ d.remove(); } };
  document.addEventListener('keydown', function esc(ev){
    if(ev.key === 'Escape'){ var x = document.getElementById('em-ov'); if(x){ x.remove(); } document.removeEventListener('keydown', esc); }
  });
}

/* ═══════════ 启动 ═══════════ */
emReload();
</script>
</body>
</html>
