<?php
/**
 * 决策 API（策元）—— G2 单轨：运行期决策的**唯一写入口**（2026-10-27）
 * ------------------------------------------------------------------
 * 背景（评审 B-2 / G2 门槛）：
 *   智味 `decision` 603 行**唯一写入方是一次性 seed 脚本**，无运行期写入、无 UI 消费
 *   ⇒ 过去所有"决策 603 条"的报数，都是历史考古，不是"系统在决策"。
 *
 * 本文件定案（G2）：
 *   · **智味 `decision` = 历史考古表**（只读、不再报数、不再新增）；
 *   · **策元 `decision_trace` = 运行期唯一真源**，本文件提供唯一写入口；
 *   · **无依据不许落决策**（basis_ref 为空 ⇒ 直接拒绝，fail-closed）——
 *     对应智味 `dec_gate()` 的"依据缺失"口径，但这里前移到写入侧，从源头堵住"无据决策"。
 *
 * 端点：
 *   POST /api/decision/record   {subject_type,subject_id,chosen,options[],rejected_reason,basis_ref,decided_by?}
 *   GET  /api/decision/status   自检：本库决策轨迹条数 + 单轨声明
 */
require_once __DIR__ . '/../core/Database.php';

if ($path === '/api/decision/record' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];

    $basis    = trim((string) ($d['basis_ref'] ?? ''));
    $chosen   = trim((string) ($d['chosen'] ?? ''));
    $subjType = trim((string) ($d['subject_type'] ?? ''));
    $subjId   = (int) ($d['subject_id'] ?? 0);

    /* 🔴 依据闸：无依据 ⇒ 拒绝（不落一条"看起来有决定但说不清为什么"的轨迹） */
    if ($basis === '') {
        json_out(['ok' => false, 'error' => ['code' => 'BASIS_REQUIRED',
            'message' => '决策必须带依据（basis_ref）：依据缺失的决策不允许入库']]);
    }
    if ($chosen === '' || $subjType === '') {
        json_out(['ok' => false, 'error' => ['code' => 'BAD_INPUT',
            'message' => 'subject_type 与 chosen 必填']]);
    }

    $options = $d['options'] ?? [];
    if (!is_array($options)) $options = [$options];
    $now = date('Y-m-d H:i:s');
    $who = (string) ($d['decided_by'] ?? ($me['username'] ?? 'unknown'));

    $st = Database::pdo()->prepare(
        'INSERT INTO decision_trace (subject_type,subject_id,intent_id,options_json,chosen,rejected_reason,rules_applied,decided_by,outcome,outcome_metric,outcome_at,created_at,derived_from)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $st->execute([
        $subjType, $subjId, (int) ($d['intent_id'] ?? 0),
        json_encode(array_values($options), JSON_UNESCAPED_UNICODE),
        $chosen,
        (string) ($d['rejected_reason'] ?? ''),
        $basis,                       // rules_applied 存依据原文（可审计）
        $who, '', '', null, $now,
        json_encode(array_values((array) ($d['derived_from'] ?? [])), JSON_UNESCAPED_UNICODE),
    ]);
    json_out(['ok' => true, 'id' => (int) Database::pdo()->lastInsertId(), 'single_source' => 'ceyuan.decision_trace']);
}

if ($path === '/api/decision/status' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $pdo = Database::pdo();
    $n = (int) $pdo->query('SELECT COUNT(*) FROM decision_trace')->fetchColumn();
    $withBasis = (int) $pdo->query("SELECT COUNT(*) FROM decision_trace WHERE COALESCE(rules_applied,'')<>''")->fetchColumn();
    $recent = $pdo->query('SELECT id,subject_type,subject_id,decided_by,outcome_metric,created_at FROM decision_trace ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC);
    json_out([
        'ok' => true,
        'single_source' => 'ceyuan.decision_trace',
        'legacy_tables' => [
            ['engine' => 'zhiwei', 'table' => 'decision', 'status' => 'archaeology', 'read_only' => true,
             'note' => '603 行历史数据，唯一写入方是一次性 seed 脚本；不再作为运行期真源、不再报数'],
        ],
        'trace_total' => $n,
        'trace_with_rules_or_basis' => $withBasis,
        'rules_recorded_pct' => $n > 0 ? round($withBasis * 100 / $n, 1) : 0.0,   // 粗口径：只数 rules_applied 非空，不等于'依据充分'
        'recent' => $recent,
    ]);
}
