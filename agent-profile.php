<?php
/* ═══════════════════════════════════════════════════════════
   🧑‍💼 数字员工能力画像（P0-5 B · 2026-10-16 · 基如山位 · 纯只读四源聚合）
   身份(agent_defs) + 经验(agent_experiences) + 核验记录(flow_logs) + 编排参与(agent_tasks)
   本地 27 员工 + 智味 26 员工（只读镜像，不可达则标离线）
   ═══════════════════════════════════════════════════════════ */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';
require_once __DIR__ . '/core/AgentProfileService.php';
$pdo = Database::pdo();
$user = $_SESSION['portal_user'] ?? null;
if (!$user) { header('Location: /login'); exit; }

/* ── 本地员工 + 四源聚合（一条大 JOIN 不可行，逐源分取后内存合并——量级 27 人×4 查询可承受） ── */
$locals = $pdo->query("SELECT code,name,icon,domain,role,knowledge_domain FROM agent_defs WHERE enabled=1 ORDER BY domain,id")->fetchAll(PDO::FETCH_ASSOC);
$expCnt = [];
foreach ($pdo->query('SELECT agent_key, COUNT(*) c, MAX(created_at) last_at FROM agent_experiences GROUP BY agent_key') as $r) { $expCnt[$r['agent_key']] = ['c' => (int) $r['c'], 'last' => $r['last_at']]; }
$expScene = [];
foreach ($pdo->query('SELECT agent_key, scene FROM agent_experiences ORDER BY id DESC LIMIT 300') as $r) {
    if (!isset($expScene[$r['agent_key']])) { $expScene[$r['agent_key']] = []; }
    if (count($expScene[$r['agent_key']]) < 3) { $expScene[$r['agent_key']][] = $r['scene']; }
}
$flCnt = [];
foreach ($pdo->query("SELECT actor, COUNT(*) c, MAX(created_at) last_at FROM flow_logs WHERE actor LIKE 'agent:%' GROUP BY actor") as $r) {
    $flCnt[$r['actor']] = ['c' => (int) $r['c'], 'last' => $r['last_at']];
}
$flLast = [];
foreach ($pdo->query("SELECT actor, comment FROM flow_logs WHERE actor LIKE 'agent:%' ORDER BY id DESC LIMIT 200") as $r) {
    if (!isset($flLast[$r['actor']])) { $flLast[$r['actor']] = mb_substr((string) $r['comment'], 0, 60); }
}
$orCnt = [];
foreach ($pdo->query('SELECT cards_json, created_at FROM agent_tasks ORDER BY id DESC LIMIT 100') as $r) {
    foreach (json_decode((string) $r['cards_json'], true) ?: [] as $c) {
        $k = $c['agent_code'] ?? '';
        if ($k === '') { continue; }
        if (!isset($orCnt[$k])) { $orCnt[$k] = ['c' => 0, 'last' => '']; }
        $orCnt[$k]['c']++;
        if ($orCnt[$k]['last'] === '') { $orCnt[$k]['last'] = (string) $r['created_at']; }
    }
}

/* ── 智味员工（只读镜像；经验来自对侧库只读，核验/编排在本地无则标 —） ── */
$remoteOk = true; $remotes = [];
try {
    $remotes = AgentProfileService::remoteAgentList('zhiwei');
} catch (Throwable $e) { $remoteOk = false; }
$remoteExp = [];
if ($remotes) {
    try {
        $rdb = new PDO('sqlite:file:D:/wnmp/WWW/zhiwei/data/zhiwei.db?mode=ro');
        foreach ($rdb->query('SELECT agent_key, COUNT(*) c FROM agent_experiences GROUP BY agent_key') as $r) { $remoteExp[$r['agent_key']] = (int) $r['c']; }
    } catch (Throwable $e) { $remoteExp = []; }
}

