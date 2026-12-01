<?php
/**
 * 附件预览（补 components.php 悬空引用 · 2026-11-30）
 * 支持：图片 / PDF inline / 纯文本（转义）；Office 等格式不解析，仅如实提示下载。
 * 安全：仅白名单附件表 + realpath 目录约束；下载默认仅 admin。
 */
error_reporting(E_ALL & ~E_DEPRECATED);
session_start();
require_once __DIR__ . '/core/Database.php';

$me = $_SESSION['portal_user'] ?? null;
if (!$me) { http_response_code(401); echo '请先登录后再预览附件'; exit; }
$roles = array_map('strval', (array) ($me['roles'] ?? [$me['role'] ?? '']));
$isAdmin = in_array('admin', $roles, true);

$table = (string) ($_GET['table'] ?? '');
$id = (int) ($_GET['id'] ?? 0);
$allowed = ['doc_attachment', 'kb_attachment'];
if (!in_array($table, $allowed, true) || $id <= 0) {
    http_response_code(400); echo '参数错误：table 仅 doc_attachment / kb_attachment，id 必填'; exit;
}

$pdo = Database::pdo();
$st = $pdo->prepare("SELECT id, file_name, file_path, file_size FROM {$table} WHERE id=? AND (deleted_at IS NULL OR deleted_at='')");
$st->execute([$id]);
$a = $st->fetch(PDO::FETCH_ASSOC);
if (!$a) { http_response_code(404); echo '附件不存在或已删除'; exit; }

$base = realpath(__DIR__ . '/../uploads');
$rel = (string) $a['file_path'];
$file = realpath(__DIR__ . '/../uploads/doc/' . $rel);
if (!$file || !$base || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0) {
    $file = realpath(__DIR__ . '/../uploads/' . $rel);
}
if (!$file || !$base || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    http_response_code(404); echo '附件文件不存在或路径不合法'; exit;
}

$name = (string) ($a['file_name'] ?? basename($file));
$mime = function_exists('mime_content_type') ? (string) mime_content_type($file) : 'application/octet-stream';
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

// 下载：默认仅 admin
if (isset($_GET['download'])) {
    if (!$isAdmin) { http_response_code(403); echo '仅管理员可下载附件'; exit; }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file); exit;
}

// 图片：直接输出
if (strpos($mime, 'image/') === 0) {
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($file));
    readfile($file); exit;
}
// PDF：内联预览
if ($mime === 'application/pdf' || $ext === 'pdf') {
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . rawurlencode($name) . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file); exit;
}
// 纯文本：转义后渲染，不执行任何内容
if (in_array($ext, ['txt', 'md', 'csv', 'json', 'log', 'ini'], true) || strpos($mime, 'text/') === 0) {
    $raw = (string) file_get_contents($file);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>', htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), '</title>';
    echo '<div style="font:13px/1.7 ui-monospace,Consolas,monospace;padding:16px;white-space:pre-wrap;word-break:break-all">';
    echo htmlspecialchars(mb_substr($raw, 0, 200000, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    echo '</div>'; exit;
}
// Office 等：不解析、不伪装能力，如实提示
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><meta charset="utf-8"><title>附件预览</title>';
echo '<div style="font:14px/1.8 system-ui;padding:48px;max-width:640px;margin:auto;color:#333">';
echo '<h3>附件：', htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), '</h3>';
echo '<p style="color:#8a8880">该格式（', htmlspecialchars($ext === '' ? $mime : $ext, ENT_QUOTES, 'UTF-8'), '）暂不支持在线解析。</p>';
if ($isAdmin) { echo '<p><a href="/preview.php?table=', htmlspecialchars($table, ENT_QUOTES, 'UTF-8'), '&id=', $id, '&download=1">下载原文件</a></p>'; }
else { echo '<p style="color:#8a8880">下载原文件需管理员权限。</p>'; }
echo '</div>';
