<?php
declare(strict_types=1);
/**
 * ChartAiService — 图表 AI 草案三件（S6 · 掘其用 2026-09-16 · 策元母本）
 * ============================================================================
 * ★ 定位：图表设计器「🤖 AI 生成草案」的服务端。人话 → ChartSpec 草案 → **人确认后保存**。
 *
 * 🔴 铁律（承核心范式「AI 只出草案、人工确认才上线」）：
 *   · **本类永不写库**（不 INSERT/UPDATE report_meta）——草案只在响应里回给前端，
 *     写不写由用户点「✅ 采纳并填入」+「💾 保存」决定（同 FormScriptAiService 范式）。
 *   · **问数/草案只读**：本类不做任何写操作；留痕由调用方在"生成/采纳/丢弃"三处显式落 operation_log。
 *
 * 🔒 护栏（承 AI应用场景与体系清单 A1–A3）：
 *   A1 禁裸 LLM —— **schema 锚定**：user 消息只放【白名单数据集】（id/name/kind/字段名+类型），
 *      且 LLM 输出**逐项服务端校验**（数据集 id 必须在白名单、dim/measure 必须是该数据集真实字段、
 *      type 必须是 9 型注册表之一、agg 必须合法）——**任一不合格即拒绝该值并降级**（不静默采用）。
 *   A2 禁无降级 —— `ModelRouter::askAny('llm', …)` 失败 ⇒ 返回 `degraded:true` + 规则兜底建议，
 *      前端显式提示「AI 暂不可用」，**禁卡死**。
 *   A3 禁注入穿透 —— `<<<USER>>>` 分隔 + system 尾护栏；输出只按 JSON 白名单解析。
 *
 * ⚙️ 一切皆可配置（B.10.2）：三键提示词走 `PromptService`（chart_draft / chart_pick / chart_anomaly）
 *   —— 加键即进 `knownKeys()` ⇒ 提示词中心可改可版本化，**零 UI 改动**。
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ModelRouter.php';
require_once __DIR__ . '/PromptService.php';
require_once __DIR__ . '/Config.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ChartAiService`（平台级治本）。 */
if (class_exists('ChartAiService', false)) { return; }


final class ChartAiService
{
    /** 9 型注册表（与 assets/chart-render.js 的 register() 对齐 · 服务端锚定用） */
    public const TYPES = [
        'line'    => ['label' => '折线图', 'group' => '趋势', 'dim' => [1, 1], 'measure' => [1, 2]],
        'area'    => ['label' => '面积图', 'group' => '趋势', 'dim' => [1, 1], 'measure' => [1, 1]],
        'bar'     => ['label' => '柱状图', 'group' => '对比', 'dim' => [1, 1], 'measure' => [1, 2]],
        'hbar'    => ['label' => '条形图', 'group' => '对比', 'dim' => [1, 1], 'measure' => [1, 1]],
        'pie'     => ['label' => '饼图',   'group' => '构成', 'dim' => [1, 1], 'measure' => [1, 1]],
        'donut'   => ['label' => '环形图', 'group' => '构成', 'dim' => [1, 1], 'measure' => [1, 1]],
        'radar'   => ['label' => '雷达图', 'group' => '分布', 'dim' => [3, 12], 'measure' => [1, 1]],
        'scatter' => ['label' => '散点图', 'group' => '分布', 'dim' => [1, 1], 'measure' => [2, 2]],
        'kpi'     => ['label' => '指标卡', 'group' => '汇总', 'dim' => [0, 1], 'measure' => [1, 1]],
    ];

    /** 合法聚合 */
    public const AGGS = ['sum', 'avg', 'count', 'max', 'min'];

