<?php
/** 🔌 通用 ERP 连接器 · 对接中心（老路 2026-08-15：SAP 基准 · 契约驱动 · 用友/金蝶同引擎）
 * 契约 | 模板库 | 调度同步 | 原生湖 | 字段监控 | 转换确认 */
session_start();
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }
$pdo = Database::pdo();
function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<link rel="stylesheet" href="/assets/portal.css">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>🔌 对接中心 · 策元本体</title>
<link rel="stylesheet" href="/assets/erp-center.css?v=20260818">
<script src="/assets/toast.js"></script></head>
<body>
<div class="top">
  <h1>🔌 对接中心</h1>
  <span class="sub">通用 ERP 连接器 · SAP 基准 · 契约驱动 · 用友/金蝶只换模板 · 对接只读铁律</span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a class="btn btn-g" href="/integration">🧠 对接大脑</a>
    <a class="btn btn-g" href="/form.php?f=f-metric-defs">📐 指标口径</a>
  </div>
</div>
<div class="wrap">
  <div class="cards">
    <div class="card"><div class="n" id="cContract">0</div><div class="t">对接契约</div></div>
    <div class="card"><div class="n" style="color:var(--brand2)" id="cTpl">0</div><div class="t">协议模板</div></div>
    <div class="card"><div class="n" style="color:#BA7517" id="cSched">0</div><div class="t">同步调度</div></div>
    <div class="card"><div class="n" style="color:var(--brand)" id="cRaw">0</div><div class="t">原生湖</div></div>
  </div>
  <div class="panel">
    <div class="sec-t">📋 对接契约（AI 读文档生成 · 人工确认制 · integration_contracts）</div>
    <table>
      <thead><tr><th>ID</th><th>来源系统</th><th>文档类型</th><th>方向</th><th>状态</th><th>原生湖</th><th>操作</th></tr></thead>
      <tbody id="tbContract"></tbody>
    </table>
    <div class="empty" id="emptyContract" style="display:none">暂无契约——去「🧠 对接大脑」粘贴接口文档生成契约</div>
  </div>
  <div class="panel">
    <div class="sec-t">🧩 协议模板库（换 ERP 只换模板 · contract_tpl）</div>
    <div class="tplgrid" id="tplGrid"></div>
  </div>
  <div class="panel">
    <div class="sec-t">⏰ 同步调度（cron 定时 · 增量断点 · 失败重试 3 次 + 告警）</div>
    <div class="schform" style="margin-bottom:12px">
      <select id="sContract"><option value="">选择契约 *</option></select>
      <input type="text" id="sName" placeholder="调度名称（如 SAP 物料每日同步）">
      <input type="text" id="sCron" placeholder="cron：如 0 2 * * *" style="max-width:180px">
      <button class="btn btn-p" onclick="addSchedule()">➕ 建调度</button>
      <span class="info">cron 五段：分 时 日 月 周（*/n 步长）</span>
    </div>
    <table>
      <thead><tr><th>调度</th><th>契约</th><th>cron</th><th>状态</th><th>上次运行</th><th>结果</th><th>操作</th></tr></thead>
      <tbody id="tbSched"></tbody>
    </table>
    <div class="empty" id="emptySched" style="display:none">暂无调度，从上方选择契约创建</div>
  </div>
  <div class="panel">
    <div class="sec-t">🛰️ 字段变化监控（元数据快照比对 · 治"字段改了没人知道"）</div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;background:#EAF3DE;border-radius:10px;padding:10px 12px">
      <input id="mSource" placeholder="来源（如 SAP_MATERIAL）" style="flex:1;min-width:160px;padding:7px 11px;border:1px solid var(--line);border-radius:8px">
      <textarea id="mBody" placeholder="粘贴 $metadata / 字段清单（保存快照用）" style="flex:2;min-width:260px;height:52px;padding:7px 11px;border:1px solid var(--line);border-radius:8px;font-size:12px"></textarea>
      <button class="btn btn-b" onclick="saveMeta()">💾 存快照</button>
      <button class="btn btn-w" onclick="checkMeta()">🔍 比对变化</button>
      <span id="mMsg" style="font-size:11.5px;color:var(--sub)">先存两次快照，再比对检测字段增删</span>
    </div>
  </div>
  <div class="panel">
    <div class="bar" style="display:flex;gap:8px;align-items:center;margin-bottom:10px;flex-wrap:wrap">
      <div class="sec-t" style="margin:0">🏞️ 原生湖（data/raw/ · 只追加 · 绝不直接进业务库）</div>
      <span style="font-size:11.5px;color:var(--sub);margin-left:auto">共 <b id="rawCnt">0</b> 个湖</span>
    </div>
    <table>
      <thead><tr><th>来源</th><th>行数</th><th>最近拉取</th><th>大小</th><th>操作</th></tr></thead>
      <tbody id="tbRaw"></tbody>
    </table>
    <div class="empty" id="emptyRaw" style="display:none">原生湖为空——运行契约或手动落盘后出现</div>
  </div>
  <div class="panel">
    <div class="sec-t">🔁 转换确认（原生湖 → 字段映射 → 人工确认 → 业务库 · 只读铁律最后一步）</div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:10px">
      <select id="pContract" style="padding:7px 11px;border:1px solid var(--line);border-radius:8px"><option value="">选择契约（需已建字段映射）*</option></select>
      <select id="pEntity" style="padding:7px 11px;border:1px solid var(--line);border-radius:8px">
        <option value="prod_master">prod_master（产品）</option><option value="raw_master">raw_master（原料）</option>
        <option value="sup_master">sup_master（供应商）</option><option value="cus_master">cus_master（客户）</option>
        <option value="stock_master">stock_master（库存台账）</option><option value="sales_order">sales_order（销售订单）</option>
      </select>
      <button class="btn btn-b" onclick="preview()">👁️ 预览映射</button>
      <button class="btn btn-p" onclick="confirmImport()">✅ 确认导入业务库</button>
      <span id="pMsg" style="font-size:11.5px;color:var(--sub)">勾选行 → 人工确认 → 写业务库</span>
    </div>
    <div id="pPreview"></div>
  </div>
  <div style="font-size:11.5px;color:var(--sub)">💡 对接铁律：外部数据只进原生湖；未经「转换 + 人工确认」绝不进业务库。SAP OData v4 $metadata 自动发现为基准能力；用友/金蝶按模板引导 AI 生成契约。</div>
