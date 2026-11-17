<?php
/* ============================================================
 * 策元 · 中试加工配方中心（智味小试→中试镜像 · 只读消费 · 2026-09-09 实施批·码可溯）
 * 契约 v1.2 §2：UI/字段与智味加工配方（formal-center）同款（头部/BOM/投料组/工艺/CCP/生命周期/放大镜像）
 *   差异三处：① 成本位结构性无金额（研发成本不随推 → 页置 "—"，非掩码，镜像层零金额）；
 *   ② 料品名/编码 = 策元生产料品主档（pm_item_master），无研发原名；③ 镜像只读（无编辑/评审/下发按钮）。
 * 数据源：GET /api/recipe-pilot/list|get（本页会话内 fetch；页面=独立 PHP 页）
 * ============================================================ */
error_reporting(E_ALL & ~E_DEPRECATED);
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
/* 🧬 SmartEntry（AI 三件套运行体 · 策元权威源 · t3 M2：voiceDraft/extract 供录反馈弹窗 ff-ai-bar 使用） */
require_once __DIR__ . '/core/smart-entry.php';
$pdo = Database::pdo();
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$IS_ADMIN = in_array('admin', (array) ($user['roles'] ?? [$user['role'] ?? '']), true);
/* OBS-4（2026-09-10 · RQ-F-04 策元侧）：镜像生产身份 recipe_kind + 锁定态 locked 徽标数据源。
 * recipe_master 列由智味 push/promote 落值（pilot=中试镜像 / production=量产冻结 locked=1），
 * /api/recipe-pilot 载荷不携带此二列 → 本页服务端直读镜像元（只读 SELECT · 零写）注入 PI_META，
 * 左侧列表/详情头部徽标据此渲染；与 API 同口径：source_system='zhiwei' AND deleted_at IS NULL。 */