    /** 兜底提示词（PromptService 无配置时用；入库后即以库为准） */
    public static function fallbackPrompt(string $key): string
    {
        $d = [
            'chart_draft' =>
                '你是企业数据可视化助手。用户用一句人话描述想看的图，你要**只**从给定的【数据集白名单】里选一个最合适的，'
                . '并给出图表规格。严格只输出 JSON（不要 markdown 包裹、不要解释）：'
                . '{"dataset_id":整数,"type":"折线图型名","dim":"字段名","measure":"字段名","measure2":"字段名或空串","agg":"sum|avg|count|max|min","sort":"none|asc|desc","topn":整数,"title":"图标题","unit":"单位或空串","why":"一句话选型理由","confidence":0到1}'
                . '规则：1)dataset_id 必须是白名单里的 id；2)dim/measure/measure2 **必须是该数据集真实存在的字段名**（中文标签不算，要用字段名）；'
                . '3)type 只能是 line/area/bar/hbar/pie/donut/radar/scatter/kpi 之一；4)看趋势用 line/area，比大小用 bar/hbar，看构成用 pie/donut，单值汇总用 kpi；'
                . '5)算比例或占比优先 count；6)白名单里没有能表达用户意图的数据集时，dataset_id 填 0 并在 why 里说明缺什么；7)**绝不编造字段名或数据集**。',
            'chart_pick' =>
                '你是数据可视化选型顾问。根据给定的【数据集字段】与【用户意图】，**必须给 2–3 个**图表类型建议（类型互不重复）并各附一句理由。'
                . '严格只输出 JSON 数组：[{"type":"型名","label":"中文名","why":"理由","fit":0到1}]，不要解释文字。'
                . 'type 只能是 line/area/bar/hbar/pie/donut/radar/scatter/kpi 之一。',
            'chart_anomaly' =>
                '你是数据异常识别助手。给定一条按维度聚合后的时间/序列数据，找出**可疑的突变点或超限点**（只依据给出的数据，不编造）。'
                . '严格只输出 JSON 数组：[{"dim":"维度值","value":数值,"kind":"突增|突降|超限","why":"一句依据","level":"high|medium|low"}]，最多 5 条；没有异常就输出 []。',
        ];
        return $d[$key] ?? '';
    }

    /** 取提示词：库里有启用版本用库，否则用内置兜底（B.10.2 一切皆可配置） */
    private static function prompt(\PDO $pdo, string $key): string
    {
        $fb = self::fallbackPrompt($key);
        $v = PromptService::get($pdo, $key, $fb);
        return $v !== '' ? $v : $fb;
    }

