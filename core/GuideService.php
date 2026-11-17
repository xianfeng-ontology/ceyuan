<?php
/** 🧭 作业引导服务（老路 2026-08-15：⑨ 作业引导 AI 助手——语音+引导+决策一体化）
 * 核心：用户说人话（我要发货）→ 意图识别（动作+对象）→ 业务上下文查询（订单/库存/凭证真实状态）
 *      → 当前环节判定 + 下一步建议 + 一键跳转 URL —— 能听能点不手录，决策兜底
 */
declare(strict_types=1);
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class GuideService`（平台级治本）。 */
if (class_exists('GuideService', false)) { return; }


class GuideService
{
    /** 动作词表 → 场景 + 目标工作台 */
    private const SCENES = [
        'ship' => [
            'actions' => ['发货', '出货', '销售发货', '送货'],
            'name' => '销售发货', 'icon' => '🚚',
            'center' => '/sales-center.php', 'center_name' => '销售执行台',
            'matdoc' => '/matdoc-center.php',
        ],
        'delivery' => [
            'actions' => ['交付单', '拣配', '装运', '过账发货', 'pgi'],
            'name' => '交付发货', 'icon' => '📦',
            'center' => '/deliver-center.php', 'center_name' => '交付单工作台',
            'matdoc' => '/matdoc-center.php',
        ],
        'receive' => [
            'actions' => ['收货', '采购收货', '入库', '完工入库'],
            'name' => '采购收货/完工入库', 'icon' => '📥',
            'center' => '/matdoc-center.php', 'center_name' => '物料异动台',
            'matdoc' => '/matdoc-center.php',
        ],
        'issue' => [
            'actions' => ['发料', '领料', '生产发料', '领用'],
            'name' => '生产发料', 'icon' => '📤',
            'center' => '/matdoc-center.php', 'center_name' => '物料异动台',
            'matdoc' => '/matdoc-center.php',
        ],
        'return' => [
            'actions' => ['退货', '客户退货', '退回供应商', '退货收回'],
            'name' => '退货处理', 'icon' => '↩️',
            'center' => '/matdoc-center.php', 'center_name' => '物料异动台',
            'matdoc' => '/matdoc-center.php',
        ],
        'reverse' => [
            'actions' => ['冲销', '冲账', '红冲', '冲回'],
            'name' => '凭证冲销', 'icon' => '🔄',
            'center' => '/matdoc-center.php', 'center_name' => '物料异动台',
            'matdoc' => '/matdoc-center.php',
        ],
        'invoice' => [
            'actions' => ['开票', '发票', '开票确认'],
            'name' => '销售开票', 'icon' => '🧾',
            'center' => '/sales-center.php', 'center_name' => '销售执行台',
            'matdoc' => '',
        ],
        'count' => [
            'actions' => ['盘点', '盘点录入', '盘盈', '盘亏'],
            'name' => '库存盘点', 'icon' => '📋',
            'center' => '/count-center.php', 'center_name' => '盘点工作台',
            'matdoc' => '',
        ],
        'convert' => [
            'actions' => ['换算', '单位换算', '换算单位'],
            'name' => '单位换算', 'icon' => '⚖️',
            'center' => '/unit-center.php', 'center_name' => '单位换算台',
            'matdoc' => '',
        ],
        'inspect' => [
            'actions' => ['检验', '质检', '检验批', '放行'],
            'name' => '检验放行', 'icon' => '🔬',
            'center' => '/insp-center.php', 'center_name' => '检验批工作台',
            'matdoc' => '',
        ],
        'trace' => [
            'actions' => ['追溯', '批次追溯', '查批次'],
            'name' => '批次追溯', 'icon' => '🔍',
            'center' => '/trace-center.php', 'center_name' => '批次追溯台',
            'matdoc' => '',
        ],
        'purchase' => [
            'actions' => ['采购申请', '申请采购', '申购', '转采购单'],
            'name' => '采购申请', 'icon' => '📝',
            'center' => '/pr-center.php', 'center_name' => '采购申请台',
            'matdoc' => '',
        ],
        'mrp' => [
            'actions' => ['计划', 'mrp', '净需求', '排产'],
            'name' => 'MRP 计划', 'icon' => '⚡',
            'center' => '/mrp-center.php', 'center_name' => 'MRP 计划台',
            'matdoc' => '',
        ],
        'stock' => [
            'actions' => ['库存', '查库存', '台账', '库位'],
            'name' => '库存查询', 'icon' => '📊',
            'center' => '/stock-center.php', 'center_name' => '库存台账台',
            'matdoc' => '',
        ],
        'bom' => [
            'actions' => ['配方', 'bom', '物料清单', '工艺'],
            'name' => '配方/工艺', 'icon' => '🧬',
            'center' => '/frm-center.php', 'center_name' => '配方管理台',
            'matdoc' => '',
        ],
    ];

    /** 意图识别：文本 → 场景 */
    public static function scene(string $text): array
    {
        $t = mb_strtolower(trim($text));
        foreach (self::SCENES as $key => $cfg) {
            foreach ($cfg['actions'] as $a) {
                if (mb_strpos($t, mb_strtolower($a)) !== false) {
                    return ['scene' => $key, 'cfg' => $cfg];
                }
            }
        }
        return ['scene' => '', 'cfg' => null];
    }

    /** 业务上下文：查真实状态（销售订单链 + 交付单链 + 凭证 + 库存） */
    private static function bizState(): array
    {
        $pdo = Database::pdo();
        $out = ['so_total' => 0, 'so_by_status' => [], 'delivery_open' => 0, 'matdoc_today' => 0, 'stock_low' => 0];
        try {
            foreach ($pdo->query("SELECT data_json FROM generic_records WHERE entity='sales_order'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = json_decode((string) $r['data_json'], true) ?: [];
                $st = (string) ($d['status'] ?? '未知');
                $out['so_total']++;
                $out['so_by_status'][$st] = ($out['so_by_status'][$st] ?? 0) + 1;
            }
        } catch (Throwable $e) {}
        try {
            foreach ($pdo->query("SELECT data_json FROM generic_records WHERE entity='delivery'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = json_decode((string) $r['data_json'], true) ?: [];
                if ((string) ($d['goodsmovementstatus'] ?? '') !== '已过账') { $out['delivery_open']++; }
            }
        } catch (Throwable $e) {}
        try {
            $today = date('Y-m-d');
            $out['matdoc_today'] = (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='mat_doc' AND data_json LIKE '%" . $today . "%'")->fetchColumn();
        } catch (Throwable $e) {}
        try {
            foreach ($pdo->query("SELECT data_json FROM generic_records WHERE entity='stock_master'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = json_decode((string) $r['data_json'], true) ?: [];
                if ((float) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? 0) < 5) { $out['stock_low']++; }
            }
        } catch (Throwable $e) {}
        return $out;
    }

    /** 场景 → 全流程步骤（步骤含环节状态+操作+跳转） */
    public static function steps(string $scene, array $state): array
    {
        $steps = [];
        switch ($scene) {
            case 'ship':
                $steps = [
                    ['step' => 1, 'name' => '订单确认', 'tip' => '确认销售订单已确认（未确认先点 ✅确认）', 'url' => '/sales-center.php', 'btn' => '去确认'],
                    ['step' => 2, 'name' => '生产完工', 'tip' => '自产订单需先完工入库（101）', 'url' => '/matdoc-center.php', 'btn' => '去完工'],
                    ['step' => 3, 'name' => '销售发货', 'tip' => '601 发货扣减台账，或走交付单拣配→装运→过账', 'url' => '/matdoc-center.php', 'btn' => '去发货'],
                    ['step' => 4, 'name' => '开票', 'tip' => '发货后开票，回写订单开票状态', 'url' => '/sales-center.php', 'btn' => '去开票'],
                ];
                break;
            case 'delivery':
                $steps = [
                    ['step' => 1, 'name' => '建交付单', 'tip' => '从销售订单生成交付单（DL-日期-流水）', 'url' => '/deliver-center.php', 'btn' => '去建单'],
                    ['step' => 2, 'name' => '拣配', 'tip' => '按行项目填拣配量（≤交付量，可部分）', 'url' => '/deliver-center.php', 'btn' => '去拣配'],
                    ['step' => 3, 'name' => '装运', 'tip' => '登记装运点/承运商（必须全量拣配）', 'url' => '/deliver-center.php', 'btn' => '去装运'],
                    ['step' => 4, 'name' => '过账发货', 'tip' => 'PGI 生成 601 凭证扣台账，回写订单', 'url' => '/deliver-center.php', 'btn' => '去过账'],
                ];
                break;
            case 'receive':
                $steps = [
                    ['step' => 1, 'name' => '收货过账', 'tip' => '101 收货入库（采购收货/完工入库）', 'url' => '/matdoc-center.php', 'btn' => '去收货'],
                    ['step' => 2, 'name' => '检验联动', 'tip' => '待检物料质检后 321 放行', 'url' => '/insp-center.php', 'btn' => '去检验'],
                    ['step' => 3, 'name' => '批次追溯', 'tip' => '收货批次可追溯来源', 'url' => '/trace-center.php', 'btn' => '去追溯'],
                ];
                break;
            case 'issue':
                $steps = [
                    ['step' => 1, 'name' => '生产发料', 'tip' => '261 发料扣减原料库存', 'url' => '/matdoc-center.php', 'btn' => '去发料'],
                    ['step' => 2, 'name' => '完工入库', 'tip' => '成品 101 入库', 'url' => '/matdoc-center.php', 'btn' => '去完工'],
                ];
                break;
            case 'return':
                $steps = [
                    ['step' => 1, 'name' => '客户退货', 'tip' => '653 退货入库', 'url' => '/matdoc-center.php', 'btn' => '去退货'],
                    ['step' => 2, 'name' => '退供应商', 'tip' => '122 退供应商出库', 'url' => '/matdoc-center.php', 'btn' => '去退货'],
                ];
                break;
            case 'reverse':
                $steps = [
                    ['step' => 1, 'name' => '凭证冲销', 'tip' => '选错凭证用反向移动类型冲销（102/262/602…）', 'url' => '/matdoc-center.php', 'btn' => '去冲销'],
                    ['step' => 2, 'name' => '账本核对', 'tip' => '冲销后核对库存台账', 'url' => '/stock-center.php', 'btn' => '去核对'],
                ];
                break;
            case 'invoice':
                $steps = [
                    ['step' => 1, 'name' => '待开票订单', 'tip' => '执行台找已发货未开票订单', 'url' => '/sales-center.php', 'btn' => '去执行台'],
                    ['step' => 2, 'name' => '开票', 'tip' => '填开票金额（默认订单净额）确认开票', 'url' => '/sales-center.php', 'btn' => '去开票'],
                ];
                break;
            case 'count':
                $steps = [
                    ['step' => 1, 'name' => '建盘点单', 'tip' => '选库位自动带出账面数量', 'url' => '/count-center.php', 'btn' => '去建单'],
                    ['step' => 2, 'name' => '录入实盘', 'tip' => '逐行录实盘数，自动算差异', 'url' => '/count-center.php', 'btn' => '去录入'],
                    ['step' => 3, 'name' => '差异过账', 'tip' => '盘盈/盘亏凭证过账，台账修正', 'url' => '/count-center.php', 'btn' => '去过账'],
                ];
                break;
            case 'convert':
                $steps = [['step' => 1, 'name' => '单位换算', 'tip' => '直接/反向/链式三通道即时换算', 'url' => '/unit-center.php', 'btn' => '去换算']];
                break;
            case 'inspect':
                $steps = [
                    ['step' => 1, 'name' => '检验批', 'tip' => '待检批次检验录入', 'url' => '/insp-center.php', 'btn' => '去检验'],
                    ['step' => 2, 'name' => '放行', 'tip' => '合格 321 放行 / 冻结 331', 'url' => '/insp-center.php', 'btn' => '去放行'],
                ];
                break;
            case 'trace':
                $steps = [['step' => 1, 'name' => '批次追溯', 'tip' => '按批次/物料/凭证查全链路', 'url' => '/trace-center.php', 'btn' => '去追溯']];
                break;
            case 'purchase':
                $steps = [
                    ['step' => 1, 'name' => '建采购申请', 'tip' => 'REQ 建单（语音/点选）', 'url' => '/pr-center.php', 'btn' => '去建单'],
                    ['step' => 2, 'name' => '审批', 'tip' => '审批流通过后转采购单', 'url' => '/pr-center.php', 'btn' => '去审批'],
                    ['step' => 3, 'name' => '转 PO', 'tip' => '一键转采购订单', 'url' => '/pr-center.php', 'btn' => '去转单'],
                ];
                break;
            case 'mrp':
                $steps = [
                    ['step' => 1, 'name' => 'MRP 运行', 'tip' => '净需求=毛需求−可用−已计划', 'url' => '/mrp-center.php', 'btn' => '去运行'],
                    ['step' => 2, 'name' => '转计划', 'tip' => '自产转生产订单 / 外购转采购申请', 'url' => '/mrp-center.php', 'btn' => '去转换'],
                ];
                break;
            case 'stock':
                $steps = [['step' => 1, 'name' => '库存查询', 'tip' => '按物料/库位/批次查台账', 'url' => '/stock-center.php', 'btn' => '去查库存']];
                break;
            case 'bom':
                $steps = [['step' => 1, 'name' => '配方管理', 'tip' => '配方五级审批 + 生成标准 BOM', 'url' => '/frm-center.php', 'btn' => '去配方']];
                break;
        }
        return $steps;
    }

    /** 决策提示：基于业务状态给建议（决策兜底） */
    public static function advise(string $scene, array $state): array
    {
        $tips = [];
        switch ($scene) {
            case 'ship':
            case 'delivery':
            case 'invoice':
                if (($state['so_by_status']['待发货'] ?? 0) > 0) {
                    $tips[] = '有 ' . $state['so_by_status']['待发货'] . ' 单待发货，优先处理（先发货后开票）';
                }
                if (($state['so_by_status']['已发货'] ?? 0) > 0) {
                    $tips[] = '有 ' . $state['so_by_status']['已发货'] . ' 单已发货待开票，别忘了开票闭环';
                }
                if ($state['delivery_open'] > 0) {
                    $tips[] = $state['delivery_open'] . ' 张交付单未过账，检查拣配/装运进度';
                }
                if ($state['stock_low'] > 0) {
                    $tips[] = $state['stock_low'] . ' 项库存低于 5，建议检查是否需补货/排产';
                }
                break;
            case 'receive':
            case 'issue':
                if ($state['stock_low'] > 0) {
                    $tips[] = $state['stock_low'] . ' 项库存偏低，收货后留意';
                }
                break;
            case 'count':
                $tips[] = '盘点过账后台账修正为实盘数，差异凭证留痕';
                break;
        }
        if ($state['matdoc_today'] > 0 && $scene === 'reverse') {
            $tips[] = '今日已过账 ' . $state['matdoc_today'] . ' 笔凭证，冲销前先核对凭证号';
        }
        return $tips;
    }

    /** 总入口：文本 → 引导结果（场景+状态+步骤+建议） */
    public static function guide(string $text): array
    {
        $sc = self::scene($text);
        if (!$sc['scene']) {
            return ['ok' => false, 'msg' => '没听懂你要做什么操作。试试说「我要发货」「盘点」「开票」「收货」等，或直接点下方场景卡片。'];
        }
        $cfg = $sc['cfg'];
        $state = self::bizState();
        $steps = self::steps($sc['scene'], $state);
        $advice = self::advise($sc['scene'], $state);
        return [
            'ok' => true,
            'scene' => $sc['scene'],
            'name' => $cfg['name'], 'icon' => $cfg['icon'],
            'center' => $cfg['center'], 'center_name' => $cfg['center_name'],
            'state' => $state,
            'steps' => $steps,
            'advice' => $advice,
        ];
    }

    /** 场景清单（页面渲染预设卡片用） */
    public static function sceneList(): array
    {
        $out = [];
        foreach (self::SCENES as $key => $cfg) {
            $out[] = ['scene' => $key, 'name' => $cfg['name'], 'icon' => $cfg['icon'], 'actions' => $cfg['actions']];
        }
        return $out;
    }
}
