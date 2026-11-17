<?php
/* 🧬 主数据字段管理（元数据自增长：字段类型/输入方式/枚举/位置/增加类型 可视化配置，保存即生效）
   未来 AI 推荐字段 = 调用本页的保存逻辑往 master_field_defs 写一行 */
session_start();
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/OpLogService.php';
require_once __DIR__ . '/core/MasterFieldDict.php';
function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
$pdo = Database::pdo();

/* 模板选择 */
$code = (string) ($_GET['f'] ?? 'f-raw-master');
$fmSt = $pdo->prepare('SELECT * FROM form_defs WHERE design_mode="master" ORDER BY id'); $fmSt->execute();
$masters = $fmSt->fetchAll(PDO::FETCH_ASSOC);
$cur = null;
foreach ($masters as $m) { if ($m['code'] === $code) { $cur = $m; break; } }
if (!$cur) { $cur = $masters[0] ?? null; if ($cur) { $code = $cur['code']; } }
$layout = $cur ? (json_decode((string) ($cur['layout'] ?? '[]'), true) ?: []) : [];
require_once __DIR__ . '/core/master-render.php';
/* 业务域统一命名（中文(缩写)）：key → 规范名，未知 key 回退 layout 原名 */
$tabDefs = [];
foreach ((array) ($layout['master']['tabs'] ?? []) as $tb) {
    $tabDefs[] = ['key' => (string) ($tb['key'] ?? ''), 'label' => MasterRender::domainLabel((string) ($tb['key'] ?? ''), (string) ($tb['label'] ?? ''))];
}
/* 增删改 */
$msg = '';
/* 🔐 主数据字段维护 = 高等级写操作（B.4 P0-5/P0-6 同规）
   fail-closed：白名单制 —— 未命中即 403，不设"缺省放行" */