    /**
     * ① NL → 图表规格草案
     * @param string $nl   用户一句话
     * @param array  $srcs 数据集白名单：[['id'=>int,'name'=>str,'kind'=>str,'engine'=>str,'cols'=>[['field'=>,'label'=>,'type'=>]]], …]
     * @return array{ok:bool,degraded?:bool,error?:string,spec?:array,why?:string,adjustments?:array,confidence?:float,prompt_key?:string,model?:string}
     */
    public static function draft(PDO $pdo, string $nl, array $srcs): array
    {
        $nl = trim($nl);
        if ($nl === '') { return ['ok' => false, 'error' => '请先输入一句人话，例如「看各模块留痕条数对比」']; }
        if (!$srcs) { return ['ok' => false, 'error' => '暂无可选数据集：请先在左侧建立或选中一个数据集（chart/kpi/table 均可作为图表数据源）']; }
        if (mb_strlen($nl) > 500) { $nl = mb_substr($nl, 0, 500); }

        /* A1 schema 锚定：只把白名单 + 字段清单喂给模型（禁整库 schema、禁裸表名） */
        $anchor = self::anchorText($srcs);
        $user = "【数据集白名单】\n" . $anchor
              . "\n【可用的图表类型】" . implode('、', array_map(function ($k, $v) { return $k . '(' . $v['label'] . '·维度' . $v['dim'][0] . '-' . $v['dim'][1] . '·度量' . $v['measure'][0] . '-' . $v['measure'][1] . ')'; }, array_keys(self::TYPES), array_values(self::TYPES)))
              . "\n【用户意图】\n<<<USER>>>\n" . $nl . "\n<<<END USER>>>\n"
              . "请按 system 规定只输出 JSON 对象。";

        $r = self::ask($pdo, 'chart_draft', $user, 700);
        if (!$r['ok']) {
            /* A2 禁无降级：AI 不可用 ⇒ 明确降级 + 规则兜底（不卡死） */
            $fb = self::ruleFallback($nl, $srcs);
            return [
                'ok' => true, 'degraded' => true,
                'error' => 'AI 暂不可用（' . $r['error'] . '），已用规则兜底给出草案',
                'dataset_id' => (int) $fb['dataset_id'], 'dataset_name' => (string) $fb['dataset_name'],
                'spec' => $fb['spec'], 'why' => $fb['why'], 'adjustments' => $fb['adjustments'],
                'confidence' => 0.3, 'prompt_key' => 'chart_draft',
            ];
        }

        $j = self::jsonOf($r['text']);
        if (!is_array($j) || isset($j[0])) { return ['ok' => false, 'error' => 'AI 返回格式不可解析（非 JSON 对象），已丢弃 —— 请重试或改用手工配置', 'raw' => mb_substr($r['text'], 0, 300)]; }

        /* 🔒 服务端锚定校验（A1）：逐项验，不合格即拒绝该值并记 adjustments */
        $adj = [];
        $byId = [];
        foreach ($srcs as $s) { $byId[(int) $s['id']] = $s; }

        $did = (int) ($j['dataset_id'] ?? 0);
        if ($did === 0 || !isset($byId[$did])) {
            $did = (int) $srcs[0]['id'];
            $adj[] = '数据集不在白名单（AI 给的 id=' . (int) ($j['dataset_id'] ?? 0) . '）⇒ 已改用 #' . $did;
        }
        $src = $byId[$did];
        $fields = [];
        foreach ((array) ($src['cols'] ?? []) as $c) {
            $f = (string) ($c['field'] ?? '');
            if ($f !== '') { $fields[$f] = strtolower((string) ($c['type'] ?? '')); }
        }

        $type = strtolower((string) ($j['type'] ?? ''));
        if (!isset(self::TYPES[$type])) { $adj[] = '图表类型不在 9 型注册表（' . $type . '）⇒ 已改用 bar'; $type = 'bar'; }

        $dim = (string) ($j['dim'] ?? '');
        $measure = (string) ($j['measure'] ?? '');
        $measure2 = (string) ($j['measure2'] ?? '');
        if ($dim !== '' && !isset($fields[$dim])) { $adj[] = '维度字段「' . $dim . '」不在该数据集 ⇒ 已清空（请手工选）'; $dim = ''; }
        if ($measure !== '' && !isset($fields[$measure])) { $adj[] = '度量字段「' . $measure . '」不在该数据集 ⇒ 已清空（请手工选）'; $measure = ''; }
        if ($measure2 !== '' && !isset($fields[$measure2])) { $adj[] = '第 2 度量「' . $measure2 . '」不在该数据集 ⇒ 已清空'; $measure2 = ''; }

        /* 类型 × 维度/度量 合法性（同渲染器的 accept 约束） */
        $acc = self::TYPES[$type];
        if ($acc['dim'][0] === 0 && $dim !== '') { $adj[] = '「' . $acc['label'] . '」不需要维度 ⇒ 已清空'; $dim = ''; }
        if ($acc['dim'][0] >= 1 && $dim === '') { $adj[] = '「' . $acc['label'] . '」需要维度但 AI 未给有效维度 ⇒ 请手工选'; }
        if ($acc['measure'][1] < 2 && $measure2 !== '') { $adj[] = '「' . $acc['label'] . '」不支持第 2 度量 ⇒ 已清空'; $measure2 = ''; }
        if (!$measure && $fields) { $measure = self::firstField($fields, ['int', 'real', 'num', 'float', 'decimal']) ?: array_key_first($fields); $adj[] = 'AI 未给有效度量 ⇒ 已预填首个可用字段「' . $measure . '」（请确认）'; }

        $agg = strtolower((string) ($j['agg'] ?? 'sum'));
        if (!in_array($agg, self::AGGS, true)) { $adj[] = '聚合方式非法（' . $agg . '）⇒ 已改用 sum'; $agg = 'sum'; }
        $sort = strtolower((string) ($j['sort'] ?? 'none'));
        if (!in_array($sort, ['none', 'asc', 'desc'], true)) { $sort = 'none'; $adj[] = '排序值非法 ⇒ 已改用 none'; }
        $topn = max(0, min(50, (int) ($j['topn'] ?? 0)));

        /* 🔴 可用性判定（禁止"半成品草案"被当成成功件交付）：
           类型需要维度但最终无有效维度，或最终无有效度量 ⇒ 判为【不可用草案】，
           如实告知"请重试或手工配置"，不给出"✅ 已生成"的错觉 */
        $usable = true; $unusableWhy = [];
        if ($acc['dim'][0] >= 1 && $dim === '') { $usable = false; $unusableWhy[] = '缺少维度'; }
        if ($measure === '') { $usable = false; $unusableWhy[] = '缺少度量'; }
        if (!$usable) { $adj[] = '⚠ 草案不完整（' . implode('、', $unusableWhy) . '）—— 建议换个说法重试，或直接手工配置'; }

        $spec = [
            'type' => $type,
            'encode' => ['dim' => $dim, 'measure' => $measure, 'measure2' => $measure2, 'agg' => $agg, 'sort' => $sort, 'topn' => $topn],
            'title' => mb_substr((string) ($j['title'] ?? $nl), 0, 60),
            'unit' => mb_substr((string) ($j['unit'] ?? ''), 0, 12),
            'note' => 'AI 草案 · 人工确认后保存',
        ];
        $conf = (float) ($j['confidence'] ?? 0.6);
        return [
            'ok' => true, 'degraded' => false,
            'usable' => $usable, 'unusable_why' => $unusableWhy,
            'dataset_id' => $did, 'dataset_name' => (string) ($src['name'] ?? ''),
            'spec' => $spec,
            'why' => mb_substr((string) ($j['why'] ?? ''), 0, 300),
            'adjustments' => $adj, 'confidence' => max(0.0, min(1.0, $conf)),
            'prompt_key' => 'chart_draft', 'model' => (string) ($r['model'] ?? ''),
        ];
    }

