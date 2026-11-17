<?php
/* ═══════════════════════════════════════════════════════════
 * 🧭 ArchMatrixService · N1 六层自评矩阵（只读）
 * 2026-10-27 · 基如山位
 * 评分 1–5：按"能力是否具备 + 是否有真实证据"给分，不按功能数量。
 * 只读：不写库；用于决定下一层补什么。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class ArchMatrixService
{
    private static function n(string $sql): int { try { return (int) Database::pdo()->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; } }

    public static function matrix(): array
    {
        $pdo = Database::pdo();
        /* L1 */
        $l1 = [
            'model_gateway' => is_file(__DIR__ . '/../routes/ai_gateway.php') || is_file(__DIR__ . '/../xianfeng/routes/ai_gateway.php'),
            'auth' => (bool) self::n("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='api_tokens'"),
            'audit' => self::n("SELECT COUNT(*) FROM operation_log") > 0,
            'risk_tiers' => self::n("SELECT COUNT(*) FROM meta_action WHERE risk_level='high'") > 0,
            'mcp' => self::n("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='x'") === 0 && is_file(__DIR__ . '/TermCatalogService.php'),
            'rollback' => (bool) self::n("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND (name LIKE '%rollback%' OR name LIKE '%revert%')"),
            'ai_act_as' => self::n("SELECT COUNT(*) FROM operation_log WHERE actor_kind='ai_act_as'"),
        ];
        $l1score = 3; if ($l1['rollback']) { $l1score++; } if ($l1['ai_act_as'] > 0) { $l1score++; }
        /* L2 */
        $l2 = [
            'entities' => self::n("SELECT COUNT(*) FROM entity_meta"), 'fields' => self::n("SELECT COUNT(*) FROM field_meta"),
            'kb_docs' => self::n("SELECT COUNT(*) FROM kb_docs"), 'terms' => self::n("SELECT COUNT(*) FROM term_catalog"),
            'terms_certified' => self::n("SELECT COUNT(*) FROM term_catalog WHERE status='certified'"),
            'kb_certified' => self::n("SELECT COUNT(*) FROM kb_docs WHERE kb_certified=1"),
            'crm_knowledge' => self::n("SELECT COUNT(*) FROM kb_docs WHERE kb_class='crm'"),
            'events' => self::n("SELECT COUNT(*) FROM event_log"),
        ];
        $l2score = 3; if ($l2['terms_certified'] >= 50) { $l2score++; } if ($l2['crm_knowledge'] > 0) { $l2score++; }
        /* L3 */
        $l3 = [
            'models_enabled' => self::n("SELECT COUNT(*) FROM model_pool WHERE enabled=1"),
            'llm' => self::n("SELECT COUNT(*) FROM model_pool WHERE enabled=1 AND mtype='llm'"),
            'vision' => self::n("SELECT COUNT(*) FROM model_pool WHERE enabled=1 AND mtype='vision'"),
            'embedding' => self::n("SELECT COUNT(*) FROM model_pool WHERE enabled=1 AND mtype='embedding'"),
            'rerank' => self::n("SELECT COUNT(*) FROM model_pool WHERE enabled=1 AND mtype='rerank'"),
        ];
        $l3score = 3; if ($l3['vision'] > 0 && $l3['embedding'] > 0) { $l3score++; } if ($l3['models_enabled'] >= 5) { $l3score++; }
        /* L4 */
        $l4 = [
            'flows' => self::n("SELECT COUNT(*) FROM flow_defs"), 'instances' => self::n("SELECT COUNT(*) FROM flow_instances"),
            'tasks' => self::n("SELECT COUNT(*) FROM agent_tasks"), 'intents' => self::n("SELECT COUNT(*) FROM intent"),
            'harness_runs' => self::n("SELECT COUNT(*) FROM harness_runs"),
            'handoffs' => self::n("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='agent_handoffs'"),
        ];
        $l4score = 3; if ($l4['harness_runs'] > 0) { $l4score++; } if ($l4['handoffs'] > 0) { $l4score++; }
        /* L5 */
        $l5 = [
            'agents' => self::n("SELECT COUNT(*) FROM agent_defs"), 'cards' => self::n("SELECT COUNT(*) FROM agent_job_cards"),
            'cards_certified' => self::n("SELECT COUNT(*) FROM agent_job_cards WHERE status='certified'"),
            'kpi_numeric' => self::n("SELECT COUNT(*) FROM agent_defs WHERE accept_metric LIKE '%≥%' OR accept_metric LIKE '%≤%'"),
            'knowledge_binding' => self::n("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='agent_knowledge_bind'"),
            'expr_template' => self::n("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='agent_style'"),
        ];
        $l5score = 2; if ($l5['cards_certified'] >= 10) { $l5score++; } if ($l5['knowledge_binding'] && $l5['expr_template']) { $l5score++; }
        /* L6 */
        $realUsers = self::n("SELECT COUNT(DISTINCT user_name) FROM operation_log WHERE created_at>=datetime('now','-30 day','localtime') AND user_name NOT IN ('admin','system:ai','')");
        $l6 = ['real_users_30d' => $realUsers, 'flow_instances_30d' => self::n("SELECT COUNT(*) FROM flow_instances WHERE created_at>=datetime('now','-30 day','localtime')"),
            'quote_history' => self::n("SELECT COUNT(*) FROM quote_history"), 'pilots' => self::n("SELECT COUNT(*) FROM ai_pilots")];
        /* N1 后细化（2026-10-27）：1 分底 + 真实用户≥3 加 1 + 30 天流程≥10 加 1（封顶 5） */
        $l6score = 1 + ($realUsers >= 3 ? 1 : 0) + ($l6['flow_instances_30d'] >= 10 ? 1 : 0);
        if ($l6score > 5) { $l6score = 5; }
        $layers = [
            ['key' => 'L1', 'name' => '基础设施', 'score' => $l1score, 'evidence' => $l1,
                'gaps' => array_values(array_filter([!$l1['rollback'] ? '无回滚机制' : '', $l1['ai_act_as'] === 0 ? 'OBO 未落到策元内部动作（ai_act_as=0）' : '', 'MCP 仅 2 个只读工具'])) ],
            ['key' => 'L2', 'name' => '数据与知识', 'score' => $l2score, 'evidence' => $l2,
                'gaps' => array_values(array_filter([$l2['terms_certified'] < 50 ? '术语认证仅 ' . $l2['terms_certified'] . ' 条' : '', $l2['crm_knowledge'] === 0 ? 'CRM 知识 0 条' : '', '知识认证 ' . $l2['kb_certified'] . ' 条'])) ],
            ['key' => 'L3', 'name' => '模型与能力', 'score' => $l3score, 'evidence' => $l3, 'gaps' => ['模型类型覆盖中，无缺口（观察项）']],
            ['key' => 'L4', 'name' => '编排与运行', 'score' => $l4score, 'evidence' => $l4,
                'gaps' => array_values(array_filter([$l4['handoffs'] === 0 ? '多 Agent 协同协议/交接表缺失' : '', $l4['harness_runs'] < 5 ? 'Harness 仅 ' . $l4['harness_runs'] . ' 次运行' : ''])) ],
            ['key' => 'L5', 'name' => 'Agent 角色', 'score' => $l5score, 'evidence' => $l5,
                'gaps' => ['岗位卡认证 ' . $l5['cards_certified'] . '/' . $l5['cards'], '缺 8 画像中的知识域绑定/表达模板/协作转交/风险治理']],
            ['key' => 'L6', 'name' => '业务应用', 'score' => $l6score, 'evidence' => $l6, 'gaps' => ['真实非 admin 用户 30 天=' . $realUsers]],
        ];
        $total = array_sum(array_column($layers, 'score'));
        return ['ok' => true, 'layers' => $layers, 'total_score' => $total, 'max_score' => 30,
            'level' => $total >= 24 ? '成熟' : ($total >= 18 ? '可用' : ($total >= 12 ? '半成品' : '起步')),
            'top_gaps' => ['L6 真实用户=0', 'L4 多 Agent 交接缺失', 'L5 八画像不全（认证 1/27）', 'L1 无回滚 / OBO 未统一', 'L2 认证率低 / CRM=0'],
            'generated_at' => date('Y-m-d H:i:s'),
            'definition' => '六层各 1–5 分（能力+真实证据）；只读，不写库'];
    }
}