$MF_WRITE_ROLES = ['admin', 'developer'];
$mfCanWrite = (bool) array_intersect($MF_WRITE_ROLES, (array) ($me['roles'] ?? [$me['role'] ?? '']));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act']) && !$mfCanWrite) {
    OpLogService::log('deny_write', 'master_field_defs', 0,
        '非授权用户尝试维护主数据字段定义：act=' . (string) ($_POST['act'] ?? '') . ' f=' . $code,
        ['module' => 'master-fields', 'app_code' => 'BZ03', 'domain' => '基础域']);
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('403 · 无权限维护主数据字段定义（需管理员）—— 操作已拒绝并留痕');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act'])) {
    $act = (string) $_POST['act'];
    if ($act === 'add' || $act === 'update') {
        $fn = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($_POST['field_name'] ?? '')));
        $fl = trim((string) ($_POST['field_label'] ?? ''));
        $dtAllowed = array_keys(MasterFieldDict::dataTypes($pdo));
        $itAllowed = array_keys(MasterFieldDict::inputTypes($pdo));
        $dtIn = (string) ($_POST['data_type'] ?? '');
        $itIn = (string) ($_POST['input_type'] ?? '');
        $dt = in_array($dtIn, $dtAllowed, true) ? $dtIn : null;
        $it = in_array($itIn, $itAllowed, true) ? $itIn : null;
        $tab = (string) ($_POST['tab_key'] ?? 'base');
        $grp = trim((string) ($_POST['group_title'] ?? '基础档案'));
        $fill = (string) ($_POST['fill_type'] ?? 'manual');
        $src = trim((string) ($_POST['sync_source'] ?? ''));
        $w = (string) ($_POST['width'] ?? '1/4');
        $req = (int) ($_POST['required'] ?? 0);
        $opts = '';
        if ($it === 'select' || $it === 'bool') {
            $raw = trim((string) ($_POST['enum_options'] ?? ''));
            if ($it === 'bool') {
                $list = [['value' => '0', 'label' => '否', 'desc' => '否', 'sort' => 1], ['value' => '1', 'label' => '是', 'desc' => '是', 'sort' => 2]];
            } else {
                /* 枚举四项解析：每行 字段值|名称|说明|排序号（兼容旧逗号格式） */
                $list = [];
                if (strpos($raw, "\n") !== false) {
                    foreach (explode("\n", $raw) as $ln) {
                        $ln = trim($ln); if ($ln === '') { continue; }
                        $parts = array_map('trim', explode('|', $ln));
                        $list[] = [
                            'value' => (string) ($parts[0] ?? ''),
                            'label' => (string) ($parts[1] ?? ($parts[0] ?? '')),
                            'desc' => (string) ($parts[2] ?? ''),
                            'sort' => (int) ($parts[3] ?? 0),
                        ];
                    }
                } else {
                    foreach (array_values(array_filter(array_map('trim', explode(',', $raw)))) as $i => $o) {
                        $list[] = ['value' => $o, 'label' => $o, 'desc' => '', 'sort' => $i + 1];
                    }
                }
            }
            $opts = json_encode($list, JSON_UNESCAPED_UNICODE);
        }
        if ($dt === null || $it === null) { $msg = '⚠️ 数据类型/输入方式非法，未保存'; }
        else {
            if ($fn !== '' && $fl !== '') {
            $now = date('Y-m-d H:i:s');
            if ($act === 'add') {
                $max = $pdo->prepare('SELECT COALESCE(MAX(sort_order),0)+1 FROM master_field_defs WHERE master_code=?'); $max->execute([$code]);
                $pdo->prepare('INSERT INTO master_field_defs (master_code,tab_key,group_title,field_name,field_label,data_type,input_type,enum_options,fill_type,sync_source,width,required,sort_order,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$code, $tab, $grp, $fn, $fl, $dt, $it, $opts, $fill, $src, $w, $req, (int) $max->fetchColumn(), 'active', $now, $now]);
                $msg = '✅ 字段「' . $fl . '」已增加 —— 表单页立即生效（一键增加）';
            } else {
                $id = (int) ($_POST['id'] ?? 0);
                $oldSt = $pdo->prepare('SELECT data_type,input_type,field_label FROM master_field_defs WHERE id=?');
                $oldSt->execute([$id]); $oldRow = $oldSt->fetch(PDO::FETCH_ASSOC) ?: [];
                $useDt = $dt ?? (string) ($oldRow['data_type'] ?? 'text');
                $useIt = $it ?? (string) ($oldRow['input_type'] ?? 'text');
                $pdo->prepare('UPDATE master_field_defs SET field_label=?,data_type=?,input_type=?,enum_options=?,fill_type=?,sync_source=?,width=?,required=?,group_title=?,tab_key=?,updated_at=? WHERE id=?')
                    ->execute([$fl, $useDt, $useIt, $opts, $fill, $src, $w, $req, $grp, $tab, $now, $id]);
                if ((string) ($oldRow['data_type'] ?? '') !== $useDt || (string) ($oldRow['input_type'] ?? '') !== $useIt) {
                    OpLogService::log('update', 'master_field_defs', $id,
                        '字段类型变更：data_type ' . ($oldRow['data_type'] ?? '') . '→' . $useDt . '；input_type ' . ($oldRow['input_type'] ?? '') . '→' . $useIt,
                        ['module' => 'master-fields', 'app_code' => 'BZ03', 'old_value' => json_encode($oldRow, 320),
                         'new_value' => json_encode(['data_type' => $useDt, 'input_type' => $useIt], 320)]);
                }
                $msg = '✅ 字段已更新';
            }
            } else { $msg = '⚠️ 字段名和标签必填'; }
        }
    } elseif ($act === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE master_field_defs SET status=IF(status="active","disabled","active") WHERE id=?')->execute([$id]);
        $msg = '✅ 已切换状态';
    } elseif ($act === 'del') {
        $id = (int) ($_POST['id'] ?? 0);
        /* ① 取行（含 master_code，供预检与留痕） */
        $g = $pdo->prepare('SELECT master_code,field_name,field_label,data_type,input_type,status,use_count FROM master_field_defs WHERE id=?');
        $g->execute([$id]); $row = $g->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $msg = '⚠️ 字段不存在（可能已被删除）'; }
        else {
            /* ② 引用预检：该 master_code 下是否有用它存过数据的记录 */
            $uc = (int) ($row['use_count'] ?? 0);
            $ent = $pdo->prepare('SELECT entity FROM form_defs WHERE code=?'); $ent->execute([$row['master_code']]);
            $entity = (string) $ent->fetchColumn();
            $recCnt = 0;
            if ($entity !== '') {
                $rs = $pdo->prepare('SELECT COUNT(*) FROM generic_records WHERE entity=? AND json_extract(data_json, ?) IS NOT NULL');
                $rs->execute([$entity, '$.' . $row['field_name']]); $recCnt = (int) $rs->fetchColumn();
            }
            if ($recCnt > 0 || $uc > 0) {
                $pdo->prepare('UPDATE master_field_defs SET status="disabled", updated_at=? WHERE id=?')
                    ->execute([date('Y-m-d H:i:s'), $id]);
                OpLogService::log('delete_refused', 'master_field_defs', $id,
                    "字段「{$row['field_label']}」有数据引用（记录 {$recCnt} 条 / 使用 {$uc} 次）⇒ 已转为【停用】而非删除",
                    ['module'=>'master-fields','app_code'=>'BZ03','old_value'=>json_encode($row, 320)]);
                $msg = '⚠️ 该字段已有数据引用 —— 已转为【停用】（不再出现在表单，数据保留）';
            } else {
                $pdo->prepare('DELETE FROM master_field_defs WHERE id=?')->execute([$id]);
                OpLogService::log('delete', 'master_field_defs', $id,
                    "删除字段「{$row['field_label']}」({$row['master_code']}.{$row['field_name']})，无数据引用",
                    ['module'=>'master-fields','app_code'=>'BZ03','old_value'=>json_encode($row, 320)]);
                $msg = '✅ 已删除（无数据引用）';
            }
        }
    } elseif ($act === 'resort') {
        /* 🧠 自学习排序：按使用频率降序重排（常用字段前置；频率相同保持原序） */
        $rows = $pdo->prepare('SELECT id, use_count, sort_order FROM master_field_defs WHERE master_code=? ORDER BY use_count DESC, sort_order ASC, id ASC'); $rows->execute([$code]);
        $i = 0;
        $upd = $pdo->prepare('UPDATE master_field_defs SET sort_order=? WHERE id=?');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) { $upd->execute([$i++, (int) $r['id']]); }
        $msg = '🧠 已按使用频率重排（常用字段前置）—— 自学习排序完成';
    }
    header('Location: /master-fields.php?f=' . urlencode($code) . '&msg=' . urlencode($msg));
    exit;
}

