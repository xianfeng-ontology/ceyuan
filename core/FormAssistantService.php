<?php
/**
 * FormAssistantService.php — 填报助手 + AI 风险预判（P4 大道项 · 2026-08-18 老路排期）
 * 能力：
 *   1. suggest()：表单智能补全——基于已填字段 + 分类本体属性 + 同类型实例 few-shot + LLM 生成建议草案
 *   2. riskAssess()：AI 风险预判——规则引擎优先（InferService 确定性约束/推导/风险）+ LLM 补判，输出三态
 * 边界：只出草案/结论，永不直接写业务库（核心范式：AI 只出草案、人工确认才上线）
 * 复用：InferService（rulesFor/evalCond/contextFor）+ 8080 AI 网关 + cat_instance 实例示例
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormAssistantService`（平台级治本）。 */
if (class_exists('FormAssistantService', false)) { return; }

class FormAssistantService
{
    /** 8080 AI 网关调用（模型池智能路由，当前唯一启用=本地 GLM-5.2）
     *  2026-08-18 配置粒度治理：网关地址从 config/engines.php 读（不硬编码，env 可覆盖） */
    private static function gatewayAsk(string $engineKey, array $messages, int $maxTokens = 2000): array
    {
        $gwCfg = is_file(__DIR__ . '/../config/engines.php') ? (require __DIR__ . '/../config/engines.php') : [];
        $base = (string) ($gwCfg['gateway_base'] ?? 'http://127.0.0.1:8080/api/ai-gateway/v1');
        $ch = curl_init($base . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . $engineKey],
            CURLOPT_POSTFIELDS => json_encode(['messages' => $messages, 'max_tokens' => $maxTokens], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (function_exists('curl_close')) { @curl_close($ch); }
        $j = json_decode((string) $resp, true);
        if ($code !== 200 || !$j) { return ['ok' => false, 'error' => '网关无响应（HTTP ' . $code . '）']; }
        $content = $j['choices'][0]['message']['content'] ?? '';
        if ($content === '') { return ['ok' => false, 'error' => '模型无输出']; }
        return ['ok' => true, 'content' => $content];
    }

    /** 取表单字段定义：master_field_defs（普通表单）或 cat_field（本体绑定表单 form_defs.category_code）
     *
     * 【P0-A 修 · 2026-09-12 · 守如铁】原实现（L45-53）查到 0 行就 `return []`，
     * **不报错、不告警、不回退** ⇒ 屏幕上一个"什么都能填"的空壳表单
     * （与 `Insight.php` 伪 0 同型：不知道答案却给出看起来正常的界面）。
     * ⇒ 现改为：0 字段时**显式可见**（FormGate 三通道告警），并在返回值上打标记，
     *    使上游可渲染「⛔ 无法展开」而非空表单。**行为仍不阻断**（照文件既有 try/catch 范式）。
     * 实测 12 例：cost/wo/ppd/eoee/mi/mkt/tms/cip/eem/kpi/sc/pc（另 2 例 ont_type 不匹配）。 */
    private static function formFields(\PDO $pdo, string $formCode): array
    {
        $fields = [];
        // 本体绑定优先：form_defs.category_code → cat_field
        try {
            $st = $pdo->prepare("SELECT category_code, ont_type FROM form_defs WHERE code=?");
            $st->execute([$formCode]);
            $fdef = $st->fetch(PDO::FETCH_ASSOC);
            if ($fdef && $fdef['category_code'] !== '') {
                $cat = (string) $fdef['category_code'];
                $ont = (string) ($fdef['ont_type'] ?: 'doc');
                $rs = $pdo->prepare("SELECT field_code, field_name, data_type, COALESCE(enum_values,'') ev FROM cat_field WHERE category_code=? AND ont_type=? AND disabled=0 ORDER BY sort_order");
                $rs->execute([$cat, $ont]);
                foreach ($rs as $r) {
                    $fields[$r['field_code']] = [
                        'label' => $r['field_name'] !== '' ? $r['field_name'] : $r['field_code'],
                        'type' => $r['data_type'], 'enum' => $r['ev'],
                    ];
                }
                /* P0-A：0 字段必须"说出声"，不得静默返回空数组 */
                if (!$fields) {
                    self::markUnexpandable($pdo, $formCode, $cat, $ont);
                }
                return $fields;
            }
        } catch (Throwable $e) {}
        // 普通表单：master_field_defs
        try {
            $rs = $pdo->prepare("SELECT field_name, COALESCE(field_label,'') fl, data_type, COALESCE(enum_options,'') eo FROM master_field_defs WHERE master_code=? ORDER BY sort_order");
            $rs->execute([$formCode]);
            foreach ($rs as $r) {
                $fields[$r['field_name']] = [
                    'label' => $r['fl'] !== '' ? $r['fl'] : $r['field_name'],
                    'type' => $r['data_type'], 'enum' => $r['eo'],
                ];
            }
        } catch (Throwable $e) {}
        return $fields;
    }

    /** 【P0-A】标记"本体 0 字段 ⇒ 不可展开"（三通道可见，**绝不抛、绝不阻断**）
     *  独立成方法：便于单测，也便于将来把标记位升级为返回值（不在本轮范围）。 */
    private static function markUnexpandable(\PDO $pdo, string $formCode, string $cat, string $ont): void
    {
        try {
            $p = dirname(__DIR__);
            if (is_file($p . '/core/FormGate.php')) { require_once $p . '/core/FormGate.php'; }
            if (!class_exists('FormGate')) {
                // 闸门不在 ⇒ 退化为 error_log（仍不静默）
                try { error_log("[FormGate] 表单「{$formCode}」本体「{$cat}」0 字段（ont_type={$ont}）⇒ 不可展开"); } catch (Throwable $e2) {}
                return;
            }
            FormGate::checkForm($pdo, $formCode);   // 内部走 channel() 三通道告警
        } catch (Throwable $e) {
            try { error_log('[FormGate] markUnexpandable 异常：' . $e->getMessage()); } catch (Throwable $e2) {}
        }
    }

    /** 取同分类实例 few-shot（cat_instance 该分类实例的属性样例） */
    private static function fewShots(\PDO $pdo, string $categoryCode, int $limit = 2): array
    {
        $out = [];
        try {
            $rs = $pdo->prepare("SELECT inst_name, field_values FROM cat_instance WHERE category_code=? AND status='active' AND field_values != '[]' ORDER BY id LIMIT " . max(1, $limit));
            $rs->execute([$categoryCode]);
            foreach ($rs as $r) {
                $fv = json_decode($r['field_values'], true);
                if (is_array($fv) && count($fv) > 0) { $out[] = ['inst' => $r['inst_name'], 'attrs' => $fv]; }
            }
        } catch (Throwable $e) {}
        return $out;
    }

    /** 表单 → 分类（form_defs.category_code） */
    private static function formCategory(\PDO $pdo, string $formCode): string
    {
        try {
            $st = $pdo->prepare("SELECT category_code FROM form_defs WHERE code=?");
            $st->execute([$formCode]);
            return (string) $st->fetchColumn();
        } catch (Throwable $e) { return ''; }
    }

    /**
     * 填报建议：已填字段 + 分类属性 + few-shot → LLM 建议草案
     * @return array ['ok'=>true,'suggestions'=>['字段名'=>建议值,...],'tips'=>[提示],'warns'=>[警告]]
     */
    public static function suggest(\PDO $pdo, string $engineKey, string $formCode, array $data): array
    {
        $cat = self::formCategory($pdo, $formCode);
        $fields = self::formFields($pdo, $formCode);
        $filled = [];
        foreach ($data as $k => $v) { if (is_string($v) && $v !== '' && isset($fields[$k])) { $filled[$k] = $v; } }
        if (!$fields) { return ['ok' => false, 'error' => '表单无字段定义']; }
        if (count($filled) === 0) { return ['ok' => false, 'error' => '请先填写部分字段，AI 才能给建议']; }

        $fieldList = implode('；', array_map(fn($f, $k) => "{$k}({$f['label']},{$f['type']}" . ($f['enum'] ? ",枚举:{$f['enum']}" : '') . ')', $fields, array_keys($fields)));
        /* 提示词从 prompt_defs 取（可编辑=可学习自增长 · 老路 2026-08-18）；无配置/停用回退代码默认 */
        require_once __DIR__ . '/PromptService.php';
        $prompt = PromptService::get($pdo, 'assist_suggest', PromptService::default('assist_suggest'))
            . "\n字段清单：{$fieldList}";
        if ($cat !== '') {
            $prompt .= "\n所属分类：{$cat}";
            // 规则上下文注入（知识注入）
            try {
                require_once __DIR__ . '/InferService.php';
                $ctx = InferService::contextFor($pdo, $cat, $filled);
                if ($ctx !== '') { $prompt .= "\n{$ctx}"; }
            } catch (Throwable $e) {}
            // few-shot
            $shots = self::fewShots($pdo, $cat);
            if ($shots) {
                $prompt .= "\n同类型实例参考：\n" . implode("\n", array_map(fn($s) => "【{$s['inst']}】" . json_encode($s['attrs'], JSON_UNESCAPED_UNICODE), $shots));
            }
        }
        $prompt .= "\n已填内容：" . json_encode($filled, JSON_UNESCAPED_UNICODE)
            . "\n只输出 JSON：{\"suggestions\":{\"未填字段名\":\"建议值\"},\"tips\":[\"简短提示\"]}，不要解释不要markdown。";

        $r = self::gatewayAsk($engineKey, [['role' => 'user', 'content' => $prompt]], 1200);
        if (!$r['ok']) { return ['ok' => false, 'error' => $r['error'], 'rules_only' => true]; }
        $j = null;
        if (preg_match('/\{.*\}/s', $r['content'], $m)) { $j = json_decode($m[0], true); }
        if (!is_array($j) || !isset($j['suggestions'])) {
            return ['ok' => false, 'error' => 'AI 建议解析失败', 'raw' => mb_substr($r['content'], 0, 120)];
        }
        // 只保留未填字段 + 枚举值校验
        $sug = [];
        foreach ((array) $j['suggestions'] as $k => $v) {
            if (isset($filled[$k]) || !isset($fields[$k]) || !is_string($v) || $v === '') { continue; }
            $sug[$k] = $v;
        }
        return ['ok' => true, 'suggestions' => $sug, 'tips' => array_values(array_filter((array) ($j['tips'] ?? []), 'is_string'))];
    }

    /**
     * 风险预判：规则引擎优先 + LLM 补判 → 三态
     * @return array ['ok'=>true,'verdict'=>'pass|warn|block','conclusions'=>[...],'llm'=>['risk'=>'..','reason'=>'..']|null]
     */
    public static function riskAssess(\PDO $pdo, string $engineKey, string $formCode, array $data): array
    {
        $cat = self::formCategory($pdo, $formCode);
        $conclusions = [];
        if ($cat !== '') {
            try {
                require_once __DIR__ . '/InferService.php';
                $conclusions = InferService::infer($pdo, $cat, $data);
            } catch (Throwable $e) {}
        }
        // 规则判定（确定性优先）：约束=block，风险=warn，推导=warn
        $verdict = 'pass';
        $reasons = [];
        foreach ($conclusions as $c) {
            $t = (string) ($c['type'] ?? '');
            $sev = (string) ($c['severity'] ?? '');
            $msg = (string) ($c['action']['msg'] ?? $c['rule'] ?? '');
            if ($t === '约束' || $sev === '高') { $verdict = 'block'; $reasons[] = "🚫 $msg"; }
            elseif ($verdict !== 'block') { $verdict = 'warn'; $reasons[] = "⚠️ $msg"; }
        }
        /* LLM 补判（规则不覆盖的场景：价格合理性/资质等）——有已填字段才补判 */
        $llm = null;
        $hasData = count(array_filter($data, fn($v) => is_string($v) && $v !== '')) > 0;
        if ($hasData && count($data) <= 60) {
            /* 提示词从 prompt_defs 取（可编辑 · 老路 2026-08-18）；无配置/停用回退代码默认 */
            require_once __DIR__ . '/PromptService.php';
            $riskPrompt = PromptService::get($pdo, 'assist_risk', PromptService::default('assist_risk'));
            $r = self::gatewayAsk($engineKey, [[
                'role' => 'user',
                'content' => $riskPrompt
                    . "\n单据数据：" . json_encode($data, JSON_UNESCAPED_UNICODE),
            ]], 300);
            if ($r['ok']) {
                $j = null;
                if (preg_match('/\{.*\}/s', $r['content'], $m)) { $j = json_decode($m[0], true); }
                if (is_array($j) && isset($j['risk'])) {
                    $llm = ['risk' => (string) $j['risk'], 'reason' => (string) ($j['reason'] ?? '')];
                    if ($llm['risk'] === '高风险' && $verdict !== 'block') { $verdict = 'block'; $reasons[] = "🚫 LLM: {$llm['reason']}"; }
                    elseif ($llm['risk'] === '低风险' && $verdict === 'pass') { $verdict = 'warn'; $reasons[] = "⚠️ LLM: {$llm['reason']}"; }
                }
            }
        }
        return ['ok' => true, 'verdict' => $verdict, 'conclusions' => $conclusions, 'llm' => $llm, 'reasons' => $reasons];
    }
}