function agCard(array $a, string $engineTag, int $expC, array $scenes, int $flC, string $flLast, int $orC, string $orLast): string
{
    $tag = $engineTag !== '' ? '<span style="font-size:10.5px;background:#534AB7;color:#fff;padding:1px 8px;border-radius:6px">' . htmlspecialchars($engineTag) . '</span>' : '';
    $sceneTxt = $scenes ? implode('；', array_map('htmlspecialchars', array_slice($scenes, 0, 2))) : '—';
    $h = '<div class="pcard">';
    $h .= '<div class="ph">' . ($a['icon'] ?: '🤖') . ' <b>' . htmlspecialchars((string) $a['name']) . '</b> ' . $tag . '</div>';
    $h .= '<div class="ps">' . htmlspecialchars((string) $a['code']) . ' · ' . htmlspecialchars((string) ($a['domain'] ?: '—')) . ' · 知识域 <b style="color:var(--brand,#0f6e56)">' . htmlspecialchars((string) ($a['knowledge_domain'] ?: '—')) . '</b></div>';
    $h .= '<div class="prow">💼 职责：' . htmlspecialchars(mb_substr((string) ($a['role'] ?: '—'), 0, 50)) . '</div>';
    $h .= '<div class="prow">🧠 经验：<b>' . $expC . '</b> 条' . ($sceneTxt !== '—' ? ' · 近：' . $sceneTxt : '') . '</div>';
    $h .= '<div class="prow">🔍 流程核验：<b>' . $flC . '</b> 次' . ($flLast !== '' ? ' · ' . htmlspecialchars($flLast) : '') . '</div>';
    $h .= '<div class="prow">🚀 编排参与：<b>' . $orC . '</b> 次' . ($orLast !== '' ? ' · ' . htmlspecialchars(substr($orLast, 0, 16)) : '') . '</div>';
    $h .= '</div>';
    return $h;
}
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>🧑‍💼 数字员工画像 · 策元</title>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<script src="/assets/toast.js"></script>
<style>
body{margin:0;font-family:'Segoe UI','Microsoft YaHei',sans-serif;background:#faf9f6;color:#2c2c2a;padding:16px 20px}
h1{font-size:19px}
.sub{font-size:11.5px;color:var(--sub,#6b6a66);margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:10px;margin-bottom:16px}
.pcard{background:#fff;border:1px solid var(--line,#e8e6df);border-radius:12px;padding:12px 14px}
.ph{font-size:14px;margin-bottom:4px}
.ps{font-size:11px;color:var(--sub,#6b6a66);margin-bottom:6px}
.prow{font-size:11.5px;color:#444;margin-top:3px;line-height:1.5}
.prow b{color:var(--brand,#0f6e56)}
.group{margin-bottom:16px}
.group h2{font-size:14px;margin:0 0 8px}
.offline{font-size:12px;color:var(--sub)}
</style>
</head>
<body>
<h1>🧑‍💼 数字员工能力画像</h1>
<div class="sub">身份 · 知识域 · 经验 · 流程核验 · 编排参与 —— 四源聚合只读（本地 <?= count($locals) ?> 人 · 智味 <?= $remoteOk ? count($remotes) : '不可达' ?> 人）</div>

<div class="group">
  <h2>🏢 本地员工（策元）</h2>
  <div class="grid">
  <?php
  foreach ($locals as $a) {
      $c = $a['code'];
      $e = $expCnt[$c] ?? ['c' => 0, 'last' => ''];
      $f = $flCnt['agent:' . $c] ?? ['c' => 0, 'last' => ''];
      $o = $orCnt[$c] ?? ['c' => 0, 'last' => ''];
      echo agCard($a, '', (int) $e['c'], $expScene[$c] ?? [], (int) $f['c'], $flLast['agent:' . $c] ?? '', (int) $o['c'], $o['last']);
  }
  ?>
  </div>
</div>

<div class="group">
  <h2>🔗 跨引擎员工（智味·只读镜像）</h2>
  <?php if (!$remoteOk || !$remotes): ?><div class="offline">智味引擎不可达——跨引擎员工画像暂缺（流程/编排中绑定的智味员工仍可按降级路径处理）</div>
  <?php else: ?><div class="grid">
  <?php
  foreach ($remotes as $a) {
      $c = $a['code'];
      $ec = $remoteExp[$c] ?? 0;
      echo agCard($a, '智味', $ec, [], 0, '', 0, '');
  }
  ?>
  </div><?php endif; ?>
</div>

<a href="/desktop.php" style="font-size:12px;color:var(--brand2,#185fa5)">← 返回工作台</a>
</body>
</html>
