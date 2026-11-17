<?php
/* ============================================================
 * FormLayout · 表单布局模型 v2（F1：html + css + controls + script + flow + variables）
 * ------------------------------------------------------------
 * - isV2(): 判定 layout 是否 v2（有 html 键 或 _v===2）
 * - fromLegacy(): 旧分区格式 → v2（字段默认整行，锚点 data-ctl）
 * - normalize(): 校验 + 补默认（锚点与 controls 一致性）
 * - anchors(): 提取 html 中的控件锚点清单
 * 核心理念：表单 = HTML 结构 + 控件注入（拖拽/模板/源码三路同模型）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormLayout`（平台级治本）。 */
if (class_exists('FormLayout', false)) { return; }

final class FormLayout
{
    public const VERSION = 2;

    /** 判定 v2 */
    public static function isV2($layout): bool
    {
        return is_array($layout) && (isset($layout['html']) || (int) ($layout['_v'] ?? 0) === self::VERSION);
    }

    /** 旧分区（sections 数组）→ v2 定义（html + controls） */
    public static function fromLegacy(array $sections, array $fields): array
    {
        $controls = [];
        $html = '<div class="form-sections">' . "\n";
        foreach ($sections as $si => $sec) {
            if (!is_array($sec)) { continue; } // 防御：v2 或脏数据混入
            /* ✅ DM-S6-分区外框（颜如栅 2026-09-14）：
               ① 默认标题【不再硬编码】（原 '分区N'）—— 标题留空 ⇒ 该分区【不渲染 legend 外框】
               ② 空标题 = "不要外框"的显式表达（(a) 方案）；有标题则原样保留（老数据零影响） */
            $title = trim((string) ($sec['title'] ?? ''));
            $html .= '  <fieldset class="f-section" data-si="' . $si . '">'
                . ($title !== '' ? '<legend>' . htmlspecialchars($title, ENT_QUOTES) . '</legend>' : '') . "\n";
            foreach ((array) ($sec['fields'] ?? []) as $fname) {
                $f = null;
                foreach ($fields as $ff) { if (($ff['field'] ?? '') === $fname) { $f = $ff; break; } }
                $type = self::mapType((string) ($f['ftype'] ?? 'text'));
                $cid = 'f_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $fname);
                $controls[$cid] = [
                    'type' => $type,
                    'label' => (string) ($f['label'] ?? $fname),
                    'name' => $fname,
                    /* ✅ DM-S6-宽度（颜如栅 2026-09-14）：旧值 '1' 不是合法宽度键
                       （wm 只认 1/1·1/2·2/3·3/4·1/3·1/4 ⇒ '1' 落回 w-1 单格）；
                       本方法既定语义 =「字段默认整行」⇒ 改 '1/1' */
                    'width' => '1/1',
                ];
                /* ✅ DM-S6-宽度（颜如栅 2026-09-14）· 根因修复：
                   旧版给行内联 `display:flex`、给锚点内联 `flex:1;min-width:200px`
                   ⇒ 内联优先于样式表，压过 form.css L51-66（.form-sections .f-row 4 列 grid）
                     与 form-designer.css L54-58（.fd-canvas .f-row 4 列 grid）
                   ⇒ 用户设「宽度=整行/半宽」在画布/运行页都看不到变化（实测 193px 不变）。
                   去内联，宽度语义交回样式表（与运行时同构）。 */
                $html .= '    <div class="f-row">'
                    . '<span data-ctl="' . $cid . '"></span></div>' . "\n";
            }
            $html .= '  </fieldset>' . "\n";
        }
        $html .= '</div>';
        return self::normalize(['html' => $html, 'controls' => $controls]);
    }

    /** field_meta 类型 → v2 控件类型 */
    public static function mapType(string $ftype): string
    {
        return match ($ftype) {
            'textarea' => 'textarea',
            'number' => 'number',
            'date' => 'date',
            'select' => 'select',
            'bool' => 'bool',
            'richtext' => 'textarea',
            default => 'text',
        };
    }