    /**
     * ② 选型建议（按维度数×度量数×时序性给 2–3 型 · 附理由）
     * @return array{ok:bool,degraded?:bool,suggestions:array}
     */
    public static function pick(PDO $pdo, array $fields, string $intent = ''): array
    {
        $dims = []; $measures = []; $unknown = [];
        foreach ($fields as $f) {
            $t = strtolower((string) ($f['type'] ?? ''));
            $fn = (string) ($f['field'] ?? '');
            if ($fn === '') { continue; }
            if (in_array($t, ['int', 'integer', 'real', 'num', 'number', 'float', 'decimal', 'numeric'], true)) { $measures[] = $fn; }
            elseif ($t === '' || $t === 'unknown') { $unknown[] = $fn; }
            else { $dims[] = $fn; }
        }
        /* 类型未知的字段 ⇒ 两池都放（宁可多给建议，也不要因缺类型而只给 1 条） */
        $rule = self::rulePick(array_merge($dims, $unknown), array_merge($measures, $unknown));
        $user = '【维度字段】' . (implode('、', array_slice($dims, 0, 20)) ?: '（无）')
              . "\n【类型未知字段】" . (implode('、', array_slice($unknown, 0, 20)) ?: '（无）')
              . "\n【度量字段（已知数字）】" . (implode('、', array_slice($measures, 0, 20)) ?: '（无）')
              . "\n【用户意图】\n<<<USER>>>\n" . ($intent !== '' ? $intent : '（未说明）') . "\n<<<END USER>>>\n"
              . '请按 system 规定只输出 JSON 数组，**必须给满 2–3 条**（类型互不重复）。';
        $r = self::ask($pdo, 'chart_pick', $user, 600);
        if (!$r['ok']) { return ['ok' => true, 'degraded' => true, 'error' => 'AI 暂不可用（' . $r['error'] . '），已用规则兜底', 'suggestions' => $rule]; }
        $j = self::jsonOf($r['text']);
        if (!is_array($j)) { return ['ok' => true, 'degraded' => true, 'error' => 'AI 返回不可解析，已用规则兜底', 'suggestions' => $rule]; }
        if (isset($j['type'])) { $j = [$j]; }
        $out = [];
        foreach (array_slice($j, 0, 3) as $s) {
            if (!is_array($s)) { continue; }
            $t = strtolower((string) ($s['type'] ?? ''));
            if (!isset(self::TYPES[$t])) { continue; }   /* 白名单过滤 */
            $out[] = ['type' => $t, 'label' => (string) ($s['label'] ?? self::TYPES[$t]['label']), 'why' => mb_substr((string) ($s['why'] ?? ''), 0, 160), 'fit' => (float) ($s['fit'] ?? 0.5)];
        }
        if (!$out) { return ['ok' => true, 'degraded' => true, 'error' => 'AI 建议不含合法图表型，已用规则兜底', 'suggestions' => $rule]; }
        return ['ok' => true, 'degraded' => false, 'suggestions' => $out];
    }