</div>
<div class="panel">
  <div class="sec-t">🔄 回传过账（鲜锋 → SAP：收货/完工/发货确认写回 · 开关 <span id="obSwitch">…</span>）</div>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:10px">
    <button class="btn btn-b" onclick="obProcess()">▶️ 处理待回传队列</button>
    <span id="obMsg" style="font-size:11.5px;color:var(--sub)">过账成功自动入队（XF_OUTBOUND_ENABLED=1 时定时发送）；失败重试 3 次 + 告警</span>
  </div>
  <table>
    <thead><tr><th>ID</th><th>本地凭证</th><th>类型</th><th>状态</th><th>重试</th><th>发送时间</th><th>确认时间</th><th>结果/错误</th><th>操作</th></tr></thead>
    <tbody id="tbOb"></tbody>
  </table>
  <div class="empty" id="emptyOb" style="display:none">回传队列为空——物料过账成功后自动入队</div>
</div>
<!-- 原生湖数据弹层 -->
<div class="layer" id="rawLayer">
  <div class="box">
    <h3 id="rawTitle">原生湖数据</h3>
    <table><thead><tr><th>ID</th><th>端点</th><th>拉取时间</th><th>内容</th></tr></thead><tbody id="rawTb"></tbody></table>
    <div class="acts2"><button class="btn btn-g" onclick="closeLayer('rawLayer')">关闭</button></div>
  </div>
