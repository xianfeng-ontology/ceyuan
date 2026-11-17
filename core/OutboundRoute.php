<?php
/**
 * 🔄 S4 2026-10-08 · 表单提交出站路由（乙线 · 老路拍板「按方案实施」）
 * ---------------------------------------------------------------------------------
 * 链路（S3 方案 §三）：表单保存(appframe fire record.save) → 本 handler 匹配出站路由
 *   → 组 payload → 入 sync_outbound 队列(status=pending) → 管理台人工放行 → 三态留痕。
 * 铁律落点：
 *   · 出口必挂白名单契约（routes 读 sys_config form_outbound_routes，contract 须 out+confirmed）
 *   · 禁表单配置裸 URL（target_url 由契约解析）
 *   · 发送前队列确认（基如山 R4）——本 handler 只入队，绝不直接外发
 *   · XF_OUTBOUND_ENABLED=0 时队列照常可入（查得见），send 侧自行拦截（既有逻辑）
 * 幂等守卫（同 EventBus/OutboundService 家族）。
 */
if (class_exists('OutboundRoute', false)) { return; }

class OutboundRoute
{
    /** 出站路由配置读取（sys_config.form_outbound_routes·零 DDL） */
    public static function routes(): array
    {
        $st = Database::pdo()->prepare("SELECT config_value FROM sys_config WHERE config_key='form_outbound_routes' LIMIT 1");
        $st->execute();
        $v = (string) $st->fetchColumn();
        $j = json_decode($v, true);
        return is_array($j) ? $j : [];
    }

    /** 配置校验（S3 §四口径）：entity 存在 form_defs；contract 存在且 out+confirmed；键名白名单 */
    public static function validateRoute(array $r): string
    {
        $entity = trim((string) ($r['entity'] ?? ''));
        if ($entity === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $entity)) { return '实体名非法'; }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM form_defs WHERE entity=?');
        $st->execute([$entity]);
        if ((int) $st->fetchColumn() === 0) { return '实体 ' . $entity . ' 不存在于 form_defs'; }
        $cid = (int) ($r['contract_id'] ?? 0);
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM integration_contracts WHERE id=? AND direction='out' AND status='confirmed'");
        $st->execute([$cid]);
        if ((int) $st->fetchColumn() === 0) { return '契约 #' . $cid . ' 不存在或不是已确认的出向契约'; }
        if (!is_array($r['target_field_map'] ?? null) || !$r['target_field_map']) { return '字段映射不可为空'; }
        foreach (array_keys($r['target_field_map']) as $k) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $k)) { return '字段映射键名非法：' . $k; }
        }
        /* G3 2026-10-09 · 同 entity 唯一路由约束（S4 遗留收敛：防重复入队） */
        foreach (self::routes() as $exist) {
            if ((string) ($exist['entity'] ?? '') === $entity) { return '实体 ' . $entity . ' 已有出站路由（同实体仅一条·先删旧再配新）'; }
        }
        return '';
    }

    /** EventBus handler 入口：record.save 事件 → 命中路由 → 入队（返回 true=已处理） */
    public static function handleRecordSave(array $event, array $payload, array $config): bool
    {
        try {
            $entity = (string) ($event['entity'] ?? '');
            $recId = (int) ($event['entity_id'] ?? 0);
            if ($entity === '' || $recId <= 0) { return false; }
            foreach (self::routes() as $r) {
                if (empty($r['enabled'])) { continue; }
                if ((string) ($r['entity'] ?? '') !== $entity) { continue; }
                self::enqueueFromRecord($r, $entity, $recId, (string) ($payload['user'] ?? 'system'));
            }
            return true;
        } catch (Throwable $e) {
            try {
                require_once __DIR__ . '/OpLogService.php';
                OpLogService::log('outbound', 'route-error', 0, '出站路由处理异常：' . $e->getMessage(), ['module' => 'outbound', 'sensitivity' => 'normal']);
            } catch (Throwable $e2) { }
            return false;
        }
    }

    /** 从业务记录组 payload 并入队（target_url 由契约端点解析·禁裸 URL） */
    public static function enqueueFromRecord(array $route, string $entity, int $recId, string $who): array
    {
        $pdo = Database::pdo();
        $cid = (int) ($route['contract_id'] ?? 0);
        $epi = (int) ($route['ep_index'] ?? 0);
        /* ① 契约闸：out + confirmed + 端点存在 */
        $st = $pdo->prepare('SELECT source_name, contract FROM integration_contracts WHERE id=? AND direction=\'out\' AND status=\'confirmed\'');
        $st->execute([$cid]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) { return ['ok' => false, 'error' => '出站契约 #' . $cid . ' 不存在或未确认']; }
        $j = json_decode((string) $c['contract'], true);
        $ep = is_array($j) ? ($j['endpoints'][$epi] ?? null) : null;
        if (!is_array($ep)) { return ['ok' => false, 'error' => '契约 #' . $cid . ' 不存在端点 #' . $epi]; }
        /* ② target_url 解析：平台出站接口 /api/out/<契约代号>（自产自销打样拍板）——引擎地址取注册表禁硬编码 */
        require_once __DIR__ . '/SsoService.php';
        $eng = SsoService::engines();
        $xfBase = rtrim((string) ($eng['xianfeng']['base_url'] ?? 'http://127.0.0.1:8080'), '/');
        $target = $xfBase . '/api/out/' . rawurlencode((string) $c['source_name']);
        /* ③ 记录读取 + 字段映射（只取映射声明的键·白名单） */
        $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=? AND entity=?');
        $st->execute([$recId, $entity]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => false, 'error' => '记录 #' . $recId . ' 不存在（entity=' . $entity . '）']; }
        $data = json_decode((string) $row['data_json'], true) ?: [];
        $payload = ['_meta' => ['entity' => $entity, 'record_id' => $recId, 'contract_id' => $cid, 'ep_index' => $epi, 'fetched_at' => date('c')]];
        foreach ((array) ($route['target_field_map'] ?? []) as $outKey => $fieldKey) {
            $payload[(string) $outKey] = (string) ($data[$fieldKey] ?? '');
        }
        /* ④ 入队（status=pending·发送前人工放行·R4） */
        OutboundService::ensureTable();
        $pdo->prepare('INSERT INTO sync_outbound (source_entity, source_id, source_doc, movement_code, movement_type, payload, target_url, created_by) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$entity, $recId, (string) ($data['code'] ?? ('#' . $recId)), 'form_outbound', '表单出站·' . $c['source_name'], json_encode($payload, JSON_UNESCAPED_UNICODE), $target, $who]);
        $qid = (int) $pdo->lastInsertId();
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('outbound', 'route-enqueue', $qid, '表单出站入队：' . $entity . '#' . $recId . ' → 契约#' . $cid . '（队列 id=' . $qid . '·待人工放行·操作人 ' . $who . '）', ['module' => 'outbound', 'sensitivity' => 'normal']);
        } catch (Throwable $eL) { }
        return ['ok' => true, 'queue_id' => $qid];
    }
}
