<?php
/* 🧬 SmartEntry · 智能录入组件体系（老路 2026-08-14：能听能扫能拍能点选 · 一切为了人机交互的便宜性）
   ─────────────────────────────────────────────────────────────
   三步一律：输入 → 预览（可编辑）→ 确认回填；AI 只出草案，人确认才落表单。
   ① renderBar($ctx)   页面级智能录入条：🎤语音转写 / 📷拍照提取 / 📄文本提取 / [可选]📷扫码定位
   ② renderFieldBtn()  字段级 🎤 按钮：选择焦点 → 转写窗 → 「直接录入」或「🤖 AI 拆填」
   ③ css() / js()      组件样式与逻辑（自包含 .se-*，不依赖宿主页面样式）
   ─────────────────────────────────────────────────────────────
   数据流：前端收集字段清单 → POST /api/smart/{voice-fill|extract}
          → {ok, fields:{name:value}} → 预览表（可编辑）→ 确认回填到表单
   $ctx = [
     'form_code' => 'f-xxx',                       // 必填
     'fields'    => [['name','label','type'],...], // 可写字段清单（注入最可靠）
     'scan'      => true,                          // 可选：显示扫码定位
     'title'     => '智能录入',                     // 可选：条目标题
   ]
*/
if (!class_exists('SmartEntry', false)) {

class SmartEntry
{
    /** 组件 CSS（自包含，令牌复用 --p-*，与系统统一风格）
        🔴 2026-09-13 颜如栅（S1V-T1）：版本号由写死 `?v=20260818` 改 `filemtime` ——
           写死令牌会导致【改完 CSS 浏览器仍命中旧缓存】= 假修复（同族陷阱见 form.php 缓存根治）。 */
    public static function css(): string
    {
        $f = __DIR__ . '/../assets/smart-entry.css';
        $ver = @filemtime($f) ?: '20260818';
        return '<link rel="stylesheet" href="/assets/smart-entry.css?v=' . $ver . '">';
    }

    /** 页面级智能录入条 */
    public static function renderBar(array $ctx): string
    {
        $formCode = (string) ($ctx['form_code'] ?? '');
        $fields = (array) ($ctx['fields'] ?? []);
        $subs = (array) ($ctx['subs'] ?? []);
        $fieldsJson = json_encode(array_values(array_map(function ($f) {
            $f = (array) $f;
            $item = ['name' => (string) ($f['name'] ?? ''), 'label' => (string) ($f['label'] ?? ($f['name'] ?? '')), 'type' => (string) ($f['type'] ?? 'text'), 'g' => (string) ($f['g'] ?? '')];
            /* 枚举样例透传（select 字段）：后端模板让 LLM 语义匹配（老路 2026-08-18） */
            if (isset($f['enum_options']) && $f['enum_options'] !== '') { $item['enum_options'] = (string) $f['enum_options']; }
            return $item;
        }, $fields)), JSON_UNESCAPED_UNICODE);
        $subsJson = json_encode(array_values(array_map(function ($f) {
            $f = (array) $f;
            return ['name' => (string) ($f['name'] ?? ''), 'label' => (string) ($f['label'] ?? ($f['name'] ?? '')), 'enum_options' => (string) ($f['enum_options'] ?? '')];
        }, $subs)), JSON_UNESCAPED_UNICODE);
        $scan = !empty($ctx['scan']);
        $title = (string) ($ctx['title'] ?? '智能录入');
        $bare = !empty($ctx['bare']); /* bare：只注入字段清单（SE_CFG），条由宿主按钮调用组件 */
        $cfg = '<script>window.SE_CFG=' . $fieldsJson . ';window.SE_SUBS=' . $subsJson . ';</script>';
        if ($bare) { return $cfg; }
        $out = '<div class="se-bar">'
            . '<span class="se-t">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</span>'
            . '<button type="button" onclick="SE.voiceDraft(\'\')">🎤 语音转写</button>'
            . '<button type="button" onclick="SE.extract(\'image\')">📷 拍照提取</button>'
            . '<button type="button" onclick="SE.extract(\'text\')">📄 文本提取</button>';
        if ($scan) {
            $out .= '<button type="button" onclick="SE.scanGo()">📷 扫码定位</button>';
        }
        $out .= '<span class="se-hint">三步一律：输入 → 预览（可编辑）→ 确认回填 · AI 只出草案</span>'
            . '<input type="file" id="se-file" accept="image/*" capture="environment" style="display:none">'
            . '</div>'
            . $cfg;
        return $out;
    }

    /** 字段级 🎤 语音按钮（选择焦点 → 转写窗 → 直接录入 / AI 拆填） */
    public static function renderFieldBtn(string $name, string $label = ''): string
    {
        return '<button type="button" class="se-fbtn" title="语音转写：' . htmlspecialchars($label !== '' ? $label : $name, ENT_QUOTES, 'UTF-8') . '"'
            . ' onclick="event.preventDefault();SE.voiceDraft(' . htmlspecialchars(json_encode($name, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') . ')">🎤</button>';
    }

    /** 📥 子表导入按钮（挂子表 foot：CSV/文本/JSON → AI 转 → 预览 → 追加行；列清单由宿主写进 .subcard[data-cols]） */
    public static function renderSubImport(): string
    {
        return '<button type="button" class="st-add st-imp" title="CSV/文本/JSON 批量导入子表" onclick="SE.subImport(this)">📥 导入</button>';
    }

    /** 组件 JS（统一逻辑：语音转写窗 / 提取录入三步 / 预览编辑 / 确认回填 / 扫码） */
    /** 组件 JS（纯脚本内容，不含 <script> 包裹——由宿主决定嵌套：master-render 单独包裹 / form.php 嵌在既有脚本块内）
        nowdoc（<<<'JS'）：不解析转义，正则里 \n \s \u 原样进 JS（老路 2026-08-14：heredoc 转义致正则炸 "missing /"） */
    public static function js(): string
    {
        return <<<'JS'
/* ═══ SmartEntry · 智能录入组件（老路 2026-08-14）═══ */
window.SE = window.SE || {};
(function(){
  SE.cfg = window.SE_CFG || [];
  SE.toast = function(msg){
    var t=document.createElement('div');
    t.textContent=msg;
    t.style.cssText='position:fixed;top:64px;left:50%;transform:translateX(-50%);background:rgba(30,34,40,.88);color:var(--white);padding:9px 18px;border-radius:10px;font-size:12.5px;z-index:9999;pointer-events:none';
    document.body.appendChild(t);
    setTimeout(function(){ t.remove(); }, 2600);
  };
  /* 字段清单：优先注入（后端可靠），备选扫描 DOM */
  SE.fields = function(){
    if(SE.cfg && SE.cfg.length) return SE.cfg;
    var out=[];
    document.querySelectorAll('form input.inp,form select.sel,form textarea.inp').forEach(function(el){
      if(el.disabled||el.readOnly) return;
      if(el.type==='hidden'||el.type==='file'||el.type==='submit'||el.type==='button') return;
      var name=el.getAttribute('name'); if(!name||name.indexOf('_subs')===0) return;
      var label=name;
      var cell=el.closest('.f-ctl-cell,.mi-item,.field');
      if(cell){ var lb=cell.querySelector('.field-label'); if(lb&&lb.textContent.trim()) label=lb.textContent.trim(); }
      out.push({name:name,label:label,type:el.tagName==='SELECT'?'select':(el.type==='date'?'date':'text')});
    });
    return out;
  };
  /* 当前聚焦字段（语音转写默认目标） */
  SE.activeField = function(){
    var a=document.activeElement;
    if(a&&(a.tagName==='INPUT'||a.tagName==='TEXTAREA')) return a.getAttribute('name')||'';
    return '';
  };
  SE.fmtDate = function(s){
    if(!s) return '';
    s=String(s).trim();
    if(/^\d{4}-\d{2}-\d{2}/.test(s)) return s.slice(0,10);
    var m=s.match(/(\d{4})[年\/.\-](\d{1,2})[月\/.\-](\d{1,2})/);
    if(m) return m[1]+'-'+('0'+m[2]).slice(-2)+'-'+('0'+m[3]).slice(-2);
    m=s.match(/(\d{1,2})[月\/.](\d{1,2})日?/);
    if(m){ var y=new Date().getFullYear(); return y+'-'+('0'+m[1]).slice(-2)+'-'+('0'+m[2]).slice(-2); }
    return '';
  };
  /* 字段类型查询（SE.fields 清单带 type） */
  SE.typeOf=function(name){
    var fs=SE.fields(), i;
    for(i=0;i<fs.length;i++){ if(fs[i].name===name) return fs[i].type||'text'; }
    return 'text';
  };
  /* 按字段类型清洗转写文本（老路 2026-08-14：语音识别出来根据输入框类型自动正则处理——如去掉句号）
     number 只留数字小数点 / tel 只留数字 / email 去标点空格 / date 转 yyyy-mm-dd / text 去中文标点压空格 / textarea 保标点只规整换行 */
  SE.cleanByType=function(text, type){
    var t=String(text==null?'':text).trim();
    if(!t) return t;
    var punct=/[。，、；：？！""''（）《》【】…\u2014]/g;
    type=String(type||'text');
    if(type==='number'){ return t.replace(/[^\d.]/g,'').replace(/^\.+/,''); }
    if(type==='tel'){ return t.replace(/\D/g,''); }
    if(type==='email'){ return t.replace(/\s+/g,'').replace(punct,''); }
    if(type==='date'){ var fd=SE.fmtDate(t); return fd!==''?fd:t.replace(punct,''); }
    if(type==='textarea'){ return t.replace(/\s*\n\s*/g,'\n').trim(); }
    return t.replace(punct,'').replace(/\s+/g,' ').trim();
  };
  /* 回填表单（逐字段赋值 + input/change 事件）
     修复 2026-08-19：master 模式信息条(mi-bar)与表单主体同 name 且信息条 DOM 在前
     → 跳过 .mi-bar 内控件 + readonly/disabled/hidden，选表单主体可编辑控件 */
  SE.fill = function(values){
    var n=0;
    Object.keys(values).forEach(function(k){
      var el=null;
      var els=document.querySelectorAll('[name="'+k+'"]');
      for(var i=0;i<els.length;i++){
        var c=els[i];
        if(c.closest('.mi-bar')) continue;   /* 信息条=只读展示，跳过 */
        if(c.readOnly||c.disabled||c.type==='hidden') continue;
        el=c; break;
      }
      if(!el) return;
      var v=values[k]===null||values[k]===undefined?'':String(values[k]);
      if(el.tagName==='SELECT'){ var hit=false; for(var i2=0;i2<el.options.length;i2++){ if(el.options[i2].value===v){ el.selectedIndex=i2; hit=true; break; } } if(!hit) el.selectedIndex=0; }
      else if(el.type==='date'){ el.value=SE.fmtDate(v); }
      else { el.value=SE.cleanByType(v, SE.typeOf(k)); }
      el.dispatchEvent(new Event('input',{bubbles:true}));
      el.dispatchEvent(new Event('change',{bubbles:true}));
      n++;
    });
    return n;
  };
  /* 弹窗骨架 */
  function dlg(title, bodyHtml){
    var d=document.createElement('div'); d.className='se-dlg on';
    d.innerHTML='<div class="db"><div class="dt">'+title+' <button class="dx" type="button">✕</button></div>'+bodyHtml+'</div>';
    d.querySelector('.dx').onclick=function(){ d.remove(); };
    d.addEventListener('click',function(e){ if(e.target===d) d.remove(); });
    document.body.appendChild(d);
    return d;
  }
  function esc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
  /* 预览表（可编辑）：rows=[{name,label,value}] → 确认回填 */
  SE.preview = function(rows, onConfirm){
    var d=dlg('🔎 预览确认 · 可编辑后回填','<div class="d-tip">以下为 AI 提取草案，请核对修改，确认后回填表单（人确认才落表单）</div>'
      +'<table class="se-prev"><thead><tr><th style="width:130px">字段</th><th>值（可编辑）</th></tr></thead><tbody></tbody></table>'
      +'<div class="se-btns"><button type="button" class="btn gray" id="se-pv-cancel">取消</button><button type="button" class="btn btn-p" id="se-pv-ok">✅ 确认回填</button></div>'
      +'<div class="se-msg"></div>');
    var tb=d.querySelector('tbody');
    var filled=rows.filter(function(r){ return r.value!==''&&r.value!=null; });
    if(!filled.length){ tb.innerHTML='<tr class="empty"><td colspan="2">AI 未提取到内容，可调整输入或字段后重试</td></tr>'; }
    filled.forEach(function(r){
      var tr=document.createElement('tr');
      tr.innerHTML='<td class="lb">'+esc(r.label)+'</td><td><input data-n="'+esc(r.name)+'" value="'+esc(r.value)+'"></td>';
      tb.appendChild(tr);
    });
    d.querySelector('#se-pv-cancel').onclick=function(){ d.remove(); };
    d.querySelector('#se-pv-ok').onclick=function(){
      var vals={};
      d.querySelectorAll('.se-prev input[data-n]').forEach(function(inp){ vals[inp.getAttribute('data-n')]=inp.value; });
      var n=onConfirm?onConfirm(vals):SE.fill(vals);
      d.querySelector('.se-msg').textContent='✅ 已回填 '+n+' 个字段（保存表单生效）';
      d.remove();
      SE.toast('已回填 '+n+' 个字段');
    };
  };
  /* ③-A1 按使用让位广播（2026-09-01：中心页语音占用识别器 → 通知父页 VA 暂停监听；结束 → 恢复唤醒）
     iframe 中心页 window.VA 不存在（VA 注入在桌面父页），必须走 BroadcastChannel 跨页广播 */
  SE.bcPost = function(act){
    try{
      if(!SE._bc && window.BroadcastChannel){ SE._bc = new BroadcastChannel('xf-voice'); }
      if(SE._bc){ SE._bc.postMessage({act: act}); }
    }catch(e){}
  };
  /* ③-A2 窗口上下文上报（2026-09-01：中心页激活/加载时广播 va-ctx → 父页 VA 对话结合当前窗口回答） */
  SE.bcPostMsg = function(obj){
    try{
      if(!SE._bc && window.BroadcastChannel){ SE._bc = new BroadcastChannel('xf-voice'); }
      if(SE._bc){ SE._bc.postMessage(obj); }
    }catch(e){}
  };
  SE.reportCtx = function(extra){
    var ctx = { page: location.pathname || '', title: document.title || '', at: new Date().toISOString().slice(0, 19) };
    if(extra && typeof extra === 'object'){
      for(var k in extra){ if(Object.prototype.hasOwnProperty.call(extra, k)){ ctx[k] = extra[k]; } }
    }
    SE.bcPostMsg({act: 'va-ctx', ctx: ctx});
    return ctx;
  };
  /* 页面加载自动上报当前窗口上下文（谁在看什么 → VA 知道） */
  (function(){
    function _rc(){ SE.reportCtx(); }
    if(document.readyState === 'loading'){ document.addEventListener('DOMContentLoaded', _rc); } else { _rc(); }
  })();
  /* 🎤 语音转写窗：停止 → 智能分流（简单=直接填入，复杂=AI 格式化）→ 确认反写控件（老路 2026-08-14 体验升级） */
  SE.voiceDraft = function(fieldName){
    var SR=window.SpeechRecognition||window.webkitSpeechRecognition;
    if(!SR){ SE.toast('当前浏览器不支持语音识别，建议用 Chrome/Edge'); return; }
    var target=fieldName||SE.activeField();
    var fmap={}; SE.fields().forEach(function(f){ fmap[f.name]=f.label; });
    var d=dlg('🎤 语音转写','<div class="d-tip" id="se-v-tip">目标字段：<b>'+(target?esc(fmap[target]||target):'未聚焦——请先在表单里点击要填写的字段，再点语音')+'</b>　·　停止后按内容自动分流：简单直接填入，复杂 AI 格式化</div>'
      +'<div class="se-vicon"><span class="se-rec"></span>正在聆听…请清晰说出内容</div>'
      +'<div class="se-voice" id="se-vtxt"><span class="ph">（转写内容显示在这里）</span></div>'
      +'<div class="se-btns"><button type="button" class="btn gray" id="se-v-stop">⏹ 停止</button>'
      +'<button type="button" class="btn btn-p" id="se-v-direct">✅ 直接填入</button>'
      +'<button type="button" class="btn" id="se-v-ai">🤖 AI 格式化</button></div>'
      +'<div class="se-msg"></div>');
    var finalText='', stopped=false;
    /* 🔧 修复 2026-08-19：Web Speech API 同页单会话——浮球（voice-assistant）常驻监听占用了识别器，
       表单字段语音再 start 冲突 →「正在聆听…」但无结果。弹窗期间暂停浮球，关闭/完成时恢复 */
    var VA=window.VA, vaWasRec=false;
    if(VA&&VA.rec){ try{ vaWasRec=true; VA.rec.stop(); }catch(e){} }
    SE.bcPost('va-busy'); /* ③-A1：广播让位（iframe 场景父页 VA 暂停监听） */
    var restoreVA=function(){
      if(VA&&vaWasRec&&VA.rec){ try{ VA.rec.start(); }catch(e){} }
      SE.bcPost('va-idle'); /* ③-A1：语音结束恢复父页 VA 唤醒 */
    };
    /* 弹窗被移除（✕/外部点击/流程完成）→ 恢复浮球识别器 */
    var vaObs=null;
    if(window.MutationObserver){
      vaObs=new MutationObserver(function(muts){
        muts.forEach(function(m){
          m.removedNodes.forEach(function(n){ if(n===d){ if(vaObs) vaObs.disconnect(); restoreVA(); } });
        });
      });
      vaObs.observe(document.body,{childList:true});
    }
    var rec=new SR();
    rec.lang='zh-CN'; rec.continuous=true; rec.interimResults=true;
    rec.onresult=function(e){
      var interim='';
      for(var i=e.resultIndex;i<e.results.length;i++){
        var t=e.results[i][0].transcript;
        if(e.results[i].isFinal) finalText+=t; else interim+=t;
      }
      var box=d.querySelector('#se-vtxt');
      box.innerHTML=esc(finalText)+(interim?'<span style="color:var(--warm-gray)">（'+esc(interim)+'）</span>':'');
    };
    /* 修复 2026-08-19：识别错误全量提示（原只处理 not-allowed，network/no-speech 静默致"不识别"假象）；start 抛异常捕获 */
    rec.onerror=function(e){
      SE.bcPost('va-idle'); /* ③-A1：错误结束识别 → 恢复 */
      var em=e&&e.error||'unknown';
      var tip=d.querySelector('#se-v-tip');
      if(em==='not-allowed'){ if(tip) tip.textContent='❌ 麦克风权限被拒绝——请点地址栏🔒允许麦克风后重试'; SE.toast('麦克风权限被拒绝'); }
      else if(em==='no-speech'){ if(tip) tip.textContent='❌ 未听到声音——请靠近麦克风清晰说出内容'; }
      else if(em==='network'||em==='service-not-allowed'){ if(tip) tip.textContent='❌ 语音识别服务不可用（网络/服务限制）——可改用「📄 文本」或手动输入'; SE.toast('语音识别服务暂不可用'); }
      else if(em==='audio-capture'){ if(tip) tip.textContent='❌ 未检测到麦克风设备——请检查系统麦克风'; }
      else { if(tip) tip.textContent='❌ 语音识别出错（'+em+'）——请重试或改用文本输入'; }
    };
    rec.onend=function(){
      SE.bcPost('va-idle'); /* ③-A1：自然结束 → 恢复 */
      var tip=d.querySelector('#se-v-tip');
      if(!finalText&&!stopped&&tip) tip.textContent='🔁 未识别到内容——请重试（确认麦克风可用/靠近说话）';
    };
    /* ③-A1：广播 va-busy 后稍候（父页 VA 释放识别器）再启动，避免同页单会话冲突 */
    setTimeout(function(){ try{ rec.start(); }catch(e){
      var tip2=d.querySelector('#se-v-tip');
      if(tip2) tip2.textContent='❌ 无法启动语音识别——请检查浏览器麦克风权限设置';
    } }, 120);
    function stopRec(){ stopped=true; try{ rec.stop(); }catch(e){} SE.bcPost('va-idle'); /* ③-A1：手动停止 → 恢复 */ }
    /* 简单判断：短句、无多信息点分隔、无 数值+单位 → 直接填入即可（不用 AI） */
    function isSimple(t){
      t=(t||'').trim();
      if(!t) return false;
      if(t.length>24) return false;
      if(/[\s，,。;；、]/.test(t)) return false;
      if(/\d+\s*(克|千克|kg|公斤|毫升|ml|升|l|元|块|箱|袋|包|瓶|桶|吨|斤|条|个)/i.test(t)) return false;
      return true;
    }
    function stopBtn(){
      var sb=d.querySelector('#se-v-stop');
      sb.textContent='🔁 重听';
      if(!finalText){ d.querySelector('#se-v-tip').textContent='未识别到内容——请重试或检查麦克风'; return; }
      var simple=isSimple(finalText);
      var dBtn=d.querySelector('#se-v-direct'), aBtn=d.querySelector('#se-v-ai');
      dBtn.classList.toggle('btn-p', simple);
      aBtn.classList.toggle('btn-p', !simple);
      d.querySelector('#se-v-tip').textContent=simple
        ? '✅ 内容简单——点「直接填入」即可反写控件；也可「AI 格式化」拆字段'
        : '🤖 内容较复杂——建议「AI 格式化」拆字段；也可直接填入当前控件';
      d.querySelector('.se-msg').textContent='已识别 '+finalText.length+' 字';
    }
    d.querySelector('#se-v-stop').onclick=function(){
      stopRec(); stopBtn();
    };
    /* 直接填入当前控件 + 高亮确认反写 */
    d.querySelector('#se-v-direct').onclick=function(){
      stopRec();
      if(!finalText.trim()){ SE.toast('请先说话'); return; }
      if(!target){ SE.toast('请先在表单里点击目标字段'); return; }
      var el=null;
      var els=document.querySelectorAll('[name="'+target+'"]');
      for(var i3=0;i3<els.length;i3++){ var cc=els[i3]; if(cc.closest('.mi-bar')) continue; if(!cc.readOnly&&!cc.disabled&&cc.type!=='hidden'){ el=cc; break; } }
      if(!el){ SE.toast('目标字段不存在'); return; }
      /* 按输入框类型清洗转写文本（如去掉句号；number/tel/date 按类型正则）——老路 2026-08-14 */
      var cleaned=SE.cleanByType(finalText, SE.typeOf(target));
      el.value=cleaned;
      el.dispatchEvent(new Event('input',{bubbles:true}));
      el.dispatchEvent(new Event('change',{bubbles:true}));
      /* 确认反写：高亮闪烁提示已填入 */
      el.scrollIntoView({block:'center',behavior:'smooth'});
      var old=el.style.cssText;
      el.style.cssText='box-shadow:0 0 0 3px rgba(239,159,39,.6);border-color:#EF9F27;background:#FFF9EC';
      setTimeout(function(){ el.style.cssText=old; }, 1600);
      d.remove();
      SE.toast('✅ 已填入「'+(fmap[target]||target)+'」：'+cleaned.slice(0,24)+(cleaned.length>24?'…':''));
    };
    /* AI 格式化：整句按字段清单拆解 → 预览确认回填 */
    d.querySelector('#se-v-ai').onclick=function(){
      stopRec();
      if(!finalText.trim()){ SE.toast('请先说话，转写内容为空'); return; }
      var fs=SE.fields().filter(function(f){ return f.name!==target; });
      var cur=null; if(target){ var t2=SE.fields().filter(function(f){return f.name===target;})[0]; if(t2) cur=t2; }
      if(cur) fs=[cur].concat(fs);
      d.querySelector('.se-msg').textContent='🤖 AI 格式化中（约 5-20 秒）…';
      fetch('/api/smart/voice-fill',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({form_code:(window.SE_FORM_CODE||''),text:finalText,fields:fs.map(function(f){return {name:f.name,label:f.label,type:f.type||'text',enum_options:f.enum_options||''};})})})
        .then(function(r){return r.json();}).then(function(j){
          if(!j.ok){ d.querySelector('.se-msg').textContent='❌ '+(j.error||'拆填失败'); return; }
          var vals=j.fields||{};
          var rows=Object.keys(vals).map(function(k){ return {name:k,label:fmap[k]||k,value:vals[k]}; });
          d.remove();
          SE.preview(rows, SE.fill);
        }).catch(function(){ SE.toast('网络错误'); });
    };
  };
  /* 📷/📄 提取录入：输入（拍照或文本）→ 勾选目标控件 → AI 提取 → 预览确认回填 */
  SE.extract = function(mode){
    var fs=SE.fields();
    var d=dlg(mode==='image'?'📷 拍照提取（+无规则文本）':'📄 无规则文本提取',''
      +(mode==='image'?'<div class="d-tip">拍照（或选图）后，AI 按勾选的控件提取结构化数据。也可切「文本」粘贴一段无规则文字。</div>'
        :'<div class="d-tip">粘贴无规则文本（如一段记录/说明），AI 按勾选的控件提取结构化数据。也可切「拍照」。</div>')
      +'<div class="se-tabs"><button type="button" class="on" data-m="image">📷 拍照</button><button type="button" data-m="text">📄 文本</button></div>'
      +'<div id="se-x-input">'+(mode==='image'
          ?'<div style="text-align:center;padding:14px;border:1px dashed var(--p-line,var(--cream-2));border-radius:10px"><button type="button" class="btn" id="se-x-pick">📷 选择/拍摄图片</button><div id="se-x-img" style="margin-top:10px"></div></div>'
          :'<textarea id="se-x-text" rows="5" class="se-inp" placeholder="粘贴无规则文本…"></textarea>')
        +'</div>'
      +'<div class="d-step">2️⃣ 选择本次要录入的控件（AI 只填勾选的字段）</div>'
      +'<div class="se-picks" id="se-x-picks"></div>'
      +'<div class="se-btns"><button type="button" class="btn gray" id="se-x-cancel">取消</button><button type="button" class="btn btn-p" id="se-x-go">🤖 提取</button></div>'
      +'<div class="se-msg" id="se-x-msg"></div>');
    /* 输入 tab 切换 */
    var curM=mode;
    d.querySelectorAll('.se-tabs button').forEach(function(b){
      b.onclick=function(){
        d.querySelectorAll('.se-tabs button').forEach(function(x){x.classList.remove('on');});
        b.classList.add('on'); curM=b.getAttribute('data-m');
        var box=d.querySelector('#se-x-input');
        box.innerHTML=curM==='image'
          ?'<div style="text-align:center;padding:14px;border:1px dashed var(--p-line,var(--cream-2));border-radius:10px"><button type="button" class="btn" id="se-x-pick">📷 选择/拍摄图片</button><div id="se-x-img" style="margin-top:10px"></div></div>'
          :'<textarea id="se-x-text" rows="5" class="se-inp" placeholder="粘贴无规则文本…"></textarea>';
        if(curM==='image') bindPick();
      };
    });
    /* 勾选字段：按组分（g）渲染，组头整组开关，默认全选（字段多时先点组头收放） */
    var picks=d.querySelector('#se-x-picks');
    if(!fs.length){ picks.innerHTML='<div class="se-msg">页面没有可填写的字段</div>'; }
    var groups={};
    fs.forEach(function(f,i){ var g=f.g||'全部字段'; (groups[g]=groups[g]||[]).push(i); });
    Object.keys(groups).forEach(function(g){
      var idxs=groups[g];
      var gh=document.createElement('div');
      gh.style.cssText='display:flex;align-items:center;gap:8px;font-size:11.5px;font-weight:500;color:var(--p-info,var(--brand2));margin:8px 2px 4px;grid-column:1/-1';
      var gcb=document.createElement('input'); gcb.type='checkbox'; gcb.checked=true;
      gcb.addEventListener('change',function(){
        idxs.forEach(function(i){ var c=d.querySelector('.se-pick[data-i="'+i+'"]'); if(c){ c.classList.toggle("on",gcb.checked); c.querySelector("input").checked=gcb.checked; } });
      });
      var gs=document.createElement('span'); gs.textContent=g+'（'+idxs.length+'）';
      gh.appendChild(gcb); gh.appendChild(gs);
      picks.appendChild(gh);
      idxs.forEach(function(i){
        var f=fs[i];
        var lb=document.createElement('label'); lb.className='se-pick on'; lb.setAttribute('data-i',i);
        lb.innerHTML='<input type="checkbox" checked><span class="pl"></span>';
        lb.querySelector('.pl').textContent=f.label;
        lb.querySelector('input').addEventListener('change',function(){ lb.classList.toggle('on',this.checked); });
        picks.appendChild(lb);
      });
    });
    function chosen(){
      var out=[];
      picks.querySelectorAll('.se-pick input:checked').forEach(function(cb){
        var lb=cb.closest('.se-pick');
        var i=parseInt(lb.getAttribute('data-i'),10);
        if(!isNaN(i)&&fs[i]){ var it={name:fs[i].name,label:fs[i].label,type:fs[i].type||'text'}; if(fs[i].enum_options) it.enum_options=fs[i].enum_options; out.push(it); }
      });
      return out;
    }
    function bindPick(){
      var pb=d.querySelector('#se-x-pick');
      if(!pb) return;
      pb.onclick=function(){
        var inp=document.getElementById('se-file');
        if(!inp){ inp=document.createElement('input'); inp.type='file'; inp.id='se-file'; inp.accept='image/*'; inp.style.display='none'; document.body.appendChild(inp); }
        inp.onchange=function(){
          var f=inp.files[0]; if(!f) return;
          var rd=new FileReader();
          rd.onload=function(){
            var box=d.querySelector('#se-x-img');
            box.innerHTML='<img src="'+rd.result+'" style="max-width:100%;max-height:240px;border-radius:8px;border:1px solid var(--p-line)">';
            d.setAttribute('data-img',rd.result);
          };
          rd.readAsDataURL(f); inp.value='';
        };
        inp.click();
      };
    }
    bindPick();
    d.querySelector('#se-x-cancel').onclick=function(){ d.remove(); };
    /* 两步人机协作（老路 2026-08-18）：①OCR 出文字给人看（可编辑修正）→ ②确认后带枚举说明转 JSON → 回填
       语音/照片/表格识别一贯之：先出文字 → 人确认 → 转主子表 JSON → 回填 */
    d.querySelector('#se-x-go').onclick=function(){
      var sel=chosen();
      if(!sel.length){ d.querySelector('#se-x-msg').textContent='请至少勾选一个控件'; return; }
      if(curM==='image'){
        var img=d.getAttribute('data-img');
        if(!img){ d.querySelector('#se-x-msg').textContent='请先选择图片'; return; }
        /* ① OCR：视觉模型提取文字 → 展示给人看（可编辑） */
        d.querySelector('#se-x-msg').textContent='🔍 视觉识别文字中…';
        fetch('/api/smart/extract',{method:'POST',headers:{'Content-Type':'application/json'},
          body:JSON.stringify({form_code:(window.SE_FORM_CODE||''),fields:sel,subs:(window.SE_SUBS||[]),image:img,step:'ocr'})})
          .then(function(r){return r.json();}).then(function(j){
            if(!j.ok){ d.querySelector('#se-x-msg').textContent='❌ '+(j.error||'识别失败'); return; }
            var ocrText=j.text||'';
            /* 展示文字编辑区 + 转换按钮 */
            d.querySelector('#se-x-input').innerHTML='<div class="d-tip">① 已识别图片文字（可修改，识别可能不完整）</div>'
              +'<textarea id="se-ocr-text" rows="8" class="se-inp" style="width:100%;font-family:ui-monospace,monospace;font-size:11.5px">'+esc(ocrText)+'</textarea>'
              +'<div style="margin-top:8px;display:flex;gap:6px;align-items:center"><button type="button" class="btn btn-p" id="se-ocr-conv">② 确认 → 转表单</button>'
              +'<button type="button" class="btn gray" id="se-ocr-repick">↩ 重选图片</button><span style="font-size:11px;color:var(--p-sub)">人工核对后点转换，AI 带枚举说明组织字段</span></div>';
            d.querySelector('#se-ocr-conv').onclick=function(){
              var t=(document.getElementById('se-ocr-text')||{}).value||'';
              if(!t.trim()){ d.querySelector('#se-x-msg').textContent='文字为空，请修正或重选'; return; }
              /* ② convert：文字 + 枚举 → 转 JSON → 预览回填 */
              d.querySelector('#se-x-msg').textContent='🤖 组织表单字段中…';
              fetch('/api/smart/extract',{method:'POST',headers:{'Content-Type':'application/json'},
                body:JSON.stringify({form_code:(window.SE_FORM_CODE||''),fields:sel,subs:(window.SE_SUBS||[]),text:t,step:'convert'})})
                .then(function(r){return r.json();}).then(function(j2){
                  if(!j2.ok){ d.querySelector('#se-x-msg').textContent='❌ '+(j2.error||'转换失败'); return; }
                  var vals=j2.fields||{};
                  var rows=Object.keys(vals).map(function(k){ return {name:k,label:(function(){ var x=sel.filter(function(s){return s.name===k;})[0]; return x?x.label:k; })(),value:vals[k]}; });
                  var imgDlg=d; d.remove();
                  SE.preview(rows, function(v){ SE.fill(v); SE.fillSubs(j2); });
                }).catch(function(){ d.querySelector('#se-x-msg').textContent='网络错误'; });
            };
            d.querySelector('#se-ocr-repick').onclick=function(){
              d.querySelector('#se-x-input').innerHTML='<div style="text-align:center;padding:14px;border:1px dashed var(--p-line,var(--cream-2));border-radius:10px"><button type="button" class="btn" id="se-x-pick2">📷 选择/拍摄图片</button><div id="se-x-img2"></div></div>';
              var pb2=d.querySelector('#se-x-pick2');
              pb2.onclick=function(){ var inp=document.getElementById('se-file'); if(!inp){ inp=document.createElement('input'); inp.type='file'; inp.id='se-file'; inp.accept='image/*'; inp.style.display='none'; document.body.appendChild(inp); } inp.onchange=function(){ var f=inp.files[0]; if(!f) return; var rd=new FileReader(); rd.onload=function(){ d.querySelector('#se-x-img2').innerHTML='<img src="'+rd.result+'" style="max-width:100%;max-height:240px;border-radius:8px">'; d.setAttribute('data-img',rd.result); }; rd.readAsDataURL(f); inp.value=''; }; inp.click(); };
            };
          }).catch(function(){ d.querySelector('#se-x-msg').textContent='网络错误'; });
      } else {
        var tx=d.querySelector('#se-x-text');
        var t=tx?tx.value.trim():'';
        if(!t){ d.querySelector('#se-x-msg').textContent='请先粘贴文本'; return; }
        /* 文本直接转 JSON（已是文字，无需 OCR 步） */
        d.querySelector('#se-x-msg').textContent='🤖 组织表单字段中…';
        fetch('/api/smart/extract',{method:'POST',headers:{'Content-Type':'application/json'},
          body:JSON.stringify({form_code:(window.SE_FORM_CODE||''),fields:sel,subs:(window.SE_SUBS||[]),text:t,step:'convert'})})
          .then(function(r){return r.json();}).then(function(j){
            if(!j.ok){ d.querySelector('#se-x-msg').textContent='❌ '+(j.error||'转换失败'); return; }
            var vals=j.fields||{};
            var rows=Object.keys(vals).map(function(k){ return {name:k,label:(function(){ var x=sel.filter(function(s){return s.name===k;})[0]; return x?x.label:k; })(),value:vals[k]}; });
            var imgDlg=d; d.remove();
            SE.preview(rows, function(v){ SE.fill(v); SE.fillSubs(j); });
          }).catch(function(){ d.querySelector('#se-x-msg').textContent='网络错误'; });
      }
    };
  };
  /* 📷 扫码定位（master 模式复用） */
  SE.scanGo = function(){
    if(!('BarcodeDetector' in window)){ SE.toast('当前浏览器不支持扫码，建议用 Edge/Chrome'); return; }
    if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia){ SE.toast('无摄像头权限'); return; }
    var d=dlg('📷 扫码定位','<video id="se-scan-v" autoplay playsinline style="width:100%;max-height:280px;background:#111;border-radius:8px"></video>'
      +'<div class="d-tip" style="margin-top:8px">对准条码，自动识别后跳转记录…</div>');
    navigator.mediaDevices.getUserMedia({video:{facingMode:'environment'}}).then(function(stream){
      var v=d.querySelector('#se-scan-v'); v.srcObject=stream;
      var det=new BarcodeDetector({formats:['qr_code','ean_13','ean_8','code_128','code_39','upc_a','upc_e','data_matrix']});
      var timer=setInterval(function(){
        det.detect(v).then(function(codes){
          if(codes&&codes.length){
            var val=codes[0].rawValue;
            stream.getTracks().forEach(function(t){t.stop();});
            clearInterval(timer); d.remove();
            location.href='/form.php?f='+(window.SE_FORM_CODE||'')+'&q='+encodeURIComponent(val);
          }
        }).catch(function(){});
      },600);
    }).catch(function(e){ d.remove(); SE.toast('摄像头开启失败'); });
  };
  /* 🧬 提取结果子表回填：j={sub:{sk:[{col:val}]}} → 找子表容器 → 预览可编辑 → 人确认追加（小八核验 2026-08-18：明细必须真回填，非 toast） */
  SE.fillSubs = function(j){
    if(!j || !j.sub) return;
    Object.keys(j.sub).forEach(function(sk){
      var srows=j.sub[sk]||[];
      if(!srows.length) return;
      var sub=document.querySelector('.subcard[data-sub="'+sk+'"]');
      if(!sub){ SE.toast('✅ 已提取 '+srows.length+' 行明细（'+sk+'），页面无对应子表'); return; }
      /* 列清单：优先子表容器 data-cols，兜底 SE_SUBS columns */
      var cols=[];
      try{ cols=JSON.parse(sub.getAttribute('data-cols')||'[]'); }catch(e){}
      if(!cols.length){
        var sd=(window.SE_SUBS||[]).filter(function(s){return s.name===sk;})[0];
        if(sd){ try{ var cc=JSON.parse(sd.enum_options||'{}'); cols=(cc.columns||[]).map(function(c){return {name:c.name,label:c.label};}); }catch(e2){} }
      }
      if(!cols.length){ SE.toast('✅ 已提取 '+srows.length+' 行明细（'+sk+'），列定义缺失'); return; }
      SE.subPreview(sk, sub, cols, srows);
    });
  };
  /* 📥 子表导入：CSV/文本/JSON → AI 转 JSON → 预览（可编辑）→ 追加到子表（老路 2026-08-14） */
  SE.subImport = function(btn){
    var sub=btn.closest('.subcard');
    if(!sub){ SE.toast('未找到子表容器'); return; }
    var sk=sub.getAttribute('data-sub')||'';
    var cols=[];
    try{ cols=JSON.parse(sub.getAttribute('data-cols')||'[]'); }catch(e){}
    if(!cols.length){ /* 兜底：从表头读列（跳过 # 与 操作） */
      sub.querySelectorAll('thead th').forEach(function(th){
        var t=(th.textContent||'').trim().replace(/\*/g,'');
        if(t&&t!=='#'&&t!=='操作') cols.push({name:'c'+(cols.length+1),label:t});
      });
    }
    var d=dlg('📥 子表导入：'+sk,'<div class="d-tip">粘贴 CSV/TSV 文本（首行表头）或 JSON 数组，也可上传 CSV 文件——AI 转成子表行，预览可编辑后追加</div>'
      +'<div class="se-tabs"><button type="button" class="on" data-m="text">📄 粘贴文本</button><button type="button" data-m="file">📁 上传 CSV</button></div>'
      +'<div id="se-si-input"><textarea id="se-si-text" rows="6" class="se-inp" placeholder="CSV：&#10;原料名称,数量,单位&#10;白砂糖,25,kg&#10;大豆油,10,桶&#10;&#10;或 JSON 数组：&#10;[{\"原料名称\":\"白砂糖\",\"数量\":25,\"单位\":\"kg\"}]"></textarea></div>'
      +'<div class="d-step">列映射（AI 自动对应）：'+(cols.map(function(c){return '<b style="color:var(--p-info)">'+esc(c.label)+'</b>';}).join(' · '))+'</div>'
      +'<div class="se-btns"><button type="button" class="btn gray" id="se-si-cancel">取消</button><button type="button" class="btn btn-p" id="se-si-go">🤖 转换预览</button></div>'
      +'<div class="se-msg" id="se-si-msg"></div>');
    var curM='text';
    d.querySelectorAll('.se-tabs button').forEach(function(b){
      b.onclick=function(){
        d.querySelectorAll('.se-tabs button').forEach(function(x){x.classList.remove('on');});
        b.classList.add('on'); curM=b.getAttribute('data-m');
        var box=d.querySelector('#se-si-input');
        if(curM==='file'){
          box.innerHTML='<div style="text-align:center;padding:14px;border:1px dashed var(--p-line,var(--cream-2));border-radius:10px"><button type="button" class="btn" id="se-si-file">📁 选择 CSV 文件</button><div style="margin-top:8px;font-size:11px;color:var(--p-hint)">支持 UTF-8 / GBK 编码自动识别</div></div>';
          d.querySelector('#se-si-file').onclick=function(){
            var inp=document.createElement('input'); inp.type='file'; inp.accept='.csv,.txt';
            inp.onchange=function(){
              var f=inp.files[0]; if(!f) return;
              var rd=new FileReader();
              rd.onload=function(){ d.setAttribute('data-csv',rd.result); d.querySelector('#se-si-msg').textContent='已读入 '+f.name+'（'+(rd.result||'').length+' 字符）'; };
              rd.readAsText(f);
            };
            inp.click();
          };
        } else {
          box.innerHTML='<textarea id="se-si-text" rows="6" class="se-inp" placeholder="CSV / TSV / JSON…"></textarea>';
        }
      };
    });
    d.querySelector('#se-si-cancel').onclick=function(){ d.remove(); };
    d.querySelector('#se-si-go').onclick=function(){
      var content=curM==='file'?(d.getAttribute('data-csv')||''):(function(){ var t=d.querySelector('#se-si-text'); return t?t.value:''; })();
      if(!content.trim()){ d.querySelector('#se-si-msg').textContent='请先粘贴内容或选择文件'; return; }
      d.querySelector('#se-si-msg').textContent='🤖 AI 转换中（约 10-30 秒）…';
      fetch('/api/smart/sub-import',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({content:content.slice(0,8000),columns:cols})})
        .then(function(r){return r.json();}).then(function(j){
          if(!j.ok){ d.querySelector('#se-si-msg').textContent='❌ '+(j.error||'转换失败'); return; }
          var rows=j.rows||[];
          if(!rows.length){ d.querySelector('#se-si-msg').textContent='AI 未解析出数据行'; return; }
          d.remove();
          SE.subPreview(sk, sub, cols, rows);
        }).catch(function(){ d.querySelector('#se-si-msg').textContent='网络错误'; });
    };
  };
  /* 子表预览（可编辑）→ 追加 */
  SE.subPreview = function(sk, sub, cols, rows){
    var d=dlg('🔎 预览 '+rows.length+' 行 · 可编辑后追加','<div class="d-tip">核对数据，可逐格修改，确认后追加到子表「'+sk+'」</div>'
      +'<div style="max-height:300px;overflow:auto;border:1px solid var(--p-line,var(--cream-2));border-radius:10px"><table class="se-prev" style="margin:0"><thead><tr><th>#</th>'
      +cols.map(function(c){return '<th>'+esc(c.label)+'</th>';}).join('')+'</tr></thead><tbody></tbody></table></div>'
      +'<div class="se-btns"><button type="button" class="btn gray" id="se-sp-cancel">取消</button><button type="button" class="btn btn-p" id="se-sp-ok">✅ 追加 '+rows.length+' 行</button></div>'
      +'<div class="se-msg"></div>');
    var tb=d.querySelector('tbody');
    rows.forEach(function(r,i){
      var tr=document.createElement('tr');
      tr.innerHTML='<td style="width:30px;color:var(--p-hint)">'+(i+1)+'</td>';
      cols.forEach(function(c){
        var td=document.createElement('td');
        var inp=document.createElement('input');
        inp.setAttribute('data-c',c.name);
        inp.value=(r[c.name]!==undefined&&r[c.name]!==null)?String(r[c.name]):'';
        td.appendChild(inp); tr.appendChild(td);
      });
      tb.appendChild(tr);
    });
    d.querySelector('#se-sp-cancel').onclick=function(){ d.remove(); };
    d.querySelector('#se-sp-ok').onclick=function(){
      var tbody=sub.querySelector('.st-body');
      if(!tbody){ SE.toast('未找到子表数据区'); d.remove(); return; }
      var n=0;
      d.querySelectorAll('.se-prev tbody tr').forEach(function(tr){
        var val={}; var any=false;
        tr.querySelectorAll('input[data-c]').forEach(function(inp){
          val[inp.getAttribute('data-c')]=inp.value; if(inp.value.trim()) any=true;
        });
        if(!any) return;
        var proto=tbody.querySelector('tr.st-row');
        if(!proto){ tbody.appendChild(document.createElement('tr')); n++; return; }
        var clone=proto.cloneNode(true);
        var idx=tbody.children.length;
        clone.querySelectorAll('input,select,textarea').forEach(function(i){ i.value=''; });
        clone.querySelectorAll('[data-f]').forEach(function(i){
          var f=i.getAttribute('data-f');
          if(f&&val[f]!==undefined) i.value=val[f];
        });
        clone.querySelectorAll('[name]').forEach(function(i){ i.name=i.name.replace(/\[\d+\]/,'['+idx+']'); });
        clone.querySelectorAll('[data-pg]').forEach(function(i){ i.removeAttribute('data-pg'); });
        tbody.appendChild(clone); n++;
      });
      d.remove();
      SE.toast('✅ 已追加 '+n+' 行到子表');
    };
  };
  /* 🔗 联动回填：watch 字段失焦/变更 → 查主数据 → 按 map 回填（老路 2026-08-14：选物料自动带出） */
  SE.linkage = function(rules){
    if(!rules||!rules.length) return;
    var cache={};
    rules.forEach(function(rule){
      var watch=rule.watch||'';
      var el=document.querySelector('[name="'+watch+'"]');
      if(!el) return;
      var timer=null;
      el.addEventListener('change',function(){ doLink(el, rule); });
      el.addEventListener('blur',function(){ if(timer) clearTimeout(timer); timer=setTimeout(function(){ doLink(el, rule); },300); });
    });
    function doLink(el, rule){
      var val=(el.value||'').trim();
      if(!val){ return; }
      var key=rule.form+'|'+val;
      var doFill=function(rec){
        var n=0;
        Object.keys(rule.map||{}).forEach(function(sf){
          var tf=rule.map[sf];
          if(!tf) return;
          var t=document.querySelector('[name="'+tf+'"]');
          if(!t) return;
          var v=rec&&rec[sf]!==undefined&&rec[sf]!==null?String(rec[sf]):'';
          if(t.tagName==='SELECT'){
            var hit=false;
            for(var oi=0;oi<t.options.length;oi++){ if(t.options[oi].value===v||t.options[oi].textContent===v){ t.selectedIndex=oi; hit=true; break; } }
            if(!hit) t.selectedIndex=0;
          } else { t.value=v; }
          t.dispatchEvent(new Event('input',{bubbles:true}));
          t.dispatchEvent(new Event('change',{bubbles:true}));
          var old=t.style.cssText;
          t.style.cssText='box-shadow:0 0 0 3px rgba(46,125,50,.5);border-color:var(--success);background:#F4FBF4';
          setTimeout(function(){ t.style.cssText=old; },1500);
          n++;
        });
        if(n) SE.toast('🔗 已联动回填 '+n+' 个字段');
      };
      if(cache[key]){ doFill(cache[key]); return; }
      fetch('/api/smart/lookup?form='+encodeURIComponent(rule.form||'')+'&by='+encodeURIComponent(rule.by||'code')+'&val='+encodeURIComponent(val))
        .then(function(r){return r.json();}).then(function(j){
          var rec=(j&&j.ok)?(j.record||null):null;
          cache[key]=rec;
          if(!rec){ SE.toast('未找到「'+val+'」对应记录'); return; }
          doFill(rec);
        }).catch(function(){});
    }
  };
  /* 初始化：注入的联动配置 */
  if(window.SE_LINKAGE&&window.SE_LINKAGE.length){ SE.linkage(window.SE_LINKAGE); }

  /* ═══ 🧮 子表列宽拖拽调整 + 记住（千人千面 · 老路 2026-08-18：调整宽度并记住；跨设备同步是必须的）
     后端 col_pref 按 user_key 隔离（跨设备同步）；localStorage 仅离线兜底缓存 */
  function initSubColResize(){
    if(window.__subColResizeInit) return;
    window.__subColResizeInit = true;
    var formKey = window.SE_FORM_CODE || location.pathname.split('/').pop() || '';
    var saved = {};       /* 生效中的宽度（后端+缓存合并，后端优先） */
    var pending = {};     /* 本次会话已改（防覆盖） */
    var lsKey = 'colw:' + formKey;
    /* 读后端偏好 → 合并缓存 → 应用 */
    function loadFromServer(){
      fetch('/api/col-pref?form=' + encodeURIComponent(formKey))
        .then(function(r){ return r.json(); })
        .then(function(j){
          var prefs = (j && j.ok) ? (j.prefs || []) : [];
          prefs.forEach(function(p){
            if(!pending[p.sub_key + ':' + p.col_key]){
              saved[p.sub_key + ':' + p.col_key] = p.width;
            }
          });
          /* 后端为主，localStorage 缓存兜底（后端无则该次会话已改的保留） */
          try{
            Object.keys(localStorage).forEach(function(k){
              if(k.indexOf(lsKey + ':') === 0){
                var rest = k.slice(lsKey.length + 1);
                if(!pending[rest] && saved[rest] === undefined){
                  saved[rest] = parseInt(localStorage.getItem(k) || '0', 10) || 0;
                }
              }
            });
          }catch(e){}
          applyAll();
        }).catch(function(){ applyAll(); });
    }
    function applyAll(){
      document.querySelectorAll('.subcard').forEach(function(sub){
        var sk = sub.getAttribute('data-sub') || '';
        sub.querySelectorAll('thead th').forEach(function(th, i){
          if(i === 0 || th.classList.contains('st-op')) return;
          var col = th.getAttribute('data-col') || String(i);
          var w = saved[sk + ':' + col];
          if(w && w > 20){ th.style.width = w + 'px'; th.style.minWidth = w + 'px'; th.style.maxWidth = w + 'px'; }
        });
      });
    }
    function saveW(sk, col, w){
      saved[sk + ':' + col] = w;
      pending[sk + ':' + col] = true;
      /* 后端同步（跨设备）+ 缓存兜底 */
      try{ localStorage.setItem(lsKey + ':' + sk + ':' + col, String(w)); }catch(e){}
      fetch('/api/col-pref', { method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ form: formKey, sub: sk, col: col, width: w }) }).catch(function(){});
    }
    function bindDrag(th, sk, col){
      var grip = document.createElement('span');
      grip.className = 'st-col-grip';
      grip.style.cssText = 'position:absolute;top:0;right:-4px;width:8px;height:100%;cursor:col-resize;z-index:2;user-select:none';
      th.style.position = 'relative';
      th.appendChild(grip);
      var startX = 0, startW = 0, resizing = false;
      grip.addEventListener('mousedown', function(ev){
        ev.preventDefault(); ev.stopPropagation();
        resizing = true; startX = ev.clientX; startW = th.getBoundingClientRect().width;
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
      });
      document.addEventListener('mousemove', function(ev){
        if(!resizing) return;
        var w = Math.max(40, startW + (ev.clientX - startX));
        th.style.width = w + 'px'; th.style.minWidth = w + 'px'; th.style.maxWidth = w + 'px';
        var tbl = th.closest('table');
        if(tbl){
          var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
          tbl.querySelectorAll('tbody tr').forEach(function(tr){
            var td = tr.children[idx]; if(td){ td.style.width = w + 'px'; td.style.minWidth = w + 'px'; }
          });
        }
      });
      document.addEventListener('mouseup', function(){
        if(!resizing) return;
        resizing = false;
        document.body.style.cursor = '';
        document.body.style.userSelect = '';
        var w = Math.round(th.getBoundingClientRect().width);
        saveW(sk, col, w);
      });
    }
    function bindSub(sub){
      if(sub.getAttribute('data-col-bound')) return;
      sub.setAttribute('data-col-bound', '1');
      var sk = sub.getAttribute('data-sub') || '';
      sub.querySelectorAll('thead th').forEach(function(th, i){
        if(i === 0 || th.classList.contains('st-op')) return;
        if(!th.getAttribute('data-col')){ th.setAttribute('data-col', String(i)); }
        bindDrag(th, sk, th.getAttribute('data-col'));
      });
      applyAll();
    }
    document.querySelectorAll('.subcard').forEach(bindSub);
    loadFromServer();
    /* 动态子表（master 页签切换后出现）→ MutationObserver 兜底 */
    if(window.MutationObserver){
      var obs = new MutationObserver(function(muts){
        muts.forEach(function(m){
          m.addedNodes.forEach(function(n){
            if(n.nodeType === 1){
              if(n.classList && n.classList.contains('subcard')){ bindSub(n); }
              n.querySelectorAll && n.querySelectorAll('.subcard').forEach(bindSub);
            }
          });
        });
      });
      obs.observe(document.body, { childList: true, subtree: true });
    }
  }
  if(document.readyState==='loading'){ document.addEventListener('DOMContentLoaded', initSubColResize); }
  else { initSubColResize(); }
})();
JS;
    }
}
}