</div>
<script>
if (window.self !== window.top) { document.documentElement.className = 'embedded'; }
function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function tag(s,c){return '<span class="tag '+(c||'')+'">'+esc(s)+'</span>';}
function doPost(path,body,cb){
  fetch(path,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}).then(r=>r.json()).then(cb)
  .catch(function(){toast('❌ 请求失败');});
}
function load(){
  Promise.all([
    fetch('/api/erp/contracts').then(r=>r.json()),
    fetch('/api/erp/templates').then(r=>r.json()),
    fetch('/api/erp/schedules').then(r=>r.json()),
    fetch('/api/erp/raw').then(r=>r.json()),
    fetch('/api/outbound/list?limit=30').then(r=>r.json()),
    fetch('/api/outbound/status').then(r=>r.json())
  ]).then(function([c,t,s,r,o,st]){
    renderContract(c.rows||[]);
    renderTpl(t.rows||[]);
    renderSched(s.rows||[]);
    renderRaw(r.rows||[]);
    renderOb(o.rows||[]);
    document.getElementById('cContract').textContent=(c.rows||[]).length;
    document.getElementById('cTpl').textContent=(t.rows||[]).length;
    document.getElementById('cSched').textContent=(s.rows||[]).length;
    document.getElementById('cRaw').textContent=(r.rows||[]).length;
    document.getElementById('obSwitch').innerHTML=st.enabled?'<b style="color:var(--ok)">已开启</b>':'<b style="color:#BA7517">未开启</b>（D:/wnmp/config/outbound.env 设 XF_OUTBOUND_ENABLED=1）';
  });
}
function renderOb(rows){
  document.getElementById('emptyOb').style.display=rows.length?'none':'block';
  var stMap={'pending':'warn','success':'ok','failed':'err','superseded':'gray'};
  document.getElementById('tbOb').innerHTML=rows.map(function(r){
    var act=r.status==='success'?'—':'<button class="btn btn-b" style="padding:3px 10px;font-size:11px" onclick="obSend('+r.id+')">📤 发送</button>';
    return '<tr><td>'+r.id+'</td><td><b>'+esc(r.source_doc)+'</b></td><td style="font-size:11px">'+esc(r.movement_type)+'</td>'+
      '<td>'+tag(r.status,stMap[r.status]||'')+'</td><td>'+r.retries+'/3</td>'+
      '<td style="font-size:11px">'+esc(r.sent_at||'—')+'</td><td style="font-size:11px">'+esc(r.confirmed_at||'—')+'</td>'+
      '<td style="font-size:10.5px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="'+esc(r.error||r.response||'')+'">'+esc((r.error||r.response||'待发送').slice(0,60))+'</td>'+
      '<td>'+act+'</td></tr>';
  }).join('');
}
function obSend(id){
  doPost('/api/outbound/send',{id:id},function(x){
    document.getElementById('obMsg').textContent=(x.ok?'✅ ':'❌ ')+(x.msg||x.error||'');
    load();
  });
}
function obProcess(){
  doPost('/api/outbound/process',{limit:10},function(x){
    document.getElementById('obMsg').textContent='处理完成：'+(x.done?('成功'+x.done.ok+' / 失败'+x.done.fail):'（开关未开启）');
    load();
  });
}
function renderContract(rows){
  document.getElementById('emptyContract').style.display=rows.length?'none':'block';
  document.getElementById('tbContract').innerHTML=rows.map(function(r){
    var stMap={'confirmed':'ok','draft':'warn','pending':'warn'};
    return '<tr><td>'+r.id+'</td><td><b>'+esc(r.source_name)+'</b></td><td>'+esc(r.doc_type)+'</td>'+
      '<td>'+tag(r.direction==='in'?'拉取(入)':'出接口', r.direction==='in'?'blue':'pur')+'</td>'+
      '<td>'+tag(r.status,stMap[r.status]||'')+'</td>'+
      '<td style="font-size:11px">'+esc(r.raw_db||'—')+'</td>'+
      '<td><a class="op w" href="javascript:void(0)" onclick="runContract('+r.id+')">▶ 运行</a>'+
      '<a class="op" href="/integration" target="_blank">管理</a></td></tr>';
  }).join('');
}
function renderTpl(rows){
  document.getElementById('tplGrid').innerHTML=rows.map(function(t){
    var f=t.fields_json||{};
    var services=(f.common_services||[]).slice(0,4).join('、');
    return '<div class="tpl"><div class="t">🧩 '+esc(t.tpl_name)+' '+tag(t.tpl_type,'blue')+'</div>'+
      '<p><b>协议</b>：'+esc(f.protocol||'')+'<br><b>鉴权</b>：'+esc(f.auth||'')+'<br>'+
      (f.discovery?'<b>发现</b>：'+esc(f.discovery)+'<br>':'')+
      '<b>分页</b>：'+esc(f.pagination||'')+'<br><b>增量</b>：'+esc(f.incremental||'')+
      (services?'<br><b>常用服务</b>：'+esc(services):'')+'</p></div>';
  }).join('');
}
function renderSched(rows){
  document.getElementById('emptySched').style.display=rows.length?'none':'block';
  document.getElementById('tbSched').innerHTML=rows.map(function(s){
    return '<tr><td><b>'+esc(s.name)+'</b></td><td>'+esc(s.source_name||('契约#'+s.contract_id))+'</td>'+
      '<td style="font-family:ui-monospace,monospace;font-size:12px">'+esc(s.cron)+'</td>'+
      '<td>'+tag(s.status, s.status==='启用'?'ok':'stop')+'</td>'+
      '<td>'+esc((s.last_run_at||'—').slice(0,16))+'</td>'+
      '<td>'+tag(s.last_status||'未运行', s.last_status==='成功'?'ok':(s.last_status==='失败'?'stop':'warn'))+'<br><span class="row-act">'+esc((s.last_msg||'').slice(0,50))+'</span></td>'+
      '<td><a class="op w" href="javascript:void(0)" onclick="runSched('+s.id+')">▶ 立即运行</a>'+
      '<a class="op" href="javascript:void(0)" onclick="toggleSched('+s.id+',\''+(s.status==='启用'?'停用':'启用')+'\')">'+(s.status==='启用'?'⏸ 停用':'▶ 启用')+'</a>'+
      '<a class="op d" href="javascript:void(0)" onclick="delSched('+s.id+')">✖</a></td></tr>';
  }).join('');
  /* 契约下拉填充 */
  var sel=document.getElementById('sContract');
  if(!sel.options.length){
    fetch('/api/erp/contracts').then(r=>r.json()).then(function(x){
      sel.innerHTML='<option value="">选择契约 *</option>'+(x.rows||[]).map(function(r){
        return '<option value="'+r.id+'">'+esc(r.source_name)+'（契约#'+r.id+'）</option>';
      }).join('');
    });
  }
}
function renderRaw(rows){
  document.getElementById('rawCnt').textContent=rows.length;
  document.getElementById('emptyRaw').style.display=rows.length?'none':'block';
  document.getElementById('tbRaw').innerHTML=rows.map(function(r){
    return '<tr><td><b>'+esc(r.source)+'</b></td><td>'+r.rows+'</td><td>'+esc(r.last)+'</td><td>'+esc(r.size)+'</td>'+
      '<td><a class="op" href="javascript:void(0)" onclick="openRaw(\''+esc(r.source)+'\')">查看数据</a></td></tr>';
  }).join('');
}
/* 契约运行 */
function runContract(id){
  var name=prompt('输入运行标记（如 手动测试，用于原生湖断点）：','手动-'+new Date().toISOString().slice(0,16));
  if(name===null)return;
  toast('契约 #'+id+' 运行请到「🧠 对接大脑」确认适配器后执行；或为该契约建调度自动运行。');
}
/* 调度 */
function addSchedule(){
  var cid=document.getElementById('sContract').value;
  var name=document.getElementById('sName').value.trim();
  var cron=document.getElementById('sCron').value.trim();
  if(!cid||!cron){toast('请选契约并填 cron');return;}
  doPost('/api/erp/schedule',{contract_id:parseInt(cid),name:name,cron:cron},function(x){
    if(x.ok){toast('✅ '+x.msg);document.getElementById('sName').value='';document.getElementById('sCron').value='';load();}
    else toast('❌ '+x.msg);
  });
}
function runSched(id){
  doPost('/api/erp/schedule-run',{id:id},function(x){
    if(x.ok){toast('✅ '+x.msg);load();}else toast('❌ '+(x.error||x.msg||'执行失败'));
  });
}
function toggleSched(id,st){
  doPost('/api/erp/schedule-toggle',{id:id,status:st},function(x){
    if(x.ok){toast('✅ '+x.msg);load();}else toast('❌ '+x.msg);
  });
}
function delSched(id){
  if(!confirm('删除该调度？'))return;
  doPost('/api/erp/schedule-delete',{id:id},function(x){
    if(x.ok){toast('✅ '+x.msg);load();}else toast('❌ '+x.msg);
  });
}
/* 字段监控 */
function saveMeta(){
  var src=document.getElementById('mSource').value.trim();
  var body=document.getElementById('mBody').value;
  var m=document.getElementById('mMsg');
  if(!src||!body){toast('填来源与元数据内容');return;}
  m.textContent='⏳ 保存中...';m.style.color='var(--amber)';
  doPost('/api/erp/metadata-save',{source:src,body:body},function(x){
    m.textContent=x.ok?('✅ '+x.msg):('❌ '+x.msg);m.style.color=x.ok?'var(--brand)':'var(--red-2)';
  });
}
function checkMeta(){
  var src=document.getElementById('mSource').value.trim();
  var m=document.getElementById('mMsg');
  if(!src){toast('填来源');return;}
  m.textContent='⏳ 比对中...';m.style.color='var(--amber)';
  doPost('/api/erp/metadata-check',{source:src},function(x){
    if(x.ok){m.textContent=x.changed>0?('🔴 '+x.msg+'：'+x.diff.join('；')):('✅ '+x.msg);m.style.color=x.changed>0?'var(--red-2)':'var(--brand)';}
    else m.textContent='❌ '+(x.error||x.msg);m.style.color='var(--red-2)';
  });
}
/* 原生湖 */
function openRaw(src){
  fetch('/api/erp/raw-data?source='+encodeURIComponent(src)).then(r=>r.json()).then(function(x){
    document.getElementById('rawTitle').textContent='🏞️ 原生湖 · '+src+'（最新 '+(x.rows||[]).length+' 条）';
    document.getElementById('rawTb').innerHTML=(x.rows||[]).map(function(r){
      return '<tr><td>'+r.id+'</td><td style="font-family:ui-monospace,monospace;font-size:11px">'+esc(r.endpoint)+'</td>'+
        '<td>'+esc(r.fetched_at)+'</td><td style="max-width:340px;word-break:break-all;font-size:11px;color:var(--sub)">'+esc(r.payload.slice(0,300))+'</td></tr>';
    }).join('');
    document.getElementById('rawLayer').style.display='flex';
  });
}
/* 转换确认 */
function preview(){
  var cid=document.getElementById('pContract').value;
  var box=document.getElementById('pPreview');
  if(!cid){toast('选契约');return;}
  doPost('/api/erp/preview',{contract_id:parseInt(cid)},function(x){
    if(!x.ok){box.innerHTML='<div class="empty">❌ '+(x.error||x.msg)+'</div>';return;}
    box.innerHTML='<table><thead><tr><th>选</th><th>湖ID</th><th>端点</th><th>映射字段（目标.字段 = 值）</th></tr></thead><tbody>'+
      (x.preview||[]).map(function(r){
        var fields=Object.entries(r._fields||{}).map(function([k,v]){return '<div style="font-size:11px"><b>'+esc(k)+'</b> = '+esc(v)+'</div>';}).join('');
        return '<tr><td><input type="checkbox" class="pk" value="'+r._id+'"></td><td>'+r._id+'</td>'+
          '<td style="font-size:11px">'+esc(r._endpoint)+'</td><td>'+fields+'</td></tr>';
      }).join('')+'</tbody></table>';
  });
}
function confirmImport(){
  var cid=document.getElementById('pContract').value;
  var entity=document.getElementById('pEntity').value;
  var ids=Array.from(document.querySelectorAll('.pk:checked')).map(function(c){return parseInt(c.value);});
  var box=document.getElementById('pPreview');
  if(!cid||!ids.length){toast('选契约并勾选要导入的行');return;}
  if(!confirm('确认将 '+ids.length+' 行（转换后）写入业务库 '+entity+'？对接只读铁律：仅人工确认后可入业务库'))return;
  doPost('/api/erp/confirm',{contract_id:parseInt(cid),target_entity:entity,ids:ids},function(x){
    if(x.ok){toast('✅ '+x.msg);box.innerHTML='';}else toast('❌ '+(x.msg||'导入失败'));
  });
}
function closeLayer(id){document.getElementById(id).style.display='none';}
load();
</script>
</body>
</html>