    /**
     * ③ 异常点草案（只出草案文本，**不改图** · 承不做清单）
     * @param array $rows 已按维度聚合的 [['dim'=>..,'v'=>..], …]
     */
    public static function anomaly(PDO $pdo, array $rows, string $title = ''): array
    {
        $rows = array_slice(array_values($rows), 0, 200);
        if (count($rows) < 3) { return ['ok' => true, 'degraded' => false, 'notes' => [], 'hint' => '数据点不足 3 个，不做异常判断']; }
        $lines = [];
        foreach ($rows as $r) { $lines[] = (string) ($r['dim'] ?? '') . '=' . (string) ($r['v'] ?? ''); }
        $user = '【图标题】' . ($title !== '' ? $title : '（未命名）') . "\n【序列数据（维度=值）】\n" . implode('; ', $lines)
              . "\n请按 system 规定只输出 JSON 数组（无异常输出 []）。";
        $r = self::ask($pdo, 'chart_anomaly', $user, 600);
        if (!$r['ok']) { return ['ok' => true, 'degraded' => true, 'error' => 'AI 暂不可用（' . $r['error'] . '），本次不出异常草案', 'notes' => []]; }
        $j = self::jsonOf($r['text']);
        if (!is_array($j)) { return ['ok' => true, 'degraded' => true, 'error' => 'AI 返回不可解析，本次不出异常草案', 'notes' => []]; }
        $dims = [];
        foreach ($rows as $row) { $dims[(string) ($row['dim'] ?? '')] = true; }
        $notes = [];
        foreach (array_slice($j, 0, 5) as $n) {
            if (!is_array($n)) { continue; }
            $d = (string) ($n['dim'] ?? '');
            if (!isset($dims[$d])) { continue; }   /* 锚定：不在本轮数据里的维度一律丢弃（防编造） */
            $lv = strtolower((string) ($n['level'] ?? 'low'));
            $notes[] = [
                'dim' => $d, 'value' => (float) ($n['value'] ?? 0),
                'kind' => mb_substr((string) ($n['kind'] ?? ''), 0, 10),
                'why' => mb_substr((string) ($n['why'] ?? ''), 0, 200),
                'level' => in_array($lv, ['high', 'medium', 'low'], true) ? $lv : 'low',
            ];
        }
        return ['ok' => true, 'degraded' => false, 'notes' => $notes, 'prompt_key' => 'chart_anomaly'];
    }