$fields = $pdo->prepare('SELECT * FROM master_field_defs WHERE master_code=? ORDER BY sort_order'); $fields->execute([$code]);
$fieldRows = $fields->fetchAll(PDO::FETCH_ASSOC);
$byTab = [];
foreach ($fieldRows as $f) { $byTab[(string) $f['tab_key']][(string) $f['group_title']][] = $f; }
$total = count($fieldRows);
$editId = (int) ($_GET['edit'] ?? 0);
$ed = null;
foreach ($fieldRows as $f) { if ((int) $f['id'] === $editId) { $ed = $f; break; } }
$msg = isset($_GET['msg']) ? (string) $_GET['msg'] : $msg;
$fillNames = ['manual' => '自填型', 'stat' => '统计型', 'api' => 'API型'];
$fillTip = ['manual' => '人工录入', 'stat' => '业务单据汇总同步', 'api' => '外部接口同步'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>主数据字段管理</title>
<link rel="stylesheet" href="/assets/css/controls.css">
<link rel="stylesheet" href="/assets/master-fields.css?v=20260818">
</head>
<body>
<div class="wrap">
  <div class="top">
    <a class="back" href="/">‹ 工作台</a>
    <h1>🧬 主数据字段管理</h1>
    <select onchange="location.href='/master-fields.php?f='+this.value">
      <?php foreach ($masters as $m): ?>
      <option value="<?= je($m['code']) ?>" <?= $m['code'] === $code ? 'selected' : '' ?>><?= je($m['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <span class="cnt"><?= (int) $total ?> 字段 · 配置即生效 · AI 可推荐新增</span>
    <form method="post" action="/master-fields.php?f=<?= je($code) ?>" style="display:inline">
      <input type="hidden" name="act" value="resort">
      <button class="btn" type="submit" style="padding:6px 14px;font-size:12px;background:#FAEEDA;color:var(--amber);border:1px solid #F0D9A8">⚡ 按使用频率排序（自学习）</button>
    </form>
    <?php if (in_array('admin', (array) ($me['roles'] ?? []), true)):
        $pendCnt = (int) $pdo->query("SELECT COUNT(*) FROM enum_proposals WHERE status='pending'")->fetchColumn(); ?>
    <button class="btn" type="button" style="padding:6px 14px;font-size:12px;background:#E6F1FB;color:var(--brand2);border:1px solid #B5D4F4" onclick="document.getElementById('ep_review').style.display=document.getElementById('ep_review').style.display==='none'?'block':'none'">➕ 枚举申请<?= $pendCnt > 0 ? ' <b style="color:var(--red-2)">(' . $pendCnt . ')</b>' : '' ?></button>
    <?php endif; ?>
  </div>
  <?php if ($msg): ?><div class="msg"><?= je($msg) ?></div><?php endif; ?>

  <?php if (in_array('admin', (array) ($me['roles'] ?? []), true)): ?>
  <div id="ep_review" style="display:none;background:var(--white);border:1px solid #E8E8E5;border-radius:12px;padding:14px 16px;margin-bottom:14px">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
      <b style="font-size:13px">➕ 枚举申请审批（通用选项 · 管理员确认后生效）</b>
      <span class="cnt">助录词条=个人私有立即生效 ｜ 枚举申请=通用共享审批生效</span>
    </div>
    <table style="width:100%;border-collapse:collapse;font-size:12px">
      <tr style="background:#F5F6F8;color:var(--gray-4)">
        <th style="text-align:left;padding:6px 8px">字段</th><th style="text-align:left;padding:6px 8px">字段值</th><th style="text-align:left;padding:6px 8px">名称</th>
        <th style="text-align:left;padding:6px 8px">说明</th><th style="text-align:left;padding:6px 8px">排序</th><th style="text-align:left;padding:6px 8px">申请人</th><th style="padding:6px 8px">状态/操作</th>
      </tr>
      <?php
      $eps = $pdo->query('SELECT * FROM enum_proposals ORDER BY (status="pending") DESC, id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
      foreach ($eps as $ep):
        $fld = $pdo->prepare('SELECT field_label FROM master_field_defs WHERE master_code=? AND field_name=?'); $fld->execute([$ep['master_code'], $ep['field_name']]);
        $fldLabel = (string) $fld->fetchColumn() ?: $ep['field_name']; ?>
      <tr style="border-top:1px solid #F0EFEC">
        <td style="padding:6px 8px"><?= je($fldLabel) ?> <span class="cnt">(<?= je($ep['field_name']) ?>)</span></td>
        <td style="padding:6px 8px"><code style="font-size:11px;color:#993556"><?= je((string) ($ep['value'] !== '' ? $ep['value'] : $ep['proposal'])) ?></code></td>
        <td style="padding:6px 8px"><b style="color:var(--brand2)"><?= je($ep['proposal']) ?></b></td>
        <td style="padding:6px 8px" class="cnt" title="<?= je((string) $ep['opt_desc']) ?>"><?= je((string) ($ep['opt_desc'] !== '' ? mb_substr($ep['opt_desc'], 0, 18) . (mb_strlen($ep['opt_desc']) > 18 ? '…' : '') : '—')) ?></td>
        <td style="padding:6px 8px" class="cnt"><?= (int) ($ep['opt_sort'] ?? 0) > 0 ? '#' . (int) $ep['opt_sort'] : '末尾' ?></td>
        <td style="padding:6px 8px" class="cnt"><?= je($ep['proposer']) ?></td>
        <td style="padding:6px 8px;text-align:right">
          <?php if ($ep['status'] === 'pending'): ?><span style="color:var(--amber);background:#FAEEDA;padding:1px 8px;border-radius:8px">待审</span>
          <a href="#" style="color:#3B6D11;text-decoration:none;margin-left:8px" onclick="fetch('/api/enum-proposal/approve',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:<?= (int) $ep['id'] ?>})}).then(function(){location.reload()});return false">✅ 通过</a>
          <a href="#" style="color:var(--red-2);text-decoration:none;margin-left:8px" onclick="fetch('/api/enum-proposal/reject',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:<?= (int) $ep['id'] ?>})}).then(function(){location.reload()});return false">✕ 驳回</a>
          <?php else: ?><span style="color:<?= $ep['status'] === 'approved' ? '#3B6D11' : 'var(--red-2)' ?>;background:<?= $ep['status'] === 'approved' ? '#EAF3DE' : '#FCEBEB' ?>;padding:1px 8px;border-radius:8px"><?= $ep['status'] === 'approved' ? '已通过' : '已驳回' ?></span>
          <span class="cnt"><?= je($ep['reviewed_by']) ?> · <?= je((string) ($ep['reviewed_at'] ?? '')) ?></span><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; if (!$eps): ?>
      <tr><td colspan="7" style="padding:14px;text-align:center" class="cnt">暂无枚举申请</td></tr>
      <?php endif; ?>
    </table>
  </div>
  <?php endif; ?>

  <div class="split">
    <div class="left">
      <h3><?= $ed ? '✏️ 编辑字段' : '＋ 新增字段' ?></h3>
      <form method="post" class="frm" action="/master-fields.php?f=<?= je($code) ?>">
        <input type="hidden" name="act" value="<?= $ed ? 'update' : 'add' ?>">
        <?php if ($ed): ?><input type="hidden" name="id" value="<?= (int) $ed['id'] ?>"><?php endif; ?>
        <label>字段名（英文，唯一）</label>
        <input name="field_name" value="<?= je((string) ($ed['field_name'] ?? '')) ?>" <?= $ed ? 'readonly style="background:#F5F3EE"' : '' ?> placeholder="如 moisture / phone_number" required>
        <label>字段标签（中文显示）</label>
        <input name="field_label" value="<?= je((string) ($ed['field_label'] ?? '')) ?>" placeholder="如 水分%" required>
        <div class="row2">
          <div><label>数据类型</label>
            <select name="data_type">
              <?php $dtMap = MasterFieldDict::dataTypes($pdo); $curDt = (string) ($ed['data_type'] ?? ''); ?>
              <?php foreach ($dtMap as $v => $l): ?>
              <option value="<?= je($v) ?>" <?= $curDt === $v ? 'selected' : '' ?>><?= je($l) ?></option>
              <?php endforeach; ?>
              <?php if ($curDt !== '' && !isset($dtMap[$curDt])): ?>
              <option value="<?= je($curDt) ?>" selected>⚠ <?= je($curDt) ?>（历史值·非标准）</option>
              <?php endif; ?>
            </select></div>
          <div><label>输入方式</label>
            <select name="input_type" id="inp_type">
              <?php $itMap = MasterFieldDict::inputTypes($pdo); $curIt = (string) ($ed['input_type'] ?? ''); ?>
              <?php foreach ($itMap as $v => $l): ?>
              <option value="<?= je($v) ?>" <?= $curIt === $v ? 'selected' : '' ?>><?= je($l) ?></option>
              <?php endforeach; ?>
              <?php if ($curIt !== '' && !isset($itMap[$curIt])): ?>
              <option value="<?= je($curIt) ?>" selected>⚠ <?= je($curIt) ?>（历史值·非标准）</option>
              <?php endif; ?>
            </select></div>
        </div>
        <label id="opts_label" style="<?= in_array($ed['input_type'] ?? '', ['select'], true) ? '' : 'display:none' ?>">枚举选项（四项：字段值|名称|说明|排序，一行一个；人和 AI 都理解）</label>
        <?php
        $curOpts = json_decode((string) ($ed['enum_options'] ?? '[]'), true) ?: [];
        $optLines = [];
        foreach ($curOpts as $i => $o) {
            if (is_array($o)) { $optLines[] = (string) ($o['value'] ?? '') . '|' . (string) ($o['label'] ?? '') . '|' . (string) ($o['desc'] ?? '') . '|' . (int) ($o['sort'] ?? 0); }
            else { $optLines[] = (string) $o . '|' . (string) $o . '|' . '|' . ($i + 1); }
        } ?>
        <textarea name="enum_options" id="opts_input" rows="<?= max(3, count($optLines) + 1) ?>" placeholder="如&#10;kg|千克|质量单位|1&#10;g|克|质量单位|2" style="<?= in_array($ed['input_type'] ?? '', ['select'], true) ? '' : 'display:none' ?>;width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--cream-2);border-radius:8px;font-size:12px;font-family:monospace"><?= je(implode("\n", $optLines)) ?></textarea>
        <div id="opts_hint" style="font-size:11px;color:#888780;<?= in_array($ed['input_type'] ?? '', ['select'], true) ? '' : 'display:none' ?>">每行 = 字段值|名称|说明|排序号（说明可空，排序 0=自动末尾）；保存时自动解析</div>
        <div class="row2">
          <div><label>增加位置 · 业务域</label>
            <select name="tab_key">
              <?php foreach ($tabDefs as $tb): ?>
              <option value="<?= je((string) ($tb['key'] ?? '')) ?>" <?= ($ed['tab_key'] ?? 'base') === ($tb['key'] ?? '') ? 'selected' : '' ?>><?= je((string) ($tb['label'] ?? '')) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div><label>增加位置 · 分组</label>
            <input name="group_title" value="<?= je((string) ($ed['group_title'] ?? '基础档案')) ?>" placeholder="分组名"></div>
        </div>
        <div class="row3">
          <div><label>增加类型</label>
            <select name="fill_type" id="fill_type">
              <option value="manual" <?= ($ed['fill_type'] ?? 'manual') === 'manual' ? 'selected' : '' ?>>自填型</option>
              <option value="stat" <?= ($ed['fill_type'] ?? '') === 'stat' ? 'selected' : '' ?>>统计型</option>
              <option value="api" <?= ($ed['fill_type'] ?? '') === 'api' ? 'selected' : '' ?>>API型</option>
            </select></div>
          <div><label id="src_label" style="<?= in_array($ed['fill_type'] ?? 'manual', ['stat', 'api'], true) ? '' : 'display:none' ?>">同步来源</label>
            <input name="sync_source" id="src_input" value="<?= je((string) ($ed['sync_source'] ?? '')) ?>" placeholder="如 采购业务" style="<?= in_array($ed['fill_type'] ?? 'manual', ['stat', 'api'], true) ? '' : 'display:none' ?>"></div>
          <div><label>宽度</label>
            <select name="width">
              <?php foreach (['1/4' => '1格', '1/2' => '2格', '2/3' => '3格', '1/1' => '整行'] as $v => $l): ?>
              <option value="<?= $v ?>" <?= ($ed['width'] ?? '1/4') === $v ? 'selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select></div>
        </div>
        <label class="chk"><input type="checkbox" name="required" value="1" <?= !empty($ed['required']) ? 'checked' : '' ?>> 必填</label>
        <button class="btn btn-p" type="submit"><?= $ed ? '保存修改' : '💾 一键增加字段' ?></button>
        <?php if ($ed): ?><a class="btn gray" href="/master-fields.php?f=<?= je($code) ?>">取消</a><?php endif; ?>
      </form>
    </div>

    <div class="right">
      <div class="stat">字段按业务域页签分组展示 · 输入方式：文本/数字/枚举/日期/多行/邮箱/电话/网址 · 增加类型：自填（人工录入）/ 统计（业务汇总同步）/ API（接口同步，均只读供 AI 参考）</div>
      <?php foreach ($tabDefs as $tb): $tk = (string) ($tb['key'] ?? ''); if (!isset($byTab[$tk])) { continue; } ?>
      <div class="tab-sec">
        <div class="ts-t"><?= je((string) ($tb['label'] ?? $tk)) ?><?php $tc = array_sum(array_map('count', $byTab[$tk])); ?> <span class="cnt"><?= $tc ?> 字段</span></div>
        <div class="ts-b">
          <?php foreach ($byTab[$tk] as $grp => $fs): ?>
          <div class="grp">📁 <?= je($grp) ?></div>
          <table>
            <tr><th style="width:160px">字段名</th><th>标签</th><th>类型</th><th>输入</th><th>增加类型</th><th>枚举</th><th>使用</th><th style="width:110px">操作</th></tr>
            <?php foreach ($fs as $f): ?>
            <tr class="<?= $f['status'] === 'disabled' ? 'b-off' : '' ?>">
              <td><code style="font-size:11px"><?= je((string) $f['field_name']) ?></code></td>
              <td><?= je((string) $f['field_label']) ?><?= (int) $f['required'] ? ' <b style="color:var(--red-2)">*</b>' : '' ?></td>
              <td><?= je((string) $f['data_type']) ?></td>
              <td><?= je((string) $f['input_type']) ?></td>
              <td><span class="badge b-<?= je((string) $f['fill_type']) ?>"><?= je($fillNames[$f['fill_type']] ?? $f['fill_type']) ?></span><?= $f['sync_source'] ? ' <span class="cnt">' . je((string) $f['sync_source']) . '</span>' : '' ?></td>
              <td class="cnt"><?php
                $opts = json_decode((string) ($f['enum_options'] ?? '[]'), true);
                if (is_array($opts)) {
                    $labels = []; $tips = [];
                    foreach ($opts as $oi => $o) {
                        if (is_array($o)) {
                            $labels[] = (string) ($o['label'] ?? ($o['value'] ?? ''));
                            $d = (string) ($o['desc'] ?? ''); $tips[] = (string) ($o['value'] ?? '') . ($d !== '' ? '：' . $d : '');
                        } else { $labels[] = (string) $o; $tips[] = (string) $o; }
                    }
                    echo '<span title="' . je(implode("\n", $tips)) . '">' . je(implode('/', array_slice($labels, 0, 3)) . (count($labels) > 3 ? '…' : '')) . '</span>';
                }
              ?></td>
              <td class="cnt"><?= (int) $f['use_count'] ?><span title="字段使用次数（保存时有值 +1），自学习排序依据"> 🧠</span></td>
              <td class="op">
                <a href="/master-fields.php?f=<?= je($code) ?>&edit=<?= (int) $f['id'] ?>">编辑</a>
                <form method="post" style="display:inline" action="/master-fields.php?f=<?= je($code) ?>"><input type="hidden" name="act" value="toggle"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><a href="#" onclick="this.closest('form').submit();return false"><?= $f['status'] === 'active' ? '停用' : '启用' ?></a></form>
                <form method="post" style="display:inline" action="/master-fields.php?f=<?= je($code) ?>" onsubmit="return confirm('确定删除该字段？已存数据不受影响')"><input type="hidden" name="act" value="del"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><a class="red" href="#" onclick="this.closest('form').submit();return false">删除</a></form>
              </td>
            </tr>
            <?php endforeach; ?>
          </table>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<script>
/* 输入方式=枚举 → 显示枚举选项；增加类型=统计/API → 显示同步来源 */
var it=document.getElementById('inp_type'), ol=document.getElementById('opts_label'), oi=document.getElementById('opts_input');
var ft=document.getElementById('fill_type'), sl=document.getElementById('src_label'), si=document.getElementById('src_input');
function sync(){ var s=it.value==='select'; ol.style.display=s?'':'none'; oi.style.display=s?'':'none'; var f=ft.value==='stat'||ft.value==='api'; sl.style.display=f?'':'none'; si.style.display=f?'':'none'; }
it.addEventListener('change',sync); ft.addEventListener('change',sync); sync();
</script>
</body>
</html>
