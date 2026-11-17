<?php
/* ============================================================
 * FormControls · 表单控件注册表（F1：16+ 控件类型 + 渲染器）
 * ------------------------------------------------------------
 * - 四类 17 控件：基础（6）/ 输入（6）/ 展示（5）/ 数据（4）
 * - render(): 锚点注入用（输出真实控件 HTML，复用 controls.css 积木类）
 * - validateProps(): 属性归一化（设计器保存前校验）
 * 渲染规则：控件用积木（.inp/.sel），布局走自定义 css（layout.css）
 * ============================================================ */
require_once __DIR__ . '/smart-entry.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormControls`（平台级治本）。 */
if (class_exists('FormControls', false)) { return; }

final class FormControls
{
    /** 全部控件定义（设计器组件库 + 校验用） */
    public static function all(): array
    {
        return [
            // ─── 基础（已有 6 种）───
            'text'     => ['label' => '文本',     'icon' => '✏️', 'cat' => '基础', 'default' => ['label' => '文本', 'placeholder' => '', 'required' => 0, 'smart' => 0]],
            'textarea' => ['label' => '多行文本', 'icon' => '📝', 'cat' => '基础', 'default' => ['label' => '多行文本', 'rows' => 3, 'required' => 0]],
            /* 🔴 DM-S6 两侧控件补齐（填无漏 2026-09-13）· ★【反向搬移：智味 → 策元】
             * 依据 `B.10.5` 双轴 —— **功能轴：方向由"谁有实现"定**（母本通常领先，但不绝对）
             *   ⇒ `richtext`/`markdown` 实现【先在智味】⇒ 故方向【智味 → 策元】
             * ⚠️ 承「三处对齐」：本项须**同时**在 ① 目录 `all()`（本处）
             *    ② 运行期 `FormControls::render` 的 `case` ③ 归一化（经 `exists()` 自动认可）三处存在
             *   ⇒ ★ 否则复发 ⑥「richtext 有渲染、无注册 ⇒ 用户拖不出来」那类缺陷 */
            'richtext' => ['label' => '富文本',   'icon' => '📄', 'cat' => '基础', 'default' => ['label' => '富文本', 'required' => 0]],
            'markdown' => ['label' => 'Markdown', 'icon' => '📑', 'cat' => '基础', 'default' => ['label' => 'Markdown', 'required' => 0]],
            'number'   => ['label' => '数字',     'icon' => '🔢', 'cat' => '基础', 'default' => ['label' => '数字', 'min' => '', 'max' => '', 'step' => '', 'required' => 0]],
            'date'     => ['label' => '日期',     'icon' => '📅', 'cat' => '基础', 'default' => ['label' => '日期', 'required' => 0]],
            'select'   => ['label' => '下拉选择', 'icon' => '🔽', 'cat' => '基础', 'default' => ['label' => '下拉选择', 'options' => [], 'dict_key' => '', 'data_source' => '', 'required' => 0]],
            'bool'     => ['label' => '布尔开关', 'icon' => '🔘', 'cat' => '基础', 'default' => ['label' => '布尔开关', 'required' => 0]],
            // ─── 输入（新增 6 种）───
            'password' => ['label' => '密码',     'icon' => '🔑', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '密码', 'placeholder' => '', 'required' => 0]],
            'email'    => ['label' => '邮箱',     'icon' => '✉️', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '邮箱', 'placeholder' => '', 'required' => 0]],
            'tel'      => ['label' => '电话',     'icon' => '📞', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '电话', 'placeholder' => '', 'required' => 0]],
            'url'      => ['label' => '链接',     'icon' => '🔗', 'cat' => '输入', 'modes' => ['entry', 'doc'], 'default' => ['label' => '链接', 'placeholder' => '', 'required' => 0]],
            'datetime' => ['label' => '日期时间', 'icon' => '🕐', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '日期时间', 'required' => 0]],
            'week'     => ['label' => '周选择',   'icon' => '📅', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '周', 'required' => 0]],
            'month'    => ['label' => '月份选择', 'icon' => '🗓', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '月份', 'required' => 0]],
            'search'   => ['label' => '搜索框',   'icon' => '🔍', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '搜索', 'required' => 0]],
            'time'     => ['label' => '时间',     'icon' => '⏰', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '时间', 'required' => 0]],
            'color'    => ['label' => '颜色',     'icon' => '🎨', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '颜色', 'value' => 'var(--success)', 'required' => 0]],
            'autocomplete' => ['label' => '自动完成', 'icon' => '🔮', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '自动完成', 'options' => [], 'required' => 0]],
            'icon_input' => ['label' => '图标输入框', 'icon' => '🔍', 'cat' => '输入', 'modes' => ['entry'], 'default' => ['label' => '图标输入', 'icon' => '🔍', 'required' => 0]],
            // ─── 选择（补充 3 种）───
            'multi_select' => ['label' => '多选', 'icon' => '☑️', 'cat' => '选择', 'default' => ['label' => '多选', 'options' => [['value' => 'a', 'label' => '选项A'], ['value' => 'b', 'label' => '选项B']], 'required' => 0]],
            'segment'  => ['label' => '分段选择', 'icon' => '🧩', 'cat' => '选择', 'default' => ['label' => '分段', 'options' => [['value' => 'a', 'label' => '选项A'], ['value' => 'b', 'label' => '选项B']], 'required' => 0]],
            'tree'     => ['label' => '树形选择', 'icon' => '🌳', 'cat' => '选择', 'default' => ['label' => '树形', 'options' => [], 'required' => 0]],
            'radio'    => ['label' => '单选框',   'icon' => '🔘', 'cat' => '选择', 'default' => ['label' => '单选', 'options' => [['value' => 'a', 'label' => '选项A'], ['value' => 'b', 'label' => '选项B']], 'required' => 0]],
            'select_multi' => ['label' => '下拉多选', 'icon' => '☑️', 'cat' => '选择', 'default' => ['label' => '多选', 'options' => [], 'required' => 0]],
            // ─── 展示（新增 5 种）───
            'rating'   => ['label' => '评分',     'icon' => '⭐', 'cat' => '展示', 'modes' => ['entry'], 'default' => ['label' => '评分', 'max' => 5, 'required' => 0]],
            'slider'   => ['label' => '滑块',     'icon' => '🎚️', 'cat' => '展示', 'modes' => ['entry'], 'default' => ['label' => '滑块', 'min' => 0, 'max' => 100, 'step' => 1, 'required' => 0]],
            'label'    => ['label' => '只读标签', 'icon' => '🏷️', 'cat' => '展示', 'modes' => ['entry', 'overlay', 'doc'], 'default' => ['label' => '标签', 'text' => '']],
            'divider'  => ['label' => '分割线',   'icon' => '➖', 'cat' => '展示', 'modes' => ['entry', 'overlay', 'doc'], 'default' => ['label' => '']],
            'note'     => ['label' => '说明文字', 'icon' => '💡', 'cat' => '展示', 'modes' => ['entry', 'overlay', 'doc'], 'default' => ['label' => '说明', 'text' => '']],
    /* 🔘 DM-S6 · **按钮控件**（颜如栅 2026-09-14 · 承老路「或者插入一个按钮，按钮的点击事件怎么写」⇒ 老路选 (d)）
       ★ 属性：`text` 按钮文字 ｜ `btn_style` 样式（primary/plain/danger）｜ `btn_action` 动作类型 ｜ `btn_script` 点击脚本
       ★ `btn_action` 取值（**配置化，不是写死** —— 守 B.10.2「一切皆可配置」）：
         · `script`（默认）= 执行 `btn_script` 里的 JS（**最自由 ⇒ 无限可能**）
         · `submit` = 提交表单 ｜ `reset` = 重置 ｜ `none` = 纯按钮（只跑脚本）
       ★ 渲染：**真实 `<button>` 元素**（守 #1001 教训：**可点按钮禁用伪元素**）＋ `data-cid`（供脚本定位）。 */
    'button'   => ['label' => '按钮', 'icon' => '🔘', 'cat' => '展示', 'default' => [
        'label' => '按钮', 'text' => '按钮', 'btn_style' => 'primary', 'btn_action' => 'script', 'btn_script' => ''
    ]],
            'steps'    => ['label' => '步骤条',   'icon' => '🪜', 'cat' => '展示', 'modes' => ['entry'], 'default' => ['label' => '步骤', 'steps' => ['第一步', '第二步', '第三步']]],
            'progress' => ['label' => '进度条',   'icon' => '📊', 'cat' => '展示', 'modes' => ['entry'], 'default' => ['label' => '进度', 'percent' => 60]],
            'icon'     => ['label' => '图标',     'icon' => '🌟', 'cat' => '展示', 'modes' => ['entry', 'overlay', 'doc'], 'default' => ['label' => '图标', 'icon_name' => '⭐']],
            'mark'     => ['label' => '标记',     'icon' => '🏷', 'cat' => '展示', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '标记', 'mark_text' => '标记', 'mark_type' => 'info']],
            'link'     => ['label' => '链接',     'icon' => '🔗', 'cat' => '展示', 'default' => ['label' => '链接', 'link_text' => '链接', 'href' => '']],
            // ─── 容器（新增 4 种 · 组合子控件用）───
            'group'    => ['label' => '分组容器', 'icon' => '🗂', 'cat' => '容器', 'default' => ['label' => '分组']],
    /* 🔴 DM-S6-分区（颜如栅 2026-09-14 · 承老路授权「A：接管锁」· 原话「那个分组容器很难用，还是要有一个分区的」）
     * ★ 承「三处对齐」纪律（同 subpage L94-99）：本项须同时存在 ——
     *   ① 目录注册（本处）② 归一化白名单（FormLayout 走 exists() 自动认可）③ 运行期渲染（case 'section'）
     *   ＋ 设计器侧三处：`CTN_TYPES`（决定能否放子控件）＋ `renderCtl`（画布渲染）＋ 属性面板（容器标题）
     * ⚠️ 与 `group` 的语义区别：`group` → `fieldset.f-group`（组内分组）；
     *    `section` → `fieldset.f-section`（**分区级**，与运行页分区外壳同构，标题取 `title`）
     */
    /* 🌳 DM-S6 · 本体树选择器（颜如栅 2026-09-14 · 承老路「(A) 把树接进表单域」）
       ★ 由来：既有实现只能靠手填 `sync='cat:domain:root'` 字符串配出来（**画廊里没有此字段类型** ⇒ 用户配不出）。
       ★ 口径：与 `sync:cat:` 同源（复用 `openCatTree()` 弹层逐级点选 ⇒ **能点不录**），
              但**类型化**（可在画廊拖出）+ 支持**统一数据源**（见 ds_type/ds_ref）。
       ★ 落库：默认值用 `sync` 保持**与既有数据同构**（零迁移），并新增 `ds_*` 承载统一数据源。 */
    'onto_tree' => ['label' => '本体树选择', 'icon' => '🌳', 'cat' => '数据',
        'default' => ['label' => '本体分类', 'sync' => 'cat:', 'ds_type' => 'onto', 'ds_ref' => '', 'required' => 0]],
    'section'  => ['label' => '分区', 'icon' => '🗂', 'cat' => '容器', 'default' => ['label' => '分区', 'title' => '基本信息', 'hidden' => 0, 'width' => '', 'height' => '']],
            'card'     => ['label' => '卡片容器', 'icon' => '🃏', 'cat' => '容器', 'default' => ['label' => '卡片', 'title' => '卡片标题']],
            'collapse' => ['label' => '折叠面板', 'icon' => '📂', 'cat' => '容器', 'default' => ['label' => '折叠', 'title' => '折叠标题']],
            'tabs'     => ['label' => '页签容器', 'icon' => '📑', 'cat' => '容器', 'default' => ['label' => '页签', 'tabs' => ['页签一', '页签二']]],
            /* 📐 DM-S6 · 行/列容器**默认尺寸（最小尺寸语义）**（颜如栅 2026-09-14 · 承老路：
       「**默认的行是 36px，是最小 36px，不是固定 36px**，控件插进去后要**自动适应控件的高度**。
        **列容器默认最小 10px**。**只要点上选择就可以和属性定义或布局定义**」）
       ★★ **语义修正**：默认值从【固定 `height`】⇒ **【`min-height`】**（关键！）
          · 旧：`ctn_h:'32px'` ⇒ 内联 `height:32px` ⇒ **固定高** ⇒ 插控件后**不随内容长高**（实测老路所报）
          · 新：`ctn_minh:'36px'`（行）/ `ctn_minh:'10px'`（列）⇒ 内联 `min-height` ⇒ **可自适应内容** ✓
       ★★ 依据：`36px` = 我方单行控件高（`--in-h:36px`）⇒ **一行正好放一个控件**；
          列容器 **`min-width:20px` + `min-height:10px`**（老路修正：10px 太窄 ⇒ 最小宽 **20px**）
          = 仅保"可见可点"，其余由内容撑开。
       ★★ 宽度仍为**默认值**（行 100% / 列 25%），用户可改。 */
    'col'      => ['label' => '列容器',   'icon' => '📐', 'cat' => '容器', 'default' => ['label' => '列容器', 'ctn_w' => '25%', 'ctn_minw' => '20px', 'ctn_minh' => '10px']],
            'table_grid' => ['label' => '表格容器', 'icon' => '🧱', 'cat' => '容器', 'default' => ['label' => '表格容器']],
            'split_lr' => ['label' => '左右分栏', 'icon' => '⇋', 'cat' => '容器', 'default' => ['label' => '左右分栏']],
            'split_tb' => ['label' => '上下分栏', 'icon' => '⇅', 'cat' => '容器', 'default' => ['label' => '上下分栏']],
            'print_area' => ['label' => '打印容器', 'icon' => '🖨', 'cat' => '容器', 'default' => ['label' => '打印容器']],
            'dialog'   => ['label' => '弹出对话框', 'icon' => '💬', 'cat' => '容器', 'default' => ['label' => '弹窗', 'btn_text' => '打开弹窗', 'title' => '弹窗标题']],
            'drawer'   => ['label' => '抽屉对话框', 'icon' => '🗄', 'cat' => '容器', 'default' => ['label' => '抽屉', 'btn_text' => '打开抽屉', 'title' => '抽屉标题']],
            'row_container' => ['label' => '行容器', 'icon' => '📏', 'cat' => '容器', 'default' => ['label' => '行容器', 'ctn_w' => '100%', 'ctn_minh' => '36px']],
            /* 🔴 DM-S6-L07 步骤1 · **格实体**（填无漏 · captain 裁定「方案A」+ **三条护栏**）
             * ═══════════════════════════════════════════════════════════════════
             * ★★ **护栏①（captain 令 · 本席已按令更正）**：**类型名 = `grid_cell`**
             *    · **独立命名 · 不复用 `group`** ⇒ 理由：复用 `group` ⇒ **无法在统计/面板里区分⇒更易污染**
             *    ⚠️ **本席初版误用 `cell`** ⇒ **`cell` 太泛**（将来若有"单元格"类真控件会撞名）
             * ★★ **护栏②**：**凡"控件数/组件库计数/面板清单"这类统计 ⇒ 须【排除 `grid_cell`】**
             *    ⇒ ★ 后端：本类新增 `countUserCtl()` 助手（**供统计点统一调用**）
             *    ⇒ ⚠️ 前端：`form-designer.php` 的 4 处"控件数"**须同步排除**（**已改**）
             * ★★ **护栏③**：**"格"不出现在组件库/属性面板**（**用户不能"添加一个格"**）
             *    ⇒ `cat='__cell'`（**不在设计器 `CATS` 里**）⇒ **组件库自动不显示** ✅
             *    ⇒ **格由 `rows×cols` 派生**，**不由用户添加**
             *
             * ★ 为什么需要它：`FormLayout::validate()` 有【双向硬约束】（**实测 · 确切行**）：
             *    · **L341**：凡 `data-ctl` 锚点 ⇒ **必须在 `controls` 里有同名控件定义**
             *    · **L344**：凡 `controls` 条目 ⇒ **必须有同名锚点**
             *   ⇒ 而 L07 要求"格成锚点实体" ⇒ **格就必须是控件定义**（否则 `S1-G01` 拒绝）
             * ⚠️ 它**不是给用户用的控件** ⇒ **渲染为空**（见 `case 'grid_cell'`）
             * ═══════════════════════════════════════════════════════════════════ */
            'grid_cell' => ['label' => '（格）', 'icon' => '', 'cat' => '__cell', 'default' => ['label' => '']],
            /* 🔴 DM-S6-Q2（填无漏 2026-09-13）· 页面容器（页内嵌页）
             * ★ 承「三处对齐」纪律：本项【必须同时在三处存在】——
             *   ① 目录注册（本处 all()）② 归一化白名单（FormLayout 的 controls 类型）
             *   ③ 运行期渲染（FormControls::render 的 case 'subpage'）
             * ⚠️ 且承 ⑥（richtext 目录未注册）教训：**只做运行期不注册目录 ⇒ 用户拖不出来**
             */
            'subpage' => ['label' => '页面容器', 'icon' => '🖿', 'cat' => '容器', 'modes' => ['entry'], 'default' => ['label' => '页面容器', 'bind_form' => '', 'bind_name' => '']],
            // ─── 数据（新增 4 种）───
            'file'     => ['label' => '附件上传', 'icon' => '📎', 'cat' => '数据', 'default' => ['label' => '附件', 'accept' => '', 'required' => 0]],
            'image'    => ['label' => '图片上传', 'icon' => '🖼️', 'cat' => '数据', 'default' => ['label' => '图片', 'required' => 0]],
            'cascade'  => ['label' => '级联选择', 'icon' => '🌳', 'cat' => '数据', 'default' => ['label' => '级联', 'dict_key' => '', 'required' => 0]],
            'subtable' => ['label' => '明细子表', 'icon' => '🧮', 'cat' => '数据', 'modes' => ['overlay', 'entry'], 'default' => ['label' => '明细', 'columns' => [], 'table' => '', 'required' => 0, 'max_height' => 0, 'page_size' => 0, 'sum_pos' => 'bottom', 'row_height' => 0, 'max_rows' => 500]],
    /* ⚠️ 修（颜如栅 2026-09-14 · 老路报「子表设计器现在没挂在画廊面板」）：
       原 `modes:['overlay']` ⇒ **录入（entry）模式下子表被滤掉**，画廊里看不到 ⇒ 用户配不出明细子表。
       而录入表单带明细子表是**刚需**（子表三批能力就是给录入用的）⇒ **放开为 ['overlay','entry']**。 */
            'qrcode'   => ['label' => '二维码',   'icon' => '📱', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '二维码', 'text' => '{{doc.code}}']],
            'reference'=> ['label' => '引用',     'icon' => '🔗', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '引用', 'ref_type' => 'form', 'ref_source' => '', 'multi' => 1, 'required' => 0]],
            'user_pick' => ['label' => '用户选择', 'icon' => '👤', 'cat' => '数据', 'default' => ['label' => '用户', 'required' => 0]],
            'hidden_data' => ['label' => '隐藏数据域', 'icon' => '🕶', 'cat' => '数据', 'default' => ['label' => '隐藏域', 'text' => '']],
            'barcode' => ['label' => '条形码',   'icon' => '▌▍', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '条形码', 'text' => '{{doc.code}}']],
            'signature' => ['label' => '手写签字', 'icon' => '✍️', 'cat' => '数据', 'modes' => ['entry', 'overlay'], 'default' => ['label' => '签字', 'required' => 0]],
            'excel_import' => ['label' => 'Excel导入', 'icon' => '📥', 'cat' => '数据', 'modes' => ['overlay'], 'default' => ['label' => 'Excel导入']],
        ];
    }

    /** AI 自动控件类型（本地规则映射）：根据字段标签关键词推断最适控件类型 */
    public static function inferType(string $label): string
    {
        $l = mb_strtolower(trim($label), 'UTF-8');
        $rules = [
            ['/(日期时间|datetime)/', 'datetime'],
            ['/(日期|时间|date|time)/', 'date'],
            ['/(金额|单价|总价|价格|成本|数量|重量|体积|百分比|比例|得分|分数)/', 'number'],
            ['/(是否|有无|启用|停用|完成|通过|同意|激活|冻结|是\/否)/', 'bool'],
            ['/(说明|备注|描述|内容|意见|批复|正文|详情|原因|总结|简介|介绍)/', 'textarea'],
            ['/(附件|文件|文档|合同|图纸)/', 'file'],
            ['/(图片|照片|图|头像)/', 'image'],
            ['/(评分|星级|评价)/', 'rating'],
            ['/(类别|类型|状态|部门|性别|等级|阶段|方式|渠道|来源)/', 'select'],
            ['/(编号|编码|单号|代号)/', 'text'],
        ];
        foreach ($rules as [$re, $type]) {
            if (preg_match($re, $l)) { return $type; }
        }
        return 'text';
    }

    public static function get(string $type): ?array
    {
        $all = self::all();
        return $all[$type] ?? null;
    }

    /* ══════════════════════════════════════════════════════════════════════════════════
       ✅ DM-S6 · **验证规则表**（颜如栅 2026-09-15 · 承老路「文本数字输入验证，**是否必填项**。以及**格式验证**」）
       ----------------------------------------------------------------------------------
       ★ 定位：**属性**（任何控件可配），不是新控件 —— 键：
         · `required`   必填（**服务端已有兜底** ⇒ 本次补**前端即时提示**）
         · `v_rule`     格式规则（**白名单** · 见下表）
         · `v_pattern`  自定义正则（`v_rule='custom'` 时生效）
         · `v_min`/`v_max`        数值范围（数字类）
         · `v_minlen`/`v_maxlen`  长度范围（文本类）
         · `v_msg`      自定义错误提示（留空 ⇒ 用规则默认文案）
       ★ **单一事实源**：本表供 **设计器下拉** 与 **运行期校验器** 共用 ⇒ 不两处漂移（承 #1013 口径）。
       ★ 安全：`v_pattern` **只用于前端校验提示**，**服务端仍做必填兜底**；
         非法正则 ⇒ 忽略（不阻断）。
       ══════════════════════════════════════════════════════════════════════════════════ */
    public static function validRules(): array
    {
        return [
            ''            => '— 不限制格式 —',
            'custom'      => '自定义正则（在下方填写）',
            'email'       => '邮箱',
            'tel'         => '电话 / 手机',
            'mobile'      => '手机号（中国大陆 11 位）',
            'idcard'      => '身份证号（18 位）',
            'url'         => '网址（http/https）',
            'numeric'     => '纯数字',
            'integer'     => '整数',
            'decimal'     => '小数（最多 2 位）',
            'alnum'       => '字母或数字',
            'chinese'     => '中文',
            'postcode'    => '邮政编码（6 位）',
            'bankcard'    => '银行卡号（16-19 位）',
            'taxno'       => '纳税人识别号（15/18/20 位）',
        ];
    }

    /** 格式规则 ⇒ 正则（**运行期校验用**；`custom` 由调用方提供 pattern） */
    public static function rulePattern(string $rule, string $custom = ''): string
    {
        $map = [
            'email'    => '^[A-Za-z0-9._%+\\-]+@[A-Za-z0-9.\\-]+\\.[A-Za-z]{2,}$',
            'tel'      => '^([0-9+\\-\\s()]{6,20})$',
            'mobile'   => '^1[3-9]\\d{9}$',
            'idcard'   => '^[1-9]\\d{5}(18|19|20)\\d{2}(0[1-9]|1[0-2])(0[1-9]|[12]\\d|3[01])\\d{3}[0-9Xx]$',
            'url'      => '^https?://[^\\s]+$',
            'numeric'  => '^\\d+$',
            'integer'  => '^-?\\d+$',
            'decimal'  => '^-?\\d+(\\.\\d{1,2})?$',
            'alnum'    => '^[A-Za-z0-9]+$',
            'chinese'  => '^[\\x{4e00}-\\x{9fff}]+$',
            'postcode' => '^\\d{6}$',
            'bankcard' => '^\\d{16,19}$',
            'taxno'    => '^[A-Za-z0-9]{15}$|^[A-Za-z0-9]{18}$|^[A-Za-z0-9]{20}$',
        ];
        if ($rule === 'custom') { return trim($custom); }
        return $map[$rule] ?? '';
    }

    /** 类型是否存在（锚点校验用） */
    public static function exists(string $type): bool
    {
        return self::get($type) !== null;
    }

    /**
     * 🔴 DM-S6-L07 护栏② （填无漏 · captain 裁定「方案A」配套）
     * ---------------------------------------------------------------------------
     * **统计"用户可见控件数"时【须排除结构性实体】**
     *
     * 由来：L07 步骤1 引入了 `grid_cell`（**表格格的结构实体**），
     *   它**在 `controls` 里【是一条条目】**（**为通过"锚点 ⇔ 控件定义"校验**），
     *   ⇒ ⚠️ **但它【不是用户添加的控件】** ⇒
     *     **若统计点直接 `count($controls)` ⇒ 会把"格"算成控件 ⇒ 用户看到虚高的控件数**
     *
     * ★ 判据（captain 令）：**凡"控件数 / 组件库计数 / 面板清单"这类统计 ⇒ 须排除 `grid_cell`**
     * ⚠️ **但不排除"遍历处理"** ——
     *   渲染/归一化/锚点校验等**须【照常处理】** `grid_cell`（**它是真条目**）
     *
     * @param array $controls 形如 `['c_xxx' => ['type' => 'text', ...], ...]`
     * @return int 用户可见控件数（**不含结构性实体**）
     */
    public static function countUserCtl(array $controls): int
    {
        return count(self::userCtlKeys($controls));
    }

    /**
     * 同上，返回【用户可见控件的 cid 列表】（供面板清单等按需使用）
     *
     * @param array $controls
     * @return string[] cid 列表（排除结构性实体）
     */
    public static function userCtlKeys(array $controls): array
    {
        /* ★ 结构性实体白名单（**只登记在"须排除"名单里** ⇒ 将来新增同类须同步） */
        static $STRUCT = ['grid_cell' => true];
        $out = [];
        foreach ($controls as $cid => $ctl) {
            $t = (string) ($ctl['type'] ?? 'text');
            if (isset($STRUCT[$t])) { continue; }
            $out[] = (string) $cid;
        }
        return $out;
    }

    /** 属性归一化：合并默认 + type 必须保留（渲染核心）+ id 过滤（锚点决定） */
    public static function normalizeProps(string $type, array $props): array
    {
        $def = self::get($type);
        if (!$def) { return []; }
        $out = $def['default'];
        $out['type'] = $type; // type 是控件核心属性（渲染器必须），以参数为准
        foreach ($props as $k => $v) {
            if ($k === 'id' || $k === 'type') { continue; } // id 由锚点决定、type 以参数为准
            $out[$k] = $v;
        }
        /* 📐 DM-S6 · **容器高度冲突清理**（颜如栅 2026-09-14 · 老路报「行容器不增高」）
           ★ 现象：旧数据里带 `ctn_h:'32px'`（**固定高**）⇒ 渲染出 `height:32px` ⇒ **压过 min-height** ⇒
           拖入控件后**容器不随内容增高**（与老路「是最小 36px，不是固定 36px」直接冲突）。
           ★ 口径：**容器型若 `ctn_h` ≤ `ctn_minh`（默认 36/10）⇒ 视为"旧的固定高残留" ⇒ 丢弃 `ctn_h`**
             （⇒ 回落到 `min-height` 自适应）；用户**显式设了更大的高度**（如 200px）⇒ 保留（那是有意锁定）。
           ★ 仅对容器型生效 ⇒ 不影响普通控件。 */
        $ctnTypes = ['row_container', 'col', 'split_lr', 'split_tb'];
        if (in_array($type, $ctnTypes, true)) {
            $hRaw = trim((string) ($out['ctn_h'] ?? ''));
            if ($hRaw !== '') {
                $hPx = (float) preg_replace('/[^0-9.]/', '', $hRaw);
                $defMin = ($type === 'row_container') ? 36.0 : 10.0;
                $minPx = trim((string) ($out['ctn_minh'] ?? '')) !== ''
                    ? (float) preg_replace('/[^0-9.]/', '', (string) $out['ctn_minh']) : $defMin;
                /* ⚠️ 三类都算"旧固定高残留"⇒ 丢弃：① 百分比（`100%` = 旧默认，绑死不随内容）
                   ② 数值 ≤ min-height ③ 空值。**只有"用户显式填的具体像素且 > min-height"才算有意锁定**。 */
                $isPct = (strpos($hRaw, '%') !== false) || (strpos($hRaw, 'calc(') !== false);
                if ($isPct || ($hPx > 0 && $hPx <= $minPx)) { $out['ctn_h'] = ''; }
            }
        }
        return $out;
    }

    /* ================= 渲染器（锚点注入用） ================= */

    /* ══════════════════════════════════════════════════════════════════════════════════
       🧬 DM-S6 · 数据源三解析器（颜如栅 2026-09-14 · 承老路「数据源统一三类」+「本体三级下钻」）
       ----------------------------------------------------------------------------------
       ① `ontoFieldOptions(节点, 字段)` —— **本体三级下钻**：cat_category → cat_field → json_config
       ② `jsonOptions(json 文本或路径)` —— 直接给 JSON 数组
       ③ `tableFieldOptions(表.字段)` —— 从表列取值（合铁律：**只读** SELECT，禁写）
       口径：一律返回 `[[value,label],…]`（与既有 `options` 结构同构 ⇒ 下游零改动）；
            取不到 ⇒ 返回 []（调用方退回既有机制 ⇒ 零回归）。
       ══════════════════════════════════════════════════════════════════════════════════ */
    private static function pdo(): ?PDO
    {
        try {
            if (class_exists('Database')) { return Database::pdo(); }
        } catch (Throwable $e) { /* 静默降级 */ }
        return null;
    }

    /** ③ 表列取值（只读）：`表.字段` ⇒ 取出非空去重值作为选项 */
    private static function tableFieldOptions(string $ref): array
    {
        $parts = explode('.', trim($ref));
        if (count($parts) !== 2) { return []; }
        [$tb, $col] = [trim($parts[0]), trim($parts[1])];
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tb) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $col)) { return []; }
        $pdo = self::pdo(); if (!$pdo) { return []; }
        try {
            $st = $pdo->prepare("SELECT DISTINCT `$col` AS v FROM `$tb` WHERE `$col` IS NOT NULL AND `$col` <> '' LIMIT 500");
            $st->execute();
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $v = (string) ($r['v'] ?? '');
                if ($v !== '') { $out[] = ['value' => $v, 'label' => $v]; }
            }
            return $out;
        } catch (Throwable $e) { return []; }
    }

    /** ② JSON 取值：接受 JSON 文本（数组）或 [{"value":…,"label":…}] */
    private static function jsonOptions(string $txt): array
    {
        $j = json_decode(trim($txt), true);
        if (!is_array($j)) { return []; }
        $out = [];
        foreach ($j as $k => $v) {
            if (is_array($v)) {
                $vv = (string) ($v['value'] ?? ($v['code'] ?? ''));
                $ll = (string) ($v['label'] ?? ($v['name'] ?? $vv));
                if ($vv !== '') { $out[] = ['value' => $vv, 'label' => $ll]; }
            } else {
                $out[] = ['value' => is_int($k) ? (string) $v : (string) $k, 'label' => (string) $v];
            }
        }
        return $out;
    }

    /** ① 本体三级下钻：节点 → 字段 → 字段值（按 data_type 解析 json_config） */
    private static function ontoFieldOptions(string $node, string $field): array
    {
        $pdo = self::pdo(); if (!$pdo) { return []; }
        try {
            /* ② 节点下字段（按 category_code 关联；同名字段可能多本体 ⇒ 全取、去重） */
            $st = $pdo->prepare('SELECT data_type, enum_values, json_config FROM cat_field WHERE category_code = ? AND field_code = ? LIMIT 5');
            $st->execute([$node, $field]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) { return []; }
            $out = [];
            foreach ($rows as $r) {
                $dt = strtolower((string) ($r['data_type'] ?? 'text'));
                $raw = trim((string) ($r['json_config'] ?? ''));
                /* ③ 按 data_type 解析 */
                if ($dt === 'enum' || $raw === '') {
                    $ev = trim((string) ($r['enum_values'] ?? ''));
                    if ($ev !== '') { $out = array_merge($out, self::jsonOptions($ev)); }
                    continue;
                }
                $j = json_decode($raw, true);
                if ($dt === 'array') {
                    if (is_array($j)) {
                        foreach ($j as $x) {
                            if (is_array($x)) {
                                $vv = (string) ($x['value'] ?? ($x['code'] ?? ''));
                                $ll = (string) ($x['label'] ?? ($x['name'] ?? $vv));
                                if ($vv !== '') { $out[] = ['value' => $vv, 'label' => $ll]; }
                            } elseif (is_scalar($x)) { $out[] = ['value' => (string) $x, 'label' => (string) $x]; }
                        }
                    } else {
                        $out = array_merge($out, self::jsonOptions($raw));
                    }
                } elseif ($dt === 'json') {
                    $out = array_merge($out, self::jsonOptions($raw));
                } elseif ($dt === 'table') {
                    /* table 型：json_config 里常是「表.字段」或表名 ⇒ 走③ */
                    $ref = is_string($j) ? $j : (is_array($j) ? (string) ($j['ref'] ?? ($j['table'] ?? '')) : $raw);
                    if ($ref !== '') { $out = array_merge($out, self::tableFieldOptions($ref)); }
                }
            }
            /* 去重（按 value） */
            $seen = []; $uniq = [];
            foreach ($out as $o) { if (!isset($seen[$o['value']])) { $seen[$o['value']] = 1; $uniq[] = $o; } }
            return $uniq;
        } catch (Throwable $e) { return []; }
    }

    /* 📐 DM-S6 · 行/列容器「布局样式」内联生成器（颜如栅 2026-09-14 · 学自大逻辑）
       ★★ 学自大逻辑「布局容器 → 布局样式」区（截图 `docs/ref-dalogic-container-props.png`）：
          · **排版方式四态**：从左向右 / 从上到下 / 右到左 / 从下到上（= flex-direction，含**反排**）
          · **水平对齐五态**：左侧/居中/右侧/两端/等间距（= justify-content）
          · **垂直对齐六态**：顶部/中间/底部/两端/等间距/拉伸（= align-items）
       ★★ 我方保留更优处：宽度仍走 **12 分制栅格**（不照搬 flex 流式宽度）。
       ★★ 缺省 ⇒ 返回空串（不输出 style 属性）⇒ **零回归**。 */
    private static function layoutStyleFrom(array $p, string $kind): string
    {
        $st = [];
        $dmap = ['row' => 'row', 'col' => 'column', 'row-rev' => 'row-reverse', 'col-rev' => 'column-reverse'];
        $dir = (string) ($p['layout_dir'] ?? '');
        /* 📐 容器**默认就是 flex**（颜如栅 2026-09-14 · 老路：行容器=横向流动 / 列容器=纵向堆叠）
           ★ 依据：二者本就是 flex 容器 ⇒ 不该只在"设了方向/对齐"时才切 flex（否则默认是 grid，语义不符）。
           ⇒ 行容器恒 `display:flex; flex-flow:wrap; flex-direction:row`（默认）
             列容器恒 `display:flex; flex-flow:wrap; flex-direction:column`（默认） */
        $st[] = 'display:flex';
        $st[] = 'flex-flow:wrap';
        if (isset($dmap[$dir])) { $st[] = 'flex-direction:' . $dmap[$dir]; }
        else { $st[] = 'flex-direction:' . ($kind === 'col' ? 'column' : 'row'); }
        $ahOk = ['flex-start', 'center', 'flex-end', 'space-between', 'space-around'];
        $ah = (string) ($p['align_h'] ?? '');
        if (in_array($ah, $ahOk, true)) {
            if (!isset($dmap[$dir])) { $st[] = 'display:flex'; $st[] = 'flex-wrap:wrap'; }
            $st[] = 'justify-content:' . $ah;
        }
        $avOk = ['flex-start', 'center', 'flex-end', 'space-between', 'space-around', 'stretch'];
        $av = (string) ($p['align_v'] ?? '');
        if (in_array($av, $avOk, true)) {
            if (!isset($dmap[$dir]) && !in_array($ah, $ahOk, true)) { $st[] = 'display:flex'; $st[] = 'flex-wrap:wrap'; }
            $st[] = 'align-items:' . $av;
        }
        return $st ? ' style="' . implode(';', $st) . '"' : '';
    }

    /* ══════════════════════════════════════════════════════════════════════════════════
       📥 DM-S6 · **系统默认值来源**（颜如栅 2026-09-14 · 承老路「还有一种是控件获取系统的默认值。
          如 **ip、用户、角色、组织、岗位、电话** 什么的」）
       ----------------------------------------------------------------------------------
       ★ 定位：**任何控件都能配**（不是新控件，是**属性**）⇒ `defaultFrom` 键。
       ★ 口径：**新建记录时自动填充**（用户可改）；配了"只读"则不可改。
       ★ 持久化：**运行时由 `form.php` 填入**（`layout.controls[cid].defaultFrom`）。
       ★ 表 = **单一事实源**（设计器下拉与运行期取值**共用本表** ⇒ 不会两处漂移）。
       ★ 安全：**只读**取用户/组织信息，**不写库**（守对接只读）；
          `ip`/`ua` 取自请求头（`REMOTE_ADDR` / `X-Forwarded-For` / `User-Agent`）。
       ══════════════════════════════════════════════════════════════════════════════════ */
    public static function defaultSources(): array
    {
        return [
            ''            => '— 不设默认值 —',
            'cur_user'    => '当前用户（登录名）',
            'cur_user_display' => '当前用户（显示名）',
            'cur_user_id' => '当前用户 ID',
            'cur_role'    => '当前角色',
            'cur_org'     => '当前组织 / 部门',
            'cur_org_code'=> '当前组织（编码）',
            'cur_post'    => '当前岗位',
            'cur_phone'   => '当前用户电话',
            'cur_email'   => '当前用户邮箱',
            'now_date'    => '当前日期（YYYY-MM-DD）',
            'now_time'    => '当前时间（HH:MM:SS）',
            'now_day'     => '当前日期时间（完整）',
            'client_ip'   => '客户端 IP',
            'client_ua'   => '浏览器 / 客户端标识',
            'form_code'   => '本表单代号',
            'form_entity' => '本表单实体表名',
            'uuid'        => '随机唯一号（UUID v4）',
        ];
    }

    /** 取"来源键 ⇒ 实际值"（运行期调用；`$ctx` 由 form.php 传入会话/请求信息） */
    public static function resolveDefaultSource(string $key, array $ctx = []): string
    {
        if ($key === '') { return ''; }
        if ($key === 'uuid') {
            $d = random_bytes(16);
            $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
            $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
        }
        if ($key === 'now_date')  { return date('Y-m-d'); }
        if ($key === 'now_time')  { return date('H:i:s'); }
        if ($key === 'now_day')   { return date('Y-m-d H:i:s'); }
        if ($key === 'client_ip') {
            return (string) ($ctx['ip'] ?? '');
        }
        if ($key === 'client_ua') { return (string) ($ctx['ua'] ?? ''); }
        if ($key === 'form_code') { return (string) ($ctx['form_code'] ?? ''); }
        if ($key === 'form_entity') { return (string) ($ctx['form_entity'] ?? ''); }
        /* 用户 / 角色 / 组织 / 岗位 / 电话 / 邮箱 —— 全部来自 `$ctx['user']`（**只读**） */
        $u = (array) ($ctx['user'] ?? []);
        $map = [
            'cur_user'         => $u['username'] ?? '',
            'cur_user_display' => $u['display'] ?? ($u['username'] ?? ''),
            'cur_user_id'      => $u['id'] ?? '',
            'cur_role'         => $u['role'] ?? '',
            'cur_org'          => $u['org'] ?? '',
            'cur_org_code'     => $u['org_code'] ?? '',
            'cur_post'         => $u['post'] ?? '',
            'cur_phone'        => $u['phone'] ?? '',
            'cur_email'        => $u['email'] ?? '',
        ];
        return (string) ($map[$key] ?? '');
    }

    /** 同 `layoutStyleFrom`，但只返回 `;k:v` 片段（供已有 style 属性拼接用）；缺省返回空串 */
    private static function layoutStyleInlineOnly(array $p): string
    {
        $full = self::layoutStyleFrom($p, 'row');
        if ($full === '') { return ''; }
        $inner = preg_replace('/^ style="/', '', $full);
        return ';' . rtrim(preg_replace('/"$/', '', (string) $inner), ';');
    }

    /* 📏 DM-S6 · 容器 CSS 布局属性（颜如栅 2026-09-14 · 学自大逻辑「布局样式」14 项 · **运行期同步**）
       ★★ 老路口径：「有了行 div 和列 div 加上 **CSS 控制面板**，布局都可以搞定」＋「**同步去装饰**」
       ★★ 与设计器**同一套键**（尺寸 4 + 外边距 4 + 内边距 4 + 溢出 2）⇒ **一源四渲**：
          设计器画布注入 与 运行期输出 **逐字一致**（W1：画布=运行页）。
       ★★ **值原样透传**（与 CSS 同构）⇒ 支持 `320px` / `33.3%` / `calc(100% - 80px)` 任意表达。
       ★★ 安全：**白名单键**（只认这 14 个 CSS 属性名）＋**值做基础消毒**（剔除分号/花括号/尖括号与
          `expression`）⇒ 防注入同时不牺牲自由度。缺省 ⇒ 返回空串（零回归）。
       ⚠️ 教训：注释里**不得出现斜杠星号**（会提前闭合注释 ⇒ 全文件 parse error，实测踩到）。 */
    private static function ctnCssFrom(array $p): string
    {
        $map = [
            'ctn_w' => 'width', 'ctn_minw' => 'min-width', 'ctn_h' => 'height', 'ctn_minh' => 'min-height',
            'ctn_mt' => 'margin-top', 'ctn_mr' => 'margin-right', 'ctn_mb' => 'margin-bottom', 'ctn_ml' => 'margin-left',
            'ctn_pt' => 'padding-top', 'ctn_pr' => 'padding-right', 'ctn_pb' => 'padding-bottom', 'ctn_pl' => 'padding-left',
            'ctn_ovx' => 'overflow-x', 'ctn_ovy' => 'overflow-y',
        ];
        $out = [];
        foreach ($map as $k => $css) {
            $v = trim((string) ($p[$k] ?? ''));
            if ($v === '') { continue; }
            /* 基础消毒：CSS 值不得含分隔符/标签/表达式（既防注入，也覆盖 99.9% 合法写法） */
            $v = str_replace([';', '{', '}', '<', '>'], '', $v);
            $v = preg_replace('/expression\s*\(/i', '', $v);
            $v = trim((string) $v);
            if ($v !== '') { $out[] = $css . ':' . $v; }
        }
        return $out ? implode(';', $out) : '';
    }

    public static function render(string $type, array $p, string $value = ''): string
    {
        /* 🧬 DM-S6 · **本体三级下钻取数**（颜如栅 2026-09-14 · 承老路「这类可以定义选择本体树的节点-
           节点下的字段-字段下数组、json、table 类型的值」）
           ═══════════════════════════════════════════════════════════════════════════════
           ★★ 三级链路（实测数据支撑）：
             ① 本体节点 = `cat_category.category_code`
             ② 节点下字段 = `cat_field.field_code`（按 `category_code` 关联）
             ③ 字段值 = `cat_field.json_config`（按 `data_type` 解析）
           ★★ `cat_field.data_type` 实测分布：**text 5108 ｜ array 1724 ｜ json 168 ｜ enum 127 ｜ table 58**
              ⇒ **正是老路说的"数组、json、table"**（+ enum）；`json_config` 非空 **6421 行** 即取值来源。
           ★★ 口径：`ds_type='onto'` 且填了 `ds_node`(节点) + `ds_field`(字段) ⇒ **实时查 cat_field 取该字段的值**，
              按 data_type 归一为 `[[value,label],…]` 供 select/枚举使用。
           ★★ 合铁律：**实时查本体、不建新表、不缓存落库**；查不到 ⇒ 返回空（调用方退回既有机制 ⇒ 零回归）。
           ═══════════════════════════════════════════════════════════════════════════════ */
        $__dsOpts = null;
        if (($p['ds_type'] ?? '') === 'onto' && ($p['ds_node'] ?? '') !== '' && ($p['ds_field'] ?? '') !== '') {
            $__dsOpts = self::ontoFieldOptions((string) $p['ds_node'], (string) $p['ds_field']);
        } elseif (($p['ds_type'] ?? '') === 'json' && ($p['ds_ref'] ?? '') !== '') {
            $__dsOpts = self::jsonOptions((string) $p['ds_ref']);
        } elseif (($p['ds_type'] ?? '') === 'arr' && ($p['ds_ref'] ?? '') !== '') {
            $__dsOpts = self::tableFieldOptions((string) $p['ds_ref']);
        }
        if (is_array($__dsOpts) && $__dsOpts) { $p['options'] = $__dsOpts; $p['__ds_filled'] = 1; }
        $label = (string) ($p['label'] ?? '');
        $req = !empty($p['required']) ? ' required' : '';
        $ro = !empty($p['readonly']) ? ' readonly disabled' : '';
        $name = (string) ($p['name'] ?? '');
        $nm = $name !== '' ? ' name="' . $name . '"' : '';
        $id = (string) ($p['domId'] ?? ($p['id'] ?? ''));
        $idAttr = $id !== '' ? ' id="' . $id . '"' : '';
        $val = htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $ph = htmlspecialchars((string) ($p['placeholder'] ?? ''), ENT_QUOTES, 'UTF-8');
        /* 🏷 DM-S6 · 标签区宽度可设（颜如栅 2026-09-14 · 承老路「先把表单域这个能力学出来」第一步）
           ═══════════════════════════════════════════════════════════════════════════
           ★★ 学自大逻辑（只读侦察）：其「表单域」内部 = 【标签区】+【输入区】**两个独立区域各自设宽**
              —— 标签区是独立元素（实测 `width: calc(110px)`），输入区 `flex` 吃剩余
              ⇒ 这正是老路说的「**1 分宽度的 label 对应 2 分宽度的输入框**」的物理实现。
           ★★ 本处实现：`$p['labelWidth']` 支持三种写法，空则不输出（走 CSS 默认 80px ⇒ **零回归**）：
              · `110px`  ⇒ 固定像素（与大逻辑同构）
              · `25%`    ⇒ 百分比
              · `1/4`    ⇒ **分数**（我们的超越点：用 flex 基准 ⇒ 与 12 分栅格语义一致，同排天然对齐）
           ★★ 载体：`<label style="width:…;flex:0 0 …">`（**flex-shrink:0 必给** —— 否则内容挤压会让宽度失效）。 */
        $lw = trim((string) ($p['labelWidth'] ?? ''));
        $lwStyle = '';
        if ($lw !== '') {
            if (preg_match('#^(1/1|1/2|1/3|2/3|1/4|3/4)$#', $lw)) {
                $pc = ['1/1' => '100%', '1/2' => '50%', '1/3' => '33.3333%', '2/3' => '66.6667%', '1/4' => '25%', '3/4' => '75%'][$lw];
                $lwStyle = 'flex:0 0 ' . $pc . ';max-width:' . $pc . ';';
            } elseif (preg_match('#^\d+(\.\d+)?(px|%|em|rem)$#', $lw)) {
                $lwStyle = 'flex:0 0 ' . $lw . ';max-width:' . $lw . ';';
            }
        }
        /* 🏷 DM-S6 · **label 可隐藏**（颜如栅 2026-09-15 · 承老路「控件可以设置是否使用显示 label。
           有些地方不需要 label，比如**按钮**。还有部分文本输入也不需要，比如**合同模版的填报**等等」）
           ★ 键：`show_label` —— **缺省=显示**（零回归）；显式传 `0`/`'0'`/`false` ⇒ **不渲染 label**。
           ★ **单一开关点**：本处是全部控件分支共用 `$lbl` 的唯一来源 ⇒ 改这一处**覆盖所有控件类型**。
           ★ 同时把 `label` 置空（防下游（如 `field-label` 的 CSS 占位/量尺）误以为有标签）。 */
        $__showLabel = !(isset($p['show_label']) && ($p['show_label'] === 0 || $p['show_label'] === '0' || $p['show_label'] === false || $p['show_label'] === 'false'));
        if (!$__showLabel) { $label = ''; }
        $lbl = $label !== '' ? '<label class="field-label"' . ($lwStyle !== '' ? ' style="' . $lwStyle . '"' : '') . '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ($req ? ' <i style="color:var(--red-2)">*</i>' : '') . '</label>' : '';
        // 🎨 P0-1 可视化样式（属性面板配置 · 一源四渲全生效）+ 显示态 4 态
        $stl = '';
        $ff = (string) ($p['font_family'] ?? ''); if ($ff !== '') { $stl .= 'font-family:' . $ff . ';'; }
        $fs = (int) ($p['font_size'] ?? 0); if ($fs > 0) { $stl .= 'font-size:' . $fs . 'px;'; }
        $co = (string) ($p['color'] ?? ''); if ($co !== '' && $co !== '#2C2C2A' && $co !== '#000000') { $stl .= 'color:' . $co . ';'; }
        $al = (string) ($p['align'] ?? ''); if ($al !== '') { $stl .= 'text-align:' . $al . ';'; }
        $pd = (int) ($p['padding'] ?? 0); if ($pd > 0) { $stl .= 'padding:' . $pd . 'px;'; }
        $rd = (int) ($p['radius'] ?? 0); if ($rd > 0) { $stl .= 'border-radius:' . $rd . 'px;'; }
        $bg = (string) ($p['bg'] ?? ''); if ($bg !== '' && $bg !== 'var(--white)' && $bg !== 'var(--white)') { $stl .= 'background-color:' . $bg . ';'; }
        $bd = (string) ($p['border'] ?? ''); if ($bd !== '') { $stl .= 'border:' . $bd . ';'; }
        $rt = (int) ($p['rotate'] ?? 0); if ($rt !== 0) { $stl .= 'transform:rotate(' . $rt . 'deg);'; }
        /* 🔲 DM-S6 · 显示方式三态（颜如栅 2026-09-14 · 学自大逻辑「显示方式」= show / none / hidden）
           ═══════════════════════════════════════════════════════════════════════════
           ★★ 大逻辑原文（其属性面板 tooltip 实测）：
              「**show:正常显示，none:隐藏（消除），hidden:隐藏（占位）**」
           ★★ 我方既有实现（已完整，仅命名不同）：
              · `runtime`     ⇒ `.st-rt-hide` = `display:none!important`（**消除**）≡ 大逻辑 `none`
              · `placeholder` ⇒ `.st-ph-hide` = `visibility:hidden`（**占位**）≡ 大逻辑 `hidden`
           ★★ 本处：**补大逻辑命名别名**（`none`/`hidden`/`show` 直接可用）⇒ **两套口径都认，零回归**。 */
        $hm = (string) ($p['hidden_mode'] ?? '');
        if ($hm === 'none') { $hm = 'runtime'; } elseif ($hm === 'hidden') { $hm = 'placeholder'; } elseif ($hm === 'show') { $hm = ''; }
        $hmCls = $hm === 'runtime' ? ' st-rt-hide' : ($hm === 'placeholder' ? ' st-ph-hide' : '');
        $fld = '<div class="field' . $hmCls . '"' . ($stl !== '' ? ' style="' . $stl . '"' : '') . '>';

        /* ─── 🌳 分类树选择器（sync_source 以 cat: 开头 → 逐级展开点选，能点不录）─── */
        /* 🌳 DM-S6 本体树选择器（颜如栅 2026-09-14 · 老路「(A) 把树接进表单域」）：
           `type=onto_tree` ⇒ **复用同一条 `cat:` 通径**（不另写一套）；`ds_ref` 缺省时从控件属性取本体 domain。 */
        if ((string) ($p['type'] ?? '') === 'onto_tree') {
            $__ref = (string) ($p['ds_ref'] ?? '');
            if ($__ref !== '' && strpos((string) ($p['sync'] ?? ''), 'cat:') !== 0) { $p['sync'] = 'cat:' . $__ref . ':'; }
            elseif (strpos((string) ($p['sync'] ?? ''), 'cat:') !== 0) { $p['sync'] = 'cat::'; }
        }
        if (strpos((string) ($p['sync'] ?? ''), 'cat:') === 0) {
            $syncRaw = substr((string) $p['sync'], 4);
            /* ⚠️🔴 **修复 `strtok(): Both arguments must be provided`**（颜如栅 2026-09-15 · 老路报 PHP Warning）
               ----------------------------------------------------------------------------------
               ★ **原实现（脆弱）**：
                 `$dom = strtok($syncRaw, ':');`  ← 首次（带字符串）
                 `$root = strtok(':');`           ← 续接（**只传分隔符**，靠全局 token 状态）
               ★ **报错根因**：`strtok` 是**有状态**的 —— 只有"紧接在一次成功的首调之后"才能单参调用。
                 若首调**未成功初始化**（`$syncRaw` 为空串、或已被消费）⇒ 第二次单参调用
                 **被 PHP 当作"首次调用"** ⇒ 报 `Both arguments must be provided when starting tokenization`。
                 ⇒ 这是"链式 `strtok`"的**经典陷阱**：**行为依赖【上一次调用】，不确定、且会随输入变化**。
               ★ **正解：改用 `explode`**（**纯函数 · 无状态 · 结果确定**）：
                 `cat:<domain>:<root>` ⇒ 去掉 `cat:` 后按 `:` 切开，取 [0]/[1]；缺失则空串（**不报错**）。 */
            $__parts = explode(':', $syncRaw);
            $dom  = htmlspecialchars(trim((string) ($__parts[0] ?? '')), ENT_QUOTES);
            $root = htmlspecialchars(trim((string) ($__parts[1] ?? '')), ENT_QUOTES);
            $catArgs = "dom='" . $dom . "',root='" . $root . "'";
            return $fld . $lbl
                . '<div class="cat-pick" style="display:flex;gap:6px;align-items:center">'
                . "<input class=\"inp\" type=\"text\"{$idAttr}{$nm} value=\"{$val}\" placeholder=\"点击选择类别\" readonly onclick=\"openCatTree(this,{$catArgs})\" style=\"flex:1;cursor:pointer;background:var(--white)\">"
                . "<button type=\"button\" class=\"btn btn-g\" onclick=\"openCatTree(document.querySelector('input[name={$name}]'),{$catArgs})\" style=\"padding:6px 14px;font-size:12px;white-space:nowrap\">📂 选类别</button>"
                . '</div>'
                . '<div class="cat-echo" style="font-size:11.5px;color:var(--sub,#666);margin-top:3px;min-height:15px"></div>'
                . self::catPickerScript()
                . '</div>';
        }

        switch ($type) {
            case 'textarea':
                /* 🎤📌 DM-S3-R ③：textarea 亦产出 data-noai（与 select 同口径） */
                $noaiTa = !empty($p['noai']) ? ' data-noai="1"' : '';
                return $fld . $lbl . '<textarea class="inp" rows="' . (int) ($p['rows'] ?? 3) . '"' . $idAttr . $nm . $req . $ro . $noaiTa . '>' . $val . '</textarea></div>';
            /* ═══════════════════════════════════════════════════════════════════════
             * 🔴 DM-S6 两侧控件补齐（填无漏 2026-09-13 · captain 裁定"你主笔"）
             * ★★ 【本项为【反向搬移】】—— 依据 `B.10.5` 双轴：
             *    · **数据轴**：各库各活、不克隆数据（本项不涉数据）
             *    · **功能轴**：**方向由"谁有实现"定**（**母本通常领先，但不绝对**）
             *    ⇒ ★ **`richtext`/`markdown` 的实现【先在智味]**（`zhiwei/core/FormControls.php`
             *      L163 / L178）⇒ **故本项方向 = 【智味 → 策元】**（**与"母本→克隆"相反**）
             *      ⇒ ⚠️ **写明"反向"以防后人以为搞反了**（captain 令）
             *
             * 🔴 四链核查（captain 令"先核清再动手"· 本席实测 2026-09-13 21:35）：
             *   ① 目录 `all()`              ⇒ 🔴 无 ⇒ **本次补**
             *   ② `FormControls::render` 分支 ⇒ 🔴 无 ⇒ **本次补（关键）**
             *   ③ `form.php` 的 `case 'richtext'`（L871）⇒ ✅ 有，
             *      ★ 但它属【master 主数据模式】那条链（`switch ($f['ftype'])` · L792 ·
             *        上下文 = L100-102「字段来自 master_field_defs」），**不是 v2 路径**
             *      ⇒ ★★ **故 v2 路径下 `richtext` 【确实无实现】** ⇒ **"补登记"判断修正为"补实现"**
             *   ④ `FormLayout` 归一映射 ⇒ ✅ 有（`'richtext' => 'textarea'`）
             *   ＋ `master-render` 3 处 ✅ ｜ `form-designer` 高度类 ✅
             * ⇒ ★ **依赖已备**：`assets/js/rt-enhance.js`（策元有）｜`form.css` 的 `.rt-box/.rt-bar/.rt-editor`（11 处）
             * ═══════════════════════════════════════════════════════════════════════ */
            case 'richtext':
                /* 📄 富文本编辑器（工具栏 + contenteditable + hidden textarea 保存）
                   ★ 反向搬移自智味 `core/FormControls.php:163`（实现同源，非新造） */
                $rtRo = (!empty($p['readonly']) || !empty($p['disabled'])) ? ' contenteditable="false"' : '';
                $rt = $fld . $lbl . '<div class="rt-box" data-field="' . htmlspecialchars($name, ENT_QUOTES) . '">';
                $rt .= '<div class="rt-bar">';
                $rt .= '<span class="rt-b" data-cmd="bold" title="加粗"><b>B</b></span><span class="rt-b" data-cmd="italic" title="斜体"><i>I</i></span><span class="rt-b" data-cmd="underline" title="下划线"><u>U</u></span><span class="rt-b" data-cmd="strikeThrough" title="删除线"><s>S</s></span><span class="rt-sep"></span>';
                $rt .= '<span class="rt-b" data-block="h1">H1</span><span class="rt-b" data-block="h2">H2</span><span class="rt-b" data-block="h3">H3</span><span class="rt-b" data-block="p">正文</span><span class="rt-sep"></span>';
                $rt .= '<span class="rt-b" data-cmd="insertUnorderedList">• 列表</span><span class="rt-b" data-cmd="insertOrderedList">1. 列表</span><span class="rt-sep"></span>';
                $rt .= '<span class="rt-b" data-cmd="justifyLeft">左</span><span class="rt-b" data-cmd="justifyCenter">中</span><span class="rt-b" data-cmd="justifyRight">右</span><span class="rt-sep"></span>';
                $rt .= '<select class="rt-size" data-fn="fontsize" title="字号"><option value="">字号</option><option value="12">12</option><option value="14">14</option><option value="16">16</option><option value="18">18</option><option value="20">20</option><option value="24">24</option><option value="28">28</option></select><span class="rt-sep"></span>';
                $rt .= '<span class="rt-b" data-fn="table" title="插入表格">⊞ 表格</span><span class="rt-b" data-fn="link" title="链接">🔗 链接</span><span class="rt-b" data-fn="image" title="图片 URL">🖼 图片</span><span class="rt-b" data-fn="hr" title="分割线">─</span>';
                $rt .= '</div><div class="rt-editor" contenteditable="true"' . $rtRo . ' style="min-height:260px;width:100%;box-sizing:border-box">' . $value . '</div>';
                $rt .= '<textarea name="' . htmlspecialchars($name, ENT_QUOTES) . '" hidden>' . $val . '</textarea></div></div>';
                return $rt;
            case 'markdown':
                /* ⬇ Markdown 编辑器（挂载点 + hidden textarea）
                   ★ 反向搬移自智味 `core/FormControls.php:178` */
                $mdv = htmlspecialchars($value, ENT_QUOTES);
                return $fld . $lbl . '<div class="md-mount" data-field="' . htmlspecialchars($name, ENT_QUOTES) . '" data-value="' . $mdv . '"></div>'
                    . '<textarea name="' . htmlspecialchars($name, ENT_QUOTES) . '" class="md-hidden-ta" style="display:none">' . $mdv . '</textarea></div>';
            case 'select':
                $opts = (string) ($p['options_html'] ?? '');
                if ($opts === '') {
                    $opts = '<option value="">— 请选择 —</option>';
                    foreach ((array) ($p['options'] ?? []) as $o) {
                        $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                        $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                        $ot = is_array($o) ? (string) ($o['title'] ?? ($o['desc'] ?? '')) : '';
                        $otAttr = $ot !== '' ? ' title="' . htmlspecialchars($ot, ENT_QUOTES) . '"' : '';
                        $opts .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . ($ov === $value ? ' selected' : '') . $otAttr . '>' . htmlspecialchars($ol, ENT_QUOTES) . '</option>';
                    }
                }
                /* 🔖 DM-S3-R ④：产出 data-dict（枚举自成长闭环生产侧）
                   由来：消费侧 assets/js/ast-auto.js 读 `el.getAttribute('data-dict')`
                        以合并 dict_meta 已审批项（申请→审批→选项自动出现）。
                        改前 select 分支【不产出该属性】⇒ 闭环只断在【生产侧】。
                   口径：dict_key 非空才输出；为空⇒不输出（零回归）。
                   🔴 纯新增属性，不改结构、不动 options、不动任何既有行为。 */
                $dictAttr = '';
                $dkOut = (string) ($p['dict_key'] ?? ($p['dict'] ?? ''));
                if ($dkOut !== '') {
                    $dictAttr = ' data-dict="' . htmlspecialchars($dkOut, ENT_QUOTES, 'UTF-8') . '"';
                }
                /* 🎤📌 DM-S3-R ③：产出 data-noai（字段级 AI 辅助豁免口）
                   由来：消费侧 assets/js/ast-auto.js 读 `el.getAttribute('data-noai')==='1'`
                        即跳过该字段的 🎤📌 注入。设计器改前给不出该属性 ⇒ 关不掉。
                   口径：控件属性 noai==1 才输出（零回归：默认不输出）。 */
                $noaiAttr = !empty($p['noai']) ? ' data-noai="1"' : '';
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $req . $ro . $dictAttr . $noaiAttr . '>' . $opts . '</select></div>';
            case 'bool':
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $ro . '><option value="0"' . ($value !== '1' ? ' selected' : '') . '>否</option><option value="1"' . ($value === '1' ? ' selected' : '') . '>是</option></select></div>';
            case 'password':
            case 'email':
            case 'tel':
            case 'url':
            case 'number':
            case 'date':
            case 'datetime':
            case 'time':
            case 'week':
            case 'month':
            case 'search':
                $types = ['password' => 'password', 'email' => 'email', 'tel' => 'tel', 'url' => 'url', 'number' => 'number', 'date' => 'date', 'datetime' => 'datetime-local', 'time' => 'time', 'week' => 'week', 'month' => 'month', 'search' => 'search'];
                $extra = '';
                if ($type === 'number') {
                    if (isset($p['min']) && $p['min'] !== '') { $extra .= ' min="' . htmlspecialchars((string) $p['min'], ENT_QUOTES) . '"'; }
                    if (isset($p['max']) && $p['max'] !== '') { $extra .= ' max="' . htmlspecialchars((string) $p['max'], ENT_QUOTES) . '"'; }
                    if (isset($p['step']) && $p['step'] !== '') { $extra .= ' step="' . htmlspecialchars((string) $p['step'], ENT_QUOTES) . '"'; }
                }
                /* 🎤📌 DM-S3-R ③：文本类 input 亦产出 data-noai（与 select/textarea 同口径）
                   —— 覆盖 master-render.php:386 所注入 🎤📌 的 text/textarea 两类。 */
                $noaiInp = !empty($p['noai']) ? ' data-noai="1"' : '';
                return $fld . $lbl . '<input class="inp" type="' . $types[$type] . '"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . $extra . $noaiInp . '></div>';
            case 'rating':
                $stars = '';
                for ($i = 1; $i <= (int) ($p['max'] ?? 5); $i++) {
                    $stars .= '<span class="rt-star' . ($i <= (int) $value ? ' on' : '') . '" data-v="' . $i . '" style="cursor:pointer;font-size:16px;color:' . ($i <= (int) $value ? '#EF9F27' : '#D3D1C7') . '">★</span>';
                }
                return $fld . $lbl . '<div class="rt-box"' . $idAttr . $nm . '>' . $stars . '</div></div>';
            case 'slider':
                return $fld . $lbl . '<input class="inp" type="range"' . $idAttr . $nm . ' min="' . (int) ($p['min'] ?? 0) . '" max="' . (int) ($p['max'] ?? 100) . '" step="' . (int) ($p['step'] ?? 1) . '" value="' . $val . '"></div>';
            case 'label':
                return $fld . '<div class="kv"' . $idAttr . '><span class="k">' . htmlspecialchars($label, ENT_QUOTES) . '</span><span class="v">' . htmlspecialchars((string) ($p['text'] ?? $value), ENT_QUOTES) . '</span></div></div>';
            case 'divider':
                return $fld . '<hr class="f-divider"' . $idAttr . ' style="border:none;border-top:1px solid var(--line,var(--cream-2));margin:8px 0"></div>';
            case 'note':
                return $fld . '<div class="f-note"' . $idAttr . ' style="font-size:12px;color:var(--sub,var(--gray-3));padding:6px 10px;background:#F5F3EE;border-radius:6px">' . htmlspecialchars((string) ($p['text'] ?? ''), ENT_QUOTES) . '</div></div>';
            /* 🔘 DM-S6 · 按钮控件渲染（颜如栅 2026-09-14 · 老路选 (d)）
               ★ 真实 `<button>`（**禁伪元素** —— 见 #1001）；`type=button`（**默认不提交** ⇒ 由 `btn_action` 决定行为）
               ★ `data-btn-act` / `data-cid` 供脚本与事件绑定定位；`btn_script` 由运行期统一注入（见 form.php 的按钮事件绑定器）
               ★ 样式走令牌（禁裸 hex）：primary=品牌色 ｜ plain=描边 ｜ danger=红 */
            case 'button': {
                $__bStyle = (string) ($p['btn_style'] ?? 'primary');
                $__bAct   = (string) ($p['btn_action'] ?? 'script');
                $__bCss = [
                    'primary' => 'background:var(--brand,var(--brand2));color:var(--white);border:none',
                    'plain'   => 'background:var(--white);color:var(--brand2);border:1px solid var(--brand,var(--line-2))',
                    'danger'  => 'background:var(--red-2);color:var(--white);border:none',
                ][$__bStyle] ?? 'background:var(--brand,var(--brand2));color:var(--white);border:none';
                return $fld . '<button type="button" class="fd-btn-run"' . $idAttr
                    . ($nm !== '' ? $nm : '')
                    . ' data-btn-act="' . htmlspecialchars($__bAct, ENT_QUOTES) . '"'
                    . ' data-cid="' . htmlspecialchars((string) ($p['__cid'] ?? ''), ENT_QUOTES) . '"'
                    . ' style="' . $__bCss . ';padding:7px 18px;border-radius:8px;font-size:12.5px;cursor:pointer">'
                    . htmlspecialchars((string) ($p['text'] ?? ($p['label'] ?? '按钮')), ENT_QUOTES) . '</button></div>';
            }
            case 'file':
                return $fld . $lbl . '<input class="inp" type="file"' . $idAttr . $nm . ((string) ($p['accept'] ?? '') !== '' ? ' accept="' . htmlspecialchars((string) $p['accept'], ENT_QUOTES) . '"' : '') . $req . '></div>';
            case 'image':
                return $fld . $lbl . '<input class="inp" type="file" accept="image/*"' . $idAttr . $nm . $req . '></div>';
            case 'cascade':
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $req . $ro . '><option value="">— 级联选择 —</option></select></div>';
            case 'qrcode':
                $qrText = (string) ($p['text'] ?? '');
                return $fld . $lbl . '<div class="f-qrcode"' . $idAttr . ' data-qrtext="' . htmlspecialchars($qrText, ENT_QUOTES) . '" style="display:inline-block"></div></div>';
            case 'reference':
                $rt = (string) ($p['ref_type'] ?? 'form');
                $rs = (string) ($p['ref_source'] ?? '');
                $vals = htmlspecialchars((string) $value, ENT_QUOTES);
                $lbl2 = $label !== '' ? '<label class="field-label">' . htmlspecialchars($label, ENT_QUOTES) . '</label>' : '';
                return $fld . $lbl2
                    . '<div class="f-ref" data-rt="' . $rt . '" data-rs="' . htmlspecialchars($rs, ENT_QUOTES) . '" data-multi="' . (!empty($p['multi']) ? '1' : '0') . '"'
                    . ' data-name="' . htmlspecialchars((string) ($p['name'] ?? ''), ENT_QUOTES) . '"'
                    . (!empty($p['readonly']) ? ' data-ro="1"' : '') . '>'
                    . '<input type="hidden" name="' . htmlspecialchars((string) ($p['name'] ?? ''), ENT_QUOTES) . '" value="' . $vals . '">'
                    . '<div class="ref-cards"></div>'
                    . '<button type="button" class="btn btn-g ref-add" style="font-size:11px;padding:4px 10px">＋ 添加引用</button>'
                    . '</div></div>';
            case 'subtable':
                $cols = (array) ($p['columns'] ?? []);
                $wH = max(0, (int) ($p['row_height'] ?? 30)); // 行高 px（默认 30px，老路定版）
                $trH = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
                /* 🧮 DM-S6 子表第一批（颜如栅 2026-09-14 · 学自大逻辑「回车键行为/允许行复制/冻结列数/斑马线」）
                   ⚠️ 本组变量【必须在 `$th` 循环之前定义】—— 首版误放在其后 ⇒ `Undefined variable $__freeze`（实测踩到）。
                   · `data-enter`：回车行为 right（默认·当前列向右切换）/ down / none
                   · `data-allow-copy`：序号列可点复制到下一行
                   · `data-freeze`：左起前 N 列冻结（含序号列）
                   · `data-zebra`：斑马线 0/1
                   · `enter_behavior` 等由控件属性给出，缺省为推荐值 ⇒ 零回归 */
                $__enter = (string) ($p['enter_behavior'] ?? 'right');
                if (!in_array($__enter, ['right', 'down', 'none'], true)) { $__enter = 'right'; }
                $__freeze = max(0, (int) ($p['freeze_cols'] ?? 0));
                $__zebra = (int) ($p['zebra'] ?? 1) ? 1 : 0;
                $__allowCopy = (int) ($p['allow_copy'] ?? 1) ? 1 : 0;
                $__fzCls = $__freeze > 0 ? ' st-freeze' : '';
                $__stAttrs = ' data-enter="' . $__enter . '" data-allow-copy="' . $__allowCopy . '"'
                    . ' data-freeze="' . $__freeze . '" data-zebra="' . $__zebra . '"';
                /* 🌳 DM-S6 子表第三批 · **树形挂载**（颜如栅 2026-09-14 · 学自大逻辑「子表编辑器」原文）：
                   · 「关联字段名：根据此字段名的值，将数据行作为叶子节点挂载到对应 ID 值的树节点下」
                   · 「节点数据名：子表中根据此字段名的值，作为叶子节点的文本挂载到树中」
                   · 「挂接树：开启此选项将数据行挂载到树结构上，必须先设置关联字段名与节点数据名」
                   ⇒ 本处输出协议属性，由前端把行渲染进既有树容器（无树容器时降级为普通表格 ⇒ 零回归）。 */
                $__tree = (int) ($p['tree_mount'] ?? 0) ? 1 : 0;
                $__treeBy = (string) ($p['tree_by'] ?? '');
                $__treeText = (string) ($p['tree_text'] ?? '');
                if ($__tree && ($__treeBy === '' || $__treeText === '')) { $__tree = 0; }   /* 大逻辑口径：两者必填才算挂接 */
                if ($__tree) {
                    $__stAttrs .= ' data-tree-mount="1" data-tree-by="' . htmlspecialchars($__treeBy, ENT_QUOTES) . '"'
                        . ' data-tree-text="' . htmlspecialchars($__treeText, ENT_QUOTES) . '"'
                        . ' data-tree-domain="' . htmlspecialchars((string) ($p['tree_domain'] ?? ''), ENT_QUOTES) . '"';
                }
                /* ④ 冻结列：N>0 ⇒ 表格加 `st-freeze`，其前 N 列标 `st-fz`（含序号列，序号列恒 sticky） */
                $__fzIdx = 0;
                $th = '<th class="st-no"' . $trH . '>#</th>';
                foreach ($cols as $c) {
                    $cw = max(0, (int) ($c['width'] ?? 0));
                    $__fzIdx++;
                    $__fz = ($__freeze > 0 && $__fzIdx <= $__freeze) ? ' st-fz' : '';
                    $th .= '<th class="' . trim($__fz) . '"' . ($cw > 0 ? ' style="min-width:' . $cw . 'px"' : '') . '>' . htmlspecialchars((string) ($c['label'] ?? ''), ENT_QUOTES) . (!empty($c['required']) ? ' <b style="color:var(--red-2)">*</b>' : '') . '</th>';
                }
                $th .= '<th class="st-op"' . $trH . '>操作</th>';
                $tbl = (string) ($p['table'] ?? '');
                $tblAttr = $tbl !== '' ? ' data-table="' . htmlspecialchars($tbl, ENT_QUOTES) . '"' : '';
                $sk = (string) ($p['name'] ?? '');
                // 行数据（value = JSON 行数组）
                $rows = $value !== '' ? (json_decode($value, true) ?: []) : [];
                /* 🧮 初始行数（大逻辑「初始行数：无数据时空行数量」；缺省 1 ⇒ 零回归） */
                $__init = max(1, (int) ($p['init_rows'] ?? 1));
                if (!$rows) { $rows = array_fill(0, $__init, []); }
                elseif (count($rows) < $__init) { $rows = array_merge($rows, array_fill(0, $__init - count($rows), [])); }
                $colCount = count($cols) + 2;
                $rowsHtml = '';
                foreach ($rows as $ri => $row) {
                    $rowsHtml .= self::subRow($sk, $ri, is_array($row) ? $row : [], $cols, $p);
                }
                // 🧮 汇总列（S2/S3）：sum 列清单 + 计算列 data-expr + 汇总位置
                $sumCols = [];
                foreach ($cols as $c) { if (!empty($c['sum'])) { $sumCols[] = (string) ($c['name'] ?? ''); } }
                $sumPos = (string) ($p['sum_pos'] ?? 'bottom');
                $sumSpans = '';
                foreach ($cols as $c) {
                    if (!empty($c['sum'])) {
                        $sumSpans .= '<span>' . htmlspecialchars((string) ($c['label'] ?? ''), ENT_QUOTES) . '：<b class="st-sum" data-sum="' . htmlspecialchars((string) ($c['name'] ?? ''), ENT_QUOTES) . '">0</b></span>';
                    }
                }
                // top 汇总行（表头下）
                $topSumRow = '';
                if ($sumPos === 'top' && $sumCols) {
                    $tds2 = '<td class="st-no"></td>';
                    foreach ($cols as $c) {
                        $fk = (string) ($c['name'] ?? '');
                        if ($fk !== '' && !empty($c['sum'])) { $tds2 .= '<td><b class="st-sum st-sum-top" data-sum="' . htmlspecialchars($fk, ENT_QUOTES) . '">0</b></td>'; }
                        else { $tds2 .= '<td></td>'; }
                    }
                $topSumRow = '<tr class="st-sumrow-top" style="background:#FAEEDA;font-size:12px;color:var(--amber);font-weight:500">' . $tds2 . '<td class="st-op"></td></tr>';
                }
                // 📐 显示模式：max_height>0 → 超高滚动（显式配置才滚动，默认 0 完全展开）；page_size>0 → 分页显示（行数多不拉长表格）
                $mh = (int) ($p['max_height'] ?? 0);
                $pgSize = (int) ($p['page_size'] ?? 0);
                $inner = '<table class="subtable' . $__fzCls . '"' . $tblAttr . $__stAttrs . ' style="width:100%;border-collapse:collapse;font-size:12px">'
                    . '<thead><tr>' . $th . '</tr></thead>'
                    . $topSumRow
                    . '<tbody class="st-body" data-sub="' . htmlspecialchars($sk, ENT_QUOTES) . '">' . $rowsHtml . '</tbody>'
                    . '<tfoot class="st-foot"><tr><td colspan="' . $colCount . '" style="padding:8px 10px">'
                    . '<button type="button" class="st-add" onclick="addRow(this)">＋ 添加行</button>'
                    . SmartEntry::renderSubImport()
                    . '<span class="st-sums">' . $sumSpans . '</span></td></tr></tfoot></table>';
                if ($mh > 0) {
                    $inner = '<div class="sub-scroll" style="max-height:' . $mh . 'px">' . $inner . '</div>';
                } else {
                    /* 📐 默认纵向完全展开 + 横向滚动（列宽超出时左右滑动，页面高度随子表行数自适应增长） */
                    $inner = '<div class="sub-x" style="overflow-x:auto;overflow-y:visible">' . $inner . '</div>';
                }
                $pgBar = '';
                if ($pgSize > 0) {
                    $tot = count($rows);
                    $pages = max(1, (int) ceil($tot / max(1, $pgSize)));
                    $pgBar = '<div class="st-pagebar">'
                        . '<button type="button" class="st-pg-btn st-pg-prev" onclick="stPage(this,-1)"' . ($pages <= 1 ? ' disabled' : '') . '>‹ 上一页</button>'
                        . '<span class="st-pg-info">第 <b class="st-pg-cur">1</b> / <b class="st-pg-tot">' . $pages . '</b> 页 · 共 <b class="st-pg-rows">' . $tot . '</b> 行</span>'
                        . '<button type="button" class="st-pg-btn st-pg-next" onclick="stPage(this,1)"' . ($pages <= 1 ? ' disabled' : '') . '>下一页 ›</button>'
                        . '</div>';
                }
                $maxRows = max(0, (int) ($p['max_rows'] ?? 500));
                /* 列清单（子表导入用：data-cols JSON） */
                $subColsJson = json_encode(array_values(array_map(fn ($c) => ['name' => (string) ($c['name'] ?? ''), 'label' => (string) ($c['label'] ?? ($c['name'] ?? ''))], $cols)), JSON_UNESCAPED_UNICODE);
                return $fld . $lbl
                    . '<div class="subcard" data-sub="' . htmlspecialchars($sk, ENT_QUOTES) . '"'
                    . ' data-cols="' . htmlspecialchars($subColsJson, ENT_QUOTES) . '"'
                    . ($pgSize > 0 ? ' data-pg-size="' . $pgSize . '"' : '')
                    . ($sumCols ? ' data-sums="' . htmlspecialchars(implode(',', $sumCols), ENT_QUOTES) . '"' : '')
                    . ($sumPos !== 'bottom' ? ' data-sum-pos="' . htmlspecialchars($sumPos, ENT_QUOTES) . '"' : '')
                    . ($maxRows > 0 ? ' data-max-rows="' . $maxRows . '"' : '') . '>'
                    /* 🌳 树形容器宿主（仅挂接开启时输出；由前端 stTreeMount 拉本体树填充 ⇒ 未开/失败均无痕） */
                    . ($__tree ? '<div class="st-tree" data-domain="' . htmlspecialchars((string) ($p['tree_domain'] ?? ''), ENT_QUOTES) . '"></div>' : '')
                    . $inner . $pgBar
                    . '</div></div>';
            case 'text':
            default:
                /* 🎤📌 DM-S3-R ③：文本类【真实渲染分支】产出 data-noai
                   ⚠️ 实测教训：entry 路径的 text 走的是【本 case】（不是上面的
                      password/email/... 合流分支）⇒ 改错分支会导致"库里配了、产物没有"。
                      故此处必须与 select/textarea 同口径输出。 */
                $noaiText = !empty($p['noai']) ? ' data-noai="1"' : '';
                return $fld . $lbl . '<input class="inp" type="text"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . $noaiText . '></div>';
            /* ─── P0-2 新增 12 控件 ─── */
            case 'password':
                return $fld . $lbl . '<input class="inp" type="password"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . '></div>';
            case 'color':
                $cv = (string) ($p['value'] ?? 'var(--success)');
                $cur = $value !== '' ? $value : $cv;
                return $fld . $lbl . '<input type="color"' . $idAttr . $nm . ' value="' . htmlspecialchars($cur, ENT_QUOTES) . '" style="width:52px;height:32px;border:1px solid #E0E0DC;border-radius:7px;padding:2px;cursor:pointer"' . $req . $ro . '></div>';
            case 'time':
                return $fld . $lbl . '<input class="inp" type="time"' . $idAttr . $nm . ' value="' . $val . '"' . $req . $ro . '></div>';
            case 'autocomplete':
                $dlId = $id !== '' ? $id . '_dl' : 'dl_' . md5($name . mt_rand());
                $opts = '';
                foreach ((array) ($p['options'] ?? []) as $o) { $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o; if ($ov !== '') { $opts .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '">'; } }
                return $fld . $lbl . '<input class="inp" list="' . $dlId . '"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . '><datalist id="' . $dlId . '">' . $opts . '</datalist></div>';
            case 'multi_select':
                $vals = $value !== '' ? array_map('trim', explode(',', (string) $value)) : [];
                $ms = '';
                foreach ((array) ($p['options'] ?? []) as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $ms .= '<label class="f-chk" style="display:inline-flex;align-items:center;gap:5px;margin:3px 10px 3px 0;cursor:pointer;font-size:13px"><input type="checkbox" name="_m[' . htmlspecialchars($name, ENT_QUOTES) . '][]" value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . (in_array($ov, $vals, true) ? ' checked' : '') . $ro . ' style="accent-color:var(--success)"> ' . htmlspecialchars($ol, ENT_QUOTES) . '</label>';
                }
                return $fld . '<div class="f-multi">' . $ms . '</div></div>';
            case 'segment':
                $sg = '';
                $si = 0;
                foreach ((array) ($p['options'] ?? []) as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $sel = ($value !== '' && $value === $ov) || ($value === '' && $si === 0) ? ' on' : '';
                    $sg .= '<span class="f-seg-item' . $sel . '" data-v="' . htmlspecialchars($ov, ENT_QUOTES) . '" onclick="segPick(this)">' . htmlspecialchars($ol, ENT_QUOTES) . '</span>';
                    $si++;
                }
                return $fld . '<div class="f-seg"' . $idAttr . '>' . $sg . '<input type="hidden" name="_m[' . htmlspecialchars($name, ENT_QUOTES) . ']" value="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"></div></div>';
            case 'tree':
                $tr = '';
                foreach ((array) ($p['options'] ?? []) as $o) {
                    if (is_array($o) && !empty($o['children'])) {
                        $tr .= '<optgroup label="' . htmlspecialchars((string) ($o['label'] ?? ''), ENT_QUOTES) . '">';
                        foreach ((array) $o['children'] as $c) {
                            $cv2 = is_array($c) ? (string) ($c['value'] ?? '') : (string) $c;
                            $cl2 = is_array($c) ? (string) ($c['label'] ?? $cv2) : $cv2;
                            $tr .= '<option value="' . htmlspecialchars($cv2, ENT_QUOTES) . '"' . ($cv2 === $value ? ' selected' : '') . '>' . htmlspecialchars($cl2, ENT_QUOTES) . '</option>';
                        }
                        $tr .= '</optgroup>';
                    } else {
                        $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                        $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                        $tr .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . ($ov === $value ? ' selected' : '') . '>' . htmlspecialchars($ol, ENT_QUOTES) . '</option>';
                    }
                }
                return $fld . $lbl . '<select class="sel"' . $idAttr . $nm . $req . $ro . '><option value="">— 请选择 —</option>' . $tr . '</select></div>';
            case 'group':
                return $fld . '<fieldset class="f-group"><legend>' . htmlspecialchars((string) ($p['label'] ?? ''), ENT_QUOTES) . '</legend></fieldset></div>';
            /* 🔴 DM-S6-分区（颜如栅 2026-09-14）：运行期渲染 = 分区外壳 `fieldset.f-section + legend`
             * ★ 与 form-designer 的 `case 'section'` 同构（画布所见 = 运行所得，单一事实源）
             * ★ 标题取 `title`（非 label）；**标题留空 ⇒ 不渲染 legend**（与 FormLayout 空标题口径一致） */
            case 'section':
                /* 🔴 DM-S6 甲档·第3批（颜如栅 2026-09-14）· 分区级：显示/隐藏 + 标题 + 宽/高
                 * ★ hidden=1 ⇒ **整段不渲染**（数据保留，仅不出现在运行页）；
                 * ★ 标题留空 ⇒ 不渲染 legend（与 FormLayout 空标题口径一致）；
                 * ★ width/height ⇒ 内联到 fieldset（留空则不输出 ⇒ 零回归）。 */
                if (!empty($p['hidden'])) { return ''; }
                $sT = trim((string) ($p['title'] ?? ''));
                $sSt = [];
                if (trim((string) ($p['width'] ?? '')) !== '')  { $sSt[] = 'width:' . trim((string) $p['width']); }
                if (trim((string) ($p['height'] ?? '')) !== '') { $sSt[] = 'min-height:' . trim((string) $p['height']); }
                return $fld . '<fieldset class="f-section"' . ($sSt ? ' style="' . implode(';', $sSt) . '"' : '') . '>'
                    . ($sT !== '' ? '<legend>' . htmlspecialchars($sT, ENT_QUOTES) . '</legend>' : '')
                    . '</fieldset></div>';
            case 'card':
                return $fld . '<div class="f-card"><div class="fc-head">' . htmlspecialchars((string) ($p['title'] ?? ''), ENT_QUOTES) . '</div><div class="fc-body"></div></div></div>';
            case 'collapse':
                return $fld . '<details class="f-collapse"' . $idAttr . '><summary>' . htmlspecialchars((string) ($p['title'] ?? ''), ENT_QUOTES) . '</summary><div class="fc-body"></div></details></div>';
            case 'tabs':
                $tabs = (array) ($p['tabs'] ?? ['页签一', '页签二']);
                $th2 = ''; $tb = '';
                foreach ($tabs as $ti => $tn) {
                    $th2 .= '<span class="ft-tab' . ($ti === 0 ? ' on' : '') . '" onclick="fTabPick(this)">' . htmlspecialchars((string) $tn, ENT_QUOTES) . '</span>';
                    $tb .= '<div class="ft-pane' . ($ti === 0 ? ' on' : '') . '"></div>';
                }
                return $fld . '<div class="f-tabs"' . $idAttr . '><div class="ft-head">' . $th2 . '</div><div class="ft-body">' . $tb . '</div></div></div>';
            case 'steps':
                $st = '';
                foreach ((array) ($p['steps'] ?? []) as $i2 => $s2) {
                    $st .= '<span class="f-step' . ($i2 === 0 ? ' done' : '') . '"><i>' . ($i2 + 1) . '</i>' . htmlspecialchars((string) $s2, ENT_QUOTES) . '</span>';
                }
                return $fld . '<div class="f-steps">' . $st . '</div></div>';
            case 'progress':
                $pct = max(0, min(100, (int) ($p['percent'] ?? 60)));
                return $fld . '<div class="f-progress"><div class="fp-bar"><div style="width:' . $pct . '%"></div></div><span class="fp-txt">' . $pct . '%</span></div></div>';
            case 'icon':
                return $fld . '<span class="f-icon">' . htmlspecialchars((string) ($p['icon_name'] ?? '⭐'), ENT_QUOTES) . '</span></div>';
            /* ─── 第二批 9 控件：布局容器 5 + 业务 2 + 扩展 2 ─── */
            case 'col':
                /* 📐 DM-S6 行/列容器「布局样式」（颜如栅 2026-09-14 · 学自大逻辑「排版方式/水平对齐/垂直对齐」）
                   大逻辑口径：行容器与列容器是**同一容器**，靠「排版方式」四态切换（含反排 右到左/从下到上）。
                   缺省 ⇒ 不输出内联 ⇒ 走既有 CSS（**零回归**）。 */
                $__st = self::layoutStyleFrom($p, 'col');
                /* 🧊 DM-S6 · 容器**纯 div 化**（颜如栅 2026-09-14 · 承老路「容器就是纯容器…
                   这些容器就是纯 div，只是 style 不一样…方方正正，不带无关的样式。无限嵌套」）
                   ⇒ **去掉 `f-col-hint` 提示文字**（那是无关内容）⇒ 只留纯 div + 布局 style。 */
                /* 📏 CSS 布局属性（尺寸/边距/溢出）—— 运行期同步（与设计器同键同值 ⇒ 一源四渲） */
                $__css = self::ctnCssFrom($p);
                if ($__css !== '') {
                    /* 与 `$__st`（排版/对齐）合并为一个 style 属性 */
                    if ($__st === '') { $__st = ' style="' . htmlspecialchars($__css, ENT_QUOTES) . '"'; }
                    else { $__st = ' style="' . htmlspecialchars(trim(preg_replace('/^ style="|"$/', '', $__st) . ';' . $__css, ' ;'), ENT_QUOTES) . '"'; }
                }
                return $fld . '<div class="f-col"' . $idAttr . $__st . '></div></div>';
            case 'grid_cell':
                /* 🔴 DM-S6-L07 步骤1 · **格实体**（填无漏 · captain 裁定「方案A」+ 三条护栏）
                 * ---------------------------------------------------------------------------
                 * `grid_cell` = **结构实体，不是用户控件**（见 all() 里 `'grid_cell'` 注册处的完整说明）。
                 * 它存在的唯一理由：**让"格锚点"通过 `FormLayout::validate()` 的
                 *   「锚点 ⇔ 控件定义」双向硬约束**（L341/L344）。
                 * ⇒ ★ **渲染为【空】**（不产出任何可见 UI）
                 *   ⇒ **格内是否"有东西"，由【用户放进格里的子控件】决定**，不由 `grid_cell` 决定
                 * ⚠️ 故本 case 返回空串 —— 它【只做锚点占位】，不做展示。
                 * ⚠️ **护栏②**：**统计"控件数"时须排除本类型**（见 `countUserCtl()`）
                 * ═══════════════════════════════════════════════════════════════════════ */
                return '';
            case 'table_grid':
                /* ═══════════════════════════════════════════════════════════════
                 * 🔴 DM-S6-L07 步骤0（填无漏 2026-09-13 · captain 裁定① 批准）
                 * -----------------------------------------------------------------
                 * 🔴 改前（缺陷）：本分支产物 = **硬编码「栏一/栏二/栏三/栏四」、
                 *    【0 个格锚点】** ⇒ 与【设计器侧】不一致：
                 *      设计器（form-designer.php L528）：
                 *        `<td class="f-tcell">` + **selfAnchor**（`data-ctl="<cid>"`）
                 *        + **slot(cid+'_0'…)`** ⇒ **可放子控件**
                 *      ⇒ ★★ **用户在设计器里往表格格放控件 ⇒ 运行期【1 个渲染不出】**
                 *
                 * ★ 步骤0 = **拉齐两路径**：
                 *   ① 运行期【每格产出格锚点】⇒ `.f-tcell` 内放 `data-ctl` 锚点占位
                 *   ② **格数 = rows × cols**（默认 2×2 = 4 格，与设计器一致）
                 *   ③ 容器自身锚点由 `$idAttr`（`data-ctl="<cid>"`）承载 ⇒ 不动
                 *
                 * ★ 格锚点命名（承 L07-3「格须成为锚点级实体」）：
                 *   `<cid>_r<行>_c<列>`（**行/列从 0 起**）
                 *
                 * ⚠️ **【已更正 · 2026-09-14 03:20 · 承触感通实测报出】** —— 原注释写：
                 *   「设计器侧仍用 `_0.._3` 线性序号 ⇒ ★ 两侧【尚未逐字统一】，
                 *     **步骤1 将统一为 `_r{r}_c{c}`**（本步骤只补"有锚点"这件事）」
                 *   ⇒ ★★ **该句是【步骤 0 当时】写的，现【已不成立】** ——
                 *     **触感通实测：设计器侧 `form-designer.php` L800/L808 【仍就是 `_r{r}_c{c}`】**：
                 *       L800 `tgCellAnchor(r,c)` ⇒ `data-ctl="<cid>_r{r}_c{c}"`
                 *       L808 `tgCellAnchor(tr,tc) + slot(cid2 + '_r' + tr + '_c' + tc)`
                 *     ⇒ ★★ **即【格锚点与 slot 名用的是同一个命名式】** ✅
                 *     ＋ ★ **本席运行期实测（新建 2×2）**：锚点名与 slot 名 **四对逐字一致**：
                 *       `c_tgj20_r0_c0` / `_r0_c1` / `_r1_c0` / `_r1_c1`（**两侧全同**）✅
                 *   ⇒ ★★ **结论：两侧【逐字统一 · 已达成】**（**不再有"线性序号"那回事**）
                 *   ⇒ 📌 **教训**：**注释里的【未来时】（"将/待"）会过期** ⇒
                 *      **凡是写"将要做 X"的注释，做完后【须回头改】** —— 否则后人读到时
                 *      **会把"已完成的计划"当成"尚未做的缺陷"**（**本次即被触感通读到、差点让他重复排期**）
                 *
                 * ⚠️ 零回归：**格数与 class 串【逐字保持】**（`f-tgrid` / `f-tcell` 不变）
                 *    ⇒ 只把格内**占位文本**换成**锚点**（原文案"栏N"是**占位符，非真值**）
                 * ═══════════════════════════════════════════════════════════════ */
                $tgCols = max(1, (int) ($p['cols'] ?? 2));
                $tgRows = max(1, (int) ($p['rows'] ?? 2));
                $tgCells = '';
                for ($tr = 0; $tr < $tgRows; $tr++) {
                    $tgCells .= '<tr>';
                    for ($tc = 0; $tc < $tgCols; $tc++) {
                        /* ★ 格锚点：`<span data-ctl="<cid>_r{r}_c{c}">`（占位 · 运行期由此承载子控件） */
                        $cellId = $id !== '' ? ($id . '_r' . $tr . '_c' . $tc) : ('tgc_' . substr(md5($name . $tr . $tc), 0, 6));
                        $tgCells .= '<td class="f-tcell"><span class="f-tcell-anchor" data-ctl="'
                            . htmlspecialchars($cellId, ENT_QUOTES) . '"></span></td>';
                    }
                    $tgCells .= '</tr>';
                }
                return $fld . '<table class="f-tgrid"' . $idAttr . '>' . $tgCells . '</table></div>';
            case 'split_lr':
            case 'split_tb':
                /* 📐 DM-S6 · 分栏容器**真容器化**（颜如栅 2026-09-14 · 承老路「继续」学大逻辑布局容器）
                   ★ 学自大逻辑：其「左右分栏/上下分栏」是**真容器**（可装子控件），非静态占位。
                   ★ 我方改前：仅渲染「左栏/右栏」**死文字** + **无 CSS** ⇒ 拖入的子控件落不进去。
                   ★ 本处：两 pane 各带 `data-pane`（子锚点注入后落进各自 pane）＋ 比例类（**12 分制**）。
                   ★ 兼容：`split_ratio` 缺省 = 1:1（`ratio-6-6`）⇒ 视觉与旧版一致（旧版是 flex:1 各半） */
                $__isLR = ($type === 'split_lr');
                $__ratio = (string) ($p['split_ratio'] ?? '');
                $__rMap = ['1:1' => '6-6', '1:2' => '4-8', '2:1' => '8-4', '1:3' => '3-9', '3:1' => '9-3'];
                $__rCls = isset($__rMap[$__ratio]) ? ' ratio-' . $__rMap[$__ratio] : ' ratio-6-6';
                $__paneL = $__isLR ? '左栏' : '上栏';
                $__paneR = $__isLR ? '右栏' : '下栏';
                /* 🧊 分栏也**纯 div 化**：去掉 `f-pane-h` 标题文字（"左栏/右栏"）—— 容器只是排版手段，不带无关内容 */
                return $fld . '<div class="' . ($__isLR ? 'f-split-lr' : 'f-split-tb') . $__rCls . '"' . $idAttr . '>'
                    . '<div class="f-split-pane" data-pane="0"></div>'
                    . '<div class="f-split-pane" data-pane="1"></div>'
                    . '</div></div>';
            case 'print_area':
                return $fld . '<div class="f-print-area"' . $idAttr . '>🖨 打印容器 · 区域内内容随单据打印</div></div>';
            case 'user_pick':
                $upId = $id !== '' ? $id : 'up_' . substr(md5($name . mt_rand()), 0, 8);
                return $fld . '<span class="f-upick"' . $idAttr . ' style="display:flex;gap:6px;align-items:center"><input class="inp" list="' . $upId . '_dl" placeholder="输入用户名 / 点选" value="' . $val . '"' . $req . $ro . '><button type="button" class="btn btn-sm" onclick="userPick(this)" style="white-space:nowrap;flex-shrink:0">👤 选人</button><datalist id="' . $upId . '_dl"></datalist></span></div>';
            case 'hidden_data':
                return '<div class="f-hidden"' . $idAttr . '>🕶 隐藏数据域' . ($label !== '' ? '（' . htmlspecialchars($label, ENT_QUOTES) . '）' : '') . '<input type="hidden"' . $nm . ' value="' . $val . '"></div>';
            case 'barcode':
                $bt = (string) ($p['text'] ?? $value);
                return $fld . '<div class="f-barcode"' . $idAttr . ' data-bctext="' . htmlspecialchars($bt, ENT_QUOTES) . '"><canvas width="260" height="52"></canvas><div class="f-bc-txt">' . htmlspecialchars($bt, ENT_QUOTES) . '</div></div></div>';
            case 'signature':
                $sgId = $id !== '' ? $id : 'sig_' . substr(md5($name . mt_rand()), 0, 8);
                return $fld . '<div class="f-sign"' . $idAttr . '><canvas width="460" height="150"></canvas><input type="hidden"' . $nm . ' value="' . $val . '"><div class="fs-tools"><button type="button" class="btn btn-sm" onclick="sigClear(this)">🧹 清空</button><span class="fs-tip">鼠标/手指书写签名</span></div></div></div>';
            /* ─── 第二批 8 控件：弹窗 2 + 业务 4 + 扩展 2 ─── */
            case 'dialog':
                $dlgId = $id !== '' ? $id : 'dlg_' . substr(md5($name . mt_rand()), 0, 6);
                return $fld . '<div class="f-dialog"' . $idAttr . '><button type="button" class="btn" onclick="fDialog(this)">💬 ' . htmlspecialchars((string) ($p['btn_text'] ?? '打开弹窗'), ENT_QUOTES) . '</button>'
                    . '<div class="fd-modal"><div class="fdm-box"><div class="fdm-head"><span>' . htmlspecialchars((string) ($p['title'] ?? '弹窗'), ENT_QUOTES) . '</span><b class="fdm-x" onclick="fDialogClose(this)">×</b></div><div class="fdm-body">弹窗内容区（放入子控件）</div></div></div></div></div>';
            case 'drawer':
                return $fld . '<div class="f-drawer"' . $idAttr . '><button type="button" class="btn" onclick="fDrawer(this)">🗄 ' . htmlspecialchars((string) ($p['btn_text'] ?? '打开抽屉'), ENT_QUOTES) . '</button>'
                    . '<div class="fdw-mask"></div><div class="fdw-panel"><div class="fdm-head"><span>' . htmlspecialchars((string) ($p['title'] ?? '抽屉'), ENT_QUOTES) . '</span><b class="fdm-x" onclick="fDrawerClose(this)">×</b></div><div class="fdm-body">抽屉内容区</div></div></div></div>';
            case 'radio':
                $rg = '';
                foreach ((array) ($p['options'] ?? []) as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $rg .= '<label class="f-chk" style="margin-right:12px"><input type="radio"' . $nm . ' value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . ($ov === $value ? ' checked' : '') . $ro . '> ' . htmlspecialchars($ol, ENT_QUOTES) . '</label>';
                }
                return $fld . '<div class="f-multi">' . $rg . '</div></div>';
            case 'select_multi':
                $smp = (array) ($p['options'] ?? []);
                $vals2 = $value !== '' ? array_map('trim', explode(',', (string) $value)) : [];
                $sm = '';
                foreach ($smp as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov;
                    $sm .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . (in_array($ov, $vals2, true) ? ' selected' : '') . '>' . htmlspecialchars($ol, ENT_QUOTES) . '</option>';
                }
                return $fld . '<span style="display:flex;gap:6px;align-items:flex-start"><select class="sel" multiple size="' . min(6, max(3, count($smp))) . '" onchange="smSync(this)" style="min-width:200px"' . $req . $ro . '>' . $sm . '</select><input type="hidden"' . $nm . ' value="' . $val . '"><span class="fs-tip" style="align-self:center">Ctrl/Shift 多选</span></span></div>';
            case 'mark':
                $mkType = (string) ($p['mark_type'] ?? 'info');
                $mkCls = ['info' => 'm-info', 'success' => 'm-ok', 'warn' => 'm-warn', 'danger' => 'm-danger'][$mkType] ?? 'm-info';
                return $fld . '<span class="f-mark ' . $mkCls . '">' . htmlspecialchars((string) ($p['mark_text'] ?? '标记'), ENT_QUOTES) . '</span></div>';
            case 'link':
                return $fld . '<a class="f-link"' . $idAttr . ' href="' . htmlspecialchars((string) ($p['href'] ?? ''), ENT_QUOTES) . '" target="_blank" rel="noopener">🔗 ' . htmlspecialchars((string) ($p['link_text'] ?? '链接'), ENT_QUOTES) . '</a></div>';
            case 'icon_input':
                return $fld . '<span class="f-ii"><i>' . htmlspecialchars((string) ($p['icon'] ?? '🔍'), ENT_QUOTES) . '</i><input class="inp" type="text"' . $idAttr . $nm . ' value="' . $val . '" placeholder="' . $ph . '"' . $req . $ro . '></span></div>';
            case 'excel_import':
                $eiId = $id !== '' ? $id : 'ei_' . substr(md5($name . mt_rand()), 0, 6);
                return $fld . '<div class="f-eximp"' . $idAttr . '><button type="button" class="btn" onclick="document.getElementById(\'' . $eiId . '_f\').click()">📥 Excel 导入</button>'
                    . '<input type="file" id="' . $eiId . '_f" accept=".csv,.txt" style="display:none" onchange="excelImport(this)"><span class="fs-tip">选择 CSV 文件 → 自动填入最近的明细子表</span></div></div>';
            case 'row_container':
                /* 🔴 DM-S6-T2T3（颜如栅 2026-09-13）：**补拼 `$fld`** —— 修正"本类型吃不到样式"
                   由来：改前本分支 `return '<div class="f-row" …>'` **未拼 `$fld`**，
                        而样式消费块（L144-157）落在 `$fld` 上 ⇒ **本类型是全 56 控件中唯一的例外**
                        （其余均 `return $fld . …`，实测 `return $fld` 共 47 处）
                   ⇒ 后果：用户给「行容器」配 背景色/内边距/圆角/边框 ⇒ **配了不生效**
                   口径：改为 `$fld . '<div class="f-row" …>'` —— 与其余分支同构，样式即可落到容器上
                   ⚠️ 内存验证（先验证后落盘 · 承 t31 §4.1 立规）：
                        裸 div ⇒ bg=rgba(0,0,0,0) padding=2px6px radius=0 border=0（**样式被忽略**）
                        $fld 包裹 ⇒ bg=rgb(255,255,0) padding=12px radius=8px border=2px（**computed 生效**）
                   ── 🔴 DM-S6-CN-3（颜如栅 2026-09-13）：**去内联 flex ＋ 补 min-height，与设计器路径逐字统一**
                   由来（填无漏实测 + 我真实产物复验）：本兜底分支原带 `display:flex;flex-wrap:wrap;gap:10px`，
                        而 `.f-row` 的 class 是 `display:grid;grid-template-columns:repeat(4,1fr)`
                        ⇒ ★ **inline > class ⇒ flex 压过 grid** ⇒
                          · **行容器内的控件【不参与 4 列网格】**（退回 flex 流式，正是我方【禁照搬】的 N1）
                          · 且 **flex 流式会有空位 ⇒ 破 v2 第7篇 L169/L186**
                        ＋ ★ **两路径产物不一致**（实测）：设计器路径 `style="min-height:44px"`（无 flex ⇒ 吃 grid）
                           vs 本兜底 `style="display:flex;…"`（有 flex ⇒ 压住 grid）⇒ **同一控件两种行为**
                   口径：本兜底改为 **`style="min-height:44px"`** —— 与 `containerStruct`（设计器路径）**逐字一致**
                        ⇒ ★ **去掉 inline flex ⇒ 让 class 唯一说话**（**不用"保留 inline 改 grid"**：
                          那样 class 形同虚设，将来改 class 仍会被压住 ⇒ 违"单一事实源"）
                        ⇒ ＋ **补 `min-height:44px`** ⇒ 避免"去了 flex ⇒ 空容器塌成 0 高"（实测兜底原 h=0）
                   ⚠️ 真实产物复验（承"我造的结构≠真实产物"）：改前实测本 `[2]` 元素
                        `display=flex / cols=repeat(4,1fr) / h=0 / w=1275` ⇒ **冲突确在真产物上成立**
                   行容器：设计器以展开结构呈现；此处兜底渲染（锚点方式） */
                /* 📐 行容器：另叠加「布局样式」（颜如栅 2026-09-14 · 学自大逻辑「排版方式/对齐」）
                   ⚠️ 保留 `min-height:20px`（防空容器塌成 0 高）；**不加 inline flex**（否则压过 class 的 grid，
                      正是 CN-3 踩过的坑）⇒ 仅追加 flex-direction/justify/align（缺省不输出）。
                   📏 ＋ CSS 布局属性（尺寸/边距/溢出）运行期同步 */
                $__rcC = self::ctnCssFrom($p);
                $__rcCss = self::layoutStyleInlineOnly($p) . ($__rcC !== '' ? ';' . $__rcC : '');
                return $fld . '<div class="f-row" style="min-height:20px' . $__rcCss . '" ' . $idAttr . '></div></div>';
            case 'subpage':
                /* 🔴 DM-S6-Q2（填无漏 2026-09-13）· 页面容器（页内嵌页 · 本单核心）
                 * ---------------------------------------------------------------------------
                 * 由来：`subpage` = 【在同页内嵌入另一张表单的控件子树】（老路"引入父子结构"的 L2 页面层）
                 * 口径（承 Q2 方案）：
                 *   · 子树来源 = `$p['bind_form']`（另一张 `form_defs.code`）⇒ **活引用**（渲染期实时读）
                 *   · 此处【只产出容器壳 + 承载位】⇒ **真正的子树注入由 FormLayout 递归完成**
                 *     （壳里放 `data-subpage` 标记 + `data-bind-form` ⇒ 递归器据此填 content）
                 *   · ★ 承 T2 教训：**必须拼 `$fld`**（否则样式吃不到 —— row_container 曾因此唯一例外）
                 *   · ⚠️ **【已更正·2026-09-13 22:48 承 captain 裁定③】** 原写：
                 *       「★ 承 S3 前提：**容器须独占整行**（`fc-body` 由 `.fd-ctl-ctn` 断格规则承载）」
                 *     ⇒ 🔴 **该句【与事实不符】—— 经实测更正为**：
                 *       · 本壳的 `class` = **`f-subpage`** ⇒ ★ **【不属】`.fd-ctl` / `.fd-ctl-ctn` 族**
                 *         （实测 `classList.contains('fd-ctl')` = **false**、`contains('fd-ctl-ctn')` = **false**）
                 *       · ⇒ ★ **颜如栅的 T3（`.f-row > .fd-ctl-ctn`）与 A（`.f-group > .f-ctl-cell:has(> .fd-ctl-ctn)`）
                 *         【两条断格规则均不命中本壳】**
                 *       · ⇒ ★★ **真实链**：`.f-group`(1286, grid) > **`.f-row`(w=306, `grid-column:auto`)**
                 *         > `.f-ctl-cell.w-full`(**`1/-1`** 但 w=306) > `.field` > `.f-subpage`(306)
                 *         ⇒ ★ **根因在【`.f-row` 那层只占 1 列】**（**不是本壳的类名**）
                 *         ⇒ ★ 即 **"给本壳加 `.fd-ctl` 类名【不解决】"**（**改了壳、没改它所在的格**）
                 *       · ★ 生效修法（颜如栅实测 · 本席复核）：**`.f-group > .f-row:has(.f-subpage){grid-column:1/-1}`**
                 *         ⇒ **`.f-row` 306 → 1260** ✅（**打【正确的那一层】才有效**）
                 *         ＋ ★★ **【已于 2026-09-13 22:34 落盘】** ⇒ `assets/form.css` **L174-175**（颜如栅 DM-S13）：
                 *            `.f-section .f-group > .f-row:has(.f-subpage),`
                 *            `.form-sections .f-group > .f-row:has(.f-subpage){grid-column:1/-1}`
                 *            ⇒ ★ **本席 2026-09-13 23:08 真浏览器复核**：
                 *              `.f-subpage` w = **1260**（原 306）｜ 其 `.f-row` `grid-column` = **`1 / -1`** ✅
                 *              ＋ ★★ **并排行 [1]/[2] 仍并排**（同 y=1642、x=56/374）⇒ **未拆** ✅
                 *            ⇒ ★★ **故本壳【无需改产物/类名】**（**根因在 CSS 那一层，已由她修**）
                 *         ⇒ 📌 **并记一条通用规律**（她已写入 `form.css` 代码注释旁）：
                 *              ★★ **「每一层 grid 的 item 各自要拿到 `1/-1`」** ——
                 *              `.f-row` 层 ⇒ item = `.fd-ctl-ctn`（**T3 覆盖**）｜
                 *              `.f-group` 层内 cell ⇒ item = `.f-ctl-cell`（**CN-2 覆盖**）｜
                 *              `.f-group` 层 ⇒ item = **`.f-row`**（**本规则补齐 · 此前无覆盖**）
                 *     ⇒ 📌 **教训（与 CN-3 同型）**：**`grid-column` 打在【非 grid item】上无效** ⇒
                 *        **须先问"该层的 grid item 是谁"**（**"打错层"是本线反复出现的一类**）
                 *   · ★ 壳形态（颜如栅定论 1/2）：**不用 legend** ⇒ 用**窄标题栏** + 嵌页角标 + 双线边框

                 *   · d1280 硬约束（颜如栅定论 4）：**不自带固定宽**（只 width:100%）＋ **不产生内层滚动**
                 *     ⇒ 壳上不加 overflow ⇒ **滚动只由最外层弹窗承担**
                 */
                /* 🔴 DM-S6-Q2 · **标题快照的诚实标注**（填无漏 2026-09-14 · 承 captain 裁定「选项 B」）
                 * ═══════════════════════════════════════════════════════════════════
                 * ★★ **captain 裁定（第 8 次给出）**：「**选项 B：不改渲染逻辑 · 诚实标注**」
                 *   理由三条：① "来自：X" 语义上就是"从 X 来"⇒ **指【绑定时关系】更自然**
                 *            ② **改渲染的代价**：每个 `subpage` 多一次查库 ｜ ③ **"快照"可解释、可告知**
                 *
                 * ★★ **本席实测依据**（`DM-S6-重发布与bind_name实测-填无漏-20260913.md`）：
                 *   · **发布【不】回写 `bind_name`**（源码级：全库无一行【写】它；运行期：真点发布⇒读库未变）
                 *   ⇒ ★★★ **故快照语义 = "最初保存/绑定时"，【不是"最后一次发布时"】**
                 *   ⇒ ⚠️ **文案【不得写"上次发布时"】**（**那会误导用户**）
                 *
                 * ★★ **故本处【只加 `title` 属性】、不改任何渲染逻辑**：
                 *   · **`title` = 原生提示** ⇒ **零布局影响**（不占位、不改 CSS、不改 DOM 结构）
                 *   · **它让用户【悬停即知】**：这个名字**不会**跟着子表单改名而变
                 ⇒ ★ 合「**界面该说话就说**」的原则（**而沉默才是问题**）
                 *
                 * ⚠️ **一处【已验】——本条原标"未验"，2026-09-14 02:5x 验毕**（**保留原句供追溯**）：
                 *   原文：「⚠️ **"用户在面板里重选子表单 ⇒ 会写 `bind_name`"是推测**（未验）」
                 *   ⇒ ★★ **实测结论（三层）**：**两侧均【无"改绑"入口】** ——
                 *     ① **源码级**：全库 `bind_name` **仍只有 2 处**（**L100 默认 + L746 渲染读**）⇒ **无写入点**
                 *        ＋ ★ 澄清：`form.php` 的 `BIND_NAMEOF_INIT` 是【`cid → 控件 name` 映射】，
                 *          **与 `bind_name`（子表单名快照）【是两回事】**
                 *     ② **设计器侧**：`form-designer.php` 的 JS 里 `bind_form`/`bind_name` **引用 = 0**；
                 *        **无任何绑定相关输入框**（**只有表单单名/提交文案**）⇒ **没有"重选子表单"的 UI**
                 *     ③ **运行期**：`.fsp-head` 里**可点元素 = 0**（**只有徽标 + `来自：…` 文本**）
                 *   ⇒ ★★★ **故"面板重选子表单会不会写 `bind_name`"【当前是一个空问题】**（**无触发路径**）
                 *   ⇒ ★★ **而它对文案的含义**：**既然无改绑入口 ⇒ 文案只需说"绑定时"、
                 *      不必说"改绑后会/不会更新"**（**因为用户无从改绑 ⇒ 那句话无对象**）✅
                 *   ⚠️ **但边界须标清**：★ **"当前无入口" ≠ "永远无入口"** ——
                 *      **若将来加了"改绑"UI ⇒ 须重新验**（**合"条件加载 vs 死代码"那条：不得以"当前没有"断言"永远没有"**）
                 *
                 * 🔴🔴 **【本条已【再次】过期 —— 2026-09-14 更新 · 承触感通实测报出】**
                 *   ★★ **先谢那段"当前"二字**：**它救了我一次**（**我写的是"当前"、不是"永远"**）✅
                 *   ★★ **但"当前"【也过期了】** —— **触感通在 `subpage` 设计器接入时【加了写入点】**：
                 *     · **`form-designer.php` L2059**（**当次读**）：
                 *       `'<input value="'+esc(c.bind_name||'')+'" placeholder="如 客户投诉单（留空则显示代号）"
                 *        oninput="setCtl(\'bind_name\',this.value)">'` ⇒ ★★ **这就是写入点** ✅
                 *     · **故上面四条【全部不成立】**：
                 *       ① **"全库无一行写它"** ⇒ 🔴 **不成立**（**L2059 即写入点**）
                 *       ② **"仍只有 2 处 ⇒ 无写入点"** ⇒ 🔴 **不成立**
                 *       ③ **"设计器侧 JS 引用 = 0"** ⇒ 🔴 **不成立**（**触感通加了 1 处写 + 2 处读**）
                 *       ④ **"无触发路径"** ⇒ 🔴 **不成立**（**用户可在属性面板填"子表单显示名"**）✅
                 *   ⇒ ★★★ **故正确表述应为**：
                 *     ★★ **「【发布】不回写 `bind_name`（此结论【仍成立】）；
                 *       但【设计器面板】可写它（触感通 2026-09-13 `subpage` 接入时加的输入框）」** ✅
                 *   ⇒ ★★ **而快照语义【不变】**（**仍是"绑定时"**）——
                 *     **只是"绑定时"的值【来源多了一个】：**
                 *       · **用户填的显示名**（**L2059 ⇒ 写 `bind_name`**）
                 *       · **或留空 ⇒ 回落 `bind_form`（代号）**（**L771 的 `?? $bForm`**）✅
                 *
                 * 📌 **教训（本席自认 · 承"状态描述须带时态"）**：
                 *   ★★ **"当前"只解决【绝对断言】的问题（不写成"永远"），
                 *     但【不解决"当前"本身会过期】** ⇒
                 *     ★★ **故凡写"当前/目前"⇒ 仍须【在改动发生时回头改】** ✅
                 *   ＋ ★★ **而本条【正是"跨席共享对象被他人改动"的实例】**：
                 *     **我写它时【逻辑正确】、而【触感通其后加了一个输入框 ⇒ 它失效】** ✅
                 *     ⇒ ★ **而这【不与"无入口"矛盾】**：**我写的"无入口"指【无"改绑"入口】，
                 *       而他加的是【"填显示名"入口】—— 两者【是两个不同的入口】** ✅
                 *       ⇒ ★★ **故准确说：我的结论【对"改绑"成立】、对"填显示名"【不适用】** ✅
                 * ═══════════════════════════════════════════════════════════════════ */
                $bForm = htmlspecialchars((string) ($p['bind_form'] ?? ''), ENT_QUOTES);
                $bName = $bForm !== '' ? htmlspecialchars((string) ($p['bind_name'] ?? $bForm), ENT_QUOTES) : '';
                /* ★ 诚实标注（选项 B）：只在【已绑定】时加 title（未绑定时那句"（未绑定表单）"已自明） */
                $fromTitle = $bName !== ''
                    ? ' title="该名称取自【绑定时】的子表单名 ⇒ 子表单改名后此处不会变"'
                    : '';
                $tHtml = '<div class="f-subpage" data-subpage="1" data-bind-form="' . $bForm . '"' . $idAttr . '>'
                       . '<div class="fsp-head"><span class="fsp-badge">🖿 嵌页</span>'
                       .   '<span class="fsp-from"' . $fromTitle . '>' . ($bName !== '' ? '来自：' . $bName : '（未绑定表单）') . '</span></div>'
                       . '<div class="fsp-body"></div>'
                       . '</div>';
                return $fld . $tHtml . '</div>';
        }
    }

    /** 子表行 HTML（name=_subs[sk][ri][fk]，data-f 供前端计算；分页时非首页行加 st-hide + data-pg；calc 列 span data-calc+data-expr） */
    private static function subRow(string $sk, int $ri, array $row, array $cols, array $p): string
    {
        $ro = !empty($p['readonly']) ? ' readonly disabled' : '';
        $pg = (int) ($p['page_size'] ?? 0);
        $cls = 'st-row';
        $pgAttr = '';
        if ($pg > 0) {
            $pn = intdiv($ri, max(1, $pg)); // 0 起页号
            $pgAttr = ' data-pg="' . ($pn + 1) . '"';
            if ($pn > 0) { $cls .= ' st-hide'; }
        }
        $wH = max(0, (int) ($p['row_height'] ?? 30)); // 行高 px（默认 30px，老路定版）
        $tdH = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
        $tds = '<td class="st-no"' . $tdH . '>' . ($ri + 1) . '</td>';
        foreach ($cols as $c) {
            $fk = (string) ($c['name'] ?? '');
            if ($fk === '') { continue; }
            $label = (string) ($c['label'] ?? $fk);
            $type = (string) ($c['type'] ?? 'text');
            $req = !empty($c['required']) ? ' required' : '';
            $v = htmlspecialchars((string) ($row[$fk] ?? ''), ENT_QUOTES);
            $inpStyle = $wH > 0 ? ' style="height:' . $wH . 'px"' : ''; /* 行高内联样式：select/input 共用（修复 select 分支未定义 $inpStyle） */
            if ($type === 'calc') {
                $expr = htmlspecialchars((string) ($c['expr'] ?? ''), ENT_QUOTES);
                $tds .= '<td' . $tdH . '><span class="st-calc" data-calc="' . htmlspecialchars($fk, ENT_QUOTES) . '" data-expr="' . $expr . '" style="display:block;min-height:' . ($wH > 0 ? $wH . 'px' : '26px') . ';line-height:' . ($wH > 0 ? $wH . 'px' : '26px') . '">' . $v . '</span></td>';
                continue;
            }
            if ($type === 'select') {
                /* 子表枚举列（老路 2026-08-15：动作指令等列下拉选择，列配置 type=select + options 数组） */
                $optHtml = '';
                foreach ((array) ($c['options'] ?? []) as $o) {
                    $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                    $ol = is_array($o) ? (string) ($o['label'] ?? $ov) : (string) $o;
                    $sel = ($v === $ov) ? ' selected' : '';
                    $optHtml .= '<option value="' . htmlspecialchars($ov, ENT_QUOTES) . '"' . $sel . '>' . htmlspecialchars($ol, ENT_QUOTES) . '</option>';
                }
                $__selDyn = !empty($c['dyn_source']) ? ' data-dyn-from="' . htmlspecialchars((string) $c['dyn_source'], ENT_QUOTES) . '"' : '';
                $tds .= '<td' . $tdH . '><select class="inp st-in" data-f="' . htmlspecialchars($fk, ENT_QUOTES)
                    . '" data-label="' . htmlspecialchars($label, ENT_QUOTES) . '" name="_subs[' . htmlspecialchars($sk, ENT_QUOTES) . '][' . $ri . '][' . htmlspecialchars($fk, ENT_QUOTES) . ']"'
                    . $req . $ro . $inpStyle . $__selDyn . '><option value="">— 请选择 —</option>' . $optHtml . '</select></td>';
                continue;
            }
            /* 🧮 DM-S6 子表第二批（颜如栅 2026-09-14）：新列类型 textarea / datetime / time / bool
               ★ 学自大逻辑「子表编辑器」：列内嵌真实控件类型（其列可设控件类型）。
               ★ 我方补：多行文本 / 日期时间 / 时间 / 是-否（原仅 text·number·date）。 */
            if ($type === 'bool') {
                $chk = ($v === '1' || $v === 'true' || $v === '是') ? ' checked' : '';
                $tds .= '<td' . $tdH . '><input type="checkbox" class="st-in st-bool" value="1" data-f="' . htmlspecialchars($fk, ENT_QUOTES)
                    . '" data-label="' . htmlspecialchars($label, ENT_QUOTES) . '" name="_subs[' . htmlspecialchars($sk, ENT_QUOTES) . '][' . $ri . '][' . htmlspecialchars($fk, ENT_QUOTES) . ']"'
                    . $chk . $ro . '></td>';
                continue;
            }
            if ($type === 'textarea') {
                $tds .= '<td' . $tdH . '><textarea class="inp st-in" rows="1" data-f="' . htmlspecialchars($fk, ENT_QUOTES)
                    . '" data-label="' . htmlspecialchars($label, ENT_QUOTES) . '" name="_subs[' . htmlspecialchars($sk, ENT_QUOTES) . '][' . $ri . '][' . htmlspecialchars($fk, ENT_QUOTES) . ']"'
                    . $req . $ro . $inpStyle . '>' . $v . '</textarea></td>';
                continue;
            }
            $__typeMap = ['number' => 'number', 'date' => 'date', 'datetime' => 'datetime-local', 'time' => 'time'];
            $inputType = $__typeMap[$type] ?? 'text';
            /* 🔗 动态选项过滤（大逻辑「动态选项过滤：当前编辑行动态下拉选项列的选项过滤」）：
               `dyn_from` = 本行/主表中作为过滤依据的字段名；`dyn_map` = "依据值:允许的选项值,依据值:允许的选项值"
               ⇒ 输出 data-dyn-from / data-dyn-map，由前端 JS 实时过滤（见 assets 内 stDynFilter） */
            $dynAttr = '';
            if ($type === 'select' && !empty($c['dyn_source'])) {
                $dynAttr = ' data-dyn-from="' . htmlspecialchars((string) $c['dyn_source'], ENT_QUOTES) . '"';
            }
            $tds .= '<td' . $tdH . '><input class="inp st-in" type="' . $inputType . '" step="any" data-f="' . htmlspecialchars($fk, ENT_QUOTES)
                . '" data-label="' . htmlspecialchars($label, ENT_QUOTES) . '" name="_subs[' . htmlspecialchars($sk, ENT_QUOTES) . '][' . $ri . '][' . htmlspecialchars($fk, ENT_QUOTES) . ']"'
                . ' value="' . $v . '"' . $req . $ro . $inpStyle . $dynAttr . '></td>';
        }
        return '<tr class="' . $cls . '"' . $pgAttr . '>' . $tds . '<td class="st-op"' . $tdH . '><button type="button" class="st-del" title="删除该行" onclick="delRow(this)">✕</button></td></tr>';
    }

    /** 🌳 分类树选择器弹层脚本（一次性注入；fetch 树逐级展开，点选回填编码+名称链） */
    private static function catPickerScript(): string
    {
        return <<<'JSEOF'
<script>if(!window.openCatTree){window._catInp=null;
window.openCatTree=function(inp,dom,root){window._catInp=inp;var ov=document.getElementById('catTreeOv');
if(!ov){ov=document.createElement('div');ov.id='catTreeOv';ov.style.cssText='position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:99999;display:flex;align-items:center;justify-content:center';
ov.innerHTML='<div style="background:var(--white);border-radius:14px;width:440px;max-height:72vh;display:flex;flex-direction:column;box-shadow:0 10px 44px rgba(0,0,0,.22);overflow:hidden">'
+'<div style="padding:13px 18px;border-bottom:1px solid #EDECE7;display:flex;justify-content:space-between;align-items:center;font-weight:500">选择分类 · 逐级展开点选<button onclick="document.getElementById(\'catTreeOv\').remove()" style="border:0;background:none;font-size:20px;cursor:pointer;color:#888">×</button></div>'
+'<div id="catTreeBody" style="padding:10px 14px;overflow:auto;flex:1;min-height:180px"></div>'
+'<div style="padding:11px 18px;border-top:1px solid #EDECE7;text-align:right"><button class="btn" onclick="document.getElementById(\'catTreeOv\').remove()">取消</button></div></div>';
document.body.appendChild(ov);}
var body=document.getElementById('catTreeBody');body.innerHTML='<div style="padding:20px;color:#999;text-align:center">加载中…</div>';
fetch('/api/cat/tree?domain='+dom).then(function(r){return r.json()}).then(function(dt){
function rd(nodes,depth){var h='';nodes.forEach(function(n){var has=n.children&&n.children.length>0;
var bg=has?'':'background:#EAF3DE;color:#3B6D11;border:1px solid #C0DD97';
h+='<div style="padding:2px 0 2px '+(depth*20)+'px"><span style="display:inline-block;padding:3px 10px;border-radius:7px;font-size:13px;cursor:pointer;'+bg+'" onclick="catPick(\''+n.code+'\')">'+(has?'▸ ':'')+n.name+'</span></div>';
if(has)h+=rd(n.children,depth+1);});return h;}
var tree=dt.tree||[];
if(root){var found=null;(function fn(ns){for(var i=0;i<ns.length;i++){if(ns[i].code===root){found=ns[i];return;}if(ns[i].children)fn(ns[i].children);}})(tree);if(found)tree=found.children;}
body.innerHTML=tree.length?rd(tree,0):'<div style="padding:16px;color:#999;text-align:center">该分类下暂无子分类</div>';}).catch(function(){body.innerHTML='<div style="padding:20px;color:var(--red-2)">加载失败</div>';});};
window.catPick=function(code){var inp=window._catInp;if(!inp)return;
var echo=inp.parentElement.parentElement.querySelector('.cat-echo');
fetch('/api/cat/path?code='+code).then(function(r){return r.json()}).then(function(dt){
inp.value=code;if(echo)echo.textContent=(dt.path||code);});
var ov=document.getElementById('catTreeOv');if(ov)ov.remove();};}
</script>
JSEOF;
    }

}