    /* ───────────────────────── 用量/成本闸（老路 2026-09-16 裁 ②） ─────────────────────────
       口径：AI 调用是真金白银（一次 draft 6–24s + token 成本）⇒ 按【用户 × 动作】做窗口配额。
       载体：复用既有 `rate_limit` 表（ip/path/minute_bucket/req_count —— 平台原有设施，非新表）。
       配置：配额走 `sys_config`（Config::get）—— 一切皆可配置（B.10.2），0 = 不限。
       纪律：**闸在读侧先拒**（未调用模型就 return），不产生任何消耗；拒绝必留痕（审计面统一）。 */
    public static function quotaKey(string $action): string
    {
        $map = ['draft' => 'ai_quota_draft_per_hour', 'pick' => 'ai_quota_pick_per_hour', 'anomaly' => 'ai_quota_anomaly_per_hour'];
        return $map[$action] ?? 'ai_quota_draft_per_hour';
    }

    /**
     * 检查并计数配额。返回 null = 放行（已计数）；返回数组 = 拒绝（未计数）。
     * @return array|null ['ok'=>false,'error'=>...,'quota'=>['limit'=>n,'used'=>n,'reset_min'=>m]]
     */
    public static function quotaCheck(PDO $pdo, string $action, string $user): ?array
    {
        $limit = 0;
        try { $limit = (int) Config::get(self::quotaKey($action), 0); } catch (Throwable $e) { $limit = 0; }
        if ($limit <= 0) { return null; }                     /* 未配置/0 = 不限（默认不拦） */

        $bucket = date('Y-m-d H:i');                          /* 分钟桶（既有表结构就是 minute_bucket）*/
        $path = 'ai:' . $action . ':' . mb_substr($user !== '' ? $user : 'anon', 0, 40);
        $hour = date('Y-m-d H:00');
        try {
            $st = $pdo->prepare("SELECT COALESCE(SUM(req_count),0) FROM rate_limit WHERE path=? AND minute_bucket >= ?");
            $st->execute([$path, $hour]);
            $used = (int) $st->fetchColumn();
            if ($used >= $limit) {
                return ['ok' => false, 'error' => '已达每小时用量上限（' . $limit . ' 次/小时）—— 请稍后再试，或由管理员调高 ai_quota_' . $action . '_per_hour', 'quota' => ['limit' => $limit, 'used' => $used, 'reset_min' => 60 - (int) date('i')]];
            }
            /* 计数（同分钟桶累加） */
            $up = $pdo->prepare('UPDATE rate_limit SET req_count = req_count + 1 WHERE path=? AND minute_bucket=?');
            $up->execute([$path, $bucket]);
            if ($up->rowCount() === 0) {
                $pdo->prepare('INSERT INTO rate_limit (ip, path, minute_bucket, req_count) VALUES (?,?,?,1)')
                    ->execute([(string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), $path, $bucket]);
            }
        } catch (Throwable $e) {
            /* 闸自身故障不得阻塞业务（fail-open）——但如实留痕 + 告警，便于审计发现"闸失灵" */
            try {
                require_once __DIR__ . '/OpLogService.php';
                OpLogService::log('update', 'report_meta', 0, 'AI 配额闸异常（fail-open）：' . $e->getMessage(), ['module' => 'chart:ai']);
            } catch (Throwable $e2) { }
            self::alert('guard_fail', 'AI 配额闸失灵（已放行）', '配额闸内部异常，本次已 fail-open 放行：' . $e->getMessage(), 'critical');
            return null;
        }
        return null;
    }

    /* ───────────────────────── 审计告警面（老路 2026-09-16 裁 ③） ─────────────────────────
       口径：`chart:ai` 纳入审计告警面 —— **不是"每次 AI 调用都告警"**（那会刷屏，告警就没用了），
       而是【异常才告警】：配额被拦 / 复核被退回 / 闸自身失灵 / AI 连续不可用。
       载体：复用既有 `AlertPusher::fire()`（内置 10 分钟节流 + 多渠道 + **无渠道也写 security_alerts 留痕**）。
       纪律：告警失败绝不阻断业务（AlertPusher 自身已 try/catch + 本方法再兜一层）。 */
    public static function alert(string $kind, string $title, string $content, string $level = 'warning'): void
    {
        try {
            require_once __DIR__ . '/AlertPusher.php';
            /* eventKey 带 kind + 日粒度桶：同类异常 10 分钟去重（AlertPusher 侧），避免刷屏 */
            AlertPusher::fire('chart_ai:' . $kind, $title, $content, $level);
        } catch (Throwable $e) { /* 告警失败不阻断业务 */ }
    }

