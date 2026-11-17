<?php
/* ============================================================
 * 表单设计器 v2（F2 三段式：组件库 / 画布所见即所得 / 属性面板）
 * 用法: /form-designer.php?code=rn-form  编辑现有
 *       /form-designer.php?new=1         新建
 * 核心理念：表单 = HTML 结构 + 控件注入（layout v2）
 * ============================================================ */
session_start();
require __DIR__ . '/core/Database.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
/* 🔒 设计态准入闸（B-1 第2层页面准入 · 填无漏 2026-09-16 · 平台底座能力 B.10.8） */
require_once __DIR__ . '/core/DesignAccess.php';
DesignAccess::requirePage('表单设计器');
$editCode = trim((string) ($_GET['code'] ?? ''));
$isNew = (int) ($_GET['new'] ?? 0) === 1;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🛠 表单设计器 v2 · 策元</title>
<?php /* 🔴 缓存令牌修复（触感通 2026-09-13 · 承 captain 立单 DM-FIXED-TOKEN）
   由来（本席实测证据链 · 已核）：
     · 改前 L23 用【固定令牌】`?v=20260913` ⇒ **改了 CSS 但令牌没变**
     · ⇒ 浏览器**继续用旧缓存**：实测 CSSOM **查不到新增的 `.fd-land` 规则**（99 条无一条新增），
       而**服务端返回已含新规则**（HTTP 实测 `contains fd-land: True`）⇒ 换令牌后才正常
     · ⇒ ★ 后果：**"我改了" 与 "用户看到旧的" 会被误判成 bug**（"交付 ≠ 生效"的隐藏变种）
   口径：**与项目既有先例同源**（`form.php:3519-3521` 的 md-editor.css / rt-enhance.js）：
     `?v=<?= is_file(...) ? filemtime(...) : '1' ?>`
   ⚠️ 本页三处原**令牌不一致**（L22 无令牌 ／ L23 固定令牌 ／ L24 无令牌）
     ⇒ ★ 本次**统一为 filemtime 变体**（三者一致，防"改了看不见"）
   ⚠️ **零行为改动**：仅改 URL 查询串，**资源内容与加载顺序完全不变** */ ?>
<link rel="stylesheet" href="/assets/css/controls.css?v=<?= is_file(__DIR__.'/assets/css/controls.css') ? filemtime(__DIR__.'/assets/css/controls.css') : '1' ?>">
<link rel="stylesheet" href="/assets/form-designer.css?v=<?= is_file(__DIR__.'/assets/form-designer.css') ? filemtime(__DIR__.'/assets/form-designer.css') : '1' ?>">
<script src="/assets/toast.js?v=<?= is_file(__DIR__.'/assets/toast.js') ? filemtime(__DIR__.'/assets/toast.js') : '1' ?>"></script>
<!-- 🪟 DM-S6 · 共享弹窗打开器（颜如栅 2026-09-14 · 承老路「新增表单都要求弹窗窗口来录入和修改新数据」）
     复用既有 `AppModal`（五档 d1280/d800/d600/d400/d300）⇒ 预览按设计器档位开窗（真实体验）
     ⚠️ 首次加载自建（幂等：`if(window.AppModal) return`）⇒ 页面已引则不重复。 -->
