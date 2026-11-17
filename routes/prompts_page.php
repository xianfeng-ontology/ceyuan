<?php
/* ---------------- 提示词编辑 APP（老路 2026-08-18：提示词不能写死在代码里——可编辑=可学习自增长 · BS·B 系统域）
   列表（每 key 当前启用版）→ 编辑新版本（旧版历史行保留）→ 启停/一键回退
   范式：AI 只出草案、人确认才上线——提示词变更保存即生效（新版本），可随时回退历史行 ---------------- */
if ($method === 'GET' && $path === '/prompts') {
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $me = currentUser();
    if (!$me) { redirect('/login'); }
    if (!isAdmin($me)) { http_response_code(403); exit('无权限（提示词管理仅限管理员）'); }
    require_once __DIR__ . '/../core/PromptService.php';
    $pdo = db();
    $list = PromptService::listAll($pdo);
    $knownAll = PromptService::defaults();
    $cfgKeys = array_flip(array_column($list, 'pkey'));
    /* 已接入的 key（消费方已调 PromptService::get）——live 标记（单一事实源 = PromptService::LIVE_KEYS） */
    $liveKeys = PromptService::liveKeys();
    /* 未配置入口（defaults 登记但库无记录 = 代码写死待配置）——已配置的 key 从组 2 剔除（小八核验缺陷1） */
    $known = [];
    foreach ($knownAll as $key => $d) {
        if (isset($cfgKeys[$key])) { continue; } /* 已配置 → 只在组 1 */
        $known[] = [
            'pkey' => $key, 'name' => (string) ($d['name'] ?? ''), 'scene' => (string) ($d['scene'] ?? ''),
            'version' => 0, 'enabled' => 0, 'configured' => false, 'live' => in_array($key, $liveKeys, true),
            'default_content' => (string) ($d['content'] ?? ''),
        ];
    }
    /* 已配置标记 live */
    foreach ($list as &$lp) { $lp['configured'] = true; $lp['live'] = in_array((string) ($lp['pkey'] ?? ''), $liveKeys, true); }
    unset($lp);
    /* 合并分组：已配置（有版本）+ 未配置入口 */
    $groups = ['⚡ 已配置（可编辑/回退）' => $list, '📋 未配置消费点（代码默认 · 一键配置入库）' => $known];
    $total = count($list);
    $knownCount = count($knownAll);
    $enabledCount = count(array_filter($list, fn ($p) => (int) ($p['enabled'] ?? 0) === 1));
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
    <title>🧠 提示词管理 · 策元</title>
    <link rel="stylesheet" href="/assets/app-frame.css?v=<?= @filemtime(__DIR__ . '/../assets/app-frame.css') ?: '20260812' ?>">
    <link rel="stylesheet" href="/assets/sysconfig-page.css?v=20260818">
    <script src="/assets/toast.js"></script>
    <link rel="stylesheet" href="/assets/prompts-page.css?v=20260820">
    </head><body>
    <div class="pr-wrap">
      <div class="pr-strip">
        <div class="pr-cell"><b><?= $total ?></b><span>已配置提示词</span></div>
        <div class="pr-cell"><b><?= $knownCount ?></b><span>全部消费点入口（含代码内置）</span></div>
        <div class="pr-cell"><b><?= $enabledCount ?></b><span>启用中（停用/未配置 = 代码默认自动接管）</span></div>
        <div class="pr-cell" style="flex:2"><span style="display:block;font-size:12px;line-height:1.7">🧠 提示词 = 系统智能的核心资产。不写死在代码里 → 可编辑、可回退、可学习自增长。<br><b style="color:var(--brand)">改后即生效（新版本），旧版本保留可一键回退</b>——AI 只出草案、人确认才上线。</span></div>
      </div>
      <div class="pr-bar">
        <input id="pr-kw" placeholder="🔍 搜 key / 名称 / 场景…" oninput="prFilter()">
        <select id="pr-st" onchange="prFilter()"><option value="">全部状态</option><option value="on">✅ 启用</option><option value="off">⏹ 停用</option><option value="live">⚡ 已接入</option></select>
        <button class="btn" onclick="askPrompt()">💬 问数</button>
        <button class="btn btn-p" onclick="openNew()">＋ 新增提示词</button>
        <span class="pr-tip">未配置的消费点 = 代码内置默认（点「配置」一键入库可编辑；已接入的 key 配置后立即生效）</span>
      </div>
      <?php foreach ($groups as $gTitle => $rows): ?>
      <div class="pr-g" data-g="<?= e($gTitle) ?>">
        <div class="pr-gt"><?= e($gTitle) ?> <span style="font-size:11px;color:var(--sub)">（<?= count($rows) ?>）</span></div>
        <div class="pr-card">
          <div class="pr-tbl-wrap">
          <table class="pr-tbl">
            <thead><tr><th style="width:170px">Key</th><th style="width:150px">名称</th><th>场景</th><th style="width:90px">状态</th><th style="width:200px">操作</th></tr></thead>
            <tbody>
              <?php if (!$rows): ?><tr><td colspan="5" class="empty">空</td></tr>
              <?php else: foreach ($rows as $p): ?>
              <tr data-kw="<?= e(strtolower(($p['pkey'] ?? '') . ' ' . ($p['name'] ?? '') . ' ' . ($p['scene'] ?? ''))) ?>" data-st="<?= !empty($p['enabled']) ? 'on' : 'off' ?>" data-live="<?= !empty($p['live']) ? '1' : '0' ?>">
                <td><span class="pr-key"><?= e((string) $p['pkey']) ?></span><?= !empty($p['live']) ? ' <span class="pr-live">已接入</span>' : '' ?><?= !empty($p['locked']) ? ' <span class="pr-live" style="background:#B34242">🔒锁定</span>' : '' ?></td>
                <td class="pr-name"><?= e((string) ($p['name'] ?: '-')) ?><?= !empty($p['version']) ? '<span class="pr-ver"> · v' . (int) $p['version'] . '</span>' : '' ?></td>
                <td class="pr-scene" title="<?= e((string) $p['scene']) ?>"><?= e((string) ($p['scene'] ?: '-')) ?></td>
                <td><?php if (!empty($p['enabled'])): ?><span class="pr-pill pr-on">启用</span><?php elseif (!empty($p['configured'])): ?><span class="pr-pill pr-off">停用</span><?php else: ?><span class="pr-pill pr-off">代码默认</span><?php endif; ?></td>
                <td class="pr-ops">
                  <?php if (!empty($p['configured'])): ?>
                    <?php if (!empty($p['locked'])): ?><span class="pr-ver" style="color:#B34242">🔒 安全敏感已锁定</span>
                    <?php else: ?><button class="btn" onclick="openEdit(<?= (int) $p['id'] ?>,'<?= e((string) $p['pkey']) ?>','<?= e((string) $p['name']) ?>','<?= e((string) $p['scene']) ?>')">✏️ 编辑</button><?php endif; ?>
                    <button class="btn" onclick="openHistory('<?= e((string) $p['pkey']) ?>')">🕘 历史</button>
                    <?php if (!empty($p['enabled'])): ?><button class="btn btn-r" onclick="doDisable('<?= e((string) $p['pkey']) ?>')">⏹ 停用</button><?php endif; ?>
                  <?php else: ?>
                    <button class="btn" onclick="doConfigure('<?= e((string) $p['pkey']) ?>')">⚡ 配置（入库）</button>
                    <button class="btn" onclick="viewDefault('<?= e((string) $p['pkey']) ?>')">👁 看默认</button>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <script>
    var _ALL = <?= json_encode(array_values($list), JSON_UNESCAPED_UNICODE) ?>;
    var _KNOWN = <?= json_encode(array_values($known), JSON_UNESCAPED_UNICODE) ?>;
    function prFilter(){ var kw=(document.getElementById('pr-kw').value||'').toLowerCase(); var st=(document.getElementById('pr-st').value||''); document.querySelectorAll('tr[data-kw]').forEach(function(tr){ var okK=!kw||tr.getAttribute('data-kw').indexOf(kw)>=0; var okS=!st||(st==='live'?tr.getAttribute('data-live')==='1':tr.getAttribute('data-st')===st); tr.style.display=(okK&&okS)?'':'none'; }); }
    function askPrompt(){
      var q=prompt('自然语言问数：想找什么提示词？如「采购类的提示词」「启用的提示词」');
      if(!q) return;
      var kw=q.replace(/[提示词]/g,'').trim();
      if(/启用/.test(q)){ document.getElementById('pr-st').value='on'; }
      if(/停用/.test(q)){ document.getElementById('pr-st').value='off'; }
      if(kw){ document.getElementById('pr-kw').value=kw; }
      prFilter(); toast('✅ 已按「'+(kw||'当前状态')+'」筛选');
    }
    function toast(m){ var t=document.createElement('div'); t.textContent=m; t.style.cssText='position:fixed;top:60px;left:50%;transform:translateX(-50%);background:rgba(30,34,40,.9);color:#fff;padding:9px 18px;border-radius:10px;font-size:12.5px;z-index:9999'; document.body.appendChild(t); setTimeout(function(){t.remove();},2400); }
    function mask(html){ var m=document.createElement('div'); m.className='dlg-mask'; m.innerHTML=html; m.addEventListener('click',function(e){ if(e.target===m) m.remove(); }); document.body.appendChild(m); return m; }
    /* 新增提示词（自定义 key） */
    function openNew(){
      var m=mask('<div class="dlg-box"><div class="dlg-h">＋ 新增提示词 <button class="x" onclick="this.closest(\'.dlg-mask\').remove()">✕</button></div>'
        +'<div class="dlg-b">'
        +'<div class="dlg-f"><label>Key（字母开头，字母数字下划线，如 my_prompt）</label><input id="pe-key" placeholder="my_prompt"></div>'
        +'<div class="dlg-f"><label>名称</label><input id="pe-name" placeholder="如：我的分类助手"></div>'
        +'<div class="dlg-f"><label>场景说明</label><input id="pe-scene" placeholder="这个提示词用在哪"></div>'
        +'<div class="dlg-f"><label>提示词内容</label><textarea id="pe-content" rows="10" placeholder="粘贴提示词…"></textarea></div>'
        +'<div style="font-size:11px;color:var(--sub)">保存后为 v1 并启用；消费方代码需用 PromptService::get(同 key) 才能读到（未接入的 key 先入库，待代码接入生效）</div>'
        +'</div><div class="dlg-ft"><button class="btn" onclick="this.closest(\'.dlg-mask\').remove()">取消</button><button class="btn btn-p" onclick="doSaveNew(this)">💾 保存</button></div></div>');
    }
    function doSaveNew(btn){
      var key=document.getElementById('pe-key').value.trim();
      var name=document.getElementById('pe-name').value.trim();
      var scene=document.getElementById('pe-scene').value.trim();
      var content=document.getElementById('pe-content').value;
      if(!key||!content.trim()){ toast('key 与内容必填'); return; }
      fetch('/api/prompts/save',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({key:key,name:name,scene:scene,content:content})})
        .then(function(r){return r.json();}).then(function(j){
          if(!j.ok){ toast('❌ '+(j.error||'保存失败')); return; }
          toast('✅ 已保存 v'+j.version); setTimeout(function(){location.reload();},600);
        }).catch(function(){ toast('网络错误'); });
    }
    /* 一键配置：代码默认抄入 prompt_defs */
    function doConfigure(key){
      if(!confirm('把「'+key+'」的代码默认提示词配置入库（v1 启用）？之后可编辑。')) return;
      fetch('/api/prompts/configure',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({key:key})})
        .then(function(r){return r.json();}).then(function(j){
          if(!j.ok){ toast('❌ '+(j.error||'配置失败')); return; }
          toast('✅ 已配置 v'+j.version); setTimeout(function(){location.reload();},600);
        }).catch(function(){ toast('网络错误'); });
    }
    /* 查看代码默认内容 */
    function viewDefault(key){
      var d=_KNOWN.filter(function(k){return k.pkey===key;})[0];
      if(!d) return;
      mask('<div class="dlg-box"><div class="dlg-h">👁 代码默认 <span class="pr-key" style="margin-left:8px">'+key+'</span> <button class="x" onclick="this.closest(\'.dlg-mask\').remove()">✕</button></div>'
        +'<div class="dlg-b"><div style="white-space:pre-wrap;font-family:ui-monospace,monospace;font-size:11.5px;line-height:1.55;background:#faf9f6;border:1px solid var(--line);border-radius:10px;padding:12px">'+d.default_content.replace(/</g,'&lt;').replace(/>/g,'&gt;')+'</div>'
        +'<div style="font-size:11px;color:var(--sub);margin-top:8px">当前该场景走代码内置默认。点「⚡ 配置」可入库编辑。</div></div>'
        +'<div class="dlg-ft"><button class="btn btn-p" onclick="this.closest(\'.dlg-mask\').remove();doConfigure(\''+key+'\')">⚡ 配置入库</button><button class="btn" onclick="this.closest(\'.dlg-mask\').remove()">关闭</button></div></div>');
    }
    /* 编辑弹窗：保存 = 新版本（旧版历史行保留） */
    function openEdit(id,key,name,scene){
      var cur=(_ALL.filter(function(p){return p.id===id;})[0]||{});
      var m=mask('<div class="dlg-box"><div class="dlg-h">✏️ 编辑提示词 <span class="pr-key" style="margin-left:8px">'+key+'</span> <button class="x" onclick="this.closest(\'.dlg-mask\').remove()">✕</button></div>'
        +'<div class="dlg-b">'
        +'<div class="dlg-f"><label>Key（字母开头，字母数字下划线，不可改）</label><input value="'+key+'" disabled></div>'
        +'<div class="dlg-f"><label>名称</label><input id="pe-name" value="'+(name||'').replace(/"/g,'&quot;')+'" placeholder="如：照片提取-转表单"></div>'
        +'<div class="dlg-f"><label>场景说明（给维护者看）</label><input id="pe-scene" value="'+(scene||'').replace(/"/g,'&quot;')+'" placeholder="如：OCR 文字转主子表 JSON 的 LLM 提示词"></div>'
        +'<div class="dlg-f"><label>提示词内容（保存即生效新版本；可含 {变量} 占位，运行时替换）</label><textarea id="pe-content" rows="14" placeholder="粘贴提示词…"></textarea></div>'
        +'<div style="font-size:11px;color:var(--sub)">当前启用版 v'+(cur.version||'-')+' · 共 '+(cur.ver_count||0)+' 版 · 保存后旧版保留可回退</div>'
        +'</div><div class="dlg-ft"><button class="btn" onclick="this.closest(\'.dlg-mask\').remove()">取消</button><button class="btn btn-p" id="pe-save">💾 保存新版本</button></div></div>');
      /* 回填当前内容 */
      var h=document.createElement('div'); h.style.display='none';
      document.body.appendChild(h);
      fetch('/api/prompts/history?key='+encodeURIComponent(key)).then(function(r){return r.json();}).then(function(j){
        h.remove();
        var his=j.history||[];
        /* 回填当前生效版（enabled=1 优先；无启用行取最新版）——小八核验 2026-08-18：勿回填停用的最新版 */
        var curRow=null;
        for(var i=0;i<his.length;i++){ if(String(his[i].enabled)==='1'){ curRow=his[i]; break; } }
        if(!curRow && his.length) curRow=his[0];
        if(curRow) document.getElementById('pe-content').value=curRow.content;
        else document.getElementById('pe-content').value='';
      }).catch(function(){ h.remove(); });
      document.getElementById('pe-save').onclick=function(){
        var content=document.getElementById('pe-content').value;
        var nm=document.getElementById('pe-name').value.trim();
        var sc=document.getElementById('pe-scene').value.trim();
        if(!content.trim()){ toast('提示词内容不能为空'); return; }
        fetch('/api/prompts/save',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({key:key,name:nm,scene:sc,content:content})})
          .then(function(r){return r.json();}).then(function(j){
            if(!j.ok){ toast('❌ '+(j.error||'保存失败')); return; }
            m.remove(); toast('✅ 已保存新版本 v'+j.version); setTimeout(function(){location.reload();},600);
          }).catch(function(){ toast('网络错误'); });
      };
    }
    /* 历史版本：回退 = 启用指定版本 */
    function openHistory(key){
      var m=mask('<div class="dlg-box"><div class="dlg-h">🕘 版本历史 <span class="pr-key" style="margin-left:8px">'+key+'</span> <button class="x" onclick="this.closest(\'.dlg-mask\').remove()">✕</button></div><div class="dlg-b" id="his-box"><div class="empty">加载中…</div></div><div class="dlg-ft"><button class="btn" onclick="this.closest(\'.dlg-mask\').remove()">关闭</button></div></div>');
      fetch('/api/prompts/history?key='+encodeURIComponent(key)).then(function(r){return r.json();}).then(function(j){
        var his=(j.history||[]);
        if(!his.length){ document.getElementById('his-box').innerHTML='<div class="empty">无历史版本（代码默认接管）</div>'; return; }
        document.getElementById('his-box').innerHTML=his.map(function(v){
          return '<div class="his-row"><div class="his-head"><b>v'+v.version+'</b>'
            +((v.enabled==1)?'<span class="badge-cur">当前启用</span>':'<span class="badge-old">历史</span>')
            +'<span style="color:var(--sub)">'+(v.created_by||'')+' · '+(v.created_at||'')+'</span>'
            +((v.enabled!=1)?'<button class="btn btn-p" style="margin-left:auto" onclick="doToggle('+v.id+')">↩ 回退到此版</button>':'')
            +'</div><div class="his-body">'+v.content.replace(/</g,'&lt;').replace(/>/g,'&gt;')+'</div></div>';
        }).join('');
      }).catch(function(){ document.getElementById('his-box').innerHTML='<div class="empty">加载失败</div>'; });
      window.doToggle=function(id){
        fetch('/api/prompts/toggle',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
          .then(function(r){return r.json();}).then(function(j){
            if(!j.ok){ toast('❌ '+(j.error||'回退失败')); return; }
            m.remove(); toast('✅ 已回退并启用该版本'); setTimeout(function(){location.reload();},600);
          }).catch(function(){ toast('网络错误'); });
      };
    }
    /* 停用整个 key → 回退代码默认 */
    function doDisable(key){
      if(!confirm('停用「'+key+'」？此后该场景将回退代码内置默认提示词。历史版本仍保留可随时启用。')) return;
      fetch('/api/prompts/disable',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({key:key})})
        .then(function(r){return r.json();}).then(function(j){
          if(!j.ok){ toast('❌ '+(j.error||'停用失败')); return; }
          toast('✅ 已停用，回退代码默认'); setTimeout(function(){location.reload();},600);
        }).catch(function(){ toast('网络错误'); });
    }
    </script>
    </body></html>
    <?php
    exit;
}