$piMeta = [];
foreach ($pdo->query("SELECT id,recipe_kind,locked,COALESCE(lock_note,'') AS lock_note FROM recipe_master WHERE source_system='zhiwei' AND deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $pmr) {
    $piMeta[(int) $pmr['id']] = $pmr;
}
/* 录入面防浏览器缓存（沿用智味四页惯例 · 2026-09-09 实施批 M1） */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🏭 中试加工配方 · 策元</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/smart-entry.css?v=<?= filemtime(__DIR__ . '/assets/smart-entry.css') ?>">
<link rel="stylesheet" href="/assets/app-modal.css?v=<?= filemtime(__DIR__ . '/assets/app-modal.css') ?>">
<link rel="stylesheet" href="/assets/center-common.css?v=<?= filemtime(__DIR__ . '/assets/center-common.css') ?>">
<style>
body{font-family:"Microsoft YaHei",system-ui,sans-serif;background:#f6f7f5;margin:0;color:#1f2937}
.top{background:#fff;border-bottom:1px solid #e5e7eb;padding:13px 20px;display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.top h1{font-size:17px;margin:0;color:#1d4ed8}
.top .sub{font-size:11.5px;color:#9ca3af}
.wrap{display:flex;gap:14px;padding:14px 18px;max-width:1600px;margin:0 auto;align-items:flex-start}
.left{width:340px;flex-shrink:0;background:#fff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden}
.left .lh{padding:10px 12px;border-bottom:1px solid #eee;font-size:12.5px;font-weight:600}
.left .kwbox{display:flex;gap:6px;padding:10px 12px;border-bottom:1px solid #eee}
.left .kwbox input{flex:1;border:1px solid #d9dbd8;border-radius:6px;padding:5px 8px;font-size:12px}
.left .kwbox button{border:0;border-radius:6px;padding:4px 10px;font-size:12px;background:#1d4ed8;color:#fff;cursor:pointer}
.left .list{max-height:calc(100vh - 210px);overflow:auto}
.left .item{padding:10px 12px;border-bottom:1px solid #f1f1ef;cursor:pointer}
.left .item.on{background:#eff6ff;border-left:3px solid #1d4ed8}
.left .item:hover{background:#f8fafc}
.right{flex:1;min-width:0;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:14px 18px}
.panes{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;border-bottom:1px solid #eee;padding-bottom:8px}
.pane-tab{padding:5px 13px;border-radius:999px;font-size:12px;cursor:pointer;color:#6b7280;background:#f3f4f6}
.pane-tab.on{background:#dbeafe;color:#1d4ed8;font-weight:600}
table.sp{width:100%;border-collapse:collapse;font-size:12px;margin:6px 0 14px}
table.sp th{background:#f9fafb;color:#374151;padding:6px 8px;border:1px solid #e5e7eb;text-align:left;font-weight:600;white-space:nowrap}
table.sp td{padding:6px 8px;border:1px solid #eef0ee;vertical-align:top}
table.sp tr:hover td{background:#fafbfc}
.sec-h{font-size:13px;font-weight:700;color:#1f2937;margin:16px 0 8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.empty{color:#bbb;padding:14px;text-align:center}
.badge{display:inline-block;padding:1px 10px;border-radius:999px;font-size:11px;font-weight:600}
.trace{font-size:11.5px;color:#374151;padding:4px 0;border-bottom:1px dashed #eee}
.prop{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:8px 14px}
.prop>div label{display:block;font-size:10.5px;color:#9ca3af;margin-bottom:2px}
.prop input{width:100%;border:1px solid #e5e7eb;border-radius:6px;padding:5px 8px;font-size:12px;background:#fafafa;color:#1f2937;box-sizing:border-box}
.mirror{border:1px solid #bfdbfe;background:#eff6ff;border-radius:10px;padding:8px 12px;font-size:11.5px;color:#1e40af;margin-bottom:10px}
.mirror .src{color:#1d4ed8;font-weight:600}
.dim-badge{display:inline-block;background:#fef3c7;color:#b45309;font-size:10.5px;border-radius:5px;padding:0 6px;margin-left:4px}
.ok-badge{display:inline-block;background:#dcfce7;color:#15803d;font-size:10.5px;border-radius:5px;padding:0 6px;margin-left:4px}
.na{color:#bbb}
/* ===== YZ02 中试执行 · 台账骨架（M1 · 2026-09-09 实施批） ===== */
.px-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:2px 0 10px}
.px-top .px-btn{border:0;border-radius:8px;padding:7px 16px;font-size:12.5px;cursor:pointer;background:#1d4ed8;color:#fff;font-weight:600}
.px-top .px-btn:hover{filter:brightness(1.08)}
.px-note{font-size:11px;color:#6b7280;background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:6px 10px;line-height:1.7;margin-bottom:10px}
.px-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(430px,1fr));gap:12px}
.px-card{border:1px solid #e5e7eb;border-radius:12px;background:#fff;overflow:hidden;box-shadow:0 1px 3px rgba(15,23,42,.05)}
.px-card .pc-hd{padding:10px 14px;display:flex;align-items:center;gap:8px;border-bottom:1px solid #f1f1ef;flex-wrap:wrap}
.px-card .pc-hd b{font-size:13px;color:#1f2937}
.px-card .pc-bd{padding:8px 14px 12px}
.px-kv{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:4px 12px;margin:6px 0 8px}
.px-kv div{font-size:11px;color:#6b7280}
.px-kv div b{display:block;font-size:12.5px;color:#1f2937;font-weight:600;margin-top:1px}
.px-tbl{width:100%;border-collapse:collapse;font-size:11.5px;margin-top:6px}
.px-tbl th{background:#f9fafb;color:#374151;padding:4px 8px;border:1px solid #e5e7eb;text-align:left;font-weight:600}
.px-tbl td{padding:4px 8px;border:1px solid #eef0ee}
.px-tbl input{width:100%;border:1px solid #e5e7eb;border-radius:6px;padding:3px 6px;font-size:12px;background:#f3f4f6;color:#374151;box-sizing:border-box}
.px-tbl input[readonly]{background:#f3f4f6;color:#6b7280}
.px-sum{font-size:11.5px;color:#1f2937;font-weight:600;background:#f8fafc;border-top:1px solid #e5e7eb;padding:5px 8px}
.px-acts{display:flex;gap:8px;justify-content:flex-end;align-items:center;margin-top:10px;flex-wrap:wrap}
.px-mini{border:1px solid #d1d5db;background:#fff;border-radius:7px;padding:4px 12px;font-size:12px;cursor:pointer;color:#374151}
.px-mini:hover{background:#f8fafc}
.px-mini.p{background:#1d4ed8;color:#fff;border-color:#1d4ed8}
.px-mini.p:hover{background:#1e40af}
.px-mini:disabled{opacity:.5;cursor:not-allowed}
.px-mini.r{background:#dc2626;color:#fff;border-color:#dc2626}
.px-mini.r:hover{background:#b91c1c}
.px-d400-ov{position:fixed;inset:0;background:rgba(30,34,40,.45);z-index:30000;display:flex;align-items:center;justify-content:center}
.px-d400{background:#fff;border-radius:14px;width:min(640px,94vw);max-height:88vh;overflow:auto;padding:14px 16px;box-shadow:0 12px 40px rgba(0,0,0,.18)}
.px-d400 h3{margin:0 0 10px;font-size:14.5px;color:#1f2937}
.px-d400 .px-f{display:grid;grid-template-columns:1fr 1fr;gap:8px 14px;margin-bottom:10px}
.px-d400 .px-f label{font-size:11px;color:#6b7280;display:block;margin-bottom:2px}
.px-d400 .px-f input,.px-d400 .px-f select{width:100%;box-sizing:border-box;padding:6px 8px;border:1px solid #e5e7eb;border-radius:7px;font-size:12.5px}
.px-d400 .px-f input[readonly]{background:#f3f4f6;color:#6b7280}
.px-empty{color:#9ca3af;text-align:center;padding:18px 10px;font-size:12px;border:1px dashed #e5e7eb;border-radius:10px}
.px-tag{display:inline-block;padding:1px 10px;border-radius:999px;font-size:11px;font-weight:600}
.px-tag.planned{background:#f3f4f6;color:#6b7280}
.px-tag.running{background:#dbeafe;color:#1d4ed8}
.px-tag.done{background:#d1fae5;color:#0f6e4a}
.px-tag.archived{background:#f3f4f6;color:#9ca3af}
.px-tip{font-size:10.5px;color:#9ca3af;line-height:1.6}
/* ===== YZ02 中试反馈录入弹窗（M2 · t3 · d1280/f4grid/6 区块 A-F） ===== */
.pxfb-ai-note{font-size:10.5px;color:#8A6116}
.pxfb-blk{margin-top:10px}
.pxfb-blk:first-child{margin-top:2px}
.pxfb-sec{font-size:13px;font-weight:700;color:#1f2937;display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 6px;padding:0 10px}
.pxfb-sec .pxfb-stip{font-weight:400;font-size:10.5px;color:#9ca3af}
.pxfb-ro-hint{font-size:11px;color:#6b7280;background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:5px 10px;line-height:1.6;margin:0 10px 6px}
table.pxfb-t{width:100%;border-collapse:collapse;font-size:12px;margin:2px 0 8px}
.pxfb-t th{background:#f4f6f8;color:#374151;padding:4px 8px;border:1px solid #e5e7eb;text-align:left;font-weight:600;white-space:nowrap}
.pxfb-t td{padding:3px 6px;border:1px solid #eef0ee;vertical-align:middle}
.pxfb-t tr.pxfb-bad td{background:#fff7ed}
.pxfb-t input[type=number]{width:96px;height:28px;padding:2px 8px;border:1px solid #d9dbd8;border-radius:6px;font-size:12.5px;box-sizing:border-box}
.pxfb-t input[type=number].fb-inv{border-color:#dc2626;background:#fef2f2}
.pxfb-t input[readonly]{background:#f3f4f6;color:#6b7280}
.pxfb-t .pxfb-gross{display:inline-block;font-size:11px;color:#b45309;font-weight:600}
.pxfb-dev{font-size:11.5px;font-weight:600;color:#15803d;white-space:nowrap}
.pxfb-dev.ov{color:#dc2626}
.pxfb-dev.ov::after{content:' ⚠';font-size:10px}
.pxfb-tag{display:inline-block;padding:0 7px;border-radius:6px;font-size:10.5px;font-weight:600}
.pxfb-tag.net{background:#dcfce7;color:#15803d}
.pxfb-tag.gross{background:#e5e7eb;color:#4b5563}
.pxfb-sumrow{background:#f8fafc;border-top:1px solid #e5e7eb;padding:4px 10px;font-size:11.5px;font-weight:600;color:#1f2937}
.pxfb-sumrow.err{color:#dc2626;background:#fef2f2}
.pxfb-err{font-size:10.5px;color:#dc2626;display:none;line-height:1.5}
.pxfb-rowerr{display:block;font-size:10px;color:#dc2626;min-height:12px}
.pxfb-top-err{display:none;margin:0 10px 8px;border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;border-radius:8px;padding:6px 10px;font-size:11.5px;line-height:1.7}
.pxfb-top-err.on{display:block}
.pxfb-hint{font-size:11px;color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:5px 10px;line-height:1.6;margin:0 10px 8px}
.pxfb-hint.warn{color:#9a3412;background:#fff7ed;border-color:#fed7aa}
.pxfb-hint.bad{color:#b91c1c;background:#fef2f2;border-color:#fecaca}
.pxfb-hint .fb-inl-err{color:#dc2626;font-weight:600}
.pxfb-cap{display:inline-block;min-width:26px;height:24px;line-height:24px;text-align:center;border:1px solid #d1d5db;border-radius:6px;background:#fff;font-size:11.5px;color:#374151;cursor:pointer;margin:0 2px 4px 0;padding:0 4px}
.pxfb-cap:hover{border-color:#1d4ed8;color:#1d4ed8}
.pxfb-cap.on{background:#1d4ed8;border-color:#1d4ed8;color:#fff;font-weight:700}
.pxfb-ratrow{display:flex;align-items:flex-start;gap:8px;padding:2px 10px;flex-wrap:wrap}
.pxfb-ratrow .lb{width:96px;flex-shrink:0;font-size:12px;color:#1f2937;padding-top:3px}
.pxfb-ratrow .lb small{display:block;font-size:10px;color:#9ca3af;font-weight:400}
.pxfb-ratrow .caps{flex:1;min-width:220px}
.pxfb-ratrow .nt{width:170px}
.pxfb-ratrow input.nt{height:24px;border:1px solid #e5e7eb;border-radius:6px;padding:1px 6px;font-size:11px;box-sizing:border-box}
.pxfb-issue{border:1px solid #e5e7eb;border-radius:10px;padding:6px 8px;margin:0 10px 6px;background:#fcfcfd}
.pxfb-issue .row1{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:4px}
.pxfb-issue .row1 input[type=text]{flex:1;min-width:180px;height:26px;border:1px solid #d9dbd8;border-radius:6px;padding:2px 8px;font-size:12px;box-sizing:border-box}
.pxfb-issue select{height:26px;border:1px solid #d9dbd8;border-radius:6px;font-size:12px;background:#fff}
.pxfb-issue .row2{display:flex;gap:6px;flex-wrap:wrap}
.pxfb-issue .row2 input[type=text]{flex:1;min-width:140px}
.pxfb-issue .rm{border:0;background:none;color:#9ca3af;cursor:pointer;font-size:13px;padding:2px 6px}
.pxfb-issue .rm:hover{color:#dc2626}
.pxfb-draft{width:100%;box-sizing:border-box;min-height:96px;border:1px solid #e0e0dc;border-radius:8px;padding:8px 10px;font-size:12.5px;line-height:1.7;resize:vertical;font-family:inherit}
.pxfb-draft.ai{background:#fff9ec;border-color:#e8c57a}
.pxfb-foot{display:flex;gap:8px;margin-top:14px;justify-content:flex-end;flex-wrap:wrap;align-items:center}
.pxfb-sum-ov{position:fixed;inset:0;background:rgba(30,34,40,.45);z-index:40000;display:flex;align-items:center;justify-content:center}
.pxfb-sum{background:#fff;border-radius:14px;width:min(460px,92vw);max-height:88vh;overflow:auto;padding:14px 16px;box-shadow:0 12px 40px rgba(0,0,0,.18)}
.pxfb-sum h3{margin:0 0 10px;font-size:14.5px;color:#1f2937}
.pxfb-sum .kv{display:grid;grid-template-columns:110px 1fr;gap:5px 10px;font-size:12px;margin-bottom:8px}
.pxfb-sum .kv b{color:#1f2937;font-weight:600}
.pxfb-sum .kv div:nth-child(odd){color:#6b7280}
.pxfb-sum .flow{font-size:11px;color:#1e40af;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:6px 9px;line-height:1.7;margin-bottom:10px}
.pxfb-sum .ft{display:flex;justify-content:flex-end;gap:8px}
.pxfb-sum .ft button{border:none;border-radius:8px;font-size:12.5px;cursor:pointer;padding:7px 16px;min-height:34px}
.pxfb-sum .ft .btn.g{background:#f0f2f5;color:#555;border:1px solid #e0e0dc}
.pxfb-sum .ft .btn.p{background:var(--brand,#0f6e56);color:#fff}
.pxfb-sum .ft .btn.p:hover{filter:brightness(1.08)}
</style>
</head>
<body>
<div class="top">
  <div>
    <h1>🏭 中试加工配方（智味小试 → C 档中试镜像 · 只读消费）</h1>
    <div class="sub">生产侧配方视图 = 智味加工配方同款字段；成本位结构性无金额（研发成本不随推）；料品=策元生产料品主档；内容权威在智味，变更回源配方走版本链重推</div>
  </div>
  <div style="margin-left:auto;display:flex;gap:6px;align-items:center">
    <span class="badge" style="background:#eff6ff;color:#1d4ed8">📤 源引擎：智味 zhiwei</span>
    <button class="btn btn-gray" onclick="piLoad('')">🔄 刷新</button>
  </div>
</div>
<div class="wrap">
  <div class="left">
    <div class="lh">🧪 中试镜像列表</div>
    <div class="kwbox"><input id="pi-kw" placeholder="搜索 名称/FRP 码/源 FR 码" onkeydown="if(event.key==='Enter')piLoad('')"><button onclick="piLoad('')">搜索</button></div>
    <div class="list" id="pi-list"><div class="empty">加载中…</div></div>
  </div>
  <div class="right" id="pi-detail"><div class="empty">← 从左侧选择一份中试镜像配方查看（只读）</div></div>
</div>
<script src="/assets/toast.js"></script>
<script src="/assets/search-select.js?v=<?= filemtime(__DIR__ . '/assets/search-select.js') ?>"></script>
<script src="/assets/js/enum-assist.js"></script>
<script src="/assets/js/ast-auto.js"></script>
<?php if (class_exists('SmartEntry', false)) { echo '<script>' . SmartEntry::js() . '</script>'; } ?>
<script>
var FORM_CODE = 'pilot_feedback';
var PX_USER = <?= json_encode((string) ($user['display'] ?? ($user['username'] ?? '')), JSON_UNESCAPED_UNICODE) ?>;
/* OBS-4：镜像元（id → recipe_kind/locked/lock_note）· 服务端直读注入（见文件头 PHP 块） */
var PI_META = <?= json_encode((object) $piMeta, JSON_UNESCAPED_UNICODE) ?>;
var PI_CUR=0, PI_TAB='head';
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');}
function num4(x){var n=parseFloat(x);if(isNaN(n))return '—';var s=n.toFixed(4).replace(/0+$/,'');return s.replace(/\.$/,'');}
function toast(m){var el=document.createElement('div');el.style.cssText='position:fixed;top:18px;right:18px;z-index:9999;background:#111827;color:#fff;padding:8px 16px;border-radius:8px;font-size:12px';el.textContent=m;document.body.appendChild(el);setTimeout(function(){el.remove();},2200);}
function api(url,body){return fetch(url,{method:body?'POST':'GET',headers:{'Content-Type':'application/json'},body:body?JSON.stringify(body):undefined}).then(function(r){return r.json();});}
function piBadge(s){var m={in_use:['使用中（镜像）','#0f6e4a','#d1fae5'],frozen:['已冻结','#0e7490','#cffafe'],disabled:['已停用','#dc2626','#fee2e2']};var x=m[s]||[s,'#6b7280','#f3f4f6'];return '<span class="badge" style="color:'+x[1]+';background:'+x[2]+'">'+esc(x[0])+'</span>';}
/* OBS-4（2026-09-10）：镜像生产身份 recipe_kind（pilot 中试验证蓝 / production 正式量产绿）+ 锁定态 locked（🔒 量产冻结）——
 * 与智味侧 rd_state 徽标视觉体系呼应（11px 胶囊 · dashed 描边 · 语义色）；元数据经 PI_META（服务端直读）取值；
 * FRP-2026-0001 存量 pilot/locked=0 走查零回归 */
var RK_KIND={pilot:['中试验证','#1d4ed8','#dbeafe'],production:['正式量产','#0f6e4a','#d1fae5']};
var LK_DEFAULT='量产冻结：禁反馈校准/禁覆盖/禁编辑——修订须回智味源配方派生新版本重新下发（量产受控变更）';
function piKind(r){var m=PI_META[r.id]||{};return (m.recipe_kind||'');}
function piLocked(r){return parseInt((PI_META[r.id]||{}).locked,10)||0;}
function piLockNote(r){var m=PI_META[r.id]||{};return (m.lock_note&&String(m.lock_note).trim())?String(m.lock_note):LK_DEFAULT;}
function rkBadge(k){
  var m=RK_KIND[k]||null; if(!m){return '';}
  var tip=k==='production'?'正式量产受控：本镜像已由量产通知转正（recipe_kind=production）——变更走智味源配方派生新版本':'中试验证身份：本镜像供生产侧中试执行与反馈验证（recipe_kind=pilot）';
  return '<span title="生产身份：'+esc(m[0])+' · '+esc(tip)+'" style="display:inline-block;padding:1px 10px;border-radius:999px;font-size:11px;font-weight:600;color:'+m[1]+';background:'+m[2]+';border:1px dashed '+m[1]+'">'+(k==='pilot'?'🧪 ':'🏭 ')+m[0]+'</span>';
}
function lkTag(locked,note){
  locked=parseInt(locked,10)||0; if(locked!==1){return '';}
  var tip=(note&&String(note).trim())?note:LK_DEFAULT;
  return '<span title="'+esc(tip)+'" style="display:inline-block;padding:1px 10px;border-radius:999px;font-size:11px;font-weight:600;color:#92400e;background:#fef3c7;border:1px dashed #d97706">🔒 量产冻结</span>';
}
function rkLockBar(r){
  if(piLocked(r)!==1){return '';}
  var tip=piLockNote(r);
  return '<div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:10px;padding:8px 12px;font-size:11.5px;color:#92400e;line-height:1.7;margin-bottom:10px">🔒 <b>量产冻结</b>：正式量产受控（recipe_kind=production · locked=1）——禁反馈校准/禁覆盖/禁编辑，修订须回智味源配方（'+esc(r.source_code||'—')+'）派生新版本重推。<span style="color:#9ca3af;font-size:10.5px">'+esc(tip)+'</span></div>';
}
function piLoad(kw){
  var v=(kw===''?document.getElementById('pi-kw').value.trim():kw);
  api('/api/recipe-pilot/list?kw='+encodeURIComponent(v)).then(function(j){
    var box=document.getElementById('pi-list');
    if(!j||!j.ok){box.innerHTML='<div class="empty">加载失败</div>';return;}
    var rows=j.list||[];
    if(!rows.length){box.innerHTML='<div class="empty">暂无中试镜像配方（智味下发后出现）</div>';return;}
    box.innerHTML=rows.map(function(r){
      var note=r.scale_note?'<span class="dim-badge">'+esc(r.noteCfg||r.scale_note)+'</span>':'';
      return '<div class="item'+(r.id===PI_CUR?' on':'')+'" onclick="piOpen('+r.id+')">'
       +'<div style="font-size:13px"><b>'+esc(r.name)+'</b> '+piBadge(r.status)+rkBadge(piKind(r))+lkTag(piLocked(r),piLockNote(r))+'</div>'
       +'<div style="font-size:10.5px;color:#9ca3af;font-family:monospace">'+esc(r.code)+' v'+esc(r.version)+' · 源 '+esc(r.source_code||'—')+'</div>'
       +'<div style="font-size:10.5px;color:#0e7490">C 档 '+num4(r.config_batch_weight)+'kg 表法 · 预计产出 '+num4(r.estimated_output)+'kg</div>'
       +'</div>';
    }).join('');
  });
}
function piOpen(id){PI_CUR=id;piLoad('');api('/api/recipe-pilot/get?id='+id).then(function(j){if(j&&j.ok){piRender(j);}else{document.getElementById('pi-detail').innerHTML='<div class="empty">配方不存在或已清理</div>';}});}
function piRootTag(cat){if(!cat||!cat.root_name)return '';return '<span class="ok-badge" title="根：'+esc(cat.root_name)+'">'+esc(cat.root_name)+'</span>';}
function piRender(d){
  var r=d.recipe, box=document.getElementById('pi-detail');
  var tabs=[['head','📋 头部'],['expand','🌳 配方展开'],['prep','🧬 预处理'],['bom','⚖️ BOM('+d.bom.length+')'],['group','🔀 投料组('+((d.groups||[]).length)+')'],['proc','🔥 工艺('+d.process.length+')'],['card','🖼 工艺卡片'],['byp','📦 副产品'],['scale','📐 放大链'],['flow','🔄 变更冻结'],['deploy','📤 下发'],['pilot','🏭 中试执行']];
  var h='<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px">'
    +'<h2 style="margin:0;font-size:16px">'+esc(r.name)+' <span style="font-family:monospace;font-size:12px;color:#6b7280">'+esc(r.code)+' v'+esc(r.version)+'</span></h2>'
    +piBadge(r.status)+rkBadge(piKind(r))+lkTag(piLocked(r),piLockNote(r))
    +'<span class="dim-badge">镜像只读</span>'
    +'<span style="margin-left:auto;font-size:11px;color:#9ca3af">数据源：源 '+esc(r.source_code||'—')+' · 智味下发 · C 档 '+num4(r.config_batch_weight)+'kg · 更新 '+esc(r.updated_at)+'</span></div>';
  h+='<div class="mirror">📦 <span class="src">C 档 '+num4(r.config_batch_weight)+'kg 中试镜像</span>：表法批量 '+num4(r.config_batch_weight)+'kg（nominal 非硬值 · 本次下发目标量）· 生产方式 '+esc(r.proc_mode||'—')+' · 损耗/工艺修正值均带“示意·经验·待实测” · 配方内容权威在智味——变更请回智味源配方（'+esc(r.source_code||'—')+'）派生新版本重推，本页只读</div>';
  h+=rkLockBar(r);
  h+='<div class="panes">'+tabs.map(function(t){return '<div class="pane-tab'+(PI_TAB===t[0]?' on':'')+'" onclick="PI_TAB=\''+t[0]+'\';piOpen(PI_CUR)">'+t[1]+'</div>';}).join('')+'</div>';
  if(PI_TAB==='head'){h+=piHeadPane(r);}
  else if(PI_TAB==='bom'){h+=piBomPane(d);}
  else if(PI_TAB==='group'){h+=piGroupPane(d);}
  else if(PI_TAB==='proc'){h+=piProcPane(d);}
  else if(PI_TAB==='scale'){h+=piScalePane(d);}
  else if(PI_TAB==='flow'){h+=piFlowPane(d);}
  else if(PI_TAB==='expand'){h+='<div class="empty">🌳 配方展开（研发营养/成本/过敏原聚合）不随推 —— 生产必需视图=BOM 净配比（见 ⚖️ BOM 页签）</div>';}
  else if(PI_TAB==='prep'){h+='<div class="empty">🧬 预处理衍生品登记为研发内部视图，不随推（生产执行见 🔥 工艺页签投料顺序）</div>';}
  else if(PI_TAB==='card'){h+='<div class="empty">🖼 工艺卡片（AI 生成研发视图）不随推 —— 生产按 🔥 工艺参数执行</div>';}
  else if(PI_TAB==='byp'){h+='<div class="empty">📦 副产品无</div>';}
  else if(PI_TAB==='deploy'){h+='<div class="empty">📤 下发动作为智味源侧功能（formal-center → 下发），本镜像只收不发</div>';}
  else if(PI_TAB==='pilot'){h+=piPilotPane(d);}
  box.innerHTML=h;
}
/* 头部页签（与 formal-center 同款字段；成本位结构性无金额 → “—”） */
function piHeadPane(r){
  var f=[['product_name','产品名称',r.product_name],['product_type','产品类型',r.product_type],['net_content','净含量',r.net_content],['exec_std','执行标准',r.exec_std],['equipment_type','设备类型',r.equipment_type],['process_type','工艺类型',r.process_type],['usage_scope','适用范围',r.usage_scope]];
  var h='<div class="sec-h">📋 头部</div><div class="prop">';
  f.forEach(function(x){h+='<div><label>'+x[1]+'</label><input value="'+esc(x[2]||'')+'" readonly></div>';});
  h+='<div><label>生产方式</label><input value="'+esc(r.proc_mode||'—')+'" readonly></div>';
  h+='<div><label>🧬 产品分类</label><input value="'+esc((r.prod_cat_code?r.prod_cat_code+' · ':'')+(r.cats.prod.chain_txt||''))+'" readonly title="根：'+esc(r.cats.prod.root_name)+'">'+piRootTag(r.cats.prod)+'</div>';
  h+='<div><label>🧬 配方分类</label><input value="'+esc((r.formula_cat_code?r.formula_cat_code+' · ':'')+(r.cats.formula.chain_txt||''))+'" readonly>'+piRootTag(r.cats.formula)+'</div>';
  h+='<div><label>🧬 工艺分类</label><input value="'+esc((r.proc_cat_code?r.proc_cat_code+' · ':'')+(r.cats.proc.chain_txt||''))+'" readonly>'+piRootTag(r.cats.proc)+'</div>';
  h+='<div><label>投料总量</label><input value="'+esc(num4(r.total_weight))+' kg" readonly></div>'
    +'<div><label>总成本</label><input value="—（研发成本不随推）" readonly style="color:#9ca3af"></div>'
    +'<div><label>单位成本</label><input value="—（镜像层零金额）" readonly style="color:#9ca3af"></div>'
    +'<div><label>出品率</label><input value="'+esc(num4(r.yield_rate))+'" readonly></div>'
    +'<div><label>配置批次量</label><input value="'+esc(num4(r.config_batch_weight))+' kg" readonly></div>'
    +'<div><label>预计产出</label><input value="'+esc(num4(r.estimated_output))+' kg" readonly></div>'
    +'<div><label>放大范围</label><input value="C 档 '+num4(r.config_batch_weight)+'kg（nominal 非硬值 · 本次下发目标量）" readonly></div>';
  h+='</div><div class="sec-h">🕘 流转留痕</div>';
  (dTracks||[]).length;
  h+='<div style="font-size:11px;color:#9ca3af;margin-bottom:6px">变更冻结：本镜像由智味下发（源 '+esc(r.source_code||'—')+'），策元不改配方内容——如需变更请回智味源配方走版本链派生新版本重推（保持镜像只读）</div>';
  return h;
}
var dTracks=[];
/* BOM（料行名=pm_item_master 主档名；单价/成本列不存在——研发成本不随推） */
function piBomPane(d){
  var rows=d.bom||[];
  var cb=(d.recipe&&parseFloat(d.recipe.config_batch_weight))||0; /* 镜像目标量 T（config 直读 · 文案分母 T 化） */
  var h='<div class="sec-h">⚖️ BOM（C 档 '+num4(cb)+'kg 净配比 · '+rows.length+' 行 · 料行名=策元生产料品主档）</div>';
  if(!rows.length){return h+'<div class="empty">无 BOM</div>';}
  h+='<table class="sp"><thead><tr><th>#</th><th>物料（生产料品）</th><th>分类</th><th>投料量</th><th>单位</th><th>损耗率</th><th>投料组</th><th>工序</th></tr></thead><tbody>';
  var sum=0;
  rows.forEach(function(b,i){
    sum+=parseFloat(b.quantity)||0;
    var cat=b.material_cat_name?b.material_cat+' '+b.material_cat_name:b.material_cat||'—';
    h+='<tr><td>'+(i+1)+'</td><td><b>'+esc(b.material_name)+'</b><div style="font-size:10px;color:#185fa5;font-family:monospace">'+esc(b.material_code)+(b.spec?' · '+esc(b.spec):'')+'</div></td>'
     +'<td style="font-size:11px">'+esc(cat)+'</td><td><b>'+num4(b.quantity)+'</b></td><td>'+esc(b.unit||'kg')+'</td>'
     +'<td>'+(parseFloat(b.wastage_rate)>0?('<b>'+b.wastage_rate*100+'%</b><span class="dim-badge">C 档</span>'):'0')+'</td>'
     +'<td>'+(b.feeding_group?'G'+b.feeding_group:'—')+'</td><td style="font-size:11px">'+(b.process_step?'工序'+b.process_step:'—')+'</td></tr>';
  });
  h+='<tr style="background:#f8fafc"><td colspan="3"><b>Σ 净投</b></td><td><b>'+num4(sum)+' kg</b></td><td colspan="4" style="font-size:11px;color:#6b7280">与 '+num4(cb)+'kg 表法比值 '+num4(cb>0?(sum/cb):0)+'（守恒口径，源配比 −0.01% 偏差保留）· 单价/成本列不存在（研发成本不随推）</td></tr>';
  h+='</tbody></table>';
  return h;
}
function piGroupPane(d){
  var gs=d.groups||[];
  var h='<div class="sec-h">🔀 投料组（'+gs.length+' · 源配方组名不随推，生产按组号 + BOM 投料顺序执行）</div>';
  if(!gs.length){return h+'<div class="empty">无投料组</div>';}
  gs.forEach(function(g){
    h+='<div style="border:1px solid #e5e7eb;border-radius:10px;padding:8px 12px;margin-bottom:8px"><b>'+esc(g.name)+'</b> <span style="color:#9ca3af;font-size:11px">'+g.member_count+' 项</span>'
      +'<div style="font-size:11.5px;color:#374151;margin-top:4px">'+g.members.map(esc).join('；')+'</div></div>';
  });
  return h;
}
/* 工艺 + CCP（收端补 6 列后 limit_value/method/judge 可见）+ 产出 */
function piProcPane(d){
  var h='<div class="sec-h">🔥 工艺参数（'+d.process.length+' 道 · C 档修正卡）</div>';
  if(d.process.length){
    h+='<table class="sp"><thead><tr><th>#</th><th>工序</th><th>CCP</th><th>温度</th><th>时间</th><th>设备（C 档设备族）</th><th>要点</th><th>投料组</th></tr></thead><tbody>';
    d.process.forEach(function(p){
      var ccpTag='—';
      if(p.ccp_type==='ccp'){ccpTag='<span style="display:inline-block;padding:0 8px;border-radius:6px;background:#fee2e2;color:#dc2626;font-weight:700;font-size:11px">'+(p.ccp_no||'CCP')+'</span>';}
      else if(p.ccp_type==='key'){ccpTag='<span style="display:inline-block;padding:0 8px;border-radius:6px;background:#fef3c7;color:#b45309;font-weight:600;font-size:11px">关键</span>';}
      h+='<tr><td>'+p.step_no+'</td><td><b>'+esc(p.name)+'</b></td><td>'+ccpTag+'</td><td>'+esc(p.temp_req||'—')+'</td><td>'+esc(p.time_req||'—')+'</td><td style="font-size:11px">'+esc(p.equipment||'—')+'</td><td style="font-size:11px;color:#6b7280">'+esc(p.key_point||'')+'</td><td>'+(p.feeding_group?'G'+p.feeding_group:'—')+'</td></tr>';
    });
    h+='</tbody></table>';
  }else{h+='<div class="empty">无工艺</div>';}
  h+='<div class="sec-h">🎯 控制点（CCP · '+d.control.length+' · 参数不随档修正）</div>';
  if(d.control.length){
    h+='<table class="sp"><thead><tr><th>控制点</th><th>级别</th><th>限值（limit_value）</th><th>方法</th><th>判定</th><th>频次</th><th>标准</th></tr></thead><tbody>';
    d.control.forEach(function(c){
      h+='<tr><td><b>'+(c.ccp_no?esc(c.ccp_no)+' · ':'')+esc(c.title)+'</b></td><td>'+esc(c.level)+'</td><td><b style="color:#b45309">'+esc(c.limit_value||'—')+'</b></td><td style="font-size:11px">'+esc(c.method||'—')+'</td><td style="font-size:11px">'+esc(c.judge||'—')+'</td><td>'+esc(c.freq||'—')+'</td><td>'+esc(c.standard_name||'—')+'</td></tr>';
      if(c.descr){h+='<tr><td colspan="7" style="font-size:11px;color:#6b7280">'+esc(c.descr)+'</td></tr>';}
    });
    h+='</tbody></table>';
  }else{h+='<div class="empty">无控制点</div>';}
  h+='<div class="sec-h">📦 产出物</div>';
  if(d.output.length){
    h+='<table class="sp"><thead><tr><th>产出物（生产料品）</th><th>规格</th><th>数量</th><th>单位</th><th>出品率</th></tr></thead><tbody>';
    d.output.forEach(function(o){
      h+='<tr><td><b>'+esc(o.name)+'</b><div style="font-size:10px;color:#b45309;font-family:monospace">'+esc(o.code||'')+'</div></td><td>'+esc(o.spec||'—')+'</td><td><b>'+num4(o.quantity)+'</b></td><td>'+esc(o.unit||'kg')+'</td><td>'+num4(o.yield_rate)+'%</td></tr>';
    });
    h+='</tbody></table>';
  }else{h+='<div class="empty">无产出</div>';}
  return h;
}
/* C 档中试镜像数据块（放大链：换算因子/损耗曲线/工艺规则来源与值 · 全部示意·经验·待实测） */
function piScalePane(d){
  var r=d.recipe, sc=r.scale||{}, sr=sc.range||{}, ld=sc.loss_detail||{};
  var h='<div class="sec-h">📐 放大链 · C 档 '+num4(r.config_batch_weight)+'kg 中试镜像<span style="font-weight:400;color:#9ca3af;font-size:11px">（复用智味 scale_* 放大模型 C 中试档 · 值均“示意·经验·待实测”）</span></div>';
  h+='<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">'
    +'<div style="background:#F0F9EB;border-radius:10px;padding:8px 14px;text-align:center"><div style="font-size:10.5px;color:#666">档位</div><b>'+(esc((sr.tiers||[]).join('/'))||'C')+'</b></div>'
    +'<div style="background:#eff6ff;border-radius:10px;padding:8px 14px;text-align:center"><div style="font-size:10.5px;color:#666">表法批量</div><b>'+num4(sr.cap_kg||r.config_batch_weight)+' kg</b></div>'
    +'<div style="background:#fff;border:1px solid #E8E8E5;border-radius:10px;padding:8px 14px;text-align:center"><div style="font-size:10.5px;color:#666">换算</div><b>100kg ×'+(ld.factor?esc(String(ld.factor)):'10')+' → kg 4 位</b></div>'
    +'<div style="background:#fff;border:1px solid #E8E8E5;border-radius:10px;padding:8px 14px;text-align:center"><div style="font-size:10.5px;color:#666">蒸发 e（档锚取数）</div><b>'+num4((ld.evap||{}).rate*100||0)+'%</b><span class="dim-badge">待实测</span></div>'
    +'<div style="background:#fff;border:1px solid #E8E8E5;border-radius:10px;padding:8px 14px;text-align:center"><div style="font-size:10.5px;color:#666">净投守恒</div><b>'+num4(sc.bom_sum_kg)+' kg / '+num4(r.config_batch_weight)+' = '+num4(((parseFloat(r.config_batch_weight)||0)>0)?((sc.bom_sum_kg||0)/(parseFloat(r.config_batch_weight)||1)):0)+'</b></div></div>';
  if(ld.evap){h+='<div class="sec-h" style="margin-top:6px">💧 蒸发/残留 C 档通道</div><div class="trace">档锚 e≈'+num4((ld.evap.rate||0)*100)+'% · basis='+esc((ld.evap.basis||'')==='experience'?'experience（经验）':(ld.evap.basis||'—'))+' · '+(esc(ld.evap.note||'')||'示意·经验·待实测')+'</div>';}
  var wItems=ld.w_items||[];
  if(wItems.length){h+='<div class="sec-h">🥬 剔废损耗（C 档 · 跨档同值假设 · 待 C 档实测分档）</div>';
    h+='<table class="sp"><thead><tr><th>#</th><th>损耗率</th><th>说明</th></tr></thead><tbody>';
    wItems.forEach(function(w,i){h+='<tr><td>'+(i+1)+'</td><td><b>'+(parseFloat(w.w_rate||0)*100)+'%</b></td><td style="font-size:11px;color:#6b7280">'+esc(w.note||'—')+'</td></tr>';});
    h+='</tbody></table>';
  }
  var rules=ld.rules||[];
  if(rules.length){h+='<div class="sec-h">⚙️ 工艺修正规则（B 小试 → C 中试 · '+rules.length+' 条 · 示意·品种外推·待中试实测）</div>';
    h+='<table class="sp"><thead><tr><th>规则</th><th>参数</th><th>方向</th><th>形态</th><th>说明</th></tr></thead><tbody>';
    rules.forEach(function(rl){
      h+='<tr><td style="font-family:monospace;font-size:11px">'+esc(rl.code)+'</td><td>'+esc(rl.name||rl.param)+'</td><td>'+esc((rl.from_tier||'B')+'→'+(rl.to_tier||'C'))+'</td><td>'+esc(rl.form||'')+'</td><td style="font-size:11px;color:#6b7280">'+esc(rl.note||'')+'</td></tr>';
    });
    h+='</tbody></table>';
  }
  h+='<div class="mirror" style="margin-top:10px">📦 C 档卡口径：'+esc(ld.note||'')+' —— 工艺行温度/时间修正值带“C 档×k / ΔT=0”徽标（见 🔥 工艺页签），CCP/终点参数不随档修正（铁律）</div>';
  return h;
}
function piFlowPane(d){
  var r=d.recipe;
  var h='<div class="sec-h">🔄 生命周期（镜像状态）</div>'
    +'<div style="font-size:12px;line-height:1.9">当前：'+piBadge(r.status)+'（落库=in_use 镜像）<br>变更冻结：策元镜像由智味下发，策元不改配方内容——变更请回智味源配方（'+esc(r.source_code||'—')+'）走版本链派生新版本重推，保持镜像只读。</div>'
    +'<div class="sec-h">🕘 流转留痕</div>';
  (d.trace||[]).slice(0,15).forEach(function(t){h+='<div class="trace">'+esc(t.created_at)+' · '+esc(t.created_name)+' · <b>'+esc(t.step)+'</b> '+esc(t.result||'')+(t.opinion?' — DEP '+esc(t.opinion):'')+'</div>';});
  if(!(d.trace||[]).length){h+='<div class="empty">无留痕</div>';}
  return h;
}
/* ===== YZ02 中试执行 · 批次台账骨架（M1 · 2026-09-09 实施批 · D-录1/D-归1）
 * 理论=镜像 recipe_bom C 档 kg 行值直读（config_batch_weight=下发目标量 T，零换算、禁手填、禁 100kg×10 二次放大）
 * 台账三态卡：planned ⏳计划 / running 🔵执行中（submitted/confirmed/archived 状态位预留 M2/M3）
 * 存储：浏览器 localStorage 草稿轨（D-模1 A案：策元不建同构表，事实源=智味；提交回传= M2 EngineAuth） */
function pxNow(){var d=new Date();function p(x){return x<10?'0'+x:''+x;}return d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate());}
function pxKey(rid){return 'cy_pilot_ledger_'+rid;}
function pxLoad(rid){try{var v=JSON.parse(localStorage.getItem(pxKey(rid))||'[]');return Array.isArray(v)?v:[];}catch(e){return [];}}
function pxSave(rid,a){try{localStorage.setItem(pxKey(rid),JSON.stringify(a));}catch(e){}}
function pxTag(s){var m={planned:['⏳ 计划','planned'],running:['🔵 执行中','running'],submitted:['🟢 已反馈','done'],confirmed:['✅ 研发确认','done'],archived:['📦 归档','archived']};var x=m[s]||[s,'planned'];return '<span class="px-tag '+x[1]+'">'+x[0]+'</span>';}
function piPilotPane(d){
  var r=d.recipe, batches=pxLoad(r.id);
  window.PX_D=d;
  var h='<div class="px-top"><div style="font-size:15px;font-weight:700">🏭 中试执行 · 批次台账</div>'
    +'<span style="font-size:11px;color:#6b7280">'+esc(r.code)+' ↔ 源 '+esc(r.source_code||'—')+' · C 档 '+num4(r.config_batch_weight)+'kg</span>'
    +(batches.length?('<span class="badge" style="background:#eff6ff;color:#1d4ed8">×'+batches.length+' 批次</span>'):'')
    +'<div style="margin-left:auto"></div>'
    +(r.status==='in_use'?'<button class="px-btn" onclick="pxBuild('+r.id+')">➕ 建批次</button>':'<span class="px-tip">镜像非 in_use，不可建批</span>');
  h+='</div>';
  h+='<div class="px-note">理论自动带：镜像 <b>recipe_bom C 档 kg 行值直读</b>（'+num4(r.config_batch_weight)+'kg · 零换算·禁手填·禁复用智味 100kg×10 二次放大，D-归1）；理论列<b>只读</b>（收尾 gate 前置）。台账三态：⏳ 计划 / 🔵 执行中 / 🟢 已反馈（M2 提交后）；submitted / confirmed / archived 状态位预留。</div>';
  if(!batches.length){h+='<div class="px-empty">⏳ 尚无执行批次 —— 点「➕ 建批次」建第 1 批（理论自动带 '+num4(r.config_batch_weight)+'kg）</div>';}
  else{
    h+='<div class="px-grid">';
    batches.forEach(function(b){h+=pxCard(d,b);});
    h+='</div>';
  }
  return h;
}
function pxCard(d,b){
  var rows=(b.theory||[]);
  var h='<div class="px-card"><div class="pc-hd"><b>'+esc(b.code)+' · 第 '+b.no+' 批</b>'+pxTag(b.status)
    +'<span style="margin-left:auto;font-size:11px;color:#9ca3af">👤 '+esc(b.executor||'—')+' · 📅 '+esc(b.execDate||'—')+'</span></div>'
    +'<div class="pc-bd"><div class="px-kv"><div>理论总量（只读）<b>'+num4(b.theoryTotal)+' kg</b></div><div>理论行<b>'+rows.length+' 行</b></div><div>状态位<b>submitted/confirmed/archived 预留</b></div></div>'
    +'<table class="px-tbl"><thead><tr><th>#</th><th>物料（生产料品）</th><th>理论 kg（镜像直读 · 只读）</th><th>单位</th></tr></thead><tbody>';
  rows.forEach(function(t,i){
    h+='<tr><td>'+(i+1)+'</td><td>'+esc(t.material_name)+'<div style="font-size:10px;color:#185fa5;font-family:monospace">'+esc(t.material_code||'')+'</div></td>'
      +'<td><input value="'+esc(num4(t.quantity))+' kg" readonly></td><td>'+esc(t.unit||'kg')+'</td></tr>';
  });
  h+='</tbody></table>';
  var sum=0; rows.forEach(function(t){sum+=(parseFloat(t.quantity)||0);});
  h+='<div class="px-sum">Σ 理论行 '+num4(sum)+' kg ≈ theory_total '+num4(b.theoryTotal)+' kg（±0.1 取整漂移校验）</div>';
  h+='<div class="px-acts">';
  if(b.status==='planned'){h+='<button class="px-mini p" onclick="pxStart('+d.recipe.id+','+b.no+')">▶ 开始执行</button>';}
  else if(b.status==='running'){
    if(b.feedback){h+='<span class="px-tip">📨 反馈已录 · 待回传（M2 中继）</span>';}
    else{h+='<button class="px-mini p" onclick="pxFbOpen('+d.recipe.id+','+b.no+')">📝 录反馈（F1-F7）</button>';}
  }
  else if(b.status==='submitted'){
    h+=pxFbCardSum(b);
    if(b.relay==='error'){h+='<button class="px-mini p" onclick="pxFbRelay('+d.recipe.id+','+b.no+')">↻ 重试回传</button>';}
  }
  else{h+='<span class="px-tip">只读（研发确认 / 归档）</span>';}
  h+='</div></div></div>';
  return h;
}
/* 已反馈批次卡内只读摘要（事实不可篡改 · t5 总则 8：提交后只读，修订走追加轮） */
function pxFbCardSum(b){
  var f=b.feedback||{};
  var cc=f.conclusion_code||'—';
  var cTxt={pass:'🟢 达标',partial:'🟡 基本达标（需微调）',fail:'🔴 不达标'}[cc]||esc(cc);
  var rel=b.relay==='ok'?'<span class="px-tag done">↩ 已回流智味</span>'
        :(b.relay==='error'?'<span class="px-tag running">↩ 回传失败 · 待重试</span>'
          :'<span class="px-tag planned">📨 待回传（M2 中继）</span>');
  var h='<div style="font-size:11px;color:#6b7280;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:5px 9px;margin-bottom:6px">'
    +'<div style="margin-bottom:3px">'+rel+'　判定 '+cTxt
    +' · 实际产出 '+(f.actual_total!=null?num4(f.actual_total)+' kg':'—')
    +' · 收率 '+(f.yield_rate!=null?num4(f.yield_rate)+'%':'—')
    +' · 问题 '+(f.issues?f.issues.length:0)+' 条'
    +' · 口感5维 '+(f.taste&&f.taste.quality?f.taste.quality.length:0)+' 项</div>'
    +(b.relay==='error'&&b.relayMsg?('<div style="color:#b91c1c;font-size:10.5px;margin-top:2px">❌ 回传失败：'+esc(b.relayMsg)+'（载荷已保留 · 可点「↻ 重试回传」）</div>'):'')
    +'<div style="color:#9ca3af;font-size:10.5px">👤 '+(f.submitted_by||'—')+' · 📅 '+(f.submitted_at||'—')+' · 回传智味 '+esc(((f.recipe&&f.recipe.source_code)||'—'))+'（事实源=智味 · 已确认反馈只读）</div>'
    +'</div>';
  return h;
}
function pxBuild(rid){
  var d=window.PX_D; if(!d){toast('请先打开镜像配方详情');return;}
  var r=d.recipe, rows=d.bom||[];
  var no=pxLoad(rid).length+1;
  var ov=document.createElement('div'); ov.className='px-d400-ov'; ov.id='px-build-ov';
  var th='';
  rows.forEach(function(t,i){
    th+='<tr><td>'+(i+1)+'</td><td>'+esc(t.material_name)+'</td><td><input value="'+esc(num4(t.quantity))+' kg" readonly></td><td>'+esc(t.unit||'kg')+'</td></tr>';
  });
  ov.innerHTML='<div class="px-d400" style="width:min(720px,94vw)"><h3>➕ 建执行批次（理论自动带 · 只读）</h3>'
    +'<div class="px-f">'
    +'<div><label>批次标识</label><input value="'+esc(r.code)+' · 第 '+no+' 批" readonly></div>'
    +'<div><label>理论总量（镜像直读）</label><input value="'+num4(r.config_batch_weight)+' kg（config_batch_weight · 零换算）" readonly></div>'
    +'<div><label>执行日期</label><input type="date" id="px-ed" value="'+pxNow()+'"></div>'
    +'<div><label>执行人</label><input id="px-ex" value="'+esc(PX_USER||'')+'"></div>'
    +'</div>'
    +'<div style="font-size:12px;font-weight:600;margin:4px 0">理论投料行（镜像直读 · 禁手填 · '+rows.length+' 行）</div>'
    +'<table class="px-tbl"><thead><tr><th>#</th><th>物料（生产料品）</th><th>理论 kg</th><th>单位</th></tr></thead><tbody>'+th+'</tbody></table>'
    +'<div class="px-acts"><button class="px-mini" onclick="document.getElementById(\'px-build-ov\').remove()">取消</button>'
    +'<button class="px-mini p" onclick="pxCreateBatch('+rid+')">✅ 确认建批（⏳ 计划）</button></div></div>';
  document.body.appendChild(ov);
}
function pxCreateBatch(rid){
  var d=window.PX_D; if(!d){return;}
  var r=d.recipe;
  var ed=document.getElementById('px-ed'); var ex=document.getElementById('px-ex');
  var exec=ex?ex.value.trim():''; if(!exec){toast('请填执行人');if(ex){ex.focus();}return;}
  var list=pxLoad(rid); var no=list.length+1;
  list.push({
    no:no, code:r.code, recipeId:rid, status:'planned',
    execDate:(ed&&ed.value)||pxNow(), executor:exec,
    theoryTotal:(parseFloat(r.config_batch_weight)||1000),
    theory:(d.bom||[]).map(function(t){return {material_code:t.material_code,material_name:t.material_name,quantity:(parseFloat(t.quantity)||0),unit:t.unit||'kg'};}),
    createdAt:pxNow()
  });
  pxSave(rid,list);
  var el=document.getElementById('px-build-ov'); if(el){el.remove();}
  toast('✅ 已建 '+r.code+' · 第 '+no+' 批（⏳ 计划 · 理论自动带 '+num4(r.config_batch_weight)+'kg）');
  piOpen(PI_CUR);
}
function pxStart(rid,no){
  var list=pxLoad(rid);
  for(var i=0;i<list.length;i++){
    if(list[i].no===no&&list[i].status==='planned'){
      list[i].status='running'; list[i].startedAt=pxNow(); pxSave(rid,list);
      toast('🔵 批次 '+list[i].code+' · 第 '+no+' 批 已开始执行');
      piOpen(PI_CUR); return;
    }
  }
  toast('未找到计划态批次',1);
}
/* ===== YZ02 中试反馈录入（M2 · t3 · F1-F7 d1280 主编辑弹窗 · t5 稿 8 总则落地）=====
 * 提交载荷 p 存于批次行（localStorage 草稿轨，D-模1 A案）；回传智味 = M2 闭环（t5：EngineAuth 中继
 * POST /api/pilot/feedback → 智味 formal_pilot_feedback 落 1 行）——本文件 pxFbCommit 置 b.status='submitted' + relay='pending'，
 * 中继成功由闭环实现改 relay='ok'。AI 只出草案人确认；事实不可篡改（提交后只读）。 */
var PX_FB_DLG=null, PX_FB_CTX=null, PX_FB_ROWS=[], PX_FB_TRIM=-1, PX_FB_GENMODE='manual', PX_FB_CAPS={};
var PX_TASTE_DIMS=[['色泽','外观均匀诱人'],['香气','纯正浓郁'],['滋味','协调适口'],['口感','质地合适'],['整体协调','风味平衡']];
var PX_INT_DIMS=[['辣度','0 不辣 · 5 适中 · 10 爆辣'],['麻度','0 不麻 · 5 适中 · 10 特麻'],['咸度','0 不咸 · 5 适中 · 10 很咸'],['鲜度','0 不鲜 · 5 适中 · 10 很鲜'],['香气强度','0 无 · 5 适中 · 10 很强']];
var PX_CONC=[['pass','达标','🟢'],['partial','基本达标（需微调）','🟡'],['fail','不达标','🔴']];
var PX_CONC_ACT={pass:'✅ 达标 → 可推进转量产评估',partial:'🟡 基本达标 → 将发起配方调整建议（formal_change 草稿 · 研发复核）',fail:'🔴 不达标 → 阻断转量产，需整改后复试'};
function pxNum(v){var n=parseFloat(v);return isNaN(n)?NaN:n;}
function pxFx(v,dp){var n=parseFloat(v);if(isNaN(n))return '—';return n.toFixed(dp==null?2:dp);}
/* 自绘弹窗（页面级 · 对齐智味 openDlg · d1280/f4grid 由 app-modal.css 提供） */
function pxOpenDlg(title,bodyHtml,sizeCls){
  var cls=sizeCls==='d1280'||sizeCls==='wide'?' d1280':(sizeCls?' '+sizeCls:'');
  var h='<div class="se-dlg'+cls+'"><div class="db"><div class="dt">'+title+'<button class="dx" type="button" onclick="pxCloseDlg()">✕</button></div><div class="db-body">'+bodyHtml+'</div></div></div>';
  var wrap=document.createElement('div'); wrap.innerHTML=h; var d=wrap.firstChild;
  d.addEventListener('click',function(ev){if(ev.target===d){pxCloseDlg();}});
  document.body.appendChild(d); PX_FB_DLG=d;
  if(window.SearchSelect){SearchSelect.upgradeDom();}
  if(window.AstAuto){AstAuto.upgrade(d);}
  if(window.SE){SE.cfg=window.SE_CFG||[];}
  return d;
}
function pxCloseDlg(){if(PX_FB_DLG){var d=PX_FB_DLG;PX_FB_DLG=null;try{d.remove();}catch(e){}}}
/* 📝 录反馈入口（🔵 执行中批次行） */
function pxFbOpen(rid,no){
  var d=window.PX_D; if(!d){toast('请先打开镜像配方详情');return;}
  var list=pxLoad(rid), b=null;
  for(var i=0;i<list.length;i++){if(list[i].no===no){b=list[i];break;}}
  if(!b){toast('批次不存在');return;}
  if(b.status!=='running'){toast('仅 🔵 执行中批次可录反馈');return;}
  if(b.feedback){toast('本批已录反馈（提交后只读）——修订走追加轮');return;}
  var r=d.recipe, rows=d.bom||[];
  PX_FB_CTX={rid:rid,no:no,b:b,r:r,rows:rows};
  PX_FB_ROWS=[];PX_FB_TRIM=-1;PX_FB_GENMODE='manual';PX_FB_CAPS={};
  var theoSum=0;
  rows.forEach(function(t){theoSum+=(parseFloat(t.quantity)||0);});
  /* AI 三件套字段清单（SE.cfg · ast-auto/enum-assist 已随弹窗注入） */
  window.SE_CFG=[
    {name:'fb_taster',label:'品评人',type:'text'},
    {name:'fb_summary',label:'综合评价',type:'textarea'},
    {name:'fb_conc_note',label:'判定说明',type:'textarea'},
    {name:'fb_loss_note',label:'损耗实测说明',type:'textarea'},
    {name:'fb_opt_draft',label:'AI 调整建议草案',type:'textarea'},
    {name:'fb_remark',label:'备注',type:'textarea'}
  ];
  if(window.SE){SE.cfg=window.SE_CFG;}
  var rowHtml='', trimIdx=-1;
  rows.forEach(function(t,i){
    if(parseFloat(t.wastage_rate)>0&&trimIdx<0){trimIdx=i;}
    var trim=trimIdx===i;
    rowHtml+='<tr id="fb-r-'+i+'"'+(trim?' class="fb-trim"':'')+'>'
      +'<td>'+(i+1)+'</td>'
      +'<td><b>'+esc(t.material_name)+'</b><div style="font-size:10px;color:#185fa5;font-family:monospace">'+esc(t.material_code||'')+'</div></td>'
      +'<td>'+(trim?'<span class="pxfb-tag net" title="剔废料：录净投 kg + 实测 w%（毛由系统派生，禁手填）">剔废·投净</span>':'<span class="pxfb-tag gross">毛料直投</span>')+'</td>'
      +'<td><input value="'+esc(num4(t.quantity))+' kg" readonly title="镜像 C 档 kg 直读 · 禁手填"></td>'
      +'<td><input type="number" id="fb-a-'+i+'" min="0" step="0.001" placeholder="'+(trim?'净投 kg':'实际 kg')+'" style="width:106px" oninput="pxFbReCalc()"></td>'
      +'<td>'+(trim?'<input type="number" id="fb-w-'+i+'" min="0" max="99.99" step="0.01" placeholder="实测 w%" style="width:92px" oninput="pxFbReCalc()">':'<span style="color:#bbb">—</span>')+'</td>'
      +'<td>'+(trim?'<span id="fb-g-'+i+'" class="pxfb-gross">—</span><div id="fb-t-'+i+'" style="font-size:10px;color:#b45309">剔废 —</div>':'<span style="color:#bbb">—</span>')+'</td>'
      +'<td><span class="pxfb-dev" id="fb-d-'+i+'">—</span></td>'
      +'</tr>';
  });
  PX_FB_TRIM=trimIdx;
  var h='<div class="ff-ai-bar">'
    +'<span class="ff-ai-t">🤖 AI 辅助录入</span>'
    +'<button type="button" class="ai-btn" onclick="if(window.SE){SE.voiceDraft(\'\')}">🎤 语音转写</button>'
    +'<button type="button" class="ai-btn b" onclick="if(window.SE){SE.extract(\'image\')}">📷 拍照提取</button>'
    +'<button type="button" class="ai-btn c" onclick="if(window.SE){SE.extract(\'text\')}">📄 文本提取</button>'
    +'<span class="ff-ai-note">AI 只出草案 · 人确认回填 · 本版人工录入，自动采集二期实施</span></div>'
    +'<div class="pxfb-top-err" id="fb-top-err"></div>';
  /* ① 区块 A：批头带（只读 · f4grid 4 列满行） */
  h+='<div class="f4grid">'
    +'<div class="f4i"><label>中试批次号</label><input value="'+esc(b.code)+' · 第 '+b.no+' 批" readonly></div>'
    +'<div class="f4i"><label>镜像配方</label><input value="'+esc(r.code)+' ↔ '+esc(r.source_code||'—')+'" readonly></div>'
    +'<div class="f4i"><label>批量 kg（只读）</label><input value="'+num4(b.theoryTotal||r.config_batch_weight)+'" readonly></div>'
    +'<div class="f4i"><label>状态</label><input value="🔵 执行中（running）" readonly></div>'
    +'</div>'
    +'<div class="pxfb-ro-hint">理论 '+num4(r.config_batch_weight)+'kg = 镜像 C 档 kg 行值直读（零换算 · 禁手填）· 请录实际事实值 · AI 草案须人确认 · 本版人工录入，自动采集（设备/仪表取数）待二期实施</div>';
  /* ② 区块 B：F1 理论 vs 实际投料对照表（独立整宽块） */
  h+='<div class="pxfb-blk"><div class="pxfb-sec">B · F1 实际投料对照<span class="pxfb-stip">理论只读自动带 · 实际人录 · 偏差自动算（超阈 ±2% 红 ⚠）· 剔废料不入锅不占锅容</span></div>'
    +'<div style="padding:0 10px"><table class="pxfb-t"><thead><tr><th>#</th><th>物料（生产料品）</th><th>形态</th><th>理论 kg（只读）</th><th>实际 kg（人录）</th><th>实测 w%</th><th>派生毛/剔废 kg（只读）</th><th>偏差%（自动）</th></tr></thead><tbody>'
    +rowHtml
    +'</tbody></table></div>'
    +'<div class="pxfb-sumrow">Σ 理论 <b id="fb-theo">'+num4(theoSum)+'</b> kg ｜ Σ 实际净投 <b id="fb-sumA">—</b> kg ｜ 勾稽差 <b id="fb-sumDev">—</b><span id="fb-sumMsg" style="margin-left:8px;font-weight:400;font-size:10.5px"></span></div>'
    +'</div>';
  /* ③ 区块 C：F2 收率 + F3 分通道损耗（f4grid + 损耗通道行） */
  h+='<div class="pxfb-blk"><div class="pxfb-sec">C · F2 收率 + F3 分通道损耗<span class="pxfb-stip">收率=实际产出÷Σ入锅净投（防毛投虚高）· 剔废料净投不重进蒸发（同 1kg 只走一通道）</span></div>'
    +'<div class="f4grid">'
    +'<div class="f4i"><label>实际产出 kg</label><input type="number" id="fb-out" min="0" step="0.001" placeholder="如 979" oninput="pxFbReCalc()" style="flex:1"></div>'
    +'<div class="f4i"><label>C0 锅残实称 kg</label><input type="number" id="fb-c0" min="0" step="0.001" value="0" oninput="pxFbReCalc()" style="flex:1"></div>'
    +'<div class="f4i"><label>收率 %（自动）</label><input id="fb-yield" value="—" readonly></div>'
    +'<div class="f4i"><label>入锅净投 kg</label><input id="fb-netin" value="—" readonly></div>'
    +'<div class="f4m"><label>损耗实测说明</label><textarea id="fb-lossnote" name="fb_loss_note" placeholder="分通道量纲/实称位置（选填，如：剔废去皮实称 / 蒸发按投-出反推 / C0 出锅实称）"></textarea></div>'
    +'<div class="f4m" style="align-self:stretch;min-height:72px"><label style="align-self:flex-start;padding-top:20px">分通道损耗（自动）</label><div id="fb-loss" style="font-size:12px;line-height:1.9;padding:8px 0;color:#374151">剔废：—<br>蒸发残留(反推)：—<br>C0：—</div></div>'
    +'</div>'
    +'<div class="pxfb-hint" id="fb-lossWarn" style="display:none"></div>'
    +'</div>';
  /* ④ 区块 D：F5 口感品评（品质 5 维评分条 + 强度剖面 · 主稿 §3.2/§7.2 F5） */
  h+='<div class="pxfb-blk"><div class="pxfb-sec">D · F5 口感品评<span class="pxfb-stip">品质 5 维 1-10 必评（与小试基准同维）· 强度 0-10 可选 · 备注随维可填</span></div>';
  PX_TASTE_DIMS.forEach(function(dm,i){
    h+='<div class="pxfb-ratrow"><div class="lb">'+(i+1)+'. '+dm[0]+'<small>'+dm[1]+'</small></div>'
      +'<div class="caps" id="fb-caps-q'+i+'">'+pxCapsHtml(1,10)+'</div>'
      +'<input class="nt" id="fb-note-q'+i+'" placeholder="本维备注（选填）" style="width:170px"></div>';
  });
  h+='<div class="f4grid" style="margin-top:6px"><div class="f4m"><label>综合评价 *</label><textarea id="fb-summary" name="fb_summary" placeholder="一句话色香味体综合评价（必填）"></textarea></div></div>';
  h+='<div class="pxfb-sec" style="margin-top:10px">强度剖面<span class="pxfb-stip">0-10 · 强度=有多强（与品质互补）· 可选</span></div>';
  PX_INT_DIMS.forEach(function(dm,i){
    h+='<div class="pxfb-ratrow"><div class="lb">'+dm[0]+'<small style="color:#9ca3af">'+dm[1]+'</small></div>'
      +'<div class="caps" id="fb-caps-i'+i+'">'+pxCapsHtml(0,10)+'</div>'
      +'<div style="font-size:10px;color:#9ca3af;padding-top:7px" id="fb-iv-'+i+'">未评</div></div>';
  });
  h+='</div>';
  /* ⑤ 区块 E：F6 达标判定 + 品评人（主稿 §3.1/§7.2 F6 · 品评人为补充字段不占 F 编号） */
  h+='<div class="pxfb-blk"><div class="pxfb-sec">E · F6 达标判定 + 品评人</div>'
    +'<div class="f4grid">'
    +'<div class="f4i f4s2"><label>达标判定 *</label><select id="fb-conclusion" name="fb_conclusion" data-noai="1" onchange="pxFbJudge()">'+pxOpts(PX_CONC,'')+'</select></div>'
    +'<div class="f4i f4s2"><label>品评人</label><div class="ast-wrap"><input id="fb-taster" name="fb_taster" value="'+esc(PX_USER||'')+'"></div></div>'
    +'</div>'
    +'<div class="pxfb-hint" id="fb-judge-hint">请选择达标判定（pass/partial/fail）——切换即时显示驱动动作</div>'
    +'<div class="f4grid"><div class="f4m"><label>判定说明</label><textarea id="fb-concnote" name="fb_conc_note" placeholder="partial/fail 必填：说明未达标点/需调整项（如：收率低于理论、蒸发高于经验）"></textarea></div></div>'
    +'<div class="pxfb-ro-hint" style="margin-top:2px">判定由研发复核生效；AI 判定草案仅建议不自动落库（本版人工录入）</div>'
    +'</div>';
  /* ⑥ 区块 F：F7 问题与 AI 建议草案 + 备注（主稿 §7.2 F7 · F4 工艺差异经本区问题行承载 · 备注为附注不占 F 编号） */
  h+='<div class="pxfb-blk"><div class="pxfb-sec">F · F7 问题与 AI 建议草案 + 备注<span class="pxfb-stip">问题行 0..N（承载 F4 工艺/批量偏差异常项）· 🤖 只出草案人确认 · 判定 partial/fail 或超阈项存在将提示发起调整草稿</span></div>'
    +'<div style="padding:0 10px;display:flex;gap:8px;align-items:center;margin-bottom:6px">'
    +'<button type="button" class="px-mini" onclick="pxFbIssueAdd()">➕ 新增问题行</button>'
    +'<span style="font-size:10.5px;color:#9ca3af">级别：ⓘ 提示 / ⚠ 警告 / 🚨 严重 · 来源：投料/工艺/设备/口感/检测/其他</span></div>'
    +'<div id="fb-issues"></div>'
    +'</div>';
  h+='<div class="pxfb-blk"><div class="pxfb-sec">🤖 AI 调整建议草案（只出草案 · 人确认）</div>'
    +'<div style="padding:0 10px"><div style="display:flex;gap:8px;align-items:center;margin-bottom:6px;flex-wrap:wrap">'
    +'<button type="button" class="px-mini p" id="fb-ai-btn" onclick="pxFbAiSuggest()">🤖 AI 生成调整建议草案</button>'
    +'<span class="pxfb-ai-note" id="fb-ai-st">聚合本批已录（投料偏差/收率损耗/口感/判定/问题）→ AI 结构化建议；草案不自动落库</span></div>'
    +'<textarea class="pxfb-draft" id="fb-ai-draft" name="fb_opt_draft" placeholder="（AI 草案生成在此，可编辑；或人工填写 → 按 manual 留痕）"></textarea>'
    +'</div></div>';
  h+='<div class="f4grid" style="margin-top:10px"><div class="f4m"><label>备注</label><textarea id="fb-remark" name="fb_remark" placeholder="其他说明（选填）"></textarea></div></div>';
  /* 底部按钮（自绘弹窗禁原生 confirm） */
  h+='<div class="pxfb-foot"><span style="font-size:10.5px;color:#9ca3af;margin-right:auto">提交后本批反馈=只读档案（修订走追加轮）</span>'
    +'<button type="button" class="btn g" onclick="pxCloseDlg()">取消</button>'
    +'<button type="button" class="btn p" id="fb-submit" onclick="pxFbSubmit()">💾 提交反馈</button></div>';
  pxOpenDlg('🏭 中试反馈录入 · '+esc(b.code)+' · 第 '+b.no+' 批', h, 'd1280');
  /* 行引用缓存 + 输入即时校验 */
  PX_FB_ROWS=rows.map(function(t,i){
    return {i:i,trim:i===PX_FB_TRIM,name:t.material_name,code:t.material_code||'',unit:t.unit||'kg',theo:(parseFloat(t.quantity)||0),row:document.getElementById('fb-r-'+i)};
  });
  PX_FB_ROWS.forEach(function(x){
    var el=document.getElementById('fb-a-'+x.i);
    if(el){el.addEventListener('change',pxFbReCalc);}
  });
  if(document.getElementById('fb-caps-q0')){pxFbCapBind('q');}
  if(document.getElementById('fb-caps-i0')){pxFbCapBind('i');}
  pxFbJudge();
  pxFbReCalc();
  /* 提交按钮：先即时校验（防空白提交） */
  if(document.getElementById('fb-submit')){
    document.getElementById('fb-submit').onclick=function(){
      if(PX_FB_GENMODE==='busy'){toast('🤖 AI 草案生成中，请稍候');return;}
      pxFbSubmit();
    };
  }
}
function pxOpts(list,sel){
  var h='<option value="">— 请选择 —</option>';
  list.forEach(function(x){h+='<option value="'+x[0]+'"'+(sel===x[0]?' selected':'')+'>'+x[2]+' '+x[1]+'</option>';});
  return h;
}
function pxCapsHtml(minV,maxV){
  var h='';
  for(var v=minV;v<=maxV;v++){h+='<span class="pxfb-cap" data-v="'+v+'">'+v+'</span>';}
  return h;
}
function pxFbCapBind(kind){
  var groups=document.querySelectorAll('[id^="fb-caps-'+kind+'"]');
  for(var gi=0;gi<groups.length;gi++){
    var g=groups[gi], caps=g.querySelectorAll('.pxfb-cap');
    for(var c=0;c<caps.length;c++){
      caps[c].onclick=(function(btn,g2,k){
        return function(){
          var v=parseInt(btn.getAttribute('data-v'),10);
          var all=g2.querySelectorAll('.pxfb-cap');
          for(var i=0;i<all.length;i++){all[i].classList.remove('on');}
          btn.classList.add('on');
          var m=(g2.id||'').match(/fb-caps-([qi])(\d+)$/);
          if(m){PX_FB_CAPS[m[1]+m[2]]=v;}
          if(k==='q'){pxFbReCalc();}
          var vi=document.getElementById('fb-iv-'+m[2]);
          if(vi&&m[1]==='i'){vi.textContent='已评 '+v;}
          pxFbJudge();
        };
      })(caps[c],g,kind);
    }
  }
}
/* 判定 select 联动：徽标预览 + 驱动动作提示 */
function pxFbJudge(){
  var s=document.getElementById('fb-conclusion');
  var hint=document.getElementById('fb-judge-hint');
  if(!s||!hint){return;}
  var v=s.value;
  if(!v){hint.className='pxfb-hint';hint.textContent='请选择达标判定（pass/partial/fail）——切换即时显示驱动动作';}
  else{hint.className='pxfb-hint'+(v==='fail'?' bad':(v==='partial'?' warn':''));hint.textContent=PX_CONC_ACT[v]||v;}
}
/* 问题行管理 */
function pxFbIssueAdd(){
  var box=document.getElementById('fb-issues');
  if(!box){return;}
  var idx=box.querySelectorAll('.pxfb-issue').length;
  var div=document.createElement('div');
  div.className='pxfb-issue';
  div.innerHTML='<div class="row1"><span style="font-size:11px;color:#6b7280">#'+(idx+1)+'</span>'
    +'<input type="text" data-k="title" placeholder="问题标题（🎤📌 已挂语音/助录）" name="fb_iss_title_'+idx+'">'
    +'<select data-k="sev" name="fb_iss_sev_'+idx+'" data-noai="1">'+pxOpts([['info','ⓘ 提示'],['warning','⚠ 警告'],['critical','🚨 严重']],'warning')+'</select>'
    +'<select data-k="src" name="fb_iss_src_'+idx+'" data-noai="1">'+pxOpts([['投料','投料'],['工艺','工艺'],['设备','设备'],['口感','口感'],['检测','检测'],['其他','其他']],'工艺')+'</select>'
    +'<button type="button" class="rm" title="移除本行" onclick="this.closest(\'.pxfb-issue\').remove();pxFbIssueRenum()">✕</button></div>'
    +'<div class="row2"><input type="text" data-k="cause" placeholder="原因（选填）" name="fb_iss_cause_'+idx+'">'
    +'<input type="text" data-k="measure" placeholder="措施（选填）" name="fb_iss_measure_'+idx+'"></div>';
  box.appendChild(div);
  if(window.AstAuto){AstAuto.upgrade(div);}
  pxFbIssueRenum();
}
function pxFbIssueRenum(){
  var box=document.getElementById('fb-issues');
  if(!box){return;}
  var rows=box.querySelectorAll('.pxfb-issue');
  for(var i=0;i<rows.length;i++){
    var n=rows[i].querySelector('.row1 span');
    if(n){n.textContent='#'+(i+1);}
  }
}
function pxFbIssues(){
  var out=[];var box=document.getElementById('fb-issues');
  if(!box){return out;}
  box.querySelectorAll('.pxfb-issue').forEach(function(r){
    var title=(r.querySelector('[data-k="title"]')||{}).value||'';
    if(!title.trim()){return;}
    out.push({
      title:title.trim(),
      severity:(r.querySelector('[data-k="sev"]')||{}).value||'warning',
      source:(r.querySelector('[data-k="src"]')||{}).value||'其他',
      cause:((r.querySelector('[data-k="cause"]')||{}).value||'').trim(),
      measure:((r.querySelector('[data-k="measure"]')||{}).value||'').trim()
    });
  });
  return out;
}
/* 即时重算：偏差/派生毛/Σ/收率/损耗通道（t5 六 R1-R9 · 自动带防手填） */
function pxFbReCalc(){
  if(!PX_FB_ROWS.length){return;}
  var i,x,act,wv,wn,gross,trimKg,dev,av;
  var R=PX_FB_ROWS, theoS=0, sumA=0;
  for(i=0;i<R.length;i++){
    x=R[i];theoS+=x.theo;
    var aEl=document.getElementById('fb-a-'+x.i);
    var actS=aEl?aEl.value:'';
    av=null;
    if(actS!==''&&!isNaN(parseFloat(actS))){av=parseFloat(actS);if(av<0){av=0;}}
    var wEl=document.getElementById('fb-w-'+x.i);
    var wS=wEl?wEl.value:'';
    gross=null;trimKg=null;dev=null;
    if(av!==null){
      if(x.trim){
        wn=(wS===''||isNaN(parseFloat(wS)))?NaN:parseFloat(wS);
        if(!isNaN(wn)&&wn>0&&wn<100){gross=av/(1-wn/100);trimKg=gross-av;}
        sumA+=av;
      }else{sumA+=av;}
      dev=x.theo>0?((av-x.theo)/x.theo*100):0;
    }
    var dEl=document.getElementById('fb-d-'+x.i);
    if(dEl){dEl.textContent=dev===null?'—':pxFx(dev,2)+'%';dEl.className='pxfb-dev'+(dev!==null&&Math.abs(dev)>2?' ov':'');}
    var gEl=document.getElementById('fb-g-'+x.i);
    if(gEl){gEl.textContent=gross===null?'—':(num4(gross)+' kg');}
    var tEl=document.getElementById('fb-t-'+x.i);
    if(tEl){tEl.textContent=trimKg===null?'剔废 —':'剔废 '+num4(trimKg)+' kg';}
  }
  var sumEl=document.getElementById('fb-sumA');
  if(sumEl){sumEl.textContent=num4(sumA);}
  var drift=theoS>0?((sumA-theoS)/theoS*100):0;
  var sEl=document.getElementById('fb-sumDev');
  if(sEl){sEl.textContent=num4(sumA-theoS)+' kg（'+(theoS>0?pxFx(drift,2)+'%':'—')+'）';}
  var msgEl=document.getElementById('fb-sumMsg');
  if(msgEl){
    msgEl.textContent='';
    if(Math.abs(drift)>5){msgEl.textContent='⚠ Σ 勾稽超 ±5% —— 提交将被拒，请核对逐行实际/停投';}
  }
  var outEl=document.getElementById('fb-out');
  var out=(outEl&&outEl.value!==''&&!isNaN(parseFloat(outEl.value)))?parseFloat(outEl.value):NaN;
  var c0El=document.getElementById('fb-c0');
  var c0=(c0El&&c0El.value!==''&&!isNaN(parseFloat(c0El.value)))?parseFloat(c0El.value):0;
  var yEl=document.getElementById('fb-yield');
  var nEl=document.getElementById('fb-netin');
  if(nEl){nEl.value=num4(sumA);}
  var yieldRate=null;
  if(!isNaN(out)&&out>=0&&sumA>0){yieldRate=out/sumA*100;}
  if(yEl){
    yEl.value=yieldRate===null?'—':(pxFx(yieldRate,2)+'%');
    yEl.style.color=(yieldRate!==null&&yieldRate>105)?'#dc2626':'';
  }
  var lossEl=document.getElementById('fb-loss');
  var warnEl=document.getElementById('fb-lossWarn');
  if(lossEl){
    var evap=null,evapR=null;
    if(!isNaN(out)&&!isNaN(c0)&&sumA>0&&out>=0&&c0>=0){evap=sumA-out-c0;evapR=evap/sumA*100;}
    var trimInfo='无剔废料';
    for(i=0;i<R.length;i++){
      if(R[i].trim){
        var awEl2=document.getElementById('fb-w-'+R[i].i);
        var avEl2=document.getElementById('fb-a-'+R[i].i);
        var av2=(avEl2&&avEl2.value!==''&&!isNaN(parseFloat(avEl2.value)))?parseFloat(avEl2.value):NaN;
        var w2=(awEl2&&awEl2.value!==''&&!isNaN(parseFloat(awEl2.value)))?parseFloat(awEl2.value):NaN;
        trimInfo=(!isNaN(av2)&&av2>0&&!isNaN(w2)&&w2>0&&w2<100)
          ?('w='+pxFx(w2,2)+'%（毛 '+num4(av2/(1-w2/100))+' − 净 '+num4(av2)+' = '+num4(av2/(1-w2/100)-av2)+' kg）')
          :((avEl2&&avEl2.value)?'录净投 + w% 后自动':'—');
        break;
      }
    }
    lossEl.innerHTML='剔废：'+trimInfo+'<br>'
      +'蒸发残留(反推)：'+(evap===null?'—':(num4(evap)+' kg · '+pxFx(evapR,2)+'%（入锅净量口径）'))+'<br>'
      +'C0 锅残实称：'+(isNaN(c0)?'—':num4(c0)+' kg');
    if(warnEl){
      warnEl.style.display='none';
      if(!isNaN(out)&&!isNaN(c0)&&evap!==null&&evap<0){
        warnEl.style.display='block';warnEl.className='pxfb-hint bad';
        warnEl.innerHTML='❌ <b>蒸发反推为负（Σ入锅净投 '+num4(sumA)+' − 产出 '+num4(out)+' − C0 '+num4(c0)+' = '+num4(evap)+' kg）</b>——同一公斤只走一个通道：请复核产出/C0/剔废（可能双算）。';
      }
    }
  }
}
/* 即时校验 + 收尾 gate（R1-R10）→ 通过才开 d400 摘要 */
function pxFbCheck(){
  var errs=[],warns=[];
  var R=PX_FB_ROWS,theoS=0,sumA=0;
  var i,x;
  for(i=0;i<R.length;i++){
    x=R[i];theoS+=x.theo;
    var aEl=document.getElementById('fb-a-'+x.i);
    var av=aEl?aEl.value.trim():'';
    if(av===''){errs.push('第 '+(i+1)+' 行「'+x.name+'」未录实际投料(kg)【缺项】');continue;}
    var an=parseFloat(av);
    if(isNaN(an)||an<0){errs.push('第 '+(i+1)+' 行「'+x.name+'」实际须 ≥0 数值(kg)');continue;}
    if(x.trim&&an>0){
      var wEl=document.getElementById('fb-w-'+x.i);
      var wv=wEl?wEl.value.trim():'';
      if(wv===''){errs.push('剔废料「'+x.name+'」净投>0 时实测 w% 必填【缺项】');}
      else{
        var wn=parseFloat(wv);
        if(isNaN(wn)||wn<=0||wn>=100){errs.push('剔废料「'+x.name+'」w% 须在 (0,100) 区间');}
      }
    }
    sumA+=isNaN(an)?0:an;
  }
  var drift=theoS>0?((sumA-theoS)/theoS*100):0;
  if(Math.abs(drift)>5){errs.push('Σ 勾稽不符：Σ实际净投 '+num4(sumA)+' vs Σ理论 '+num4(theoS)+' 偏差 '+pxFx(drift,2)+'% 超 ±5%【Σ 不符】');}
  var outEl=document.getElementById('fb-out');
  var out=(outEl&&outEl.value!==''&&!isNaN(parseFloat(outEl.value)))?parseFloat(outEl.value):NaN;
  if(!outEl||outEl.value.trim()===''||isNaN(out)||out<=0){errs.push('实际产出 kg 必填且 >0【缺项】');}
  var c0El=document.getElementById('fb-c0');
  var c0=(c0El&&c0El.value!==''&&!isNaN(parseFloat(c0El.value)))?parseFloat(c0El.value):0;
  if(sumA>0&&!isNaN(out)&&out>=0&&!isNaN(c0)&&c0>=0){
    var evap=sumA-out-c0;
    if(evap<0){errs.push('蒸发反推为负（'+num4(sumA)+'−'+num4(out)+'−'+num4(c0)+'='+num4(evap)+'kg）→ 同一公斤只走一通道【双算】请复核产出/C0');}
    else{
      var yy=out/sumA*100;
      if(yy>105){warns.push('收率 '+pxFx(yy,2)+'% >105%：产出>投料，请复核称量/换算');}
    }
  }
  var qMiss=[];
  PX_TASTE_DIMS.forEach(function(dm,i){
    var k='q'+i;
    if(!PX_FB_CAPS[k]||PX_FB_CAPS[k]<1){qMiss.push(dm[0]);}
  });
  if(qMiss.length){errs.push('口感品质维未评分：'+qMiss.join('、')+'【缺项】');}
  var sumTxt=document.getElementById('fb-summary');
  if(sumTxt&&!sumTxt.value.trim()){errs.push('综合评价（一句话色香味体描述）必填【缺项】');}
  var cs=document.getElementById('fb-conclusion');
  var cv=cs?cs.value:'';
  if(!cv){errs.push('达标判定必填（pass/partial/fail）【缺项】');}
  var cnEl=document.getElementById('fb-concnote');
  if((cv==='partial'||cv==='fail')&&(!cnEl||!cnEl.value.trim())){errs.push('判定 partial/fail 时判定说明必填【缺项】');}
  var tt=document.getElementById('fb-taster');
  if(!tt||!tt.value.trim()){errs.push('品评人必填【缺项】');}
  var n=0;
  document.querySelectorAll('.pxfb-issue [data-k="title"]').forEach(function(t){if(t.value.trim()){n++;}});
  if(document.querySelectorAll('.pxfb-dev.ov').length){warns.push('存在超阈偏差行（±2% ⚠）——请结合判定说明/问题行描述原因');}
  return {ok:errs.length===0,errs:errs,warns:warns,nIssues:n};
}
function pxFbSubmit(){
  var c=pxFbCheck();
  var top=document.getElementById('fb-top-err');
  if(!c.ok){
    if(top){
      top.className='pxfb-top-err on';
      top.innerHTML='❌ 请先修正以下 '+c.errs.length+' 项：<br>'+c.errs.map(function(e){return '· '+e;}).join('<br>');
      top.scrollIntoView({block:'start',behavior:'smooth'});
    }
    toast('校验未过：'+c.errs[0]);
    return;
  }
  /* d400 摘要（自绘 · 提交前确认） */
  var ctx=PX_FB_CTX,b=ctx.b,r=ctx.r;
  var out=parseFloat(document.getElementById('fb-out').value);
  var sumA=parseFloat(document.getElementById('fb-sumA').textContent)||0;
  var yieldV=sumA>0?(out/sumA*100):NaN;
  var cv=document.getElementById('fb-conclusion').value;
  var cLab='';PX_CONC.forEach(function(x){if(x[0]===cv){cLab=x[1];}});
  var ccIcon={pass:'🟢',partial:'🟡',fail:'🔴'}[cv]||'';
  var ov=document.createElement('div');ov.className='pxfb-sum-ov';ov.id='fb-sum-ov';
  ov.innerHTML='<div class="pxfb-sum"><h3>💾 提交中试反馈 · 请确认摘要</h3>'
    +'<div class="kv">'
    +'<div>批次号</div><div><b>'+esc(b.code)+' · 第 '+b.no+' 批</b></div>'
    +'<div>回传目标</div><div>智味 '+esc(r.source_code||'—')+'（formal_pilot_feedback 落 1 行）</div>'
    +'<div>Σ 理论 / Σ 实际</div><div><b>'+num4(theoS0())+' kg / '+num4(sumA)+' kg</b></div>'
    +'<div>实际产出 / 收率</div><div><b>'+num4(out)+' kg / '+(isNaN(yieldV)?'—':pxFx(yieldV,2)+'%')+'</b></div>'
    +'<div>判定</div><div>'+ccIcon+' '+esc(cLab||cv)+'</div>'
    +'<div>问题 N 条</div><div>'+c.nIssues+' 条</div>'
    +'<div>AI 草案</div><div>'+(PX_FB_GENMODE==='ai'?'🤖 是（草案态）':'否（人工）')+'</div>'
    +'</div>'
    +'<div class="flow">将回流智味 '+esc(r.source_code||'—')+' · 实测损耗回填 C 档（source=pilot_measured，研发 confirm 门）；已确认反馈只读，修订走追加轮。</div>'
    +(c.warns.length?('<div style="color:#9a3412;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:6px 9px;font-size:11px;line-height:1.7;margin-bottom:10px">⚠ 提示：'+c.warns.join('；')+'</div>'):'')
    +'<div class="ft"><button type="button" class="btn g" onclick="document.getElementById(\'fb-sum-ov\').remove()">取消</button>'
    +'<button type="button" class="btn p" id="fb-sum-ok">✅ 确认提交</button></div></div>';
  document.body.appendChild(ov);
  document.getElementById('fb-sum-ok').onclick=function(){pxFbCommit();};
}
function theoS0(){var s=0;PX_FB_ROWS.forEach(function(x){s+=x.theo;});return s;}
/* 提交落库（本地台账 + 载荷 p 挂批次行 · 回传智味=M2 闭环 t5） */
function pxFbCommit(){
  var ctx=PX_FB_CTX;if(!ctx){return;}
  var rid=ctx.rid,no=ctx.no,b=ctx.b,r=ctx.r;
  var sumA=0,theoS=0,rows=[],i,x;
  for(i=0;i<PX_FB_ROWS.length;i++){
    x=PX_FB_ROWS[i];theoS+=x.theo;
    var aEl=document.getElementById('fb-a-'+x.i);
    var av=(aEl&&aEl.value!==''&&!isNaN(parseFloat(aEl.value)))?parseFloat(aEl.value):0;
    var wn=null,gross=null,trimKg=null;
    if(x.trim&&av>0){
      var wEl=document.getElementById('fb-w-'+x.i);
      var wS=wEl?wEl.value:'';
      if(wS!==''&&!isNaN(parseFloat(wS))){
        wn=parseFloat(wS);
        if(wn>0&&wn<100){gross=av/(1-wn/100);trimKg=gross-av;}
      }
      sumA+=av;
    }else{sumA+=av;}
    var dev=x.theo>0?((av-x.theo)/x.theo*100):0;
    rows.push({
      i:x.i+1, material_code:x.code, material_name:x.name, unit:x.unit,
      theory_qty:Math.round(x.theo*10000)/10000, feed_form:x.trim?'net':'gross',
      actual_qty:Math.round(av*10000)/10000,
      w_pct:wn===null?null:Math.round(wn*100)/100,
      gross_derived:gross===null?null:Math.round(gross*10000)/10000,
      trim_kg:trimKg===null?null:Math.round(trimKg*10000)/10000,
      deviation_pct:Math.round(dev*100)/100
    });
  }
  var out=parseFloat(document.getElementById('fb-out').value);
  var c0=parseFloat(document.getElementById('fb-c0').value)||0;
  var netIn=sumA;
  var yieldRate=netIn>0?(out/netIn*100):NaN;
  var evap=netIn-out-c0;
  var trimInfo={};
  for(i=0;i<PX_FB_ROWS.length;i++){
    if(PX_FB_ROWS[i].trim&&rows[i]&&rows[i].w_pct!=null){
      trimInfo={material_code:rows[i].material_code,material_name:rows[i].material_name,w_rate:rows[i].w_pct/100,gross_kg:rows[i].gross_derived,net_kg:rows[i].actual_qty,basis_note:'实测 w='+rows[i].w_pct+'% 备毛达成理论净投'};
      break;
    }
  }
  var quality=[];
  PX_TASTE_DIMS.forEach(function(dm,i){
    var nEl=document.getElementById('fb-note-q'+i);
    quality.push({dim:dm[0],score:PX_FB_CAPS['q'+i]||0,note:(nEl&&nEl.value?nEl.value.trim():'')});
  });
  var intensity=[];
  PX_INT_DIMS.forEach(function(dm,i){
    var v=PX_FB_CAPS['i'+i];
    if(v!==undefined&&v!==null){intensity.push({dim:dm[0],score:v});}
  });
  var cv=document.getElementById('fb-conclusion').value;
  var cLab='';PX_CONC.forEach(function(x){if(x[0]===cv){cLab=x[1];}});
  var p={
    version:2, source:'manual', capture_ref:null, captured_at:null,
    recipe:{frp_code:r.code,source_code:r.source_code||'',name:r.name||'',product_type:r.product_type||'',config_batch_weight:(parseFloat(r.config_batch_weight)||0)},
    batch:{no:no,code:b.code,exec_date:b.execDate,executor:b.executor,started_at:b.startedAt||''},
    header:{theory_total:(parseFloat(b.theoryTotal)||1000),theory_rows_sum:Math.round(theoS*10000)/10000,feed_form:'net(剔废料)/gross(直投)',basis:'manual'},
    feeding:{rows:rows,sum_net:Math.round(netIn*10000)/10000,sum_theory:Math.round(theoS*10000)/10000},
    actual_total:Math.round(out*10000)/10000,
    yield_rate:isNaN(yieldRate)?null:Math.round(yieldRate*100)/100,
    net_in_kg:Math.round(netIn*10000)/10000,
    loss_detail:{tier:'C',batch_kg:(parseFloat(b.theoryTotal)||1000),plan_code:b.code,batch_id:no,
      measured:{
        ratio:Object.keys(trimInfo).length?[trimInfo]:[],
        proc:[{step_code:'',scope_ref:'熬制型',loss_rate:netIn>0?Math.round(((netIn-out-c0)/netIn)*10000)/10000:null,in_kg:Math.round(netIn*10000)/10000,out_kg:Math.round(out*10000)/10000,basis_note:'投出反推'}],
        fix_kg:[{fix_kg:Math.round(c0*10000)/10000,note:'C0 实称'}]
      },
      note:'通道互斥：剔废不入锅不占锅容；蒸发按入锅净量计；同 1kg 只走一通道'},
    loss:{evap_kg:Math.round(evap*10000)/10000,evap_rate:netIn>0?Math.round((evap/netIn)*10000)/10000:null,c0_kg:c0,trim:trimInfo},
    taste:{quality:quality,intensity:intensity,summary:((document.getElementById('fb-summary')||{}).value||'').trim()},
    conclusion_code:cv,conclusion:cLab,conclusion_note:((document.getElementById('fb-concnote')||{}).value||'').trim(),
    taster:((document.getElementById('fb-taster')||{}).value||'').trim(),
    issues:pxFbIssues(),
    optimization:{draft:((document.getElementById('fb-ai-draft')||{}).value||'').trim(),gen_mode:PX_FB_GENMODE},
    remark:((document.getElementById('fb-remark')||{}).value||'').trim(),
    loss_note:((document.getElementById('fb-lossnote')||{}).value||'').trim(),
    submitted_at:pxNow()+' '+new Date().toTimeString().slice(0,8),
    submitted_by:PX_USER
  };
  var list=pxLoad(rid);
  for(i=0;i<list.length;i++){if(list[i].no===no){list[i].status='submitted';list[i].feedback=p;list[i].submittedAt=p.submitted_at;list[i].submittedBy=PX_USER;list[i].relay='pending';}}
  pxSave(rid,list);
  var ov=document.getElementById('fb-sum-ov');if(ov){ov.remove();}
  pxCloseDlg();
  toast('✅ 反馈已提交 · 正在回传智味 '+(r.source_code||''));
  piOpen(PI_CUR);
  pxFbRelay(rid,no);
}
/* ===== 中试反馈中继回传（t5 · M2 闭环）：POST /api/pilot-feedback/save → 智味收端 EngineAuth 中继 =====
 * 成功 → relay='ok'（台账卡「↩ 已回流智味」）；失败 → relay='error' + relayMsg（卡「回传失败·待重试」+ 错误行内回显，
 * 载荷保存在批次行不丢，可点「↻ 重试回传」）。幂等：重复回传由智味收端 existing:true 兜底。 */
function pxFbRelay(rid,no){
  var list=pxLoad(rid), b=null, i;
  for(i=0;i<list.length;i++){ if(list[i].no===no){ b=list[i]; break; } }
  if(!b){ toast('批次不存在'); return; }
  if(!b.feedback){ toast('本批无已确认反馈载荷'); return; }
  if(b.relay==='ok'){ toast('本批已回流智味，无需重复回传'); return; }
  if(b.relay==='sending'){ toast('回传进行中，请稍候'); return; }
  b.relay='sending'; b.relayMsg=''; pxSave(rid,list);
  var src=((b.feedback.recipe&&b.feedback.recipe.source_code)||'');
  toast('📨 正在回传智味 '+src+' …');
  fetch('/api/pilot-feedback/save',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({rid:rid,no:no,feedback:b.feedback})})
    .then(function(r){ return r.json().catch(function(){ return {ok:false,error:'响应解析失败 HTTP '+r.status}; }); })
    .then(function(j){
      var list2=pxLoad(rid), b2=null;
      for(i=0;i<list2.length;i++){ if(list2[i].no===no){ b2=list2[i]; break; } }
      if(!b2){ return; }
      if(j&&j.ok){
        b2.relay='ok'; b2.relayMsg=''; b2.fbRemoteId=j.feedback_id||null;
        pxSave(rid,list2);
        toast('✅ 已回流智味 '+src+'（feedback#'+(j.feedback_id||'')+(j.existing?' · 幂等复用':'')+'）');
      }else{
        b2.relay='error'; b2.relayMsg=(j&&j.error)||'未知错误';
        pxSave(rid,list2);
        toast('❌ 回传失败：'+b2.relayMsg);
      }
      if(PI_TAB==='pilot'){ piOpen(PI_CUR); }
    })
    .catch(function(e){
      var list3=pxLoad(rid), b3=null;
      for(i=0;i<list3.length;i++){ if(list3[i].no===no){ b3=list3[i]; break; } }
      if(b3){ b3.relay='error'; b3.relayMsg='网络错误：'+e.message; pxSave(rid,list3); }
      toast('❌ 回传失败（网络）');
      if(PI_TAB==='pilot'){ piOpen(PI_CUR); }
    });
}
/* 🤖 AI 生成调整建议草案（聚合已录 → 草案态人确认 · 失败诚实降级人工） */
function pxFbAiSuggest(){
  var btn=document.getElementById('fb-ai-btn');
  var st=document.getElementById('fb-ai-st');
  var draft=document.getElementById('fb-ai-draft');
  if(!btn||!draft){return;}
  var c=pxFbCheck();
  var ctx=PX_FB_CTX;if(!ctx){toast('请先打开批次上下文');return;}
  if(!c.ok){toast('AI 建议需基于完整已录数据——请先修正 '+c.errs.length+' 个校验项');return;}
  var r=ctx.r,b=ctx.b;
  var sumA=parseFloat(document.getElementById('fb-sumA').textContent)||0;
  var out=parseFloat(document.getElementById('fb-out').value);
  var yieldV=sumA>0?(out/sumA*100):NaN;
  var cv=(document.getElementById('fb-conclusion')||{}).value||'—';
  var issueTxt=pxFbIssues().map(function(q){return q.severity+'['+q.source+']'+q.title+(q.cause?'（'+q.cause+'）':'');}).join('；')||'（无）';
  var devRows=[];
  PX_FB_ROWS.forEach(function(x){
    var dEl=document.getElementById('fb-d-'+x.i);
    if(dEl&&dEl.textContent!=='—'){devRows.push(x.name+' 理论'+x.theo+'kg → 偏差 '+dEl.textContent);}
  });
  btn.disabled=true;PX_FB_GENMODE='busy';
  if(st){st.textContent='🤖 聚合本批已录数据生成建议草案中（约 10-30 秒）…';}
  var prompt='【中试反馈·F7 调整建议请求】配方 '+r.name+'（'+r.code+' ↔ '+r.source_code+'），中试批次 第 '+b.no+' 批 '+num4(parseFloat(b.theoryTotal)||r.config_batch_weight)+'kg。'
    +'已录：Σ净投 '+num4(sumA)+'kg；实际产出 '+num4(out)+'kg，收率 '+(isNaN(yieldV)?'—':pxFx(yieldV,2))+'%；'
    +'偏差行：'+(devRows.join('；')||'无')+'；判定：'+cv+'；问题：'+issueTxt+'。'
    +'请以食品研发工程师口吻输出「调整建议草案」，分四段（投料/工艺/检测/风险），每段 1-2 条、每条不超过 60 字、可落地、不编造数据；若数据不足请如实说明。仅输出草案文本。';
  fetch('/api/chat/ask',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({messages:[{role:'user',content:prompt}],voice:false})})
    .then(function(res){return res.json();})
    .then(function(j){
      btn.disabled=false;
      if(j&&j.ok&&j.text){
        PX_FB_GENMODE='ai';
        draft.value=j.text.trim();
        draft.className='pxfb-draft ai';
        if(st){st.textContent='🤖 AI 草案已生成——请人确认/修改后随提交（gen_mode=ai）；修改过将按 manual 留痕';}
        toast('🤖 AI 建议草案已生成（草案态 · 未落库）');
      }else{
        PX_FB_GENMODE='manual';
        if(st){st.textContent='🤖 AI 网关暂不可用——草案区可人工填写（将按 manual 留痕）';}
        toast('🤖 AI 服务不可用：'+(j&&j.error?j.error:'无响应')+'——请人工填写');
      }
    })
    .catch(function(){
      btn.disabled=false;PX_FB_GENMODE='manual';
      if(st){st.textContent='🤖 AI 网关暂不可用——草案区可人工填写（将按 manual 留痕）';}
      toast('🤖 AI 请求失败——请人工填写建议');
    });
}
piLoad('');
</script>
</body>
</html>