<script src="/assets/js/app-modal.js?v=<?= is_file(__DIR__.'/assets/js/app-modal.js') ? filemtime(__DIR__.'/assets/js/app-modal.js') : '1' ?>"></script></head>
<body>
<div class="fd-toolbar">
  <a class="back" href="/sysconfig?app=form">‹ 表单建模</a>
  <span class="name">🛠 表单设计器 v2</span>
  <input id="t-code" placeholder="代号（如 po-form）" style="width:120px" value="<?= htmlspecialchars($editCode) ?>" oninput="state.form.code=this.value.trim()" <?= $isNew ? '' : 'readonly style="width:120px;background:#F5F3EE"' ?>>
  <input id="t-name" placeholder="表单名称" style="width:160px" oninput="state.form.name=this.value.trim()">
  <input id="t-entity" placeholder="实体（数据表名）" style="width:140px" oninput="state.form.entity=this.value.trim()">
  <span class="spacer"></span>
  <span style="display:flex;align-items:center;gap:5px">
    <span style="font-size:11px;color:var(--sub)">🎨 模式</span>
    <select id="t-dm" onchange="switchDm(this.value)" style="padding:6px 8px;border:1px solid var(--line);border-radius:7px;font-size:12px" title="切换预览模式（不转换已有结构）">
      <option value="entry">📝 录入</option>
      <option value="overlay">🖨 单据套打</option>
      <option value="doc">📄 文档合同</option>
    </select>
  </span>
  <span class="fd-mode">
    <button class="fd-btn fd-m-btn on" data-m="design" onclick="switchMode('design')">🖱 拖拽</button>
    <button class="fd-btn fd-m-btn" data-m="template" onclick="switchMode('template')">📋 模板</button>
    <button class="fd-btn fd-m-btn" data-m="source" onclick="switchMode('source')">💻 源码</button>
  </span>
  <span class="fd-tip" id="t-stat"></span>
  <button class="fd-btn fd-btn-g" onclick="previewForm()">预览</button>
  <button class="fd-btn fd-btn-g" onclick="selPage()" title="选中页面（最外层容器）→ 定义 页面ID / 宽度 / 高度">🖿 页面</button>
  <button class="fd-btn fd-btn-p" onclick="saveForm()">💾 保存</button>
  <button class="fd-btn" id="btn-pub" onclick="publishForm()" title="发布转正：固化为业务实体（实体+字段+字典+子表），字段描述/长度/唯一/编码生效" style="background:#7B4FA6;color:var(--white);border:none">🚀 发布</button>
</div>

