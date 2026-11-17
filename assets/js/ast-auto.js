/* ═══ 智味 · 四件套自动增强（数据驱动 · 老路 2026-08-26 原则）
   单行/多行/枚举全配置：弹层打开后按字段类型自动加按钮，无需逐字段硬编码
   单行文本(input type=text)/多行文本(textarea) → 🎤语音转写 + 📌助录词条
   枚举(select 有 name) → ➕申请枚举项 + 🔖我的选项（个人私有）
   枚举 select 带 data-dict="字典键" → 自动合并 dict_meta 已审批项（自成长闭环：申请→审批→选项自动出现）
   字段只需有 name 属性即可获得四件套；新增字段/弹层零代码
   用法：openDlg 末尾调 AstAuto.upgrade(dlgEl)；豁免字段加 data-noai="1"；数据选择器(可检索下拉)自动跳过
   依赖：enum-assist.js（astOpen/enumAsk/enumMyOpen）+ SE（voiceDraft） + /api/dicts */
var AstAuto = (function(){
  var dictCache = null;
  function escS(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
  /* 枚举：从 dict_meta 拉已审批项合并进 select（去重，不覆盖硬编码默认项） */
  function mergeDict(sel, dk){
    var fill=function(groups){
      var g=null;
      for(var i=0;i<groups.length;i++){ if(groups[i].dict_key===dk){ g=groups[i]; break; } }
      if(!g||!g.items) return;
      var have={};
      for(var j=0;j<sel.options.length;j++){ have[sel.options[j].value]=1; }
      g.items.forEach(function(it){
        if(have[it.code]) return;
        var o=document.createElement('option');
        o.value=it.code; o.textContent=it.label||it.code;
        sel.appendChild(o); have[it.code]=1;
      });
    };
    if(dictCache){ fill(dictCache); return; }
    fetch('/api/dicts').then(function(r){return r.json();}).then(function(d){
      if(!d.ok) return;
      dictCache=d.groups||[];
      fill(dictCache);
    }).catch(function(){});
  }
  /* 文本字段：包 ast-wrap + 🎤📌（多行文本同样处理，SE.voiceDraft 按 name 回填 textarea） */
  function wrapText(el, name){
    var w=document.createElement('div'); w.className='ast-wrap';
    el.parentNode.insertBefore(w, el); w.appendChild(el);
    var b1=document.createElement('button'); b1.type='button'; b1.className='ast-btn'; b1.title='语音转写';
    b1.textContent='🎤'; b1.onclick=function(ev){ ev.preventDefault(); SE.voiceDraft(name); };
    w.appendChild(b1);
    var b2=document.createElement('button'); b2.type='button'; b2.className='ast-btn'; b2.title='助录词条（我的高频输入）';
    b2.textContent='📌'; b2.onclick=function(ev){ ev.preventDefault(); astOpen(b2); };
    w.appendChild(b2);
  }
  /* 🔤 字形修复（2026-09-13 颜如栅 · S1V-T1 · F1）：
     原用 ➕(U+2795) / 🔖(U+1F516) —— 二者在本机 emoji 字体中【无彩色字形】，恒渲染为单色线框，
     与横条 📷🎤📄 彩色 emoji 不同族。实测（72px 隔离渲染 + 画布像素采样）：
       · U+2795 bare / +FE0F 均 = 纯单色（补 FE0F 无效）
       · U+1F516 bare / +FE0F 均 = 单色线框（补 FE0F 无效）
       · 显式指定 "Segoe UI Emoji" 等彩色字体仍为单色 ⇒ 【字体无效，必须换字符】
     改为本机实测【彩色】的等价字符（语义不变，title 保留原义）：
       ➕ → 📌(U+1F4CC 图钉 = 申请/标记)   ｜  🔖 → ⭐(U+2B50 星 = 我的收藏)
     ⚠️ 纯字形替换，**不动任何功能逻辑**（onclick/title/class 原样）。 */
  /* 枚举字段：包 ast-wrap + 📌⭐ + dict 合并 */
  function wrapEnum(el, name){
    var dk=el.getAttribute('data-dict')||'';
    var w=document.createElement('div'); w.className='ast-wrap';
    el.parentNode.insertBefore(w, el); w.appendChild(el);
    var b1=document.createElement('button'); b1.type='button'; b1.className='ast-btn'; b1.title='申请添加枚举项';
    b1.textContent='📌'; b1.onclick=function(ev){ ev.preventDefault(); enumAsk(b1); };
    w.appendChild(b1);
    var b2=document.createElement('button'); b2.type='button'; b2.className='ast-btn'; b2.title='我的选项（个人私有立即生效）';
    b2.textContent='⭐'; b2.onclick=function(ev){ ev.preventDefault(); enumMyOpen(b2); };
    w.appendChild(b2);
    if(dk){ mergeDict(el, dk); }
  }
  function upgrade(root){
    if(!root) return;
    var els=root.querySelectorAll('input,textarea,select');
    for(var i=0;i<els.length;i++){
      var el=els[i];
      if(el.closest('.ast-wrap')) continue;      /* 已包裹（含硬编码）跳过 */
      if(el.readOnly||el.disabled) continue;
      if(el.getAttribute('data-noai')==='1') continue;  /* 显式豁免 */
      var name=el.getAttribute('name'); if(!name) continue;  /* 无 name 不增强（记频/回填依赖 name） */
      var tag=el.tagName;
      if(tag==='SELECT'){
        if(el.getAttribute('data-searchable')) continue;  /* 可检索下拉（数据选择器）跳过 */
        wrapEnum(el, name);
        continue;
      }
      if(tag==='INPUT'){
        var ty=(el.getAttribute('type')||'text').toLowerCase();
        if(ty!=='text'&&ty!=='') continue;       /* 仅单行文本（date/number/checkbox 等跳过） */
        wrapText(el, name);
        continue;
      }
      if(tag==='TEXTAREA'){ wrapText(el, name); continue; }
    }
  }
  return { upgrade: upgrade, mergeDict: mergeDict };
})();
/* AI 条点击高亮（点哪个哪个亮 · 全中心统一 · 老路 2026-08-28） */
document.addEventListener('click', function(e){
  var b = e.target && e.target.closest ? e.target.closest('.ff-ai-bar button') : null;
  if(!b) return;
  var bar = b.closest('.ff-ai-bar');
  if(!bar) return;
  var all = bar.querySelectorAll('button');
  for(var i=0;i<all.length;i++){ all[i].classList.remove('ff-ai-on'); }
  b.classList.add('ff-ai-on');
});
