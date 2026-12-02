<?php
/**
 * FormScriptAiService.php — 🤖 AI 生成「表单 JS 脚本」（颜如栅 2026-09-15 · 承老路「② AI 生成脚本」）
 * ---------------------------------------------------------------------------------------------
 * ★ 定位：设计器「💻 脚本」弹窗里的「🤖 AI 生成」按钮 ⇒ 后端按**当前表单结构**生成脚本草案。
 * ★ 复刻既有边界（**不重造**）：
 *   · 网关调用**复用** `FormAssistantService` 同款 8080 AI 网关（模型池智能路由）—— 本类独立实现
 *     是为了**不让"表单助手"背生成器的职责**（单一职责），**配置读取口径完全一致**（config/engines.php）。
 *   · **AI 只出草案**：本类**只返回字符串**，**永不写库**（写不写由用户点"保存脚本"决定）——守核心范式。
 * ★ 输入（**上下文注入** ⇒ 让无状态 LLM 懂本表单）：
 *   · 表单代号/名称/实体
 *   · **控件清单**：字段名(name/domId) · 标签 · 类型 · 是否必填 · 已有格式规则 · 已配事件 —— **参数用字段名**
 *   · **可用 API 清单**（Form.get/set/onChange/show/hide/required/readonly/values/onSubmit/bus）
 *   · **可用事件清单**（input/change/blur/focus/click/dblclick/keydown/keyup/enter/mouseenter/mouseleave/ready
 *      ＋表单级 mount/resize/before_submit/after_submit）
 *   · 用户**自然语言需求**（"金额=单价*数量"）
 * ★ 输出：**纯 JS 代码**（不带 markdown 围栏 —— 后端会再剥一次，防模型不听话）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormScriptAiService`（平台级治本）。 */
if (class_exists('FormScriptAiService', false)) { return; }

class FormScriptAiService
{
    /** 取 AI 网关配置（与 FormAssistantService 同源 · config/engines.php · env 可覆盖） */
    private static function gwBase(): string
    {
        $cfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
        return (string) (($cfg['gateway_base'] ?? '') ?: 'http://127.0.0.1/api/ai-gateway/v1');
    }

    /* ⚠️🔴 **鉴权口径（我踩过 · 值得记）**：
       `X-AI-Key` **不是引擎名**（`ceyuan`）—— 而是 `config/engines.php` 的 **`secret`**
       （见既有 `routes/assist.php:59`：`$ekey = (require $cfgFile)['secret'] ?? '...'`）。
       ⚠️ 用错 ⇒ 网关返回 `{"ok":false,"error":{"message":"AI Gateway 鉴权失败"}}`，
       而**我方旧代码只看 `choices[0].message.content`** ⇒ 表现为 **"模型无输出"**（**误导性报错**）。
       ⇒ 本类**两处都修**：① 用 `secret`；② **响应里显式识别 `ok:false` / `error.message` 并透出真实原因**。 */
    private static function gwKey(): string
    {
        $cfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
        $k = (string) ($cfg['secret'] ?? '');
        return $k; // 密钥真源 = config/engines.php（env 注入）；缺失即空，fail-closed
    }