<div class="fd-main">
  <!-- 左：结构树（A7 · 触感通）+ 组件库 -->
  <div class="fd-side-left">
    <div class="fd-tree" id="fd-tree"></div>
    <div class="fd-lib" id="lib"></div>
  </div>
  <!-- 中：画布 / 源码 / 模板 -->
  <div class="fd-canvas-wrap">
    <div class="fd-cw-bar">
      <span style="font-size:11px;color:var(--sub)">🖥 屏宽</span>
      <button class="fd-cw-btn on" data-w="860" onclick="canvasW(860)">💻 PC</button>
      <button class="fd-cw-btn" data-w="768" onclick="canvasW(768)">📱 平板</button>
      <button class="fd-cw-btn" data-w="375" onclick="canvasW(375)">📲 手机</button>
      <span style="width:14px"></span>
      <!-- ══════════════════════════════════════════════════════════════════════════════
           🧰 DM-S6 · 通用工具区（颜如栅 2026-09-14 · 承老路「屏宽后面还有很大的空间，
              包括 字体、撤销、对齐、布局 都可以放，**这些是通用的。任何组件都可以**」）
           --------------------------------------------------------------------------------
           ★ 定位：**与"选中什么"无关** —— 任何组件（容器/控件）都适用的通用操作。
           ★ 学自大逻辑顶部工具条（32 个按钮，布局核心 9 个）：
               · 撤销 ｜ 对齐五态（居左/居中/居右/两端/均分）｜ 布局（均匀宽/高、撑满剩余宽/高）
               · 字体 / 字号（通用文字样式）
           ★ 分工：**工具栏 = 通用操作**；**右侧属性面板 = 当前对象的具体属性**。
           ══════════════════════════════════════════════════════════════════════════════ -->
      <span class="fd-tb-sep"></span>
      <button class="fd-cw-btn" onclick="undoLast()" title="撤销上一步（Ctrl+Z）">↶ 撤销</button>
      <!-- 🗑 删除（颜如栅 2026-09-14 · 承老路「在上方工具条加个删除按钮吧，控件的删除和复制没有价值，不好用」）
           ★ 智能分派：按【当前选中的对象类型】删除（控件 / 行 / 单元格 / 分区壳 / 页面元素）
             ⇒ 用户不必去找那个小小的 ✕；选中什么就删什么（符合"工具条 = 通用操作"的定位）。 -->
      <button class="fd-cw-btn" id="btn-del" onclick="delCurrent()" title="删除当前选中的对象（控件 / 行 / 单元格 / 分区）">🗑 删除</button>
      <!-- 💻 JS 脚本入口（颜如栅 2026-09-14 · 老路报「原来可自定义 js 脚本现在找不到位置了」）
           ★ 根因：JS 脚本编辑器在【表单设置】面板里 ⇒ **选中容器/控件时看不到** ⇒ 用户"找不到"。
           ★ 修：工具条加**常驻入口** ⇒ 任何选中态都能一键打开（弹窗编辑 ⇒ 不打断当前选中）。 -->
      <button class="fd-cw-btn" id="btn-script" onclick="openScriptModal()" title="编辑表单自定义 JS 脚本（Form API · 生命周期 · 公式）">💻 脚本</button>
      <span class="fd-tb-sep"></span>
      <!-- 📐 布局框架线条开关（颜如栅 2026-09-14 · 承老路「布局容器透明，能像大逻辑一样加个显示布局框架线条吗」） -->
      <button class="fd-cw-btn" id="btn-frame" onclick="toggleFrame()" title="显示/隐藏布局容器框架线条（仅设计器可见；用 outline 不占位）">▦ 框架</button>
      <span class="fd-tb-sep"></span>
      <span style="font-size:11px;color:var(--sub)">↔ 对齐</span>
      <button class="fd-cw-btn" onclick="alignCtl('left')" title="水平居左（主轴横向时=justify-content:flex-start）">⬅</button>
      <button class="fd-cw-btn" onclick="alignCtl('center')" title="水平居中">⬌</button>
      <button class="fd-cw-btn" onclick="alignCtl('right')" title="水平居右">➡</button>
      <button class="fd-cw-btn" onclick="alignCtl('between')" title="两端分布">↔</button>
      <button class="fd-cw-btn" onclick="alignCtl('around')" title="等间距分布">⇹</button>
      <span class="fd-tb-sep"></span>
      <span style="font-size:11px;color:var(--sub)">📐 布局</span>
      <button class="fd-cw-btn" onclick="layoutCmd('even-w')" title="内部容器水平方向均匀宽度（子容器平分宽）">⋯</button>
      <button class="fd-cw-btn" onclick="layoutCmd('even-h')" title="内部容器垂直方向均匀高度（子容器平分高）">⋮</button>
      <button class="fd-cw-btn" onclick="layoutCmd('fill-w')" title="当前容器在父容器中剩余的水平方向填满（只对行/列容器生效）">⇔</button>
      <button class="fd-cw-btn" onclick="layoutCmd('fill-h')" title="当前容器在父容器中剩余的垂直方向填满（只对行/列容器生效）">⇕</button>
      <span class="fd-tb-sep"></span>
      <span style="font-size:11px;color:var(--sub)">A</span>
      <button class="fd-cw-btn" onclick="fontCmd('smaller')" title="字号减小">A－</button>
      <button class="fd-cw-btn" onclick="fontCmd('larger')" title="字号增大">A＋</button>
      <span style="flex:1"></span>
      <button class="fd-cw-btn" id="btn-paper" onclick="paperMode()" title="A4 纸张预览：画布呈纸面效果（所见即所得=打印）">📄 纸张</button>
      <button class="fd-cw-btn" id="btn-print" onclick="printPreview()" title="打开表单打印态并调起浏览器打印预览">🖨 打印预览</button>
    </div>
    <!-- 🔴 A-02 · 面包屑（"我在哪"路径 · 每级可点跳级 · 触感通 2026-09-13） -->
    <div class="fd-crumb" id="fd-crumb"></div>
    <div class="fd-canvas" id="canvas"></div>
    <!-- 🔴 DM-S5-A1 · 落地解释条（底部轻量条 · 常驻可撤 · 承 L94「不用一闪的 toast」原则） -->
    <div class="fd-land" id="fd-land"></div>
    <div class="fd-panel hidden" id="source-panel">
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap;min-width:0">
        <b style="font-size:13px;white-space:nowrap">💻 HTML 源码</b>
        <span id="src-mode-tip" style="font-size:11px;color:var(--sub)"></span>
        <span style="flex:1"></span>
        <!-- 📥 A 步：生成真实源码（运行期同源渲染器 · 老路令「源码直接显示真正的设计后源码」） -->
        <button class="fd-btn" id="src-btn-gen" onclick="srcGenReal()" title="用运行期同源渲染器生成真实 HTML（含真 class / name / id / data-cid）">📥 生成真实源码</button>
        <!-- 🎨 C 步：AI 美化（草案制，不自动应用） -->
        <button class="fd-btn fd-btn-g" id="src-btn-ai" onclick="aiBeautifyHtml()" title="把当前源码 + 实体字段一起交给 AI 美化（返回草案，需你点「应用到画布」才生效）">🎨 AI 美化</button>
        <!-- 🔗 D0：智能绑定字段（用户手写 HTML + 选实体 ⇒ AI 按语义把字段绑到对应位置） -->
        <button class="fd-btn fd-btn-g" id="src-btn-bind" onclick="aiBindFields()" title="按实体字段清单，让 AI 把字段绑定到当前 HTML 的对应位置（只加 data-bind 锚点，不动你的排版）">🔗 智能绑定字段</button>
        <!-- ⤢ 格式化（老路报「看起来全挤一起了」⇒ 一键缩进美化；语义零改动） -->
        <button class="fd-btn" id="src-btn-fmt" onclick="srcFormat()" title="把源码重新缩进美化（只加换行/缩进，不改任何属性与结构）">⤢ 格式化</button>
        <button class="fd-btn fd-btn-p" onclick="applySource()">✅ 应用到画布</button>
      </div>
      <textarea id="source-ta" spellcheck="false" style="width:100%;height:70vh;font-family:Consolas,monospace;font-size:12px;border:1px solid var(--line);border-radius:8px;padding:12px;background:#FBFBF9"></textarea>
      <div id="src-check" style="font-size:11.5px;margin-top:6px;line-height:1.7"></div>
    </div>
    <div class="fd-panel hidden" id="template-panel">
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
        <b style="font-size:13px">📋 表格模板导入</b><span style="font-size:11px;color:var(--sub)">粘贴 HTML（Word 另存网页 / 在线转换产出），自动清洗 mso 垃圾标签；点击单元格可插控件（先在模板里放锚点或拖拽添加）</span>
        <span style="flex:1"></span>
        <button class="fd-btn fd-btn-p" onclick="importTemplate()">📥 导入为画布</button>
      </div>
      <textarea id="template-ta" spellcheck="false" placeholder="<table>…<td>物料名称</td>…</table>" style="width:100%;height:70vh;font-family:Consolas,monospace;font-size:12px;border:1px solid var(--line);border-radius:8px;padding:12px;background:#FBFBF9"></textarea>
    </div>
  </div>
  <!-- 右：属性面板 -->
  <div class="fd-prop" id="prop"></div>
</div>

<!-- 🔒 B-3-2（填无漏 2026-09-16）· 拆分第一步（B-简）：468 KB 内联 JS 抽为外链资产 —— 【纯搬迁、零行为改动】。原脚本内仅 2 处 PHP 插值，已提升为 window.__FD_BOOT（PHP 侧注入），JS 侧改读 bootstrap ⇒ 行为等价。判据：页面 200 + 设计器功能可用 + 页内无该 468 KB 内联块。证伪：设计器初始加载失败（属性面板/画布不渲染）或 window.__FD_BOOT 为 undefined ⇒ 本拆分无效。 -->
<script>window.__FD_BOOT = { code: <?= json_encode($editCode) ?>, isNew: <?= $isNew ? 'true' : 'false' ?> };</script>
<script src="/assets/form-designer.js?v=<?= is_file(__DIR__ . '/assets/form-designer.js') ? filemtime(__DIR__ . '/assets/form-designer.js') : '1' ?>"></script>
</body>
</html>
