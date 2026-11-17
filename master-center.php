<?php
/* 📚 主数据工作台（老路定版：主数据专用布局的桌面入口）
   列出全部 design_mode=master 的主数据表单（原料/后续包材/在制品/产品/设备…），卡片式进入 */
session_start();
require_once __DIR__ . '/core/Database.php';
function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
header('Cache-Control: no-store, no-cache, must-revalidate');
$pdo = Database::pdo();
$forms = $pdo->query("SELECT * FROM form_defs WHERE design_mode='master' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$info = [];
foreach ($forms as $f) {
    $layout = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
    $m = (array) ($layout['master'] ?? []);
    $tabCount = count((array) ($m['tabs'] ?? []));
    $fieldCount = 0;
    foreach ((array) ($m['tabs'] ?? []) as $tb) {
        foreach ((array) ($tb['groups'] ?? []) as $g) { $fieldCount += count((array) ($g['fields'] ?? [])); }
    }
    $cf = json_decode((string) ($f['code_format'] ?? '{}'), true) ?: [];
    $recs = $pdo->prepare('SELECT COUNT(*) FROM generic_records WHERE entity=?'); $recs->execute([$f['entity']]);
    $info[] = ['tab' => $tabCount, 'fields' => $fieldCount, 'prefix' => (string) ($cf['prefix'] ?? ''), 'recs' => (int) $recs->fetchColumn()];
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>主数据工作台</title>
<link rel="stylesheet" href="/assets/css/controls.css">
<link rel="stylesheet" href="/assets/master-center.css?v=20260816">
</head>
<body>
<div class="wrap">
  <div class="top">
    <a class="back" href="/">‹ 返回工作台</a>
    <h1>📚 主数据工作台</h1>
    <span style="font-size:12px;color:#888780">通用主表 + 业务域子表 · 信息条 + 8 域页签 + 三级分类引用 · 审批版本留痕</span>
  </div>
  <?php if (!$forms): ?>
    <div class="empty">暂无主数据模板 —— 从「原料主数据」开始创建</div>
  <?php else: ?>
  <div class="grid">
    <?php foreach ($forms as $i => $f): $it = $info[$i] ?? []; ?>
    <a class="card" href="/form.php?f=<?= htmlspecialchars($f['code'], ENT_QUOTES) ?>">
      <div class="t"><span class="icon">🧬</span><?= htmlspecialchars((string) ($f['name'] ?: $f['code']), ENT_QUOTES) ?></div>
      <div class="desc">主数据专用布局 · <?= (int) ($it['tab'] ?? 0) ?> 域页签 / <?= (int) ($it['fields'] ?? 0) ?> 字段<br>编码前缀 <b><?= htmlspecialchars((string) ($it['prefix'] ?? ''), ENT_QUOTES) ?></b> · 自动流水</div>
      <div class="meta"><span>已登记 <b><?= (int) ($it['recs'] ?? 0) ?></b> 条</span><span>提交 / 审批 / 版本留痕</span></div>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
</body>
</html>
