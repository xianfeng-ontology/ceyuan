<?php
/**
 * 灵萃最小闭环 · 待确认清单（T16-UI · 2026-10-27）
 * ------------------------------------------------------------------
 * 页面只做两件事：列出"AI 已出决策草案、等人点确认"的预警；点【确认】触发
 * 人确认 + 回填智味（AlertLoopService::confirm）。
 * 口径：AI 只出草案；**人点了才回填**；一条预警只回填一次（幂等）。
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/AlertLoopService.php';

if ($path === '/api/alert-loop/pending' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true, 'items' => AlertLoopService::pending(), 'open_alerts' => AlertLoopService::openAlerts()]);
}

if ($path === '/api/alert-loop/decide' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $alertId = (int) ($d['alert_id'] ?? 0);
    if ($alertId <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD_INPUT']]); }
    foreach (AlertLoopService::openAlerts(100) as $a) {
        if ((int)$a['id'] === $alertId) { json_out(AlertLoopService::decide($a)); }
    }
    json_out(['ok' => false, 'error' => '预警不存在或已处置']);
}

if ($path === '/api/alert-loop/confirm' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($d['trace_id'] ?? 0);
    if ($id <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD_INPUT']]); }
    $r = AlertLoopService::confirm($id, (string)($me['username'] ?? 'unknown'), $d['choice'] ?? null);
    json_out($r);
}