    /** 调 8080 AI 网关（同 FormAssistantService::gatewayAsk 口径） */
    private static function ask(string $engineKey, array $messages, int $maxTokens = 2000): array
    {
        /* ⚠️ 密钥真源 = config/engines.php 的 secret（`$engineKey` 仅作"日志/来源标识"，**不再当密钥用**） */
        $key = self::gwKey();
        $ch = curl_init(self::gwBase() . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . $key],
            CURLOPT_POSTFIELDS => json_encode(['messages' => $messages, 'max_tokens' => $maxTokens], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = (string) curl_error($ch);
        if (function_exists('curl_close')) { @curl_close($ch); }
        if ($cerr !== '') { return ['ok' => false, 'error' => '网关连接失败：' . $cerr]; }
        $j = json_decode((string) $resp, true);
        if (!is_array($j)) { return ['ok' => false, 'error' => '网关返回非 JSON（HTTP ' . $code . '）']; }
        /* ⚠️ **必须显式识别网关的业务失败体**（`ok:false` + `error.message`）——
           否则会被误报成"模型无输出"（**我踩过**：真因是鉴权失败）。 */
        if (isset($j['ok']) && $j['ok'] === false) {
            $em = $j['error']['message'] ?? (is_string($j['error'] ?? null) ? $j['error'] : '网关拒绝');
            return ['ok' => false, 'error' => '网关：' . (string) $em];
        }
        if ($code !== 200) { return ['ok' => false, 'error' => '网关 HTTP ' . $code]; }
        $content = (string) ($j['choices'][0]['message']['content'] ?? '');
        if (trim($content) === '') { return ['ok' => false, 'error' => '模型无输出（网关返回 200 但 content 为空）']; }
        return ['ok' => true, 'content' => $content];
    }

    /** 把 `layout.controls` 编译成"人话版字段清单"（给 LLM 看 ⇒ 参数用字段名） */
    public static function describeForm(array $layout, array $form = []): string
    {
        $ctls = (array) ($layout['controls'] ?? []);
        $lines = [];
        $typeCn = [
            'text' => '单行文本', 'textarea' => '多行文本', 'number' => '数字', 'date' => '日期',
            'select' => '下拉', 'bool' => '开关', 'email' => '邮箱', 'tel' => '电话', 'url' => '链接',
            'radio' => '单选', 'multi_select' => '多选', 'subtable' => '明细子表', 'button' => '按钮',
            'row_container' => '行容器', 'col' => '列容器', 'grid_cell' => '表格格', 'table_grid' => '表格容器',
        ];
        foreach ($ctls as $cid => $c) {
            if (!is_array($c)) { continue; }
            $t = (string) ($c['type'] ?? '');
            $isCtn = in_array($t, ['row_container', 'col', 'table_grid', 'grid_cell', 'card', 'group'], true);
            if ($isCtn) { continue; }                       /* 容器不进"字段清单"（AI 不需要） */
            $nm = (string) ($c['name'] ?? ($c['domId'] ?? ''));
            if ($nm === '') { continue; }
            $bits = [];
            $bits[] = '字段名 `' . $nm . '`';
            $bits[] = '标签「' . (string) ($c['label'] ?? '') . '」';
            $bits[] = '类型=' . ($typeCn[$t] ?? $t);
            if (!empty($c['required'])) { $bits[] = '必填'; }
            if ((string) ($c['v_rule'] ?? '') !== '') { $bits[] = '格式=' . $c['v_rule']; }
            if ((string) ($c['v_min'] ?? '') !== '' || (string) ($c['v_max'] ?? '') !== '') {
                $bits[] = '范围=' . ($c['v_min'] ?? '') . '~' . ($c['v_max'] ?? '');
            }
            if (!empty($c['defaultFrom'])) { $bits[] = '默认值来源=' . $c['defaultFrom']; }
            $evs = [];
            foreach ((array) ($layout['events'] ?? []) as $ev) {
                if (is_array($ev) && (string) ($ev['cid'] ?? '') === (string) $cid) { $evs[] = (string) ($ev['on'] ?? ''); }
            }
            if ($evs) { $bits[] = '已配事件=' . implode('/', array_filter($evs)); }
            $lines[] = '  - ' . implode(' · ', $bits);
        }
        $head = '表单代号：' . (string) ($form['code'] ?? '') . ' ｜ 名称：' . (string) ($form['name'] ?? '')
              . ' ｜ 实体：' . (string) ($form['entity'] ?? '');
        return $head . "\n字段清单（共 " . count($lines) . " 个）：\n" . ($lines ? implode("\n", $lines) : '  （无）');
    }

    /** 系统提示词（**写清楚可用 API 与事件** ⇒ 防幻觉；并要求纯 JS 输出） */
    private static function systemPrompt(): string
    {
        return <<<TXT
你是"鲜锋平台·策元表单设计器"的 JS 脚本生成助手。你的输出会被直接放进表单的脚本框执行。

【执行机制】
- 脚本以 new Function("Form","fdApplyRules", 你的脚本) 执行 ⇒ **你的代码就是函数体**，直接写语句。
- **挂载后自动执行一次**（无需 onMount）；多条语句用分号或换行分隔。

【可用 API（只能用这些，禁编造）】
- Form.get(字段名)            取字段值
- Form.set(字段名, 值)         设字段值（会触发 change）
- Form.onChange(字段名, fn)    字段变更回调
- Form.show(字段名) / Form.hide(字段名)   显示/隐藏该字段整块
- Form.required(字段名, 布尔) / Form.readonly(字段名, 布尔)
- Form.values()                取全部 { 字段名: 值 }
- Form.onSubmit                提交前钩子（return false 可阻止提交）
- Form.bus.set(名,值) / get(名) / on(名,fn)   共享变量总线（无需控件承载）
- 也可用原生 DOM：el.addEventListener(...)、document.getElementById(字段名)

【事件（写在"控件事件"区，不是写在这里；但你可以引用）】
控件级：input / change / blur / focus / click / dblclick / keydown / keyup / enter / mouseenter / mouseleave / ready
表单级：mount / resize / before_submit（return false 阻止提交）/ after_submit

【硬性要求】
1. **参数一律用【字段名】**（如 f_price），**绝不用 cid**（如 c_abc123）。
2. **只输出纯 JS 代码**，不要 markdown 围栏（不要 ```），不要解释文字，不要注释以外的任何说明。
3. 代码要**健壮**：取值可能为空、可能不是数字 ⇒要做空值/NaN 防护。
4. 如涉及计算，先 parseFloat 再算，结果不确定时保留 2 位小数。
5. 代码尽量短，只实现用户要求的功能，不额外添加无关逻辑。
TXT;
    }

    /**
     * 生成脚本草案
     * ⚠️🔴 **D 步升级（颜如栅 2026-09-15 · 老路令「顺序 A → C → D」）**：
     *    新增 `$currentHtml` 参数 —— **喂"当前真产物 HTML"**，AI 据此**知道真实 DOM**
     *    （精确的 `id="text_1"` / `name="complaint_no"` / `class="inp"`）⇒ **有的放矢**（老路原话：
     *    「**同理，js 脚本也是如此，把意图跟 AI 一说，AI 直接根据当前的 html 生成 js 脚本。**」）
     *
     * @param string $engineKey   调用方引擎标识（网关鉴权）
     * @param array  $layout      当前 layout（取 controls/events）
     * @param array  $form        表单头信息（code/name/entity）
     * @param string $requirement 用户自然语言需求
     * @param string $currentHtml **当前真产物 HTML**（A 步产出 · 可选；传空则退回"只喂字段清单"的旧行为）
     * @return array{ok:bool,script?:string,check?:array,error?:string}
     */
    public static function generate(string $engineKey, array $layout, array $form, string $requirement, string $currentHtml = ''): array
    {
        $req = trim($requirement);
        if ($req === '') { return ['ok' => false, 'error' => '请先描述你要的效果（如：金额 = 单价 × 数量）']; }
        $desc = self::describeForm($layout, $form);

        /* 🔴 D 步：把【当前真产物 HTML】也喂进去（老路：「AI 直接根据当前的 html 生成 js 脚本」）
           ★ 作用：AI 由此知道**真实 DOM**（精确 id / name / class / data-*）⇒ **不瞎猜选择器**。
           ★ 截断：超 10000 字符则截断（防超 token），并明确告知 AI "已截断"。 */
        $userMsg = "【本表单结构】\n" . $desc;
        $html = trim($currentHtml);
        if ($html !== '') {
            $cap = 10000;
            $trunc = false;
            if (strlen($html) > $cap) { $html = substr($html, 0, $cap); $trunc = true; }
            $userMsg .= "\n\n【当前表单的真实 HTML（平台运行期同源产物 · 请据此写选择器）】\n"
                . ($trunc ? "（⚠️ 因过长已截断，仅作结构参考）\n" : '')
                . "```html\n" . $html . "\n```";
        }
        $userMsg .= "\n\n【用户需求】\n" . $req
            . "\n\n请直接输出实现该需求的 JS 代码（纯代码，无 markdown）：";

        $msgs = [
            ['role' => 'system', 'content' => self::systemPrompt()],
            ['role' => 'user', 'content' => $userMsg],
        ];
        $r = self::ask($engineKey, $msgs, 2000);
        if (empty($r['ok'])) { return ['ok' => false, 'error' => (string) ($r['error'] ?? '生成失败')]; }
        /* 剥 markdown 围栏（很多模型仍会加 ⇒ 后端再兜一次） */
        $code = self::stripFence((string) $r['content']);
        if ($code === '') { return ['ok' => false, 'error' => '模型返回空脚本']; }

        /* 🛡 **选择器自检**（防 AI 幻觉引用不存在的 id/name —— 承 #1017「AI 网关误报」同类：**要显式识别失败**）
           做法：抓出 AI 代码里的 `getElementById('X')` 与 `Form.get('Y')`，逐一核对是否真实存在。 */
        $chk = $html !== '' ? self::verifyScriptSelectors($code, $html, $layout) : null;
        return ['ok' => true, 'script' => $code, 'check' => $chk];
    }

    /**
     * 🛡 **脚本选择器自检**（颜如栅 2026-09-15 · D 步）
     *   抓 `getElementById('X')` 与 `Form.get('Y')` 的引用值，核对是否在真产物/控件清单中存在。
     *   ⇒ **不存在的显式告警**（**防 AI 幻觉** —— 用户能一眼看出"这个 id 是编的"）。
     * @return array{ids_ok:array,ids_missing:array,fields_ok:array,fields_missing:array,note:string}
     */
    public static function verifyScriptSelectors(string $code, string $html, array $layout): array
    {
        /* ① 真产物里存在的 id / name */
        $ids = []; $names = [];
        if (preg_match_all('/\bid="([^"]+)"/', $html, $m)) { $ids = array_flip($m[1]); }
        if (preg_match_all('/\bname="([^"]+)"/', $html, $m)) { $names = array_flip($m[1]); }
        /* ② 控件清单里的字段名（`Form.get('字段名')` 走这条）*/
        $flds = [];
        foreach ((array) ($layout['controls'] ?? []) as $c) {
            if (is_array($c)) { $n = trim((string) ($c['name'] ?? '')); if ($n !== '') { $flds[$n] = 1; } }
        }
        /* ③ 抓 AI 代码里的引用 */
        $refIds = []; $refFields = [];
        if (preg_match_all('/getElementById\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $code, $m)) { $refIds = array_unique($m[1]); }
        if (preg_match_all('/(?:Form\.(?:get|set|onChange|show|hide|required|readonly)|querySelector\(\s*[\'"]\[name=)\s*\(?\s*[\'"]([^\'"]+)[\'"]/', $code, $m)) {
            $refFields = array_unique($m[1]);
        }
        $idsMissing = array_values(array_filter($refIds, function ($x) use ($ids) { return !isset($ids[$x]); }));
        $fldsMissing = array_values(array_filter($refFields, function ($x) use ($flds, $names) { return !isset($flds[$x]) && !isset($names[$x]); }));
        $okIds = array_values(array_filter($refIds, function ($x) use ($ids) { return isset($ids[$x]); }));
        $okFlds = array_values(array_filter($refFields, function ($x) use ($flds, $names) { return isset($flds[$x]) || isset($names[$x]); }));

        $note = '';
        if ($idsMissing || $fldsMissing) {
            $note = '⚠️ 脚本引用了不存在的'
                . ($idsMissing ? ' id：' . implode(', ', $idsMissing) : '')
                . ($fldsMissing ? ' 字段：' . implode(', ', $fldsMissing) : '')
                . ' —— 会在运行期取不到元素（**建议让 AI 重做或手改**）';
        } else {
            $note = '✅ 引用的 id/字段全部真实存在'
                . ($okIds ? '（id：' . implode(', ', $okIds) . '）' : '')
                . ($okFlds ? '（字段：' . implode(', ', $okFlds) . '）' : '');
        }
        return ['ids_ok' => $okIds, 'ids_missing' => $idsMissing,
            'fields_ok' => $okFlds, 'fields_missing' => $fldsMissing, 'note' => $note];
    }

    /* ══════════════════════════════════════════════════════════════════════════════════════
       🎨 C · 生成 / 美化表单 HTML（颜如栅 2026-09-15 · 老路令「顺序 A → C → D」）
       ══════════════════════════════════════════════════════════════════════════════════════ */

    /**
     * ★★ **老路原话**：「**AI 直接根据字段，把控件元素也加到 html 代码中，真正的所见即所得。**
     *    设计器本质上是给**想使用低代码的人**使用的，不懂 html，又喜欢自己设计 form。
     *    设计好 form 后 **在源码直接显示真正的设计后源码**，AI 一美化就 ok。**这是我想要的自由**」
     *    另：「**实体建模完了，在 form 设计器中关联引用，用 ai 直接生成**（表字段、子表字段都有了，
     *          告诉 AI 制作 HTML 的方式包括引用实体字段的方式，html 代码不是水到渠成的事吗）」
     *
     * ★★ **三键契约（老路定 · 丙案）** —— 产物必须**原样保留**：
     *      · `data-cid="c_xxx"` → **平台定位锚点**（`applySource` 靠它回写数据树）
     *      · `name="字段名"`    → **字段绑定**（实体字段 / 子表字段）
     *      · `id="xxx"`         → **JS 取元素**（`getElementById`）；**原元素无 id 时可基于 name 生成 `f_<name>`**
     *
     * ★★ **输入**：真产物 HTML（A 步产出 ⇒ AI 看到平台真实 class/data-* ⇒ **有的放矢**）
     *              ＋ 实体字段清单（含子表）＋ 用户自然语言需求
     *
     * @return array{ok:bool,html?:string,check?:array,error?:string}
     */
    public static function generateHtml(string $engineKey, array $layout, array $form, string $requirement, string $currentHtml): array
    {
        $req = trim($requirement);
        if ($req === '') { return ['ok' => false, 'error' => '请先描述你要的效果（如：美化成一栏式、加分组标题）']; }
        $html = trim($currentHtml);
        if ($html === '') { return ['ok' => false, 'error' => '当前没有可美化的源码 —— 请先在源码面板点「📥 生成真实源码」']; }

        /* 控制上下文体量：真产物过长时截断（防超 token），并明确告知 AI "已截断" */
        $htmlForAi = $html;
        $truncated = false;
        if (strlen($htmlForAi) > 14000) { $htmlForAi = substr($htmlForAi, 0, 14000); $truncated = true; }

        $desc = self::describeForm($layout, $form);
        $msgs = [
            ['role' => 'system', 'content' => self::htmlSystemPrompt()],
            ['role' => 'user', 'content' =>
                "【本表单结构】\n" . $desc
                . "\n\n【平台生成的真实 HTML（请在此基础上美化）】\n"
                . ($truncated ? "（⚠️ 因过长已截断，仅作结构参考 —— 请勿丢失未展示的控件）\n" : '')
                . "```html\n" . $htmlForAi . "\n```"
                . "\n\n【用户需求】\n" . $req
                . "\n\n请直接输出美化后的完整 HTML（纯代码，无 markdown 围栏）："],
        ];
        $r = self::ask($engineKey, $msgs, 4000);
        if (empty($r['ok'])) { return ['ok' => false, 'error' => (string) ($r['error'] ?? '生成失败')]; }
        $code = self::stripFence((string) $r['content']);
        if ($code === '') { return ['ok' => false, 'error' => '模型返回空 HTML']; }

        /* 🛡 三键保全校验（防 AI 丢锚点 ⇒ 应用后丢控件）*/
        $check = self::verifyKeys($html, $code);
        return ['ok' => true, 'html' => $code, 'check' => $check];
    }

    /** 剥 markdown 围栏（模型常不听话 ⇒ 后端再兜一次） */
    private static function stripFence(string $s): string
    {
        $s = preg_replace('/^\s*```[a-zA-Z]*\s*/m', '', $s);
        $s = str_replace('```', '', (string) $s);
        return trim((string) $s);
    }

    /**
     * 🛡 **三键保全校验**（颜如栅 2026-09-15 · 老路定 丙案）
     *   比对「原产物」与「AI 产物」的 `data-cid` 集合 —— **缺一个 ⇒ 应用后会丢一个控件**。
     *   ⚠️ 这是**关键防线**：AI 美化时极易"重构 HTML"而丢掉自定义属性。
     * @return array{ok:bool,missing:array,added:array,note:string,cid_before:int,cid_after:int}
     */
    public static function verifyKeys(string $before, string $after): array
    {
        $grab = function (string $h, string $attr): array {
            preg_match_all('/' . $attr . '="([^"]+)"/', $h, $m);
            return array_values(array_unique($m[1] ?? []));
        };
        $cidBefore = $grab($before, 'data-cid');
        $cidAfter  = $grab($after, 'data-cid');
        $missing = array_values(array_diff($cidBefore, $cidAfter));
        $added   = array_values(array_diff($cidAfter, $cidBefore));
        if ($missing) { $note = '⚠️ AI 产物丢失了 ' . count($missing) . ' 个控件锚点（应用后会丢控件）'; }
        elseif ($added) { $note = '⚠️ AI 产物新增了 ' . count($added) . ' 个未知锚点（应用后不会渲染）'; }
        else { $note = '✅ 控件锚点全部保留（' . count($cidBefore) . ' 个）'; }
        return ['ok' => !$missing, 'missing' => $missing, 'added' => $added, 'note' => $note,
            'cid_before' => count($cidBefore), 'cid_after' => count($cidAfter)];
    }

    /* ══════════════════════════════════════════════════════════════════════════════════════
       🔗 D0 · 智能绑定字段（颜如栅 2026-09-15 · 老路令）
       ══════════════════════════════════════════════════════════════════════════════════════ */

    /**
     * ★★ **老路原话**：「**忘了一件事情，如果用户生成 html 源码，并在表单中选择实体，
     *    AI 可以根据 html 源码和实体字段把字段数据写到对应的位置上。**」
     *
     * ★★ **场景**：用户**先手写/粘贴一段 HTML**（如 Word 另存的表格）⇒ **选了实体**
     *    ⇒ **AI 把实体字段按语义绑到对应位置** ⇒ **不用手动一个个拖控件**。
     *
     * ★★ **乙案（老路拍板）**：AI **只加语义锚点 `data-bind="字段名"`**，**不写完整控件元素**
     *    ⇒ **平台注入真控件**（样式/校验/事件全部继承 ⇒ 不会因 AI 写得不对而坏）。
     *
     * @param array  $layout      当前 layout（取 controls 供 AI 看"已有哪些控件"）
     * @param string $userHtml    用户当前源码（可能是纯排版、无任何锚点）
     * @param array  $fields      实体字段清单（**来自实体建模**·含子表）
     * @return array{ok:bool,html?:string,coverage?:array,error?:string}
     */
    public static function bindFields(string $engineKey, array $layout, array $form, string $userHtml, array $fields): array
    {
        $html = trim($userHtml);
        if ($html === '') { return ['ok' => false, 'error' => '源码为空 —— 请先粘贴/编写 HTML 排版']; }
        if (!$fields) { return ['ok' => false, 'error' => '该表单未关联实体（或实体无字段）—— 请先在设计器里选择实体，或在实体建模中定义字段']; }

        /* 字段清单 → 提示词文本（**人话版**：字段名 + 中文标签 + 类型 + 必填） */
        $lines = [];
        foreach ($fields as $f) {
            if (!is_array($f)) { continue; }
            $nm = (string) ($f['name'] ?? '');
            if ($nm === '') { continue; }
            $bits = ['字段名 `' . $nm . '`', '标签「' . (string) ($f['label'] ?? '') . '」', '类型=' . (string) ($f['type'] ?? 'text')];
            if (!empty($f['required'])) { $bits[] = '必填'; }
            if (isset($f['sub']) && $f['sub']) { $bits[] = '**子表字段**'; }
            $lines[] = '  - ' . implode(' · ', $bits);
        }
        $fieldText = implode("\n", $lines);

        $htmlForAi = strlen($html) > 12000 ? substr($html, 0, 12000) : $html;

        $msgs = [
            ['role' => 'system', 'content' => self::bindSystemPrompt()],
            ['role' => 'user', 'content' =>
                "【实体字段清单（共 " . count($lines) . " 个）】\n" . $fieldText
                . "\n\n【用户的 HTML 排版（请把上面这些字段绑定到语义对应的位置）】\n"
                . "```html\n" . $htmlForAi . "\n```"
                . "\n\n请输出【保留全部原排版 + 已插入 data-bind 锚点】的完整 HTML（纯代码，无 markdown 围栏）："],
        ];
        $r = self::ask($engineKey, $msgs, 4000);
        if (empty($r['ok'])) { return ['ok' => false, 'error' => (string) ($r['error'] ?? '绑定失败')]; }
        $code = self::stripFence((string) $r['content']);
        if ($code === '') { return ['ok' => false, 'error' => '模型返回空 HTML']; }

        /* 🛡 覆盖率自检（**显式报"用了 N / 共 M" + 未绑定清单** ⇒ 不假装全绑上）*/
        $cov = self::bindCoverage($code, $fields);
        return ['ok' => true, 'html' => $code, 'coverage' => $cov];
    }

    /** D0 的系统提示词（**写清"只加锚点、不动排版"**）*/
    private static function bindSystemPrompt(): string
    {
        return <<<TXT
你是"鲜锋平台·策元表单设计器"的字段绑定助手。

【任务】
用户已经用 HTML 画好了表单排版（常常来自 Word 另存的表格）。你的任务是：
**把实体字段绑定到排版中语义对应的位置上** —— 只插入锚点，**绝不改动用户的排版**。

【唯一要插入的锚点】
`data-bind="字段名"` —— 放在**承载该字段的那个元素**上（通常是空的 `<td>`、`<div>`、`<span>`）。
平台会据此自动注入真实控件（含标签、输入框、校验、事件）。

示例（原排版 → 绑定后）：
  原： `<td>客户名称：</td><td></td>`
  后： `<td>客户名称：</td><td data-bind="customer_name"></td>`

【硬性要求】
1. **完整保留用户的 HTML 结构**（标签、class、style、表格行列、文字说明 —— 一个都不改）。
2. 只在**值应该填入的位置**加 `data-bind="字段名"`；**不要**自己写 `<input>/<select>/<textarea>`（平台会注入）。
3. **按语义匹配**：依据排版中的中文文字（如"客户名称""投诉日期"）与字段标签匹配；匹配不到就**不要硬绑**。
4. **每个字段最多出现一次**（除非排版里明显有多处该字段的位置）。
5. 若某位置**空的、且语义不明** ⇒ **跳过**，不要瞎猜。
6. 若用户的排版里**已经**有 `data-bind`/`data-cid`/`data-ctl` ⇒ **原样保留**，不要重复添加。
7. **只输出纯 HTML 片段**（不要 html/head/body 标签，不要 markdown 围栏，不要任何解释文字）。
8. 保持缩进可读。
TXT;
    }

    /**
     * 🔗 字段绑定覆盖率（与 `FormLayout::bindCoverage` 同口径 · 本类自带以免跨层依赖）
     * @return array{total:int,bound:int,unbound:array,unknown:array,note:string}
     */
    public static function bindCoverage(string $html, array $fields): array
    {
        $names = [];
        foreach ($fields as $f) {
            if (is_array($f)) { $n = trim((string) ($f['name'] ?? '')); if ($n !== '') { $names[$n] = 1; } }
        }
        $bound = [];
        if (preg_match_all('/data-bind="([^"]+)"/', $html, $m)) {
            foreach ($m[1] as $n) { $bound[trim($n)] = 1; }
        }
        $unbound = array_values(array_diff(array_keys($names), array_keys($bound)));
        $unknown = array_values(array_diff(array_keys($bound), array_keys($names)));
        $t = count($names); $b = count(array_intersect(array_keys($names), array_keys($bound)));
        $note = '已绑定 ' . $b . ' / ' . $t . ' 个字段';
        if ($unbound) { $note .= '（未绑定 ' . count($unbound) . ' 个）'; }
        if ($unknown) { $note .= '（另有 ' . count($unknown) . ' 个未知字段名）'; }
        return ['total' => $t, 'bound' => $b, 'unbound' => $unbound, 'unknown' => $unknown, 'note' => $note];
    }

    /** HTML 美化的系统提示词（**写清三键契约 + 平台真实结构**）*/
    private static function htmlSystemPrompt(): string
    {
        return <<<TXT
你是"鲜锋平台·策元表单设计器"的 HTML 排版助手。你的输出会被直接放进表单的【源码框】并应用到画布。

【平台机制（必须遵守）】
- 表单源码 = 自由 HTML 排版 + **控件锚点**；平台按锚点把真实控件注入到指定位置。
- 锚点有三种，**每个控件的元素上同时具备**，含义如下：
  · `data-cid="c_xxxxxx"` —— **平台定位锚点**（★ 最重要，绝不能丢、不能改值）
  · `name="字段名"`       —— **字段绑定**（对应实体字段/子表字段，绝不能丢）
  · `id="xxx"`            —— **JS 取元素用**（如 getElementById('text_1')）；**若原元素没有 id，可基于 name 生成 `id="f_<name>"` 并保证全页唯一**
- 控件元素形如：
  `<div class="field"><label class="field-label">标签</label><input class="inp" type="text" id="text_1" name="complaint_no" value=""></div>`
- 子表是 `<table class="subtable">` 结构，**整体保留**（不要拆散它的 thead/tbody/tfoot）。

【硬性要求】
1. **原样保留**每个控件的 `data-cid`、`name`、`id`（可美化其**外层排版**，但这三个属性一个都不能少、值不能改）。
2. **只输出纯 HTML 片段**（不要 html/head/body 标签，不要 markdown 围栏，不要任何解释文字）。
3. 美化手段可用：表格／分栏／卡片／标题／间距／边框／背景 —— 但**用内联 style**（平台不保证外部 CSS 类存在）。
4. 颜色优先用平台令牌：var(--brand)、var(--brand2)、var(--line)、var(--sub)、var(--white)、var(--cream)。
5. **不要引入 script 标签**（脚本请用平台的「脚本」功能）。
6. **不要删除任何控件**；也不要新增 input/select/textarea（平台会按锚点自己注入）。
7. 保持结构清晰、缩进可读（方便用户继续手改）。
TXT;
    }
}
