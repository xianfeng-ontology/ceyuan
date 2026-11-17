<?php
/* 🗣️ VoiceAssistant · 鲜锋语音助手（对话模式 · 老路 2026-08-14 调整）
   ─────────────────────────────────────────────────────────────
   ① 常驻监听：页面开着即监听麦克风，本地匹配唤醒词「鲜锋鲜锋/先锋先锋」（不费 AI）
   ② 唤醒后：提示音 + **弹出对话窗** → 持续聆听 → **语音转文字逐条显示为对话气泡**（先不做指令解析）
   ③ 多轮对话：每句话一个气泡，实时转写预览（虚线）→ 说完整固化为气泡
   ④ 手动输入兜底（听不清时打字发送，同样显示为气泡）
   ⑤ 指令解析（open/fill/click/exec/parseCmd）保留函数但**不自动触发**——待老路确认转写稳定后恢复
   ─────────────────────────────────────────────────────────────
   边界（如实）：浏览器安全限制——需常开鲜锋页面才能监听；ASR 识别效果取决于浏览器（Edge/Chrome 中文最佳）
   与当前网络/环境；焦点在其他应用/网站时无法控制。
   renderFloater($ctx)：悬浮球 + 对话窗（右下角）；js() 纯 JS 由宿主包裹。
*/
if (!class_exists('VoiceAssistant', false)) {

class VoiceAssistant
{
    /** 悬浮球 + 对话窗 CSS
        🔴 2026-09-13 颜如栅（S1V-T1）：版本号由写死 `?v=20260818` 改 `filemtime`（同族缓存陷阱根治）。 */
    public static function css(): string
    {
        $f = __DIR__ . '/../assets/voice-assistant.css';
        $ver = @filemtime($f) ?: '20260818';
        return '<link rel="stylesheet" href="/assets/voice-assistant.css?v=' . $ver . '">';
    }

    /** 悬浮球 + 对话窗（挂到任意鲜锋页面；常驻监听需要页面保持打开） */
    public static function renderFloater(array $ctx = []): string
    {
        $hint = (string) ($ctx['hint'] ?? '鲜锋语音助手 · 说「鲜锋鲜锋」唤醒');
        return '<div class="va-ball idle" id="va-ball" title="鲜锋语音助手">🎙️<button type="button" class="va-power" id="va-power" onclick="event.stopPropagation();VA.setEnabled(!VA.enabled)" title="停用/启用语音监听">🔔</button></div>'
            . '<div class="va-tag" id="va-tag">' . htmlspecialchars($hint, ENT_QUOTES, 'UTF-8') . '</div>'
            . '<div class="va-panel" id="va-panel">'
            . '<div class="v-h">🗣️ 鲜锋语音助手 <span class="v-st" id="va-st">监听中…</span>'
            . '<button type="button" onclick="VA.toggle()" style="border:none;background:none;cursor:pointer;color:var(--p-sub,var(--gray-3));font-size:14px">✕</button></div>'
            . '<div class="v-body" id="va-body">'
            . '<div id="va-msgs"><div class="va-msg sys"><div class="avatar">🗣️</div><div class="bwrap"><div class="bubble">说「鲜锋鲜锋」唤醒我。唤醒后我会把你说的话转成文字，逐条显示在这里。</div><div class="t">鲜锋 · 提示</div></div></div></div>'
            . '<div class="va-listen" id="va-listen" style="display:none"><span class="dot"></span>正在聆听，请说话…</div>'
            . '</div>'
            . '<div style="padding:0 14px 12px">'
            . '<div class="v-in"><button type="button" id="va-mic" onclick="VA.toggleMic()">🎤 开始说话</button>'
            . '<input id="va-manual" placeholder="听不清？打字发送…" onkeydown="if(event.key===\'Enter\')VA.manual()">'
            . '<button type="button" onclick="VA.manual()">发送</button></div>'
            . '<div class="va-cmds"><button type="button" onclick="VA.demo(1)">说：今天采购了牛肉</button><button type="button" onclick="VA.demo(2)">说：500公斤</button><button type="button" onclick="VA.demo(3)">说：冷藏保存</button></div>'
            . '</div></div>';
    }

    /** 助手 JS（纯脚本内容，宿主包裹 <script>） */
    public static function js(): string
    {
        return <<<'JS'
/* ═══ 🗣️ 鲜锋语音助手（对话模式：唤醒 → 语音转文字气泡 · 老路 2026-08-14）═══ */
window.VA = window.VA || {};
(function(){
  /* iframe 内嵌（工作台页签打开的表单/页面）不渲染语音助手——归父页面统一管理，防双监听双回声（老路 2026-08-14） */
  if(window.self!==window.top){
    var _vb=document.getElementById('va-ball'),_vp=document.getElementById('va-panel'),_vt=document.getElementById('va-tag');
    if(_vb){ _vb.remove(); } if(_vp){ _vp.remove(); } if(_vt){ _vt.remove(); }
    return;
  }
  VA.state='idle'; VA.rec=null; VA.micOn=false; VA.interimRow=null; VA.wakeText='';
  /* 停用/启用开关（老路 2026-08-14：不要一直监听——停用后连唤醒词都不听；localStorage 记住状态，刷新后保持） */
  VA.enabled=(function(){ try{ return localStorage.getItem('xf-va-enabled')!=='0'; }catch(e){ return true; } })();
  VA.setEnabled=function(on){
    VA.enabled=!!on;
    try{ localStorage.setItem('xf-va-enabled', VA.enabled?'1':'0'); }catch(e){}
    var pw=document.getElementById('va-power');
    if(!VA.enabled){
      var p=VA.panel();
      VA.state='off';
      if(p&&p.classList.contains('on')){ VA.toggle(false); } /* 先关对话窗（off 保护：不恢复监听） */
      VA.micOn=false; VA.speakPause=false; VA.speakLock=false; VA.interimRow=null;
      if(VA.rec){ try{ VA.rec.stop(); }catch(e){} }
      VA.setListen(false);
      VA.setBall('off','已停用语音助手：点 ⏻ 恢复');
      if(pw){ pw.className='off'; pw.textContent='🔕'; }
    } else {
      VA.state='idle';
      if(!VA.rec){ VA.start(); } else { try{ VA.rec.start(); }catch(e){} }
      VA.setBall('idle','监听中：说「鲜锋鲜锋」唤醒');
      if(pw){ pw.className=''; pw.textContent='🔔'; }
    }
  };
  VA.history=[]; /* 对话上下文（请求内传递，不持久化） */
  try{ VA.bc=new BroadcastChannel('xf-voice'); }catch(e){}
  /* 跨页面消息接收：①其他页面 TTS 播报广播 → 本地锁识别器（跨页防回声）②fill/click 指令 → 本页执行（老路 2026-08-14 补接收端） */
  if(VA.bc){
    VA.bc.onmessage=function(ev){
      var m=ev.data||{};
      if(m.act==='va-speak'){
        VA.speakLock=!!m.on;
        if(m.on){ if(VA.rec){ try{ VA.rec.stop(); }catch(e){} } }
        else { if(VA.state!=='off'){ try{ VA.rec.start(); }catch(e){} } }
        return;
      }
      /* ③-A1 按使用让位（2026-09-01：中心页真正开语音时才让位，不按窗口一刀切）
         中心页（iframe 表单填值/问数语音）start → va-busy 暂停监听；结束 → va-idle 恢复唤醒 */
      if(m.act==='va-busy'){ VA.suspend(); return; }
      if(m.act==='va-idle'){ VA.resume(); return; }
      /* ③-A2 窗口上下文（中心页上报：当前看哪个页面/表单 → 对话结合上下文回答） */
      if(m.act==='va-ctx'){ VA.ctx = m.ctx || null; return; }
      if(m.action==='fill'||m.action==='click'||m.action==='create'){ VA.exec(m, true); }
    };
  }
  VA.ball=function(){ return document.getElementById('va-ball'); };
  VA.tag=function(){ return document.getElementById('va-tag'); };
  VA.panel=function(){ return document.getElementById('va-panel'); };
  VA.msgs=function(){ return document.getElementById('va-msgs'); };
  VA.st=function(){ return document.getElementById('va-st'); };
  VA.setBall=function(cls,txt){
    var b=VA.ball(); if(b){ b.className='va-ball '+cls; }
    var t=VA.tag(); if(t&&txt){ t.textContent=txt; t.classList.add('on'); clearTimeout(VA._tt); VA._tt=setTimeout(function(){ t.classList.remove('on'); },3200); }
    var s=VA.st(); if(s) s.textContent=txt;
  };
  VA.beep=function(){
    try{
      var ac=new (window.AudioContext||window.webkitAudioContext)();
      var o=ac.createOscillator(),g=ac.createGain();
      o.type='sine'; o.frequency.value=880; g.gain.value=.12;
      o.connect(g); g.connect(ac.destination); o.start();
      setTimeout(function(){ o.stop(); ac.close(); }, 260);
    }catch(e){}
  };
  /* 对话窗开关（关窗 → 回监听唤醒词） */
  VA.toggle=function(force){
    var p=VA.panel();
    if(!p) return;
    var show=typeof force==='boolean'?force:!p.classList.contains('on');
    p.classList.toggle('on',show);
    if(show){ VA.setBall('wake','对话中'); var i=document.getElementById('va-manual'); if(i) i.focus(); VA.scrollDown(true); VA.checkAI(); }
    else {
      VA.micOn=false; VA.setListen(false);
      if(VA.state!=='off'){
        VA.state='idle';
        VA.setBall('idle','监听中：说「鲜锋鲜锋」唤醒');
      } else {
        VA.setBall('off','已停用语音助手：点 ⏻ 恢复');
      }
    }
  };
  /* 消息气泡（自动滚动到底：最后的对话一定要能看到） */
  VA.addMsg=function(role, text, opts){
    var m=VA.msgs(); if(!m) return null;
    var row=document.createElement('div');
    row.className='va-msg '+role+(opts&&opts.interim?' interim':'');
    row.innerHTML='<div class="avatar">'+(role==='user'?'🧑':'🗣️')+'</div><div class="bwrap"><div class="bubble"></div><div class="t">'+(opts&&opts.tag?opts.tag:(role==='user'?'我 · 语音':'鲜锋'))+'</div></div>';
    row.querySelector('.bubble').textContent=text;
    m.appendChild(row);
    VA.scrollDown();
    return row;
  };
  /* 滚动到底：真正的滚动容器是 .v-body（va-msgs 不滚动，max-height+overflow 在 v-body 上）——修复老路 2026-08-14 实测：最新消息看不到 */
  VA.scrollDown=function(force){
    var b=document.querySelector('.v-body');
    if(!b) return;
    if(!force){
      var d=b.scrollHeight-b.scrollTop-b.clientHeight;
      if(d>90) return; /* 用户正在上翻看历史时不打扰，等回到底部附近再自动滚 */
    }
    b.scrollTop=b.scrollHeight;
  };
  /* 语音播报（TTS：播报期间暂停聆听 + 忽略识别——防回声死循环，老路 2026-08-14 实测修复） */
  VA.speakLock=false; VA.speakPause=false; VA._speakGen=0;
  VA.speak=function(txt){
    try{
      if(!('speechSynthesis' in window)) return;
      var gen=++VA._speakGen; /* 代际标记：cancel 旧播报会异步触发旧 onend——只有最新代际才允许解锁（修复 2026-08-14：连续播报时旧回调把锁冲掉致回声） */
      window.speechSynthesis.cancel();
      var wasMic=VA.micOn&&VA.state==='chat';
      VA.speakLock=true;
      if(wasMic&&VA.rec){ VA.speakPause=true; try{ VA.rec.stop(); }catch(e){} VA.micOn=false; VA.setListen(false); }
      /* 跨页面防回声：广播播报开始，其他鲜锋页面的识别器临时锁住 */
      if(VA.bc){ try{ VA.bc.postMessage({act:'va-speak', on:true}); }catch(e){} }
      var u=new SpeechSynthesisUtterance(txt);
      u.lang='zh-CN'; u.rate=1.05; u.pitch=1;
      var vs=window.speechSynthesis.getVoices();
      for(var i=0;i<vs.length;i++){ if(vs[i].lang&&vs[i].lang.indexOf('zh')===0){ u.voice=vs[i]; break; } }
      var done=function(){
        if(gen!==VA._speakGen) return; /* 旧播报被取消——代际不匹配，锁由最新播报管理 */
        VA.speakLock=false; VA.speakPause=false;
        if(VA.bc){ try{ VA.bc.postMessage({act:'va-speak', on:false}); }catch(e){} }
        if(wasMic&&VA.state==='chat'){ try{ VA.rec.start(); }catch(e){} VA.micOn=true; VA.setListen(true); }
      };
      u.onend=done; u.onerror=done;
      window.speechSynthesis.speak(u);
    }catch(e){ VA.speakLock=false; VA.speakPause=false; }
  };
  /* 发送用户消息 → AI 对话（上下文 + 指令判断 + 知识库/本体检索；先 TTS"请稍后"） */
  VA.send=function(text, tag){
    text=(text||'').trim();
    if(!text) return;
    VA.addMsg('user', text, {tag:tag||'我 · 语音'});
    VA.history.push({role:'user', content:text});
    /* 纠错学习：刚打开过功能，用户说"不对/不是这个/错了" → 停用刚学的记忆（v1.1 · 老路 2026-08-14） */
    if(VA.lastOpen&&Date.now()-VA.lastOpen.ts<60000&&/不对|不是|错了|搞错|换个|错了错了|不是这个|不是那个|记错了/.test(text)){
      var ph=VA.lastOpen.phrase;
      if(ph){
        VA.addMsg('sys','🔄 收到——正在纠正对「'+ph+'」的记忆，下次不再这样打开了。',{tag:'鲜锋'});
        fetch('/api/voice/forget',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({phrase:ph})})
          .then(function(r){return r.json();}).then(function(j){
            if(!j||!j.ok){ VA.addMsg('sys','❌ 纠正失败：'+(j&&j.error||'未知'),{tag:'鲜锋'}); return; }
            VA.addMsg('sys','✅ 已纠正！下次说「'+ph+'」会重新学习。',{tag:'鲜锋'});
          }).catch(function(){ VA.addMsg('sys','❌ 网络错误，纠正未生效',{tag:'鲜锋'}); });
        VA.lastOpen=null;
        return;
      }
    }
    /* AI 未就绪快速拦截（检测过且 30 秒内未恢复 → 不空等 120 秒，老路 2026-08-14） */
    if(VA.aiOk===false&&VA._aiT&&Date.now()-VA._aiT<30000){
      VA.addMsg('sys','⚠️ AI 服务未就绪，暂时无法解答——可稍后重试（语音转写不受影响）。',{tag:'鲜锋'});
      return;
    }
    VA.speak('请稍后');
    VA.addMsg('sys','🤔 思考中…',{tag:'鲜锋 · 请稍后'});
    /* ③-A2 窗口上下文注入：当前用户正在看的中心页/表单拼进提示词（状态注入范式——无时无刻不智能） */
    var _msgs = VA.history.slice(-10);
    if(VA.ctx && Object.keys(VA.ctx).length){
      _msgs = [{role:'system',content:'用户当前正在查看的窗口上下文：' + JSON.stringify(VA.ctx) + '。回答时优先结合此上下文（页面/表单/选中实体）。'}].concat(_msgs);
    }
    fetch('/api/chat/ask',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({messages:_msgs,voice:true})})
      .then(function(r){return r.json();}).then(function(j){
        if(!j.ok){
          var em=(j.error||'');
          if(typeof em==='object'&&em.code){ em=''; }
          em=String(em);
          /* AI 服务繁忙（模型池无响应/网关超时）→ 友好提示 */
          if(em==='模型无输出'||em==='网关无响应'||em.indexOf('模型池')>=0||em===''){ em='AI 服务暂时繁忙，请稍后再试'; }
          VA.addMsg('sys','❌ '+em,{tag:'鲜锋'});
          return;
        }
        if(j.type==='command'){
          if(j.action==='open'&&j.url){
            VA.lastOpen={phrase:j.target||j.found||'', url:j.url, ts:Date.now()}; /* 纠错用：记住最近打开的口语词 */
            VA.addMsg('sys','已打开「'+(j.found||'功能')+'」'+(j.intro?'——'+j.intro:''),{tag:'鲜锋'});
            VA.speak('已经打开'+(j.found||'该功能')+'。'+j.intro);
            setTimeout(function(){
              /* 工作台模式（portal 桌面页签）：iframe 内嵌打开，不跳转、语音助手保留（老路 2026-08-14） */
              if(window.openTab&&typeof openTab==='function'&&document.getElementById('desktop-view')){
                try{ window.openTab({code:'va-'+Date.now(), name:j.found||'功能', icon:'🗣️', url:j.url}); return; }catch(e){}
              }
              location.href=j.url;
            }, 1800);
          } else if(j.action==='fill'||j.action==='click'){
            VA.addMsg('sys','指令「'+(j.target||j.action)+'」已识别——请打开对应表单页后说内容',{tag:'鲜锋'});
            VA.speak('已识别'+(j.action==='fill'?'填写':'点击')+'指令，请打开对应表单后继续');
          } else {
            VA.addMsg('sys',j.intro||'未找到该功能',{tag:'鲜锋'});
          }
          return;
        }
        if(j.type==='answer'){
          VA.addMsg('sys',j.text,{tag:'鲜锋'});
          VA.speak(String(j.text||'').slice(0,90));
          return;
        }
        VA.addMsg('sys',j.text||'已收到',{tag:'鲜锋'});
      }).catch(function(){ VA.addMsg('sys','❌ 网络错误',{tag:'鲜锋'}); });
  };
  VA.showInterim=function(t){
    var m=VA.msgs(); if(!m) return;
    if(!VA.interimRow){ VA.interimRow=VA.addMsg('user','',{interim:true,tag:'我 · 聆听中…'}); }
    VA.interimRow.querySelector('.bubble').textContent=(t||'')+'…';
    VA.scrollDown();
  };
  VA.clearInterim=function(){ if(VA.interimRow){ VA.interimRow.remove(); VA.interimRow=null; } };
  VA.setListen=function(on){
    var l=document.getElementById('va-listen'); if(l) l.style.display=on?'flex':'none';
    var b=document.getElementById('va-mic'); if(b){ b.textContent=on?'⏹ 停止聆听':'🎤 继续聆听'; b.classList.toggle('on',on); }
  };
  /* 常驻监听：唤醒词本地匹配；对话模式转文字气泡 */
  VA.start=function(){
    var SR=window.SpeechRecognition||window.webkitSpeechRecognition;
    if(!SR){ VA.setBall('bad','浏览器不支持语音识别（用 Edge/Chrome）'); return; }
    VA.rec=new SR();
    VA.rec.lang='zh-CN'; VA.rec.continuous=true; VA.rec.interimResults=true; VA.rec.maxAlternatives=1;
    VA.rec.onresult=function(e){
      for(var i=e.resultIndex;i<e.results.length;i++){
        var t=(e.results[i][0].transcript||'').trim();
        if(!t) continue;
        if(e.results[i].isFinal){ VA.onSpeech(t,true,''); }
        else { VA.onSpeech('',false,t); }
      }
    };
    VA.rec.onerror=function(e){
      if(e.error==='not-allowed'){ VA.setBall('bad','麦克风权限被拒绝——点浏览器地址栏解锁'); }
      else if(e.error==='no-speech'){ /* 静音，忽略 */ }
    };
    VA.rec.onend=function(){ if(VA.state!=='off'&&!VA.speakPause&&!VA.suspended){ try{ VA.rec.start(); }catch(e){} } };
    try{ VA.rec.start(); VA.setBall('idle','监听中：说「鲜锋鲜锋」唤醒'); }catch(e){}
  };
  /* ⏸ 暂停常驻监听（2026-09-01 老路：桌面浮球占用识别器 → 中心页说话填值打不开。
     打开 iframe 工作台标签时调用——Web Speech 同标签页单会话，父页不暂停则子页 start 冲突。
     暂停后 onend 不再自动重启（suspended 标志），恢复需 resume()） */
  VA.suspend=function(){
    VA.suspended=true;
    if(VA.state==='chat'){ var p=VA.panel(); if(p&&p.classList.contains('on')){ VA.toggle(false); } }
    VA.micOn=false;
    if(VA.rec){ try{ VA.rec.stop(); }catch(e){} }
    VA.setListen(false);
    VA.setBall('off','语音助手已暂停（工作台页面使用中）——回到桌面恢复');
  };
  VA.resume=function(){
    VA.suspended=false;
    if(!VA.enabled){ return; } /* 用户手动停用过：保持停用，不擅自恢复 */
    if(VA.state==='off'){ VA.state='idle'; }
    if(!VA.rec){ VA.start(); } else { try{ VA.rec.start(); }catch(e){} }
    VA.setBall('idle','监听中：说「鲜锋鲜锋」唤醒');
  };
  VA.onSpeech=function(t, isFinal, interim){
    if(VA.speakLock){ return; } /* TTS 播报期间忽略识别结果——防回声（"请稍后"被自己听到） */
    if(VA.state==='chat'){
      if(isFinal){ VA.clearInterim(); VA.send(t); }
      else { VA.showInterim(interim); }
    } else if(VA.state==='idle'){
      if(/鲜[锋峰]鲜[锋峰]|先锋先锋/.test(t)){ VA.wake(); }
    }
  };
  /* 唤醒 → 对话模式（先纯转文字，不做指令解析） */
  /* AI 就绪检测（老路 2026-08-14：对话前先检测 AI 是否到位，避免白说——转写是浏览器本地能力不依赖 AI，解答依赖） */
  VA.aiOk=null;
  VA.checkAI=function(){
    var now=Date.now();
    if(VA._aiT&&now-VA._aiT<5000) return; /* 5 秒节流：唤醒+开面板不重复检测 */
    VA._aiT=now;
    fetch('/api/chat/status',{method:'GET'}).then(function(r){return r.json();}).then(function(j){
      VA.aiOk=!!(j&&j.ok);
      var s=VA.st(); if(s) s.textContent=VA.aiOk?('AI 就绪 · '+(j.models||0)+' 模型'):'AI 未就绪';
      if(VA.aiOk){ VA.addMsg('sys','✅ AI 服务已就位，请说话。',{tag:'鲜锋'}); }
      else { VA.addMsg('sys','⚠️ AI 服务暂时未就绪'+(j&&j.error?('（'+j.error+'）'):'')+'——语音转写仍可用，但 AI 解答可能失败，可稍后重试或先打字。',{tag:'鲜锋'}); }
    }).catch(function(){
      VA.aiOk=false;
      var s=VA.st(); if(s) s.textContent='AI 未就绪';
      VA.addMsg('sys','⚠️ AI 服务不可达——语音转写仍可用，AI 解答暂时不可用。',{tag:'鲜锋'});
    });
  };
  VA.wake=function(){
    VA.state='chat'; VA.micOn=true;
    VA.setBall('wake','已唤醒：检测 AI 服务…');
    VA.beep(); VA.toggle(true);
    VA.addMsg('sys','🔔 已唤醒！正在检测 AI 服务…');
    VA.checkAI();
    VA.setListen(true);
    if(!VA.rec){ VA.start(); } else { try{ VA.rec.start(); }catch(e){} }
  };
  /* 麦克风开关（暂停/恢复聆听） */
  VA.toggleMic=function(){
    if(VA.state!=='chat'){ VA.wake(); return; }
    if(VA.micOn){ try{ VA.rec.stop(); }catch(e){} VA.micOn=false; VA.setListen(false); VA.addMsg('sys','⏸ 已暂停聆听——点「继续聆听」或直接打字。'); }
    else { try{ VA.rec.start(); }catch(e){} VA.micOn=true; VA.setListen(true); }
  };
  /* 手动输入（听不清时打字，同样走 AI 对话） */
  VA.manual=function(){
    var i=document.getElementById('va-manual'); if(!i) return;
    var t=i.value.trim(); if(!t) return;
    i.value='';
    VA.send(t,'我 · 打字');
    VA.setBall('chat','已收到');
  };
  VA.demo=function(k){
    var txt=k===1?'今天采购了牛肉':(k===2?'500公斤':'冷藏保存');
    VA.send(txt,'我 · 演示');
  };
  function esc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
  /* ─── 指令解析能力（保留待用：确认转写稳定后恢复自动触发）─── */
  VA.exec=function(cmd, fromBc){
    if(!cmd||!cmd.action) return;
    if(cmd.action==='open'){
      var u=cmd.url||(cmd.code?'/form.php?f='+cmd.code:'');
      if(!u){ VA.addMsg('sys','⚠ 未找到目标功能：'+(cmd.target||'')); return; }
      /* 工作台模式（portal 桌面页签）：iframe 内嵌打开，不跳转、语音助手保留（老路 2026-08-14） */
      if(window.openTab&&typeof openTab==='function'&&document.getElementById('desktop-view')){
        try{ window.openTab({code:'va-'+Date.now(), name:cmd.found||cmd.target||'功能', icon:'🗣️', url:u}); return; }catch(e){}
      }
      location.href=u;
      return;
    }
    if(cmd.action==='fill'){
      var nm=cmd.target||'';
      var el=document.querySelector('[name="'+nm+'"]');
      if(!el&&window.SE&&SE.fields){ var mf=VA.matchField(SE.fields(),nm); if(mf) el=document.querySelector('[name="'+mf.name+'"]'); }
      if(!el){ if(!fromBc) VA.addMsg('sys','未找到控件「'+nm+'」'); return; }
      el.scrollIntoView({block:'center',behavior:'smooth'});
      el.focus({preventScroll:true});
      var old=el.style.cssText;
      el.style.cssText='box-shadow:0 0 0 3px rgba(239,159,39,.6);border-color:#EF9F27;background:#FFF9EC';
      setTimeout(function(){ el.style.cssText=old; },1600);
      if(window.SE&&SE.voiceDraft){ setTimeout(function(){ SE.voiceDraft(nm); }, 350); }
      return;
    }
    if(cmd.action==='click'){
      var b=document.querySelector('.mb-bar button[type="submit"], form#form button[type="submit"], form button[type="submit"].btn-p');
      if(!b){ b=document.querySelector('button[type="submit"]'); }
      if(b){ b.click(); if(!fromBc) VA.addMsg('sys','已点击提交'); return; }
      if(!fromBc) VA.addMsg('sys','本页无提交按钮');
    }
    /* ⭐ 语音→智能填报（create · 2026-08-18 老路拍板）：打开表单 + ?prefill 预填，人确认保存 */
    if(cmd.action==='create'){
      var u=cmd.url||'';
      if(!u){ VA.addMsg('sys','⚠ '+(cmd.found?('未找到单据类型「'+cmd.found+'」'):'未识别出单据类型')); return; }
      var pf=cmd.prefill||{};
      var qs=Object.keys(pf).length?('?prefill='+encodeURIComponent(JSON.stringify(pf))):'';
      if(window.openTab&&typeof openTab==='function'&&document.getElementById('desktop-view')){
        try{ window.openTab({code:'va-'+Date.now(), name:cmd.found||'新建单据', icon:'🗣️', url:u+qs}); return; }catch(e){}
      }
      location.href=u+qs;
      return;
    }
  };
  VA.matchField=function(fs, nm){
    if(!fs||!nm) return null;
    for(var i=0;i<fs.length;i++){ if(fs[i].label===nm) return fs[i]; }
    for(var i=0;i<fs.length;i++){ var lb=fs[i].label||''; if(lb&&(lb.indexOf(nm)>=0||nm.indexOf(lb)>=0)) return fs[i]; }
    var words=[];
    for(var i=0;i<nm.length-1;i++){ var w=nm.slice(i,i+2); if(words.indexOf(w)<0) words.push(w); }
    var best=null,bestLen=0;
    for(var i=0;i<fs.length;i++){
      var lb=fs[i].label||'';
      for(var j=0;j<words.length;j++){ if(lb.indexOf(words[j])>=0&&words[j].length>bestLen){ best=fs[i]; bestLen=words[j].length; } }
    }
    return best;
  };
  VA.parseCmd=function(txt){
    if(!txt){ return; }
    VA.addMsg('sys','🤖 解析指令中…');
    fetch('/api/voice/command',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({text:txt})})
      .then(function(r){return r.json();}).then(function(j){
        if(!j.ok){ VA.addMsg('sys','❌ '+(j.error||'解析失败')); return; }
        VA.addMsg('sys', j.plain||'已执行');
        VA.exec(j.cmd||{}, false);
        if(VA.bc&&j.cmd&&(j.cmd.action==='fill'||j.cmd.action==='click'||j.cmd.action==='create')){ VA.bc.postMessage(j.cmd); }
      }).catch(function(){ VA.addMsg('sys','❌ 网络错误'); });
  };
  /* 悬浮球交互 + 启动（DOM ready 保护） */
  function vaInit(){
    var ball=document.getElementById('va-ball');
    if(ball){ ball.addEventListener('click',function(){ if(!VA.enabled){ VA.setEnabled(true); } else { VA.toggle(); } }); }
    document.addEventListener('keydown',function(e){
      if(e.altKey&&e.key.toLowerCase()==='v'){ e.preventDefault(); if(!VA.enabled){ VA.setEnabled(true); } else { VA.toggle(); } }
    });
    if(!VA.enabled){
      /* 上次停用过：保持停用，不启动识别器 */
      VA.state='off';
      var pw0=document.getElementById('va-power'); if(pw0){ pw0.className='off'; pw0.textContent='🔕'; }
      VA.setBall('off','已停用语音助手：点 ⏻ 恢复');
    } else {
      VA.start();
    }
  }
  if(document.readyState==='loading'){ document.addEventListener('DOMContentLoaded', vaInit); } else { vaInit(); }
})();
JS;
    }
}
}