    /** 提取 html 中的锚点清单 */
    public static function anchors(string $html): array
    {
        preg_match_all('/data-ctl="([^"]+)"/', $html, $m);
        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * 锚点注入（渲染引擎统一入口，F3 复用）：
     * 把 <span data-ctl="c1"> 替换为 $render($cid, $ctl) 的输出
     * 正则宽松匹配 span 上的任意任意属性（style/class 等）
     */
    public static function injectControls(string $html, array $controls, callable $render): string
    {
        return preg_replace_callback('/<span\b[^>]*data-ctl="([^"]+)"[^>]*><\/span>/', function ($m) use ($controls, $render) {
            $cid = $m[1];
            $ctl = $controls[$cid] ?? null;
            return $ctl !== null ? (string) $render($cid, $ctl) : '';
        }, $html);
    }

    /* ══════════════════════════════════════════════════════════════════════════════════
       🧊 DM-S6 · **方案 A 运行期渲染：数据树 → 纯 div**（颜如栅 2026-09-14 · 老路令「走 A（纯 div + 数据树嵌套）」）
       ----------------------------------------------------------------------------------
       ★★ 与 `injectControls`（锚点替换）的**根本差别**：
          · 旧：`layout.html` 里放 `<span data-ctl="x"></span>` 锚点 ⇒ 逐个替换 ⇒ **html 承载结构**
          · 新：**`controls[cid].parent/children` 承载结构** ⇒ **html 不参与** ⇒ 渲染出**纯 div 树**
       ★★ 触发：`layout.tree === 1`（**打标**）⇒ `form.php` 走本方法；否则走旧路径（**零回归**）。
       ★★ 产物形态（与大逻辑同构）：
            `<div class="fd-nd fd-nd-ctn" data-cid="c1" style="display:flex;…;width:100%;height:32px">`
            `  <div class="fd-nd fd-nd-ctn" data-cid="c2" style="…;width:25%;height:100%"></div>`
            `  <div class="fd-nd fd-ctl g6" data-cid="c3" style="…"><label>…</label><input …></div>`
            `</div>`
          ⇒ **布局 div 内零无关元素**（无 anchor/slot/tag/dup/del）
       ★★ 顶层顺序：优先 `layout.order`（设计器插入序）；无则按 `controls` 键序。
       ══════════════════════════════════════════════════════════════════════════════════ */

    /** 容器类型白名单（与设计器 `CTN_TYPES` 同源口径；此处按"能容纳 children"判定） */
    private static function isCtnType(string $t): bool
    {
        return in_array($t, ['col', 'row_container', 'split_lr', 'split_tb', 'card', 'collapse', 'tabs',
            'dialog', 'drawer', 'group', 'print_area', 'table_grid', 'subpage', 'section'], true);
    }

    /**
     * 递归渲染单个控件（数据树模式）
     * @param callable $render  (cid, ctl) => 控件本体 HTML（用于非容器；容器由本方法生成纯 div）
     */
    private static function renderNode(string $cid, array $controls, callable $render): string
    {
        $c = $controls[$cid] ?? null;
        if (!is_array($c)) { return ''; }
        $type = (string) ($c['type'] ?? '');
        $isCtn = self::isCtnType($type);
        /* ① 布局 style（容器 = 尺寸/排版/对齐/CSS 面板；普通控件由 $render 自带） */
        $st = [];
        if ($isCtn) {
            $st[] = 'display:flex';
            $st[] = 'flex-flow:wrap';
            $dmap = ['row' => 'row', 'col' => 'column', 'row-rev' => 'row-reverse', 'col-rev' => 'column-reverse'];
            $dir = (string) ($c['layout_dir'] ?? '');
            $st[] = 'flex-direction:' . ($dmap[$dir] ?? ($type === 'col' ? 'column' : 'row'));
            $ahOk = ['flex-start', 'center', 'flex-end', 'space-between', 'space-around'];
            $avOk = array_merge($ahOk, ['stretch']);
            if (in_array((string) ($c['align_h'] ?? ''), $ahOk, true)) { $st[] = 'justify-content:' . $c['align_h']; }
            if (in_array((string) ($c['align_v'] ?? ''), $avOk, true)) { $st[] = 'align-items:' . $c['align_v']; }
            $defW = ($type === 'row_container') ? '100%' : '25%';
            $defMinH = ($type === 'row_container') ? '36px' : '10px';
            $defMinW = ($type === 'row_container') ? '' : '20px';
            $st[] = 'width:' . (trim((string) ($c['ctn_w'] ?? '')) !== '' ? trim((string) $c['ctn_w']) : $defW);
            /* 📐 **最小高语义**（颜如栅 2026-09-14 · 老路：「默认的行是 36px，是**最小 36px，不是固定 36px**，
               控件插进去后要**自动适应控件的高度**。列容器默认**最小宽 20px**」）
               ★ 不输出固定 `height` ⇒ 用 `min-height` 自适内容（用户显式设了高度才尊重）。
               ⚠️ 去重（实测踩到两次）：`min-width` / `min-height` **各只 push 一次**。
               ⚠️🔴 **关键修正**：容器**绝不该输出固定 `height`**（那会锁死高度 ⇒ **行容器不随内容增高** —— 老路实测所报）。
                  ⇒ 只有用户**显式**在属性面板填了「高度」才输出 `height`；否则**只给 `min-height`**。 */
            if (trim((string) ($c['ctn_h'] ?? '')) !== '') { $st[] = 'height:' . trim((string) $c['ctn_h']); }
            $__minh = trim((string) ($c['ctn_minh'] ?? ''));
            $st[] = 'min-height:' . ($__minh !== '' ? $__minh : $defMinH);
            $__minw = trim((string) ($c['ctn_minw'] ?? ''));
            if ($__minw !== '') { $st[] = 'min-width:' . $__minw; }
            elseif ($defMinW !== '') { $st[] = 'min-width:' . $defMinW; }
            /* CSS 面板其余 10 项（边距/溢出）—— 与设计器同键同值 ⇒ 一源四渲
               ⚠️ **`ctn_minw` / `ctn_minh` 已在上面处理** ⇒ 此处**必须排除**（否则重复输出，
                  实测产物出现两条 `min-width`/`min-height`）。 */
            foreach (['ctn_mt' => 'margin-top', 'ctn_mr' => 'margin-right', 'ctn_mb' => 'margin-bottom', 'ctn_ml' => 'margin-left',
                      'ctn_pt' => 'padding-top', 'ctn_pr' => 'padding-right', 'ctn_pb' => 'padding-bottom', 'ctn_pl' => 'padding-left',
                      'ctn_ovx' => 'overflow-x', 'ctn_ovy' => 'overflow-y'] as $k => $css) {
                $v = trim((string) ($c[$k] ?? ''));
                if ($v !== '') { $st[] = $css . ':' . str_replace([';', '{', '}', '<', '>'], '', $v); }
            }
        }
        $cls = 'fd-nd ' . ($isCtn ? 'fd-nd-ctn' : 'fd-ctl ' . self::wclsOf($c));
        $attr = ' data-cid="' . htmlspecialchars($cid, ENT_QUOTES) . '"'
              . ' class="' . $cls . '"'
              . ($st ? ' style="' . htmlspecialchars(implode(';', $st), ENT_QUOTES) . '"' : '');
        $h = '<div' . $attr . '>';
        if ($isCtn) {
            foreach ((array) ($c['children'] ?? []) as $k) {
                if (is_string($k) && isset($controls[$k])) { $h .= self::renderNode($k, $controls, $render); }
            }
        } else {
            $h .= (string) $render($cid, $c);      /* 普通控件：复用既有渲染器（label + 输入） */
        }
        return $h . '</div>';
    }

    /** 12 分制宽度类（与设计器 `wm` 同源）：1/4→g3 ｜ 1/3→g4 ｜ 1/2→g6 ｜ 2/3→g8 ｜ 3/4→g9 ｜ 1/1→g12 */
    private static function wclsOf(array $c): string
    {
        $wm = ['1/1' => 'g12', '1/2' => 'g6', '2/3' => 'g8', '3/4' => 'g9', '1/3' => 'g4', '1/4' => 'g3'];
        return $wm[(string) ($c['width'] ?? '')] ?? 'g3';
    }

    /**
     * 数据树模式主入口：返回整棵树的 HTML（顶层 = parent 为空的控件）
     * 🧩 DM-S6 · **混合模式支持**（颜如栅 2026-09-15 · 承老路「源码纯 HTML + 控件定位」）
     *   ★ `layout.html` **非空** ⇒ **混合模式**：HTML 原样输出 + 在 `data-cid="X"` 处注入该控件
     *   ★ 否则 ⇒ 纯数据树（`renderNode` 递归）—— 原路径不变（**零回归**）
     * @param callable $render (cid, ctl) => string
     */
    public static function renderTree(array $layout, callable $render): string
    {
        $html = (string) ($layout['html'] ?? '');
        if (trim(preg_replace('/<!--[\s\S]*?-->/', '', $html)) !== '') {
            /* 🔗🔴 **D0 · 智能绑定字段**（颜如栅 2026-09-15 · 老路令「用户生成 html 源码 + 选择实体
               ⇒ AI 根据 html 源码和实体字段把字段数据写到对应的位置上」）
               ----------------------------------------------------------------------------
               ★★ **场景（老路原话）**：用户**先手写/粘贴一段 HTML**（如 Word 表格）⇒ **选了实体**
                  ⇒ **AI 把实体字段按语义绑到对应位置** ⇒ **不用手动一个个拖控件**。
               ★★ **乙案（老路拍板）**：AI **只加锚点 `data-bind="字段名"`**（**不写完整控件元素**）
                  ⇒ **平台注入真控件** ⇒ **样式/校验/事件全部继承**（不会因 AI 写得不对而坏）。
               ★★ **实现（最小侵入）**：**渲染前把 `data-bind="字段名"` 解析成 `data-cid="控件id"`**
                  ⇒ **完全复用现有 `data-cid` 注入逻辑**（零新增渲染分支）。
                  · 映射依据：`controls[*].name === 字段名`
                  · 找不到对应控件 ⇒ **原样保留 `data-bind`**（不静默丢弃 ⇒ 前端/日志可见"未绑定"）
               ★★ **与 `data-ctl`/`data-cid` 的关系**：三者**可混用**（`data-bind` 先解析，其余照旧）。 */
            $html = self::resolveDataBind($html, (array) ($layout['controls'] ?? []));
            return self::renderMixed($html, $layout, $render);
        }
        $controls = (array) ($layout['controls'] ?? []);
        $order = (array) ($layout['order'] ?? []);
        if (!$order) { $order = array_keys($controls); }
        $h = '';
        foreach ($order as $cid) {
            if (!is_string($cid) || !isset($controls[$cid])) { continue; }
            if (!empty($controls[$cid]['parent'])) { continue; }        /* 只渲染顶层 */
            $h .= self::renderNode($cid, $controls, $render);
        }
        return $h;
    }

    /**
     * 🔗 **D0 · 把 `data-bind="字段名"` 解析为 `data-cid="控件id"`**（颜如栅 2026-09-15 · 乙案）
     * ------------------------------------------------------------------------------
     * ★ 作用：**让"AI 只加语义锚点"与"平台注入真控件"两个诉求同时成立** ——
     *   用户在 HTML 里（或 AI 帮他）写 `<div data-bind="customer_name"></div>`，
     *   平台据此找到 `name=customer_name` 的那个控件，注入其真实渲染体。
     * ★ 语义：`data-bind` 的**值是【字段名】**（人可读、AI 好写）；`data-cid` 的**值是【控件 id】**（平台内部）。
     * ★ 容错（**不静默丢弃**）：
     *   · 字段名未匹配到控件 ⇒ **原样保留 `data-bind`**（渲染时不会被替换 ⇒ 人肉可见"这里没绑上"）
     *   · 同一字段被绑多次 ⇒ **每个位置都注入**（合法：一个字段可在多处显示）
     *   · `data-bind` 与 `data-cid` **并存** ⇒ **`data-cid` 优先**（不覆盖用户显式指定）
     * @param string $html     含 `data-bind` 的 HTML
     * @param array  $controls layout.controls（用于按 name 反查 cid）
     */
    public static function resolveDataBind(string $html, array $controls): string
    {
        if ($html === '' || strpos($html, 'data-bind') === false) { return $html; }

        /* ① 建索引：字段名 → cid（**首见优先**；重名时保留第一个，并在注释里可见） */
        $byName = [];
        foreach ($controls as $cid => $c) {
            if (!is_array($c)) { continue; }
            $nm = trim((string) ($c['name'] ?? ''));
            if ($nm !== '' && !isset($byName[$nm])) { $byName[$nm] = (string) $cid; }
        }

        /* ② 只替换"该元素上还没有 data-cid"的 data-bind（`data-cid` 优先） */
        return preg_replace_callback(
            '/<([a-zA-Z][a-zA-Z0-9]*)\b([^>]*?)\bdata-bind="([^"]+)"([^>]*?)>/',
            function ($m) use ($byName) {
                $tag  = $m[1];
                $pre  = $m[2];
                $name = trim($m[3]);
                $post = $m[4];
                $all  = $pre . $post;
                /* `data-cid` 已存在 ⇒ 不覆盖（用户显式指定优先） */
                if (stripos($all, 'data-cid=') !== false) { return $m[0]; }
                $cid = $byName[$name] ?? '';
                if ($cid === '') { return $m[0]; }                    /* 未匹配 ⇒ 原样保留（可见） */
                /* 保留 `data-bind`（可读性 + 便于回头核对），同时补 `data-cid`（供注入） */
                return '<' . $tag . $pre . 'data-bind="' . $name . '" data-cid="'
                     . htmlspecialchars($cid, ENT_QUOTES) . '"' . $post . '>';
            },
            $html
        );
    }

    /**
     * 🔗 **D0 校验 · 字段绑定覆盖率**（供 UI 显式展示"用了 N / 共 M"）
     * @return array{total:int,bound:int,unbound:array,unknown:array}
     */
    public static function bindCoverage(string $html, array $controls): array
    {
        $names = [];
        foreach ($controls as $c) {
            if (is_array($c)) { $n = trim((string) ($c['name'] ?? '')); if ($n !== '') { $names[$n] = 1; } }
        }
        $bound = [];
        if (preg_match_all('/data-bind="([^"]+)"/', $html, $m)) {
            foreach ($m[1] as $n) { $bound[trim($n)] = 1; }
        }
        $unbound = array_values(array_diff(array_keys($names), array_keys($bound)));
        $unknown = array_values(array_diff(array_keys($bound), array_keys($names)));
        return ['total' => count($names), 'bound' => count(array_intersect(array_keys($names), array_keys($bound))),
            'unbound' => $unbound, 'unknown' => $unknown];
    }

    /** 🎨 HTML 格式化（缩进美化 · 颜如栅 2026-09-15）
     *  ★ 问题：运行期渲染器产出**单行 HTML** ⇒ 源码框里全挤一起、无法阅读编辑（老路实测报）。
     *  ★ 做法：**纯字符串扫描**（PHP 侧无 DOM）——**只给块级标签换行+缩进**，**行内标签与其文本保持同行**。
     *  ★ **语义零改动**：只加空白；**`pre`/`textarea`/`script`/`style` 内部原样保留**（空白有语义）。
     *  ⚠️ **L2 实测修正两处**（我首版踩的）：
     *     ① 行内文本被拆行（`<label>` 与文字被拆开）⇒ **改为"行内元素的文本跟着同行"**
     *     ② `pre` 开头被多插换行 ⇒ **退出原生区后再判断，不在原生区内插入任何空白** */
    public static function prettyHtml(string $html, int $indentSize = 2): string
    {
        if (trim($html) === '') { return $html; }
        /* 块级（前后换行+缩进）；其余（span/label/input/a/b/i/…）视作行内 ⇒ 不换行 */
        $block = ['div','table','thead','tbody','tfoot','tr','td','th','fieldset','legend','form','section','article',
                  'header','footer','nav','aside','main','ul','ol','li','dl','dt','dd','h1','h2','h3','h4','h5','h6',
                  'p','hr','br','colgroup','col','caption','optgroup','iframe','figure','figcaption','details','summary'];
        $void  = ['br','hr','img','input','col','meta','link','source','area','base','embed','param','track','wbr'];
        $raw   = ['pre','textarea','script','style'];   /* 内部空白有意义 ⇒ 原样 */

        $pad = str_repeat(' ', max(1, $indentSize));
        $len = strlen($html);
        $i = 0; $depth = 0; $rawTag = null;
        $lines = [''];            /* 当前行缓冲数组 */
        $add = function (string $s) use (&$lines) { $lines[count($lines) - 1] .= $s; };
        $nl = function () use (&$lines, $pad, &$depth) {
            /* 新起一行并预置缩进（稍后若该行无内容则回收） */
            $lines[] = str_repeat(' ', 0);   /* 占位，缩进在 flush 时统一加 */
        };

        while ($i < $len) {
            $lt = strpos($html, '<', $i);
            if ($lt === false) { $add(substr($html, $i)); break; }

            /* ① `<` 前的文本 */
            if ($lt > $i) {
                $txt = substr($html, $i, $lt - $i);
                if ($rawTag !== null) { $add($txt); }                    /* 原生区：原样 */
                else { $add($txt); }                                     /* 普通文本：**原样跟着当前行** */
            }
            /* ② 注释 */
            if (substr($html, $lt, 4) === '<!--') {
                $end = strpos($html, '-->', $lt);
                $end = ($end === false) ? $len : ($end + 3);
                $seg = substr($html, $lt, $end - $lt);
                if ($rawTag === null) { $nl(); }
                $add($seg);
                if ($rawTag === null) { $nl(); }
                $i = $end;
                continue;
            }
            $gt = strpos($html, '>', $lt);
            if ($gt === false) { $add(substr($html, $lt)); break; }
            $tag = substr($html, $lt, $gt - $lt + 1);
            if (!preg_match('/^<\/?\s*([a-zA-Z][a-zA-Z0-9]*)/', $tag, $m)) { $add($tag); $i = $gt + 1; continue; }
            $name = strtolower($m[1]);
            $isClose = (bool) preg_match('/^<\s*\//', $tag);
            $isSelf  = (substr(rtrim($tag, '>'), -1) === '/') || in_array($name, $void, true);
            $isBlock = in_array($name, $block, true);

            if ($rawTag !== null) {
                /* 原生区内：**原样拼接**；仅在闭合该原生标签时才退出 */
                $add($tag);
                if ($isClose && $name === $rawTag) { $rawTag = null; }
                $i = $gt + 1;
                continue;
            }

            if ($isClose) {
                if ($isBlock) { $depth = max(0, $depth - 1); $nl(); $add($tag); $nl(); }
                else { $add($tag); }                                     /* 行内闭合：紧贴 */
            } elseif ($isSelf) {
                if ($isBlock) { $nl(); $add($tag); $nl(); }
                else { $add($tag); }
            } else {
                if ($isBlock) { $nl(); $add($tag); $depth++; }
                else { $add($tag); }
                if (in_array($name, $raw, true)) { $rawTag = $name; }
            }
            $i = $gt + 1;
        }

        /* ③ 回收：去掉空行、按层级补缩进（**用"闭合层级"近似**：行首是闭合标签则减一层） */
        $out = [];
        $lvl = 0;
        foreach ($lines as $ln) {
            $t = trim($ln);
            if ($t === '') { continue; }
            $isCloseLine = (bool) preg_match('/^<\//', $t);
            $use = $lvl - ($isCloseLine ? 1 : 0);
            $out[] = str_repeat($pad, max(0, $use)) . $t;
            /* 更新层级：以该行的开合净差为准 */
            $open  = preg_match_all('/<([a-zA-Z][a-zA-Z0-9]*)\b[^>]*?(\/?)>(?!.*<\/\1>)/', $t);   /* 近似 */
            if (preg_match('/^<!--/', $t)) { /* 注释不改变层级 */ }
            elseif ($isCloseLine) { /* 已在上面减过 */ }
        }
        /* 简单稳定的缩进：重扫一遍，按"遇到块级开标签 +1 / 闭标签 -1"逐行给缩进 */
        $res = [];
        $d = 0;
        foreach ($out as $ln) {
            $t = ltrim($ln);
            $first = '';
            if (preg_match('/^<(\/?)([a-zA-Z][a-zA-Z0-9]*)/', $t, $fm)) { $first = strtolower($fm[2]); }
            $closing = (strpos($t, '</') === 0);
            if ($closing && in_array($first, $block, true)) { $d = max(0, $d - 1); }
            $res[] = str_repeat($pad, $d) . $t;
            /* 该行以块级开标签且未在同一行闭合 ⇒ 下一层 */
            if (!$closing && in_array($first, $block, true)
                && !preg_match('/<\/' . preg_quote($first, '/') . '>\s*$/', $t)
                && !in_array($first, $void, true)) {
                $d++;
            }
        }
        return implode("\n", $res);
    }

    /**
     * 🧩 **混合模式渲染**：用户 HTML 原样 + 在 `data-cid` 处注入控件内容
     *   ★ 实现：正则替 **每个 `data-cid="X"` 元素的【内部】** —— 用 DOM 无法在 PHP 侧做 ⇒ 用
     *     **"占位符替换"**：把 `<tag ... data-cid="X" ...>…</tag>` 的**内容**换成控件渲染体。
     *   ★ 特点：**保留原元素本身**（含其 class/style ⇒ 用户排版生效），只替换其**内部内容**。
     *   ★ 容器型：把布局 style **并入**原元素 style（用户 style 在前 ⇒ 其优先）
     */
    private static function renderMixed(string $html, array $layout, callable $render): string
    {
        $controls = (array) ($layout['controls'] ?? []);
        /* ⚠️🔴 **必须同时处理两种锚点**（颜如栅 2026-09-15 · 老路实测报「预览不显示」）：
           · `data-cid="X"`（新 · 混合模式手写排版）
           · `data-ctl="X"`（旧 · 真实业务表单，如客户投诉单 15 个全是 `data-ctl`）
           ⇒ 首版只处理 `data-cid` ⇒ **旧格式表单在运行期也不显示**（同一根因）。
           ★ 处理顺序：**先 `data-ctl`（空 span ⇒ 直接替换该 span）**，再 `data-cid`（替换元素内容）。
             —— 因为替换 `data-ctl` span 会改变外层 HTML 结构，放在前面更稳。 */
        $out = $html;
        foreach (array_merge(['ctl'], ['cid']) as $__kind) {
            foreach ($controls as $cid => $c) {
                $cid = (string) $cid;
                if (!is_array($c)) { continue; }
                $key = 'data-' . $__kind . '="' . $cid . '"';
                $pos = strpos($out, $key);
                if ($pos === false) { continue; }
                $lt = strrpos(substr($out, 0, $pos), '<');
                if ($lt === false) { continue; }
                if (!preg_match('/^<([a-zA-Z][a-zA-Z0-9]*)/', substr($out, $lt), $m)) { continue; }
                $tag = $m[1];
                $openEnd = strpos($out, '>', $pos);
                if ($openEnd === false) { continue; }
                $selfClose = (substr($out, $openEnd - 1, 1) === '/');
                /* 📌 **`data-ctl` 是【自闭合/空元素】锚点**（`<span data-ctl="X"></span>`）
                   ⇒ 语义 = **"控件渲染在这里"** ⇒ 用**控件渲染体替换整个元素**（不是替换其内容）。 */
                if ($__kind === 'ctl' || $selfClose) {
                    $closeIdx = -1;
                    if (!$selfClose) {
                        $depth = 1; $i = $openEnd + 1; $len = strlen($out);
                        while ($i < $len) {
                            $nOpen = strpos($out, '<' . $tag, $i);
                            $nClose = strpos($out, '</' . $tag, $i);
                            if ($nClose === false) { break; }
                            if ($nOpen !== false && $nOpen < $nClose) { $depth++; $i = $nOpen + 1 + strlen($tag); }
                            else { $depth--; if ($depth === 0) { $closeIdx = $nClose; break; } $i = $nClose + 2 + strlen($tag); }
                        }
                    }
                    $endPos = $selfClose ? ($openEnd + 1) : ($closeIdx >= 0 ? ($closeIdx + strlen('</' . $tag . '>')) : ($openEnd + 1));
                    $body = (string) $render($cid, $c);
                    $out = substr($out, 0, $lt) . $body . substr($out, $endPos);
                    continue;
                }
                /* `data-cid` ⇒ **保留用户元素本身**，只替换其内部内容 */
                $depth = 1; $i = $openEnd + 1; $len = strlen($out); $closeIdx = -1;
                while ($i < $len) {
                    $nOpen = strpos($out, '<' . $tag, $i);
                    $nClose = strpos($out, '</' . $tag, $i);
                    if ($nClose === false) { break; }
                    if ($nOpen !== false && $nOpen < $nClose) { $depth++; $i = $nOpen + 1 + strlen($tag); }
                    else { $depth--; if ($depth === 0) { $closeIdx = $nClose; break; } $i = $nClose + 2 + strlen($tag); }
                }
                if ($closeIdx < 0) { continue; }
                $isCtn = self::isCtnType((string) ($c['type'] ?? ''));
                if ($isCtn) {
                    $innerNow = substr($out, $openEnd + 1, $closeIdx - $openEnd - 1);
                    $hasChildAnchor = (strpos($innerNow, 'data-ctl=') !== false || strpos($innerNow, 'data-cid=') !== false);
                    if (!$hasChildAnchor) {
                        $body = '';
                        foreach ((array) ($c['children'] ?? []) as $k) {
                            if (is_string($k) && isset($controls[$k])) { $body .= self::renderNode($k, $controls, $render); }
                        }
                        if ($body !== '') { $out = substr($out, 0, $openEnd + 1) . $body . substr($out, $closeIdx); }
                    }
                    $st = self::containerStyle($c);
                    if ($st !== '') { $out = self::mergeStyleInto($out, $cid, $st, 'cid'); }
                } else {
                    $body = (string) $render($cid, $c);
                    $out = substr($out, 0, $openEnd + 1) . $body . substr($out, $closeIdx);
                }
            }
        }
        return $out;
    }

    /** 把布局 style 并入某 cid 元素的 style 属性（**用户 style 在前 ⇒ 其优先**；无 style 则新建）
     *  @param string $kind 'cid' 或 'ctl'（**两种锚点都支持** —— 见 renderMixed 的说明） */
    private static function mergeStyleInto(string $html, string $cid, string $extra, string $kind = 'cid'): string
    {
        $key = 'data-' . $kind . '="' . $cid . '"';
        $pos = strpos($html, $key);
        if ($pos === false) { return $html; }
        $lt = strrpos(substr($html, 0, $pos), '<');
        if ($lt === false) { return $html; }
        $gt = strpos($html, '>', $pos);
        if ($gt === false) { return $html; }
        $tagStr = substr($html, $lt, $gt - $lt + 1);
        if (preg_match('/style="([^"]*)"/i', $tagStr, $sm)) {
            $new = preg_replace('/style="[^"]*"/i', 'style="' . $sm[1] . ($sm[1] !== '' ? ';' : '') . $extra . '"', $tagStr, 1);
        } else {
            $new = preg_replace('/^<([a-zA-Z][a-zA-Z0-9]*)/', '<$1 style="' . $extra . '"', $tagStr, 1);
        }
        return substr($html, 0, $lt) . $new . substr($html, $gt + 1);
    }

    /** 容器布局 style（与设计器 `containerInlineStyle` 同源口径） */
    private static function containerStyle(array $c): string
    {
        $type = (string) ($c['type'] ?? '');
        $st = ['display:flex', 'flex-flow:wrap'];
        $dmap = ['row' => 'row', 'col' => 'column', 'row-rev' => 'row-reverse', 'col-rev' => 'column-reverse'];
        $dir = (string) ($c['layout_dir'] ?? '');
        $st[] = 'flex-direction:' . ($dmap[$dir] ?? ($type === 'col' ? 'column' : 'row'));
        $w = trim((string) ($c['ctn_w'] ?? ''));
        $st[] = 'width:' . ($w !== '' ? $w : ($type === 'row_container' ? '100%' : '25%'));
        $h = trim((string) ($c['ctn_h'] ?? ''));
        if ($h !== '') { $st[] = 'height:' . $h; }
        else {
            $mh = trim((string) ($c['ctn_minh'] ?? ''));
            $st[] = 'min-height:' . ($mh !== '' ? $mh : ($type === 'row_container' ? '36px' : '10px'));
        }
        $mw = trim((string) ($c['ctn_minw'] ?? ''));
        if ($mw !== '') { $st[] = 'min-width:' . $mw; }
        elseif ($type !== 'row_container') { $st[] = 'min-width:20px'; }
        return implode(';', $st);
    }

    /* ═══════════════════════════════════════════════════════════════════════════
     * 🔴 DM-S6-Q2（填无漏 2026-09-13）· 页面容器「页内嵌页」= 递归子树注入
     * ---------------------------------------------------------------------------
     * 设计（承 Q2 方案 · 候选 C：复用 ②R 父子树，**不造第二个渲染器**）：
     *   ① 壳（`FormControls::render('subpage')`）产出 `<div class="f-subpage" data-bind-form="<代号>">
     *      …<div class="fsp-body"></div></div>` ⇒ **fsp-body = 承载位**
     *   ② 本方法：把【另一张 form_defs 的控件子树】递归渲染后**填进承载位**
     *   ③ 注入顺序：**先填子树（内层）⇒ 再注入本层锚点**（否则本层替换会吃掉子树里的锚点）
     *   ④ ★ 活引用（S2）：子树 **实时读库**（非快照）⇒ 子表改了，引用方自动跟
     *   ⑤ ★ 环检测（S4）+ 深度上限（S5）：防 A 嵌 B、B 嵌 A ⇒ 无限递归
     *   ⑥ ★ 与既有渲染【并存】：无 `data-bind-form` 的 subpage（空壳）⇒ 什么都不填（安全）
     * ═══════════════════════════════════════════════════════════════════════════ */

    /** 取某表单的 layout（活引用 · 实时读库）；失败返回 null */
    public static function loadSubLayout(string $code, ?callable $fetcher = null): ?array
    {
        if ($code === '') { return null; }
        if ($fetcher !== null) { $raw = $fetcher($code); }
        else { $raw = self::fetchLayoutFromDb($code); }
        if (!is_array($raw) || $raw === []) { return null; }
        if (!self::isV2($raw)) { return null; }   // 只接受 v2 形态（有 html/_v）
        return $raw;
    }

    /** 默认取数：从 form_defs 读 layout（活引用） */
    protected static function fetchLayoutFromDb(string $code): array
    {
        try {
            if (!class_exists('db') && !function_exists('db')) {
                /* 🔧 2026-11-11：无全局 db() 时的兜底也走统一数据层，
                   随 database.ini 的 driver 切换，不再硬编码 ceyuan.db。 */
                require_once __DIR__ . '/Database.php';
                $pdo = Database::pdo();
                $st = $pdo->prepare('SELECT layout FROM form_defs WHERE code = ? LIMIT 1');
                $st->execute([$code]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                return $row ? (json_decode((string) $row['layout'], true) ?: []) : [];
            }
            $fn = 'db';
            $pdo = function_exists('db') ? db() : null;
            if (is_object($pdo)) {
                $st = $pdo->prepare('SELECT layout FROM form_defs WHERE code = ? LIMIT 1');
                $st->execute([$code]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                return $row ? (json_decode((string) $row['layout'], true) ?: []) : [];
            }
        } catch (Throwable $e) {
            return [];
        }
        return [];
    }

    /**
     * 递归注入：把 subpage 的子树填进其承载位
     * @param string   $html      当前层 html（已含 data-ctl 锚点与 subpage 壳）
     * @param array    $controls  当前层控件表
     * @param callable $render    控件渲染器（$cid, $ctl, $isSub）=> html
     * @return string             注入子树后的 html
     */
    public static function injectSubpages(string $html, array $controls, callable $render, array $opt = []): string
    {
        $maxDepth = (int) ($opt['max_depth'] ?? 3);
        $depth    = (int) ($opt['depth'] ?? 0);
        $chain    = (array) ($opt['chain'] ?? []);   // ★ 环检测：祖先 form code 链
        $fetcher  = $opt['fetcher'] ?? null;

        if ($depth >= $maxDepth) { return $html; }    // ★ 深度上限

        /* 逐个找 subpage 壳：以其 `data-bind-form` 与承载位 `fsp-body` 配对注入
           ⚠️ 只处理【空承载位】（`<div class="fsp-body"></div>`）⇒ 幂等、不重复注入
           🔴🔴 正则修正（本席 2026-09-13 端到端实测发现）：
             原写 `…([\s\S]*?)<\/div>\s*<\/div>` —— **要求恰好 2 个闭合 div**，
             但【真实产物链】是 `.f-ctl-cell > .field > .f-subpage` ⇒ 壳后跟 **3 个** `</div>`
             ⇒ ★ **正则跨越到外层闭合** ⇒ **匹配错位 ⇒ 承载位为空（子树填不进去）**
             ⇒ 实证：服务端 HTML 实测 `<div class="fsp-body"></div></div></div>`
             ⇒ 修法：**只匹配到壳自身的 `</div>`**（承载位之后紧跟壳的闭合），**不多吃**
             —— 用 `(<div class="fsp-body"></div>)` 作【锚点】精确替换，不再跨层匹配
           ★ 同上：隔离测试（入参无外层包裹）【测不出】此错 —— 属"合成结构 ≠ 真实结构"同类 */
        $html = preg_replace_callback(
            '/<div class="f-subpage"((?:[^>]*?))data-bind-form="([^"]*)"([^>]*?)>.*?<div class="fsp-body"><\/div>/s',
            function ($m) use ($controls, $render, $opt, $maxDepth, $depth, $chain, $fetcher) {
                $full   = $m[0];
                $bCode  = htmlspecialchars_decode($m[2], ENT_QUOTES);
                if ($bCode === '') { return $full; }                 // 空壳 ⇒ 不填
                if (in_array($bCode, $chain, true)) {                 // ★ 环检测
                    return str_replace('<div class="fsp-body"></div>',
                        '<div class="fsp-body"><div class="fsp-err">⚠️ 检测到循环引用（' . htmlspecialchars($bCode, ENT_QUOTES) . '）</div></div>', $full);
                }
                $sub = self::loadSubLayout($bCode, $fetcher);
                if ($sub === null) {
                    return str_replace('<div class="fsp-body"></div>',
                        '<div class="fsp-body"><div class="fsp-err">⚠️ 未找到子表单：' . htmlspecialchars($bCode, ENT_QUOTES) . '</div></div>', $full);
                }
                $subControls = (array) ($sub['controls'] ?? []);
                $subHtml     = (string) ($sub['html'] ?? '');
                /* ① 先【递归】处理子层自己的 subpage（深度 +1，链加本层） */
                $subHtml = self::injectSubpages($subHtml, $subControls, $render, [
                    'max_depth' => $maxDepth, 'depth' => $depth + 1,
                    'chain' => array_merge($chain, [$bCode]), 'fetcher' => $fetcher,
                ]);
                /* ② 再把子层锚点注入成真控件 */
                $subHtml = self::injectControls($subHtml, $subControls, function ($cid, $ctl) use ($render) {
                    return (string) $render($cid, $ctl, true);
                });
                /* ③ 填进承载位（★ 只填空承载位 ⇒ 幂等） */
                return str_replace('<div class="fsp-body"></div>',
                    '<div class="fsp-body">' . $subHtml . '</div>', $full);
            },
            $html
        );
        return $html;
    }

    /** 校验 + 补默认：锚点与 controls 一致、控件类型合法、变量白名单 */
    public static function normalize(array $def): array
    {
        $def['_v'] = self::VERSION;
        $def['html'] = (string) ($def['html'] ?? '');
        $def['css'] = (string) ($def['css'] ?? '');
        $def['script'] = (string) ($def['script'] ?? '');
        $def['flow_id'] = (int) ($def['flow_id'] ?? 0);
        $def['controls'] = (array) ($def['controls'] ?? []);
        $def['rules'] = (array) ($def['rules'] ?? []);
        $def['subs'] = (array) ($def['subs'] ?? []);
        /* 🧊 DM-S6 · **方案 A 的 tree / order 键【保存活】**（颜如栅 2026-09-14 · 老路令「走 A（纯 div + 数据树嵌套）」）
           ⚠️ 同 life/page 键教训：`normalize` 逐键重建 ⇒ **未列出的键保存时静默丢弃**
              ⇒ 若不加这三行 ⇒ **打开表单再保存，tree 标记丢光 ⇒ 退回旧渲染**（实测风险）。
           ★ `tree`：0/1 打标（1 = 走数据树渲染）
           ★ `order`：顶层渲染顺序（设计器插入序；字符串数组，清洗为"只含存在的 cid"在下面做） */
        $def['tree'] = ((int) ($def['tree'] ?? 0) === 1) ? 1 : 0;
        $def['order'] = array_values(array_filter((array) ($def['order'] ?? []), 'is_string'));
        /* 🔴 DM-S6 甲档·第1批（颜如栅 2026-09-14 · 老路批「甲」）· 页面级定义【保存活】
         * 由来（同 life 键教训）：normalize 逐键重建 $def ⇒ 未列出的键【保存时静默丢弃】。
         * 口径：白名单化 —— 只留 id/width/height 三个字符串（空串=未定义 ⇒ 运行期走既有默认，零回归）。 */
        $pg = (array) ($def['page'] ?? []);
        $def['page'] = [
            'id'     => trim((string) ($pg['id'] ?? '')),
            'width'  => trim((string) ($pg['width'] ?? '')),
            'height' => trim((string) ($pg['height'] ?? '')),
            /* 单位独立保存：防"先填数字后选单位"丢值（颜如栅 2026-09-14 实测缺陷） */
            'widthUnit'  => in_array((string) ($pg['widthUnit'] ?? ''), ['%', 'px'], true) ? (string) ($pg['widthUnit'] ?? '') : 'px',
            'heightUnit' => in_array((string) ($pg['heightUnit'] ?? ''), ['%', 'px'], true) ? (string) ($pg['heightUnit'] ?? '') : 'px',
            /* 📐 DM-S6 · **布局档位**（颜如栅 2026-09-14 · 承老路「把"表单画布尺寸"做成可选的【布局档位】：
               400 ｜ 600 ｜ 800 ｜ 1280 ｜ A4（210×297mm 纸张）⇒ 选中后画布按该尺寸呈现 ⇒ 设计时就看到真实宽度」）
               ★ 与"弹窗档位"（`open_size`：d300/d400/d600/d800/d1280）**语义不同**：
                 · `open_size` = 该表单**从 APP 入口打开时的弹窗宽**（运行时容器宽度）
                 · `page.size` = **设计/运行时的画布尺寸档**（所见即所得的基准，含 A4 纸张）
               ★ 白名单化：只认 5 个合法档（空串=未选 ⇒ 走既有自适应，零回归）。 */
            'size' => in_array((string) ($pg['size'] ?? ''), ['400', '600', '800', '1280', 'a4'], true) ? (string) $pg['size'] : '',
        ];
        /* 🧮 DM-S6 甲档·第2批（颜如栅 2026-09-14）· 【表单级】控件样式默认【保存活】
         * labelPos：row（横向·既有默认）/ col（纵向）；defaultWidth：六档（缺省 1/1=整行 ⇒ 零回归）。
         * 白名单化（同 page 口径）：非法值一律回落默认，防脏值进渲染链。 */
        $fm = (array) ($def['form'] ?? []);
        $def['form'] = [
            'labelPos'     => in_array((string) ($fm['labelPos'] ?? ''), ['row', 'col'], true) ? (string) $fm['labelPos'] : 'row',
            'defaultWidth' => in_array((string) ($fm['defaultWidth'] ?? ''), ['1/1', '1/2', '1/3', '2/3', '1/4', '3/4'], true) ? (string) $fm['defaultWidth'] : '1/1',
            /* 🧩 DM-S6 遗留清·sections 开关（颜如栅 2026-09-14）：分区外壳 on（默认·既有行为）/ off（运行页不显示分区壳，字段照常） */
            'sections'     => in_array((string) ($fm['sections'] ?? ''), ['on', 'off'], true) ? (string) $fm['sections'] : 'on',
            /* 🧮 DM-S6 · 12 分栅格契约开关（颜如栅 2026-09-14 · 老路授权改契约）
             * 「4 列也是 12 列的原型：label 1 分 + 输入 2 分 = 3 分，4 列 = 12 分」
             * ⇒ `'12'` = 该表单走 12 分栅格（新契约）；`''`/缺省 = 旧 4 列（**既有 APP 零影响**，遇一个改一个）。 */
            'grid'         => ((string) ($fm['grid'] ?? '')) === '12' ? '12' : '',
        ];
        /* 🔴 DM-S6-Q5（填无漏 2026-09-13）· life 键【保存活】
         * 由来（★ 主动应用 C1 教训）：normalize 逐键重建 $def ⇒ 未列入本处的键【保存时被静默丢弃】。
         *   Q5 的结构化生命周期落 layout.life ⇒ 必须在归一化出口保留，否则「挂事件」配了等于没配。
         * 口径：白名单化 —— 只留合法 on（mount/resize）+ 非空 do + enabled 标志；
         *       与运行期白名单（form.php 只编译 mount/resize）【严格对齐】。
         */
        $cleanLife = [];
        foreach ((array) ($def['life'] ?? []) as $lf) {
            if (!is_array($lf)) { continue; }
            $on = (string) ($lf['on'] ?? '');
            /* 🔴 白名单化 —— 只留合法 on + 非空 do + enabled 标志；与运行期白名单（form.php）【严格对齐】。
               🧮 DM-S6 子表第三批（颜如栅 2026-09-14）：扩展子表 6 事件 ⇒ 与 form.php 编译名单一致：
                 st_sum 汇总计算后 ｜ st_value 值更新后 ｜ st_focusout 焦点失去后
                 st_rowadd 行新增后 ｜ st_rowdel 行删除后 ｜ st_dblclick 单元格双击
               ⚠️ 教训：首版只扩了运行期与设计器、**漏了本处归一化白名单** ⇒ 事件被静默丢弃、注册表为空。 */
            /* ⚡ DM-S6 · **补事件白名单**（颜如栅 2026-09-14 · 承老路「还有 ready、onload、before、after 等事件」）
               ★ 新增三个：
                 · `ready`         —— **控件级**：该控件渲染完成后（归 `events`，不归 `life`）
                 · `before_submit` —— **表单级**：提交前（**`return false` 可阻止提交**）
                 · `after_submit`  —— **表单级**：提交成功后
               ★ **不加 `onload`** —— 与既有 `mount`（表单挂载后）**语义重复** ⇒ 避免两套同义机制（老路口径：不重复造）。
               ⚠️ 白名单**三处必须一致**：① 本处归一化 ② 设计器 `LIFE_EVENTS` ③ 运行期 `form.php`（承 #981/#999）。 */
            $__lifeOn = ['mount', 'resize', 'st_sum', 'st_value', 'st_focusout', 'st_rowadd', 'st_rowdel', 'st_dblclick',
                         'before_submit', 'after_submit'];
            if (!in_array($on, $__lifeOn, true)) { continue; }
            $cleanLife[] = [
                'on' => $on,
                'do' => (string) ($lf['do'] ?? ''),
                'enabled' => (int) ($lf['enabled'] ?? 1) === 0 ? 0 : 1,
            ];
        }
        $def['life'] = $cleanLife;

        /* ⚡ DM-S6 · **控件事件「保存活」**（颜如栅 2026-09-14 · 承老路「我想给控件写个事件，比如文本框的 input 事件」
           ＋ 老路选 (d)「按钮控件 + 控件事件配置」都做）
           ----------------------------------------------------------------------------------
           ★ 结构：`layout.events = [ { cid, on, do, enabled } ]` —— **按控件配事件**（与全局 life 分工不同）：
             · `life`   = **表单级/子表级**生命周期（mount / resize / st_*）
             · `events` = **控件级**事件（input / change / blur / focus / click / keydown / keyup / enter …）
           ★ `do` = 事件触发时执行的 **JS 代码字符串**（由运行期统一绑 `addEventListener` 执行）。
           ★ ⚠️ **白名单必须与设计器 + 运行期三处一致**（承 #981/#999 教训：漏一处 ⇒ 静默丢弃）。 */
        $cleanEvents = [];
        $__evOn = ['input', 'change', 'blur', 'focus', 'click', 'dblclick',
                   'keydown', 'keyup', 'enter', 'mouseenter', 'mouseleave',
                   'ready'];
        foreach ((array) ($def['events'] ?? []) as $ev) {
            if (!is_array($ev)) { continue; }
            $on = (string) ($ev['on'] ?? '');
            $cidE = trim((string) ($ev['cid'] ?? ''));
            if ($cidE === '' || !in_array($on, $__evOn, true)) { continue; }
            $cleanEvents[] = [
                'cid'     => $cidE,
                'on'      => $on,
                'do'      => (string) ($ev['do'] ?? ''),
                'enabled' => (int) ($ev['enabled'] ?? 1) === 0 ? 0 : 1,
                /* 🫧 **冒泡控制**（颜如栅 2026-09-14 · 承老路「是否过滤冒泡什么的」）
                   `self`（默认）= 仅【目标元素自身】触发（`ev.target === el`）—— 防"点容器里任何子元素都触发"
                   `bubble`       = 含冒泡（子元素触发也执行）—— 旧行为
                   `stop`         = 触发后阻止冒泡（`ev.stopPropagation()`）
                   ⚠️ 白名单化：非法值回落 `self`（**安全默认**：宁少触发、不多触发）。 */
                'bubble'  => in_array((string) ($ev['bubble'] ?? 'self'), ['self', 'bubble', 'stop'], true)
                             ? (string) ($ev['bubble'] ?? 'self') : 'self',
            ];
        }
        $def['events'] = $cleanEvents;

        /* 🔴 DM-S6-C1 第 2 步（填无漏 2026-09-13）· 共享数据总线「命名空间」统一封装
         * -----------------------------------------------------------------------
         * 由来（承 C1 方案 §三 第 2 步 · 本席实测已证"总线三要素运行期可用"）：
         *   我方原有 4 个「数据流原语」各自为政 ——
         *     ① layout.rules（条件规则：写一处 → 多目标响应）
         *     ② data_source（跨表取值：form:代号:字段）
         *     ③ FormVars（{{变量}} 白名单注入）
         *     ④ Form API（运行期 get/set/onChange）
         *   ⇒ 缺的是【统一命名空间】：一个具名「共享变量」可被多组件读写，而不用各写各的。
         * 口径（零 DDL · 落 layout.bus）：
         *   `layout.bus = { 变量名: { def:'默认值', label:'显示名' } }`
         *   ⇒ 变量名白名单化（仅 [A-Za-z_][A-Za-z0-9_]* 且 ≤64 字符）
         *   ⇒ def 为字符串默认值（运行期由 Form 侧持有初值）
         * 与既有原语关系：**不替代**，而是**在其上加一层具名引用**
         *   （rules 的 field 仍可为控件名；bus 变量供"无控件承载的中间量"使用）
         */
        $cleanBus = [];
        foreach ((array) ($def['bus'] ?? []) as $bname => $bspec) {
            $bname = (string) $bname;
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $bname) || strlen($bname) > 64) { continue; }
            if (!is_array($bspec)) { $bspec = ['def' => (string) $bspec]; }
            $cleanBus[$bname] = [
                'def' => (string) ($bspec['def'] ?? ''),
                'label' => (string) ($bspec['label'] ?? $bname),
            ];
        }
        $def['bus'] = $cleanBus;

        /* 🔴 DM-S6-C1 第 3 步（填无漏 2026-09-13）· 跨组件绑定表（变量 ↔ 控件）
         * 由来（★ 第三次主动应用 C1 教训）：normalize 逐键重建 $def ⇒ 未列入本处的键【保存时被静默丢弃】。
         *   ⇒ 若不加 `$def['bind']` ⇒ 绑定配了等于没配（**与 life/bus 同型**）。
         * 口径：白名单化 ——
         *   · `var`     须命中已注册的 bus 变量（`$cleanBus` 的键）⇒ 防绑到不存在的量
         *   · `control` 须命中控件 id（`$def['controls']` 的键）⇒ 防绑到不存在的控件
         *   · `mode`    仅允许 two / in / out（缺省 two）
         *   ⇒ 与运行期（form.php 只认这三种 mode）【严格对齐 —— 三处对齐纪律】
         */
        $cleanBind = [];
        foreach ((array) ($def['bind'] ?? []) as $bd) {
            if (!is_array($bd)) { continue; }
            $bv = (string) ($bd['var'] ?? '');
            $bc = (string) ($bd['control'] ?? '');
            if (!isset($cleanBus[$bv]) || !isset($def['controls'][$bc])) { continue; }
            $bm = (string) ($bd['mode'] ?? 'two');
            if (!in_array($bm, ['two', 'in', 'out'], true)) { $bm = 'two'; }
            $cleanBind[] = ['var' => $bv, 'control' => $bc, 'mode' => $bm];
        }
        $def['bind'] = $cleanBind;

        // 规则归一化：只保留合法 op/action + 字段/目标存在于控件
        $ctlNames = [];
        foreach ($def['controls'] as $ctl) { $n = (string) ($ctl['name'] ?? ''); if ($n !== '') { $ctlNames[$n] = true; } }
        $ops = ['eq', 'neq', 'gt', 'lt', 'contains', 'empty', 'not_empty'];
        /* 🔴 DM-S6-C1 第 1 步（填无漏 2026-09-13）· 白名单补同步（C1 数据总线"接线即有"第一块）
         * -----------------------------------------------------------------------
         * 由来（本席三方对照实测 · 真缺陷）：
         *   · 设计器面板已提供 7 个 action（form-designer.php:1023
         *     = show / hide / required / readonly / disabled / set_value / clear_value），
         *     且 L1036 已为 set_value 渲染「赋值」输入框 ⇒ 用户能配
         *   · 运行期已实现 7 个（form.php 的 fdApplyRules：set_value 写值并派发 change、
         *     clear_value 清值并派发 change）⇒ 运行期能跑
         *   · 🔴 唯 normalize 白名单只 4 个 ⇒ 下方 continue 整条丢弃
         * ⇒ ★ 三者对照 ⇒ 不是安全约束，是「白名单未同步」（本席已核历史动因：无安全设计痕迹）
         * ⇒ ★ 后果：用户在设计器配了「赋值为」⇒ 保存时被静默丢弃 = 又一处"配了没生效"
         * 口径：白名单与设计器面板 / 运行期三者对齐（7 项）。
         * ⚠️ 仍保留白名单机制本身（防任意 action 落库）⇒ 只是补齐已知实现的 3 项。
         */
        $acts = ['show', 'hide', 'required', 'readonly', 'disabled', 'set_value', 'clear_value'];
        $cleanRules = [];
        foreach ($def['rules'] as $rule) {
            if (!is_array($rule) || !isset($rule['when'], $rule['then'])) { continue; }
            $w = $rule['when']; $t = $rule['then'];
            $wf = (string) ($w['field'] ?? ''); $op = (string) ($w['op'] ?? 'eq');
            $ta = (string) ($t['action'] ?? 'show'); $tg = (string) ($t['target'] ?? '');
            if ($wf === '' || $tg === '' || !isset($ctlNames[$wf]) || !isset($ctlNames[$tg])) { continue; }
            if (!in_array($op, $ops, true)) { $op = 'eq'; }
            if (!in_array($ta, $acts, true)) { continue; }
            /* 🔴 DM-S6-C1 第 1 步（填无漏 2026-09-13）· then.value 补留存
             * 由来（与上面白名单同族 · 本席实测挖出）：
             *   · 设计器已为 set_value 渲染「赋值」输入框（form-designer.php:1036）
             *   · 运行期已读 r.then.value（form.php fdApplyRules: `tf.value=r.then.value||""`）
             *   · 🔴 但此处原先【只写 action/target，不写 value】⇒ 赋值内容被静默丢弃
             * ⇒ ★ 后果：即便 action 通过了白名单，set_value 仍【赋空值】= 功能不通
             * 口径：保留 then.value（与设计器面板 / 运行期三者字段对齐）。
             * 注：仅对「需要值」的 action 才有意义（set_value）；其余 action 带空串无害。
             */
            $cleanRules[] = ['when' => ['field' => $wf, 'op' => $op, 'value' => (string) ($w['value'] ?? '')], 'then' => ['action' => $ta, 'target' => $tg, 'value' => (string) ($t['value'] ?? '')]];
        }
        $def['rules'] = $cleanRules;

        // 控件归一化：只保留锚点存在的控件 + 合法类型
        /* 🧊 DM-S6 · **方案 A：树模式下放开"锚点硬约束"**（颜如栅 2026-09-14 · 老路令「走 A（纯 div + 数据树嵌套）」）
           ★ 旧约束：`if (!in_array($cid, $anchors, true)) continue;` —— 控件必须在 html 有 `data-ctl` 锚点，否则丢弃。
           ★ 为何树模式必须放开：**树模式的结构由 `parent`/`children` 承载**（不是 html 锚点）
             ⇒ 容器/控件在 html 里**没有锚点也合法**；若仍按锚点判 ⇒ **整棵树被丢光**（实测风险）。
           ★ 判据改为（二选一）：① 有锚点（旧口径）｜ ② **`tree===1` 且该 cid 出现在 `controls` 键里**（树口径）。
           ⚠️ 兼容：非树模式**原样走旧判据** ⇒ 旧表单零回归。 */
        $__isTree = ((int) ($def['tree'] ?? 0) === 1);
        $anchors = self::anchors($def['html']);
        $clean = [];
        foreach ($def['controls'] as $cid => $ctl) {
            $cid = (string) $cid;
            $type = (string) ($ctl['type'] ?? 'text');
            if (!$__isTree && !in_array($cid, $anchors, true)) { continue; } // 旧：锚点不存在 → 丢弃
            if (!FormControls::exists($type)) { $type = 'text'; }
            $ctl['type'] = $type;
            $clean[$cid] = FormControls::normalizeProps($type, $ctl);
        }
        /* 🔗 树模式：**清洗父子引用**（防脏值：父不存在/自环 ⇒ 视为顶层；子引用不存在的 ⇒ 剔除） */
        if ($__isTree) {
            foreach ($clean as $cid => $ctl) {
                $p = (string) ($ctl['parent'] ?? '');
                if ($p !== '' && (!isset($clean[$p]) || $p === $cid)) { $clean[$cid]['parent'] = ''; }
                $kids = (array) ($ctl['children'] ?? []);
                $clean[$cid]['children'] = array_values(array_filter($kids, function ($k) use ($clean) {
                    return is_string($k) && isset($clean[$k]);
                }));
            }
        }
        $def['controls'] = $clean;
        return $def;
    }

    /** 校验：返回 [ok, errors[]] */
    public static function validate(array $def): array
    {
        $errors = [];
        /* ⚠️ **先校验"会被丢弃的控件"**（颜如栅 2026-09-14 实测发现）：
           `normalize()` 会把【无锚点的控件】直接丢弃 ⇒ 若先 normalize 再校验，**丢弃已成事实**
           ⇒ 报 `ok=true` 但控件**已静默丢失**（用户以为存了）—— 这是**危险语义**。
           ⇒ 本处**在 normalize 之前**先比一次：`入参 controls` vs `normalize 后 controls`，
             差集 = **被丢弃的控件** ⇒ 明确报错（**不静默**）。 */
        $__incoming = array_keys((array) ($def['controls'] ?? []));
        $def = self::normalize($def);
        $__kept = array_keys((array) ($def['controls'] ?? []));
        $__dropped = array_values(array_diff($__incoming, $__kept));
        /* 🧊 DM-S6 · **方案 A：树模式放开锚点校验**（颜如栅 2026-09-14 · 老路报「保存（已被闸门拒绝）失败：
           布局校验失败：控件 r1 无对应锚点…」）
           ★ 根因：**我只改了 `normalize()` 的锚点约束，漏了 `validate()` 里同样的检查** ⇒ 保存被闸门拒。
           ★ 树模式判据：结构由 `parent`/`children` 承载 ⇒ **html 可为空、锚点可不存** ⇒ 跳过锚点检查。
           ★ 非树模式：**原样保留 + 把"被丢弃"显式报错**（旧表单零回归，但不再静默丢）。 */
        $__isTree = ((int) ($def['tree'] ?? 0) === 1);
        if (!$__isTree) {
            if ($def['html'] === '') { $errors[] = 'html 不能为空'; }
            $anchors = self::anchors($def['html']);
            foreach ($anchors as $a) {
                if (!isset($def['controls'][$a])) { $errors[] = "锚点 {$a} 缺控件定义"; }
            }
            foreach ($__dropped as $cid) { $errors[] = "控件 {$cid} 无对应锚点（会被丢弃）"; }
        } else {
            /* 树模式的等价校验：每个非顶层控件必须有一个真实存在的父，且父确实把它列进 children */
            $ctls = $def['controls'];
            foreach ($ctls as $cid => $c) {
                $p = (string) ($c['parent'] ?? '');
                if ($p !== '') {
                    if (!isset($ctls[$p])) { $errors[] = "控件 {$cid} 的父 {$p} 不存在"; }
                    elseif (!in_array($cid, (array) ($ctls[$p]['children'] ?? []), true)) {
                        $errors[] = "控件 {$cid} 未列在其父 {$p} 的 children 中";
                    }
                }
            }
        }
        // 变量白名单检查（html/控件 label 中的 {{xxx}}）
        foreach (['html', 'css', 'script'] as $field) {
            if (preg_match_all('/\{\{\s*([a-z0-9_.]+)\s*\}\}/i', (string) $def[$field], $m)) {
                foreach ($m[1] as $var) {
                    if (!FormVars::allowed(strtolower($var))) { $errors[] = "非法变量 {{{$var}}}"; }
                }
            }
        }
        return [empty($errors), $errors];
    }
}
