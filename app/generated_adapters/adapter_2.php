<?php
/** 鲜锋 · 对接适配器（AI 读文档生成 · 人工确认 · 自动执行）
 * 源系统：智味引擎 | 生成：IntegrationBrainService
 * 说明：本脚本由对接契约生成，拉取原生数据落独立原生湖。
 * 2026-11-11 拆分部署：取智味数据统一经 CrossSso 签名通道
 *   （CA 校验 + X-Sig-* 与 X-XF-* 双签名 + 一次性 nonce），默认基址由系统外
 *   cross-sso.ini 注入；互信关闭时回退原契约基址 + EngineAuth，行为不变。
 */
require_once __DIR__ . '/../../core/CrossSso.php';
require_once __DIR__ . '/../../core/CrossSsoApi.php';
$base  = getenv('XF_RAW_智味引擎_BASE') ?: CrossSso::base('zhiwei');
$rawDb = __DIR__ . '/../../data/raw/' . basename('智味引擎') . '.db';
@mkdir(dirname($rawDb), 0777, true);
$pdo = new PDO('sqlite:' . $rawDb);
$pdo->exec('CREATE TABLE IF NOT EXISTS raw_payload (id INTEGER PRIMARY KEY AUTOINCREMENT, endpoint TEXT, method TEXT, payload TEXT, fetched_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$endpoints = [
    ['GET', '/api/v1/status'],
    ['GET', '/api/v1/todo-summary'],
    ['GET', '/api/v1/me'],
    ['GET', '/api/v1/habits'],
    ['GET', '/api/v1/domain/stats'],
    ['GET', '/api/v1/search/semantic'],
];
$rows = 0;
foreach ($endpoints as [$method, $path]) {
    $q = [];
    $p = $path;
    $qpos = strpos($p, '?');
    if ($qpos !== false) {
        parse_str(substr($p, $qpos + 1), $q);
        $p = substr($p, 0, $qpos);
    }
    $r = CrossSsoApi::call('zhiwei', $base, $p, $q, null, $method, null, 30);
    $body = $r['body'];
    if ($body === '') { continue; }
    $st = $pdo->prepare('INSERT INTO raw_payload (endpoint, method, payload) VALUES (?,?,?)');
    $st->execute([$path, $method, mb_substr($body, 0, 4000)]);
    $rows++;
}
echo json_encode(['ok' => true, 'rows' => $rows, 'raw_db' => $rawDb], JSON_UNESCAPED_UNICODE);
