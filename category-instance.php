<?php
/* ═══════════════════════════════════════════════════════════
   实例详情（模板→实例 · 动态表单录入）
   - 基于模板字段（cat_field）动态渲染表单：按业务域页签分组
   - 控件：text→input / array→枚举选择 / json→textarea / table→孙表
   - 保存 field_values → cat_instance
   ═══════════════════════════════════════════════════════════ */
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Config.php';
function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
$me = cur();
if (!$me) { header('Location: /login'); exit; }
header('Cache-Control: no-store, no-cache, must-revalidate');
$pdo = Database::pdo();
$id = (int) ($_GET['id'] ?? 0);
$inst = $pdo->prepare('SELECT * FROM cat_instance WHERE id=?');
$inst->execute([$id]);
$inst = $inst->fetch(PDO::FETCH_ASSOC);
if (!$inst) { header('Location: /category-builder.php'); exit; }
$catCode = $inst['category_code'];
$cat = $pdo->prepare('SELECT * FROM cat_category WHERE category_code=?');
$cat->execute([$catCode]);
$cat = $cat->fetch(PDO::FETCH_ASSOC);
$fields = $pdo->prepare('SELECT * FROM cat_field WHERE category_code=? AND disabled=0 ORDER BY sort_order, id');
$fields->execute([$catCode]);
$fields = $fields->fetchAll(PDO::FETCH_ASSOC);
$vals = json_decode((string) $inst['field_values'], true) ?: [];
/* 业务域分组 */
$domRows = [];
foreach ($fields as $f) { $domRows[(string) $f['field_group']][] = $f; }
$DOMAIN_CN = ['TY'=>'通用','RD'=>'研发','PO'=>'采购','QM'=>'质量','MM'=>'库存','PP'=>'生产','SD'=>'销售','FC'=>'财务','BS'=>'系统','基本'=>'基本','关键字'=>'关键字'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>实例 · <?= htmlspecialchars($inst['inst_name']) ?> · 策元本体</title>
<link rel="stylesheet" href="/assets/portal.css">
<link rel="stylesheet" href="/assets/app-frame.css">
<script src="/assets/toast.js?v=20260812"></script>
<script src="/assets/cb-ui.js?v=<?= @filemtime(__DIR__ . '/assets/cb-ui.js') ?: '20260813' ?>"></script>
<link rel="stylesheet" href="/assets/category-instance.css?v=20260818">
</head>
<body>
<div class="ci-wrap">
  <div class="ci-head">
    <span class="ic">🏢</span>
    <div><b><?= htmlspecialchars($inst['inst_name']) ?></b>
      <div class="meta">实例编码：<code><?= htmlspecialchars($inst['inst_code']) ?></code> · 模板：<code><?= htmlspecialchars($catCode) ?></code>（<?= htmlspecialchars((string) $cat['category_name']) ?>）· 路径：<?= htmlspecialchars((string) $inst['inst_path']) ?></div>
    </div>
    <span style="flex:1"></span>
    <button class="cb-btn" onclick="location.href='/category-builder.php'">← 返回建模器</button>
  </div>
  <div class="ci-panel">
    <div class="ci-panel-h">📝 实例属性（模板字段动态生成 · <?= count($fields) ?> 字段）<span style="flex:1"></span><span style="font-size:11px;color:var(--sub)">按业务域页签分组填写</span></div>
    <div class="ci-tabs" id="ci-tabs"></div>
    <div id="ci-forms"></div>
    <div class="ci-savebar"><button class="cb-btn" onclick="ciReset()">↺ 重置</button><button class="cb-btn go" onclick="ciSave()">💾 保存实例</button></div>
  </div>
</div>
<script>
var FIELDS = <?= json_encode($fields, JSON_UNESCAPED_UNICODE) ?>;
var VALS = <?= json_encode($vals, JSON_UNESCAPED_UNICODE) ?>;
var DOMAIN_CN = <?= json_encode($DOMAIN_CN, JSON_UNESCAPED_UNICODE) ?>;
var INST_ID = <?= $id ?>;
var INST_CODE = <?= json_encode($inst['inst_code']) ?>;
var INST_CAT = <?= json_encode($catCode) ?>;
var INST_NAME = <?= json_encode($inst['inst_name']) ?>;

function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function getVal(code){ return VALS[code] !== undefined ? VALS[code] : ''; }

/* 渲染页签 + 各域表单 */
function render(){
  var groups = {};
  FIELDS.forEach(function(f){ (groups[f.field_group] = groups[f.field_group] || []).push(f); });
  var domOrder = ['TY','RD','PO','QM','MM','PP','SD','FC','BS'];
  var doms = domOrder.filter(function(d){ return groups[d]; });
  Object.keys(groups).forEach(function(d){ if(domOrder.indexOf(d) < 0) doms.push(d); });
  document.getElementById('ci-tabs').innerHTML = doms.map(function(d, i){
    return '<button class="ci-tab'+(i===0?' on':'')+'" data-d="'+d+'" onclick="ciTab(this)">'+ (DOMAIN_CN[d]||d) + '（' + groups[d].length + '）</button>';
  }).join('');
  var html = '';
  doms.forEach(function(d, di){
    html += '<div class="ci-form" data-f="'+d+'"'+(di===0?'':' style="display:none"')+'>';
    groups[d].forEach(function(f){
      var code = f.field_code;
      var req = (f.is_required==1||f.is_required==='1');
      html += '<div class="ci-field'+(f.data_type==='json'||f.data_type==='table'?' full':'')+'" data-fc="'+code+'">'
        + '<label><b>'+esc(f.field_name)+'</b>'+(req?' <span class="req">*</span>':'')+'<span class="desc">'+esc(f.description)+'</span></label>'
        + ciControl(f);
      html += '</div>';
    });
    html += '</div>';
  });
  document.getElementById('ci-forms').innerHTML = html;
}
function ciControl(f){
  var code = f.field_code, v = getVal(code);
  if(f.data_type === 'array'){
    var opts = []; try { opts = JSON.parse(f.json_config || '[]'); } catch(e){}
    if(!Array.isArray(opts) || !opts.length) opts = String(v).split(/[,，]/).filter(Boolean);
    var cur = Array.isArray(v) ? v : (String(v||'').split(/[,，]/).filter(Boolean));
    return '<div class="opts" data-multi="1">' + opts.map(function(o){
      var s = String(o);
      return '<span class="opt'+(cur.indexOf(s)>=0?' on':'')+'" onclick="ciToggleOpt(this,\''+esc(code)+'\',\''+esc(s)+'\')">'+esc(s)+'</span>';
    }).join('') + '<input data-extra="'+esc(code)+'" placeholder="其他值回车添加…" style="width:130px;padding:4px 8px;border:1px solid var(--line-2);border-radius:12px;font-size:11px" onkeydown="if(event.key===\'Enter\')ciAddOpt(event,this)"></div>';
  }
  if(f.data_type === 'json'){
    return '<textarea data-k="'+esc(code)+'" placeholder="JSON 数据…">'+esc(typeof v==='string'?v:JSON.stringify(v||'',null,1))+'</textarea>';
  }
  if(f.data_type === 'table'){
    var rows = []; try { rows = JSON.parse(f.json_config || '[]'); } catch(e){}
    var cur = []; try { cur = JSON.parse(v || '[]'); } catch(e){ cur = []; }
    if(!Array.isArray(cur)) cur = [];
    var h = '<table class="ci-sub-table"><thead><tr><th style="width:40px">#</th><th>编码</th><th style="width:80px">类型</th><th>描述</th><th>数据</th><th style="width:36px"></th></tr></thead><tbody data-tbl="'+esc(code)+'">';
    cur.forEach(function(r, i){ h += tblRow(r, i); });
    if(!cur.length) h += tblRow({code:'',type:'text',desc:'',data:''}, 0);
    h += '</tbody></table><button class="cb-btn" style="margin-top:6px" onclick="ciTblAdd(event,this)">＋ 行</button>';
    return h;
  }
  return '<input data-k="'+esc(code)+'" value="'+esc(v)+'">';
}
function tblRow(r, i){
  return '<tr><td>'+(i+1)+'</td><td><input data-k="code" value="'+esc(r.code||'')+'"></td>'
    + '<td><select data-k="type" style="width:100%;padding:4px;border:1px solid var(--line-2);border-radius:5px;font-size:11px">'+['text','array','json','table'].map(function(t){return '<option'+(r.type===t?' selected':'')+'>'+t+'</option>';}).join('')+'</select></td>'
    + '<td><input data-k="desc" value="'+esc(r.desc||'')+'"></td><td><input data-k="data" value="'+esc(r.data||'')+'"></td>'
    + '<td><button class="del" style="border:none;background:none;color:var(--red-2);cursor:pointer" onclick="this.closest(\'tr\').remove()">✕</button></td></tr>';
}
function ciTblAdd(e, btn){
  var tb = btn.closest('.ci-field').querySelector('tbody[data-tbl]');
  tb.insertAdjacentHTML('beforeend', tblRow({code:'',type:'text',desc:'',data:''}, tb.children.length));
}
function ciTab(btn){
  document.querySelectorAll('.ci-tab').forEach(function(t){ t.classList.toggle('on', t===btn); });
  document.querySelectorAll('.ci-form').forEach(function(p){ p.style.display = p.getAttribute('data-f')===btn.getAttribute('data-d') ? '' : 'none'; });
}
function ciToggleOpt(span, code, val){
  span.classList.toggle('on');
}
function ciAddOpt(e, inp){
  var v = inp.value.trim(); if(!v) return;
  var span = document.createElement('span');
  span.className = 'opt on';
  span.textContent = v;
  span.setAttribute('onclick', "ciToggleOpt(this,'" + inp.getAttribute('data-extra') + "','" + esc(v) + "')");
  inp.parentNode.insertBefore(span, inp);
  inp.value = '';
}
/* 收集 */
function collect(){
  var out = {};
  document.querySelectorAll('.ci-field').forEach(function(fd){
    var code = fd.getAttribute('data-fc'); if(!code) return;
    var multi = fd.querySelector('[data-multi]');
    if(multi){
      out[code] = [...multi.querySelectorAll('.opt.on')].map(function(s){ return s.textContent; });
      return;
    }
    var tbl = fd.querySelector('tbody[data-tbl]');
    if(tbl){
      out[code] = [...tbl.querySelectorAll('tr')].map(function(tr){
        return {code: tr.querySelector('[data-k=code]').value, type: tr.querySelector('[data-k=type]').value, desc: tr.querySelector('[data-k=desc]').value, data: tr.querySelector('[data-k=data]').value};
      });
      return;
    }
    var inp = fd.querySelector('[data-k]');
    if(inp) out[code] = inp.value;
  });
  return out;
}
function ciReset(){
  VALS = <?= json_encode($vals, JSON_UNESCAPED_UNICODE) ?>;
  render();
  cbUi.toast('↺ 已重置为保存值', 'info');
}
function ciSave(){
  var vals = collect();
  fetch('/api/category',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
    action:'inst_save', category_code:INST_CAT, inst_code:INST_CODE, inst_name:INST_NAME, parent_id:0, inst_path:'', field_values:vals
  })}).then(function(r){return r.json();}).then(function(j){
    if(j.ok){ VALS = vals; cbUi.toast('✅ 实例已保存', 'success'); }
    else cbUi.toast(j.error||'保存失败', 'error');
  });
}
render();
</script>
</body>
</html>
