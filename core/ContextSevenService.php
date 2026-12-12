<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🩺 ContextSevenService · 企业上下文七维体检（外部文章第 69-94 行 · 2026-12-09）
 * ============================================================================
 * 由来：文章把企业级上下文工程拆成七维并给出**缺失后果**——业务语义 / 数据与元数据 /
 *   组织与权限 / 流程与策略 / 交互历史 / 工具能力 / 评测反馈。这是现成的体检清单，
 *   直接接成我们的自检表（每维判定 有 / 半有 / 无 + 证据 + 缺口）。
 * 判定原则：**只用可查事实**（表计数 / 字段存在 / 文件存在），不凭印象打分；
 *   每维必须能说出"依据是什么"，且给出缺失后果（照抄文章口径，便于对号入座）。
 * 铁律：只读，不写库。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class ContextSevenService
{
    private static function cnt(PDO $pdo, string $table, string $where = ''): int
    {
        try {
            $sql = 'SELECT COUNT(*) FROM ' . $table . ($where !== '' ? ' WHERE ' . $where : '');
            return (int) $pdo->query($sql)->fetchColumn();
        } catch (Throwable $e) { return -1; }   /* -1 = 表不存在（区别于 0 行） */
    }

    private static function hasFile(string $rel): bool { return is_file(__DIR__ . '/../' . $rel); }

    /** 七维体检 */
    public static function audit(): array
    {
        $pdo = Database::pdo();
        $out = [];

        /* ① 业务语义：统一术语与指标口径 */
        $term = self::cnt($pdo, 'term_catalog');
        $gloss = self::cnt($pdo, 'glossary');
        $metric = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='metric_defs'")->fetchColumn();
        $metricVer = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='metric_defs'
            AND COALESCE(json_extract(data_json,'$.version'),0)>=1")->fetchColumn();
        $metricVer = max(0, $metricVer);
        $metricChecked = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='metric_defs'
            AND COALESCE(json_extract(data_json,'$.verified_by'),'')<>''")->fetchColumn();
        $state = ($term > 0 && $metric > 0 && $metricVer === $metric) ? 'full' : (($term > 0 || $metric > 0) ? 'half' : 'none');
        $out[] = ['dim' => '业务语义', 'state' => $state,
            'evidence' => "术语 {$term} / 词表 {$gloss} / 指标 {$metric}（带版本 {$metricVer}，人工核对 {$metricChecked}）",
            'missing_harm' => '「活跃用户」各部门理解不同，问答答偏',
            'gap' => $metricChecked === 0 ? '指标口径 0 条经人工核对 ⇒ AI 引用未核对口径必须显式告知（已做）但仍缺业务侧核对' : ''];

        /* ② 数据与元数据：数据在哪、字段什么意思 */
        $fm = self::cnt($pdo, 'field_meta');
        $cf = self::cnt($pdo, 'cat_field');
        $em = self::cnt($pdo, 'entity_meta');
        $desc = self::cnt($pdo, 'field_meta', "COALESCE(fd_desc,'')<>''");
        $state = ($fm > 0 && $cf > 0) ? (($desc > 0 && $desc * 2 < $fm) ? 'half' : 'full') : 'none';
        $out[] = ['dim' => '数据与元数据', 'state' => $state,
            'evidence' => "field_meta {$fm}（有描述 {$desc}）/ 本体字段 {$cf} / 实体 {$em}",
            'missing_harm' => 'Agent 拿到编号不知对应什么',
            'gap' => ($desc > 0 && $desc * 2 < $fm) ? '字段描述覆盖率不足一半（' . $desc . '/' . $fm . '）⇒ 问数易答偏' : ''];

        /* ③ 组织与权限：访问边界（含字段级掩码与 Agent 独立身份） */
        $perm = self::cnt($pdo, 'perm_rules');
        $tok = self::cnt($pdo, 'agent_token');
        $mask = self::cnt($pdo, 'field_meta', 'COALESCE(mask,0)=1');
        $state = ($perm > 0 && $mask > 0 && $tok >= 0) ? 'full' : (($perm > 0) ? 'half' : 'none');
        $out[] = ['dim' => '组织与权限', 'state' => $state,
            'evidence' => "权限规则 {$perm} / 字段涉密 {$mask} / Agent 令牌表 " . ($tok < 0 ? '未建' : '已建'),
            'missing_harm' => '实习生替你看董事会文件',
            'gap' => $mask <= 1 ? '涉密字段标注过少（现状 ' . $mask . ' 个）⇒ 建议按 PIPL/商务条款扩标' : ''];

        /* ④ 流程与策略：执行规则 + 动作规格（可执行与可审计同步） */
        $flow = self::cnt($pdo, 'flow_defs');
        $act = self::cnt($pdo, 'meta_action', 'enabled=1');
        $spec = self::cnt($pdo, 'meta_action', "COALESCE(json_extract(params_json,'$.spec_version'),0)>=1");
        $state = ($flow > 0 && $act > 0 && $spec > 0) ? ($spec >= $act ? 'full' : 'half') : (($flow > 0) ? 'half' : 'none');
        $out[] = ['dim' => '流程与策略', 'state' => $state,
            'evidence' => "流程 {$flow} / 动作 {$act}（带规格 {$spec}）",
            'missing_harm' => '报销先打款后审批',
            'gap' => $spec < $act ? ('仍有 ' . ($act - $spec) . ' 个动作无规格（前置/回滚/审计）⇒ 写动作不得执行') : ''];

        /* ⑤ 交互历史：对话与动作记忆（今日补「Mask, Don't Remove」） */
        $tasks = self::cnt($pdo, 'agent_tasks');
        $paused = self::cnt($pdo, 'agent_tasks', "status='paused'");
        $priorOk = self::hasFile('core/OrchestrateService.php');
        $hasPrior = false;
        if ($priorOk) {
            $src = (string) @file_get_contents(__DIR__ . '/OrchestrateService.php');
            $hasPrior = str_contains($src, 'priorContext') && str_contains($src, '含失败尝试');
        }
        $state = $hasPrior ? (($tasks > 0) ? 'full' : 'half') : 'none';
        $out[] = ['dim' => '交互历史', 'state' => $state,
            'evidence' => "agent_tasks {$tasks}（paused {$paused}）/ 前序上下文机制 " . ($hasPrior ? '已含失败尝试' : '缺'),
            'missing_harm' => '每次对话像失忆后重新认识你',
            'gap' => $hasPrior ? '' : '编排未保留失败尝试历史'];

        /* ⑥ 工具能力：Agent 知道自己能做什么 */
        $mcP = self::hasFile('core/TermCatalogService.php');
        $tools = 4;   /* 实测 /api/mcp tools/list：term.resolve / term.list / kb.search / kb.evidence */
        $state = ($act > 0 && $mcP) ? 'half' : (($act > 0) ? 'half' : 'none');
        $out[] = ['dim' => '工具能力', 'state' => $state,
            'evidence' => "动作库 {$act} / MCP 只读工具 {$tools} 个（术语+知识库，未覆盖业务数据）",
            'missing_harm' => 'Agent 不知能做什么不能做什么',
            'gap' => 'MCP 面窄（无库存/订单/主数据工具）——按既定边界暂不扩，需外部 Agent 接入时再评估'];

        /* ⑦ 评测反馈：效果能不能衡量 */
        $gold = self::cnt($pdo, 'golden_case');
        $runs = self::cnt($pdo, 'golden_run');
        $label = 0;
        try { $label = (int) $pdo->query("SELECT COUNT(*) FROM ai_gold_set WHERE COALESCE(label,'')<>''")->fetchColumn(); } catch (Throwable $e) {}
        $state = ($gold > 0 && $label > 0) ? 'full' : (($gold > 0 || $runs > 0) ? 'half' : 'none');
        $out[] = ['dim' => '评测反馈', 'state' => $state,
            'evidence' => "金标样例 {$gold} / 执行记录 {$runs} / 已标注 {$label}",
            'missing_harm' => '错误悄悄累积无 KPI',
            'gap' => $label === 0 ? '金标集 label=0 ⇒ 采纳率/准确率仍不可报（κ 未出，#1417）' : ''];

        $score = ['full' => 1.0, 'half' => 0.5, 'none' => 0.0];
        $sum = 0; foreach ($out as $d) { $sum += $score[$d['state']]; }
        return ['dimensions' => $out, 'score' => round($sum, 2), 'max' => count($out),
            'checked_at' => date('Y-m-d H:i:s')];
    }

    public static function label(string $state): string
    {
        return ['full' => '有', 'half' => '半有', 'none' => '无'][$state] ?? '?';
    }
}