    /* ───────────────────────── 内部 ───────────────────────── */

    /** 白名单锚定文本（只暴露 id/名称/字段名+类型，绝不暴露 SQL 原文或表名） */
    private static function anchorText(array $srcs): string
    {
        $out = [];
        foreach (array_slice($srcs, 0, 60) as $s) {
            $cols = [];
            foreach (array_slice((array) ($s['cols'] ?? []), 0, 40) as $c) {
                $f = (string) ($c['field'] ?? '');
                if ($f === '') { continue; }
                $lb = (string) ($c['label'] ?? '');
                $cols[] = $f . ($lb !== '' && $lb !== $f ? '(' . $lb . ')' : '') . (($c['type'] ?? '') !== '' ? ':' . $c['type'] : '');
            }
            $out[] = '#' . (int) $s['id'] . ' 「' . (string) ($s['name'] ?? '') . '」 kind=' . (string) ($s['kind'] ?? 'chart')
                   . ' 字段: ' . (implode(', ', $cols) ?: '（无字段信息）');
        }
        return implode("\n", $out);
    }

    /** LLM 调用统一出口（A1 分隔 + A3 尾护栏 + A2 失败可判）
     *  ⚠️ 契约锚定（2026-09-16 实测）：`ModelRouter::askAny()` 成功返回 `['model'=>array, 'content'=>string]`，
     *  **失败返回 null** —— 没有 `ok`/`text` 键（首版按 `ok`/`text` 读 ⇒ 永远判失败而静默降级，已由 L2 实测抓出） */
    private static function ask(PDO $pdo, string $key, string $user, int $maxTokens): array
    {
        $sys = self::prompt($pdo, $key) . "\n\n【硬约束】只输出规定格式的 JSON，不要 markdown 代码块、不要解释；"
             . '键与取值只能来自上面给出的白名单与枚举；**绝不编造**数据集、字段名或数值。';
        $msgs = [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => $user],
        ];
        try {
            $r = ModelRouter::askAny('llm', $msgs, ['temperature' => 0.2, 'max_tokens' => $maxTokens]);
        } catch (Throwable $e) {
            $m = $e->getMessage();
            /* 库锁/超时类属瞬时故障 ⇒ 明确"可重试"（不误导为模型不可用） */
            $transient = stripos($m, 'locked') !== false || stripos($m, 'busy') !== false || stripos($m, 'timeout') !== false;
            return ['ok' => false, 'error' => '调用异常：' . $m . ($transient ? '（瞬时故障 · 可重试）' : '')];
        }
        if (!is_array($r) || !isset($r['content']) || trim((string) $r['content']) === '') {
            return ['ok' => false, 'error' => '模型池无可用 llm 或调用失败（未配置/不可达）'];
        }
        $m = $r['model'] ?? [];
        return ['ok' => true, 'text' => (string) $r['content'], 'model' => is_array($m) ? (string) ($m['name'] ?? '') : (string) $m];
    }

    /** 从可能带 ```json 包裹的文本里抽 JSON（容错，但不放宽内容校验） */
    private static function jsonOf(string $t): ?array
    {
        $t = trim($t);
        if (str_starts_with($t, '```')) {
            $t = preg_replace('/^```[a-zA-Z]*\s*/', '', $t);
            $t = preg_replace('/\s*```\s*$/', '', (string) $t);
            $t = trim((string) $t);
        }
        $j = json_decode($t, true);
        if (is_array($j)) { return $j; }
        /* 截取首个 JSON 对象/数组 */
        $s = strpos($t, '{');
        $e = strrpos($t, '}');
        if ($s !== false && $e !== false && $e > $s) {
            $j = json_decode(substr($t, $s, $e - $s + 1), true);
            if (is_array($j)) { return $j; }
        }
        $s = strpos($t, '[');
        $e = strrpos($t, ']');
        if ($s !== false && $e !== false && $e > $s) {
            $j = json_decode(substr($t, $s, $e - $s + 1), true);
            if (is_array($j)) { return $j; }
        }
        return null;
    }

    /** 首个数值型字段（度量预填用） */
    private static function firstField(array $fields, array $wantTypes): string
    {
        foreach ($fields as $f => $t) { foreach ($wantTypes as $w) { if (str_contains($t, $w)) { return (string) $f; } } }
        return '';
    }

    /** 规则兜底：AI 不可用时仍给出可用草案（A2 禁无降级） */
    private static function ruleFallback(string $nl, array $srcs): array
    {
        $src = $srcs[0];
        $fields = [];
        foreach ((array) ($src['cols'] ?? []) as $c) { if (($c['field'] ?? '') !== '') { $fields[(string) $c['field']] = strtolower((string) ($c['type'] ?? '')); } }
        $num = self::firstField($fields, ['int', 'real', 'num', 'float', 'decimal']);
        $dim = '';
        foreach ($fields as $f => $t) { if ($f !== $num) { $dim = (string) $f; break; } }
        $hasTime = (bool) preg_match('/日|月|时间|date|time|趋势|近|周/u', $nl);
        $type = $hasTime ? 'line' : 'bar';
        return [
            'dataset_id' => (int) $src['id'],
            'dataset_name' => (string) ($src['name'] ?? ''),
            'spec' => [
                'type' => $type,
                'encode' => ['dim' => $dim, 'measure' => $num !== '' ? $num : array_key_first($fields), 'measure2' => '', 'agg' => $num !== '' ? 'sum' : 'count', 'sort' => 'none', 'topn' => 0],
                'title' => mb_substr($nl, 0, 60), 'unit' => '', 'note' => 'AI 草案（规则兜底）· 人工确认后保存',
            ],
            'why' => '规则兜底：含时序词 ⇒ ' . ($hasTime ? '折线（趋势）' : '柱状（对比）') . '；度量取首个数值列。',
            'adjustments' => ['AI 不可用 ⇒ 走规则兜底，请重点核对维度/度量是否为你想要的'],
        ];
    }

    /** 规则选型（维度数×度量数×时序性）—— 保证至少给 2–3 条（不因缺类型字段而只给 1 条） */
    private static function rulePick(array $dims, array $measures): array
    {
        $out = [];
        if ($dims && $measures) {
            $out[] = ['type' => 'bar', 'label' => '柱状图', 'why' => '有维度+度量 ⇒ 适合分类间对比大小', 'fit' => 0.8];
            $out[] = ['type' => 'line', 'label' => '折线图', 'why' => '若维度是日期/时间 ⇒ 更适合看趋势', 'fit' => 0.7];
            $out[] = ['type' => 'pie', 'label' => '饼图', 'why' => '若维度取值少（≤6）⇒ 看构成占比', 'fit' => 0.6];
        } elseif ($measures) {
            $out[] = ['type' => 'kpi', 'label' => '指标卡', 'why' => '无维度、单度量 ⇒ 直接汇总成一个数', 'fit' => 0.9];
            $out[] = ['type' => 'bar', 'label' => '柱状图', 'why' => '若还想看明细分布 ⇒ 按任意字段分组对比', 'fit' => 0.5];
        } else {
            $out[] = ['type' => 'hbar', 'label' => '条形图', 'why' => '字段类型未知 ⇒ 先按行数计数看分布（最稳）', 'fit' => 0.5];
            $out[] = ['type' => 'pie', 'label' => '饼图', 'why' => '若该字段取值少（≤6）⇒ 看构成占比', 'fit' => 0.45];
            $out[] = ['type' => 'kpi', 'label' => '指标卡', 'why' => '只想看总数 ⇒ 单值汇总', 'fit' => 0.4];
        }
        return $out;
    }
}
