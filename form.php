<?php
/**
 * 📝 业务表单页（form_meta 引擎呈现端）
 * 访问：/form.php?f=表单代号（如 rn-form）
 * 表单定义来自 form_defs（分区布局 + 子表 sub_tables + 编码规则 code_format）
 * 数据存入 generic_records；支持：子表增删行/行内计算/合计、大配小等高布局、
 *        🤖 AI 辅助录入（拍照识别/语音录入/文本批量导入/AI 填充）、单据编码 + 二维码
 */
session_start();
require __DIR__ . '/core/EngineAuth.php';
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
require __DIR__ . '/core/ModelRouter.php';
require __DIR__ . '/core/Perm.php';
require_once __DIR__ . '/core/smart-entry.php';
require_once __DIR__ . '/core/voice-assistant.php';
require_once __DIR__ . '/core/OpLogService.php';

function cur(): ?array { return $_SESSION['portal_user'] ?? null; }
function je(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$user = cur();
if (!$user) {
    header('Location: /login');
    exit;
}

$code = (string) ($_GET['f'] ?? '');
if ($code === '') { die('缺少表单代号：?f=xxx'); }

/* 🪟 弹窗纯片段模式（FD-S1 · 2026-09-13 · 颜如栅）
   依据：老路 2026-09-13「新增的表单都在弹出的窗口中进行。这样有利于布局。」
        ＋ 终极标准 v2 L117「d1280 = 主编辑（1280×960 固定不压缩）」/ L523「字段数 ≥11 必升 1280」
        ＋ AGENTS.md §B.10.6 第一项设计能力「表单设计器要能设计出能弹出为新增层的窗口表单」。
   语义：?dialog=1 ⇒ 只输出【表单主体片段】（无页头 / 无导航 / 无页签 / 无左栏记录列表），
        供 `AppModal`（assets/js/app-modal.js）以 iframe 装入 `.se-dlg.d1280` 共享壳。
   🔴 零侵入：不传该参数时，下方所有既有整页分支逐字节不变（47 个 APP 现有逻辑不受影响）。 */
$DIALOG = (string) ($_GET['dialog'] ?? '') === '1';

/* 兜底：PHP 8.5 + GBK 环境下 urlencoded POST 自动解析偶发丢值/乱码（富文本 HTML 长内容含 %3C%2F 序列时）
   方案：parse_str 处理数组键（_subs）→ 对自动解析为空但 raw 实际有值的标量字段，用手动 urldecode 补齐 */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && strpos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/x-www-form-urlencoded') !== false) {
    $__raw = (string) file_get_contents('php://input');
    if ($__raw !== '') {
        $__parsed = [];
        parse_str($__raw, $__parsed);
        foreach (explode('&', $__raw) as $__pair) {
            if ($__pair === '') { continue; }
            $__eq = strpos($__pair, '=');
            if ($__eq === false) { continue; }
            $__k = urldecode(substr($__pair, 0, $__eq));
            $__v = urldecode(substr($__pair, $__eq + 1));
            if (($__parsed[$__k] ?? '') === '' && $__v !== '') { $__parsed[$__k] = $__v; }
        }
        if ($__parsed !== []) { $_POST = $__parsed; }
    }
}

$pdo = Database::pdo();

/* ---------- 数据操作（POST） ---------- */
$act = (string) ($_POST['act'] ?? '');
if ($act === 'save') {
    $form = $pdo->prepare('SELECT * FROM form_defs WHERE code=?'); $form->execute([$code]);
    $f = $form->fetch(PDO::FETCH_ASSOC);
    if ($f) {
        $data = [];
        /* 本体绑定模式：字段白名单实时来自 cat_field（改本体 → 保存字段跟着变）；参数中心发布子集 ∩ 过滤 */
        if (!empty($f['category_code'])) {
            $fot = (string) ($f['ont_type'] ?? 'org'); if (!in_array($fot, ['org', 'mat', 'equ', 'prc', 'qlt', 'doc', 'kb'], true)) { $fot = 'org'; }
            $ofl = $pdo->prepare('SELECT field_code AS field, data_type AS ftype FROM cat_field WHERE category_code=? AND ont_type=? AND disabled=0'); $ofl->execute([$f['category_code'], $fot]);
            $fieldsArr = $ofl->fetchAll(PDO::FETCH_ASSOC);
            $pc = json_decode((string) ($f['publish_conf'] ?? '{}'), true) ?: [];
            $pf = array_values(array_filter(array_map('strval', (array) ($pc['fields'] ?? [])), fn ($x) => $x !== ''));
            if ($pf) { $fieldsArr = array_values(array_filter($fieldsArr, fn ($fl) => in_array((string) $fl['field'], $pf, true))); }
        } else {
            $fields = $pdo->prepare('SELECT field, ftype FROM field_meta WHERE entity=? AND enabled=1'); $fields->execute([$f['entity']]);
            $fieldsArr = $fields->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($fieldsArr as $fl) {
            $k = $fl['field'];
            if (!isset($_POST[$k])) { continue; }
            $v = (string) $_POST[$k];
            if ($fl['ftype'] === 'number') { $v = $v === '' ? '' : (string) (float) $v; }
            elseif ($fl['ftype'] === 'bool') { $v = $v === '1' ? '1' : '0'; }
            $data[$k] = $v;
        }
        /* 🔐 脱敏字段保存护栏（2026-12-03）
           —— 病根：更新是 **整体覆盖** `data_json`（见下方 UPDATE），若渲染层把涉密字段打成
              `****`（readonly 也会提交），一保存就把星号写进库；若干脆不提交，字段会被抹掉。
           —— 治法：凡该用户对该字段 mode=mask/hidden 的，**一律不接受 POST 值**：
              取库里原值写回（新记录则留空）。这样"看不到"与"改不坏"同时成立。 */
        try {
            require_once __DIR__ . '/core/mask-inc.php';
            require_once __DIR__ . '/core/FieldMaskService.php';
            $__entS = (string) ($f['entity'] ?? '');
            $__eidS = (int) ($_POST['edit_id'] ?? 0);   /* ⚠ 本作用域内 $editId 尚未定义（它在下方 280 行才算），必须自己取 */
            $__oldS = [];
            if ($__eidS > 0 && $__entS !== '') {
                $__os = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=? AND entity=?');
                $__os->execute([$__eidS, $__entS]);
                $__oldS = json_decode((string) $__os->fetchColumn(), true) ?: [];
            }
            foreach ($fieldsArr as $fl2) {
                $k2 = (string) $fl2['field'];
                if ($k2 === '') { continue; }
                $md = FieldMaskService::mode($__entS, $k2, (array) $user);
                if ($md === 'mask' || $md === 'hide') {
                    $data[$k2] = array_key_exists($k2, $__oldS) ? $__oldS[$k2] : ($data[$k2] ?? '');
                }
            }
        } catch (Throwable $__e) {
            /* 护栏异常不得丢数据：整次保存拒绝，交人工（宁可不存，不可写坏） */
            json_out(['ok' => false, 'error' => '涉密字段保存护栏异常，已拒绝本次保存：' . $__e->getMessage()]);
        }
        /* v2 布局：独有控件字段（非 field_meta）也收集存储 + 必填校验（服务端兜底） */
        require_once __DIR__ . '/core/FormLayout.php';
        require_once __DIR__ . '/core/FormControls.php';
        require_once __DIR__ . '/core/FlowEngine.php';
        require_once __DIR__ . '/core/SubTableService.php';
        $layoutRaw = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
        /* ══════════════════════════════════════════════════════════════════
         * 🎛 DM-S3-R ②⑥：渲染侧 flag 占位（真正的定义在【渲染路径】的 $layoutRaw 旁）
         * ⚠️ 教训：本处是【POST 保存分支】的作用域 —— 在这里定义渲染用 flag 会
         *    "GET 渲染时 Undefined variable"（实测事故：AI 条整条消失）。
         *    故此处只读一次供保存分支使用，渲染侧另有同名定义（见渲染段）。
         * ══════════════════════════════════════════════════════════════════ */
        /* 🧬 主数据模式：字段来自 master_field_defs（元数据自增长——配置在表里，AI 可推荐新增），必填校验 + 收集 */
        if (is_array($layoutRaw) && ($f['design_mode'] ?? '') === 'master') {
            $mst = $pdo->prepare('SELECT * FROM master_field_defs WHERE master_code=? AND status="active" ORDER BY sort_order'); $mst->execute([$code]);
            $mc = [];
            foreach ($mst->fetchAll(PDO::FETCH_ASSOC) as $mf) {
                $ctl = [
                    'type' => (string) ($mf['input_type'] ?: 'text'),
                    'name' => (string) $mf['field_name'],
                    'label' => (string) $mf['field_label'],
                ];
                $opts = json_decode((string) ($mf['enum_options'] ?? ''), true);
                if (is_array($opts) && $opts) {
                    $ctl['options'] = $opts;
                    /* subtable 子表配置在 enum_options.columns（修复 2026-08-15：master 模式子表保存丢失 columns，行数据收集不到） */
                    if (($ctl['type'] ?? '') === 'subtable' && isset($opts['columns']) && is_array($opts['columns'])) {
                        $ctl['columns'] = $opts['columns'];
                    }
                }
                if ((int) $mf['required']) { $ctl['required'] = 1; }
                $mc[] = $ctl;
            }
            $masterSubs = [];
            foreach ($mc as $ctl) {
                $k = (string) ($ctl['name'] ?? '');
                if ($k === '') { continue; }
                if (($ctl['type'] ?? '') === 'subtable') {
                    $cols = (array) ($ctl['columns'] ?? []);
                    if (isset($_POST['_subs'][$k]) && is_array($_POST['_subs'][$k])) {
                        $rowsArr = [];
                        foreach ($_POST['_subs'][$k] as $r) {
                            if (!is_array($r)) { continue; }
                            $clean = []; $nonEmpty = false;
                            foreach ($cols as $c) {
                                $fk = (string) ($c['name'] ?? '');
                                if ($fk === '') { continue; }
                                $v = (string) ($r[$fk] ?? '');
                                if ($v !== '') { $nonEmpty = true; }
                                $clean[$fk] = $v;
                            }
                            if ($nonEmpty) { $rowsArr[] = $clean; }
                        }
                        $masterSubs[$k] = $rowsArr;
                    }
                    continue;
                }
                if (!empty($ctl['required']) && trim((string) ($_POST[$k] ?? '')) === '') {
                    header('Location: /form.php?f=' . urlencode($code) . '&err=' . urlencode('字段「' . ($ctl['label'] ?? $k) . '」为必填'));
                    exit;
                }
                if (isset($_POST[$k]) && !array_key_exists($k, $data)) {
                    $v = (string) $_POST[$k];
                    if (($ctl['type'] ?? '') === 'number') { $v = $v === '' ? '' : (string) (float) $v; }
                    elseif (($ctl['type'] ?? '') === 'bool') { $v = $v === '1' ? '1' : '0'; }
                    $data[$k] = $v;
                }
            }
            if ($masterSubs) { $data['_subs'] = $masterSubs; }
            /* 分类引用字段（动态级联：prefix+序号 cat_lv1..N 每层独立 + cat_path 完整路径 JSON）直接收集 */
            $ccfg = (array) ($layoutRaw['master']['category'] ?? []);
            $cprefix = (string) ($ccfg['prefix'] ?? preg_replace('/\d+$/', '', (string) ($ccfg['lv1'] ?? 'cat_lv1')));
            if ($cprefix === '') { $cprefix = 'cat_lv'; }
            foreach ($_POST as $pk => $pv) {
                if (is_string($pk) && preg_match('/^' . preg_quote($cprefix, '/') . '\d+$/', $pk)) { $data[$pk] = (string) $pv; }
            }
            if (isset($_POST['cat_path'])) { $data['cat_path'] = (string) $_POST['cat_path']; }
            /* 信息条恒在字段（layout.master.info.fields，如 code/name——控件定义在 layout.controls，不在字段表）
               不收集则保存时丢失（既有缺陷，2026-08-14 修复） */
            foreach ((array) ($layoutRaw['master']['info']['fields'] ?? []) as $ifk) {
                $ictl = (array) ($layoutRaw['controls'][$ifk] ?? []);
                if (!$ictl || !isset($_POST[$ifk])) { continue; }
                $iv = (string) $_POST[$ifk];
                if (($ictl['type'] ?? 'text') === 'number') { $iv = $iv === '' ? '' : (string) (float) $iv; }
                $data[$ifk] = $iv;
            }
            /* 🧠 字段自学习（集大成）：记录字段使用频率——有值的字段 use_count+1（常用字段前置的输入） */
            $used = [];
            foreach ($mc as $ctl) {
                $k = (string) ($ctl['name'] ?? '');
                if ($k !== '' && isset($data[$k]) && trim((string) $data[$k]) !== '' && !str_starts_with($k, 'cat_')) { $used[] = $k; }
            }
            if ($used) {
                $now2 = date('Y-m-d H:i:s');
                $uc = $pdo->prepare('UPDATE master_field_defs SET use_count=use_count+1, last_used_at=? WHERE master_code=? AND field_name=?');
                foreach ($used as $uk) { $uc->execute([$now2, $code, $uk]); }
            }
        } elseif (is_array($layoutRaw) && FormLayout::isV2($layoutRaw)) {
            $v2C = FormLayout::normalize($layoutRaw)['controls'];
            foreach ($v2C as $ctl) {
                $k = (string) ($ctl['name'] ?? '');
                if ($k === '') { continue; }
                if (!empty($ctl['required']) && trim((string) ($_POST[$k] ?? '')) === '') {
                    header('Location: /form.php?f=' . urlencode($code) . '&err=' . urlencode('字段「' . ($ctl['label'] ?? $k) . '」为必填'));
                    exit;
                }
                if (isset($_POST[$k]) && !array_key_exists($k, $data)) {
                    $v = (string) $_POST[$k];
                    if ($ctl['type'] === 'number') { $v = $v === '' ? '' : (string) (float) $v; }
                    elseif ($ctl['type'] === 'bool') { $v = $v === '1' ? '1' : '0'; }
                    $data[$k] = $v;
                }
            }
        }
        /* 子表明细：只收定义内列，过滤全空行 */
        $subDefs = json_decode((string) ($f['sub_tables'] ?? '[]'), true) ?: [];
        if ($subDefs && isset($_POST['_subs']) && is_array($_POST['_subs'])) {
            $subsData = [];
            foreach ($subDefs as $sd) {
                $sk = (string) ($sd['key'] ?? '');
                if ($sk === '' || !isset($_POST['_subs'][$sk]) || !is_array($_POST['_subs'][$sk])) { continue; }
                $rowsArr = [];
                foreach ($_POST['_subs'][$sk] as $r) {
                    if (!is_array($r)) { continue; }
                    $clean = []; $nonEmpty = false;
                    foreach ((array) ($sd['cols'] ?? []) as $c) {
                        $fk = (string) ($c['field'] ?? '');
                        if ($fk === '') { continue; }
                        $v = (string) ($r[$fk] ?? '');
                        if ($v !== '') { $nonEmpty = true; }
                        $clean[$fk] = $v;
                    }
                    if ($nonEmpty) { $rowsArr[] = $clean; }
                }
                $subsData[$sk] = $rowsArr;
            }
            if ($subsData) { $data['_subs'] = $subsData; }
        }
        /* 单据编码：配置了 code_format 且无编码 → 自动生成（页签4位+6位流水 RC01000001 / 前缀-日期-流水 · MAX 防重 · 满号自动加位） */
        $codeFmt = json_decode((string) ($f['code_format'] ?? '{}'), true) ?: [];
        if (!empty($codeFmt['prefix']) && ($data['code'] ?? '') === '') {
            $prefix = (string) $codeFmt['prefix'];
            $df = (string) ($codeFmt['date_format'] ?? '');
            $day = $df !== '' ? date($df) : '';
            $base = $prefix . ($day !== '' ? '-' . $day : '');
            $seqLen = max(1, (int) ($codeFmt['seq_len'] ?? 6));
            $sep = $day !== '' ? '-' : ''; // 无日期（页签+流水）直接拼接无连字符：RC01000001
            // 流水取 MAX（防删除记录后 COUNT 重复）；满号自动加位（999999 → 1000000）
            $maxSt = $pdo->prepare("SELECT MAX(json_extract(data_json, '$.code')) FROM generic_records WHERE entity=? AND json_extract(data_json, '$.code') LIKE ?");
            $maxSt->execute([$f['entity'], $base . $sep . '%']);
            $maxCode = (string) $maxSt->fetchColumn();
            $seq = 1;
            if ($maxCode !== '' && strpos($maxCode, $base . $sep) === 0) {
                $numPart = substr($maxCode, strlen($base) + strlen($sep));
                if (ctype_digit($numPart)) { $seq = (int) $numPart + 1; }
            }
            $seqStr = (string) $seq;
            $padLen = max($seqLen, strlen($seqStr)); // 满号自动加位
            $data['code'] = $base . $sep . str_pad($seqStr, $padLen, '0', STR_PAD_LEFT);
            /* 业务编码字段同步：code_field 配置（如 forecastcode）→ 自动编号同填（readonly 字段不提交也能拿到） */
            if (($data['code'] ?? '') !== '' && !empty($codeFmt['code_field'])) {
                $data[(string) $codeFmt['code_field']] = $data['code'];
            }
        }
        $now = date('Y-m-d H:i:s');
        $editId = (int) ($_POST['edit_id'] ?? 0);
        /* 📦 实体治理接入：编码字段自动填充 + 唯一约束校验（EntityService · 实体中心规范） */
        require_once __DIR__ . '/core/EntityService.php';
        $stCodeF = $pdo->prepare('SELECT field FROM field_meta WHERE entity=? AND is_code=1 AND enabled=1 LIMIT 1');
        $stCodeF->execute([$f['entity']]);
        $codeField = $stCodeF->fetchColumn();
        if ($codeField && ($data[$codeField] ?? '') === '') {
            $data[$codeField] = EntityService::codeGen((string) $f['entity']);
        }
        $stU = $pdo->prepare('SELECT field, label FROM field_meta WHERE entity=? AND is_unique=1 AND enabled=1');
        $stU->execute([$f['entity']]);
        foreach ($stU->fetchAll(PDO::FETCH_ASSOC) as $uf) {
            $uv = (string) ($data[$uf['field']] ?? '');
            if ($uv !== '' && !EntityService::uniqueValidate((string) $f['entity'], (string) $uf['field'], $uv, $editId)) {
                json_out(['ok' => false, 'error' => '「' . (string) $uf['label'] . '」已存在重复值：' . $uv . '（唯一约束）']);
            }
        }
        if ($editId > 0) {
            $__json = json_encode($data, JSON_UNESCAPED_UNICODE);
            if ($__json === false) { json_out(['ok' => false, 'error' => '保存失败：字段内容不是合法 UTF-8（常见于从 GBK 终端/Excel 粘贴）——请转 UTF-8 后重试']); }
            $pdo->prepare('UPDATE generic_records SET data_json=?,updated_at=? WHERE id=? AND entity=?')
                ->execute([$__json, $now, $editId, $f['entity']]);
            $retId = $editId;
        } else {
            $__json = json_encode($data, JSON_UNESCAPED_UNICODE);
            if ($__json === false) { json_out(['ok' => false, 'error' => '保存失败：字段内容不是合法 UTF-8（常见于从 GBK 终端/Excel 粘贴）——请转 UTF-8 后重试']); }
            $pdo->prepare('INSERT INTO generic_records (entity,data_json,created_by,created_at,updated_at) VALUES (?,?,?,?,?)')
                ->execute([$f['entity'], $__json, (string) ($user['username'] ?? ''), $now, $now]);
            $retId = (int) $pdo->lastInsertId();
        }
        /* 📜 操作日志（老路 2026-08-20：业务增删改查监控，敏感实体强制） */
        try {
            OpLogService::log($editId > 0 ? 'update' : 'create', (string) ($f['entity'] ?? $code), (int) $retId,
                ($editId > 0 ? '更新' : '新增') . '「' . (string) ($f['name'] ?? $code) . '」#' . $retId . ' ' . (string) ($data['name'] ?? $data['title'] ?? $data['code'] ?? ''),
                ['module' => 'form:' . $code, 'app_code' => (string) ($f['app_code'] ?? ''), 'domain' => (string) ($f['domain'] ?? '')]);
        } catch (Throwable $e) {}
        /* M3 主子表独立建表：v2 layout 中配了 table 的 subtable → 建表 + 全量重写行（事务） */
        if ($retId > 0) {
            $v2Raw = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
            if (is_array($v2Raw) && FormLayout::isV2($v2Raw)) {
                $v2C = FormLayout::normalize($v2Raw)['controls'];
                foreach ($v2C as $cid => $ctl) {
                    if (($ctl['type'] ?? '') !== 'subtable') { continue; }
                    $tbl = (string) ($ctl['table'] ?? '');
                    if ($tbl === '' || !SubTableService::validateTable($tbl)) { continue; }
                    $sk = (string) ($ctl['name'] ?? $cid);
                    $cols = (array) ($ctl['columns'] ?? []);
                    SubTableService::ensureTable($tbl, $cols);
                    $rows = [];
                    if (isset($_POST['_subs'][$sk]) && is_array($_POST['_subs'][$sk])) {
                        foreach ($_POST['_subs'][$sk] as $r) {
                            if (!is_array($r)) { continue; }
                            $clean = []; $nonEmpty = false;
                            foreach ($cols as $c) {
                                $fk = (string) ($c['name'] ?? '');
                                if ($fk === '') { continue; }
                                $vv = (string) ($r[$fk] ?? '');
                                if ($vv !== '') { $nonEmpty = true; }
                                $clean[$fk] = $vv;
                            }
                            if ($nonEmpty) { $rows[] = $clean; }
                        }
                    }
                    SubTableService::replaceRows($tbl, $retId, $rows, $cols);
                }
            }
        }
        /* 🔀 F7 流程绑定：表单绑定了流程且无活跃实例 → 保存后自动启动流程（FlowEngine 边驱动） */
        $flowId = (int) ($f['flow_id'] ?? 0);
        if ($flowId > 0 && $retId > 0) {
            $exi = $pdo->prepare('SELECT COUNT(*) FROM flow_instances WHERE biz_type=? AND biz_id=?');
            $exi->execute(['form:' . $code, $retId]);
            if ((int) $exi->fetchColumn() === 0) {
                $bizCode = (string) ($data['code'] ?? ('#' . $retId));
                $r = FlowEngine::start($flowId, 'form:' . $code, $retId, $bizCode, $data, $user);
                if (!empty($r['ok']) && !empty($r['id'])) {
                    $iid2 = (int) $r['id'];
                    $pdo->prepare('UPDATE flow_instances SET orig_biz=? WHERE id=?')
                        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $iid2]);
                    $data['status'] = 'pending';
                    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')
                        ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), $retId]);
                }
            }
        }
        /* 🧠 语音→智能填报知识沉淀（2026-08-18 · 老路：系统吸收人员知识习惯越来越聪明）
           人工确认保存成功后才沉淀（防 AI 草案污染）；prefill 来源（语音预填）→ 词条挂订单类型孙项 */
        if ($retId > 0 && isset($_GET['prefill']) && $_GET['prefill'] !== '') {
            try {
                $pfRaw = json_decode((string) $_GET['prefill'], true) ?: [];
                if (is_array($pfRaw) && count($pfRaw) > 0) {
                    require_once __DIR__ . '/core/KbService.php';
                    /* 表单 → 订单类型孙项（资源分类归属） */
                    $kbCat = '';
                    $catOf = ['f-po-master' => 'DOC_PO_NB', 'f-sales-order' => 'DOC_SO_OR', 'f-prod-order' => 'DOC_PP_YBSM'];
                    if (isset($catOf[$code])) { $kbCat = $catOf[$code]; }
                    foreach ($pfRaw as $fn => $fv) {
                        if (!is_string($fv) || $fv === '' || strlen($fv) > 60) { continue; }
                        /* 与 term 采集同口径：source='term:{字段}:{值}'，content 标记语音来源 */
                        $src = 'term:' . $fn . ':' . $fv;
                        $title = '助录词条：' . $fn . '=' . $fv;
                        $content = '字段「' . $fn . '」语音填报值「' . $fv . '」（' . $code . ' 人工确认保存）——人员习惯表达';
                        $w = 1.0;
                        $pdo->prepare("INSERT INTO kb_docs (dtype,source,biz_id,title,content,fts,weight,resource_category,created_at,updated_at) VALUES ('term',?,0,?,?,?,?,?,datetime('now','localtime'),datetime('now','localtime'))
                            ON CONFLICT(dtype,source,biz_id) DO UPDATE SET title=?, content=?, resource_category=?, updated_at=datetime('now','localtime')")
                            ->execute([$src, $title, $content, KbService::bigram($title . ' ' . $content), $w, $kbCat, $title, $content, $kbCat]);
                    }
                }
            } catch (Throwable $e) { /* 沉淀失败不影响保存 */ }
        }
        /* 🔗 引用血缘：扫描 reference 控件 → 写 data_lineage（A 引用 B → B 是 A 的上游） */
        try {
            require_once __DIR__ . '/app/Services/LineageService.php';            $layoutRaw2 = json_decode((string) ($f['layout'] ?? '[]'), true) ?: [];
            if (is_array($layoutRaw2) && FormLayout::isV2($layoutRaw2)) {
                $v2C2 = FormLayout::normalize($layoutRaw2)['controls'];
                $recTitle = (string) ($data['title'] ?? ($data['name'] ?? ('#' . $retId)));
                foreach ($v2C2 as $ctl2) {
                    if (($ctl2['type'] ?? '') !== 'reference') { continue; }
                    $k2 = (string) ($ctl2['name'] ?? '');
                    if ($k2 === '' || empty($_POST[$k2])) { continue; }
                    $refs2 = json_decode((string) $_POST[$k2], true) ?: [];
                    foreach ($refs2 as $ref2) {
                        if (!is_array($ref2) || empty($ref2['id'])) { continue; }
                        LineageService::add([
                            'engine' => 'xianfeng',
                            'from_type' => 'form:' . $code, 'from_id' => (string) $retId, 'from_name' => $recTitle,
                            'to_type' => (string) ($ref2['type'] ?? 'form'), 'to_id' => (string) $ref2['id'], 'to_name' => (string) ($ref2['title'] ?? ('#' . $ref2['id'])),
                            'relation' => 'refer', 'operator' => (string) ($user['username'] ?? ''), 'detail' => '表单引用',
                        ]);
                    }
                }
            }
        } catch (Throwable $e) { /* 血缘失败不阻断保存 */ }
        /* 📌 助录词条：主数据保存时，文本字段的值自动记频（千人千面 · 高频上浮） */
        if (($f['design_mode'] ?? '') === 'master' && !empty($data)) {
            try {
                $now = date('Y-m-d H:i:s');
                $uk = (string) ($user['username'] ?? '');
                $stT = $pdo->prepare('INSERT INTO assist_entries (user_key,form_code,field_name,term,use_count,is_custom,last_used_at,created_at) VALUES (?,?,?,?,1,0,?,?) ON CONFLICT(user_key,form_code,field_name,term) DO UPDATE SET use_count=use_count+1, last_used_at=excluded.last_used_at');
                $stF = $pdo->prepare('SELECT field_name FROM master_field_defs WHERE master_code=? AND input_type="text" AND fill_type="manual" AND status="active"');
                $stF->execute([$code]);
                $textFields = $stF->fetchAll(PDO::FETCH_COLUMN);
                foreach ($textFields as $tf) {
                    $tv = trim((string) ($data[$tf] ?? ''));
                    if ($tv !== '' && mb_strlen($tv) <= 100 && $tv !== $tf) {
                        $stT->execute([$uk, $code, $tf, $tv, $now, $now]);
                    }
                }
            } catch (Throwable $e) { /* 助录记频失败不阻断保存 */ }
        }
        $loc = '/form.php?f=' . urlencode($code) . '&saved=1&id=' . $retId;
        if (($f['design_mode'] ?? '') === 'master') { $loc .= '&edit=' . $retId; } /* 主数据左右布局：保存后右侧回显 */
        header('Location: ' . $loc);
        exit;
    }
}
if ($act === 'delete') {
    $did = (int) ($_POST['id'] ?? 0);
    /* 📜 删除前查实体 → 记录操作日志（敏感实体强制 + critical 告警） */
    try {
        $delSt = $pdo->prepare('SELECT entity, data_json FROM generic_records WHERE id=?');
        $delSt->execute([$did]);
        $delRow = $delSt->fetch(PDO::FETCH_ASSOC);
        if ($delRow) {
            $delData = json_decode((string) ($delRow['data_json'] ?? '{}'), true) ?: [];
            OpLogService::log('delete', (string) ($delRow['entity'] ?? $code), $did,
                '删除「' . (string) ($delData['name'] ?? $delData['title'] ?? $delData['code'] ?? ('#' . $did)) . '」',
                ['module' => 'form:' . $code, 'old_value' => mb_substr((string) ($delRow['data_json'] ?? ''), 0, 500)]);
        }
    } catch (Throwable $e) {}
    $pdo->prepare('DELETE FROM generic_records WHERE id=?')->execute([$did]);
    header('Location: /form.php?f=' . urlencode($code));
    exit;
}

/* ---------- 加载表单定义 ---------- */
$formSt = $pdo->prepare('SELECT * FROM form_defs WHERE code=? AND enabled=1'); $formSt->execute([$code]);
$form = $formSt->fetch(PDO::FETCH_ASSOC);
if (!$form) { die('表单不存在或未启用：' . je($code)); }
$entity = (string) $form['entity'];
$layout = json_decode((string) $form['layout'], true) ?: [];
/* ══════════════════════════════════════════════════════════════════════════
 * 🎛 DM-S3-R ②③：【渲染路径】的 AI 能力开关（本单 form.php 的唯一改动点 · captain 裁 (甲)）
 * --------------------------------------------------------------------------
 * 由来：`.ff-ai-bar` 与 `.ast-wrap` 均在本文件内【无条件渲染】；
 *       而 `data-noai="1"` 的唯一消费侧 assets/js/ast-auto.js 只豁免 🎤📌，
 *       **管不到 AI 条** ⇒ 设计器只做 UI 必然空转（= 假功能）。
 * 口径：读 layout.flags.{ai_bar,ast}；**缺省 = 显示**（= 改前行为，零回归）。
 * 边界：只读两个 flag；不改渲染逻辑、不动其他 APP、不动 master 门禁。
 * ⚠️ 作用域教训：必须定义在【渲染路径】（此处），不能放进 `if ($act === 'save')`
 *    分支 —— 否则 GET 渲染时 Undefined variable，AI 条整条消失（实测事故）。
 * ══════════════════════════════════════════════════════════════════════════ */
$AI_BAR_ON = ((int) (($layout['flags']['ai_bar'] ?? 1)) !== 0);
$AST_ON    = ((int) (($layout['flags']['ast'] ?? 1)) !== 0);
/* ⚠️ 闭包可见性兜底：`.ast-wrap` 门控处在闭包内，读不到上面两个局部变量 ⇒
   同时写入 $GLOBALS（键名带 DMS3R 前缀，避免与既有全局冲突）。 */
$GLOBALS['__DMS3R_AST_ON'] = $AST_ON;
// v2 布局检测（表单设计器 v2：html + controls 注入模型）
require_once __DIR__ . '/core/FormLayout.php';
require_once __DIR__ . '/core/FormControls.php';
require_once __DIR__ . '/core/FormVars.php';
require_once __DIR__ . '/core/FlowEngine.php';
require_once __DIR__ . '/core/SubTableService.php';
$layoutV2 = is_array($layout) && FormLayout::isV2($layout) ? FormLayout::normalize($layout) : null;
/* 🖿 DM-S6 甲档·第1批（颜如栅 2026-09-14）· 【页面级】定义（ID / 宽 / 高）→ 运行期落到页面最外层容器
   口径：留空 = 不输出（走既有默认 ⇒ 零回归）；宽度一旦显式定义，则让位（不再强加 max-width:1700px）。 */
$pgCfg = ['id' => '', 'width' => '', 'height' => ''];
if (is_array($layoutV2) && is_array($layoutV2['page'] ?? null)) { $pgCfg = array_merge($pgCfg, $layoutV2['page']); }
$pgIdAttr = $pgCfg['id'] !== '' ? ' id="' . je($pgCfg['id']) . '"' : '';
/* 📐 DM-S6 · 布局档位（颜如栅 2026-09-14 · 承老路「布局档位 400/600/800/1280/A4 ⇒ 设计时就见真实宽度」）
   ⇒ 输出 `data-page-tier`，由 `assets/form.css` 按档限宽（**与设计器同口径** ⇒ 保 W1：画布=运行页）。
   缺省（''）⇒ 不输出该属性 ⇒ 走既有自适应（**零回归**）。 */
$__pgTier = (string) ($pgCfg['size'] ?? '');
$pgTierAttr = in_array($__pgTier, ['400', '600', '800', '1280', 'a4'], true) ? ' data-page-tier="' . $__pgTier . '"' : '';
$__pgSt = [];
if ($pgCfg['width'] !== '')  { $__pgSt[] = 'width:' . $pgCfg['width']; }
if ($pgCfg['height'] !== '') { $__pgSt[] = 'min-height:' . $pgCfg['height']; }
$pgStyleAttr = $__pgSt ? ' style="' . implode(';', $__pgSt) . ($pgCfg['width'] !== '' ? '' : ';max-width:1700px') . '"' : '';
/* 🧮 DM-S6 甲档·第2批（颜如栅 2026-09-14）· 【表单级】控件样式默认（label 排布 + 默认宽度）
   口径：`layout.form.labelPos` ∈ row|col（缺省 row=既有横向）；`layout.form.defaultWidth` ∈ 六档（缺省 1/1=整行）。
        仅作用于"未显式设 width 的控件"与 label 排布；显式定义优先 ⇒ 零回归。 */
$__formCfg = ['labelPos' => 'row', 'defaultWidth' => '1/1'];
if (is_array($layoutV2) && is_array($layoutV2['form'] ?? null)) { $__formCfg = array_merge($__formCfg, $layoutV2['form']); }
$__formDefW = in_array((string) $__formCfg['defaultWidth'], ['1/1', '1/2', '1/3', '2/3', '1/4', '3/4'], true) ? (string) $__formCfg['defaultWidth'] : '1/1';
$__labelCls = ((string) $__formCfg['labelPos']) === 'col' ? ' f-label-col' : '';
/* 🧩 DM-S6 遗留清（颜如栅 2026-09-14）· 分区外壳开关：off ⇒ 运行页剥掉 <fieldset class="f-section"> 壳（字段照常显示） */
$__sectionsOff = ((string) ($__formCfg['sections'] ?? 'on')) === 'off';
/* 🧮 DM-S6 · 12 分栅格契约开关（颜如栅 2026-09-14）：表单打标 `form.grid='12'` ⇒ 新契约（六档精确）；否则旧 4 列 */
$__grid12 = ((string) ($__formCfg['grid'] ?? '')) === '12';
/* 🧾 打印预览模式（?print=1）：控件值 span 化输出（原生只读展示） */
$printMode = (int) ($_GET['print'] ?? 0) === 1;
$listFields = json_decode((string) $form['list_fields'], true) ?: [];
$subDefs = json_decode((string) ($form['sub_tables'] ?? '[]'), true) ?: [];
$subMap = [];
foreach ($subDefs as $sd) { if (isset($sd['key'])) { $subMap[(string) $sd['key']] = $sd; } }
$codeFmt = json_decode((string) ($form['code_format'] ?? '{}'), true) ?: [];
$hasCode = !empty($codeFmt['prefix']);

/* 🧬 本体绑定模式：form_defs.category_code 非空 → 字段实时读分类本体（cat_field）——改本体即改业务表 */
$ONT = null;
$catCode = (string) ($form['category_code'] ?? '');
$catOntType = (string) ($form['ont_type'] ?? 'org');
if (!in_array($catOntType, ['org', 'mat', 'equ', 'prc', 'qlt', 'doc', 'kb'], true)) { $catOntType = 'org'; }
/* 🔒 只读视图标记：所有路径默认可编辑；本体绑定+发布角色未命中时才置只读 */
$ONT_RO = false;
if ($catCode !== '') {
    $oc = $pdo->prepare('SELECT category_code,category_name,icon,color FROM cat_category WHERE category_code=? AND ont_type=?'); $oc->execute([$catCode, $catOntType]);
    $ocat = $oc->fetch(PDO::FETCH_ASSOC);
    if ($ocat) {
        $of = $pdo->prepare('SELECT * FROM cat_field WHERE category_code=? AND ont_type=? AND disabled=0 ORDER BY field_group, sort_order'); $of->execute([$catCode, $catOntType]);
        $ocatFields = $of->fetchAll(PDO::FETCH_ASSOC);
        /* 📤 参数中心发布配置：publish_conf {fields: 发布字段子集, roles: 维护角色} */
        $pubC = json_decode((string) ($form['publish_conf'] ?? '{}'), true) ?: [];
        $pubFields = array_values(array_filter(array_map('strval', (array) ($pubC['fields'] ?? [])), fn ($x) => $x !== ''));
        $pubRoles = array_values(array_filter(array_map('strval', (array) ($pubC['roles'] ?? [])), fn ($x) => $x !== ''));
        if ($pubFields) { $ocatFields = array_values(array_filter($ocatFields, fn ($f) => in_array((string) $f['field_code'], $pubFields, true))); }
        /* 🔒 维护角色：配置了且当前用户角色不命中 → 表单只读（看得见，改不了） */
        if ($pubRoles) {
            $meRoles = (array) ($_SESSION['portal_user']['roles'] ?? []);
            $ONT_RO = !in_array('admin', $meRoles, true) && !array_intersect($pubRoles, $meRoles);
        }
        if ($ocatFields) { $ONT = ['cat' => $ocat, 'fields' => $ocatFields]; }
    }
}

/* ---------- 加载字段定义 + 字典 ---------- */
$fd = $pdo->prepare('SELECT * FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort'); $fd->execute([$entity]);
$fields = $fd->fetchAll(PDO::FETCH_ASSOC);
$fmap = [];
foreach ($fields as $f) { $fmap[$f['field']] = $f; }
/* 本体绑定模式：字段映射来自本体（cat_field → field_meta 格式），左侧列表/评论/校验共用 */
if ($ONT) {
    $fields = [];
    foreach ($ONT['fields'] as $i => $f) {
        $fields[] = ['entity' => $entity, 'field' => (string) $f['field_code'], 'label' => (string) $f['field_name'],
            'ftype' => ((string) $f['data_type'] === 'number') ? 'number' : 'text', 'sort' => $i, 'dict_key' => '', 'enabled' => 1];
    }
    $fmap = [];
    foreach ($fields as $f) { $fmap[$f['field']] = $f; }
    if (!$listFields) { $listFields = array_slice(array_column($fields, 'field'), 0, 3); }
}
$dicts = [];
foreach ($fields as $f) {
    if ($f['dict_key'] !== '' && !isset($dicts[$f['dict_key']])) {
        $dl = $pdo->prepare('SELECT code,label FROM dict_meta WHERE dict_key=? AND enabled=1 ORDER BY weight DESC,use_count DESC,sort'); $dl->execute([$f['dict_key']]);
        $dicts[$f['dict_key']] = $dl->fetchAll(PDO::FETCH_ASSOC);
    }
}
/* v2 布局：select 控件 dict 键字典也加载（智味 2026-08-20：v2 select 用 dict 键引用字典）
   —— S0 补齐母本：策元此前缺此块（B.10.5 克隆即漂移），整块自智味同源复用 */
if ($layoutV2) {
    foreach ($layoutV2['controls'] as $v2ctl) {
        if (($v2ctl['type'] ?? '') !== 'select') { continue; }
        $dk = (string) ($v2ctl['dict'] ?? ($v2ctl['dict_key'] ?? ''));
        if ($dk !== '' && !isset($dicts[$dk])) {
            $dl = $pdo->prepare('SELECT code,label FROM dict_meta WHERE dict_key=? AND enabled=1 ORDER BY weight DESC,use_count DESC,sort'); $dl->execute([$dk]);
            $dicts[$dk] = $dl->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

/* ---------- 记录列表（含编辑回填 · 导航数据权限过滤） ---------- */
$editRec = null;
$rs = $pdo->prepare('SELECT * FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 200'); $rs->execute([$entity]);
$records = $rs->fetchAll(PDO::FETCH_ASSOC);
/* 🔐 导航数据权限：配置了 nav 规则 → 只显示匹配记录（如 created_by:{user} 只见自己的） */
$navF = Perm::navFilter($entity, $user);
if ($navF) {
    [$nfField, $nfVal] = $navF;
    $records = array_values(array_filter($records, function ($r) use ($nfField, $nfVal) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        return (string) ($d[$nfField] ?? '') === $nfVal;
    }));
}
$editId = (int) ($_GET['edit'] ?? ($_GET['id'] ?? 0));
if ($editId > 0) {
    foreach ($records as $r) { if ((int) $r['id'] === $editId) { $editRec = ['id' => (int) $r['id'], 'data' => json_decode((string) $r['data_json'], true) ?: [], 'created_by' => (string) ($r['created_by'] ?? ''), 'created_at' => (string) ($r['created_at'] ?? '')]; break; } }
}
/* 🔐 列表链路字段脱敏（2026-12-03 · 接上 FieldMaskService）
   —— 为什么放在 $editRec 之后：编辑回显必须拿**真值**（否则一保存就把星号写进库）；
      列表只用于展示，按权限遮蔽。
   —— 判据见 FieldMaskService::mode()：hidden ⇒ 键移除；mask/涉密 ⇒ 遮蔽；无规则 ⇒ 原样。 */
try {
    require_once __DIR__ . '/core/FieldMaskService.php';
    $__maskedFields = [];
    foreach ($records as $__i => $__r) {
        $__d = json_decode((string) $__r['data_json'], true);
        if (!is_array($__d)) { continue; }
        [$__m, $__touched] = FieldMaskService::projectRow($entity, $__d, $user);
        if ($__touched) {
            $records[$__i]['data_json'] = json_encode($__m, JSON_UNESCAPED_UNICODE);
            $records[$__i]['_masked_fields'] = $__touched;
            foreach ($__touched as $__tf) { $__maskedFields[$__tf] = true; }
        }
    }
    $maskedFields = array_keys($__maskedFields);
} catch (Throwable $__e) {
    /* 脱敏不可用不得让列表挂掉，但必须留痕（红线：不能静默降级成"明文照出"） */
    $maskedFields = [];
    try { require_once __DIR__ . '/core/OpLogService.php'; OpLogService::log('update', 'field_meta', 0, '列表脱敏异常（fail-open）：' . $__e->getMessage(), ['module' => 'form:mask']); } catch (Throwable $__e2) {}
}
/* 编辑态回显：v2 渲染（$data）与老格式（editRec.data）统一用编辑数据 */
$data = $data ?? [];
if ($editRec) { $data = array_merge($data, $editRec['data'] ?? []); }
/* 🔐 编辑回显脱敏（2026-12-03）：涉密字段只回显 `****`，真值不落到页面。
   配合保存护栏（见 `$act==='save'` 分支）——POST 回来的星号一律被库内原值替换，"看得到"与"改得坏"都堵上。 */
try {
    require_once __DIR__ . '/core/FieldMaskService.php';
    foreach (array_keys($data) as $__k) {
        $__m = FieldMaskService::mode((string) $entity, (string) $__k, (array) $user);
        if ($__m === 'mask') { $data[$__k] = ((string) ($data[$__k] ?? '') === '') ? '' : '****'; }
        elseif ($__m === 'hide') { unset($data[$__k]); }
    }
} catch (Throwable $__e) { /* 回显脱敏失败不得白屏；保存侧护栏另行兜底 */ }
/* ══════════════════════════════════════════════════════════════════════════════════════
   📥 DM-S6 · **控件「系统默认值来源」运行期填充**（颜如栅 2026-09-14 · 承老路
      「还有一种是控件获取系统的默认值。如 **ip、用户、角色、组织、岗位、电话** 什么的」）
   --------------------------------------------------------------------------------------
   ★ 触发：**仅新建态**（`!$editRec`）⇒ **编辑已有记录不覆盖用户数据**（安全第一）。
   ★ 取值：`FormControls::resolveDefaultSource(来源键, $ctx)`（**单一事实源**，与设计器下拉同表）。
   ★ 优先级：**已由 POST/预填/GET 传参赋的值不覆盖**（`array_key_exists` 判）⇒ 不抢用户输入。
   ★ `$ctx` 组装（**只读**取会话/请求信息）：用户（username/display/id/role/电话/邮箱）、
      组织与组织编码、岗位（取自 employees/user_orgs，取不到则空）、客户端 IP（含 X-Forwarded-For）、UA、表单代号/实体。
   ══════════════════════════════════════════════════════════════════════════════════════ */
if (!$editRec && is_array($layoutV2 ?? null) && !empty($layoutV2['controls'])) {
    try {
        $__u = $_SESSION['portal_user'] ?? [];
        $__uid = (int) ($__u['id'] ?? 0);
        $__orgName = ''; $__orgCode = ''; $__post = ''; $__phone = ''; $__email = '';
        if ($__uid > 0) {
            /* 组织 + 岗位（**只读 SELECT** · 守对接只读铁律 P0-4） */
            try {
                $q1 = $pdo->prepare('SELECT o.name, o.code FROM user_orgs uo LEFT JOIN orgs o ON o.id = uo.org_id WHERE uo.user_id = ? LIMIT 1');
                $q1->execute([$__uid]);
                $r1 = $q1->fetch(PDO::FETCH_ASSOC) ?: [];
                $__orgName = (string) ($r1['name'] ?? '');
                $__orgCode = (string) ($r1['code'] ?? '');
            } catch (Throwable $e) { /* 表结构差异 ⇒ 留空，不阻断 */ }
            try {
                $q2 = $pdo->prepare('SELECT post, phone, email FROM employees WHERE user_id = ? LIMIT 1');
                $q2->execute([$__uid]);
                $r2 = $q2->fetch(PDO::FETCH_ASSOC) ?: [];
                $__post = (string) ($r2['post'] ?? '');
                $__phone = (string) ($r2['phone'] ?? '');
                $__email = (string) ($r2['email'] ?? '');
            } catch (Throwable $e) { /* 同上 */ }
        }
        $__fwd = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        $__ip = $__fwd !== '' ? trim(explode(',', $__fwd)[0]) : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $__ctx = [
            'user' => [
                'username' => (string) ($__u['username'] ?? ''),
                'display'  => (string) ($__u['display'] ?? ''),
                'id'       => $__uid > 0 ? (string) $__uid : '',
                'role'     => (string) ($__u['role'] ?? ''),
                'org'      => $__orgName,
                'org_code' => $__orgCode,
                'post'     => $__post,
                'phone'    => $__phone,
                'email'    => $__email,
            ],
            'ip' => $__ip,
            'ua' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'form_code' => $code,
            'form_entity' => (string) ($form['entity'] ?? ''),
        ];
        require_once __DIR__ . '/core/FormControls.php';
        foreach ($layoutV2['controls'] as $__cid => $__ctl) {
            $__src = (string) ($__ctl['defaultFrom'] ?? '');
            if ($__src === '') { continue; }
            $__nm = (string) ($__ctl['name'] ?? '');
            if ($__nm === '' || array_key_exists($__nm, $data)) { continue; }   /* 已赋值 ⇒ 不覆盖 */
            $__val = FormControls::resolveDefaultSource($__src, $__ctx);
            if ($__val !== '') { $data[$__nm] = $__val; }
        }
    } catch (Throwable $e) { /* 默认值失败 ⇒ 不阻断表单渲染（降级为空白） */ }
}
/* B5 意图路由预填：ai_bill=1 时按识别字段（fields JSON）注入 $data（仅新表单） */
if (!$editRec && (int) ($_GET['ai_bill'] ?? 0) === 1) {
    $billFields = json_decode((string) ($_GET['fields'] ?? '[]'), true);
    if (is_array($billFields) && $billFields) {
        // 取表单真实控件 name 集合（只填有控件的字段）
        $ctlNames = [];
        $layRaw = json_decode((string) ($form['layout'] ?? '[]'), true) ?: [];
        if (is_array($layRaw) && FormLayout::isV2($layRaw)) {
            foreach (FormLayout::normalize($layRaw)['controls'] as $ctl) {
                $nm = (string) ($ctl['name'] ?? '');
                if ($nm !== '') { $ctlNames[$nm] = 1; }
            }
        }
        // 识别字段名映射到表单控件 name（先精确，再别名）
        $billMap = [
            'bill_no' => ['title', 'bill_no', 'invoice_no', 'no', 'code'],
            'amount' => ['cost_note', 'amount', 'total', 'content'],
            'seller' => ['title', 'seller', 'supplier', 'vendor'],
            'bill_date' => ['note_date', 'date', 'bill_date'],
            'material' => ['title', 'material', 'item'],
            'result' => ['content', 'result', 'conclusion'],
            'batch' => ['batch', 'lot'],
        ];
        foreach ($billMap as $bk => $cands) {
            $bv = (string) ($billFields[$bk] ?? '');
            if ($bv === '') { continue; }
            foreach ($cands as $ck) {
                if (isset($ctlNames[$ck]) && (!isset($data[$ck]) || $data[$ck] === '')) { $data[$ck] = $bv; break; }
            }
        }
    }
}
/* 🔀 F7 流程信息：当前单据的流程实例/节点/日志（绑定 flow 时） */
$flowInfo = null; $flowNodes = []; $flowLogs = []; $flowCanApprove = false; $flowCurNode = ''; $flowNodeCtl = null; $flowNodeScript = '';
$flowNodeCtl = null; $flowNodeScript = ''; $flowAiKit = null; $flowNodeAssignees = []; // 流程节点上下文（未绑流程/无实例时保持空）
if ($editRec && (int) ($form['flow_id'] ?? 0) > 0) {
    $fi = $pdo->prepare('SELECT * FROM flow_instances WHERE biz_type=? AND biz_id=? ORDER BY id DESC LIMIT 1');
    $fi->execute(['form:' . $code, (int) $editRec['id']]);
    $flowInfo = $fi->fetch(PDO::FETCH_ASSOC);
    if ($flowInfo) {
        $fn2 = $pdo->prepare('SELECT * FROM flow_nodes WHERE flow_id=? ORDER BY step'); $fn2->execute([$flowInfo['flow_id']]);
        $flowNodes = $fn2->fetchAll(PDO::FETCH_ASSOC);
        $fl2 = $pdo->prepare('SELECT * FROM flow_logs WHERE instance_id=? ORDER BY id'); $fl2->execute([$flowInfo['id']]);
        $flowLogs = $fl2->fetchAll(PDO::FETCH_ASSOC);
        if ($flowInfo['status'] === 'pending') {
            foreach ($flowNodes as $n) {
                if ((int) $n['step'] === (int) $flowInfo['current_step']) {
                    $flowCurNode = (string) ($n['node_name'] ?? '');
                    $flowCanApprove = ($user['role'] === 'admin');
                    if ($flowCanApprove) { require_once __DIR__ . '/core/OpLogService.php'; OpLogService::adminOverride('表单审批权', 'admin 视图放行（未配审批人节点的审批入口可见）'); }
                    $flowHasAssignee = true;   /* 🔒 B-2 M1-b：节点【配人没有】——与权限变量解耦（②环/③环 拆变量方案） */
                    if (!$flowCanApprove) {
                        /* 与 G4 待办同一口径：按 nodeAssignees 解析（组织角色/域角色/转办），而非 portal_users.role 单角色 */
                        $biz2 = json_decode((string) ($flowInfo['orig_biz'] ?? '[]'), true) ?: [];
                        $aa2 = FlowEngine::nodeAssignees($flowInfo, $n, $biz2, ['username' => (string) ($flowInfo['created_by'] ?? '')]);
                        $flowCanApprove = in_array((string) ($user['username'] ?? ''), $aa2, true);
                    }
                    /* #16 当前节点审批人（空 = 无审批人，界面告警） */
                    $flowNodeAssignees = FlowEngine::nodeAssignees($flowInfo, $n, json_decode((string) ($flowInfo['orig_biz'] ?? '[]'), true) ?: [], ['username' => (string) ($flowInfo['created_by'] ?? '')]);
                    $flowHasAssignee = !empty($flowNodeAssignees);   /* 🔒 B-2 M1-b：告警只依赖此变量 */
                    /* G3 节点字段态：hidden 隐藏 / readonly 只读 / edit 可编辑（缺省=整表只读） */
                    $flowNodeCtl = $n;
                    break;
                }
            }
        }
        /* 节点脚本（进入该节点审批视图时执行，复用 FormBridge） */
        if (isset($flowNodeCtl) && !empty($flowNodeCtl['node_script'])) {
            $flowNodeScript = (string) $flowNodeCtl['node_script'];
        }
        /* G4 节点级 AI 录入套件：当前节点配置的 AI 录入内容（fields + prompt） */
        $flowAiKit = null;
        if (isset($flowNodeCtl) && !empty($flowNodeCtl['ai_kit'])) {
            $kit = json_decode((string) $flowNodeCtl['ai_kit'], true);
            if (is_array($kit) && trim((string) ($kit['fields'] ?? '')) !== '') { $flowAiKit = $kit; }
        }
    }
}
/* 🔒 B-3 M1-b 收口（填无漏 2026-09-16）· 无审批人告警【单一事实源】
   由来（实测）：该告警原只在 legacy 外壳（.biz-foot）内输出 ⇒ v2 表单页 DOM 中 .biz-foot=0
   （连其 CSS 规则都未输出）⇒ 现行主流（v2）表单下【永不显示】—— 这才是「admin 盲」的真根因，
   不只是条件写错。⇒ 告警 HTML 只定义一次，legacy 与 v2 两条路径共用，防复制漂移。
   判据：v2 表单（f-frm-master）在有 pending 且空审批人节点时，页面出现 .flow-warn-noassignee。
   证伪：v2 页面 DOM 无 .flow-warn-noassignee 而条件为真 ⇒ 本修法无效。 */
$__flowWarnHtml = '';
$__flowWarnShown = false;   /* 多路渲染只出一次 */
if ($flowInfo && $flowInfo['status'] === 'pending' && $flowNodeCtl && !$flowHasAssignee) {
    $__flowWarnHtml = '<div class="flow-warn-noassignee" data-src="flow-warn" style="margin-top:10px;background:#FDF3E3;border:1px solid #E8C37E;color:#8A6116;border-radius:10px;padding:10px;font-size:12px;line-height:1.7">'
        . '⚠️ 当前节点「<b>' . je($flowCurNode) . '</b>」<b>无审批人</b>（节点角色：' . je((string) ($flowNodeCtl['role_key'] ?? '')) . '）——流程无法继续流转。<br>'
        . '请管理员在「组织架构」中为发起人 <b>' . je((string) ($flowInfo['created_by'] ?? '')) . '</b> 配置所在业务域部门的对应角色（' . je((string) ($flowNodeCtl['role_key'] ?? '')) . '），或使用「↪ 转签」指定审批人。'
        . '</div>';
}
/* M4 多页签：收集流程节点表单页签（已提交 + 当前节点未提交占位）——一流程多表单 */
$flowTabs = [['key' => 'main', 'label' => '📄 ' . (string) ($form['name'] ?? '主表单'), 'type' => 'main', 'node_id' => 0]];
if ($flowInfo) {
    foreach ($flowNodes as $n) {
        $fc = (string) ($n['form_code'] ?? '');
        if ($fc === '') { continue; }
        $ffd = $pdo->prepare('SELECT * FROM flow_form_data WHERE instance_id=? AND node_id=? ORDER BY id DESC LIMIT 1');
        $ffd->execute([$flowInfo['id'], (int) $n['id']]);
        $fd = $ffd->fetch(PDO::FETCH_ASSOC);
        $label = '📋 ' . (string) ($n['node_name'] ?? $fc);
        if (!$fd) { $label .= '（待填写）'; }
        $flowTabs[] = ['key' => 'node_' . (int) $n['id'], 'label' => $label, 'type' => 'node', 'node_id' => (int) $n['id'], 'form_code' => $fc, 'submitted' => (bool) $fd, 'step' => (int) $n['step']];
    }
}
$showTabs = count($flowTabs) > 1;
/* 顶部二维码编码：编辑中或刚保存记录 */
$curCode = '';
$curRecId = $editId ?: (int) ($_GET['id'] ?? 0);
if ($editRec) { $curCode = (string) ($editRec['data']['code'] ?? ''); }
elseif ($curRecId > 0) {
    $cSt = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?'); $cSt->execute([$curRecId]);
    $cr = $cSt->fetch(PDO::FETCH_ASSOC);
    if ($cr) { $d = json_decode((string) $cr['data_json'], true) ?: []; $curCode = (string) ($d['code'] ?? ''); }
}
$qrUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080') . '/form.php?f=' . urlencode($code) . '&edit=' . $curRecId;

/* ---------- 🖨 打印版式（S1：纸张/边距/页眉页脚/单张） ---------- */
$printCfg = json_decode((string) ($form['print_config'] ?? '{}'), true) ?: [];
try { $siteName = (string) ($pdo->query("SELECT config_value FROM sys_config WHERE config_key='brand_site_name'")->fetchColumn() ?: ''); } catch (Throwable $e) { $siteName = ''; }
$curUser = (string) ($user['username'] ?? '');
$printVars = ['{{公司名}}' => $siteName, '{{表单名}}' => (string) ($form['name'] ?? ''), '{{单据号}}' => $curCode, '{{用户}}' => $curUser, '{{页码}}' => '<span class="pg"></span>', '{{日期}}' => date('Y-m-d'), '{{时间}}' => date('Y-m-d H:i:s')];
$printHd = trim(strtr((string) ($printCfg['header'] ?? ''), $printVars));
$printFt = trim(strtr((string) ($printCfg['footer'] ?? ''), $printVars));
$printCss = '';
if (($printCfg['paper'] ?? '') !== '' && ($printCfg['paper'] ?? 'a4') !== 'a4') {
    $papers = ['a5' => '148mm 210mm', 'voucher' => '240mm 140mm', 'triplex' => '241mm 279mm'];
    if (($printCfg['paper'] ?? '') === 'custom') {
        $pw = max(50, (int) ($printCfg['paper_w'] ?? 210)); $ph = max(50, (int) ($printCfg['paper_h'] ?? 297));
        $size = $pw . 'mm ' . $ph . 'mm';
    } else { $size = $papers[(string) $printCfg['paper']] ?? ''; }
    if ($size !== '') {
        if (($printCfg['orientation'] ?? 'portrait') === 'landscape') { $size = implode(' ', array_reverse(explode(' ', $size))); }
        $mt = max(0, (int) ($printCfg['margin_top'] ?? 12)); $mb = max(0, (int) ($printCfg['margin_bottom'] ?? 12));
        $ml = max(0, (int) ($printCfg['margin_left'] ?? 10)); $mr = max(0, (int) ($printCfg['margin_right'] ?? 10));
        $printCss = '@page{size:' . $size . ';margin:' . $mt . 'mm ' . $mr . 'mm ' . $mb . 'mm ' . $ml . 'mm}';
    }
}
/* 🎯 套打偏移（针式打印机 mm 级微调：打印内容整体平移） */
$offX = (float) ($printCfg['offset_x'] ?? 0);
$offY = (float) ($printCfg['offset_y'] ?? 0);
if ($offX != 0.0 || $offY != 0.0) {
    $printCss .= '@media print{.print-offset{position:relative;left:' . $offX . 'mm;top:' . $offY . 'mm}}';
}

/* 🎯 套打坐标模式（预印纸：只打数据不打线，容器 relative + 表格线隐藏，值按 mm 绝对定位） */
if (!empty($printCfg['overlay_coord'])) {
    $printCss .= '@media print{.biz-main,.f-oc-wrap{position:relative}.f-tgrid td,.f-tgrid th,.subcard td,.subcard th,.biz-main table td,.biz-main table th{border:none!important;background:transparent!important}.f-pv.f-oc{position:absolute!important;margin:0!important;padding:0!important}}';
}

/* 📄 文档模式（doc）：A4 画布 + {{字段}} 运行时回填 + 打印（doc 提前 return，样式须在此内联输出） */
if (($form['design_mode'] ?? 'entry') === 'doc') {
    /* doc-paper CSS 已迁 assets/form.css (P6) */
    $docHtml = (string) (($layoutV2['html'] ?? '') ?: ($layout['html'] ?? ''));
    $docHtml = preg_replace_callback('/\{\{([a-zA-Z0-9_]+)\}\}/', function ($mm) use ($data) {
        $vv = (string) ($data[$mm[1]] ?? '');
        if ($vv === '') { return '<span class="doc-fld">　　　　</span>'; }
        return '<span class="doc-fld">' . htmlspecialchars($vv, ENT_QUOTES) . '</span>';
    }, $docHtml);
    echo '<div class="doc-paper" style="margin:20px auto">' . $docHtml . '</div>';
    echo '<div style="text-align:center;padding:10px 0 30px"><a class="btn" style="padding:8px 22px;background:var(--success);color:var(--white);border-radius:8px;text-decoration:none;cursor:pointer" onclick="window.print()">🖨 打印文档</a></div>';
    echo '</div></div></div></div></div></div>';
    return;
}

/* 🧬 master 分支流程面板（2026-10-22）：master 提前 return，原 .biz-foot 不渲染 => 此处补当前节点状态、审批动作、轨迹。 */
$__masterFlowHtml = '';
if ($editRec && $flowInfo) {
    $mfid = (int) $flowInfo['id'];
    $mstatus = (string) ($flowInfo['status'] ?? '');
    $mstatusTxt = $mstatus === 'pending' ? ('审批中（' . (string) $flowCurNode . '）') : ($mstatus === 'approved' ? '✅ 已通过' : ($mstatus === 'rejected' ? '❌ 已驳回' : $mstatus));
    $mnodes = '';
    foreach ($flowNodes as $mi => $mn) {
        $mcur = $mstatus === 'pending' && (int) ($mn['step'] ?? 0) === (int) ($flowInfo['current_step'] ?? 0);
        $mnodes .= '<span style="display:inline-block;padding:3px 10px;border-radius:12px;font-size:11px;background:' . ($mcur ? '#185fa5' : '#f0efec') . ';color:' . ($mcur ? '#fff' : '#777') . '">' . ($mi + 1) . ' ' . je((string) ($mn['node_name'] ?? '')) . '</span>' . ($mi < count($flowNodes) - 1 ? ' <span style="color:#bbb">→</span> ' : '');
    }
    $mlogs = '';
    foreach ($flowLogs as $mlg) {
        $mlogs .= '<div style="font-size:11.5px;color:#555;margin-top:5px"><b>' . je((string) ($mlg['actor'] ?? '')) . '</b> · ' . je((string) ($mlg['action'] ?? '')) . ' · ' . je((string) ($mlg['created_at'] ?? '')) . '<div style="background:#f7f6f2;border-radius:6px;padding:5px 8px;margin-top:2px;white-space:pre-wrap">' . je((string) ($mlg['comment'] ?? '')) . '</div></div>';
    }
    $mactions = '';
    if ($mstatus === 'pending' && $flowCanApprove) {
        $mactions = '<div style="margin-top:10px;display:flex;gap:8px;align-items:center;background:#F3F9F3;border:1px solid #BBD8C4;border-radius:10px;padding:9px"><span style="font-size:12px;color:#3B6D11">✍️ 你负责「' . je((string) $flowCurNode) . '」</span><input id="master-flow-comment" placeholder="审批意见（可选）" style="flex:1;min-width:140px;padding:7px 9px;border:1px solid #d9d7cf;border-radius:7px;font-size:12px"><button type="button" onclick="masterFlowAct(\'approve\')" style="padding:7px 15px;background:#0f6e56;color:#fff;border:none;border-radius:7px;cursor:pointer">✅ 通过</button><button type="button" onclick="masterFlowAct(\'reject\')" style="padding:7px 15px;background:#a32d2d;color:#fff;border:none;border-radius:7px;cursor:pointer">❌ 驳回</button></div>';
    }
    $__masterFlowHtml = '<div class="master-flow-panel" style="margin-top:14px;padding:12px 14px;border:1px solid #e8e6df;border-radius:12px;background:#fff">'
        . '<div style="font-size:13px;font-weight:700;margin-bottom:6px">🔄 流转过程 <span style="font-size:11px;font-weight:400;color:#777">当前：' . je($mstatusTxt) . '</span></div>'
        . '<div style="line-height:2">' . $mnodes . '</div>'
        . $mactions
        . ($mlogs !== '' ? '<div style="margin-top:10px;border-left:2px solid #eee;padding-left:10px">' . $mlogs . '</div>' : '')
        . '</div>'
        . '<script>function masterFlowAct(action){var c=(document.getElementById("master-flow-comment")||{}).value||"";fetch("/api/flows/run",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({id:' . $mfid . ',action:action,comment:c,seal:""})}).then(function(r){return r.json()}).then(function(j){if(!j.ok){alert(j.error||"审批失败");return;}location.reload();}).catch(function(){alert("网络错误");});}</script>';
}
/* 🧬 主数据模式（master）：信息条 + 分类引用条 + 8 域页签 + 分组卡片 + 子表 + 操作栏（老路定版布局）
   渲染走 MasterRender；保存/编码/审批走下方通用逻辑（本分支提前 return，样式由渲染器自带）
   🪟 $DIALOG（FD-S1）：跳过头/页头/左栏，只输出主体 —— 供 AppModal 装进 .se-dlg.d1280 */
if (($form['design_mode'] ?? 'entry') === 'master') {
    require_once __DIR__ . '/core/master-render.php';
    $msQ = (string) ($_GET['q'] ?? '');
    $msEdit = (int) ($_GET['edit'] ?? 0);
    $msFType = (string) ($_GET['ft'] ?? '');
    $msFStatus = (string) ($_GET['fs'] ?? '');
    /* 完整页面骨架（统一系统风格：controls.css + form-main.css 令牌 + wrap + top） */
    echo '<!DOCTYPE html><html lang="zh-CN"><head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">'
        . '<script src="/assets/toast.js"></script>'
        . '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        /* 🎨 FD-S2（颜如栅 2026-09-13）· U10/RS-b：master 渲染分支的 CSS 引用链收敛。
           依据：APP创建与修改终极标准-v2 第 23 篇【铁律一 · 引用链硬契约】（L513-514）
                 + PMBrain slug=20260904-7afc《布局与风格规则清单-颜如栅-20260904》：
                 `app-frame.css → app-modal.css → center-common.css → [页面专属 css] → smart-entry.css`（乱序 = ❌）
           实测缺口（改前 · 运行期 document.styleSheets 取证）：
                 master 分支仅 4 环 → controls / form-main / master-render / smart-entry(+voice-assistant)，
                 **app-frame.css 出现 0 次、app-modal.css 出现 0 次** ⇒ 缺「骨架」与「弹窗五档宽度定义」两环。
           ⇒ 补两环至契约位；页面专属 css（controls/form-main/master-render）居中；smart-entry 殿后。
           ⚠️ 注意：smart-entry.css 由 `MasterRender::css()` 在 body 开头输出（与 voice-assistant.css 同处），
              head 内的这两环**紧随其前**，故运行期合并序仍为契约序（见交付件 §六 运行期实测）。 */
        . '<link rel="stylesheet" href="/assets/app-frame.css?v=' . (@filemtime(__DIR__ . '/assets/app-frame.css') ?: '20260816') . '">'
        . '<link rel="stylesheet" href="/assets/app-modal.css?v=' . (@filemtime(__DIR__ . '/assets/app-modal.css') ?: '20260903') . '">'
        . '<link rel="stylesheet" href="/assets/center-common.css?v=' . (@filemtime(__DIR__ . '/assets/center-common.css') ?: '20260903') . '">'
        . '<link rel="stylesheet" href="/assets/css/controls.css?v=' . (@filemtime(__DIR__ . '/assets/css/controls.css') ?: '20260814') . '">'
        . '<link rel="stylesheet" href="/assets/css/form-main.css?v=' . (@filemtime(__DIR__ . '/assets/css/form-main.css') ?: '20260814') . '">'
        . '<link rel="stylesheet" href="/assets/master-render.css?v=' . (@filemtime(__DIR__ . '/assets/master-render.css') ?: '20260814') . '">'
        . '<title>🧬 ' . je((string) ($form['name'] ?: '主数据')) . ' · 策元主数据</title></head>'
        . ($DIALOG ? '<style>.am-frag{max-width:none!important;margin:0!important;padding:0!important}'
            . '.am-frag .master-split{display:block!important;gap:0!important}'
            . '.am-frag .ms-right{width:100%!important;max-width:none!important}'
            . '.am-frag .ms-left{display:none!important}'
            . 'body.am-frag-body{background:#fff}'
            /* 🪟 DM-S6 · 弹窗/预览态**精简壳**（颜如栅 2026-09-14 · 承老路「看看还有哪些对预览没有用处的可以去掉」）
               ★ 去掉的（**仅弹窗态生效**，正常录入页不变）：
                 · `#biz-focus` / `.biz-focus` —— 填写完成度条（预览不统计填写；PHP 侧已不渲染 ⇒ 此处 CSS 双保险）
                 · `.va-power` —— 右下语音助手球（与预览无关、易误触）
               ★ **保留 AI 条**（老路批：「如果 aibar 对当前表单有效，可以预览保留，正好测试 AIbar 的能力」）。 */
            . 'body.am-frag-body #biz-focus,body.am-frag-body .biz-focus{display:none!important}'
            /* ⚠️ 选择器修正（实测 `vaRules`）：真实选择器是 **`.va-ball .va-power`**（两级）
               ⇒ 我原先写 `body.am-frag-body .va-power`（权重 0,2,1 对 0,2,0）**本应更高**，
                 但 `voice-assistant.css` 在 body 末尾加载 ⇒ 同权重下后者胜；
                 ⇒ 现用 **`.va-ball` 前缀 + body 前缀**（0,2,1 且带 body 类）确保压过。 */
            . 'body.am-frag-body .va-ball .va-power,body.am-frag-body .va-ball{display:none!important}</style>' : '')
        . '<body data-user="' . je((string) ($user['username'] ?? '')) . '"' . ($DIALOG ? ' class="am-frag-body"' : '') . '>'
        . '<div class="wrap' . ($DIALOG ? ' am-frag' : '') . $__labelCls . '"' . $pgIdAttr . $pgTierAttr . ($pgStyleAttr !== '' ? $pgStyleAttr : ' style="max-width:1700px"') . '>'
        . ($DIALOG ? '' : '<div class="top"><h1>🧬 ' . je((string) ($form['name'] ?: '主数据')) . '</h1><span class="badge">主数据</span><span style="flex:1"></span></div>')
        . '<div class="master-split">'
        . ($DIALOG ? '' : '<div class="ms-left">' . MasterRender::listHtml($pdo, $form, $msEdit, $msQ, $msFType, $msFStatus) . '</div>')
        . '<div class="ms-right"><form method="post" action="/form.php?f=' . je($code) . '" autocomplete="off" novalidate>'
        . '<input type="hidden" name="act" value="save">'
        . '<input type="hidden" name="entity" value="' . je((string) ($form['entity'] ?? '')) . '">'
        . ($msEdit > 0 ? '<input type="hidden" name="edit_id" value="' . $msEdit . '">' : '')
        . MasterRender::render($pdo, $form, $layout, $data, $editRec, ['code' => $code, 'ont_ro' => $ONT_RO ?? false, 'record_id' => $msEdit, 'flow_warn' => $__flowWarnHtml])
        . '</form></div>' . $__masterFlowHtml
        . '</div></div>'
        /* ⭐ 语音→智能填报预填（2026-08-18）：?prefill={json} → 按 name 写入控件，人工确认保存 */
        . '<script>
(function(){
  try{
    var m=location.search.match(/[?&]prefill=([^&]+)/);
    if(!m) return;
    var pf=JSON.parse(decodeURIComponent(m[1]));
    var set=function(name,val){
      var el=document.querySelector(\'[name="\'+name+\'"]\')||document.querySelector(\'#\'+name);
      if(!el) return false;
      var tag=(el.tagName||\'\').toLowerCase();
      if(tag===\'select\'){ var ok=false; for(var i=0;i<el.options.length;i++){ if(el.options[i].value===String(val)){ el.selectedIndex=i; ok=true; break; } } if(!ok){ var o=document.createElement(\'option\'); o.value=val; o.textContent=val; el.appendChild(o); el.selectedIndex=el.options.length-1; } }
      else if(el.type===\'checkbox\'||el.type===\'radio\'){ el.checked=String(val)===el.value; }
      else { el.value=val; }
      try{ if(el.dispatchEvent){ el.dispatchEvent(new Event(\'input\',{bubbles:true})); el.dispatchEvent(new Event(\'change\',{bubbles:true})); } }catch(e2){}
      return true;
    };
    var names=Object.keys(pf), hit=0;
    names.forEach(function(n){ if(set(n,pf[n])) hit++; });
    if(hit){ 
      var box=document.createElement(\'div\');
      box.style.cssText=\'position:fixed;top:12px;right:12px;z-index:9999;background:#F0F9EB;border:1px solid #67C23A;color:#2D6A3B;padding:10px 14px;border-radius:10px;font-size:12.5px;box-shadow:0 4px 16px rgba(0,0,0,.12)\';
      box.textContent=\'🗣️ 语音预填 \'+hit+\' 项（物料/数量/单位/条件），请确认后保存\';
      document.body.appendChild(box);
      setTimeout(function(){ box.style.opacity=\'0\'; box.style.transition=\'opacity .8s\'; setTimeout(function(){ box.remove(); },900); },5000);
    }
  }catch(e){}
})();
</script>'
        . '</body></html>';
    return;
}

/* ---------- 渲染 ---------- */
$dictOpt = function (string $dk, string $cur = '') use ($dicts): string {
    $h = '<option value="">— 请选择 —</option>';
    foreach ($dicts[$dk] ?? [] as $o) {
        $h .= '<option value="' . je($o['code']) . '"' . ($o['code'] === $cur ? ' selected' : '') . '>' . je($o['label']) . '</option>';
    }
    return $h;
};
$fieldInput = function (array $f, string $cur = '', string $pmode = 'write') use ($dictOpt, $dicts, $pdo, $code): string {
    $k = $f['field'];
    if ($pmode === 'hidden') { return ''; }
    $req = (int) ($f['required'] ?? 0) === 1 && $pmode === 'write' ? ' required' : '';
    $maskNote = (int) ($f['mask'] ?? 0) === 1 ? '（🔐涉密）' : '';
    if ($pmode === 'mask') { $maskNote = '（🔐涉密·掩码）'; $cur = $cur === '' ? '' : '****'; }
    $ro = $pmode === 'read' || $pmode === 'mask' ? ' readonly' : '';
    $val = je($cur);
    $reqCls = (int) ($f['required'] ?? 0) === 1 ? 'req' : '';
    switch ($f['ftype'] ?? 'text') {
        case 'textarea':
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><textarea class="inp" name="' . je($k) . '" rows="3"' . $req . $ro . '>' . $val . '</textarea></div>';
        case 'select': {
            /* 🔖 个人默认枚举（千人千面 · 老路 2026-08-18：其他业务单据类同 master 模式）——个人选项 optgroup 恒在顶部 */
            $myOptHtml = '';
            try {
                $u = $_SESSION['portal_user'] ?? null;
                if ($u && $pmode === 'write') {
                    $uk = (string) ($u['username'] ?? (string) ($u['id'] ?? '0'));
                    $pst = $pdo->prepare('SELECT value, label, use_count FROM enum_personal WHERE user_key=? AND master_code=? AND field_name=? ORDER BY use_count DESC, id DESC LIMIT 12');
                    $pst->execute([$uk, $code, $k]);
                    $myRows = $pst->fetchAll(PDO::FETCH_ASSOC);
                    if ($myRows) {
                        /* 小八核验 2026-08-18：不带头部占位（dictOpt 自带「— 请选择 —」，避免双占位） */
                        $myOptHtml = '<optgroup label="⭐ 我的选项（个人）">';
                        foreach ($myRows as $mo) {
                            $mv = (string) ($mo['value'] ?? '');
                            $ml = (string) ($mo['label'] !== '' ? $mo['label'] : $mv);
                            $selA = ($cur === $mv) ? ' selected' : '';
                            $myOptHtml .= '<option value="' . je($mv) . '"' . $selA . '>' . je($ml) . '</option>';
                        }
                        $myOptHtml .= '</optgroup>';
                    }
                }
            } catch (Throwable $e) { $myOptHtml = ''; }
            $selHtml = '<select class="sel" name="' . je($k) . '"' . $req . ($pmode !== 'write' ? ' disabled' : '') . '>'
                . $myOptHtml . $dictOpt((string) ($f['dict_key'] ?? ''), (string) $cur) . '</select>';
            if ($pmode === 'write') {
                /* 🔤 字形修复（2026-09-13 颜如栅 · S1V-T1 · F1 / 依 验无漏 t3 判据 J3）：
                   原用 ➕(U+2795) / 🔖(U+1F516) —— 本机 emoji 字体中二者**无彩色字形**，恒为单色线框，
                   与横条 📷🎤📄 彩色 emoji 不同族。实测（72px 隔离渲染 + 画布像素采样）：
                     · U+2795 bare 与 +FE0F **完全同渲染**（均单色）⇒ 补 FE0F 无效
                     · U+1F516 bare 与 +FE0F **均单色线框** ⇒ 补 FE0F 无效
                     · 显式指定 "Segoe UI Emoji"/"Apple Color Emoji"/"Noto Color Emoji" **仍单色** ⇒ 字体无效
                   ⇒ 唯一可行路径 = **换用本机实测为彩色的等价字符**（语义等价，title 保留原义）：
                      ➕ → 📌(U+1F4CC 图钉＝申请/标记)  ｜  🔖 → ⭐(U+2B50 星＝我的收藏)
                   ⚠️ 纯字形替换，**功能逻辑零改动**（onclick/title/class 原样保留）。 */
                $selHtml = '<div class="ast-wrap">' . $selHtml
                    . '<button type="button" class="ast-btn" title="申请添加枚举项" onclick="event.preventDefault();enumAsk(this)">📌</button>'
                    . '<button type="button" class="ast-btn" title="我的选项（个人私有立即生效）" onclick="event.preventDefault();enumMyOpen(this)">⭐</button></div>';
            }
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label>' . $selHtml . '</div>';
        }
        case 'bool':
            return '<div class="field"><label>' . je($f['label'] . $maskNote) . '</label><select class="sel" name="' . je($k) . '"' . ($pmode !== 'write' ? ' disabled' : '') . '><option value="0"' . ($cur !== '1' ? ' selected' : '') . '>否</option><option value="1"' . ($cur === '1' ? ' selected' : '') . '>是</option></select></div>';
        case 'date':
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><input class="inp" type="date" name="' . je($k) . '" value="' . $val . '"' . $req . $ro . '></div>';
        case 'number':
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><input class="inp" type="number" step="any" name="' . je($k) . '" value="' . $val . '"' . $req . $ro . '></div>';
        case 'person':
        case 'dept':
            $pt = $f['ftype'] === 'person' ? 'person' : 'dept';
            $isP = $pt === 'person';
            $icon = $isP ? '👤' : '🏛️';
            $ph = $isP ? '选人员' : '选部门';
            // 回显：ID → 名称（person=员工/账号名，dept=组织名）
            $disp = $cur !== '' ? $cur : '';
            if ($cur !== '') {
                $curId = (int) $cur;
                if ($isP) {
                    $nmSt = $pdo->prepare('SELECT COALESCE(e.name, u.display, u.username) FROM portal_users u LEFT JOIN employees e ON e.user_id=u.id WHERE u.id=?');
                    $nmSt->execute([$curId]);
                    $nm = $nmSt->fetchColumn();
                    if ($nm) { $disp = (string) $nm; }
                } else {
                    $nmSt = $pdo->prepare('SELECT name FROM orgs WHERE id=?');
                    $nmSt->execute([$curId]);
                    $nm = $nmSt->fetchColumn();
                    if ($nm) { $disp = (string) $nm; }
                }
            }
            $roBtn = $pmode !== 'write' ? 'disabled style="opacity:.7;cursor:not-allowed"' : 'style="cursor:pointer"';
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label>' .
                '<div style="display:flex;gap:6px;align-items:center">' .
                '<button type="button" class="inp" ' . $roBtn . ' onclick="pkOpenField(\'' . $pt . '\',\'' . je($k) . '\')">' . $icon . ' ' . ($disp !== '' ? je($disp) : '🔍 ' . $ph . '…') . '</button>' .
                '<input type="hidden" name="' . je($k) . '" id="pkv_' . je($k) . '" value="' . $val . '">' .
                ($disp !== '' ? '<span style="font-size:11px;color:var(--warm-gray);cursor:pointer" onclick="pkClearField(\'' . je($k) . '\')">✕</span>' : '') .
                '</div></div>';
        case 'richtext':
            $rt = '<div class="field rt-field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label>';
            $rt .= '<div class="rt-box" data-field="' . je($k) . '">';
            $rt .= '<div class="rt-bar">';
            $rt .= '<span class="rt-b" data-cmd="bold" title="加粗"><b>B</b></span><span class="rt-b" data-cmd="italic" title="斜体"><i>I</i></span><span class="rt-b" data-cmd="underline" title="下划线"><u>U</u></span><span class="rt-b" data-cmd="strikeThrough" title="删除线"><s>S</s></span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-block="h1">H1</span><span class="rt-b" data-block="h2">H2</span><span class="rt-b" data-block="h3">H3</span><span class="rt-b" data-block="p">正文</span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-cmd="insertUnorderedList">• 列表</span><span class="rt-b" data-cmd="insertOrderedList">1. 列表</span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-cmd="justifyLeft">左</span><span class="rt-b" data-cmd="justifyCenter">中</span><span class="rt-b" data-cmd="justifyRight">右</span><span class="rt-sep"></span>';
            $rt .= '<select class="rt-size" data-fn="fontsize" title="字号"><option value="">字号</option><option value="12">12</option><option value="14">14</option><option value="16">16</option><option value="18">18</option><option value="20">20</option><option value="24">24</option><option value="28">28</option></select><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b" data-fn="table" title="插入表格">⊞ 表格</span><span class="rt-b" data-fn="link" title="链接">🔗 链接</span><span class="rt-b" data-fn="image" title="图片 URL">🖼 图片</span><span class="rt-b" data-fn="hr" title="分割线">─</span><span class="rt-sep"></span>';
            $rt .= '<span class="rt-b rt-ph-btn" data-fn="field" title="把表单字段插入文档，打印时自动替换为字段值">📌 插入字段</span>';
            $rt .= '<span class="rt-b" data-fn="polish" title="AI 润色（段落级保结构）">✨ AI 润色</span>';
            $rt .= '<span class="rt-b rt-print" data-fn="print" title="像素级 A4 打印（字段自动替换为表单值）">🖨 打印</span>';
            $rt .= '<span class="rt-b" data-fn="tpl" title="保存/套用模板">📋 模板</span>';
            $rt .= '</div><div class="rt-editor" contenteditable="true"' . ($pmode !== 'write' ? ' contenteditable="false"' : '') . '>' . $cur . '</div>';
            $rt .= '<textarea name="' . je($k) . '" hidden>' . $val . '</textarea></div></div>';
            return $rt;
        default:
            return '<div class="field"><label class="' . $reqCls . '">' . je($f['label'] . $maskNote) . '</label><input class="inp" name="' . je($k) . '" value="' . $val . '"' . $req . $ro . '></div>';
    }
};
/* 子表行渲染（有数据的行必填列才校验；空行放行——保存端过滤全空行） */
$subRowHtml = function (array $sd, int $ri, array $rowData = []) use (&$subRowHtml): string {
    $sk = (string) ($sd['key'] ?? '');
    $hasData = false;
    foreach ((array) ($sd['cols'] ?? []) as $c) { if (($rowData[(string) ($c['field'] ?? '')] ?? '') !== '') { $hasData = true; break; } }
    // 📄 分页标记：page_size>0 时非首页行加 st-hide + data-pg
    $pg = (int) ($sd['page_size'] ?? 0);
    $cls = 'st-row';
    $pgAttr = '';
    if ($pg > 0) {
        $pn = intdiv($ri, max(1, $pg));
        $pgAttr = ' data-pg="' . ($pn + 1) . '"';
        if ($pn > 0) { $cls .= ' st-hide'; }
    }
    // 📐 行高（S3）：row_height>0 时单元格定高
    $wH = max(0, (int) ($sd['row_height'] ?? 0));
    $tdH = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
    $h = '<tr class="' . $cls . '"' . $pgAttr . '><td class="st-no"' . $tdH . '>' . ($ri + 1) . '</td>';
    foreach ((array) ($sd['cols'] ?? []) as $c) {
        $fk = (string) ($c['field'] ?? '');
        $ct = (string) ($c['ftype'] ?? 'text');
        $req = !empty($c['required']) && $hasData ? ' required' : '';
        if ($ct === 'calc') {
            $expr = htmlspecialchars((string) ($c['expr'] ?? ''), ENT_QUOTES, 'UTF-8');
            $h .= '<td' . $tdH . '><span class="st-calc" data-calc="' . je($fk) . '" data-expr="' . $expr . '" style="display:block;min-height:' . ($wH > 0 ? $wH . 'px' : '26px') . ';line-height:' . ($wH > 0 ? $wH . 'px' : '26px') . '">' . je((string) ($rowData[$fk] ?? '')) . '</span></td>';
            continue;
        }
        $type = $ct === 'number' ? 'number' : ($ct === 'date' ? 'date' : 'text');
        $inpStyle = $wH > 0 ? ' style="height:' . $wH . 'px"' : '';
        $h .= '<td' . $tdH . '><input class="inp st-in" type="' . $type . '" step="any" data-f="' . je($fk) . '" name="_subs[' . je($sk) . '][' . $ri . '][' . je($fk) . ']" value="' . je((string) ($rowData[$fk] ?? '')) . '"' . $req . $inpStyle . '></td>';
    }
    $h .= '<td class="st-op"' . $tdH . '><button type="button" class="st-del" title="删除该行" onclick="delRow(this)">✕</button></td></tr>';
    return $h;
};

$statusMsg = isset($_GET['saved']) ? '<div style="background:#EAF3DE;color:#3B6D11;padding:8px 12px;border-radius:8px;font-size:12px;margin-bottom:12px">✅ 已保存</div>' : (isset($_GET['err']) ? '<div style="background:#FCEBEB;color:var(--red-2);padding:8px 12px;border-radius:8px;font-size:12px;margin-bottom:12px">⚠️ ' . htmlspecialchars((string) $_GET['err'], ENT_QUOTES, 'UTF-8') . '</div>' : '');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<script src="/assets/toast.js"></script>
<script src="/assets/cb-ui.js?v=<?= @filemtime(__DIR__ . '/assets/cb-ui.js') ?: '20260813' ?>"></script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script src="/assets/js/qrcode.min.js"></script>
<script src="/assets/js/jsqr.js"></script>
<script src="/assets/picker.js"></script>
<title>📝 <?= je($form['name']) ?> · 鲜锋业务表单</title>
<?php /* ══════════════════════════════════════════════════════════════════════════
   🎨 FD-S2（颜如栅 2026-09-13）· U10/RS-b —— entry 渲染分支的 CSS 引用链收敛
   ══════════════════════════════════════════════════════════════════════════
   依据（契约）：
     · APP创建与修改终极标准-v2 第 23 篇【铁律一 · 引用链硬契约】L513-514：
         app-frame → app-modal（五档宽度定义）→ center-common（壳/头部条/✕/10px）
         → 页面专属 css → smart-entry
     · PMBrain slug=20260904-7afc《布局与风格规则清单-颜如栅-20260904》（score 0.866）：
         `app-frame.css → app-modal.css → center-common.css → [form-field.css]
          → 页面 xxx-center.css → smart-entry.css`（**乱序 = ❌**）
     · 同上「唯一事实源」：令牌=tokens.css ｜ 弹窗=app-modal.css（五档+f4grid）｜
       壳=center-common.css ｜ 骨架=portal.css / app-frame.css ⇒ 通用件【只引用不复制】（红线⑤）

   实测缺口（改前 · 运行期 document.styleSheets 取证 · 2026-09-13 12:4x）：
     entry 分支运行期仅 2 环 → form.css / controls.css / center-common.css / smart-entry.css，
     **app-frame.css 出现 0 次、app-modal.css 出现 0 次** ⇒ **缺两个环**。
     ⚠️ app-modal.css 正是【五档宽度定义】处，而本轮弹窗宿主已在用 `d1280` 档
        （`assets/js/app-modal.js` 生成的 `.se-dlg.d1280`）⇒ 档位定义来源必须收敛到唯一处。

   改法（只做「引用链收敛」，零改任何资产文件）：
     ① 补 `app-frame.css`（骨架）与 `app-modal.css`（五档）至契约位（最前两环）
     ② 把 `center-common.css` 提到【页面专属 css 之前】（改前它排在 form.css/controls.css 之后 = 乱序）
     ③ 页面专属 css（form.css → controls.css）居中
     ④ `SmartEntry::css()` 保持在最末（殿后），与契约一致（改前已在末位，未动）

   🔴 为何此前"未引 app-modal.css 也看着正常"：档位宽度由 **form.css 的本地副本**兜底
      （见交付件 §二 实测）—— 属**重复定义**，违红线⑤「通用件只引用不复制」；
      收敛后宽度只认 app-modal.css（唯一事实源）。
   🔴 零侵入声明：仅【增删 link 行 + 调序】，不改任何选择器/属性值 ⇒ 视觉零漂移（须以像素实测证）。
   ══════════════════════════════════════════════════════════════════════════ */ ?>
<link rel="stylesheet" href="/assets/app-frame.css?v=<?= @filemtime(__DIR__ . '/assets/app-frame.css') ?: '20260816' ?>">
<link rel="stylesheet" href="/assets/app-modal.css?v=<?= @filemtime(__DIR__ . '/assets/app-modal.css') ?: '20260903' ?>">
<?php /* 🔴 顺序说明：center-common.css（壳）恒在 app-modal 之后、页面专属 css 之前 —— v2 L513-514 契约位 */ ?>
<link rel="stylesheet" href="/assets/center-common.css?v=<?= @filemtime(__DIR__ . '/assets/center-common.css') ?: '20260903' ?>">
<?php /* ↓ 以下两行为【页面专属 css】，按契约居中位；禁在本文件再定义 .se-dlg 宽度（v2 L515） */ ?>
<link rel="stylesheet" href="/assets/form.css?v=<?= @filemtime(__DIR__ . '/assets/form.css') ?: '20260818' ?>">
<?php /* 🎨 T1（颜如栅 2026-09-13）：controls.css 只保留【一次】带 filemtime 令牌的引用。
   原先 L876 有一处无令牌引用、L882 又补一处带令牌引用 ⇒ 同一文件加载两次（冗余请求）。
   保留带令牌者（缓存根治），删除无令牌者。 */ ?>
<link rel="stylesheet" href="/assets/css/controls.css?v=<?= @filemtime(__DIR__ . '/assets/css/controls.css') ?: '20260814' ?>">
<?php /* 🎨 T1（颜如栅 2026-09-13）· canonical .ff-ai-bar 权威源引入 —— 【在册的已知取舍】四要素记录
   （依 captain 2026-09-13 指令 + `新增窗口强制布局与样式策略-20260903.md`「引用链硬契约 / 漏引后果」要求撰写）

   ① 【取舍内容】
      center-common.css L166-177 是「AI 辅助录入条 canonical（2026-09-03 全库统一标准 · 替换旧 .ai-bar）」
      的唯一定义处；form.php 原先从未引用（实测全文 0 命中）。
      ⇒ 本行【引入】权威源；同时在 assets/form.css 保留一份【本地兜底】（同构定义 + .w/.g 变体）。

   ② 【取舍理由】—— 引与不引都有代价，我选了"先保看得见"
      引它：canonical L170 `.ff-ai-bar .ai-btn{background:#B08628}`（特异性 0,2,0，且 canonical 当时
            **只有 base/.b/.c 三档、没有 .w/.g**）会压制本地语义变体
            ⇒ **实测回退：⚠️风险预判 6.22 → 3.34、🎤 语音转写 5.52 → 3.34**（AA 不达标 = 老路的"乱码"回来）
      不引：则缺 canonical 的统一挂载点（壳/条/留白口径漂移），且违「禁各自发明」。

   ③ 【两项后果对照】（依上述策略文档「引用链硬契约 + 漏引后果（已发生）」）
      漏引 center-common.css ⇒ 壳缺头部条 / 滚动体 / 留白口径不统一
      引它（未处理特异性）  ⇒ **对比度回退 6.22→3.34（可见性回归"看不见"）**
      ⇒ **当前取舍 = 先保「看得见」（对比度），后补「壳完整」** —— 二者不可同时用朴素写法满足。

   ④ 【解结条件】（何时删本地兜底）
      待 canonical（center-common.css）补上 `.w` / `.g` 浅底变体后 ⇒
        · 引权威源（本行已在）
        · **删 assets/form.css 末段的本地变体兜底**（届时本地仅需 base/.b/.c）
      在此之前，**本行 + 本地兜底并存**，且本地变体已按 (0,3,0) 提特异性 ⇒ 任何加载序都不回退
      （r6/r9 已用「canonical 附加在最后」的最坏情形实测验证：failCount=0）。

   ⚠️ 本注释的用途：**把"暂不引/引了要兜底"从『看似遗漏』变成『在册的已知取舍』** —— 后人有据可循。 */ ?>
<?php /* 🎨 FD-S2（颜如栅 2026-09-13）：原此处有 center-common.css 的第二个 link —— 已【上移】至
   契约位（app-modal 之后、页面专属 css 之前，见本 head 上方 L951）。
   删除原因：① 同一文件加载两次 = 冗余请求（与 T1 对 controls.css 的处置同口径）
             ② 原位置在页面专属 css【之后】= 违 v2 第 23 篇铁律一「乱序 = ❌」
    ⇒ 本次为【移序 + 去重】，非"取消引入"（center-common.css 仍在链上，仅位置归位）。 */ ?>
<?php /* 🪟 T2（触感通 2026-09-13）: 补 SmartEntry 组件 CSS —— 这是 .se-dlg 的 position:fixed / 遮罩 / z-index:20000 的【唯一定义处】。
   此前 smart-entry.php:18 的 css() 提供器【全库 0 调用点】（grep 实证），而 form.php 只调了 renderBar/js()、漏了 css()
   ⇒ .se-dlg 退化为 position:static 普通块 ⇒ 语音转写/拍照提取/文本提取 三个窗全部落在表单流底部视口外
   （实测 y=885 / 视口高 761 / inViewport=false）
   ⇒ 这正是老路「都不是弹出窗口，而是在表单底部」的机制级根因。 */ ?>
<?= SmartEntry::css() ?>
<style>
@media print{
  <?= $printCss !== '' ? $printCss . "\n" : '' ?>
  .print-hd{display:flex;position:fixed;top:3mm;left:12mm;right:12mm;height:7mm;align-items:center;justify-content:space-between;font-size:9pt;color:#2C2C2A;border-bottom:.3mm solid #BBB;z-index:99}
  .print-ft{display:flex;position:fixed;bottom:3mm;left:12mm;right:12mm;height:7mm;align-items:flex-end;justify-content:space-between;font-size:9pt;color:#444;z-index:99}
  .print-ft .pg::after{content:counter(page)}
  <?php if (!empty($printCfg['one_page'])): ?>.biz-main,.card{break-inside:avoid}<?php endif; ?>
  .biz-side,.ai-bar,.biz-tabs,.top .badge,.code-tip,.bf2-t,#flow-comment,#flow-seal,.op,.btn-p,.btn{display:none!important}
  .biz-foot{border:none!important;box-shadow:none!important;padding:0!important;break-inside:avoid}
  .card,.biz-main{border:none!important;box-shadow:none!important}
  body{background:var(--white)}
  .wrap{max-width:100%}
  /* 📋 子表打印：多页渲染——全量展开（去滚动/分页）、行不截断、表头每页重复 */
  .subcard,.sub-wrap,.sub-scroll{max-height:none!important;overflow:visible!important}
  .st-hide{display:table-row!important}
  .st-pagebar{display:none!important}
  .subtable tr{break-inside:avoid;page-break-inside:avoid}
  .subtable thead{display:table-header-group}
  .subtable th{background:var(--white)!important}
}
<?php /* 🪟 FD-S1（颜如栅 2026-09-13）：弹窗纯片段模式（?dialog=1）容器适配。
   片段是被 AppModal 以 iframe 装进 .se-dlg.d1280（共享壳 · 内宽 1280px）的，
   故：① 去掉 wrap 的整页外边距与最大宽限制，让内容吃满 1280 内宽
       ② biz 的单栏布局在无左栏（已由 $DIALOG 去掉）时归位为整宽 */
?>
<?php if ($DIALOG): ?>
/* 🔴 #tab-main 在 form.css L168 是 display:flex（左栏 250px + 右区 flex:1）。
   弹窗模式下左栏已移除 ⇒ 必须把 #tab-main 还原为 block，否则 flex 单子项仍按内容窄化。
   实测根因（两处，缺一不可）：
     ① #tab-main 是 flex 容器（ID 选择器 1,0,0）⇒ 子项按内容宽而非容器宽
     ② 链路各级均为 block 且无 width ⇒ 即便去 flex，宽度仍由最内层内容（.ff-ai-bar 708px）反推
   ⇒ 故须沿链路逐级显式 width:100%（用 ID 选择器压过 form.css 的 #tab-main 规则）。 */
.am-frag{max-width:none!important;margin:0!important;padding:0!important;width:100%!important}
.am-frag .biz{display:block!important;padding:0!important;width:100%!important}
#tab-main.am-frag-main{display:block!important;gap:0!important;width:100%!important}
.am-frag .biz-main{display:block!important;width:100%!important;max-width:none!important;flex:1 1 auto!important}
.am-frag .card{margin:0!important;max-width:none!important;width:100%!important}
.am-frag .card form{width:100%!important}
.am-frag .form-sections{width:100%!important}
body.am-frag-body{background:#fff}
/* 🪟 DM-S6 · 弹窗/预览态**精简壳**（颜如栅 2026-09-14 · 承老路「看看还有哪些对预览没有用处的可以去掉」）
   ★ 去掉（**仅弹窗态**；正常录入页不变）：
     · `#biz-focus`/`.biz-focus` —— 填写完成度条（预览不统计填写；PHP 侧已不渲染 ⇒ 此处 CSS 双保险）
     · `.va-ball`/`.va-power` —— 右下语音助手球（与预览无关、易误触）
   ★ **保留 AI 条**（老路批：「如果 aibar 对当前表单有效，可以预览保留，正好测试 AIbar 的能力」）。
   ⚠️ 教训：本文件有 **两条输出链**（L766 `echo` 拼接 / 此处原生模板）⇒ **必须两处都改**（我首改只改了前者 ⇒ 不生效）。 */
body.am-frag-body #biz-focus,body.am-frag-body .biz-focus{display:none!important}
body.am-frag-body .va-ball,body.am-frag-body .va-ball .va-power{display:none!important}
<?php endif; ?>
</style>
<?= VoiceAssistant::css() ?>
</head>
<body data-user="<?= je((string) ($user['username'] ?? '')) ?>"<?= $DIALOG ? ' class="am-frag-body"' : '' ?>>
<?= VoiceAssistant::renderFloater() ?>
<?php if ($printHd !== ''): ?><div class="print-hd"><span><?= $printHd ?></span></div><?php endif; ?>
<?php if ($printFt !== ''): ?><div class="print-ft"><?= $printFt ?></div><?php endif; ?>
<div class="wrap<?= $DIALOG ? ' am-frag' : '' ?><?= $__labelCls ?>"<?= $pgIdAttr ?><?= $pgTierAttr ?><?= $pgStyleAttr ?>>
  <?php /* 🪟 $DIALOG（FD-S1 弹窗纯片段模式）：无页头（弹窗壳自带标题） */ ?>
  <?php if (!$DIALOG): ?>
  <div class="top">
    <h1>📝 <?= je($form['name']) ?></h1>
    <span class="badge"><?= je($entity) ?></span>
    <span style="flex:1"></span>
  </div>
  <?php endif; ?>
  <?= $statusMsg ?>
  <?php if ($hasCode && $curCode !== ''): ?>
  <div class="codebar">
    <span class="code-badge">🏷️ <?= je($curCode) ?></span>
    <span class="code-tip">单据编码 · 保存后自动生成 · 扫码直达</span>
    <span style="flex:1"></span>
    <div class="qr-wrap" id="qr-box"></div>
  </div>
  <script>try{ new QRCode(document.getElementById('qr-box'), {text:'<?= je($qrUrl) ?>', width:84, height:84, correctLevel:QRCode.CorrectLevel.M}); }catch(e){}</script>
  <?php endif; ?>
  <div class="biz">
    <?php /* 🪟 $DIALOG：无流程页签（多表单切换属整页导航行为，弹窗内不呈现） */ ?>
    <?php if ($showTabs && !$DIALOG): ?>
    <!-- M4 多页签：📄 发起表单 + 📋 各节点表单（一流程多表单） -->
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;padding:8px 10px;background:#F7F6F2;border:1px solid var(--line);border-radius:10px">
      <?php foreach ($flowTabs as $i => $tab): ?>
      <button type="button" class="ftab<?= $i === 0 ? ' on' : '' ?>" data-tab="<?= je($tab['key']) ?>" data-node="<?= (int) ($tab['node_id'] ?? 0) ?>" onclick="flowTab(this)" style="padding:6px 14px;border-radius:8px;border:1px solid transparent;background:transparent;cursor:pointer;font-size:12px;color:var(--sub);<?= $i === 0 ? 'background:var(--brand2);color:var(--white)' : '' ?>"><?= je($tab['label']) ?></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div id="tab-main"<?= $DIALOG ? ' class="am-frag-main"' : '' ?>>
    <?php /* 🪟 $DIALOG：无左栏记录导航列表（新增/编辑弹窗不需要"记录导航"，宿主页承担列表职责） */ ?>
    <?php if (!$DIALOG): ?>
    <!-- 🧱 左栏：记录列表导航 -->
    <div class="biz-side">
      <div class="bs-head">📋 记录导航 <span style="flex:1"></span><?php if (!empty($maskedFields)): ?><span title="本页 <?= je(implode('、', $maskedFields)) ?> 已按权限遮蔽" style="font-size:10.5px;color:#b45309">🔐 涉密已遮</span><?php endif; ?><span style="font-size:10.5px;color:var(--warm-gray)"><?= count($records) ?> 条</span></div>
      <div class="bs-filters">
        <input id="bs-kw" placeholder="🔍 搜索…" oninput="bsFilter()">
        <?php if (!empty($dicts) && $listFields): $firstSel = null; foreach ($listFields as $lf) { $lfm = $fmap[$lf] ?? null; if ($lfm && ($lfm['dict_key'] ?? '') !== '' && !$firstSel) { $firstSel = $lfm; } } ?>
          <?php if ($firstSel): ?>
          <select id="bs-cat" onchange="bsFilter()">
            <option value="">全部</option>
            <?php foreach ($dicts[$firstSel['dict_key']] ?? [] as $o): ?><option value="<?= je($o['code']) ?>"><?= je($o['label']) ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="bs-list" id="bs-list">
        <?php foreach ($records as $r): $rData = json_decode((string) $r['data_json'], true) ?: []; ?>
          <div class="bs-item<?= $editRec && (int) $editRec['id'] === (int) $r['id'] ? ' on' : '' ?>" data-kw="<?= je(mb_strtolower(implode(' ', array_filter(array_values($rData), 'is_scalar')))) ?>" data-cat="<?= je((string) ($rData[$firstSel['field'] ?? ''] ?? '')) ?>" onclick="bsPick(<?= (int) $r['id'] ?>)">
            <div class="bi-t"><?= je((string) (($rData['code'] ?? '') ?: ($rData[$listFields[0] ?? ''] ?? ('#' . (int) $r['id'])))) ?></div>
            <div class="bi-s"><?= je((string) (($rData[$listFields[1] ?? ''] ?? '') ?: ('更新 ' . (string) $r['updated_at']))) ?><?= $r['created_by'] ? ' · ' . je((string) $r['created_by']) : '' ?></div>
          </div>
        <?php endforeach; ?>
        <?php if (!$records): ?><div style="padding:20px;text-align:center;color:var(--warm-gray);font-size:12px">暂无记录<br>右侧新建第一条</div><?php endif; ?>
      </div>
      <div class="bs-new">
        <?php if ($editRec): ?><a class="btn gray" style="width:100%;text-align:center" href="/form.php?f=<?= je($code) ?>">＋ 新建记录</a>
        <?php else: ?><div style="font-size:11px;color:var(--warm-gray);text-align:center">🖱 点列表项编辑 · 💬 评论</div><?php endif; ?>
      </div>
    </div>
    <?php endif; /* 🪟 $DIALOG：左栏记录导航列表结束 */ ?>
    <!-- 🧱 右区：页签 + 主体 + 流转 -->
    <div class="biz-main<?= ($offX != 0.0 || $offY != 0.0) ? ' print-offset' : '' ?>">
    <!-- 📑 功能页签（分区级） -->
    <?php $secCount = 0; foreach ($layout as $sec) { $subSecs = (array) ($sec['subs'] ?? []); $secFields = array_values(array_filter($fields, function ($f) use ($sec) { return in_array($f['field'], (array) ($sec['fields'] ?? []), true); })); if (!$subSecs && !$secFields) { continue; } if (!Perm::sectionVisible($entity, (string) ($sec['title'] ?? ''), $user)) { continue; } $secCount++; } ?>
    <?php if ($secCount > 1 && !$DIALOG): ?>
    <?php /* 🎨 FD-S2（颜如栅 2026-09-13）· U7-③ 修复：重复 id 缺陷。
       本处（功能区页签）与下方本体组页签处 **改前均写 id="biz-tabs"** ⇒ 同页双 id（违 HTML 规范）。
       实测依据（captain 亲核 + 本席全库复扫）：
         · 两处门控互不相同（本处 `$secCount>1 && !$DIALOG`；彼处 `count($ogs)>1`）
           ⇒ 整页模式下【可能同时渲染】⇒ 真缺陷（潜在 bug），非本线 DIALOG 引入。
         · `getElementById('biz-tabs')` / CSS `#biz-tabs` 全库 0 命中（JS 全走 class 选择器）
           ⇒ 去重【零行为影响】，仅为规范性与防未来误用。
       处置：保留本处 id（分区级页签 = "biz-tabs" 语义本体），彼处改 `id="biz-tabs-ont"`。
       样式：两处仍共类名 `.biz-tabs` ⇒ CSS 零改动、外观逐像素不变（见交付件 §七 页签切换复测）。 */ ?>
    <div class="biz-tabs" id="biz-tabs">
      <?php $si = 0; foreach ($layout as $sec): $subSecs = (array) ($sec['subs'] ?? []); $secFields = array_values(array_filter($fields, function ($f) use ($sec) { return in_array($f['field'], (array) ($sec['fields'] ?? []), true); })); if (!$subSecs && !$secFields) { continue; } if (!Perm::sectionVisible($entity, (string) ($sec['title'] ?? ''), $user)) { continue; } ?>
        <span class="biz-tab<?= $si === 0 ? ' active' : '' ?>" data-i="<?= $si ?>" onclick="bizTab(<?= $si ?>)"><?= je((string) ($sec['title'] ?? '分区')) ?><span class="bt-badge" data-badge="<?= $si ?>">0</span></span>
      <?php $si++; endforeach; ?>
    </div>
    <?php endif; ?>
    <!-- 📊 关注分析条（颜如栅 2026-09-14 · 承老路「biz-focus 是不是没用，占地方」）
         ★ 它的真实用途 = **已填/总数 + 完成度进度条**（多分区表单的填写进度指示）⇒ **不是死代码**。
         ★ 但**弹窗/预览态无用**（预览只看设计效果，不统计填写）⇒ **仅在非弹窗态渲染**（功能保留、预览干净）。 -->
    <?php if (!$DIALOG): ?><div class="biz-focus" id="biz-focus"></div><?php endif; ?>
    <!-- 表单主体 -->
    <div class="card">
      <?php /* 🧬 SmartEntry 组件注入：字段清单（SE_CFG）+ 表单码（通用表单接入，按钮走组件：拍照/文本提取 + 语音转写窗） */
      $smartFields = [];
      $smartDom = ['TY' => '通用', 'RD' => '研发', 'PO' => '采购', 'QM' => '质量', 'MM' => '库存', 'PP' => '生产', 'SD' => '销售', 'FC' => '财务', 'BS' => '系统'];
      foreach ($fields as $sf) {
          $sft = (string) ($sf['ftype'] ?? ($sf['data_type'] ?? 'text'));
          if (!in_array($sft, ['text', 'number', 'select', 'date', 'textarea', 'tel', 'email'], true)) { continue; }
          $smartFields[] = ['name' => (string) $sf['field'], 'label' => (string) ($sf['label'] ?? $sf['field']), 'type' => $sft, 'g' => (string) ($smartDom[$sf['domain'] ?? ''] ?? ($sf['domain'] ?? ''))];
      }
      echo SmartEntry::renderBar(['form_code' => $code, 'fields' => $smartFields, 'bare' => true]);
      echo '<script>window.SE_FORM_CODE=' . json_encode($code, JSON_UNESCAPED_UNICODE) . ';</script>';
      /* 🔗 联动回填配置（layout.linkage，通用表单可用） */
      $stLinkage = (array) ($layout['linkage'] ?? []);
      if ($stLinkage) {
          echo '<script>window.SE_LINKAGE=' . json_encode(array_values(array_map(fn ($l) => [
              'watch' => (string) ($l['watch'] ?? ''), 'form' => (string) ($l['form'] ?? ''),
              'by' => (string) ($l['by'] ?? 'code'), 'map' => (array) ($l['map'] ?? []),
          ], $stLinkage)), JSON_UNESCAPED_UNICODE) . ';</script>';
      }
      ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px"><h2 style="flex:1;margin-bottom:0;border:none;padding:0"><?= $editRec ? '✏️ 编辑记录' : '＋ 新增记录' ?></h2></div>
      <?php /* 🎛 DM-S3-R ②：AI 条门控 —— 读 layout.flags.ai_bar（缺省显示，零回归）
               这是本单【唯一】改 form.php 渲染的地方；只包住整条 .ff-ai-bar，不改其内部任何一行。 */ ?>
      <?php if ($AI_BAR_ON): ?>
      <div class="ff-ai-bar ai-bar">
        <span class="ff-ai-t ai-t">🤖 AI 辅助录入</span>
        <button type="button" class="ai-btn b" onclick="SE.extract('image')">📷 拍照提取</button>
        <button type="button" class="ai-btn" onclick="SE.voiceDraft('')">🎤 语音转写</button>
        <button type="button" class="ai-btn c" onclick="SE.extract('text')">📄 文本提取</button>
        <button type="button" class="ai-btn b" onclick="aiSuggest()">🎯 智能补全</button>
        <button type="button" class="ai-btn w" onclick="aiRiskAssess()">⚠️ 风险预判</button>
        <?php if ($flowAiKit): ?>
        <button type="button" class="ai-btn g" onclick="aiNodeKit()">🤖 节点AI录入</button>
        <span style="font-size:11px;color:#2F5D3A"><?= je('此节点需录入：' . str_replace(',', '、', trim((string) $flowAiKit['fields']))) ?></span>
        <?php endif; ?>
        <span class="ff-ai-note" style="margin-left:auto;font-size:10.5px;color:#8A6116">AI 只出草案 · 人确认回填</span>
        <span class="ai-status" id="ai-status" role="status" aria-live="polite" aria-atomic="true"></span>
        <input type="file" id="ai-file" accept="image/*" capture="environment" style="display:none">
      </div>
      <?php endif; /* 🎛 DM-S3-R ② AI 条门控结束 */ ?>
      <form method="post" action="/form.php?f=<?= je($code) ?>" id="form"<?= !empty($printCfg['paper_controls']) ? ' class="f-paper"' : '' ?> onsubmit="ontTblSync(); return window.fdSubmit ? fdSubmit() : (window.faAutoPrecheck ? faAutoPrecheck() : syncRtAll())">
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="edit_id" value="<?= $editRec ? $editRec['id'] : 0 ?>">
      <?php if ($ONT): ?>
      <!-- 🧬 本体绑定模式：字段实时来自分类本体（改本体 → 业务表单自动变） -->
      <?php
      $gmap = ['TY' => '通用', 'RD' => '研发', 'PO' => '采购', 'QM' => '质量', 'MM' => '库存', 'PP' => '生产', 'SD' => '销售', 'FC' => '财务', 'BS' => '系统'];
      $ogroups = [];
      foreach ($ONT['fields'] as $of) { $og = (string) ($of['field_group'] ?: 'TY'); $ogroups[$og][] = $of; }
      $ogs = array_values(array_filter(['TY','RD','PO','QM','MM','PP','SD','FC','BS'], function ($g) use ($ogroups) { return isset($ogroups[$g]); }));
      foreach ($ogroups as $g => $fl) { if (!in_array($g, ['TY','RD','PO','QM','MM','PP','SD','FC','BS'], true)) { $ogs[] = $g; } }
      $ogs = array_values(array_unique($ogs));
      ?>
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;font-size:11.5px;color:var(--brand2)">
        <span>🧬 本体驱动 · <?= je($ONT['cat']['category_name']) ?>（<?= je($ONT['cat']['category_code']) ?>）</span>
        <span style="color:var(--warm-gray)">字段实时同步——本体改，本表单即改</span>
      </div>
      <?php /* 🎨 FD-S2（颜如栅 2026-09-13）· U7-③：id 由 `biz-tabs` 改为 `biz-tabs-ont` —— 消除与上方
         功能区页签的同 id 冲突（U7-③ 真缺陷）。类名 `.biz-tabs` 不变 ⇒ CSS/外观零影响；
         JS `bizTab()` 全走 `.biz-tab` / `.biz-sec` class 选择器 ⇒ 功能零影响。
         captain 裁定（FD-S1-遗留裁定与处置 §1.2 裁定二）：本体组页签【保留不隐藏】—— 它是表单内容本体，
           删掉会让多本体组表单丢失切换能力（功能损失，非布局优化）。本次仅改 id，未动其存在性与门控条件。 */ ?>
      <?php if (count($ogs) > 1): ?>
      <div class="biz-tabs" id="biz-tabs-ont">
        <?php foreach ($ogs as $oi => $og): ?><span class="biz-tab<?= $oi === 0 ? ' active' : '' ?>" data-i="<?= $oi ?>" onclick="bizTab(<?= $oi ?>)"><?= je($gmap[$og] ?? $og) ?><span class="bt-badge" data-badge="<?= $oi ?>">0</span></span><?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php foreach ($ogs as $oi => $og): ?>
      <div class="biz-sec<?= $oi === 0 ? ' active' : '' ?>" data-i="<?= $oi ?>" data-title="<?= je($gmap[$og] ?? $og) ?>" data-nfields="<?= count($ogroups[$og]) ?>">
        <div class="f-grid" style="padding:14px 16px">
        <?php foreach ($ogroups[$og] as $of): $ofk = (string) $of['field_code']; $ofv = (string) (($data ?? [])[$ofk] ?? ''); $roAttr = $ONT_RO ? ' disabled' : ''; $ojt = (string) ($of['data_type'] ?? 'text'); ?>
          <div class="f-ctl-cell<?= in_array($ojt, ['table', 'json'], true) ? ' w-full' : ($ojt === 'textarea' ? ' h-2' : '') ?>">
            <label style="display:block;font-size:11.5px;line-height:16px;color:#444;margin-bottom:2px"><?= je((string) $of['field_name']) ?><?= ($of['description'] ?? '') !== '' ? ' <span title="' . je((string) $of['description']) . '" style="color:var(--warm-gray);cursor:help">ⓘ</span>' : '' ?></label>
            <?php
            if ($ojt === 'array') {
                $oopts = json_decode((string) ($of['json_config'] ?? ''), true);
                /* 🔖 个人默认枚举（千人千面 · 老路 2026-08-18：其他业务单据类同——ONT 本体模式 array select 也接入） */
                $myOptHtml2 = '';
                if (!$ONT_RO) {
                    try {
                        $uk2 = (string) ($_SESSION['portal_user']['username'] ?? '0');
                        $pst2 = $pdo->prepare('SELECT value, label, use_count FROM enum_personal WHERE user_key=? AND master_code=? AND field_name=? ORDER BY use_count DESC, id DESC LIMIT 12');
                        $pst2->execute([$uk2, $code, $ofk]);
                        $myRows2 = $pst2->fetchAll(PDO::FETCH_ASSOC);
                        if ($myRows2) {
                            $myOptHtml2 = '<optgroup label="⭐ 我的选项（个人）">';
                            foreach ($myRows2 as $mo2) {
                                $mv2 = (string) ($mo2['value'] ?? '');
                                $ml2 = (string) ($mo2['label'] !== '' ? $mo2['label'] : $mv2);
                                $myOptHtml2 .= '<option value="' . je($mv2) . '"' . ($ofv === $mv2 ? ' selected' : '') . '>' . je($ml2) . '</option>';
                            }
                            $myOptHtml2 .= '</optgroup>';
                        }
                    } catch (Throwable $e) { $myOptHtml2 = ''; }
                }
                $ontSel = '<select name="' . je($ofk) . '"' . $roAttr . ' style="width:100%;padding:7px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12.5px;box-sizing:border-box"><option value="">— 请选择 —</option>' . $myOptHtml2;
                if (is_array($oopts)) { foreach ($oopts as $oo) { $oov = is_array($oo) ? (string) ($oo['value'] ?? ($oo['label'] ?? '')) : (string) $oo; $ool = is_array($oo) ? (string) ($oo['label'] ?? $oov) : $oov; echo '<option value="' . je($oov) . '"' . ($ofv === $oov ? ' selected' : '') . '>' . je($ool) . '</option>'; } }
                $ontSel .= '</select>';
                if (!$ONT_RO) {
                    $ontSel = '<div class="ast-wrap">' . $ontSel
                        . '<button type="button" class="ast-btn" title="申请添加枚举项" onclick="event.preventDefault();enumAsk(this)">📌</button>'
                        . '<button type="button" class="ast-btn" title="我的选项（个人私有立即生效）" onclick="event.preventDefault();enumMyOpen(this)">⭐</button></div>';
                }
                echo $ontSel;
            } elseif ($ojt === 'table') {
                /* 📋 孙表字段：结构化行编辑（#/编码/类型/描述/数据）——提交前 ontTblSync 收集到隐藏框 */
                $trows = [];
                try { $trows = json_decode((string) $ofv, true); if (!is_array($trows)) { $trows = []; } } catch (Throwable $e) { $trows = []; }
                if (!$trows) { $trows = [['code' => '', 'type' => 'text', 'desc' => '', 'data' => '']]; }
                echo '<div class="ont-tbl" data-fc="' . je($ofk) . '"' . ($ONT_RO ? ' style="pointer-events:none;opacity:.7"' : '') . '><table style="width:100%;border-collapse:collapse;font-size:11.5px"><thead><tr>'
                    . '<th style="width:30px;padding:4px;border:1px solid var(--line-2);background:#F6F8FA">#</th><th style="padding:4px;border:1px solid var(--line-2);background:#F6F8FA">编码</th>'
                    . '<th style="width:76px;padding:4px;border:1px solid var(--line-2);background:#F6F8FA">类型</th><th style="padding:4px;border:1px solid var(--line-2);background:#F6F8FA">描述</th>'
                    . '<th style="padding:4px;border:1px solid var(--line-2);background:#F6F8FA">数据</th><th style="width:30px;padding:4px;border:1px solid var(--line-2);background:#F6F8FA"></th></tr></thead>'
                    . '<tbody data-ont-tbl="' . je($ofk) . '">';
                foreach ($trows as $i => $tr) {
                    echo '<tr><td style="padding:3px;border:1px solid var(--line-2)">' . ($i + 1) . '</td>'
                        . '<td style="padding:3px;border:1px solid var(--line-2)"><input data-k="code" value="' . je((string) ($tr['code'] ?? '')) . '"' . $roAttr . ' style="width:100%;min-width:60px;padding:3px 5px;border:1px solid var(--line-2);border-radius:5px;font-size:11px;box-sizing:border-box"></td>'
                        . '<td style="padding:3px;border:1px solid var(--line-2)"><select data-k="type"' . $roAttr . ' style="width:100%;padding:3px;border:1px solid var(--line-2);border-radius:5px;font-size:11px"><option value="text"' . ((string) ($tr['type'] ?? '') === 'text' ? ' selected' : '') . '>text</option><option value="array"' . ((string) ($tr['type'] ?? '') === 'array' ? ' selected' : '') . '>array</option><option value="json"' . ((string) ($tr['type'] ?? '') === 'json' ? ' selected' : '') . '>json</option><option value="table"' . ((string) ($tr['type'] ?? '') === 'table' ? ' selected' : '') . '>table</option></select></td>'
                        . '<td style="padding:3px;border:1px solid var(--line-2)"><input data-k="desc" value="' . je((string) ($tr['desc'] ?? '')) . '"' . $roAttr . ' style="width:100%;min-width:80px;padding:3px 5px;border:1px solid var(--line-2);border-radius:5px;font-size:11px;box-sizing:border-box"></td>'
                        . '<td style="padding:3px;border:1px solid var(--line-2)"><input data-k="data" value="' . je((string) ($tr['data'] ?? '')) . '"' . $roAttr . ' style="width:100%;min-width:80px;padding:3px 5px;border:1px solid var(--line-2);border-radius:5px;font-size:11px;box-sizing:border-box"></td>'
                        . ($ONT_RO ? '' : '<td style="padding:3px;border:1px solid var(--line-2)"><span style="cursor:pointer;color:var(--red-2)" onclick="this.closest(\'tr\').remove()">✕</span></td>') . '</tr>';
                }
                echo '</tbody></table>' . ($ONT_RO ? '' : '<div style="display:flex;gap:6px;margin-top:6px"><button type="button" class="ai-btn" style="padding:3px 10px;font-size:11px" onclick="ontTblAdd(\'' . je($ofk) . '\')">＋ 行</button></div>')
                    . '<input type="hidden" name="' . je($ofk) . '" id="ont-tbl-' . je($ofk) . '" value="' . je($ofv) . '"></div>';
            } elseif ($ojt === 'json') {
                /* 📝 JSON 字段：只读预览 + 编辑器弹窗（cbUi.jsonEditor：多行+格式化+AI） */
                echo '<div style="display:flex;gap:6px"><textarea id="ont-json-' . je($ofk) . '" rows="4" readonly style="flex:1;padding:7px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12px;font-family:Consolas,monospace;box-sizing:border-box">' . je($ofv) . '</textarea>'
                    . ($ONT_RO ? '' : '<div style="display:flex;flex-direction:column;gap:4px"><button type="button" class="ai-btn b" style="padding:3px 10px;font-size:11px" onclick="ontJsonEdit(\'' . je($ofk) . '\')">📝 编辑</button></div>') . '</div>'
                    . '<input type="hidden" name="' . je($ofk) . '" id="ont-json-h-' . je($ofk) . '" value="' . je($ofv) . '">';
            } else {
                echo '<input name="' . je($ofk) . '" value="' . je($ofv) . '"' . $roAttr . ' style="width:100%;padding:7px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12.5px;box-sizing:border-box" placeholder="' . je((string) ($of['description'] ?? '')) . '">';
            }
            ?>
          </div>
        <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>
      <?php elseif ($layoutV2):
          // v2 布局：html + 控件注入渲染（所见即所得设计器的产物）
          $v2Html = FormVars::resolve($layoutV2['html'], FormVars::makeCtx($me ?? null, $data ?? [], []));
          // 净化设计器标记（容器展开结构里的放置槽/标签/删除按钮 → 表单页不出现）
          $v2Html = preg_replace('#<span class="fd-slot"[^>]*>.*?</span>#s', '', $v2Html);
          $v2Html = preg_replace('#<span class="fd-(tag|del|dup)"[^>]*>.*?</span>#s', '', $v2Html);
          /* ═══════════════════════════════════════════════════════════════════════
           * 🔴 DM-S6-Q2（填无漏 2026-09-13）· 页内嵌页：递归注入子表单子树
           * -----------------------------------------------------------------------
           * 口径（承 Q2 方案）：
           *   · 壳（`FormControls::render('subpage')`）产出 `[data-bind-form="<代号>"]` + `.fsp-body` 承载位
           *   · 本步把**另一张 form_defs 的控件子树**递归渲染后填进承载位
           *   · ★ 活引用（S2）：子树实时读库 ⇒ 子表改了，引用方自动跟
           *   · ★ 环检测（S4）+ 深度上限 ≤3（S5）⇒ 防 A 嵌 B、B 嵌 A 无限递归
           *
           * 🔴🔴 顺序（本席端到端实测钉死 · 与初版设计【相反】）：
           *   主表库里存的是【锚点】`<span data-ctl="c_sub…">`（**不是壳**）——
           *   因为壳是 [`injectControls` 调 `FormControls::render('subpage')`] 【当场生成】的。
           *   ⇒ ★ **必须先 `injectControls`（生出壳）⇒ 再 `injectSubpages`（填壳）**
           *   ⇒ 初版我写成"先填壳再注入" ⇒ 那时壳还不存在 ⇒ **正则匹配不到 ⇒ 承载位永远为空**
           *     （实测：服务端 HTML 里 `<div class="fsp-body"></div>` 恒空）
           *   ⚠️ 而**子表的 html 是【另一份】**（含它自己的锚点）⇒ 由 `injectSubpages` 内部
           *     对子层再走一遍"注入锚点"⇒ **与本层顺序无冲突**
           * ⚠️ 降级：任一步失败 ⇒ **不得阻断主表单渲染**（嵌页是"增强"，不是主链）
           * ═══════════════════════════════════════════════════════════════════════ */
          ob_start();
          /* 🗂 DM-S6 甲档·第3批·P3 补＋双壳收口（颜如栅 2026-09-14）
             实测发现（真浏览器）：layout.html 里已有 `<fieldset class="f-section">` 壳，而 `section` 控件自己
             也渲染一层同名 fieldset ⇒ **双壳**（DOM 里嵌套两层 .f-section）。
             口径（壳归 html · 属性归控件）：
               · hidden=1 ⇒ **整块删除**（含其内锚点与子控件，闭包侧另有传播兜底）
               · 可见 ⇒ ① 把 title 写成壳的 `<legend>`（壳内已有 legend 则不重复）② 宽高内联到壳
                        ③ **摘掉壳内该 section 的锚点**（否则锚点会被再次注入 = 双壳）
             ⚠️ 安全边界：壳内若还有【嵌套 fieldset】（分区里套分组/分区）⇒ 非贪婪匹配会截断 ⇒ **放弃处理**（保持原样，无害）。 */
          if (strpos($v2Html, 'f-section') !== false) {              $v2Html = preg_replace_callback(
                  '#<fieldset\b([^>]*)class="([^"]*f-section[^"]*)"([^>]*)>(.*?)</fieldset>#is',
                  function ($m) use ($layoutV2, $__sectionsOff) {
                      if (substr_count($m[4], '<fieldset') > 0) { return $m[0]; }          /* 嵌套 ⇒ 不处理 */
                      /* 🧩 sections=off ⇒ 剥壳保内容；**并摘掉该分区锚点**（否则 section 控件自己会再渲染一层壳 = 白剥） */
                      if (!empty($__sectionsOff)) {
                          $inner = (string) $m[4];
                          if (preg_match('/data-ctl="([^"]+)"/', $inner, $mm0)) {
                              $inner = preg_replace('/<span\b[^>]*data-ctl="' . preg_quote((string) $mm0[1], '#') . '"[^>]*>\s*<\/span>/', '', $inner);
                          }
                          return $inner;
                      }
                      if (!preg_match('/data-ctl="([^"]+)"/', $m[4], $mm)) { return $m[0]; }
                      $cid2 = (string) $mm[1];
                      $sc = $layoutV2['controls'][$cid2] ?? null;
                      if (!is_array($sc) || ($sc['type'] ?? '') !== 'section') { return $m[0]; }
                      if (!empty($sc['hidden'])) { return ''; }                            /* 隐藏 ⇒ 连壳删 */
                      $st = [];
                      if (trim((string) ($sc['width'] ?? '')) !== '')  { $st[] = 'width:' . trim((string) $sc['width']); }
                      if (trim((string) ($sc['height'] ?? '')) !== '') { $st[] = 'min-height:' . trim((string) $sc['height']); }
                      $inner = $m[4];
                      /* 摘锚点（防二次注入 = 双壳） */
                      $inner = preg_replace('/<span\b[^>]*data-ctl="' . preg_quote($cid2, '#') . '"[^>]*>\s*<\/span>/', '', $inner);
                      $title = trim((string) ($sc['title'] ?? ''));
                      $legend = ($title !== '' && stripos($inner, '<legend') === false)
                          ? '<legend>' . htmlspecialchars($title, ENT_QUOTES) . '</legend>' : '';
                      return '<fieldset' . $m[1] . 'class="' . $m[2] . '"' . $m[3]
                          . ($st ? ' style="' . implode(';', $st) . '"' : '') . '>' . $legend . $inner . '</fieldset>';
                  },
                  (string) $v2Html
              );
          }
          /* ══════════════════════════════════════════════════════════════════════════════
             🧊 DM-S6 · **方案 A 分派**（颜如栅 2026-09-14 · 老路令「走 A（纯 div + 数据树嵌套）」＋「继续做①运行期同步」）
             ----------------------------------------------------------------------------------
             ★ 触发：`layout.tree === 1`（**打标**）⇒ 走**数据树渲染**（`FormLayout::renderTree`）
               产物 = **纯 div 树**（无 anchor/slot/tag/dup/del）⇒ 与设计器同构（**W1：画布=运行页**）。
             ★ 否则 ⇒ **原样走旧路径**（`injectControls` 锚点替换）⇒ 旧表单**零回归**。
             ★ 复用同一个 `$__renderCtl` 闭包（控件本体渲染）⇒ **不复制渲染逻辑**（单一事实源）。
             ══════════════════════════════════════════════════════════════════════════════ */
          if ((int) ($layoutV2['tree'] ?? 0) === 1) {
              /* ⚠️ 本分支需要"控件本体 HTML"（不含 `f-ctl-cell` 包裹 —— 外包裹由 renderTree 负责）。
                 直接复用下方 `injectControls` 的闭包会**多一层包裹** ⇒ 故此处**只做最小等价实现**：
                 `FormControls::render()` 产出本体（与旧路径同一调用 · 同一模型）。 */
              $__treeHtml = FormLayout::renderTree($layoutV2, function ($cid, $ctl) use ($data, $code, $flowNodeCtl, $editRec, $printMode, $printCfg, $dicts, $pdo, $__formDefW, $layoutV2, $__grid12) {
                  $v = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
                  $ctl['id'] = ((string) ($ctl['domId'] ?? '')) !== '' ? (string) $ctl['domId'] : (string) ($ctl['name'] ?? $cid);
                  /* 字典注入（与旧路径同口径）：v2 select 用 dict 引用 ⇒ 从 $dicts 注入选项 */
                  if (($ctl['type'] ?? '') === 'select' && empty($ctl['options'])) {
                      $dk = (string) ($ctl['dict'] ?? ($ctl['dict_key'] ?? ''));
                      if ($dk !== '' && isset($dicts[$dk])) {
                          $ctl['options'] = array_map(function ($d) { return ['value' => (string) ($d['code'] ?? ''), 'label' => (string) ($d['label'] ?? '')]; }, $dicts[$dk]);
                      }
                  }
                  /* 🌐 S2 2026-10-08 · 数据源下拉（树分支补齐）：与旧路径 L1693 同口径 ——
                     select + data_source ⇒ 包 .f-ds-wrap（运行期 JS 据此拉取 API/字典/本体数据源）。
                     由来：本表单 tree=1 走 renderTree 分支，旧分支包裹逻辑不在此 ⇒ 下拉数据源静默失效。 */
                  $__tHtml = FormControls::render((string) $ctl['type'], $ctl, $v);
                  if (($ctl['type'] ?? '') === 'select' && !empty($ctl['data_source'])) {
                      $__tHtml = '<span class="f-ds-wrap" data-ds="' . je((string) $ctl['data_source']) . '" data-code="' . je((string) $code) . '">' . $__tHtml . '</span>';
                  }
                  /* 📥 F 线 2026-10-09 · 带参取数回填：控件带 fetch_fill 配置 ⇒ 包 data-fetch-fill（运行期 JS 据此取参回填） */
                  if (!empty($ctl['fetch_fill'])) {
                      $__tHtml = '<span data-fetch-fill="' . je((string) $ctl['fetch_fill']) . '">' . $__tHtml . '</span>';
                  }
                  return $__tHtml;
                  /* G3 节点字段态（审批视图）：隐藏 ⇒ 不渲染；只读集 ⇒ readonly */
                  if ($flowNodeCtl) {
                      $fn2 = (string) ($ctl['name'] ?? '');
                      $hid = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['hidden_fields'] ?? ''))));
                      $ro2 = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['readonly_fields'] ?? ''))));
                      $ed2 = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['edit_fields'] ?? ''))));
                      if (in_array($fn2, $hid, true)) { return ''; }
                      if (in_array($fn2, $ro2, true)) { $ctl['readonly'] = 1; }
                      if ($ed2 && !in_array($fn2, $ed2, true)) { $ctl['readonly'] = 1; }
                  }
                  /* 分区隐藏：祖先链上有 hidden=1 的 section ⇒ 不渲染（与旧路径同口径） */
                  $__par2 = (string) ($ctl['parent'] ?? ''); $__g2 = 0;
                  while ($__par2 !== '' && $__g2++ < 10) {
                      $__pp = $layoutV2['controls'][$__par2] ?? null;
                      if (!is_array($__pp)) { break; }
                      if (($__pp['type'] ?? '') === 'section' && !empty($__pp['hidden'])) { return ''; }
                      $__par2 = (string) ($__pp['parent'] ?? '');
                  }
                  return FormControls::render((string) $ctl['type'], $ctl, $v);
              });
              echo $__treeHtml;
          } else {
          echo FormLayout::injectControls($v2Html, $layoutV2['controls'], function ($cid, $ctl) use ($data, $code, $flowNodeCtl, $editRec, $printMode, $printCfg, $dicts, $pdo, $__formDefW, $layoutV2, $__grid12) {
              /* 🗂 DM-S6 甲档·第3批（颜如栅 2026-09-14）· 【分区隐藏 ⇒ 连同子控件不渲染】
                 口径：控件（或其祖先）挂在 hidden=1 的分区下 ⇒ 该控件运行期输出空（数据与锚点保留 ⇒ 可逆、零丢失）。
                 理由：用户语义"这个分区不要了"= 整块不出现在运行页；仅去标题外框的场景用「标题留空」即可（已支持）。 */
              $__par = (string) ($ctl['parent'] ?? '');
              $__guard = 0;
              while ($__par !== '' && $__guard++ < 10) {
                  $__p = $layoutV2['controls'][$__par] ?? null;
                  if (!is_array($__p)) { break; }
                  if (($__p['type'] ?? '') === 'section' && !empty($__p['hidden'])) { return ''; }
                  $__par = (string) ($__p['parent'] ?? '');
              }
              $v = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
              /* 🆔 DM-S6·控件自动 DOM id（颜如栅 2026-09-14）：优先落库 `domId`（设计期分配 ⇒ 跨发布稳定、JS/CSS 选择器不漂移）；无则回落 `name`（既有行为） */
              $ctl['id'] = ((string) ($ctl['domId'] ?? '')) !== '' ? (string) $ctl['domId'] : (string) ($ctl['name'] ?? $cid);
              /* 录入控件规范：v2 select 控件用 dict 键引用字典 → 选项从 $dicts 注入
                 （S0 补齐母本：整块自智味同源复用；dict/dict_key 双兼容，仅当无内联 options 时注入） */
              if (($ctl['type'] ?? '') === 'select' && empty($ctl['options'])) {
                  $dk = (string) ($ctl['dict'] ?? ($ctl['dict_key'] ?? ''));
                  if ($dk !== '' && isset($dicts[$dk])) {
                      $ctl['options'] = array_map(function ($d) { return ['value' => (string) ($d['code'] ?? ''), 'label' => (string) ($d['label'] ?? '')]; }, $dicts[$dk]);
                  }
              }
              /* G3 节点字段态：审批视图中当前节点控制显隐/只读/可编辑 */
              if ($flowNodeCtl) {
                  $fieldName = (string) ($ctl['name'] ?? '');
                  $hiddenList = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['hidden_fields'] ?? ''))));
                  $roList = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['readonly_fields'] ?? ''))));
                  $editList = array_filter(array_map('trim', explode(',', (string) ($flowNodeCtl['edit_fields'] ?? ''))));
                  if (in_array($fieldName, $hiddenList, true)) { return ''; }           // 隐藏：不渲染
                  if (in_array($fieldName, $roList, true)) { $ctl['readonly'] = 1; }     // 只读
                  if ($editList && !in_array($fieldName, $editList, true)) { $ctl['readonly'] = 1; } // 定义了可编辑集 → 其余只读
              }
              /* 🔴 DM-S5-③.3（t21）：宽度口径【归一】
                 由来：`$wFlex`（内联）与 `$wClsMap`（类）是两套口径，且【缺省值不一致】：
                   · `$wFlex[$ctl['width'] ?? '1/1'] ?? '100%'` ⇒ 缺省/`'1'` 均得 **100%**（满行）
                   · `$wClsMap[$ctl['width'] ?? ''] ?? 'w-1'`   ⇒ 缺省/`'1'` 均得 **w-1**（1 格）
                 t19 移除内联后 ⇒ **类接管** ⇒ 未设宽度者从"满行"碎成"25% 小格"（实测 1286→313px）
                 ⇒ 本处把【两套口径对齐】：**未设宽度 与 width='1' 一律视为满行（w-full）**
                 口径依据（captain 会审 §二②）：
                   · 未设 width = 默认 = 单控件独占整行（改前既有语义：`?? '1/1'`）
                   · `width='1'` = 旧值（`$wFlex` 无 `'1'` 键 ⇒ 旧行为也是 100% 满行）
                   ⇒ 二者**统一为满行**，与 t19 前【内联 100%】的实际观感一致（零回归）
                 ⚠️ 不动：`1/4`(24)/`1/2`(1) ⇒ 仍同行 ｜ `1/1`(12) ⇒ 仍独占整行
                 ⚠️ 不动：`$bigTypes`（子表/富文本等）默认整行逻辑，仍以 `!isset($ctl['width'])` 判定
                 —— PC 4 列基准：w-1=1格 / w-2=2格 / w-3=3格 / w-full=整行；大组件（子表/富文本等）默认整行 */
              $wFlex = ['1' => '100%', '' => '100%', '1/1' => '100%', '1/2' => 'calc(50% - 6px)', '1/3' => 'calc(33.33% - 8px)', '2/3' => 'calc(66.66% - 8px)', '1/4' => 'calc(25% - 9px)', '3/4' => 'calc(75% - 9px)'];
              $w = $wFlex[(string) ($ctl['width'] ?? '1/1')] ?? '100%';
              $wClsMap = ['1' => 'w-full', '' => 'w-full', '1/1' => 'w-full', '1/2' => 'w-2', '2/3' => 'w-3', '3/4' => 'w-3', '1/3' => 'w-1', '1/4' => 'w-1'];
              /* 🧮 DM-S6 · 12 分栅格契约（颜如栅 2026-09-14 · 老路授权）：表单打标 `form.grid='12'` ⇒ 走新契约（六档精确）；
                 未打标 ⇒ 旧 4 列映射（**既有 APP 零影响**）。档位→分：1/4→3 ｜ 1/3→4 ｜ 1/2→6 ｜ 2/3→8 ｜ 3/4→9 ｜ 1/1→12 */
              if (($__grid12 ?? false)) {
                  $wClsMap = ['1' => 'g12', '' => 'g12', '1/1' => 'g12', '1/2' => 'g6', '2/3' => 'g8', '3/4' => 'g9', '1/3' => 'g4', '1/4' => 'g3'];
                  /* 📐 4 档断点覆盖（颜如栅 2026-09-14 · 学自大逻辑「动态宽度」）：
                     控件可设 widthXs/widthSm/widthMd/widthLg（12 分制分数）⇒ 生成 `xs6/sm12/md4` 等档位类。
                     缺省 ⇒ 不生成（继承主 width）⇒ **零回归**。 */
                  $__bpMap = ['xs' => 'widthXs', 'sm' => 'widthSm', 'md' => 'widthMd', 'lg' => 'widthLg'];
                  $__bpCls = '';
                  foreach ($__bpMap as $__bp => $__key) {
                      $__bv = (string) ($ctl[$__key] ?? '');
                      if ($__bv !== '' && isset($wClsMap[$__bv]) && $__bp !== 'lg') {
                          $__bpCls .= ' ' . $__bp . substr($wClsMap[$__bv], 1);   /* g6 → sm6 */
                      }
                  }
              }
              /* 🧮 DM-S6 甲档·第2批（颜如栅 2026-09-14）· 【表单级】默认宽度兜底
                 口径：控件【未显式设 width】（'' / '1' / 未定义）⇒ 取 layout.form.defaultWidth（缺省 1/1=整行 ⇒ 零回归）；
                       显式设过 ⇒ 一律以控件自身为准（优先级：控件 > 表单默认 > 内置）。 */
              $__ctlW = (string) ($ctl['width'] ?? '');
              $__isUnset = ($__ctlW === '' || $__ctlW === '1');
              $wCls = $__isUnset
                ? ($wClsMap[(string) ($__formDefW ?? '1/1')] ?? 'w-full')
                : ($wClsMap[$__ctlW] ?? 'w-full');
              $bigTypes = ['subtable', 'richtext', 'table_grid', 'signature', 'image', 'file'];
              if (in_array($ctl['type'], $bigTypes, true) && !isset($ctl['width'])) { $wCls = 'w-full'; }
              /* 多行文本默认 2×2（2 格宽 2 行高）：与旁边 2 个单行控件等高（左2右1/左1右2）；指定宽度时宽度按配置、高度保持 2 行 */
              $hCls = '';
              /* 🔴 DM-S5-③.3（t21）：判据由「$wCls !== 'w-full'」改为「**用户显式设过 width**」
                 —— 因归一后【未设 width 的控件 $wCls 也是 w-full】⇒ 旧判据会把"多行文本默认 2×2"
                    整条规则**锁死**（textarea 丢失 h-2 + w-2）。
                 新判据语义（与改前【内联口径】一致）：
                   · **未设 width** ⇒ textarea/richtext 走"默认 2×2"（w-2 + h-2）—— 与改前一致
                   · **显式设 width='1/1'** ⇒ 整行 + 仍保留 h-2（改前 `$w='100%'`⇒文本域非 w-full 分支，
                     实为走 `$wClsMap['1/1']='w-full'` ⇒ 同样不进 2×2 分支）⇒ 行为不变
                   · **显式设其他 width** ⇒ 按配置宽度 + 仍 h-2（改前语义） */
              $hasExplicitWidth = isset($ctl['width']) && (string) $ctl['width'] !== '';
              if (in_array($ctl['type'], ['textarea', 'richtext'], true) && !$hasExplicitWidth) {
                  $wCls = 'w-2';
                  $hCls = ' h-2';
              } elseif (in_array($ctl['type'], ['textarea', 'richtext'], true) && $wCls !== 'w-full') {
                  $hCls = ' h-2';
              }
              /* M3 主子表：subtable 控件行数据（独立子表优先，否则内嵌 _subs） */
              if ($ctl['type'] === 'subtable') {
                  $sk = (string) ($ctl['name'] ?? $cid);
                  $tbl = (string) ($ctl['table'] ?? '');
                  $subRows = [];
                  if ($tbl !== '' && SubTableService::validateTable($tbl) && $editRec) {
                      $subRows = SubTableService::readRows($tbl, (int) $editRec['id']);
                      if ($subRows) { $ctl['readonly'] = 0; } // 独立表行回显可编辑（新行走 _subs）
                  } elseif ($editRec) {
                      $subRows = (array) (($editRec['data']['_subs'][$sk] ?? []) ?: []);
                  }
                  if (!$subRows) { $subRows = [[]]; }
                  $v = json_encode($subRows, JSON_UNESCAPED_UNICODE);
              }
              $html = FormControls::render($ctl['type'], $ctl, $v);
              /* 🔖 个人默认枚举 + ➕/🔖 按钮（老路 2026-08-18：其他业务单据类同——controls 渲染的 select 也接入）
                 options_html 注入「⭐我的选项」optgroup；按钮挂 ast-wrap */
              if (($ctl['type'] ?? '') === 'select' && ($pmode ?? 'write') === 'write' && !($ctl['readonly'] ?? false)) {
                  $myOptHtml3 = '';
                  try {
                      $uk3 = (string) ($_SESSION['portal_user']['username'] ?? '0');
                      $pst3 = $pdo->prepare('SELECT value, label, use_count FROM enum_personal WHERE user_key=? AND master_code=? AND field_name=? ORDER BY use_count DESC, id DESC LIMIT 12');
                      $pst3->execute([$uk3, $code, (string) ($ctl['name'] ?? '')]);
                      $myRows3 = $pst3->fetchAll(PDO::FETCH_ASSOC);
                      if ($myRows3) {
                          $myOptHtml3 = '<optgroup label="⭐ 我的选项（个人）">';
                          foreach ($myRows3 as $mo3) {
                              $mv3 = (string) ($mo3['value'] ?? '');
                              $ml3 = (string) ($mo3['label'] !== '' ? $mo3['label'] : $mv3);
                              $curV = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
                              $myOptHtml3 .= '<option value="' . je($mv3) . '"' . ($curV === $mv3 ? ' selected' : '') . '>' . je($ml3) . '</option>';
                          }
                          $myOptHtml3 .= '</optgroup>';
                      }
                  } catch (Throwable $e) { $myOptHtml3 = ''; }
                  if ($myOptHtml3 !== '') {
                      /* 拼到 options_html 前（FormControls select 支持 options_html；自带占位防丢「请选择」） */
                      $ctl['options_html'] = '<option value="">— 请选择 —</option>' . $myOptHtml3 . (string) ($ctl['options_html'] ?? '');
                      $html = FormControls::render('select', $ctl, (string) (($data ?? [])[$ctl['name'] ?? ''] ?? ''));
                  }
                  /* 🎛 DM-S3-R ③：`.ast-wrap` 包裹层门控（读 layout.flags.ast，缺省显示=零回归）
                     说明：控件侧豁免口 `data-noai` 由 core/FormControls.php 产出（属性级，
                           管单个字段）；本处包裹层是"整表单级"的粗开关。
                     边界：只决定是否包 .ast-wrap，不改 select 渲染、不改 options。
                     ⚠️ 作用域教训：本段在【闭包内】—— 外层的 $AST_ON 不可见（实测 Undefined variable），
                        故用 $GLOBALS 兜底读取，缺省 1（显示）＝ 零回归。 */
                  $__astOn = (int) (($GLOBALS['__DMS3R_AST_ON'] ?? 1)) !== 0;
                  if ($__astOn) {
                      $html = '<div class="ast-wrap">' . $html
                          . '<button type="button" class="ast-btn" title="申请添加枚举项" onclick="event.preventDefault();enumAsk(this)">📌</button>'
                          . '<button type="button" class="ast-btn" title="我的选项（个人私有立即生效）" onclick="event.preventDefault();enumMyOpen(this)">⭐</button></div>';
                  }
              }
              /* 🧾 打印预览（?print=1）原生 span 化：控件值用纯文本 span 输出（老路原生规范）
                 —— select/radio/date 等显示文本而非控件；空值不输出；继承单元格样式 */
              if (($printMode ?? false) && $ctl['type'] !== 'subtable'
                  && !in_array($ctl['type'], ['qrcode', 'barcode', 'signature', 'image', 'richtext'], true)) {
                  $pv = (string) (($data ?? [])[$ctl['name'] ?? ''] ?? '');
                  if ($ctl['type'] === 'bool') { $pv = ($pv !== '' && $pv !== '0') ? '是' : '否'; }
                  if ($ctl['type'] === 'select' || $ctl['type'] === 'radio') {
                      foreach ((array) ($ctl['options'] ?? []) as $o) {
                          $ov = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                          if ($ov === $pv) { $pv = is_array($o) ? (string) ($o['label'] ?? $ov) : $ov; break; }
                      }
                  }
                  if ($pv === '') { return ''; }
                  /* 🎯 套打坐标模式：值按控件 X/Y mm 绝对定位打印（预印纸只打数据不打线） */
                  $oc = (int) (($printCfg['overlay_coord'] ?? 0) ?: 0);
                  if ($oc && !empty($ctl['x_mm']) && !empty($ctl['y_mm'])) {
                      $xmm = (float) $ctl['x_mm']; $ymm = (float) $ctl['y_mm'];
                      return '<span class="f-pv f-oc" data-field="' . je((string) ($ctl['name'] ?? $cid)) . '" style="position:absolute;left:' . $xmm . 'mm;top:' . $ymm . 'mm;margin:0;padding:0">' . htmlspecialchars($pv, ENT_QUOTES) . '</span>';
                  }
                  return '<span class="f-pv" data-field="' . je((string) ($ctl['name'] ?? $cid)) . '">' . htmlspecialchars($pv, ENT_QUOTES) . '</span>';
              }
              // F8 智能检索输入框（历史联想）+ 数据源下拉（表单字段/字典）
              if ($ctl['type'] === 'text' && !empty($ctl['smart'])) {
                  $html = '<span class="f-smart-wrap" data-field="' . je((string) $ctl['name']) . '">' . $html . '</span>';
              } elseif ($ctl['type'] === 'select' && !empty($ctl['data_source'])) {
                  $html = '<span class="f-ds-wrap" data-ds="' . je((string) $ctl['data_source']) . '" data-code="' . je($code) . '">' . $html . '</span>';
              }
              /* 📥 F 线 2026-10-09 · 带参取数回填（旧路径同口径） */
              if (!empty($ctl['fetch_fill'])) {
                  $html = '<span data-fetch-fill="' . je((string) $ctl['fetch_fill']) . '">' . $html . '</span>';
              }
              /* 🪟 DM-S5-③（④）：移除内联 `style="flex:0 0 <值>;min-width:170px"`
                 —— **内联优先级 > 类选择器** ⇒ 不去内联则 `.w-*`/`.h-2` 类永不生效
                 ⇒ 改由 `assets/form.css` 的 v2 块按 `.w-*` 类驱动（grid-column:span N）。
                 本单【唯一】改 form.php 之处，仅此 1 行。
                 ⚠️ 上方 `$wFlex`/`$w`（L1317-1318）为本行原消费者；移除后成"赋值未用"，
                    **故意保留**（不删，以维持"仅改 1 行"的改动面 · 零副作用）。 */
              return '<div class="f-ctl-cell ' . $wCls . $hCls . ($__bpCls ?? '') . '">' . $html . '</div>';
          });
          }   /* ← 方案 A 分派：else 分支结束（tree===1 时走上面 renderTree） */
          /* 取出 injectControls 的产物（壳此时已生成）⇒ 交 injectSubpages 填子表子树 */
          $v2Html = ob_get_clean();
          try {
              $v2Html = FormLayout::injectSubpages($v2Html, (array) $layoutV2['controls'], function ($cid, $ctl, $isSub = false) use ($data) {
                  // 子层控件：普通渲染（子表独立语义，不带主表流程/权限上下文）
                  /* 🆔 DM-S6·控件自动 DOM id（颜如栅 2026-09-14）：优先落库 `domId`（设计期分配 ⇒ 跨发布稳定、JS/CSS 选择器不漂移）；无则回落 `name`（既有行为） */
              $ctl['id'] = ((string) ($ctl['domId'] ?? '')) !== '' ? (string) $ctl['domId'] : (string) ($ctl['name'] ?? $cid);
                  return FormControls::render((string) ($ctl['type'] ?? 'text'), $ctl, (string) (($data ?? [])[($ctl['name'] ?? '')] ?? ''));
              }, ['max_depth' => 3, 'depth' => 0, 'chain' => [$code]]);
          } catch (Throwable $e) {
              /* 嵌页填充失败不阻断主体（壳已在，最坏是空壳 + 日志） */
              error_log('form.php injectSubpages failed: ' . $e->getMessage());
          }
          /* 🧹 DM-S6 运行期结构兜底（颜如栅 2026-09-14 · 承"悬挂保存块"P3 根因）
             ═══════════════════════════════════════════════════════════════════════
             ★★ 实测根因：`layout.html` 若 **div 标签失衡**（多出 `</div>`），浏览器解析时会
                **提前闭合 `.biz-main` / `.card` / `<form>`** ⇒ 其后的【提交块】被挤出表单
                ⇒ 现象 = `#tab-main` 里挂着一个 62px 的「保存」div（且**不在 form 内**）。
             ★★ 口径：输出前**丢弃多余的 `</div>`**（按栈配平；缺的**不补**——补多会造空壳）。
                仅作用于 v2 的 html 片段，**不动用户可见内容**，纯粹防结构崩坏。
             */
          if (strpos($v2Html, '</div>') !== false) {
              $v2Html = (function ($h) {
                  $out = ''; $depth = 0; $len = strlen($h); $i = 0;
                  while ($i < $len) {
                      $lt = strpos($h, '<', $i);
                      if ($lt === false) { $out .= substr($h, $i); break; }
                      $out .= substr($h, $i, $lt - $i);
                      $gt = strpos($h, '>', $lt);
                      if ($gt === false) { $out .= substr($h, $lt); break; }
                      $tag = substr($h, $lt, $gt - $lt + 1);
                      $low = strtolower($tag);
                      if (strpos($low, '<div') === 0 && substr($low, -2) !== '/>') {
                          $depth++; $out .= $tag;
                      } elseif ($low === '</div>') {
                          if ($depth > 0) { $depth--; $out .= $tag; }   /* 多余 ⇒ 丢弃 */
                      } else {
                          $out .= $tag;
                      }
                      $i = $gt + 1;
                  }
                  return $out;
              })($v2Html);
          }
          /* 🧮 DM-S6 · 12 分栅格契约（颜如栅 2026-09-14）：打标表单 ⇒ 给行加 `grid12`（启用 12 分栅格）
             未打标 ⇒ 不动（旧行为 = 旧 4 列）⇒ 既有 APP 零影响 */
          if ($__grid12 && strpos($v2Html, 'f-row') !== false) {
              /* ⚠️ 必须把 grid12 并进 **class 属性内部**（首版写成独立属性 ⇒ `class="f-row" grid12=""` ⇒ CSS 不命中，实测踩到） */
              $v2Html = preg_replace('/<div\b([^>]*?)class="([^"]*\bf-row\b[^"]*)"/i', '<div$1class="$2 grid12"', $v2Html);
          }
          echo $v2Html;
          /* 🔒 B-3 M1-b：v2（现行主流）路径下同样输出无审批人告警（单一事实源，见流程段定义） */
          if ($__flowWarnHtml !== '' && !$__flowWarnShown) { $__flowWarnShown = true; echo $__flowWarnHtml; }
          $v2Css = (string) ($layoutV2['css'] ?? '');
          echo $v2Css !== '' ? '<style>' . $v2Css . '</style>' : '';
          /* F5/F6：条件逻辑 rules + FormBridge JS 引擎（script 脚本 Function 包裹执行） */
          $v2Script = (string) ($layoutV2['script'] ?? '');
          /* 🔴 DM-S6-Q5（填无漏 2026-09-13）· 生命周期「挂事件」结构化入口 —— 运行期编译
           * 由来：运行期【本已有】Form.onMount / Form.onResize（下方 P1-8 块），
           *       但设计器侧原先只有整段 JS 文本框 ⇒ 本项把「事件名 → 处理」结构化落 layout.life，
           *       在此按事件名读出处理体，编译为【等价的注册语句】（与既有 Form.onMount 语义一致）。
           * 口径：白名单事件 = mount / resize（与下方已实现的两个钩子【严格对齐】）。
           *       用户手写的 Form.onMount 仍照旧生效（下方 P1-8 块未改动）⇒ 两者共存、不冲突。
           */
          $v2Life = (array) ($layoutV2['life'] ?? []);
          /* 🔴 DM-S6-C1 第 3 步：cid → name 映射（供运行期定位控件 · 见 __busEl 三级回退） */
          $bindNameOf = [];
          foreach ((array) ($layoutV2['controls'] ?? []) as $bcid => $bctl) {
              $bnm = (string) ($bctl['name'] ?? '');
              if ($bnm !== '') { $bindNameOf[(string) $bcid] = $bnm; }
          }
          $lifeMount = '';
          $lifeResize = '';
          /* ══════════════════════════════════════════════════════════════════════════════════
             ✅ DM-S6 · **编译验证规则表**（颜如栅 2026-09-15 · 承老路「是否必填项 + 格式验证」）
             ----------------------------------------------------------------------------------
             ★ 收集每个控件的：`required` + `v_rule`(格式) + `v_pattern`(自定义正则) +
                `v_min`/`v_max`(数值范围) + `v_minlen`/`v_maxlen`(长度) + `v_msg`(自定义提示)
             ★ 输出为 `layoutV2['__valid']` ⇒ 运行期 `VALID_RULES` ⇒ `fdValidateAll()` 即时校验。
             ★ **只收"有约束"的**（全空 ⇒ 不进表）⇒ 零开销、零回归。
             ★ `$v_rule` 白名单化（只认 `FormControls::validRules()` 的键）⇒ 防脏值。
             ══════════════════════════════════════════════════════════════════════════════════ */
          $__validList = [];
          $__ruleKeys = array_keys(FormControls::validRules());
          foreach ((array) ($layoutV2['controls'] ?? []) as $vcid => $vctl) {
              $vnm = (string) ($vctl['name'] ?? '');
              if ($vnm === '') { continue; }
              $vrule = (string) ($vctl['v_rule'] ?? '');
              if (!in_array($vrule, $__ruleKeys, true)) { $vrule = ''; }
              $vpat = $vrule !== '' ? FormControls::rulePattern($vrule, (string) ($vctl['v_pattern'] ?? '')) : '';
              $req = !empty($vctl['required']) ? 1 : 0;
              $row = [
                  'cid' => (string) $vcid, 'name' => $vnm,
                  'label' => (string) ($vctl['label'] ?? $vnm),
                  'required' => $req, 'rule' => $vrule, 'pattern' => $vpat,
                  'min' => (string) ($vctl['v_min'] ?? ''), 'max' => (string) ($vctl['v_max'] ?? ''),
                  'minlen' => (string) ($vctl['v_minlen'] ?? ''), 'maxlen' => (string) ($vctl['v_maxlen'] ?? ''),
                  'msg' => (string) ($vctl['v_msg'] ?? ''),
              ];
              $hasAny = $req || $vrule !== '' || $row['min'] !== '' || $row['max'] !== ''
                     || $row['minlen'] !== '' || $row['maxlen'] !== '';
              if ($hasAny) { $__validList[] = $row; }
          }
          $layoutV2['__valid'] = $__validList;
          $lifeBefore = '';   /* ⚡ 提交前钩子体（可 return false 阻止 —— 颜如栅 2026-09-14） */
          $lifeAfter = '';    /* ⚡ 提交成功后钩子体 */
          /* 🧮 DM-S6 子表第三批（颜如栅 2026-09-14 · 承老路「子表第三批」）· **事件钩子扩展**
             ★ 复用既有 `layout.life` 机制（不造新轮子）：仅**扩展事件白名单**。
             ★ 学自大逻辑「子表编辑器」16 个事件，我方取【核心 6 个】并映射为 `st_*` 事件名：
                `st_sum`（汇总计算后）｜`st_value`（值更新后）｜`st_focusout`（焦点失去后）
                `st_rowadd`（行新增后）｜`st_rowdel`（行删除后）｜`st_dblclick`（单元格双击）
             ★ 编译口径：每个事件编译为 `Form.__lifeSt('事件名', {…上下文…})` 调用 ——
                由前端 `Form.__lifeSt` 统一分发（未注册则静默跳过）⇒ 与既有 mount/resize 语义一致。 */
          $lifeSt = [];
          foreach ($v2Life as $lf) {
              if (!is_array($lf) || (int) ($lf['enabled'] ?? 1) === 0) { continue; }
              $on = (string) ($lf['on'] ?? '');
              $do = trim((string) ($lf['do'] ?? ''));
              if ($do === '') { continue; }
              $js = 'try{' . $do . '}catch(e){console.error("form life ' . addslashes($on) . '",e);}';
              if ($on === 'mount') { $lifeMount .= $js . "\n"; }
              elseif ($on === 'resize') { $lifeResize .= $js . "\n"; }
              /* ⚡ 提交钩子（颜如栅 2026-09-14 · 老路「before、after 等事件」）
                 ⚠️ `before_submit` **必须能阻止提交** ⇒ 与 mount/resize 不同：
                    它是**表达式上下文**（用户写 `return false` 即阻止）⇒ 用 `new Function` **收集返回值**。
                 ⚠️ 修 bug（我自引入）：首版写成 `if(__bs()){…}` —— **`__bs` 这个函数不存在** ⇒
                    运行期抛 `__bs is not defined` ⇒ 被 try/catch 吞 ⇒ **恒放行（拦不住）**。
                    ⇒ 现**直接拼用户代码**（不包任何不存在的守卫函数）。 */
              elseif ($on === 'before_submit') { $lifeBefore .= $do . "\n"; }
              elseif ($on === 'after_submit') { $lifeAfter .= $js . "\n"; }
              elseif (in_array($on, ['st_sum', 'st_value', 'st_focusout', 'st_rowadd', 'st_rowdel', 'st_dblclick'], true)) {
                  $lifeSt[$on] = ($lifeSt[$on] ?? '') . $js . "\n";
              }
          }
          /* 编译为【等价的注册语句】：与用户手写 Form.onMount 并存 ⇒ 用追加函数，不覆盖 */
          $lifeMountJs = $lifeMount !== ''
              ? '(function(){var _p=(typeof Form.onMount==="function")?Form.onMount:null;Form.onMount=function(){if(_p){_p();}' . "\n" . $lifeMount . '};})();' : '';
          $lifeResizeJs = $lifeResize !== ''
              ? '(function(){var _p=(typeof Form.onResize==="function")?Form.onResize:null;Form.onResize=function(){if(_p){_p();}' . "\n" . $lifeResize . '};})();' : '';
          /* ⚡ 提交钩子编译（颜如栅 2026-09-14 · 老路「before、after 等事件」）
             ★ `before_submit`：**必须能阻止提交** ⇒ 用 `new Function(...,"__do", code)` **收集返回值**；
                每条钩子**独立**执行；**任一返回 false ⇒ 整体阻止**（AND 语义）。
             ★ `after_submit`：提交成功后执行（**不影响结果** ⇒ 单条 try/catch）。
             ★ 两者都**与用户手写 `Form.onSubmit` 并存**（`before` 在用户钩子**之前**跑 ⇒ 用户钩子仍可再拦）。 */
          $lifeSubmitJs = '';
          if ($lifeBefore !== '' || $lifeAfter !== '') {
              $lifeSubmitJs =
                  'window.__FORM_LIFE_BEFORE = ' . json_encode($lifeBefore, JSON_UNESCAPED_UNICODE) . ';'
                . 'window.__FORM_LIFE_AFTER = ' . json_encode($lifeAfter, JSON_UNESCAPED_UNICODE) . ';'
                . 'Form.__lifeBefore = function(){'
                . '  var s = window.__FORM_LIFE_BEFORE || ""; if(!s){ return true; }'
                . '  try{ var f = new Function("__do", s); var ok = f(function(){ return true; }); return ok !== false; }'
                . '  catch(e){ console.error("form life before_submit", e); return true; } };'
                . 'Form.__lifeAfter = function(ok){'
                . '  var s = window.__FORM_LIFE_AFTER || ""; if(!s){ return; }'
                . '  try{ var f = new Function("__ok", s); f(ok !== false); }'
                . '  catch(e){ console.error("form life after_submit", e); } };';
          }
          /* 🧮 子表事件钩子注册表（`Form.__lifeSt` 由运行时在对应时机调用；未配置则空对象 ⇒ 零开销） */
          $lifeStJs = 'window.__FORM_LIFE_ST = ' . json_encode($lifeSt, JSON_UNESCAPED_UNICODE) . ';'
              . 'Form.__lifeSt = Form.__lifeSt || function(ev, ctx){ try{ var s = window.__FORM_LIFE_ST && window.__FORM_LIFE_ST[ev];'
              . ' if(!s){ return true; } var f = new Function("ctx", s); return f(ctx); }catch(e){ console.error("form life "+ev, e); return true; } };';
          echo '<script>
var FORM_RULES = ' . json_encode($layoutV2['rules'], JSON_UNESCAPED_UNICODE) . ';var BUS_SEED_INIT = ' . json_encode((array) ($layoutV2['bus'] ?? []), JSON_UNESCAPED_UNICODE) . ';
var BIND_SEED_INIT = ' . json_encode((array) ($layoutV2['bind'] ?? []), JSON_UNESCAPED_UNICODE) . ';
/* ⚡ DM-S6 · **控件事件表**（颜如栅 2026-09-14 · 承老路「我想给控件写个事件，比如文本框的 input 事件」）
   ★ 来源：`layout.events = [ {cid, on, do, enabled} ]`（设计器「控件事件」区配置）
   ★ 白名单**与设计器 `CTL_EVENTS` 及 `FormLayout::normalize` 三处一致**（承 #981/#999 教训：漏一处 ⇒ 静默丢弃）。
   ★ 触发时机：**控件渲染完成后**逐个绑定（见下方 `fdBindCtlEvents`）。 */
var EVENTS_INIT = ' . json_encode((array) ($layoutV2['events'] ?? []), JSON_UNESCAPED_UNICODE) . ';
/* ✅ DM-S6 · **验证规则表**（颜如栅 2026-09-15 · 承老路「是否必填项 + 格式验证」）
   ★ 由服务端 `FormControls::validRules()` 编译而来 ⇒ **单一事实源**（与设计器下拉同表）。
   ★ 每条 = `{ cid, name, label, required, rule, pattern, min, max, minlen, maxlen, msg }`。 */
var VALID_RULES = ' . json_encode((array) ($layoutV2['__valid'] ?? []), JSON_UNESCAPED_UNICODE) . ';
var BIND_NAMEOF_INIT = ' . json_encode($bindNameOf, JSON_UNESCAPED_UNICODE) . ';
function fdEval(op,a,e){
  switch(op){
    case "eq": return String(a)===String(e);
    case "neq": return String(a)!==String(e);
    case "contains": return String(a).indexOf(String(e))>=0;
    case "empty": return String(a==null?"":a).trim()==="";
    case "not_empty": return String(a==null?"":a).trim()!=="";
    case "gt": return parseFloat(a)>parseFloat(e);
    case "lt": return parseFloat(a)<parseFloat(e);
  } return false;
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   ⚡ DM-S6 · **控件事件绑定器 + 按钮点击执行器**（颜如栅 2026-09-14 · 老路选 (d) 都做）
   --------------------------------------------------------------------------------------
   ★ ① `fdBindCtlEvents()` —— 遍历 `EVENTS_INIT`，给每个 `cid` 对应控件绑 `addEventListener(on, …)`；
        · 控件定位：**优先 `domId`（`id`）**，回落 `cid`（`data-cid`）—— 与「参数用字段名」口径一致；
        · 事件名白名单：`input/change/blur/focus/click/dblclick/keydown/keyup/enter/mouseenter/mouseleave`；
        · `enter` 是**合成事件**（keydown + Enter 键）⇒ 转成 `keydown` 绑、命中 Enter 才执行；
        · 执行用户代码：`new Function("Form","fdApplyRules","$el", 用户代码)` ⇒ **`$el` 供拿到当前元素**；
        · **单条 try/catch** ⇒ 一条错不影响其他（且 `console.error` 可见）。
   ★ ② 按钮控件（`FormControls` 的 `case button` 渲染出的 `.fd-btn-run`）：
        · `btn_action=script` ⇒ **等事件**（由 ⚡ 事件配置里配 `click` 触发）—— 也支持 `btn_script` 直接写
        · `btn_action=submit` ⇒ 提交所属 `<form>` ｜ `reset` ⇒ 重置 ｜ `none` ⇒ 无动作
   ⚠️ 纪律：本块位于 **PHP 单引号字符串内** ⇒ **注释正文禁用单引号**（否则提前结束 PHP 串 ⇒ Parse error）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
/* ══════════════════════════════════════════════════════════════════════════════════════
   ✅ DM-S6 · **前端即时校验器**（颜如栅 2026-09-15 · 承老路「文本数字输入验证，是否必填项。以及格式验证」）
   --------------------------------------------------------------------------------------
   ★ 两级：
       ① **即时**（`input`/`blur`）⇒ 该字段出错立刻标红 + 提示（不等提交）
       ② **提交前**（`fdValidateAll()`）⇒ 全表扫一遍，**任一不过 ⇒ 阻止提交 + 聚焦第一个错字段**
   ★ 规则来源：`VALID_RULES`（服务端编译 · 单一事实源）
   ★ 提示方式：字段下方红字（**不弹窗、不打断** —— 符合"随手填"体验）；同时字段加 `.fd-invalid`（红框）
   ★ **必填**判据：`value.trim() === 空`（与**服务端同口径** ⇒ 不出现"前端过、服务端拦"）
   ★ **服务端仍兜底**（`form.php` 提交路径的 required 校验 **未动**）⇒ 双保险（前端体验 + 服务端安全）
   ══════════════════════════════════════════════════════════════════════════════════════ */
function fdFindEl(r){
  var byId = document.getElementById(r.name);
  if(byId){ return byId; }
  var sel = "[data-cid=\\"" + r.cid + "\\"] input, [data-cid=\\"" + r.cid + "\\"] select, [data-cid=\\"" + r.cid + "\\"] textarea";
  return document.querySelector(sel);
}
function fdValidateOne(r){
  var el = fdFindEl(r);
  if(!el || el.disabled){ return true; }
  var v = String(el.value == null ? "" : el.value).trim();
  var msg = "";
  /* ① 必填 */
  if(r.required && v === ""){
    msg = r.msg || (r.label + " 为必填");
  }
  /* ② 有值时再做格式/范围校验（空值不报格式错 —— 与 HTML 原生行为一致） */
  else if(v !== ""){
    if(r.pattern){
      var re = null;
      try{ re = new RegExp(r.pattern); }catch(e){ re = null; }
      if(re && !re.test(v)){ msg = r.msg || (r.label + " 格式不正确"); }
    }
    if(msg === "" && (r.min !== "" || r.max !== "")){
      var n = parseFloat(v);
      if(!isNaN(n)){
        if(r.min !== "" && n < parseFloat(r.min)){ msg = r.msg || (r.label + " 不能小于 " + r.min); }
        else if(r.max !== "" && n > parseFloat(r.max)){ msg = r.msg || (r.label + " 不能大于 " + r.max); }
      }
    }
    if(msg === "" && (r.minlen !== "" || r.maxlen !== "")){
      var len = v.length;
      if(r.minlen !== "" && len < parseInt(r.minlen, 10)){ msg = r.msg || (r.label + " 至少 " + r.minlen + " 个字符"); }
      else if(r.maxlen !== "" && len > parseInt(r.maxlen, 10)){ msg = r.msg || (r.label + " 最多 " + r.maxlen + " 个字符"); }
    }
  }
  /* ③ 呈现（字段包裹层上加 class + 红字提示；**不新增无关 DOM 结构** —— 提示用 data 标记复用） */
  var wrap = el.closest(".field") || el.parentElement;
  if(msg){
    el.style.borderColor = "var(--red-2)";
    el.style.boxShadow = "0 0 0 2px rgba(226,75,74,.15)";
    if(wrap){
      wrap.classList.add("fd-invalid");
      var tip = wrap.querySelector(".fd-vtip");
      if(!tip){ tip = document.createElement("div"); tip.className = "fd-vtip"; wrap.appendChild(tip); }
      tip.textContent = "⚠ " + msg;
    }
    el.title = msg;
    return false;
  }
  el.style.borderColor = "";
  el.style.boxShadow = "";
  el.title = "";
  if(wrap){
    wrap.classList.remove("fd-invalid");
    var t2 = wrap.querySelector(".fd-vtip");
    if(t2){ t2.textContent = ""; }
  }
  return true;
}
/** 提交前全表校验：全部通过 ⇒ true；否则聚焦第一个错字段并提示 */
function fdValidateAll(){
  var list = VALID_RULES || [];
  var firstBad = null;
  list.forEach(function(r){
    var ok = fdValidateOne(r);
    if(!ok && !firstBad){ firstBad = r; }
  });
  if(firstBad){
    var el = fdFindEl(firstBad);
    if(el){
      try{ el.focus(); el.scrollIntoView({block: "center", behavior: "smooth"}); }catch(e){}
    }
    return false;
  }
  return true;
}
function fdBindCtlEvents(){  var EV_OK = ["input","change","blur","focus","click","dblclick","keydown","keyup","enter","mouseenter","mouseleave","ready"];
  (EVENTS_INIT || []).forEach(function(e){
    if(!e || e.enabled === 0){ return; }
    var on = String(e.on || "");
    if(EV_OK.indexOf(on) < 0){ return; }
    var el = document.getElementById(e.cid) || document.querySelector("[data-cid=\"" + e.cid + "\"]");
    if(!el){ return; }
    var code = String(e["do"] || "");
    if(code.trim() === ""){ return; }
    var fire = function(ev){
      try{ new Function("Form","fdApplyRules","$el","$ev", code)(window.Form, window.fdApplyRules, el, ev || null); }
      catch(err){ if(window.console) console.error("控件事件 " + on + "(" + e.cid + ")", err); }
    };
    /* 🫧 冒泡控制（颜如栅 2026-09-14 · 承老路问「是否过滤冒泡什么的」）
       self   = 仅目标元素自身（默认 · 防"点容器里任何子元素都触发"）
       bubble = 含冒泡（旧行为）
       stop   = 触发后阻止冒泡 */
    var mode = String(e.bubble || "self");
    /* ⚡ `ready`（颜如栅 2026-09-14 · 老路「还有 ready 等事件」）—— **控件就绪**：
       语义 = 该控件渲染完成 ⇒ **绑定时刻立即执行一次**（不是 DOM 事件 ⇒ 不入 addEventListener）。 */
    if(on === "ready"){
      try{ new Function("Form","fdApplyRules","$el","$ev", code)(window.Form, window.fdApplyRules, el, null); }
      catch(err){ if(window.console) console.error("控件 ready(" + e.cid + ")", err); }
      return;
    }
    var handler = function(ev){
      if(mode === "self" && ev && ev.target !== el){ return; }
      fire(ev);
      if(mode === "stop" && ev && ev.stopPropagation){ ev.stopPropagation(); }
    };
    if(on === "enter"){
      el.addEventListener("keydown", function(ev){ if(ev.key === "Enter"){ handler(ev); } });
    } else {
      el.addEventListener(on, handler);
    }
  });
  /* ② 按钮控件：非 script 的动作在此绑定（script 走上面的 ⚡ 事件配置） */
  Array.prototype.forEach.call(document.querySelectorAll(".fd-btn-run[data-btn-act]"), function(btn){
    var act = btn.getAttribute("data-btn-act") || "script";
    if(act === "submit"){
      btn.addEventListener("click", function(){ var f = btn.closest("form"); if(f){ f.submit(); } });
    } else if(act === "reset"){
      btn.addEventListener("click", function(){ var f = btn.closest("form"); if(f){ f.reset(); } });
    }
  });
}
function fdApplyRules(){  FORM_RULES.forEach(function(r){
    var wf=document.getElementById(r.when.field), tf=document.getElementById(r.then.target);
    if(!wf||!tf) return;
    var hit=fdEval(r.when.op, wf.value, r.when.value);
    var cell=tf.closest(".f-ctl-cell")||tf;
    if(r.then.action==="show"){ cell.style.display=hit?"":"none"; }
    else if(r.then.action==="hide"){ cell.style.display=hit?"none":""; }
    else if(r.then.action==="required"){ tf.required=!!hit; }
    else if(r.then.action==="readonly"){ tf.readOnly=!!hit; }
    else if(r.then.action==="disabled"){ tf.disabled=!!hit; }
    else if(r.then.action==="set_value"){ if(hit){ tf.value=r.then.value||""; tf.dispatchEvent(new Event("change")); } }
    else if(r.then.action==="clear_value"){ if(hit){ tf.value=""; tf.dispatchEvent(new Event("change")); } }
  });
}
var Form = {
  get:function(id){var el=document.getElementById(id);return el?el.value:"";},
  set:function(id,v){var el=document.getElementById(id);if(el){el.value=v;el.dispatchEvent(new Event("change"));}},
  onChange:function(id,fn){var el=document.getElementById(id);if(el)el.addEventListener("change",fn);},
  show:function(id){var el=document.getElementById(id);var c=el&&el.closest(".f-ctl-cell");if(c)c.style.display="";},
  hide:function(id){var el=document.getElementById(id);var c=el&&el.closest(".f-ctl-cell");if(c)c.style.display="none";},
  required:function(id,b){var el=document.getElementById(id);if(el)el.required=!!b;},
  readonly:function(id,b){var el=document.getElementById(id);if(el)el.readOnly=!!b;},
  values:function(){var o={};document.querySelectorAll("input,select,textarea").forEach(function(el){if(el.name)o[el.name]=el.value;});return o;},
  onSubmit:null,
  /* ⚡ DM-S6 · 提交钩子链（颜如栅 2026-09-14 · 老路「before、after 等事件」）
     执行顺序：**结构化 before_submit**（可拦）→ **用户手写 Form.onSubmit**（可拦）⇒ 任一 false 即阻止。
     `after_submit` 由调用方在提交成功后触发（见 `fdSubmitRun`）。 */
  submit:function(){
    if(typeof Form.__lifeBefore === "function"){ if(Form.__lifeBefore() === false){ return false; } }
    return Form.onSubmit ? Form.onSubmit() : true;
  }
};
/* 🔴 DM-S6-C1 第 2 步（填无漏 2026-09-13）· 共享数据总线（统一命名空间）
 * ---------------------------------------------------------------------------
 * 由来：4 个数据流原语（rules / data_source / FormVars / Form API）各自为政，
 *       缺「一个具名共享变量可被多组件读写」的统一层 ⇒ 本块补上。
 * 口径（零 DDL · 数据源 = layout.bus）：
 *   · `BUS_SEED` = 由 PHP 从 layout.bus 编译出的初值表（{变量名:默认值}）
 *   · `Form.bus` = 统一读写口：
 *       Form.bus.get(名)  → 读当前值
 *       Form.bus.set(名,值) → 写值 + 通知所有订阅者（写一处 ⇒ 多组件响应）
 *       Form.bus.on(名,fn)  → 订阅（返回取消函数）
 *   ⇒ ★ 与既有原语【并存不替代】：rules 照旧按控件名联动；bus 供"无控件承载的中间量"。
 *   ⇒ ★ 与 Q5 的 life 协作：挂载后事件可调用 Form.bus.set 触发全链。 */
var BUS_SEED = BUS_SEED_INIT;
var __busStore = {};
var __busSubs = {};
(function(){
  Object.keys(BUS_SEED || {}).forEach(function(k){ __busStore[k] = (BUS_SEED[k] && typeof BUS_SEED[k]==="object") ? BUS_SEED[k].def : BUS_SEED[k]; });
})();
function __busNotify(name){
  var arr = __busSubs[name] || [];
  for (var i=0;i<arr.length;i++){ try{ arr[i](__busStore[name], name); }catch(e){ console.error("bus sub",name,e); } }
}
Form.bus = {
  keys:function(){ return Object.keys(__busStore); },
  get:function(name){ return __busStore[name]; },
  set:function(name,v){
    if (name===undefined || name===null || name==="") return;
    var old = __busStore[name];
    __busStore[name] = v;
    if (old !== v) __busNotify(String(name));
  },
  on:function(name,fn){
    if (typeof fn!=="function") return function(){};
    var k = String(name);
    (__busSubs[k] = __busSubs[k] || []).push(fn);
    return function(){ var a=__busSubs[k]||[]; var i=a.indexOf(fn); if(i>=0) a.splice(i,1); };
  },
  all:function(){ return Object.assign({}, __busStore); }
};
/* 🔴 DM-S6-C1 第 3 步（填无漏 2026-09-13）· 跨组件监听（写触发读 · 双向绑定）
 * ---------------------------------------------------------------------------
 * 由来：第 2 步已有 `Form.bus`（统一命名空间）+ `on`（订阅）；本步补【组件 ↔ 变量】的
 *       【声明式双向绑定】⇒ 用户不必写脚本即可"写一处 ⇒ 多组件响应"。
 * 口径（零 DDL · 数据源 = layout.bind）：
 *   `layout.bind = [ { "var":"busVar", "control":"<控件 id>", "mode":"two"|"in"|"out" } ]`
 *     · mode = "two"（默认）双向：控件 change ⇒ 写变量；变量变 ⇒ 回写控件
 *     · mode = "in"  单向入：仅 变量变 ⇒ 回写控件（控件只读展示）
 *     · mode = "out" 单向出：仅 控件 change ⇒ 写变量
 *   绑定表由 PHP 从 layout.bind 编译为 BIND_INIT（见下）。
 *   ⇒ ★ 与既有原语【并存】：`layout.rules` 管"条件显隐/必填"；`Form.bus` 管"共享量"；
 *      本绑定表是"变量 ↔ 控件"的搬运工（**不替代二者**）。
 *   ⇒ ★ 防回环：回写控件时置 __busSuppress 标志 ⇒ 控件 change 不再回写变量（避免无限循环）。
 */
var BIND_INIT = BIND_SEED_INIT;
var __busSuppress = {};
/* 🔴 DM-S6-C1 第 3 步（填无漏 2026-09-13）· 控件定位口径（★ 本席实测挖出的坑）
 * ---------------------------------------------------------------------------
 * 坑：`layout.bind` 里的 `control` 是【控件 cid】（如 `c_r9r2r6`），
 *     但渲染出的 DOM **id 未必等于 cid** —— 实测：
 *       · 控件【有 name】⇒ 渲染 id = **name**（如 `bus_a`）
 *       · 控件【无 name】⇒ 渲染 id = **cid**（如 `c_x0t02s`）
 *     ⇒ 若只用 `getElementById(cid)` ⇒ **有 name 的控件全部定位失败**（本席实测 found.a=false）
 * 口径：**三级回退定位**（按优先级）——
 *   ① `getElementById(control)`（cid 命中情形）
 *   ② `getElementById(NAME_OF[control])`（name 命中情形；NAME_OF 由 PHP 编译 cid→name 映射）
 *   ③ 以 `data-cid` / `data-ctl` 属性兜底查询
 * ⇒ ★ 这是"三处对齐"纪律的又一应用：**设计器存的是 cid，运行期 DOM 用的是 name**
 *    ⇒ **两侧口径必须显式对齐**（本步即该对齐的实现）。
 */
var BIND_NAME_OF = BIND_NAMEOF_INIT;
function __busEl(control){
  if (!control) return null;
  var el = document.getElementById(control);
  if (el) return el;
  var nm = (BIND_NAME_OF || {})[control];
  if (nm) { el = document.getElementById(nm); if (el) return el; }
  try{
    el = document.querySelector("[data-cid=\"" + control + "\"]") || document.querySelector("[data-ctl=\"" + control + "\"]");
    if (el) return el;
  }catch(e){}
  return null;
}
function __busApplyBindings(){
  (BIND_INIT || []).forEach(function(b){
    if (!b || !b["var"] || !b.control) return;
    var el = __busEl(b.control);
    if (!el) return;
    var mode = b.mode || "two";
    /* ① 变量 ⇒ 控件（in / two） */
    if (mode === "in" || mode === "two") {
      Form.bus.on(b["var"], function(v){
        if (el.value === String(v == null ? "" : v)) return;
        __busSuppress[b.control] = 1;
        el.value = (v == null ? "" : String(v));
        el.dispatchEvent(new Event("change"));
        __busSuppress[b.control] = 0;
      });
      /* 初值：变量 → 控件（挂载即对齐） */
      var iv = Form.bus.get(b["var"]);
      if (iv !== undefined && iv !== null && String(iv) !== "" && el.value === "") {
        __busSuppress[b.control] = 1;
        el.value = String(iv);
        __busSuppress[b.control] = 0;
      }
    }
    /* ② 控件 ⇒ 变量（out / two） */
    if (mode === "out" || mode === "two") {
      el.addEventListener("change", function(){
        if (__busSuppress[b.control]) return;   /* 防回环 */
        Form.bus.set(b["var"], el.value);
      });
      el.addEventListener("input", function(){
        if (__busSuppress[b.control]) return;   /* 防回环 */
        Form.bus.set(b["var"], el.value);
      });
    }
  });
}

function fdSubmit(){
  /* ⚠️ 提交前自动风险预判（2026-08-18 体验迭代）：约束类 block 自动拦截，warn 提示可继续 */
  var __faPrecheck = (window.__faPrecheck !== undefined) ? window.__faPrecheck : true;
  if (__faPrecheck) {
    var data={};
    document.querySelectorAll("#form [name]").forEach(function(el){
      if(!el.name||el.type==="hidden"||el.type==="file"||el.type==="submit") return;
      var v=(el.value||"").trim();
      if(v!=="") data[el.name]=v;
    });
    if (Object.keys(data).length > 0) {
      window.__faPrecheck = false;
      aiStatus("⚠️ 提交前风险预判…");
      fetch("/api/assist/risk_assess",{method:"POST",headers:{"Content-Type":"application/json"},
        body:JSON.stringify({form_code:window.SE_FORM_CODE||FORM_CODE, data:data})})
        .then(function(r){return r.json();}).then(function(j){
          window.__faPrecheck = true;
          if(j.ok && (j.verdict==="block")){
            var reasons=(j.reasons||[]).join("<br>")||"存在拦截级风险";
            aiModal("🚫 提交被拦截（AI 风险预判）", "<div style=\"font-size:12.5px;color:#C0392B;line-height:1.8\">"+reasons+"</div><div style=\"margin-top:8px;font-size:11.5px;color:var(--sub)\">请修正后重新提交。若确需强行提交请点「风险预判」确认原因。</div>", "知道了", function(){ document.getElementById("ai-modal").remove(); });
            aiStatus("🚫 提交被拦截：存在约束级风险");
            return;
          }
          if(j.ok && j.verdict==="warn"){
            aiModal("⚠️ 提交提示（AI 风险预判）", "<div style=\"font-size:12.5px;color:#B8860B;line-height:1.8\">"+(j.reasons||[]).join("<br>")+"</div><div style=\"margin-top:8px;font-size:11.5px;color:var(--sub)\">是否继续提交？</div>", "继续提交", function(){
              document.getElementById("ai-modal").remove();
              document.getElementById("form").submit();
            });
            return;
          }
          document.getElementById("form").submit();
        }).catch(function(){
          window.__faPrecheck = true;
          document.getElementById("form").submit();
        });
      return false;
    }
  }
  /* ✅ DM-S6 · **提交前全表校验**（颜如栅 2026-09-15 · 老路「是否必填项 + 格式验证」）
     ★ 位置：**在 `Form.submit()`（含 before_submit + 用户 onSubmit）之前** ⇒ 保证"格式不过"时不触发用户钩子。
     ★ 不通过 ⇒ 直接返回 false（阻止提交）+ 聚焦第一个错字段。 */
  if(typeof fdValidateAll === "function" && fdValidateAll() === false){ return false; }
  /* ⚡ 提交钩子（颜如栅 2026-09-14）：`Form.submit()` 内已含 before_submit + 用户 onSubmit（可拦）；
     返回 true 时**放行**并把 `after_submit` 挂到"提交真正发起后"（用 setTimeout 0 ⇒ 不阻塞提交）。 */
  var __ok = (Form.submit() !== false);
  if(__ok && typeof Form.__lifeAfter === "function"){
    try{ setTimeout(function(){ Form.__lifeAfter(true); }, 0); }catch(e){}
  }
  return __ok ? true : false;
}
document.querySelectorAll("#form input,#form select,#form textarea").forEach(function(el){el.addEventListener("change",fdApplyRules);});
fdApplyRules();
' . ($v2Script !== '' ? 'try{new Function("Form","fdApplyRules",' . json_encode($v2Script) . ')(Form,fdApplyRules);}catch(e){console.error("form script",e);}' : '') . '
/* ⚡ DM-S6 · **控件事件绑定**（颜如栅 2026-09-14 · 老路选 (d)）
   ★ 位置：**在用户脚本之后**（用户脚本可先定义辅助函数，事件处理里要用）
   ★ 走 `$el` 拿当前元素；`Form` / `fdApplyRules` 由闭包传入 ⇒ 与脚本同一套 API 口径。 */
try{ fdBindCtlEvents(); }catch(e){ if(window.console) console.error("ctl events", e); }
/* ✅ DM-S6 · **即时校验绑定**（颜如栅 2026-09-15 · 老路「是否必填项 + 格式验证」）
   ★ `input`/`blur`/`change` ⇒ 该字段立刻校验；**只在"已填过或失焦过"时提示**（避免刚进页面就一片红）。
   ★ 提交拦截：见 `fdSubmitRun`（`Form.submit()` 之后、真正提交之前）。 */
try{
  (VALID_RULES || []).forEach(function(r){
    var el = fdFindEl(r);
    if(!el){ return; }
    var touch = function(){ r.__touched = 1; fdValidateOne(r); };
    el.addEventListener("input", function(){ if(r.__touched){ fdValidateOne(r); } });
    el.addEventListener("blur", touch);
    el.addEventListener("change", function(){ if(r.__touched){ fdValidateOne(r); } });
  });
}catch(e){ if(window.console) console.error("validate bind", e); }
/* 🪝 P1-8 生命周期钩子：挂载后 onMount / 尺寸变化 onResize（脚本里定义 Form.onMount/Form.onResize 即生效） */
/* 🔴 DM-S6-Q5（填无漏 2026-09-13）· 结构化入口编译体：设计器「挂事件」所配的处理，注册进 Form.onMount/onResize */
' . $lifeMountJs . '
' . $lifeResizeJs . '
' . $lifeStJs . '
/* ⚡ DM-S6 · **提交钩子注册**（颜如栅 2026-09-14 · 老路「before、after 等事件」）
   ★ `before_submit` 由 `Form.submit()` 在用户 `Form.onSubmit` **之前**调用（可 return false 阻止）
   ★ `after_submit` 在提交真正发起后触发（见 `fdSubmitRun`）
   ★ 未配置 ⇒ `$lifeSubmitJs` 为空串 ⇒ **零开销、零回归** */
' . $lifeSubmitJs . '
if(typeof Form.onMount==="function"){ try{ Form.onMount(); }catch(e){ console.error("form onMount",e); } }
/* 🔴 DM-S6-C1 第 3 步：跨组件绑定生效（在 onMount 之后 ⇒ 保证 life 里写的变量已就位） */
try{ if(typeof __busApplyBindings==="function") __busApplyBindings(); }catch(e){ console.error("bus bind",e); }
window.addEventListener("resize", function(){ if(typeof Form.onResize==="function"){ try{ Form.onResize(); }catch(e){} } });
</script>';
      else: ?>
      <?php $si2 = 0; foreach ($layout as $sec):
          $subSecs = (array) ($sec['subs'] ?? []);
          $secFields = array_values(array_filter($fields, function ($f) use ($sec) { return in_array($f['field'], (array) ($sec['fields'] ?? []), true); }));
          if (!$subSecs && !$secFields) { continue; }
          if (!Perm::sectionVisible($entity, (string) ($sec['title'] ?? ''), $user)) { continue; }
      ?>
      <div class="biz-sec<?= $si2 === 0 ? ' active' : '' ?>" data-i="<?= $si2 ?>" data-title="<?= je((string) ($sec['title'] ?? '')) ?>" data-nfields="<?= count($secFields) + count((array) $subSecs) ?>">
        <?php /* ✅ DM-S6-分区外框（颜如栅 2026-09-14）：标题留空 ⇒ 不渲染分区标题条（= 无外框）；有标题则原样 */ ?>
        <?php if (trim((string) ($sec['title'] ?? '')) !== ''): ?>
        <div style="font-size:12px;font-weight:500;color:var(--brand2);margin-bottom:8px">▍<?= je((string) $sec['title']) ?></div>
        <?php endif; ?>
        <?php $si2++; ?>
        <?php foreach ($subSecs as $sb):
            $sd = $subMap[(string) ($sb['key'] ?? '')] ?? null;
            if (!$sd) { continue; }
            $stKey = (string) $sd['key'];
            $stRows = $editRec ? (array) (($editRec['data']['_subs'][$stKey] ?? []) ?: []) : [];
            if (!$stRows) { $stRows = [[]]; }
            $stPg = (int) ($sd['page_size'] ?? 0);
            $stSumPos = (string) ($sd['sum_pos'] ?? 'bottom');
            $stSumCols = [];
            foreach ((array) ($sd['cols'] ?? []) as $c) { if (!empty($c['sum'])) { $stSumCols[] = (string) ($c['field'] ?? ''); } }
            $stMaxRows = max(0, (int) ($sd['max_rows'] ?? 500));
            $stW = max(0, (int) ($sd['row_height'] ?? 0));
            /* 列清单（子表导入用：data-cols JSON，SmartEntry） */
            $stColsJson = json_encode(array_values(array_map(fn ($c) => ['name' => (string) ($c['field'] ?? ''), 'label' => (string) ($c['label'] ?? ($c['field'] ?? ''))], (array) ($sd['cols'] ?? []))), JSON_UNESCAPED_UNICODE);
        ?>
        <div class="subcard" data-sub="<?= je($stKey) ?>" data-cols="<?= je($stColsJson) ?>"<?php if ($stPg > 0): ?> data-pg-size="<?= $stPg ?>"<?php endif; ?><?php if ($stSumCols): ?> data-sums="<?= je(implode(',', $stSumCols)) ?>"<?php endif; ?><?php if ($stSumPos !== 'bottom'): ?> data-sum-pos="<?= je($stSumPos) ?>"<?php endif; ?><?php if ($stMaxRows > 0): ?> data-max-rows="<?= $stMaxRows ?>"<?php endif; ?>>
          <div class="sub-head">📋 <?= je((string) ($sd['name'] ?? '明细')) ?><span class="sub-tip">可添加多行 · 行内自动计算<?php $stMh = (int) ($sd['max_height'] ?? 0); if ($stMh > 0): ?> · 超高滚动<?php endif; ?><?php if ($stPg > 0): ?> · 每页 <?= $stPg ?> 行<?php endif; ?><?php if ($stSumPos === 'top'): ?> · 汇总置顶<?php elseif ($stSumPos === 'page'): ?> · 每页小计<?php endif; ?></span></div>
          <div class="sub-wrap<?= $stMh > 0 ? ' sub-scroll' : '' ?>"<?php if ($stMh > 0): ?> style="max-height:<?= $stMh ?>px"<?php endif; ?>>
          <table class="subtable">
            <thead><tr>
              <th class="st-no">#</th>
              <?php foreach ((array) ($sd['cols'] ?? []) as $c): ?>
                <th style="min-width:<?= (int) ($c['width'] ?? 140) ?>px"><?= je((string) ($c['label'] ?? '')) ?><?= !empty($c['required']) ? ' <b style="color:var(--red-2)">*</b>' : '' ?></th>
              <?php endforeach; ?>
              <th class="st-op">操作</th>
            </tr></thead>
            <?php if ($stSumPos === 'top' && $stSumCols): ?>
            <tr class="st-sumrow-top" style="background:#FAEEDA;font-size:12px;color:var(--amber);font-weight:500">
              <td class="st-no"></td>
              <?php foreach ((array) ($sd['cols'] ?? []) as $c): $fk2 = (string) ($c['field'] ?? ''); ?>
                <?php if ($fk2 !== '' && !empty($c['sum'])): ?><td><b class="st-sum st-sum-top" data-sum="<?= je($fk2) ?>">0</b></td><?php else: ?><td></td><?php endif; ?>
              <?php endforeach; ?>
              <td class="st-op"></td>
            </tr>
            <?php endif; ?>
            <tbody class="st-body" data-sub="<?= je($stKey) ?>">
              <?php foreach ($stRows as $ri => $row): ?>
                <?= $subRowHtml($sd, $ri, is_array($row) ? $row : []) ?>
              <?php endforeach; ?>
            </tbody>
            <tfoot class="st-foot"><tr>
              <td colspan="<?= count((array) ($sd['cols'] ?? [])) + 1 ?>" style="padding:8px 10px">
                <button type="button" class="st-add" onclick="addRow(this)">＋ 添加行</button>
                <?= SmartEntry::renderSubImport() ?>
                <span class="st-sums">
                <?php foreach ((array) ($sd['cols'] ?? []) as $c): if (!empty($c['sum'])): ?>
                  <span><?= je((string) ($c['label'] ?? '')) ?>：<b class="st-sum" data-sum="<?= je((string) ($c['field'] ?? '')) ?>">0</b></span>
                <?php endif; endforeach; ?>
                </span>
              </td>
            </tr></tfoot>
          </table>
          </div>
          <?php if ($stPg > 0): $stTot = count($stRows); $stPages = max(1, (int) ceil($stTot / max(1, $stPg))); ?>
          <div class="st-pagebar">
            <button type="button" class="st-pg-btn st-pg-prev" onclick="stPage(this,-1)"<?= $stPages <= 1 ? ' disabled' : '' ?>>‹ 上一页</button>
            <span class="st-pg-info">第 <b class="st-pg-cur">1</b> / <b class="st-pg-tot"><?= $stPages ?></b> 页 · 共 <b class="st-pg-rows"><?= $stTot ?></b> 行</span>
            <button type="button" class="st-pg-btn st-pg-next" onclick="stPage(this,1)"<?= $stPages <= 1 ? ' disabled' : '' ?>>下一页 ›</button>
          </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php
        $eqMode = (string) ($sec['cols'] ?? '') === 'eq';
        $fcur = function (array $f) use ($editRec, $entity, $user): array {
            $v = $editRec ? (string) ($editRec['data'][$f['field']] ?? '') : '';
            return [$v, Perm::fieldMode($entity, (string) $f['field'], $user)];
        };
        if ($eqMode) {
            $eqRows = []; $buf = [];
            foreach ($secFields as $f) {
                if (($f['ftype'] ?? '') === 'textarea') {
                    $take = array_splice($buf, 0, 2);
                    $eqRows[] = ['pair', $take, $f];
                } else { $buf[] = $f; }
            }
            while (count($buf) >= 2) { $eqRows[] = ['two', array_splice($buf, 0, 2)]; }
            if ($buf) { $eqRows[] = ['one', $buf]; }
            foreach ($eqRows as $er) {
                if ($er[0] === 'pair') {
                    echo '<div class="eq-row"><div class="eq-left">';
                    foreach ($er[1] as $f) { $fc = $fcur($f); echo $fieldInput($f, $fc[0], $fc[1]); }
                    $fc2 = $fcur($er[2]);
                    echo '</div><div class="eq-right">' . $fieldInput($er[2], $fc2[0], $fc2[1]) . '</div></div>';
                } elseif ($er[0] === 'two') {
                    echo '<div class="eq-two">';
                    foreach ($er[1] as $f) { $fc = $fcur($f); echo $fieldInput($f, $fc[0], $fc[1]); }
                    echo '</div>';
                } else {
                    $fc = $fcur($er[1][0]); echo '<div class="eq-one">' . $fieldInput($er[1][0], $fc[0], $fc[1]) . '</div>';
                }
            }
        } else {
            echo '<div class="grid">';
            foreach ($secFields as $f) {
                $fc = $fcur($f);
                echo '<div class="' . ((int) ($sec['cols'] ?? 2) === 1 ? 'full' : '') . '">' . $fieldInput($f, $fc[0], $fc[1]) . '</div>';
            }
            echo '</div>';
        }
        ?>
      </div>
      <?php endforeach; ?>
      <?php endif; ?>
      <div style="margin-top:14px">
        <?php if ($ONT_RO): ?>
          <span style="font-size:11.5px;color:var(--red-2);background:#FDEBE8;border:1px solid #F3D6D0;border-radius:8px;padding:7px 14px;display:inline-block">🔒 只读视图——本表单由指定角色维护（发布配置），你无修改权限</span>
        <?php else: ?>
        <?php if ($editRec): ?><a class="btn gray" href="/form.php?f=<?= je($code) ?>">取消编辑</a><?php endif; ?>
        <?php /* 🪟 DM-S6 · **弹窗/预览态：可录入、不可保存**（颜如栅 2026-09-14 · 承老路
             「预览是**禁止保存**按钮的，但是**控件是可以输入录入数据**。只是不能保存，这样效果就出来了」）
           ★ 口径：**控件保持可输入**（真实体验）；**保存按钮禁用**（不是隐藏 —— 看得见但按不动，
             更能说明"这是预览"）；`title` 说明原因（不静默）。
           ★ 仅 `$DIALOG`（弹窗/预览）态生效 ⇒ **正常录入页不受影响**（零回归）。 */ ?>
        <button class="btn btn-p" type="submit" form="form"
          <?= $DIALOG ? 'disabled title="预览模式：可填写体验，不保存"' : '' ?>
          style="<?= $DIALOG ? 'opacity:.5;cursor:not-allowed;' : '' ?>"><?= je((string) ($form['submit_label'] ?: '保存')) ?></button>
        <?php if ($DIALOG): ?><span style="font-size:11.5px;color:var(--sub);margin-left:8px">🪟 预览模式：可填写体验 · <b>不保存</b></span><?php endif; ?>
        <?php endif; ?>
        <?php /* 🔒 B-3 M1-b：把无审批人告警落在【实测必渲染】的容器内（提交按钮同一行区）—— 原 legacy 位（.biz-foot）实测整块不输出 ⇒ 现行页壳下永不显示；守卫保证只出一次 */ ?>
        <?php if ($__flowWarnHtml !== '' && !$__flowWarnShown): $__flowWarnShown = true; echo $__flowWarnHtml; endif; ?>
      </div>
    </form>
  </div>
  <!-- 🔄 底部：流转过程（审批轨迹 + 批复意见，电子签字替代人工签字）+ 评论入口 -->
  <div class="biz-foot">
    <div class="bf2-t">🔄 流转过程
      <?php if ($editRec): ?>
      <button class="btn" style="margin-left:10px;padding:3px 12px;border:none;border-radius:8px;background:#E1F5EE;color:var(--brand);cursor:pointer;font-size:11px" onclick="aiReview()">🤖 AI 审批助手（风险识别）</button>
      <?php endif; ?>
    </div>
    <div style="font-size:12px;color:var(--sub);display:flex;align-items:center;gap:8px;flex-wrap:wrap">
      <span>📌 状态：<b id="flow-status" style="color:<?= $flowInfo ? ($flowInfo['status'] === 'approved' ? 'var(--brand)' : ($flowInfo['status'] === 'rejected' ? 'var(--red-2)' : 'var(--brand2)')) : 'var(--gray-3)' ?>"><?= $flowInfo ? ($flowInfo['status'] === 'pending' ? '审批中（' . je($flowCurNode) . '）' : ($flowInfo['status'] === 'approved' ? '✅ 已通过' : '❌ 已驳回')) : ($editRec ? '草稿' : '—') ?></b></span>
      <span style="color:#E0E0DC">|</span>
      <span>👤 创建：<?= $editRec ? je((string) $editRec['created_by']) : '—' ?> · <?= $editRec ? je((string) $editRec['created_at']) : '' ?></span>
      <span style="flex:1"></span>
      <?php if ($editRec): ?>
      <a class="op" style="cursor:pointer" onclick="openComments(<?= (int) $editRec['id'] ?>, '<?= je((string) (($editRec['data']['code'] ?? '') ?: ('#' . (int) $editRec['id']))) ?>')">💬 评论（小星星）</a>
      <a class="op" style="cursor:pointer" onclick="window.print()" title="打印（含审批轨迹/印章/二维码）">🖨 打印</a>
      <?php else: ?><span style="font-size:11px;color:var(--warm-gray)">保存后可评论/流转/打印</span><?php endif; ?>
    </div>
    <?php if ($flowNodes): ?>
    <!-- 节点链：当前步骤高亮 -->
    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:10px">
      <?php foreach ($flowNodes as $ni => $n): $isCur = $flowInfo && (int) $n['step'] === (int) $flowInfo['current_step'] && $flowInfo['status'] === 'pending'; ?>
      <span style="padding:3px 12px;border-radius:12px;font-size:11px;background:<?= $isCur ? 'var(--brand2)' : 'var(--cream)' ?>;color:<?= $isCur ? 'var(--white)' : 'var(--gray-4)' ?>"><?= ($ni + 1) ?> <?= je((string) ($n['node_name'] ?? '')) ?></span>
      <?php if ($ni < count($flowNodes) - 1): ?><span style="color:#C9C7BF">→</span><?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($__flowWarnHtml !== '' && !$__flowWarnShown): $__flowWarnShown = true; echo $__flowWarnHtml; endif; ?>
    <?php if ($flowCanApprove): ?>
    <!-- ✅ 审批操作（当前节点审批人） -->
    <div style="margin-top:12px;display:flex;gap:8px;align-items:center;background:#F3F9F3;border:1px solid #BBD8C4;border-radius:10px;padding:10px">
      <span style="font-size:12px;color:#3B6D11;white-space:nowrap">✍️ 你负责「<?= je($flowCurNode) ?>」：</span>
      <input id="flow-comment" placeholder="审批意见（可选）" style="flex:1;min-width:120px;padding:8px 10px;border:1px solid var(--line-2);border-radius:8px;font-size:12px">
      <button onclick="flowAct('approve')" style="padding:8px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px">✅ 通过</button>
      <button onclick="flowAct('reject')" style="padding:8px 18px;background:var(--red-2);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:12px">❌ 驳回</button>
    </div>
    <?php endif; ?>
    <?php if ($flowLogs): ?>
    <!-- 批复历史（时间线 · 电子签字+盖章轨迹） -->
    <div style="margin-top:10px;border-left:2px solid var(--cream-2);padding-left:12px">
      <?php foreach ($flowLogs as $lg):
          $lgSeal = (string) ($lg['seal'] ?? '');
          $lgDate = substr((string) $lg['created_at'], 5, 11);
      ?>
      <div style="font-size:11px;color:var(--sub);margin-bottom:6px;display:flex;align-items:center;gap:8px">
        <div style="flex:1">
          <b><?= je((string) $lg['actor']) ?></b> <span style="color:<?= $lg['action'] === 'approve' ? 'var(--brand)' : 'var(--red-2)' ?>"><?= $lg['action'] === 'approve' ? '✅ 通过' : '❌ 驳回' ?></span>
          <?= je((string) ($lg['node_name'] ?? $lg['role_key'])) ?> · <?= je((string) $lg['created_at']) ?>
          <?php if ((string) $lg['comment'] !== ''): ?><div style="margin-top:2px;background:#F5F3EE;border-radius:6px;padding:5px 9px;color:var(--gray-4)">💬 <?= je((string) $lg['comment']) ?></div><?php endif; ?>
        </div>
        <?php if ($lgSeal !== ''): $sealName = $lgSeal === 'org' ? '鲜锋集团' : (string) $lg['actor']; ?>
        <!-- 电子印章（公章/个人章） -->
        <svg width="64" height="64" viewBox="0 0 64 64" style="flex-shrink:0" xmlns="http://www.w3.org/2000/svg">
          <circle cx="32" cy="32" r="30" fill="rgba(204,34,34,.06)" stroke="#C22" stroke-width="2.2"/>
          <circle cx="32" cy="32" r="24" fill="none" stroke="#C22" stroke-width=".8"/>
          <path d="M32 14 A18 18 0 0 1 50 32" fill="none" stroke="#C22" stroke-width="1.4"/>
          <text x="32" y="36" text-anchor="middle" font-size="9.5" fill="#C22" font-weight="bold"><?= je($lgSeal === 'org' ? '公章' : '个人章') ?></text>
          <text x="32" y="48" text-anchor="middle" font-size="7.5" fill="#C22"><?= je($lgDate) ?></text>
          <text x="32" y="22" text-anchor="middle" font-size="8" fill="#C22"><?= je(mb_strlen($sealName) > 6 ? mb_substr($sealName, 0, 6) : $sealName) ?></text>
        </svg>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($flowCanApprove): ?>
    <!-- 批复栏（当前节点可批 · 电子签字+盖章替代人工签字） -->
    <div style="margin-top:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <?php if ($flowNodeCtl && (string) ($flowNodeCtl['form_code'] ?? '') !== ''): ?>
      <button class="btn" style="background:var(--brand2);color:var(--white);border:none;padding:8px 14px;border-radius:8px;cursor:pointer;font-size:12px" onclick="openNodeForm(<?= (int) ($flowInfo['id'] ?? 0) ?>)">📝 填写节点表单</button>
      <?php endif; ?>
      <textarea id="flow-comment" rows="1" placeholder="批复意见（电子签字）…" style="flex:1;min-width:200px;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12px"></textarea>
      <select id="flow-seal" title="电子盖章" style="padding:8px;border:1px solid var(--line);border-radius:8px;font-size:12px">
        <option value="">无盖章</option>
        <option value="org">🔴 公章</option>
        <option value="person">✍️ 个人章</option>
      </select>
      <button class="btn btn-p" style="background:var(--brand);color:var(--white);border:none;padding:8px 18px;border-radius:8px;cursor:pointer;font-size:12px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'approve')">✅ 通过</button>
      <button class="btn" style="background:#FCEBEB;color:var(--red-2);border:none;padding:8px 18px;border-radius:8px;cursor:pointer;font-size:12px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'reject')">❌ 驳回</button>
    </div>
    <div style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:11px">
      <input id="flow-target" placeholder="加签/转签对象（用户名）" style="padding:6px 8px;border:1px solid var(--line);border-radius:8px;font-size:11px;width:160px">
      <button class="btn" style="background:#F0EFEC;border:none;padding:6px 12px;border-radius:7px;cursor:pointer;font-size:11px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'add_cc')">➕ 加签知会</button>
      <button class="btn" style="background:#F0EFEC;border:none;padding:6px 12px;border-radius:7px;cursor:pointer;font-size:11px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'transfer')">↪ 转签</button>
      <label style="display:inline-flex;align-items:center;gap:4px;background:#F5F3EE;padding:6px 10px;border-radius:7px;cursor:pointer">
        📎 补充证据<input type="file" id="flow-evidence" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx" style="display:none" onchange="uploadEvidence(<?= (int) $flowInfo['id'] ?>)">
      </label>
    </div>
    <?php elseif ($flowInfo && $flowInfo['status'] === 'pending'): ?>
    <div style="font-size:11px;color:var(--sub);margin-top:8px">⏳ 等待 <?= je($flowCurNode) ?> 审批…
      <?php if ((string) ($user['username'] ?? '') === (string) ($flowInfo['created_by'] ?? '') && (int) $flowInfo['current_step'] <= 1): ?>
      <button class="btn" style="background:#FDF3E3;color:#B7791F;border:none;padding:4px 10px;border-radius:7px;cursor:pointer;font-size:11px;margin-left:6px" onclick="flowAct(<?= (int) $flowInfo['id'] ?>,'withdraw')">↩ 撤回</button>
      <?php endif; ?>
    </div>
    <?php elseif ($flowInfo && $flowInfo['status'] === 'rejected'): ?>
    <div style="font-size:11px;color:var(--sub);margin-top:8px">✏️ 已驳回——修改后可重新保存提交</div>
    <?php endif; ?>
  </div>
    </div><!-- /biz-main -->
  </div><!-- /biz -->
    </div><!-- /tab-main -->
    <?php if ($showTabs): foreach ($flowTabs as $tab): if ($tab['type'] !== 'node') { continue; } ?>
    <!-- 节点表单页签容器（JS 拉取渲染，一源四渲） -->
    <div id="tab-<?= je($tab['key']) ?>" style="display:none" data-loaded="0" data-inst="<?= (int) ($flowInfo['id'] ?? 0) ?>" data-node="<?= (int) $tab['node_id'] ?>">
      <div class="card" style="padding:16px">
        <div style="font-size:12px;color:var(--sub);margin-bottom:10px">📋 <?= je($tab['label']) ?><?= $tab['submitted'] ? '（已提交）' : '（待填写）' ?></div>
        <div class="nf-body" style="min-height:120px"></div>
      </div>
    </div>
    <?php endforeach; endif; ?>
</div>
<script>
/* ============ 🔀 F7 流程：批复动作 + 审批视图字段锁定 + Flow API ============ */
/* M4 多页签：切换 主表单 / 节点表单 */
var FLOW_INST_ID = <?= $flowInfo ? (int) $flowInfo['id'] : 0 ?>;
function flowTab(btn){
  document.querySelectorAll('.ftab').forEach(function(t){ t.style.background='transparent'; t.style.color=''; });
  btn.style.background='var(--brand2)'; btn.style.color='var(--white)';
  var key = btn.getAttribute('data-tab');
  var el = document.getElementById('tab-main');
  el.style.display = key === 'main' ? '' : 'none';
  document.querySelectorAll('[id^="tab-node_"]').forEach(function(c){ c.style.display = key === c.id ? '' : 'none'; });
  if (key !== 'main') { loadNodeTab(key); }
}
function loadNodeTab(key){
  var box = document.getElementById(key);
  if (!box) { return; }
  var body = box.querySelector('.nf-body');
  if (box.getAttribute('data-loaded') === '1') { return; }
  var iid = box.getAttribute('data-inst');
  var nodeId = box.getAttribute('data-node');
  body.innerHTML = '<div style="color:var(--sub);padding:20px;text-align:center">⏳ 加载节点表单…</div>';
  fetch('/api/flows/node-form-view?id=' + iid).then(function(r){ return r.json(); }).then(function(j){
    if (!j.ok) { body.innerHTML = '<div style="color:var(--red-2);padding:16px">加载失败：' + esc(j.error || '') + '</div>'; return; }
    // 当前步骤节点才可编辑
    var editable = j.can_edit;
    body.innerHTML = '<div id="nf-' + key + '">' + j.html + '</div>'
      + (editable ? '<div style="margin-top:12px;display:flex;gap:8px;align-items:center"><button class="btn btn-p" style="background:var(--brand);color:var(--white);border:none;padding:8px 18px;border-radius:8px;cursor:pointer;font-size:12px" onclick="submitNodeTab(\'' + key + '\')">💾 提交节点表单</button><span style="font-size:11px;color:var(--sub)">' + esc(j.form_name) + (j.submitted ? ' · 已提交：' + esc(j.submitted_by) : '') + '</span></div>'
      : '<div style="margin-top:8px;font-size:11px;color:var(--sub)">👁 只读视图' + (j.submitted ? ' · 已提交：' + esc(j.submitted_by) + ' ' + esc((j.submitted_at||'').substr(0,16)) : '') + '</div>');
    box.setAttribute('data-loaded', '1');
  }).catch(function(){ body.innerHTML = '<div style="color:var(--red-2);padding:16px">网络错误</div>'; });
}
function submitNodeTab(key){
  var box = document.getElementById(key);
  var iid = box.getAttribute('data-inst');
  var nodeId = box.getAttribute('data-node');
  var fields = {};
  document.querySelectorAll('#nf-' + key + ' .field input, #nf-' + key + ' .field select, #nf-' + key + ' .field textarea').forEach(function(el){
    if (!el.name || el.type === 'hidden' || el.type === 'file') { return; }
    fields[el.name] = el.value;
  });
  fetch('/api/flows/node-form', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({instance_id: parseInt(iid), node_id: parseInt(nodeId), fields: fields})})
    .then(function(r){ return r.json(); }).then(function(j){
      if (j.ok) { toast('✅ 节点表单已提交'); box.setAttribute('data-loaded', '0'); loadNodeTab(key); }
      else { toast(j.error || '提交失败'); }
    }).catch(function(){ toast('网络错误'); });
}
function flowAct(iid, action){
  var comment = document.getElementById('flow-comment') ? document.getElementById('flow-comment').value.trim() : '';
  var seal = document.getElementById('flow-seal') ? document.getElementById('flow-seal').value : '';
  var target = document.getElementById('flow-target') ? document.getElementById('flow-target').value.trim() : '';
  if ((action === 'add_cc' || action === 'transfer') && !target) { toast('请填写对象用户名'); return; }
  if ((action === 'add_cc' || action === 'transfer')) { comment = target; }
  fetch('/api/flows/run', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({id:iid, action:action, comment:comment, seal:seal})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ location.reload(); } else { toast(j.error||'操作失败'); }
    }).catch(function(){ toast('请求失败'); });
}
/* G3 补充证据：上传材料 → 审批日志留痕 */
function uploadEvidence(iid){
  var f = document.getElementById('flow-evidence').files[0];
  if(!f){ return; }
  var fd = new FormData();
  fd.append('instance_id', iid);
  fd.append('file', f);
  fetch('/api/flows/evidence', {method:'POST', body:fd})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ toast('✅ 证据已补充'); location.reload(); } else { toast(j.error||'上传失败'); }
    }).catch(function(){ toast('请求失败'); });
}
/* 审批视图（一源四渲）：pending 时字段只读化——电子签字替代人工签字，模板样式不变 */
var FORM_FLOW_LOCK = <?= $flowInfo && $flowInfo['status'] === 'pending' ? 'true' : 'false' ?>;
if (FORM_FLOW_LOCK) {
  document.querySelectorAll('#form input, #form select, #form textarea, #form button[type=submit]').forEach(function(el){ el.disabled = true; });
}
/* Flow API（JS 流程上下文，供表单脚本/条件逻辑使用） */
var Flow = {
  node: <?= json_encode($flowCurNode, JSON_UNESCAPED_UNICODE) ?>,
  status: <?= json_encode($flowInfo ? $flowInfo['status'] : 'draft') ?>,
  canApprove: <?= $flowCanApprove ? 'true' : 'false' ?>
};
/* G3 节点 JS 脚本：当前节点审批视图执行（复用 FormBridge + Flow API） */
<?php if ($flowNodeScript !== ''): ?>
try { new Function('Form','fdApplyRules','Flow',<?= json_encode($flowNodeScript, JSON_UNESCAPED_UNICODE) ?>)(Form, fdApplyRules, Flow); }
catch(e){ console.error('node script', e); }
<?php endif; ?>
/* ============ F8 标配：智能检索输入框 + 数据源下拉 + 二维码控件 ============ */
function fdEsc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
function fdSmartInit(){
  document.querySelectorAll('.f-smart-wrap input').forEach(function(inp){
    var field = inp.closest('.f-smart-wrap').getAttribute('data-field');
    inp.setAttribute('autocomplete','off');
    var box = document.createElement('div');
    box.className='f-smart-box';
    box.style.cssText='position:absolute;z-index:99;top:100%;left:0;right:0;background:var(--white);border:1px solid var(--cream-2);border-radius:8px;max-height:180px;overflow-y:auto;display:none;box-shadow:0 4px 12px rgba(0,0,0,.08)';
    inp.parentNode.style.position='relative';
    inp.parentNode.appendChild(box);
    function suggest(kw){
      fetch('/api/form/history?code=<?= je($code) ?>&field=' + encodeURIComponent(field))
        .then(function(r){return r.json();}).then(function(j){
          var vals = (j.values||[]).filter(function(v){ return !kw || v.indexOf(kw)>=0; });
          if(!vals.length){ box.style.display='none'; return; }
          box.innerHTML = vals.map(function(v){ return '<div class="f-smart-it" style="padding:6px 10px;font-size:12px;cursor:pointer;border-bottom:1px solid #F5F3EE" data-v="'+fdEsc(v)+'">'+fdEsc(v)+'</div>'; }).join('');
          box.style.display='block';
          box.querySelectorAll('.f-smart-it').forEach(function(it){
            it.addEventListener('mousedown', function(){ inp.value = it.getAttribute('data-v'); box.style.display='none'; });
          });
        }).catch(function(){});
    }
    inp.addEventListener('focus', function(){ suggest(inp.value); });
    inp.addEventListener('input', function(){ suggest(inp.value); });
    inp.addEventListener('blur', function(){ setTimeout(function(){ box.style.display='none'; }, 200); });
  });
  /* 数据源下拉（P1-7：form:表单代号:字段 历史值 / api:<cid>.<epi>@<engine> 契约引用 / dict:字典键 / ont:本体枚举） */
  document.querySelectorAll('.f-ds-wrap select').forEach(function(sel){
    var ds = sel.closest('.f-ds-wrap').getAttribute('data-ds');
    var sc = sel.closest('.f-ds-wrap').getAttribute('data-code');
    var url = '';
    if(ds.indexOf('form:')===0){
      var m = ds.match(/^form:(.+?):(.+)$/);
      if(m) url = '/api/form/history?code=' + encodeURIComponent(m[1]) + '&field=' + encodeURIComponent(m[2]);
    } else if(ds.indexOf('api:')===0){
      /* S1 收口 2026-10-08：api:<contract_id>.<ep_index>@<engine> 走契约白名单代理（禁裸 URL）；
         兼容：仍带 http 的旧值走 url= 兼容通道（服务端已加 SSRF 闸） */
      if(/^api:\d+\.\d+@\w+$/.test(ds)){
        url = '/api/forms/ds?ds=' + encodeURIComponent(ds);
      } else {
        url = '/api/forms/ds?url=' + encodeURIComponent(ds.slice(4));
      }
    } else if(ds.indexOf('dict:')===0){
      url = '/api/forms/dict?key=' + encodeURIComponent(ds.slice(5));
    } else if(ds.indexOf('ont:')===0){
      /* 🧬 本体枚举数据源：ont:模板:字段 → 发布的本体枚举 API */
      url = '/api/category?enum=' + encodeURIComponent(ds.slice(4));
    }
    if(url){
      fetch(url).then(function(r){return r.json();}).then(function(j){
        if(j && j.ok === false){ console.warn('[forms/ds] 数据源拉取失败：', j.error || j); return; }
        var list = j.values || j.items || [];
        list.forEach(function(it){
          var o = document.createElement('option');
          if(typeof it === 'object'){ o.value = it.value!==undefined?it.value:''; o.textContent = it.label!==undefined?it.label:it.value; }
          else { o.value = it; o.textContent = it; }
          sel.appendChild(o);
        });
        if(!list.length){ console.warn('[forms/ds] 数据源为空：' + ds); }
      }).catch(function(e){ console.warn('[forms/ds] 数据源请求异常（' + ds + '）：', e); });
    }
  });
  /* 二维码控件（data-qrtext 支持 {{doc.code}} 系统变量） */
  document.querySelectorAll('.f-qrcode[data-qrtext]').forEach(function(q){
    var t = q.getAttribute('data-qrtext')
      .replace(/\{\{doc\.code\}\}/g, '<?= je($curCode) ?>')
      .replace(/\{\{doc\.id\}\}/g, '<?= (int) $curRecId ?>')
      .replace(/\{\{date\}\}/g, '<?= date('Y-m-d') ?>');
    try{ new QRCode(q, {text:t, width:96, height:96, correctLevel:QRCode.CorrectLevel.M}); }catch(e){ q.textContent = t; }
  });
  drawBarcodes();
  initSigns();
}
fdSmartInit();
/* ============ 📥 F 线 2026-10-09 · 带参取数回填（老路拍板·一切皆配置） ============
   控件带 fetch_fill JSON（设计器「⑧ API」面板配置）：
     { trigger:'blur'|'button', api:'api:<cid>.<epi>@<engine>',
       params:{<契约参数名>:'{{<表单字段名>}}'}, field_map:{<返回JSON路径>:'<表单字段名>'},
       subtable:{ rows_path:'items', '<列名>':'<返回路径>', ... } }
   流：取本表单字段值当参数 → /api/forms/fetch（服务端五层闸+参数白名单）→ 按 field_map 回填字段 + 子表行。
   红线：回填值人可见可改；标注来源（契约+时间·来源不可猜）；本链路不自动保存（人确认后才落库）。 */
function fdFetchPickPath(obj, path){
  var cur = obj;
  String(path||'').split('.').forEach(function(seg){
    if(cur == null) return;
    if(cur[seg] !== undefined){ cur = cur[seg]; }
    else {
      /* 数组下标支持 items.0.material */
      var arr = null, idx = -1;
      if(Array.isArray(cur)){ arr = cur; idx = parseInt(seg, 10); }
      if(arr && !isNaN(idx) && arr[idx] !== undefined){ cur = arr[idx]; } else { cur = undefined; }
    }
  });
  return cur;
}
function fdFetchFillRun(cfg, srcCtl){
  var ff = cfg || {};
  if(!ff.api || !/^api:\d+\.\d+@\w+$/.test(ff.api)){ toast('取数配置缺契约引用', 1); return; }
  var params = {};
  var missing = [];
  Object.keys(ff.params || {}).forEach(function(pk){
    var tpl = String(ff.params[pk] || '');
    var fm = tpl.match(/^\{\{(.+)\}\}$/);
    var fieldKey = fm ? fm[1].trim() : '';
    var el = fieldKey ? document.querySelector('[name="' + fieldKey + '"], [data-f="' + fieldKey + '"]') : null;
    var v = el ? el.value : '';
    if(el && !v){ missing.push(fieldKey); }
    params[pk] = v;
  });
  if(missing.length){ toast('先填 ' + missing.join('、') + ' 再取数', 1); return; }
  var btn = ff.trigger === 'button' ? srcCtl : null;
  if(btn){ btn.disabled = true; btn.textContent = '⏳ 取数中…'; }
  fetch('/api/forms/fetch', { method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ ds: ff.api, params: params }) })
  .then(function(r){ return r.json(); })
  .then(function(j){
    if(btn){ btn.disabled = false; btn.textContent = '🔍 取单'; }
    if(!j.ok){ toast('取数失败：' + (j.error || '未知'), 1); console.warn('[fetch-fill] 失败：', j); return; }
    var data = j.data || {};
    var filled = 0;
    /* ① 字段回填（field_map：返回JSON路径=字段名） */
    Object.keys(ff.field_map || {}).forEach(function(jsonPath){
      var fieldName = ff.field_map[jsonPath];
      var el = document.querySelector('[name="' + fieldName + '"], [id="' + fieldName + '"]');
      if(!el) return;
      var v = fdFetchPickPath(data, jsonPath);
      if(v === undefined || v === null) return;
      el.value = String(v);
      el.dispatchEvent(new Event('input', {bubbles:true}));
      el.dispatchEvent(new Event('change', {bubbles:true}));
      filled++;
    });
    /* ② 子表回填（subtable：rows_path + 列映射） */
    var stCfg = ff.subtable || {};
    if(stCfg.rows_path){
      var rows = fdFetchPickPath(data, stCfg.rows_path);
      if(Array.isArray(rows) && rows.length){
        var tbody = document.querySelector('.st-body[data-sub]');  /* 首版：单子表（多子表另批） */
        if(tbody){
          var addBtn = tbody.closest('table').querySelector('.st-add');
          var tplRow = tbody.querySelector('.st-row');
          if(tplRow && addBtn){
            /* 清空既有行（保留 1 行作模板）→ 重填 */
            tbody.querySelectorAll('.st-row').forEach(function(tr, i){ if(i > 0) tr.remove(); });
            var cap = Math.min(rows.length, 200);
            for(var ri = 0; ri < cap; ri++){
              if(ri > 0) addRow(addBtn);
              var tr = tbody.querySelectorAll('.st-row')[ri];
              Object.keys(stCfg).forEach(function(colName){
                if(colName === 'rows_path') return;
                var cell = tr.querySelector('[data-f="' + colName + '"]');
                if(!cell) return;
                var cv = fdFetchPickPath(rows[ri], stCfg[colName]);
                if(cv === undefined || cv === null) return;
                cell.value = String(cv);
                cell.dispatchEvent(new Event('change', {bubbles:true}));
              });
            }
            stReindex(tbody);
            filled += cap;
            toast('子表已回填 ' + cap + ' 行');
          }
        }
      }
    }
    /* ③ 来源标注（来源不可猜·味之本红线）：回填区挂提示 */
    var note = '取自 ' + ff.api + ' · ' + (j.source && j.source.fetched_at ? j.source.fetched_at.slice(0, 16).replace('T',' ') : '');
    var tip = document.getElementById('ff-source-note');
    if(!tip){ tip = document.createElement('div'); tip.id = 'ff-source-note';
      tip.style.cssText = 'font-size:11px;color:#8A6116;background:#FAEEDA;padding:4px 8px;border-radius:6px;margin:6px 0';
      var anchor = document.querySelector('.f-btn-save, button[type=submit]');
      if(anchor && anchor.parentElement){ anchor.parentElement.insertBefore(tip, anchor); } else { document.body.appendChild(tip); } }
    tip.textContent = '📥 已回填 ' + filled + ' 项 · ' + note + '（回填值可改·保存前请核对）';
    toast('回填完成：' + filled + ' 项');
  })
  .catch(function(e){ if(btn){ btn.disabled = false; btn.textContent = '🔍 取单'; } toast('取数异常：' + e.message, 1); console.warn('[fetch-fill] 异常：', e); });
}
(function(){
  document.querySelectorAll('[data-fetch-fill]').forEach(function(wrap){
    var cfg = {};
    try { cfg = JSON.parse(wrap.getAttribute('data-fetch-fill') || '{}') || {}; } catch(e) { return; }
    if(!cfg.trigger) return;
    var inp = wrap.querySelector('input, select');
    if(cfg.trigger === 'blur' && inp){
      inp.addEventListener('change', function(){ if(inp.value) fdFetchFillRun(cfg, null); });
    } else if(cfg.trigger === 'button'){
      var btn = document.createElement('button');
      btn.type = 'button'; btn.className = 'btn gray'; btn.textContent = '🔍 取单';
      btn.style.cssText = 'margin-left:6px;font-size:12px;padding:3px 10px';
      btn.addEventListener('click', function(){ fdFetchFillRun(cfg, btn); });
      (wrap.querySelector('.f-ctl-cell') || wrap).appendChild(btn);
    }
  });
})();
/* ============ 🔗 引用控件（form/kb/report · 上下文血脉 · 权限过滤） ============ */
function fdRefInit(){
  document.querySelectorAll('.f-ref').forEach(function(w){
    var rt = w.getAttribute('data-rt'), rs = w.getAttribute('data-rs');
    var multi = w.getAttribute('data-multi') === '1';
    var name = w.getAttribute('data-name'), ro = w.getAttribute('data-ro') === '1';
    var inp = w.querySelector('input[type=hidden]');
    function parse(){ try{ return JSON.parse(inp.value||'[]'); }catch(e){ return []; } }
    function render(){
      var box = w.querySelector('.ref-cards'); if(!box) return; box.innerHTML = '';
      parse().forEach(function(ref, i){
        var card = document.createElement('div');
        card.style.cssText='display:inline-flex;align-items:center;gap:6px;background:#E7EFF8;border-radius:8px;padding:4px 10px;font-size:11px;margin:2px 4px 2px 0;cursor:pointer';
        card.innerHTML = '<span>'+fdEsc(ref.title||ref.code||('#'+ref.id))+'</span><span style="color:var(--brand2);text-decoration:underline">查看</span>'
          + (ro ? '' : '<b onclick="event.stopPropagation();fdRefDel(\''+name+'\','+i+')" style="color:var(--red-2);cursor:pointer">✕</b>');
        card.onclick = function(){ fdRefView(ref); };
        box.appendChild(card);
      });
    }
    window.fdRefDel = function(nm, idx){
      var arr = parse(); arr.splice(idx,1);
      inp.value = JSON.stringify(arr); render();
    };
    render();
    var addBtn = w.querySelector('.ref-add');
    if(ro || !addBtn){ if(addBtn) addBtn.style.display='none'; return; }
    addBtn.onclick = function(){ fdRefPick(w, inp, render, rt, rs, multi); };
  });
}
function fdRefPick(w, inp, render, rt, rs, multi){
  var modal = document.createElement('div');
  modal.id = 'fd-ref-pick';
  modal.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.35);z-index:999;display:flex;align-items:center;justify-content:center';
  modal.innerHTML = '<div style="background:var(--white);border-radius:12px;width:560px;max-width:92vw;max-height:80vh;display:flex;flex-direction:column">'
    + '<div style="padding:12px 16px;border-bottom:1px solid var(--cream-2);font-weight:600;font-size:13px">🔗 添加引用（仅显示你有权限的数据）</div>'
    + '<div style="padding:10px 16px"><input id="ref-kw" placeholder="搜索…" style="width:100%;padding:8px 10px;border:1px solid var(--cream-2);border-radius:8px;font-size:12px"></div>'
    + '<div id="ref-list" style="flex:1;overflow-y:auto;padding:0 16px 12px"></div>'
    + '<div style="padding:10px 16px;border-top:1px solid var(--cream-2);text-align:right"><button onclick="document.getElementById(\'fd-ref-pick\').remove()" style="padding:6px 16px;border:none;border-radius:8px;background:var(--cream);cursor:pointer;font-size:12px">关闭</button></div></div>';
  document.body.appendChild(modal);
  function load(kw){
    fetch('/api/ref/options?type='+encodeURIComponent(rt)+'&src='+encodeURIComponent(rs)+'&kw='+encodeURIComponent(kw||''))
      .then(function(r){return r.json();}).then(function(j){
        var box = document.getElementById('ref-list'); if(!box) return; box.innerHTML = '';
        (j.items||[]).forEach(function(it){
          var row = document.createElement('div');
          row.style.cssText='padding:8px 10px;border:1px solid var(--cream-2);border-radius:8px;margin-bottom:6px;cursor:pointer;font-size:12px';
          row.innerHTML = '<b>'+fdEsc(it.title)+'</b>' + (it.code?' <span style="color:var(--gray-3)">'+fdEsc(it.code)+'</span>':'')
            + '<div style="color:var(--gray-3);font-size:11px">'+fdEsc(it.summary||'')+'</div>';
          row.onclick = function(){
            var arr = JSON.parse(inp.value||'[]');
            if(!multi) arr = [];
            if(!arr.some(function(x){return x.type===it.type && x.id===it.id;})){
              arr.push({type:it.type, src:it.src, id:it.id, code:it.code||'', title:it.title});
            }
            inp.value = JSON.stringify(arr); render();
            modal.remove();
          };
          box.appendChild(row);
        });
        if(!(j.items||[]).length) box.innerHTML = '<div style="padding:20px;text-align:center;color:var(--warm-gray);font-size:12px">权限范围内暂无数据</div>';
      }).catch(function(){});
  }
  var kw = document.getElementById('ref-kw');
  if(kw) kw.addEventListener('input', function(){ load(this.value); });
  load('');
}
function fdRefView(ref){
  fetch('/api/ref/detail?type='+encodeURIComponent(ref.type)+'&id='+ref.id+'&src='+encodeURIComponent(ref.src||''))
    .then(function(r){return r.json();}).then(function(j){
      if(!j.ok){ toast(j.error||'无法查看'); return; }
      var rows = (j.fields||[]).map(function(f){ return '<tr><td style="padding:6px 10px;color:var(--gray-3);width:110px">'+fdEsc(f.label)+'</td><td style="padding:6px 10px">'+fdEsc(f.value)+'</td></tr>'; }).join('');
      var modal = document.createElement('div');
  modal.id = 'fd-ref-view';
      modal.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.35);z-index:999;display:flex;align-items:center;justify-content:center';
      modal.innerHTML = '<div style="background:var(--white);border-radius:12px;width:520px;max-width:92vw;max-height:80vh;overflow-y:auto;padding:16px">'
        + '<div style="font-weight:600;font-size:14px;margin-bottom:4px">'+fdEsc(j.title)+'</div>'
        + '<div style="font-size:11px;color:var(--gray-3);margin-bottom:10px">'+fdEsc(j.form_name||'')+(j.code?' · '+fdEsc(j.code):'')+'</div>'
        + (rows ? '<table style="width:100%;border-collapse:collapse;font-size:12px;border:1px solid var(--cream-2);border-radius:8px">'+rows+'</table>' : '<div style="color:var(--gray-3);font-size:12px">（无字段数据）</div>')
        + '<div style="margin-top:12px;text-align:right"><button onclick="document.getElementById(\'fd-ref-view\').remove()" style="padding:6px 16px;border:none;border-radius:8px;background:var(--brand);color:var(--white);cursor:pointer;font-size:12px">关闭</button></div></div>';
      document.body.appendChild(modal);
    }).catch(function(){ toast('请求失败'); });
}
fdRefInit();
/* ============ 🤖 AI 审批助手（风险识别 + 审批建议） ============ */
/* ✅ 流程审批操作（当前节点审批人：通过/驳回 + 意见） */
function flowAct(action){
  var c = (document.getElementById('flow-comment') || {}).value || '';
  fetch('/api/flows/run', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({action: action, id: <?= (int) ($flowInfo['id'] ?? 0) ?>, comment: c})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok){ location.reload(); }
      else { toast(j.error || '操作失败'); }
    }).catch(function(){ toast('请求失败'); });
}
function aiReview(){
  var editId = <?= $editRec ? (int) $editRec['id'] : 0 ?>;
  var modal = document.createElement('div');
  modal.id = 'ai-review-modal';
  modal.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.35);z-index:999;display:flex;align-items:center;justify-content:center';
  modal.innerHTML = '<div style="background:var(--white);border-radius:12px;width:560px;max-width:92vw;max-height:82vh;display:flex;flex-direction:column">'
    + '<div style="padding:12px 16px;border-bottom:1px solid var(--cream-2);font-weight:600;font-size:13px">🤖 AI 审批助手 · 风险识别中…</div>'
    + '<div id="ai-rv-body" style="flex:1;overflow-y:auto;padding:16px;font-size:12px;color:var(--gray-3)">正在分析单据数据、引用上下文与知识库历史…</div>'
    + '<div style="padding:10px 16px;border-top:1px solid var(--cream-2);text-align:right"><button onclick="document.getElementById(\'ai-review-modal\').remove()" style="padding:6px 16px;border:none;border-radius:8px;background:var(--cream);cursor:pointer;font-size:12px">关闭</button></div></div>';
  document.body.appendChild(modal);
  fetch('/api/forms/ai-review', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({form:<?= json_encode($code) ?>, edit_id:editId})})
    .then(function(r){return r.json();}).then(function(j){
      var box = document.getElementById('ai-rv-body'); if(!box) return;
      if(!j.ok){ box.innerHTML = '<div style="color:var(--red-2)">❌ ' + fdEsc(j.error||'分析失败') + '</div>'; return; }
      var adv = j.advice, advTxt = {approve:'✅ 建议通过', reject:'❌ 建议驳回', conditional:'⚠️ 建议有条件通过'}[adv] || '⚠️ 建议有条件通过';
      var advColor = adv==='approve' ? 'var(--brand)' : (adv==='reject' ? 'var(--red-2)' : 'var(--amber)');
      var h = '<div style="display:flex;align-items:center;gap:8px;margin-bottom:12px">'
        + '<span style="padding:4px 14px;border-radius:12px;background:'+advColor+';color:var(--white);font-size:12px;font-weight:600">'+advTxt+'</span>'
        + (j.referenced ? '<span style="font-size:11px;color:var(--gray-3)">📚 '+fdEsc(j.referenced)+'</span>' : '') + '</div>';
      h += '<div style="font-size:12px;color:var(--gray-4);margin-bottom:12px;line-height:1.7">'+fdEsc(j.summary||'')+'</div>';
      h += '<div style="font-weight:600;font-size:12px;margin-bottom:8px">🚨 风险清单</div>';
      (j.risks||[]).forEach(function(rk){
        var lv = rk.level==='high' ? 'var(--red-2)' : (rk.level==='medium' ? 'var(--amber)' : '#8A6116');
        var lvTxt = rk.level==='high' ? '高' : (rk.level==='medium' ? '中' : '低');
        h += '<div style="display:flex;gap:8px;padding:8px 10px;border:1px solid var(--cream-2);border-radius:8px;margin-bottom:6px;font-size:12px">'
          + '<span style="flex-shrink:0;padding:1px 8px;border-radius:8px;background:'+lv+'33;color:'+lv+';font-size:10px;height:fit-content">'+lvTxt+'风险</span>'
          + '<span style="color:#2C2C2A">'+fdEsc(rk.item||'')+'</span></div>';
      });
      if(!(j.risks||[]).length) h += '<div style="color:var(--brand);font-size:12px">✅ 未识别到明显风险（建议结合人工判断）</div>';
      h += '<div style="margin-top:10px;font-size:11px;color:var(--warm-gray)">⚠️ AI 只出草案——风险提示仅供参考，审批决策以人工为准</div>';
      box.innerHTML = h;
    }).catch(function(){ toast('请求失败'); });
}
/* ============ 🧱 业务 APP 框架：页签切换 + 关注分析 + 左栏导航 ============ */
function bizTab(i){
  document.querySelectorAll('.biz-tab').forEach(function(t){ t.classList.toggle('active', parseInt(t.dataset.i,10)===i); });
  document.querySelectorAll('.biz-sec').forEach(function(s){ s.classList.toggle('active', parseInt(s.dataset.i,10)===i); });
  renderBizFocus(i);
}
function bizFillStats(){
  /* 关注分析：每个分区已填字段数/总数 */
  document.querySelectorAll('.biz-sec').forEach(function(sec){
    var i = parseInt(sec.dataset.i,10), total = parseInt(sec.dataset.nfields||'0',10), filled = 0;
    sec.querySelectorAll('input[type=text],input[type=number],input[type=date],select,textarea').forEach(function(el){
      var v = el.value.trim(); if((el.tagName==='SELECT'&&v!=='')||(el.tagName!=='SELECT'&&v!=='')) filled++;
      if(el.tagName==='SELECT'&&el.selectedIndex>0) filled++;
    });
    var b = document.querySelector('.biz-tab[data-i="'+i+'"] .bt-badge'); if(b) b.textContent = filled+'/'+total;
  });
  renderBizFocus(parseInt((document.querySelector('.biz-sec.active')||{}).dataset&&document.querySelector('.biz-sec.active').dataset.i||'0',10));
}
function renderBizFocus(i){
  var box = document.getElementById('biz-focus'); if(!box) return;
  var sec = document.querySelector('.biz-sec[data-i="'+i+'"]'); if(!sec) { box.innerHTML=''; return; }
  var total = parseInt(sec.dataset.nfields||'0',10), filled = 0;
  sec.querySelectorAll('input[type=text],input[type=number],input[type=date],select,textarea').forEach(function(el){
    var v = el.value.trim();
    if(el.tagName==='SELECT'){ if(el.selectedIndex>0) filled++; }
    else if(v!=='') filled++;
  });
  var pct = total ? Math.round(filled/total*100) : 0;
  box.innerHTML = '<span class="bf-item">📊 <b>'+filled+'</b> / '+total+' 项已填</span>'+
    '<span class="bf-item" style="flex:1;max-width:220px"><span style="flex:1;height:6px;background:#F0EFEC;border-radius:3px;display:inline-block;overflow:hidden;min-width:80px"><span style="display:block;height:100%;width:'+pct+'%;background:'+(pct===100?'var(--success)':'#C9A227')+';border-radius:3px;transition:width .3s"></span></span></span>'+
    '<span class="bf-item">完成度 <b>'+pct+'%</b></span>'+
    '<span class="bf-tip">'+sec.dataset.title+' · 填完即流转</span>';
}
function bsFilter(){
  var kw = (document.getElementById('bs-kw').value||'').toLowerCase();
  var cat = (document.getElementById('bs-cat')?document.getElementById('bs-cat').value:'');
  document.querySelectorAll('#bs-list .bs-item').forEach(function(it){
    var okK = !kw || (it.dataset.kw||'').indexOf(kw)>=0;
    var okC = !cat || it.dataset.cat===cat;
    it.style.display = (okK&&okC) ? '' : 'none';
  });
}
function bsPick(id){
  var m = document.getElementById('cm-modal');
  if(m) { document.querySelector('.biz-side .bs-item.on')&&document.querySelector('.biz-side .bs-item.on').classList.remove('on'); }
  window.location.href = '/form.php?f='+FORM_CODE+'&edit='+id;
}
/* 🧩 人员/部门 字段选择器（picker.js） */
function pkOpenField(ptype, k){
  var hid = document.getElementById('pkv_' + k); if(!hid) return;
  Picker.open({ type: ptype, multi: false, selected: hid.value ? [parseInt(hid.value)] : [], onPick: function(ids, names){
    var v = ids[0] || '';
    hid.value = String(v);
    var btn = hid.closest('.field').querySelector('button');
    btn.innerHTML = (ptype==='person'?'👤':'🏛️') + ' ' + (names[0] || '');
    if(v){ var tip=hid.closest('.field').querySelector('span[onclick]'); if(!tip){ var s=document.createElement('span'); s.style.cssText='font-size:11px;color:var(--warm-gray);cursor:pointer'; s.textContent='✕'; s.onclick=function(){ pkClearField(k); }; hid.closest('.field').querySelector('div').appendChild(s); } }
  }});
}
function pkClearField(k){
  var hid = document.getElementById('pkv_' + k); if(!hid) return;
  hid.value = '';
  var btn = hid.closest('.field').querySelector('button');
  btn.innerHTML = hid.closest('.field').querySelector('button').innerHTML.includes('👤') ? '👤 🔍 选人员…' : '🏛️ 🔍 选部门…';
}
/* ============ 📋 子表：增删行 · 行内计算 · 合计 ============ */
var stDefs = <?= json_encode($subMap, JSON_UNESCAPED_UNICODE) ?>;
var FORM_CODE = '<?= je($code) ?>';
var RT_FIELDS = <?= json_encode(array_values(array_filter(array_map(function ($f) { return ['field' => $f['field'], 'label' => $f['label']]; }, $fields), function ($f) { return $f['field'] !== ''; })), JSON_UNESCAPED_UNICODE) ?>;
var RT_TPL_KEY = 'rt_tpl_' + FORM_CODE;
/* 🧩 P0-2 新控件交互：分段选择 / 页签切换 */
function segPick(el){
  var box = el.closest('.f-seg');
  box.querySelectorAll('.f-seg-item').forEach(function(x){ x.classList.toggle('on', x===el); });
  var hid = box.querySelector('input[type=hidden]'); if(hid) hid.value = el.getAttribute('data-v')||'';
}
function fTabPick(el){
  var tabs = el.closest('.f-tabs');
  var i = Array.prototype.indexOf.call(tabs.querySelectorAll('.ft-tab'), el);
  tabs.querySelectorAll('.ft-tab').forEach(function(x){ x.classList.toggle('on', x===el); });
  tabs.querySelectorAll('.ft-pane').forEach(function(p, pi){ p.classList.toggle('on', pi===i); });
}
/* ─── 第二批控件交互：用户选择 / 条形码(Code39) / 手写签名 ─── */
function userPick(btn){
  var box = btn.closest('.f-upick');
  var inp = box.querySelector('input.inp');
  var dl = box.querySelector('datalist');
  fetch('/api/users').then(function(r){ return r.json(); }).then(function(j){
    if(!dl.options.length && (j.users||[]).length){
      (j.users||[]).forEach(function(u){ var o=document.createElement('option'); o.value=u.username; o.textContent=u.display_name||u.username; dl.appendChild(o); });
    }
    inp.focus();
  }).catch(function(){});
}
/* Code39 条形码（零依赖 canvas 绘制） */
var BC39 = {
  map: {'0':'101001101101','1':'110100101011','2':'101100101011','3':'110110010101','4':'101001101011','5':'110100110101','6':'101100110101','7':'101001011011','8':'110100101101','9':'101100101101','A':'110101001011','B':'101101001011','C':'110110100101','D':'101011001011','E':'110101100101','F':'101101100101','G':'101010011011','H':'110101001101','I':'101101001101','J':'101011001101','K':'110101010011','L':'101101010011','M':'110110101001','N':'101011010011','O':'110101101001','P':'101101101001','Q':'101010110011','R':'110101011001','S':'101101011001','T':'101011011001','U':'110010101011','V':'100110101011','W':'110011010101','X':'100101101011','Y':'110010110101','Z':'100110110101','-':'100101011011','.':'110010101101',' ':'100110101101','$':'100100100101','/':'100100101001','+':'100101001001','%':'101001001001','*':'100101101101'},
  draw: function(canvas, text){
    var t = String(text==null?'':text).toUpperCase().replace(/[^A-Z0-9\-.\$\/+% ]/g,'');
    if(!t){ return; }
    var code = '*'+t+'*';
    var bits = '';
    for(var i=0;i<code.length;i++){ bits += (BC39.map[code[i]]||'') + '0'; }
    var ctx = canvas.getContext('2d');
    var w = canvas.width, h = canvas.height;
    ctx.fillStyle='var(--white)'; ctx.fillRect(0,0,w,h);
    ctx.fillStyle='#2C2C2A';
    var x = 2, unit = 1.2;
    for(var j=0;j<bits.length;j++){
      if(bits[j]==='1'){ ctx.fillRect(x, 4, unit, h-8); }
      x += unit;
    }
  }
};
function drawBarcodes(){
  document.querySelectorAll('.f-barcode canvas').forEach(function(cv){
    var box = cv.closest('.f-barcode');
    var txt = box.getAttribute('data-bctext') || '';
    txt = txt.replace(/\{\{doc\.code\}\}/g, '<?= je($curCode) ?>').replace(/\{\{doc\.id\}\}/g, '<?= (int) $curRecId ?>').replace(/\{\{date\}\}/g, '<?= date('Y-m-d') ?>');
    BC39.draw(cv, txt);
    var lb = box.querySelector('.f-bc-txt'); if(lb) lb.textContent = txt;
  });
}
/* 手写签名：pointer 手势 → canvas + 隐藏域 base64 */
function initSigns(){
  document.querySelectorAll('.f-sign').forEach(function(box){
    var cv = box.querySelector('canvas');
    var hid = box.querySelector('input[type=hidden]');
    var drawing = false, last = null;
    var ctx = cv.getContext('2d');
    ctx.lineWidth = 2.2; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#1B1B1A';
    function pos(ev){
      var r = cv.getBoundingClientRect();
      return { x: (ev.clientX-r.left) * cv.width/r.width, y: (ev.clientY-r.top) * cv.height/r.height };
    }
    cv.addEventListener('pointerdown', function(ev){ drawing = true; last = pos(ev); try{ cv.setPointerCapture(ev.pointerId); }catch(e){} });
    cv.addEventListener('pointermove', function(ev){
      if(!drawing) return;
      var p = pos(ev);
      ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(p.x, p.y); ctx.stroke();
      last = p;
    });
    cv.addEventListener('pointerup', function(){ drawing = false; saveSig(); });
    cv.addEventListener('pointerleave', function(){ if(drawing){ drawing = false; saveSig(); } });
    function saveSig(){ if(hid) hid.value = cv.toDataURL('image/png'); }
    if(hid && hid.value){ var img = new Image(); img.onload = function(){ ctx.drawImage(img,0,0,cv.width,cv.height); }; img.src = hid.value; }
  });
}
function sigClear(btn){
  var box = btn.closest('.f-sign');
  var cv = box.querySelector('canvas');
  var hid = box.querySelector('input[type=hidden]');
  cv.getContext('2d').clearRect(0,0,cv.width,cv.height);
  if(hid) hid.value = '';
}
/* ─── 第二批 8 控件交互：弹窗/抽屉/下拉多选/Excel 导入 ─── */
function fDialog(btn){ var m = btn.closest('.f-dialog').querySelector('.fd-modal'); if(m) m.classList.add('on'); }
function fDialogClose(x){ var m = x.closest('.fd-modal'); if(m) m.classList.remove('on'); }
function fDrawer(btn){
  var d = btn.closest('.f-drawer');
  var m = d.querySelector('.fdw-mask'), p = d.querySelector('.fdw-panel');
  if(m) m.classList.add('on'); if(p) p.classList.add('on');
}
function fDrawerClose(x){
  var d = x.closest('.f-drawer');
  var m = d.querySelector('.fdw-mask'), p = d.querySelector('.fdw-panel');
  if(m) m.classList.remove('on'); if(p) p.classList.remove('on');
}
function smSync(sel){
  var hid = sel.parentElement.querySelector('input[type=hidden]');
  var v = Array.prototype.map.call(sel.selectedOptions, function(o){ return o.value; }).join(',');
  if(hid) hid.value = v;
}
function excelImport(inp){
  var file = inp.files && inp.files[0];
  if(!file){ return; }
  var box = inp.closest('.f-eximp');
  var sub = box.closest('.field') ? box.closest('.field').querySelector('.subcard') : null;
  if(!sub){ toast('请在明细子表旁边放置导入控件'); inp.value=''; return; }
  var addBtn = sub.querySelector('.st-add');
  if(!addBtn){ toast('未找到子表添加行按钮'); inp.value=''; return; }
  var reader = new FileReader();
  reader.onload = function(){
    var text = String(reader.result||'');
    var lines = text.split(/\r?\n/).map(function(l){ return l.trim(); }).filter(Boolean);
    var rows = lines.map(function(l){
      var arr = [], cur = '', inq = false;
      for(var i=0;i<l.length;i++){
        var ch = l[i];
        if(ch === '"'){ inq = !inq; }
        else if(ch === ',' && !inq){ arr.push(cur); cur = ''; }
        else { cur += ch; }
      }
      arr.push(cur); return arr;
    });
    if(!rows.length){ toast('CSV 为空'); inp.value=''; return; }
    var tbody = sub.querySelector('.st-body');
    var n = 0;
    rows.forEach(function(cells){
      if(n >= 200){ toast('超过 200 行已截断'); return; }
      addRow(addBtn);
      var row = tbody.lastElementChild;
      if(!row) return;
      row.querySelectorAll('input[data-f]').forEach(function(i, idx){
        if(cells[idx] !== undefined){ i.value = cells[idx]; i.dispatchEvent(new Event('change')); }
      });
      n++;
    });
    if(tbody){ stReindex(tbody); stSumAll(tbody); stPageRefresh(tbody); }
    toast('✅ 已导入 ' + n + ' 行');
    inp.value = '';
  };
  reader.readAsText(file, 'UTF-8');
}
function stGetDef(k){ return stDefs[k]||null; }
/* 🖨 打印预览：URL 带 print=1 时页面渲染完自动调起浏览器打印对话框（全局生效 · 含 M3 旧格式表单） */
if(location.search.indexOf("print=1") >= 0){
  setTimeout(function(){ window.print(); }, 700);
}
/* 🧮 P1-6 公式函数库（白名单 · 子表计算列/表达式用 F.xxx()） */
var F = {
  round:function(x,n){ var p=Math.pow(10,n==null?2:n); return Math.round((parseFloat(x)||0)*p)/p; },
  floor:Math.floor, ceil:Math.ceil, abs:Math.abs,
  min:function(){ return Math.min.apply(null,[].slice.call(arguments).map(function(v){return parseFloat(v)||0;})); },
  max:function(){ return Math.max.apply(null,[].slice.call(arguments).map(function(v){return parseFloat(v)||0;})); },
  sum:function(a){ return (a||[]).reduce(function(s,v){ return s+(parseFloat(v)||0); },0); },
  avg:function(a){ var arr=a||[]; return arr.length?F.sum(arr)/arr.length:0; },
  if:function(c,a,b){ return c?a:b; },
  tax:function(amt,rate){ return F.round(amt*(rate==null?0.13:rate)); },
  price:function(amt){ return F.round(amt,2); },
  num:function(v){ var n=parseFloat(String(v==null?'':v).replace(/[^\d.-]/g,'')); return isNaN(n)?0:n; },
  len:function(s){ return String(s==null?'':s).length; },
  upper:function(s){ return String(s==null?'':s).toUpperCase(); },
  lower:function(s){ return String(s==null?'':s).toLowerCase(); }
};
function stEval(expr, get){
  var keys = expr.match(/[a-zA-Z_][a-zA-Z0-9_]*/g)||[];
  var fn = Function.apply(null, keys.concat(['F'], ['return ('+expr+');']));
  var args = keys.map(function(k){ return get(k); });
  args.push(F);
  var v = fn.apply(null, args);
  return Math.round(v*100)/100;
}
function stCalcRow(tr, subKey){
  var get = function(f){ var el = tr.querySelector('input[data-f="'+f+'"]'); var v = el ? parseFloat(el.value) : NaN; return isNaN(v)?0:v; };
  // S3 v2 控件通用：calc span 自带 data-expr（不依赖 stDefs）
  tr.querySelectorAll('.st-calc[data-expr]').forEach(function(el){
    try { el.textContent = stEval(el.getAttribute('data-expr'), get); } catch(e){ el.textContent=''; }
  });
  var s = stGetDef(subKey); if(!s) return;
  (s.cols||[]).forEach(function(c){
    if((c.ftype||'')==='calc' && c.expr){
      var el = tr.querySelector('.st-calc[data-calc="'+c.field+'"]');
      if(!el) return;
      try { el.textContent = stEval(c.expr, get); } catch(e){ el.textContent=''; }
    }
  });
}
function stSumAll(tbody){
  var sub = tbody.closest('.subcard');
  if(!sub) return;
  // S2/S3 通用：sum 列清单从 data-sums 读（M3 + v2 统一）
  var sumFields = (sub.getAttribute('data-sums')||'').split(',').filter(Boolean);
  sumFields.forEach(function(f){
    var total = 0;
    tbody.querySelectorAll('.st-row').forEach(function(tr){
      var el = tr.querySelector('.st-calc[data-calc="'+f+'"]');
      if(el && el.textContent!==''){ total += parseFloat(el.textContent)||0; }
      else { var inp = tr.querySelector('input[data-f="'+f+'"]'); if(inp){ total += parseFloat(inp.value)||0; } }
    });
    sub.querySelectorAll('.st-sum[data-sum="'+f+'"]').forEach(function(sumEl){ sumEl.textContent = Math.round(total*100)/100; });
  });
  /* 🧮 子表第三批：「汇总计算后」事件（大逻辑「汇总计算后」）——带上各列合计便于脚本处理 */
  var sums = {};
  sumFields.forEach(function(f){
    var el = sub.querySelector('.st-sum[data-sum="'+f+'"]');
    if(el){ sums[f] = parseFloat(el.textContent)||0; }
  });
  stEmit('st_sum', { sub: tbody.getAttribute('data-sub'), sums: sums });
}
function stReindex(tbody){
  var subKey = tbody.getAttribute('data-sub');
  tbody.querySelectorAll('.st-row').forEach(function(tr, i){
    tr.querySelector('.st-no').textContent = i+1;
    /* 小八核验 2026-08-18：补 select[data-f]（对齐 master-render 版，防子表枚举列改名错位） */
    tr.querySelectorAll('input[data-f],select[data-f]').forEach(function(inp){
      inp.name = '_subs['+subKey+']['+i+']['+inp.getAttribute('data-f')+']';
    });
  });
}
/* 🧮 DM-S6 子表第三批（颜如栅 2026-09-14）· 事件钩子触发点（学自大逻辑「子表编辑器」16 事件，取核心 6 个）
   口径：统一走 `Form.__lifeSt(事件名, 上下文)` —— 未配置则静默跳过（零开销、零回归）。
   事件：st_value(值更新后) st_sum(汇总计算后) st_focusout(焦点失去后) st_rowadd(行新增后) st_rowdel(行删除后) st_dblclick(单元格双击) */
function stEmit(ev, ctx){
  try{ if(window.Form && typeof Form.__lifeSt === 'function'){ return Form.__lifeSt(ev, ctx || {}); } }catch(e){}
  return true;
}
function stCtx(tr){
  var tbody = tr && tr.closest ? tr.closest('.st-body') : null;
  var table = tbody ? tbody.closest('table') : null;
  var vals = {};
  if(tr){ tr.querySelectorAll('[data-f]').forEach(function(el){ vals[el.getAttribute('data-f')] = el.value; }); }
  return { sub: tbody ? tbody.getAttribute('data-sub') : null,
    table: table ? table.getAttribute('data-table') : null,
    rowIndex: tr ? Array.prototype.indexOf.call(tbody.querySelectorAll('.st-row'), tr) : -1,
    values: vals, row: tr };
}
/* 单元格值变化 / 焦点失去 / 双击 ⇒ 三个事件（委托绑定一次） */
(function(){
  function bind(){
    if(window.__stEvtBound){ return; }
    window.__stEvtBound = 1;
    document.addEventListener('change', function(ev){
      var t = ev.target;
      if(!t || !t.matches || !t.matches('.subtable [data-f]')){ return; }
      stEmit('st_value', stCtx(t.closest('.st-row')));
    }, true);
    document.addEventListener('focusout', function(ev){
      var t = ev.target;
      if(!t || !t.matches || !t.matches('.subtable [data-f]')){ return; }
      stEmit('st_focusout', stCtx(t.closest('.st-row')));
    }, true);
    document.addEventListener('dblclick', function(ev){
      var t = ev.target;
      if(!t || !t.matches || !t.matches('.subtable [data-f]')){ return; }
      stEmit('st_dblclick', stCtx(t.closest('.st-row')));
    }, true);
  }
  if(document.readyState === 'loading'){ document.addEventListener('DOMContentLoaded', bind); } else { bind(); }
})();
function stEmitRowAdded(tbody){ stEmit('st_rowadd', { sub: tbody.getAttribute('data-sub'), values: {} }); }
function stEmitRowDeleted(tbody){ stEmit('st_rowdel', { sub: tbody.getAttribute('data-sub'), values: {} }); }
function addRow(btn){
  var tbody = btn.closest('table').querySelector('.st-body');
  // S4 行数上限保护（max_rows，默认 500）
  var sub = tbody.closest('.subcard');
  var maxRows = parseInt(sub ? sub.getAttribute('data-max-rows')||'0' : '0',10);
  if(maxRows > 0 && tbody.querySelectorAll('.st-row').length >= maxRows){
    toast('已达行数上限 '+maxRows+' 行，请分批/合并（防卡顿）'); return;
  }
  var tpl = tbody.querySelector('.st-row');
  var row = tpl.cloneNode(true);
  row.querySelectorAll('input[data-f]').forEach(function(i){ i.value=''; i.removeAttribute('required'); });
  row.querySelectorAll('.st-calc').forEach(function(s){ s.textContent=''; });
  tbody.appendChild(row);
  stReindex(tbody);
  stSumAll(tbody);
  stPageRefresh(tbody);
  stEmitRowAdded(tbody);                     /* 🧮 子表第三批：「行新增后」事件 */
  var first = row.querySelector('input[data-f]'); if(first) first.focus();
}
function delRow(btn){
  var tbody = btn.closest('.st-body');
  if(tbody.querySelectorAll('.st-row').length<=1){ toast('至少保留一行'); return; }
  btn.closest('.st-row').remove();
  stReindex(tbody); stSumAll(tbody);
  stPageRefresh(tbody);
  stEmitRowDeleted(tbody);                   /* 🧮 子表第三批：「行删除后」事件 */
}
/* ══════════════════════════════════════════════════════════════════════════════════════
   🧮 DM-S6 · 子表设计器 第一批（颜如栅 2026-09-14 · 承老路「开始设计子表设计器」→ 选 A 第一批）
   学自大逻辑「子表编辑器」（只读侦察其属性面板原文）：
     「回车键行为 = **当前列向右切换**」「允许行复制 = 启用后鼠标在序号上会出现向下箭头点击时把当前行复制到下一行」
   ★★ 本处实现两项【录入效率命脉】（大逻辑默认行为）：
     ① **回车向右切换**：Enter ⇒ 同行右移一格；到行尾 ⇒ 跳下一行首格；到末行 ⇒ 自动加行
     ② **行复制**：点序号列 ⇒ 复制当前行到下一行（并清空/保留值按口径）
   ══════════════════════════════════════════════════════════════════════════════════════ */
function stCellEnter(ev){
  if(ev.key !== 'Enter'){ return; }
  var inp = ev.target;
  if(!inp || !inp.matches || !inp.matches('input,select,textarea')){ return; }
  var tr = inp.closest('.st-row'); if(!tr){ return; }
  /* 行为开关（列/子表级）：data-enter="right|down|none"，缺省 = right（学大逻辑默认） */
  var table = tr.closest('table');
  var mode = (table && table.getAttribute('data-enter')) || 'right';
  if(mode === 'none'){ return; }
  ev.preventDefault();
  var tbody = tr.closest('.st-body');
  var cells = Array.prototype.slice.call(tr.querySelectorAll('input[data-f],select[data-f],textarea[data-f]'))
    .filter(function(el){ return el.offsetParent !== null && !el.readOnly && !el.disabled; });
  var i = cells.indexOf(inp);
  if(mode === 'down'){                      /* 向下切换 */
    var rows = Array.prototype.slice.call(tbody.querySelectorAll('.st-row'));
    var ri = rows.indexOf(tr);
    var next = rows[ri+1] ? rows[ri+1].querySelectorAll('input[data-f],select[data-f]')[i] : null;
    if(next){ next.focus(); next.select && next.select(); }
    return;
  }
  /* right：同行右移；行尾 ⇒ 下一行首格；末行 ⇒ 自动加行 */
  if(i >= 0 && i < cells.length - 1){
    var nx = cells[i+1]; nx.focus(); nx.select && nx.select(); return;
  }
  var rows2 = Array.prototype.slice.call(tbody.querySelectorAll('.st-row'));
  var ridx = rows2.indexOf(tr);
  if(ridx >= 0 && ridx < rows2.length - 1){
    var nrow = rows2[ridx+1];
    var f = nrow.querySelector('input[data-f],select[data-f]');
    if(f){ f.focus(); f.select && f.select(); }
    return;
  }
  /* 末行末格 ⇒ 自动追加一行（继续录入不停手） */
  var addBtn = tr.closest('table') ? tr.closest('table').querySelector('.st-add') : null;
  if(addBtn){ addRow(addBtn); }
}
/* 🖐 行复制（大逻辑「允许行复制」）：点序号列 ⇒ 复制当前行到下一行。
   口径：复制值（大逻辑原文「将当前行的数据复制到下一行」）⇒ **保留值**，便于批量相似行录入。 */
function stCopyRow(noCell){
  var tr = noCell.closest('.st-row'); if(!tr){ return; }
  var tbody = tr.closest('.st-body');
  var sub = tbody.closest('.subcard');
  var allow = sub ? (sub.getAttribute('data-allow-copy')||'1') : '1';
  if(allow === '0'){ return; }
  var maxRows = parseInt(sub ? (sub.getAttribute('data-max-rows')||'0') : '0', 10);
  if(maxRows > 0 && tbody.querySelectorAll('.st-row').length >= maxRows){ toast('已达行数上限，无法复制'); return; }
  var clone = tr.cloneNode(true);
  /* 保留输入值（"把当前行的数据复制到下一行"），仅清计算列文本（随后重算） */
  clone.querySelectorAll('.st-calc').forEach(function(s){ s.textContent=''; });
  tr.parentNode.insertBefore(clone, tr.nextSibling);
  stReindex(tbody); stSumAll(tbody);
  if(typeof stPageRefresh === 'function'){ stPageRefresh(tbody); }
  toast('已复制该行到下一行');
}
/* 📄 子表分页（page_size>0）：行多分页显示 · 打印时全量多页渲染（CSS @media print 展开） */
/* 🧮 DM-S6 子表第一批 · 事件委托（颜如栅 2026-09-14）：一次性绑定在 document
   · Enter ⇒ stCellEnter（回车向右/向下切换，行为由 table[data-enter] 决定）
   · 点序号列 ⇒ stCopyRow（行复制，由 .subcard[data-allow-copy] 决定） */
(function(){
  function bind(){
    if(window.__stBound){ return; }
    window.__stBound = 1;
    document.addEventListener('keydown', function(ev){
      var t = ev.target;
      if(!t || !t.matches) { return; }
      if(t.matches('.subtable input[data-f], .subtable select[data-f], .subtable textarea[data-f]')){ stCellEnter(ev); }
    }, true);
    document.addEventListener('click', function(ev){
      var td = ev.target && ev.target.closest ? ev.target.closest('.subtable .st-no') : null;
      if(td && td.closest('.st-row')){ stCopyRow(td); }
    }, false);
  }
  if(document.readyState === 'loading'){ document.addEventListener('DOMContentLoaded', bind); } else { bind(); }
})();
/* 🔗 DM-S6 子表第二批（颜如栅 2026-09-14）· 动态选项过滤（大逻辑「动态选项过滤」）
   口径：列标 `data-dyn-from="<依据字段>"` ⇒ 当同行「依据字段」的值变化时，本列下拉
        仅保留与该值匹配的选项（选项上需带 `data-when="<依据值>"`；无 data-when 的选项恒显示）。
   实现：读 data-dyn-from 找同行输入 → 过滤 select 的 option（不删，仅隐藏，保证值不丢）。 */
/* ↔️ DM-S6 子表第二批（颜如栅 2026-09-14）· 列宽拖拽
   口径：表头单元格右侧 6px 热区按下拖动 ⇒ 改该列 min-width（即时生效、不改数据模型；
        如需持久化由设计器列宽 px 承载）。表头 sticky 不受影响。 */
function stColResizeInit(root){
  var scope = root || document;
  scope.querySelectorAll('.subtable thead th').forEach(function(th){
    if(th.querySelector('.st-rsz')){ return; }
    var h = document.createElement('span');
    h.className = 'st-rsz';
    h.style.cssText = 'position:absolute;top:0;right:0;width:6px;height:100%;cursor:col-resize';
    if(getComputedStyle(th).position === 'static'){ th.style.position = 'relative'; }
    th.appendChild(h);
    h.addEventListener('mousedown', function(ev){
      ev.preventDefault(); ev.stopPropagation();
      var startX = ev.clientX;
      var startW = th.getBoundingClientRect().width;
      var move = function(e2){
        var w = Math.max(40, Math.round(startW + (e2.clientX - startX)));
        th.style.minWidth = w + 'px'; th.style.width = w + 'px';
      };
      var up = function(){
        document.removeEventListener('mousemove', move);
        document.removeEventListener('mouseup', up);
      };
      document.addEventListener('mousemove', move);
      document.addEventListener('mouseup', up);
    });
  });
}
(function(){
  function bind(){
    if(window.__stRszBound){ return; }
    window.__stRszBound = 1;
    stColResizeInit(document);
    document.addEventListener('click', function(ev){
      var t = ev.target;
      if(t && t.classList && t.classList.contains('st-add')){ setTimeout(function(){ stColResizeInit(document); }, 0); }
    }, false);
  }
  if(document.readyState === 'loading'){ document.addEventListener('DOMContentLoaded', bind); } else { bind(); }
})();
/* 🌳 DM-S6 树形容器配套（颜如栅 2026-09-14 · 承老路「(A) 树形容器配套…**挂接从本体来的数据**」）
   ══════════════════════════════════════════════════════════════════════════════════════
   ★★ 达标线（承记忆 #达标线三例）：大逻辑「关联字段名挂到树节点」= **物理表直绑**；
      我方用【**本体挂接·实时查**】达到同效果且合铁律 ——
        · 树源 = `/api/cat/tree?domain=<ont_type>`（`cat_category` 874 行 · **原生本体树**）
        · 行的挂接键 `data-tree-by` 列值 = 本体节点 `category_code`
        · 叶子文本 `data-tree-text` 列值 = 节点显示名
   ★★ 交互：表格上方渲染**本体树**（可折叠、点节点筛选/高亮该节点下的行）；
      未开挂接 / 接口失败 / 无 domain ⇒ **不渲染树，退回普通表格**（零回归）。
   ══════════════════════════════════════════════════════════════════════════════════════ */
function stTreeMount(root){
  var scope = root || document;
  scope.querySelectorAll('.subtable[data-tree-mount="1"]').forEach(function(tb){
    if(tb.getAttribute('data-tree-done') === '1'){ return; }
    tb.setAttribute('data-tree-done', '1');
    var dom   = tb.getAttribute('data-tree-domain') || '';
    var sub   = tb.closest('.subcard');
    var host  = sub ? sub.querySelector('.st-tree') : null;
    if(!host){ return; }
    var byKey = tb.getAttribute('data-tree-by') || '';
    var txKey = tb.getAttribute('data-tree-text') || '';
    fetch('/api/cat/tree?domain=' + encodeURIComponent(dom), { credentials:'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){
        if(!j || !j.ok || !(j.tree||[]).length){ host.remove(); return; }
        host.innerHTML = '<div class="st-tree-h">🌳 本体树（' + (dom || '全部') + '）<span class="st-tree-cnt">' + countNodes(j.tree) + ' 节点</span></div>'
          + '<div class="st-tree-body">' + buildNodes(j.tree, 0) + '</div>';
        /* 点节点 ⇒ 高亮/筛选该节点及其子节点下的行 */
        host.querySelectorAll('.st-tree-n[data-code]').forEach(function(n){
          n.addEventListener('click', function(ev){
            ev.stopPropagation();
            var code = n.getAttribute('data-code');
            var isSel = n.classList.toggle('on');
            host.querySelectorAll('.st-tree-n').forEach(function(x){ if(x!==n){ x.classList.remove('on'); } });
            var tbody = tb.querySelector('.st-body');
            if(!tbody){ return; }
            tbody.querySelectorAll('.st-row').forEach(function(tr){
              var cell = byKey ? tr.querySelector('[data-f="'+byKey+'"]') : null;
              var v = cell ? String(cell.value||'') : '';
              tr.classList.toggle('st-tree-hit', isSel && v === code);
              tr.classList.toggle('st-tree-dim', isSel && v !== code);
            });
          });
        });
      })
      .catch(function(){ host.remove(); });
  });
  function countNodes(ns){ var c=0; (ns||[]).forEach(function(n){ c += 1 + countNodes(n.children||[]); }); return c; }
  function buildNodes(ns, depth){
    return (ns||[]).map(function(n){
      var kids = (n.children||[]);
      return '<div class="st-tree-n" data-code="'+String(n.code||'')+'" style="padding-left:'+(6+depth*14)+'px" title="'+(n.name||'')+'">'
        + (kids.length? '<i class="st-tree-ar">▸</i>' : '<i class="st-tree-ar st-leaf">·</i>')
        + '<span>'+String(n.name||'')+'</span></div>'
        + (kids.length? '<div class="st-tree-kids">'+buildNodes(kids, depth+1)+'</div>' : '');
    }).join('');
  }
}
(function(){
  function bind(){
    if(window.__stTreeBound){ return; }
    window.__stTreeBound = 1;
    stTreeMount(document);
    document.addEventListener('click', function(ev){
      var t = ev.target;
      if(t && t.classList && t.classList.contains('st-add')){ setTimeout(function(){ stTreeMount(document); }, 0); }
    }, false);
  }
  if(document.readyState === 'loading'){ document.addEventListener('DOMContentLoaded', bind); } else { bind(); }
})();
function stDynFilterInit(root){
  var scope = root || document;
  scope.querySelectorAll('.subtable select[data-dyn-from]').forEach(function(sel){
    var from = sel.getAttribute('data-dyn-from');
    if(!from){ return; }
    var tr = sel.closest('tr'); if(!tr){ return; }
    var src = tr.querySelector('[data-f="'+from+'"]');
    var apply = function(){
      var want = src ? String(src.value||'').trim() : '';
      Array.prototype.slice.call(sel.options).forEach(function(op){
        var when = op.getAttribute('data-when');
        if(!when){ op.hidden = false; return; }
        op.hidden = (want !== '' && when !== want);
      });
      /* 若当前值已被过滤掉 ⇒ 清空（防提交无效值） */
      var cur = sel.selectedOptions && sel.selectedOptions[0];
      if(cur && cur.hidden){ sel.value = ''; }
    };
    if(src){
      src.addEventListener('change', apply);
      src.addEventListener('input', apply);
    }
    apply();
  });
}
(function(){
  function bind(){
    if(window.__stDynBound){ return; }
    window.__stDynBound = 1;
    stDynFilterInit(document);
    /* 动态新增行后也需初始化（addRow 会用 cloneNode） */
    document.addEventListener('click', function(ev){
      var t = ev.target;
      if(t && t.classList && t.classList.contains('st-add')){ setTimeout(function(){ stDynFilterInit(document); }, 0); }
    }, false);
  }
  if(document.readyState === 'loading'){ document.addEventListener('DOMContentLoaded', bind); } else { bind(); }
})();
function stPage(btn, dir){
  var bar = btn.closest('.st-pagebar');
  var sub = bar.closest('.subcard');
  var cur = parseInt(sub.getAttribute('data-pg-cur')||'1',10);
  stPageGo(sub, cur + dir);
}
function stPageGo(sub, pg){
  var size = parseInt(sub.getAttribute('data-pg-size')||'0',10);
  if(size<=0) return;
  var tbody = sub.querySelector('.st-body');
  var rows = tbody.querySelectorAll('.st-row');
  var total = rows.length;
  var pages = Math.max(1, Math.ceil(total/size));
  pg = Math.min(Math.max(1, pg), pages);
  sub.setAttribute('data-pg-cur', pg);
  rows.forEach(function(tr, i){
    var rp = Math.floor(i/size)+1;
    tr.classList.toggle('st-hide', rp !== pg);
  });
  var bar = sub.querySelector('.st-pagebar');
  if(!bar) return;
  var prev=bar.querySelector('.st-pg-prev'), next=bar.querySelector('.st-pg-next');
  if(prev) prev.disabled = pg<=1;
  if(next) next.disabled = pg>=pages;
  var curEl=bar.querySelector('.st-pg-cur');  if(curEl) curEl.textContent = pg;
  var totEl=bar.querySelector('.st-pg-tot');  if(totEl) totEl.textContent = pages;
  var rowsEl=bar.querySelector('.st-pg-rows'); if(rowsEl) rowsEl.textContent = total;
}
function stPageRefresh(tbody){
  var sub = tbody.closest('.subcard');
  if(!sub || !sub.getAttribute('data-pg-size')) return;
  stPageGo(sub, parseInt(sub.getAttribute('data-pg-cur')||'1',10));
}
/* 🧱 S2 块化打印：sum_pos=page 的子表按每页行数切块（表头+本页行+页尾小计），块间强制分页，末页总计 */
var _stBlocks = null;
window.addEventListener('beforeprint', stBeforePrint);
window.addEventListener('afterprint', stAfterPrint);
function stBeforePrint(){
  _stBlocks = [];
  document.querySelectorAll('.subcard[data-sum-pos="page"]').forEach(function(sub){
    var size = parseInt(sub.getAttribute('data-pg-size')||'0',10);
    if(size<=0) size = 15;
    var tbody = sub.querySelector('.st-body');
    if(!tbody) return;
    var rows = Array.prototype.slice.call(tbody.querySelectorAll('.st-row'));
    if(!rows.length) return;
    var sumFields = (sub.getAttribute('data-sums')||'').split(',').filter(Boolean);
    var colCount = (sub.querySelector('.subtable thead th') ? sub.querySelectorAll('.subtable thead th').length : 2);
    var block = { sub: sub, holder: document.createElement('div'), tables: [] };
    sub.insertBefore(block.holder, sub.querySelector('.subtable'));
    for(var i=0;i<rows.length;i+=size){
      var table = document.createElement('table');
      table.className = 'subtable';
      table.style.cssText = 'width:100%;border-collapse:collapse;font-size:12px';
      var th0 = sub.querySelector('.subtable thead');
      if(th0) table.appendChild(th0.cloneNode(true));
      var b = document.createElement('tbody');
      rows.slice(i, i+size).forEach(function(tr){ b.appendChild(tr); });
      table.appendChild(b);
      if(sumFields.length){
        var tf = document.createElement('tfoot');
        var tr2 = document.createElement('tr');
        var td2 = document.createElement('td');
        td2.colSpan = colCount;
        td2.style.cssText = 'padding:6px 10px;text-align:right;font-weight:600;background:#FAEEDA;border-top:1px solid #EF9F27';
        var sums = sumFields.map(function(f){
          var t=0;
          b.querySelectorAll('.st-row').forEach(function(r){
            var el=r.querySelector('.st-calc[data-calc="'+f+'"]');
            if(el && el.textContent!==''){ t+=parseFloat(el.textContent)||0; }
            else { var inp=r.querySelector('input[data-f="'+f+'"]'); if(inp){ t+=parseFloat(inp.value)||0; } }
          });
          var lbl = sub.querySelector('.st-sum[data-sum="'+f+'"]');
          var lname = lbl ? (lbl.parentNode.textContent||'').replace(/\d|：/g,'').trim() : f;
          return lname+'='+(Math.round(t*100)/100);
        });
        var last = i+size >= rows.length;
        td2.textContent = (last ? '总计' : '本页小计') + '：' + sums.join('   ');
        tr2.appendChild(td2);
        tf.appendChild(tr2);
        table.appendChild(tf);
      }
      block.holder.appendChild(table);
      if(i+size < rows.length){
        var pb = document.createElement('div');
        pb.style.cssText = 'break-after:page;page-break-after:always;height:0';
        block.holder.appendChild(pb);
      }
    }
    block.tables = block.holder.children;
    var tbl0 = sub.querySelector('.subtable'); if(tbl0) tbl0.style.display = 'none';
    var bar = sub.querySelector('.st-pagebar'); if(bar) bar.style.display = 'none';
    _stBlocks.push(block);
  });
}
function stAfterPrint(){
  if(!_stBlocks) return;
  _stBlocks.forEach(function(b){
    var sub = b.sub;
    var tbl0 = sub.querySelector('.subtable'); if(tbl0) tbl0.style.display = '';
    var bar = sub.querySelector('.st-pagebar'); if(bar) bar.style.display = '';
    var tbody = sub.querySelector('.st-body');
    if(tbody){
      var all = [];
      Array.prototype.forEach.call(b.holder.querySelectorAll('.st-row'), function(tr){ all.push(tr); });
      all.forEach(function(tr){ tbody.appendChild(tr); });
      stReindex(tbody); stSumAll(tbody); stPageRefresh(tbody);
    }
    b.holder.remove();
  });
  _stBlocks = null;
}
document.querySelectorAll('.st-body').forEach(function(tb){
  var subKey = tb.getAttribute('data-sub');
  tb.addEventListener('input', function(ev){
    var tr = ev.target.closest('.st-row'); if(!tr) return;
    stCalcRow(tr, subKey); stSumAll(tb);
  });
  tb.querySelectorAll('.st-row').forEach(function(tr){ stCalcRow(tr, subKey); });
  stSumAll(tb);
  if(tb.closest('.subcard') && tb.closest('.subcard').getAttribute('data-pg-size')) stPageGo(tb.closest('.subcard'), 1);
});

/* ============ 🤖 AI 辅助录入 ============ */
function aiStatus(s){ var el=document.getElementById('ai-status'); if(el) el.textContent=s; }

/* ═══ T2（触感通 2026-09-13）AI 交互三态（加载 / 空 / 错）+ aria-live + 防重复提交 ═══
   背景：老路「都不是弹出窗口」的体验面之一 —— 点下去【无任何反馈】；且无加载态可重复点击。
   载体：assets/toast.js 已在 L872 加载（零新依赖）；#ai-status 补 aria-live 供屏幕阅读器播报。 */
var __aiBusy=0;                       /* 并发门：>0 时按钮禁用，防重复提交 */
function aiBusy(on, btnSel){
  __aiBusy += on ? 1 : -1;
  if(__aiBusy<0) __aiBusy=0;
  var busy = __aiBusy>0;
  [].slice.call(document.querySelectorAll(btnSel||'.ff-ai-bar .ai-btn, .ai-bar .ai-btn')).forEach(function(b){
    b.classList.toggle('ai-btn-busy', busy);
    if(busy){ b.setAttribute('aria-busy','true'); } else { b.removeAttribute('aria-busy'); }
  });
  return busy;
}
/* 三态统一出口：kind = 'loading' | 'empty' | 'error' | 'ok' */
function aiFeedback(kind, msg){
  var icon = {loading:'⏳', empty:'📭', error:'❌', ok:'✅'}[kind] || '';
  aiStatus(icon + ' ' + msg);
  /* 视觉主反馈走 toast（角落小字仅作持久留痕） */
  try{
    if(typeof toast === 'function'){
      var isErr = (kind==='error');
      if(kind==='loading'){ /* 加载态不弹 toast，避免噪音；状态由按钮 spinner + status 承担 */ }
      else { toast(icon + ' ' + msg, isErr); }
    }
  }catch(e){}
}
/* 加载态：按钮内联 spinner（CSS .ai-btn-busy，纯 CSS，零依赖） */
function aiLoadingStart(btnSel){ return aiBusy(true, btnSel); }
function aiLoadingEnd(btnSel){ return aiBusy(false, btnSel); }
var aiOkFn=null;
function aiModal(title, bodyHtml, okText, okFn){
  aiOkFn=okFn;
  /* ♿ T2（触感通 2026-09-13）交互域加固：
     ① role=dialog / aria-modal / aria-labelledby —— 屏幕阅读器识别为对话框
     ② .ai-modal-mask 类 + 命名空间化 Esc —— 原实现只挂行内 style、无 role、无焦点管理、无 Esc
     ③ 焦点管理 —— 打开时把焦点移入首个可聚焦元素，关闭时归还给触发元素
     ④ 遮罩点击关闭 / 关闭按钮带 aria-label */
  var prevFocus=document.activeElement;
  var mk='<div id="ai-modal" class="ai-modal-mask" role="dialog" aria-modal="true" aria-labelledby="ai-modal-title" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:120"><div class="ai-modal-box" style="background:var(--white);border-radius:14px;padding:18px;width:520px;max-height:86vh;overflow:auto">';
  mk+='<div style="display:flex;align-items:center;margin-bottom:12px"><h3 id="ai-modal-title" style="margin:0;font-size:15px">'+title+'</h3><span style="flex:1"></span><button type="button" class="ai-modal-x" aria-label="关闭对话框" onclick="aiModalClose()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
  mk+=bodyHtml;
  mk+='<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px"><button type="button" onclick="aiModalClose()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button><button type="button" id="ai-ok" onclick="if(aiOkFn){try{aiOkFn();}catch(e){aiStatus(\'❌ 操作失败\');aiModalClose();}}" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">'+okText+'</button></div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
  var m=document.getElementById('ai-modal');
  /* 遮罩点击（仅点在遮罩本身）关闭 */
  m.addEventListener('mousedown',function(e){ if(e.target===m) aiModalClose(); });
  /* Esc 关闭最顶层（AI 弹窗）*/
  document.addEventListener('keydown',aiModalEsc,true);
  /* 焦点移入 */
  var f=m.querySelector('button,#ai-ok,[href],input,select,textarea');
  if(f) try{ f.focus(); }catch(e){}
  aiModal._prevFocus=prevFocus;
  return m;
}
function aiModalEsc(e){
  if(e.key!=='Escape'&&e.keyCode!==27) return;
  if(!document.getElementById('ai-modal')) return;
  e.preventDefault(); e.stopPropagation();
  aiModalClose();
}
function aiModalClose(){
  var m=document.getElementById('ai-modal');
  if(!m) return;
  if(!aiOkFn){} /* okFn 由调用方持有，关闭不触发 */
  m.remove();
  document.removeEventListener('keydown',aiModalEsc,true);
  /* 焦点归还触发元素（a11y 常规） */
  var p=aiModal._prevFocus;
  if(p&&typeof p.focus==='function') try{ p.focus(); }catch(e){}
  aiModal._prevFocus=null;
}
function aiPost(payload, done){
  /* ① 加载态：三态齐 —— 写入 status + 按钮 busy（防重复点击并发请求） */
  aiFeedback('loading','AI 分析中…');
  aiLoadingStart();
  fetch('/api/forms/ai-extract',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(Object.assign({form:FORM_CODE},payload))})
    .then(function(r){return r.json();}).then(function(j){
      /* ② 错态 */
      if(!j.ok){ aiFeedback('error',(j.error||'AI 提取失败')); if(done) done(j); return; }
      var n=fillResult(j);
      /* ③ 空态 / ④ 成功态（可区分） */
      if(n>0){ showAiDraftBar(n); aiFeedback('ok','已填充 '+n+' 处——AI 只出草案，请确认或撤销（保存=确认）'); }
      else { aiFeedback('empty','未识别到可填充字段，可手动调整或换一种输入'); }
      if(done) done(j);
    }).catch(function(e){ aiFeedback('error','网络错误：'+(e&&e.message||'请求失败')); })
    .then(function(){ aiLoadingEnd(); });   /* 终态一律解除 busy（含失败路径） */
}
/* 🤖 AI 草案态：AI 填充 = 草案（高亮+可撤销），保存/确认后才算正式（核心范式界面化） */
var __aiDraft=[]; /* [{el, old}] */
function aiDraftMark(el, oldVal){
  if(!el) return;
  __aiDraft.push({el:el, old:oldVal});
  el.classList.add('ai-draft');
}
function showAiDraftBar(n){
  var old=document.getElementById('ai-draft-bar');
  if(old) old.remove();
  var bar=document.createElement('div');
  bar.id='ai-draft-bar';
  bar.innerHTML='🤖 <b>AI 草案（'+n+' 处）</b><span style="flex:1">黄色高亮 = AI 填入，待人工确认</span>'
    +'<button class="draft-ok" onclick="confirmAiDraft()">✅ 全部确认</button>'
    +'<button class="draft-undo" onclick="undoAiDraft()">↩ 撤销</button>';
  var st=document.getElementById('ai-status');
  (st ? st.parentNode : document.querySelector('.ai-bar')).appendChild(bar);
}
function confirmAiDraft(){
  __aiDraft.forEach(function(d){ d.el.classList.remove('ai-draft'); });
  __aiDraft=[];
  var b=document.getElementById('ai-draft-bar'); if(b) b.remove();
  aiStatus('✅ AI 草案已确认（保存后生效）');
}
function undoAiDraft(){
  __aiDraft.forEach(function(d){ d.el.value=d.old; d.el.classList.remove('ai-draft'); d.el.dispatchEvent(new Event('input',{bubbles:true})); });
  __aiDraft=[];
  var b=document.getElementById('ai-draft-bar'); if(b) b.remove();
  aiStatus('↩ 已撤销 AI 草案');
}
/* 保存 = 人工确认：提交时清除草案视觉（值随表单正常提交） */
(function(){
  var f=document.getElementById('form');
  if(!f) return;
  f.addEventListener('submit', function(){ __aiDraft.forEach(function(d){ d.el.classList.remove('ai-draft'); }); __aiDraft=[]; });
})();
/* 📝 草稿自动保存（2026-08-16 · 小八简化方案：localStorage + 5s 节流，零后端零新表）——仅新表单 */
(function(){
  var editId=0, ei=document.querySelector('#form [name=edit_id]');
  if(ei) editId=parseInt(ei.value||'0',10)||0;
  if(editId>0) return; /* 编辑已有记录不存草稿（库里有兜底） */
  var KEY='draft_'+FORM_CODE+'_new';
  var serialize=function(){
    var o={};
    document.querySelectorAll('#form input:not([type=hidden]):not([type=file]):not([type=checkbox]):not([type=radio]), #form select, #form textarea').forEach(function(el){
      if(el.name && el.name!=='act') o[el.name]=el.value;
    });
    return JSON.stringify(o);
  };
  var restore=function(str){
    var o={}; try{ o=JSON.parse(str||'{}'); }catch(e){ return 0; }
    var n=0;
    Object.keys(o).forEach(function(k){
      if(k.indexOf('_subs')===0) return;
      var el=document.querySelector('#form [name="'+k+'"]');
      if(el){ el.value=o[k]; el.dispatchEvent(new Event('input',{bubbles:true})); n++; }
    });
    return n;
  };
  /* 恢复 */
  try{
    var saved=localStorage.getItem(KEY);
    if(saved){
      var n=restore(saved);
      if(n>0) toast('📝 已恢复未保存草稿（'+n+' 字段），请核对后保存');
    }
  }catch(e){}
  /* 5s 节流保存 */
  setInterval(function(){
    try{ localStorage.setItem(KEY, serialize()); }catch(e){}
  }, 5000);
  /* 提交即清草稿 */
  var f=document.getElementById('form');
  if(f) f.addEventListener('submit', function(){ try{ localStorage.removeItem(KEY); }catch(e){} });
})();
/* 🎯 必填字段级红标（2026-08-16）：原生校验捕获 invalid → 逐字段红标 + 滚动定位 + 顶部汇总，替代浏览器气泡 */
(function(){
  var f=document.getElementById('form');
  if(!f) return;
  var clearErr=function(el){
    el.classList.remove('f-err');
    var fld=el.closest('.field'); if(fld) fld.classList.remove('f-err');
  };
  f.addEventListener('invalid', function(e){
    var el=e.target;
    if(!el || !el.matches('input,select,textarea')) return;
    e.preventDefault(); /* 禁浏览器气泡 */
    el.classList.add('f-err');
    var fld=el.closest('.field'); if(fld) fld.classList.add('f-err');
  }, true);
  f.addEventListener('input', function(e){ if(e.target && e.target.matches('.f-err')) clearErr(e.target); }, true);
  f.addEventListener('change', function(e){ if(e.target && e.target.matches('.f-err')) clearErr(e.target); }, true);
  f.addEventListener('submit', function(e){
    var errs=f.querySelectorAll('.f-err');
    if(errs.length){
      e.preventDefault();
      var first=errs[0];
      first.scrollIntoView({behavior:'smooth', block:'center'});
      first.focus({preventScroll:true});
      toast('请填写 ' + errs.length + ' 个必填字段（已红标定位）');
      return false;
    }
  });
})();
function fmtDate(s){
  if(!s) return '';
  s=String(s).trim();
  if(/^\d{4}-\d{2}-\d{2}/.test(s)) return s.slice(0,10);
  var m=s.match(/(\d{4})[年\/.\-](\d{1,2})[月\/.\-](\d{1,2})/);
  if(m) return m[1]+'-'+('0'+m[2]).slice(-2)+'-'+('0'+m[3]).slice(-2);
  m=s.match(/(\d{1,2})[月\/.](\d{1,2})日?/);
  if(m){ var y=new Date().getFullYear(); return y+'-'+('0'+m[1]).slice(-2)+'-'+('0'+m[2]).slice(-2); }
  return '';
}
function fillResult(j){
  var n=0;
  var fields=j.fields||{};
  Object.keys(fields).forEach(function(k){
    var el=document.querySelector('[name="'+k+'"]');
    if(!el) return;
    var v=(fields[k]===null||fields[k]===undefined)?'':String(fields[k]);
    var oldVal=el.value;
    if(el.tagName==='SELECT'){ var hit=false; for(var i=0;i<el.options.length;i++){ if(el.options[i].value===v){ el.selectedIndex=i; hit=true; break; } } if(!hit) el.selectedIndex=0; }
    else if(el.tagName==='INPUT' && el.type==='date'){ el.value=fmtDate(v); }
    else { el.value=v; }
    aiDraftMark(el, oldVal); /* 🤖 草案态 */
    el.dispatchEvent(new Event('input',{bubbles:true}));
    n++;
  });
  var subs=j.sub||{};
  Object.keys(subs).forEach(function(sk){ n+=fillSub(sk, subs[sk]); });
  return n;
}
function fillSub(subKey, rows){
  var tbody=document.querySelector('.subcard[data-sub="'+subKey+'"] .st-body');
  if(!tbody||!rows||!rows.length) return 0;
  while(tbody.querySelectorAll('.st-row').length>1){ var lr=tbody.querySelector('.st-row:last-child'); lr.parentNode.removeChild(lr); }
  var first=tbody.querySelector('.st-row');
  fillSubRow(first, rows[0]);
  for(var i=1;i<rows.length;i++){
    addRow(tbody.closest('table').querySelector('.st-add'));
    var trs=tbody.querySelectorAll('.st-row');
    fillSubRow(trs[trs.length-1], rows[i]);
  }
  stSumAll(tbody);
  stPageRefresh(tbody);
  return rows.length;
}
function fillSubRow(tr, row){
  Object.keys(row).forEach(function(fk){
    var inp=tr.querySelector('input[data-f="'+fk+'"]');
    if(inp){ var old=inp.value; inp.value=(row[fk]===null||row[fk]===undefined)?'':String(row[fk]); aiDraftMark(inp, old); }
  });
  var sk=tr.closest('.st-body').getAttribute('data-sub');
  stCalcRow(tr, sk);
}

/* ============ 📄 富文本 A4：字段套打 · AI 润色 · 像素级打印 · 模板 ============ */
function rtBar(box){ return box.querySelector('.rt-bar'); }
function rtEditor(box){ return box.querySelector('.rt-editor'); }
function rtTextarea(box){ return box.querySelector('textarea'); }
function syncRtAll(){ document.querySelectorAll('.rt-box').forEach(function(b){ rtTextarea(b).value = rtEditor(b).innerHTML; }); }
/* 🧱 biz 初始化：关注分析统计 */
document.addEventListener('DOMContentLoaded', function(){ setTimeout(bizFillStats, 300); });
document.addEventListener('input', function(ev){ if(ev.target.closest('.biz-sec')) bizFillStats(); });
document.addEventListener('change', function(ev){ if(ev.target.closest('.biz-sec')) bizFillStats(); });
function rtFocus(bar){
  var ed = bar.closest('.rt-box').querySelector('.rt-editor');
  ed.focus();
  var sel = window.getSelection();
  if(sel.rangeCount===0){ var r=document.createRange(); r.selectNodeContents(ed); r.collapse(false); sel.addRange(r); }
}
document.addEventListener('click', function(ev){
  var b = ev.target.closest ? ev.target.closest('.rt-b') : null;
  if(!b) return;
  var box = b.closest('.rt-box'), ed = rtEditor(box);
  var cmd = b.getAttribute('data-cmd'), block = b.getAttribute('data-block'), fn = b.getAttribute('data-fn');
  if(cmd){ rtFocus(rtBar(box)); document.execCommand(cmd); syncRtAll(); }
  else if(block){ rtFocus(rtBar(box)); document.execCommand('formatBlock', false, block === 'p' ? 'p' : block); syncRtAll(); }
  else if(fn === 'fontsize'){ return; }
  else if(fn === 'table'){ rtFocus(rtBar(box)); var html='<table><tr><td>内容</td><td>内容</td></tr><tr><td>内容</td><td>内容</td></tr></table><p><br></p>'; document.execCommand('insertHTML', false, html); syncRtAll(); }
  else if(fn === 'link'){ rtFocus(rtBar(box)); var u=prompt('链接地址：','https://'); if(u) document.execCommand('createLink', false, u); syncRtAll(); }
  else if(fn === 'image'){ rtFocus(rtBar(box)); var iu=prompt('图片 URL：',''); if(iu) document.execCommand('insertImage', false, iu); syncRtAll(); }
  else if(fn === 'hr'){ rtFocus(rtBar(box)); document.execCommand('insertHorizontalRule'); syncRtAll(); }
  else if(fn === 'field'){ rtInsertField(box); }
  else if(fn === 'polish'){ rtPolish(box); }
  else if(fn === 'print'){ rtPrint(box); }
  else if(fn === 'tpl'){ rtTpl(box); }
});
document.addEventListener('change', function(ev){
  if(ev.target.classList && ev.target.classList.contains('rt-size')){
    var box = ev.target.closest('.rt-box'), ed = rtEditor(box);
    var v = ev.target.value; if(!v) return;
    rtFocus(rtBar(box)); document.execCommand('fontSize', false, '7'); // 占位，实际用字号 span
    // 用 fontName 兼容方式设置字号
    try{ document.execCommand('fontSize', false, v === '12' ? '1' : v === '14' ? '2' : v === '16' ? '3' : v === '18' ? '4' : v === '20' ? '5' : v === '24' ? '6' : '7'); }catch(e){}
    syncRtAll();
  }
});
/* 📌 插入表单字段占位符 */
function rtInsertField(box){
  var mk='<div id="rtf-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:130"><div style="background:var(--white);border-radius:14px;padding:18px;width:420px">';
  mk+='<h3 style="margin:0 0 10px;font-size:15px">📌 插入表单字段</h3>';
  mk+='<div style="font-size:11px;color:#8A6116;background:#FAEEDA;border-radius:8px;padding:8px 10px;margin-bottom:10px">点击字段插入占位符 <code>{{字段}}</code>，打印时自动替换为表单中填写的值（合同模板套打）</div>';
  mk+='<div style="max-height:300px;overflow:auto;display:flex;flex-direction:column;gap:4px">';
  RT_FIELDS.forEach(function(f){
    mk+='<button onclick="rtIns(\''+f.field+'\',\''+f.label.replace(/'/g,"\\'")+'\')" style="text-align:left;padding:7px 12px;border:1px solid var(--line-2);border-radius:8px;background:var(--white);cursor:pointer;font-size:13px">'+f.label+' <code style="color:#B08628;font-size:11px">&#123;&#123;'+f.field+'&#125;&#125;</code></button>';
  });
  mk+='</div><div style="margin-top:12px;display:flex;justify-content:flex-end"><button onclick="document.getElementById(\'rtf-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">关闭</button></div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
  document.getElementById('rtf-modal').__box = box;
}
function rtIns(field, label){
  var box = document.querySelector('#rtf-modal').__box;
  document.getElementById('rtf-modal').remove();
  var ed = rtEditor(box); ed.focus();
  var html='<span class="rt-ph" data-field="'+field+'" contenteditable="false">&#123;&#123;'+label+'&#125;&#125;</span>&nbsp;';
  document.execCommand('insertHTML', false, html);
  syncRtAll();
}
/* ✨ AI 润色（段落级保结构） */
function rtPolish(box){
  var ed = rtEditor(box);
  var paras = [];
  ed.querySelectorAll('p,h1,h2,h3,li,div').forEach(function(el){
    var t = (el.innerText||'').trim();
    if(t) paras.push({el:el, text:t});
  });
  if(!paras.length){ toast('没有可润色的内容'); return; }
  var raw = paras.map(function(p){ return p.text; }).join('\n\n');
  var btn = box.querySelector('.rt-b[data-fn="polish"]'); btn.textContent='⏳ 润色中…'; btn.style.opacity=.5;
  fetch('/api/forms/ai-polish',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({text:raw, tone:'正式'})})
    .then(function(r){return r.json();}).then(function(j){
      btn.textContent='✨ AI 润色'; btn.style.opacity=1;
      if(!j.ok){ toast(j.error||'润色失败'); return; }
      var out = (j.text||'').split(/\n{2,}/).map(function(s){return s.trim();}).filter(Boolean);
      if(out.length === paras.length){
        paras.forEach(function(p, i){ p.el.textContent = out[i]; });
      } else {
        // 段落数不匹配 → 整文替换
        ed.innerHTML = out.map(function(s){ return '<p>' + s.replace(/&/g,'&amp;').replace(/</g,'&lt;') + '</p>'; }).join('');
      }
      syncRtAll();
      toast('✅ 润色完成（已按段落回填）');
    }).catch(function(){ btn.textContent='✨ AI 润色'; btn.style.opacity=1; toast('网络错误'); });
}
/* 🖨 像素级 A4 打印（占位符替换为表单值） */
function rtPrint(box){
  var ed = rtEditor(box);
  // 克隆内容并替换占位符
  var clone = ed.cloneNode(true);
  var filled = 0;
  clone.querySelectorAll('.rt-ph[data-field]').forEach(function(ph){
    var f = ph.getAttribute('data-field');
    var src = document.querySelector('[name="'+f+'"]');
    var v = src ? (src.value || '') : '';
    if(v !== ''){ var tn = document.createTextNode(v); ph.parentNode.replaceChild(tn, ph); filled++; }
  });
  var bodyHtml = clone.innerHTML;
  // 页面设置（localStorage 按字段）
  var paper = JSON.parse(localStorage.getItem('rt_paper_'+box.getAttribute('data-field')) || '{}');
  var size = paper.size || 'A4';
  var orient = paper.orient || 'port';
  var margin = paper.margin || '15mm 13mm';
  var cssSize = orient === 'land' ? 'A4 landscape' : size;
  var iframe = document.createElement('iframe');
  iframe.style.cssText = 'position:fixed;right:-9999px;bottom:0;width:0;height:0;border:0';
  document.body.appendChild(iframe);
  var doc = iframe.contentDocument || iframe.contentWindow.document;
  doc.open();
  doc.write('<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
    + '@page{size:' + cssSize + ';margin:' + margin + '}'
    + 'html,body{margin:0;padding:0;color:#000;font-family:"宋体",SimSun,"微软雅黑",serif;font-size:14px;line-height:1.8}'
    + 'h1{font-size:22px}h2{font-size:18px}h3{font-size:16px}'
    + 'table{border-collapse:collapse;width:100%}td,th{border:1px solid #999;padding:5px 9px}'
    + '.rt-ph{display:inline-block;color:#333;background:none;border:1px solid #999;padding:0 6px;font-weight:normal}'
    + '</style></head><body>' + bodyHtml + '</body></html>');
  doc.close();
  iframe.onload = function(){
    setTimeout(function(){
      iframe.contentWindow.focus();
      iframe.contentWindow.print();
      setTimeout(function(){ iframe.remove(); }, 1000);
    }, 200);
  };
  if(filled) toast('已将 ' + filled + ' 个字段值套打到文档');
  /* 页面设置弹窗（打印前可调）——首次打印提示即可，后续在工具栏外设置 */
}
/* 📋 模板：保存 / 套用（localStorage） */
function rtTpl(box){
  var ed = rtEditor(box);
  var key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {};
  try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  var names = Object.keys(tpls);
  var mk='<div id="rtt-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:130"><div style="background:var(--white);border-radius:14px;padding:18px;width:440px">';
  mk+='<h3 style="margin:0 0 10px;font-size:15px">📋 文档模板</h3>';
  mk+='<div style="display:flex;gap:8px;margin-bottom:12px"><input id="rtt-name" placeholder="模板名称（如 采购合同模板）" style="flex:1;padding:7px;border:1px solid var(--line-2);border-radius:8px;font-size:13px">';
  mk+='<button onclick="rtTplSave()" style="padding:7px 14px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">💾 存为模板</button></div>';
  mk+='<div style="max-height:260px;overflow:auto;display:flex;flex-direction:column;gap:4px">';
  if(!names.length) mk+='<div style="color:var(--sub);font-size:12px;text-align:center;padding:16px">暂无模板 — 编辑好内容后存为模板，套用即可快速生成合同/文档</div>';
  names.forEach(function(nm){
    mk+='<div style="display:flex;align-items:center;gap:6px;border:1px solid var(--line-2);border-radius:8px;padding:6px 10px"><span style="flex:1;font-size:13px">📄 '+nm+'</span>';
    mk+='<button onclick="rtTplUse(\''+nm.replace(/'/g,"\\'")+'\')" style="padding:4px 10px;background:var(--brand2);color:var(--white);border:none;border-radius:6px;cursor:pointer;font-size:11px">套用</button>';
    mk+='<button onclick="rtTplDel(\''+nm.replace(/'/g,"\\'")+'\')" style="padding:4px 8px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删</button></div>';
  });
  mk+='</div><div style="margin-top:12px;display:flex;justify-content:flex-end"><button onclick="document.getElementById(\'rtt-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">关闭</button></div></div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
  document.getElementById('rtt-modal').__box = box;
}
function rtTplBox(){ return document.getElementById('rtt-modal').__box; }
function rtTplSave(){
  var nm = document.getElementById('rtt-name').value.trim();
  if(!nm){ toast('请输入模板名称'); return; }
  var box = rtTplBox(), key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {}; try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  tpls[nm] = rtEditor(box).innerHTML;
  localStorage.setItem(key, JSON.stringify(tpls));
  toast('✅ 已保存模板「' + nm + '」'); rtTpl(box);
}
function rtTplUse(nm){
  if(!confirm('套用模板将覆盖当前内容，确认？')) return;
  var box = rtTplBox(), key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {}; try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  if(!tpls[nm]){ toast('模板不存在'); return; }
  rtEditor(box).innerHTML = tpls[nm];
  syncRtAll();
  document.getElementById('rtt-modal').remove();
  toast('✅ 已套用模板');
}
function rtTplDel(nm){
  var box = rtTplBox(), key = RT_TPL_KEY + '_' + box.getAttribute('data-field');
  var tpls = {}; try{ tpls = JSON.parse(localStorage.getItem(key) || '{}'); }catch(e){}
  delete tpls[nm];
  localStorage.setItem(key, JSON.stringify(tpls));
  rtTpl(box);
}

/* ============ 💬 评论区（小星星评价） ============ */
function esc(s){ var d=document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
var cmRecordId = 0, cmRating = 0, cmMe = '';
function starsHtml(rating, ro){
  var h = '<span class="stars' + (ro ? ' ro' : '') + '" style="font-size:' + (ro ? '14px' : '20px') + '">';
  for (var i = 1; i <= 5; i++) { h += '<i class="' + (i <= rating ? 'on' : '') + '">★</i>'; }
  h += '</span>';
  return h;
}
function openComments(recordId, title){
  cmRecordId = recordId; cmRating = 0;
  var mk = '<div id="cm-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:140"><div style="background:var(--white);border-radius:14px;padding:18px;width:560px;max-height:86vh;display:flex;flex-direction:column">';
  mk += '<div style="display:flex;align-items:center;gap:8px;margin-bottom:4px"><h3 style="margin:0;font-size:15px">💬 评论区</h3><code style="background:#f4f4f4;padding:2px 8px;border-radius:5px;font-size:12px">' + esc(title) + '</code><span id="cm-avg" style="font-size:12px;color:#B08628"></span><span style="flex:1"></span>';
  mk += '<button onclick="document.getElementById(\'cm-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
  mk += '<div id="cm-list" style="flex:1;overflow-y:auto;min-height:120px;max-height:44vh;margin:8px 0;display:flex;flex-direction:column;gap:8px"></div>';
  mk += '<div style="border-top:1px solid #F0EFEC;padding-top:10px">';
  mk += '<div style="display:flex;align-items:center;gap:10px;margin-bottom:8px"><span style="font-size:12px;color:#8A6116">我的评价</span><span id="cm-stars" style="cursor:pointer;font-size:22px">' + starsHtml(0, false) + '</span><span id="cm-rating-txt" style="font-size:12px;color:var(--warm-gray)">点星打分（选填）</span></div>';
  mk += '<div style="display:flex;gap:8px;align-items:flex-end"><textarea id="cm-text" rows="2" placeholder="写下评审意见…" style="flex:1;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px;resize:vertical"></textarea>';
  mk += '<button onclick="postComment()" style="padding:8px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer;font-size:13px;white-space:nowrap">发表</button></div></div>';
  mk += '</div></div>';
  document.body.insertAdjacentHTML('beforeend', mk);
  // 星级点选（事件委托：重建 innerHTML 后监听不丢失）
  var starBox = document.getElementById('cm-stars');
  starBox.addEventListener('click', function(ev){
    var ic = ev.target.closest ? ev.target.closest('i') : null;
    if (!ic) return;
    var idx = Array.prototype.indexOf.call(starBox.querySelectorAll('i'), ic);
    if (idx < 0) return;
    cmRating = idx + 1;
    starBox.querySelectorAll('i').forEach(function(x, j){ x.classList.toggle('on', j <= idx); });
    document.getElementById('cm-rating-txt').textContent = cmRating + ' 星';
  });
  loadComments();
}
function loadComments(){
  fetch('/api/forms/comments?form=' + encodeURIComponent(FORM_CODE) + '&record_id=' + cmRecordId)
    .then(function(r){ return r.json(); }).then(function(j){
      if (!j.ok) return;
      var avgEl = document.getElementById('cm-avg');
      avgEl.innerHTML = j.count ? '&nbsp;·&nbsp;' + starsHtml(Math.round(j.avg), true) + ' ' + j.avg + '（' + j.count + ' 条）' : '';
      var list = document.getElementById('cm-list');
      if (!j.comments.length) { list.innerHTML = '<div style="text-align:center;color:var(--warm-gray);font-size:12px;padding:20px">暂无评论 — 来打颗星说两句吧 ⭐</div>'; return; }
      list.innerHTML = j.comments.map(function(c){
        var h = '<div style="border:1px solid #F0EFEC;border-radius:10px;padding:8px 10px;background:#FAFBFA">';
        h += '<div style="display:flex;align-items:center;gap:8px;font-size:12px"><b>👤 ' + esc(c.created_by) + '</b>' + starsHtml((c.rating || 0), true) + '<span style="flex:1"></span><span style="color:var(--warm-gray);font-size:11px">' + esc(c.created_at || '') + '</span>';
        if (c.created_by === cmMe) { h += '<button onclick="delComment(' + c.id + ')" style="padding:2px 8px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删</button>'; }
        h += '</div><div style="font-size:13px;margin-top:4px;color:#2C2C2A;white-space:pre-wrap">' + esc(c.content || '') + '</div></div>';
        return h;
      }).join('');
    });
}
function postComment(){
  var content = document.getElementById('cm-text').value.trim();
  if (!content && !cmRating) { toast('写点内容或打个星吧'); return; }
  fetch('/api/forms/comments', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ form: FORM_CODE, record_id: cmRecordId, rating: cmRating, content: content }) })
    .then(function(r){ return r.json(); }).then(function(j){
      if (j.ok) { document.getElementById('cm-text').value = ''; cmRating = 0; document.getElementById('cm-stars').innerHTML = starsHtml(0, false); document.getElementById('cm-rating-txt').textContent = '点星打分（选填）'; loadComments(); }
      else toast(j.error || '发表失败');
    });
}
function delComment(id){
  if (!confirm('删除这条评论？')) return;
  fetch('/api/forms/comments', { method: 'DELETE', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: id }) })
    .then(function(r){ return r.json(); }).then(function(j){ if (j.ok) loadComments(); else toast(j.error || '删除失败'); });
}
(function(){ cmMe = document.body.getAttribute('data-user') || ''; })();
/* 📷 拍照识别（jsQR 解码二维码 + 视觉模型识物识内容） */
function aiPickImage(){ document.getElementById('ai-file').click(); }
document.addEventListener('change', function(ev){
  if(ev.target && ev.target.id==='ai-file'){
    var file=ev.target.files[0]; if(!file) return;
    var img=new Image();
    var url=URL.createObjectURL(file);
    img.onload=function(){
      var canvas=document.createElement('canvas');
      var scale=Math.min(1,1280/img.width);
      canvas.width=Math.round(img.width*scale); canvas.height=Math.round(img.height*scale);
      var ctx=canvas.getContext('2d');
      ctx.drawImage(img,0,0,canvas.width,canvas.height);
      var dataUrl=canvas.toDataURL('image/jpeg',0.85);
      try{
        var iData=ctx.getImageData(0,0,canvas.width,canvas.height);
        var qr=jsQR(iData.data,canvas.width,canvas.height);
        if(qr&&qr.data){
          var codeInp=document.querySelector('input[name="code"]');
          if(codeInp&&!codeInp.value){ codeInp.value=qr.data; aiStatus('🔎 已识别二维码：'+qr.data.slice(0,40)); }
        }
      }catch(e){}
      URL.revokeObjectURL(url);
      aiPost({mode:'image', image:dataUrl});
    };
    img.src=url;
    ev.target.value='';
  }
});
/* 🎤 语音录入（Web Speech API 原生识别 → AI 提取） */
function aiVoice(){
  var SR=window.SpeechRecognition||window.webkitSpeechRecognition;
  if(!SR){ toast('当前浏览器不支持语音识别，请用 Chrome/Edge'); return; }
  var finalText='';
  var modal=aiModal('🎤 语音录入','<div style="text-align:center;padding:8px 0"><div style="font-size:34px;animation:pulse 1.2s infinite" id="voice-icon">🔴</div><div style="font-size:12px;color:#8A6116;margin:6px 0">正在聆听…请清晰说出内容</div><div id="voice-text" style="background:#FAFBFA;border:1px solid #F0EFEC;border-radius:8px;padding:10px;min-height:60px;font-size:13px;text-align:left;white-space:pre-wrap"></div></div>','✅ 提取填入',function(){ aiPost({mode:'voice',text:finalText}); aiModalClose(); });
  var rec=new SR();
  rec.lang='zh-CN'; rec.continuous=true; rec.interimResults=true;
  rec.onresult=function(e){
    var interim='';
    for(var i=e.resultIndex;i<e.results.length;i++){
      var t=e.results[i][0].transcript;
      if(e.results[i].isFinal) finalText+=t; else interim+=t;
    }
    var box=document.getElementById('voice-text');
    if(box) box.textContent=finalText+(interim?'（'+interim+'）':'');
  };
  rec.onend=function(){ var ic=document.getElementById('voice-icon'); if(ic) ic.textContent='⏸️'; var box=document.getElementById('voice-text'); if(box&&!finalText) box.textContent='（未识别到内容，请重试）'; };
  rec.onerror=function(e){ if(e.error==='not-allowed'){ aiStatus('❌ 麦克风权限被拒绝'); } };
  rec.start();
}
/* 📋 文本批量导入（AI 转 JSON → 字段 + 子表多行） */
function aiTextImport(){
  var modal=aiModal('📋 文本批量导入','<div style="font-size:11px;color:#8A6116;background:#FAEEDA;border-radius:8px;padding:8px 10px;margin-bottom:10px">粘贴文字/表格/单据内容 → AI 自动提取主字段 + 明细多行填入子表。示例：<br><code style="font-size:11px">藤椒油实验，8月9日，用量：藤椒3kg/100元、大豆油5kg/60元、盐1kg/2元</code></div><textarea id="ai-import-text" rows="6" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px" placeholder="粘贴要导入的文字…"></textarea>','📥 导入填充',function(){
    var t=document.getElementById('ai-import-text').value.trim();
    if(!t){ toast('请先粘贴内容'); return; }
    aiPost({mode:'text',text:t}); aiModalClose();
  });
}
/* 🎯 智能补全（填报助手 · 2026-08-18 老路排期大道项）：基于已填字段 → AI 建议未填字段 → 草案态填入 */
function aiSuggest(){
  var data={};
  document.querySelectorAll('#form [name], form [name]').forEach(function(el){
    if(!el.name||el.type==='hidden'||el.type==='file'||el.type==='submit') return;
    var v=(el.value||'').trim();
    if(v!=='') data[el.name]=v;
  });
  if(Object.keys(data).length===0){ aiFeedback('empty','请先填写部分字段，AI 才能给建议'); return; }
  /* T2 三态：加载态 + 防重复提交 */
  aiFeedback('loading','智能补全中…（基于已填 '+Object.keys(data).length+' 项）');
  aiLoadingStart();
  fetch('/api/assist/ai_suggest',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({form_code:window.SE_FORM_CODE||FORM_CODE, data:data})})
    .then(function(r){return r.json();}).then(function(j){
      if(!j.ok){ aiFeedback('error',(j.error||'智能补全失败')); return; }
      var n=0, sug=j.suggestions||{};
      Object.keys(sug).forEach(function(k){
        var el=document.querySelector('[name="'+k+'"]');
        if(!el||el.value.trim()!=='') return;
        var old=el.value;
        el.value=sug[k];
        aiDraftMark(el, old);
        try{ el.dispatchEvent(new Event('input',{bubbles:true})); el.dispatchEvent(new Event('change',{bubbles:true})); }catch(e2){}
        n++;
      });
      if(n>0){ showAiDraftBar(n); aiFeedback('ok','智能补全 '+n+' 处——AI 只出草案，请确认或撤销'); }
      else{ aiFeedback('empty','暂无未填字段可补全，或建议值未匹配字段'); }
      if(j.tips&&j.tips.length){ toast(j.tips.join('；')); }
    }).catch(function(e){ aiFeedback('error','网络错误：'+(e&&e.message||'请求失败')); })
    .then(function(){ aiLoadingEnd(); });
}
/* ⚠️ 风险预判（复核前体检 · 2026-08-18 老路排期大道项）：规则引擎 + LLM → 三态 pass/warn/block */
function aiRiskAssess(){
  var data={};
  document.querySelectorAll('#form [name], form [name]').forEach(function(el){
    if(!el.name||el.type==='hidden'||el.type==='file'||el.type==='submit') return;
    var v=(el.value||'').trim();
    if(v!=='') data[el.name]=v;
  });
  /* T2 三态：加载态 + 防重复提交 */
  aiFeedback('loading','AI 风险预判中…');
  aiLoadingStart();
  fetch('/api/assist/risk_assess',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({form_code:window.SE_FORM_CODE||FORM_CODE, data:data})})
    .then(function(r){return r.json();}).then(function(j){
      if(!j.ok){ aiFeedback('error',(j.error||'风险预判失败')); return; }
      var v=j.verdict||'pass';
      var icon=v==='block'?'🚫':(v==='warn'?'⚠️':'✅');
      var color=v==='block'?'#C0392B':(v==='warn'?'#B8860B':'#2E7D32');
      var reasons=(j.reasons||[]).join('<br>')||'未发现风险';
      var html='<div style="font-size:12.5px">'
        +'<div style="font-size:15px;font-weight:700;color:'+color+';margin-bottom:8px">'+icon+' 风险结论：'+{pass:'通过',warn:'预警',block:'拦截'}[v]+'</div>'
        +'<div style="background:#F7F7F5;border-radius:8px;padding:10px;color:var(--gray-3);line-height:1.7">'+reasons+'</div>'
        +(j.llm?'<div style="margin-top:8px;font-size:11.5px;color:var(--sub)">🤖 LLM 补充：'+esc(j.llm.risk)+' — '+esc(j.llm.reason)+'</div>':'')
        +(v==='block'?'<div style="margin-top:8px;color:#C0392B;font-size:11.5px">⚠️ 存在拦截级风险，请修正后重新预判</div>':'')
        +'</div>';
      /* T2：关闭走 aiModalClose()（含焦点归还 + Esc 解绑），不再裸 remove() */
      aiModal('⚠️ AI 风险预判', html, '知道了', aiModalClose);
      aiStatus(v==='block'?'🚫 风险拦截':(v==='warn'?'⚠️ 有预警':'✅ 风险通过'));
    }).catch(function(e){ aiFeedback('error','网络错误：'+(e&&e.message||'请求失败')); })
    .then(function(){ aiLoadingEnd(); });
}
/* G4 节点级 AI 录入套件：按节点定义的录入内容（fields + prompt）生成草案 */
var FLOW_AI_KIT = <?= $flowAiKit ? json_encode($flowAiKit, JSON_UNESCAPED_UNICODE) : 'null' ?>;
function aiNodeKit(){
  if (!FLOW_AI_KIT) { toast('当前节点未配置 AI 录入'); return; }
  var fields = (FLOW_AI_KIT.fields || '').split(',').map(function(s){ return s.trim(); }).filter(Boolean);
  var hint = '<div style="font-size:11px;color:#3B6D11;background:#E5F2E9;border-radius:8px;padding:8px 10px;margin-bottom:10px">🎯 本节点 AI 录入内容：<b>' + esc(fields.join('、')) + '</b>' + (FLOW_AI_KIT.prompt ? '<div style="margin-top:4px;color:var(--gray-4)">指引：' + esc(FLOW_AI_KIT.prompt) + '</div>' : '') + '</div>';
  var modal = aiModal('🤖 节点 AI 录入（审批补充）', hint + '<textarea id="ai-node-text" rows="4" style="width:100%;padding:8px;border:1px solid var(--line-2);border-radius:8px;font-size:13px" placeholder="补充上下文（可选）：如 本批到货验收已核对数量与质检报告一致…">' + (FLOW_AI_KIT.prompt || '') + '</textarea>', '✨ 按节点定义录入', function(){
    var ctx = document.getElementById('ai-node-text').value.trim();
    aiPost({mode:'assist', prompt:'（节点AI录入）请录入：' + fields.join('、') + '。' + (FLOW_AI_KIT.prompt ? '要求：' + FLOW_AI_KIT.prompt + '。' : '') + (ctx ? '补充上下文：' + ctx : '') + ' 只填这些字段，其余不填。'});
    aiModalClose();   /* T2：走统一关闭（焦点归还 + Esc 解绑） */
  });
}
/* M2 节点表单：填写弹窗（服务端渲染一源四渲 → 收集字段提交） */
function openNodeForm(iid){
  if (!iid) { toast('无流程实例'); return; }
  fetch('/api/flows/node-form-view?id=' + iid).then(function(r){ return r.json(); }).then(function(j){
    if (!j.ok) { toast(j.error || '加载失败'); return; }
    var meta = '<div style="font-size:11px;color:var(--sub);margin-bottom:8px">📋 ' + esc(j.form_name)
      + (j.submitted ? ' · 已提交：' + esc(j.submitted_by) + ' ' + esc((j.submitted_at||'').substr(0,16)) : ' · 待填写')
      + '</div>';
    var body = '<div style="max-height:52vh;overflow:auto;border:1px solid var(--line);border-radius:10px;padding:12px;background:var(--white)">' + j.html + '</div>';
    aiModal('📝 填写节点表单：' + esc(j.form_name), meta + body, j.can_edit ? '💾 提交节点表单' : '关闭', function(){
      if (!j.can_edit) { aiModalClose(); return; }
      // 收集字段
      var fields = {};
      document.querySelectorAll('#ai-modal .field input, #ai-modal .field select, #ai-modal .field textarea').forEach(function(el){
        if (!el.name || el.type === 'hidden' || el.type === 'file') { return; }
        fields[el.name] = el.value;
      });
      fetch('/api/flows/node-form', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({instance_id:iid, node_id:j.node_id, fields:fields})})
        .then(function(r){ return r.json(); }).then(function(r2){
          if (r2.ok) { toast('✅ 节点表单已提交'); aiModalClose(); location.reload(); }
          else { toast(r2.error || '提交失败'); }
        }).catch(function(){ toast('网络错误'); });
    });
  }).catch(function(){ toast('网络错误'); });
}
/* 🧬 本体绑定模式：json/table 字段结构化编辑（孙表行 + JSON 弹窗） */
function ontTblRow(r, i){
  r = r || {};
  return '<tr><td style="padding:3px;border:1px solid var(--line-2)">'+(i+1)+'</td>'
    + '<td style="padding:3px;border:1px solid var(--line-2)"><input data-k="code" value="'+esc(r.code||'')+'" style="width:100%;min-width:60px;padding:3px 5px;border:1px solid var(--line-2);border-radius:5px;font-size:11px;box-sizing:border-box"></td>'
    + '<td style="padding:3px;border:1px solid var(--line-2)"><select data-k="type" style="width:100%;padding:3px;border:1px solid var(--line-2);border-radius:5px;font-size:11px">'+['text','array','json','table'].map(function(t){return '<option'+(r.type===t?' selected':'')+'>'+t+'</option>';}).join('')+'</select></td>'
    + '<td style="padding:3px;border:1px solid var(--line-2)"><input data-k="desc" value="'+esc(r.desc||'')+'" style="width:100%;min-width:80px;padding:3px 5px;border:1px solid var(--line-2);border-radius:5px;font-size:11px;box-sizing:border-box"></td>'
    + '<td style="padding:3px;border:1px solid var(--line-2)"><input data-k="data" value="'+esc(r.data||'')+'" style="width:100%;min-width:80px;padding:3px 5px;border:1px solid var(--line-2);border-radius:5px;font-size:11px;box-sizing:border-box"></td>'
    + '<td style="padding:3px;border:1px solid var(--line-2)"><span style="cursor:pointer;color:var(--red-2)" onclick="this.closest(\'tr\').remove()">✕</span></td></tr>';
}
function ontTblAdd(fc){
  var tb = document.querySelector('tbody[data-ont-tbl="'+fc+'"]');
  if(tb) tb.insertAdjacentHTML('beforeend', ontTblRow({}, tb.children.length));
}
/* ⚠️ 提交前自动风险预判（本体绑定表单 fallback · 2026-08-18 体验迭代）：约束 block 拦截，warn 提示 */
function faAutoPrecheck(){
  var data={};
  document.querySelectorAll("#form [name]").forEach(function(el){
    if(!el.name||el.type==="hidden"||el.type==="file"||el.type==="submit") return;
    var v=(el.value||"").trim();
    if(v!=="") data[el.name]=v;
  });
  if(Object.keys(data).length===0){ return syncRtAll()!==false; }
  aiStatus("⚠️ 提交前风险预判…");
  fetch("/api/assist/risk_assess",{method:"POST",headers:{"Content-Type":"application/json"},
    body:JSON.stringify({form_code:window.SE_FORM_CODE||FORM_CODE, data:data})})
    .then(function(r){return r.json();}).then(function(j){
      if(j.ok && (j.verdict==="block")){
        var reasons=(j.reasons||[]).join("<br>")||"存在拦截级风险";
        aiModal("🚫 提交被拦截（AI 风险预判）", "<div style=\"font-size:12.5px;color:#C0392B;line-height:1.8\">"+reasons+"</div><div style=\"margin-top:8px;font-size:11.5px;color:var(--sub)\">请修正后重新提交。</div>", "知道了", function(){ document.getElementById("ai-modal").remove(); });
        aiStatus("🚫 提交被拦截：存在约束级风险");
        return;
      }
      if(j.ok && j.verdict==="warn"){
        aiModal("⚠️ 提交提示（AI 风险预判）", "<div style=\"font-size:12.5px;color:#B8860B;line-height:1.8\">"+(j.reasons||[]).join("<br>")+"</div><div style=\"margin-top:8px;font-size:11.5px;color:var(--sub)\">是否继续提交？</div>", "继续提交", function(){
          document.getElementById("ai-modal").remove();
          document.getElementById("form").submit();
        });
        return;
      }
      document.getElementById("form").submit();
    }).catch(function(){
      document.getElementById("form").submit();
    });
  return false;
}
/* 提交前收集：孙表行 → 隐藏框（name=field_code 随表单提交） */
function ontTblSync(){
  document.querySelectorAll('tbody[data-ont-tbl]').forEach(function(tb){
    var fc = tb.getAttribute('data-ont-tbl');
    var rows = [...tb.querySelectorAll('tr')].map(function(tr){
      return {code: (tr.querySelector('[data-k=code]')||{}).value||'', type: (tr.querySelector('[data-k=type]')||{}).value||'text', desc: (tr.querySelector('[data-k=desc]')||{}).value||'', data: (tr.querySelector('[data-k=data]')||{}).value||''};
    }).filter(function(r){ return r.code !== '' || r.desc !== '' || r.data !== ''; });
    var hid = document.getElementById('ont-tbl-' + fc);
    if(hid) hid.value = JSON.stringify(rows);
  });
  /* json 字段：textarea（只读预览）→ 隐藏框（编辑弹窗回填） */
  document.querySelectorAll('input[id^="ont-json-h-"]').forEach(function(hid){
    var fc = hid.id.replace('ont-json-h-', '');
    var ta = document.getElementById('ont-json-' + fc);
    if(ta) hid.value = ta.value;
  });
}
/* JSON 字段编辑弹窗（cbUi.jsonEditor：多行 + {}格式化 + 🤖AI 检查修正） */
function ontJsonEdit(fc){
  var ta = document.getElementById('ont-json-' + fc);
  if(!ta) return;
  cbUi.jsonEditor({title:'📝 JSON 数据编辑', value: ta.value, hint:'多行编辑 JSON（{}格式化 / 🤖AI 检查修正）'}, function(v){
    if(v === null) return;
    ta.value = v;
    var hid = document.getElementById('ont-json-h-' + fc);
    if(hid) hid.value = v;
    toast('✅ JSON 已更新');
  });
}
/* ═══ 🔖 枚举千人千面（老路 2026-08-18：其他业务单据类同 master 模式——➕共享申请 / 🔖我的选项 + 选中记频） ═══ */
function toast(m){ var t=document.createElement('div'); t.textContent=m; t.style.cssText='position:fixed;top:60px;left:50%;transform:translateX(-50%);background:rgba(30,34,40,.9);color:#fff;padding:9px 18px;border-radius:10px;font-size:12.5px;z-index:9999'; document.body.appendChild(t); setTimeout(function(){t.remove();},2400); }
function enumAsk(btn){
  var wrap=btn.closest('.ast-wrap');
  var sel=wrap.querySelector('select');
  var field=sel?sel.getAttribute('name'):'';
  if(!field){ return; }
  var dlg=document.createElement('div'); dlg.className='se-dlg on';
  dlg.innerHTML='<div class="db"><div class="dt">📌 申请添加枚举项 <button class="dx" onclick="this.closest(\'.se-dlg\').remove()">✕</button></div>'
    +'<div class="d-tip" style="margin-bottom:8px">字段：<b style="color:var(--brand)">'+field+'</b> ｜ 枚举是通用选项（所有人可见），提交后需管理员确认生效</div>'
    +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px">'
    +'<div><label style="font-size:11px;color:var(--p-sub)">字段值 *</label><input id="ep_value" placeholder="如 kg" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
    +'<div><label style="font-size:11px;color:var(--p-sub)">名称 *</label><input id="ep_term" placeholder="如 千克" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
    +'<div><label style="font-size:11px;color:var(--p-sub)">说明</label><input id="ep_desc" placeholder="语义说明" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
    +'<div><label style="font-size:11px;color:var(--p-sub)">排序号（0=末尾）</label><input id="ep_sort" type="number" value="0" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px"></div>'
    +'</div>'
    +'<div style="display:flex;justify-content:flex-end;gap:8px"><button type="button" class="btn gray" onclick="this.closest(\'.se-dlg\').remove()">取消</button>'
    +'<button type="button" class="btn btn-p" onclick="enumSubmit(\''+field+'\',this)">提交申请</button></div>'
    +'<div id="ep_msg" style="font-size:12px;color:var(--p-ok);margin-top:8px"></div></div>';
  document.body.appendChild(dlg);
  document.getElementById('ep_term').addEventListener('input',function(){
    var v=document.getElementById('ep_value'); if(!v.value){ v.value=this.value; }
  });
}
function enumSubmit(field,btn){
  var dlg=btn.closest('.se-dlg');
  var term=document.getElementById('ep_term').value.trim();
  var value=document.getElementById('ep_value').value.trim()||term;
  var desc=document.getElementById('ep_desc').value.trim();
  var sort=parseInt(document.getElementById('ep_sort').value,10)||0;
  if(!term){ toast('请输入名称'); return; }
  btn.disabled=true; btn.textContent='提交中…';
  fetch('/api/enum-proposal',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({master_code:FORM_CODE,field:field,proposal:term,value:value,desc:desc,sort:sort,reason:''})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ document.getElementById('ep_msg').textContent='✅ '+d.tip; btn.remove(); setTimeout(function(){ dlg.remove(); },1600); }
      else { btn.disabled=false; btn.textContent='提交申请'; toast(d.error||'提交失败'); }
    }).catch(function(){ btn.disabled=false; btn.textContent='提交申请'; toast('网络错误'); });
}
function enumMyOpen(btn){
  var wrap=btn.closest('.ast-wrap');
  var sel=wrap.querySelector('select');
  var field=sel?sel.getAttribute('name'):'';
  if(!field){ return; }
  var dlg=document.createElement('div'); dlg.className='se-dlg on';
  dlg.innerHTML='<div class="db"><div class="dt">⭐ 我的选项（个人默认 · 立即生效） <button class="dx" onclick="this.closest(\'.se-dlg\').remove()">✕</button></div>'
    +'<div class="d-tip" style="margin-bottom:8px">字段：<b style="color:var(--brand)">'+field+'</b> ｜ 只对你可见，添加即生效；选过的选项自动记频上浮<br>想让<b>所有人</b>可用？用旁边的 ➕ 申请（管理员确认后生效）</div>'
    +'<div id="em_list" style="margin-bottom:10px"><div style="color:var(--p-sub);font-size:12px">加载中…</div></div>'
    +'<div style="display:flex;gap:8px"><input id="em_val" placeholder="我的选项" style="flex:1;box-sizing:border-box;padding:8px 10px;border:1px solid var(--p-line);border-radius:8px;font-size:12.5px">'
    +'<button type="button" class="btn btn-p" onclick="enumMyAdd(\''+field+'\',this)">＋ 添加</button></div>'
    +'<div id="em_msg" style="font-size:12px;color:var(--p-ok);margin-top:8px"></div></div>';
  document.body.appendChild(dlg);
  document.getElementById('em_val').addEventListener('keydown',function(ev){ if(ev.key==='Enter'){ ev.preventDefault(); enumMyAdd(field,dlg.querySelector('.btn-p')); } });
  document.getElementById('em_val').focus();
  loadMyList(field, dlg);
}
function loadMyList(field, dlg){
  var box=dlg.querySelector('#em_list');
  fetch('/api/enum-personal?master_code='+encodeURIComponent(FORM_CODE)+'&field='+encodeURIComponent(field))
    .then(function(r){return r.json();}).then(function(d){
      var es=d.entries||[];
      if(!es.length){ box.innerHTML='<div style="color:var(--p-sub);font-size:12px;padding:6px 2px">还没有我的选项——添加后下拉顶部立即出现</div>'; return; }
      box.innerHTML=es.map(function(e){
        return '<div style="display:flex;align-items:center;gap:8px;padding:6px 8px;border:1px solid var(--p-line);border-radius:8px;margin-bottom:5px;font-size:12.5px">'
          +'<button type="button" class="btn" style="flex:1;text-align:left" onclick="enumMyPick(\''+field+'\',\''+e.value.replace(/'/g,"\\'")+'\')">'+e.label+' <span style="color:var(--p-sub);font-size:11px">（用 '+e.use_count+' 次）</span></button>'
          +'<button type="button" class="btn" title="删除" onclick="enumMyDel('+e.id+',\''+field+'\',this)">✕</button></div>';
      }).join('');
    }).catch(function(){ box.innerHTML='<div style="color:var(--p-sub)">加载失败</div>'; });
}
function enumMyPick(field,value){
  var sel=document.querySelector('.ast-wrap select[name="'+field+'"]');
  if(!sel){ return; }
  var hit=false;
  for(var i=0;i<sel.options.length;i++){ if(sel.options[i].value===value){ sel.selectedIndex=i; hit=true; break; } }
  if(!hit){ var o=document.createElement('option'); o.value=value; o.textContent=value; sel.appendChild(o); sel.selectedIndex=sel.options.length-1; }
  sel.dispatchEvent(new Event('change',{bubbles:true}));
  toast('✅ 已填入「'+value+'」');
}
function enumMyAdd(field,btn){
  var val=document.getElementById('em_val').value.trim();
  if(!val){ toast('请输入选项内容'); return; }
  btn.disabled=true; btn.textContent='添加中…';
  fetch('/api/enum-personal',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({master_code:FORM_CODE,field:field,value:val,label:val})})
    .then(function(r){return r.json();}).then(function(d){
      btn.disabled=false; btn.textContent='＋ 添加';
      if(d.ok){ document.getElementById('em_val').value=''; document.getElementById('em_msg').textContent='✅ '+d.tip;
        var dlg=btn.closest('.se-dlg'); loadMyList(field, dlg); enumMyPick(field,val); }
      else toast(d.error||'添加失败');
    }).catch(function(){ btn.disabled=false; btn.textContent='＋ 添加'; toast('网络错误'); });
}
function enumMyDel(id,field,btn){
  if(!confirm('删除该我的选项？')) return;
  fetch('/api/enum-personal/remove',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
    .then(function(r){return r.json();}).then(function(d){
      if(d.ok){ var dlg=btn.closest('.se-dlg'); loadMyList(field, dlg); }
    }).catch(function(){ toast('网络错误'); });
}
/* 选中自动记频（高频上浮） */
document.addEventListener('change',function(ev){
  var el=ev.target;
  if(el&&el.tagName==='SELECT'&&el.name){
    var v=el.value;
    if(v===''||v===null) return;
    if(!el.closest('.ast-wrap')) return;
    fetch('/api/enum-personal/touch',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({master_code:FORM_CODE,field:el.name,value:v})}).catch(function(){});
  }
});
<?= SmartEntry::js() ?>
<?= VoiceAssistant::js() ?>
</script>
<?php /* 🔴 DM-S6 两侧控件补齐（填无漏 2026-09-13）· 富文本/Markdown 编辑器行为脚本
         ★ 反向搬移自智味 `form.php:2544-2545`（实现同源，非新造）
         ★★ 必要性（本席实测钉死）：`richtext` 的 `case` 只产出【壳】（`.rt-box` 工具栏 +
            `.rt-editor[contenteditable]`），**编辑器行为（加粗/列表/字号/表格…）由 `rt-enhance.js` 驱动**；
            `markdown` 只产出 `.md-mount` 挂载点，**由 `md-editor.js` 挂载编辑器**。
            ⇒ ⚠️ **不加载脚本 ⇒ 壳在但点了没反应**（= "最后一跳没接通"）
            ⇒ 实证：本次修复前实测 `rt-enhanced/md-editor 脚本 [未加载]`、工具栏 17 个按钮【无行为】
         ★ 口径：**与智味同源**（同一份 js/css），`?v=filemtime` 防缓存（承 12 号经验：缓存根治） */ ?>
<link rel="stylesheet" href="/assets/md-editor.css?v=<?= is_file(__DIR__.'/assets/md-editor.css') ? filemtime(__DIR__.'/assets/md-editor.css') : '1' ?>">
<script src="/assets/js/md-editor.js?v=<?= is_file(__DIR__.'/assets/js/md-editor.js') ? filemtime(__DIR__.'/assets/js/md-editor.js') : '1' ?>"></script>
<script src="/assets/js/rt-enhance.js?v=<?= is_file(__DIR__.'/assets/js/rt-enhance.js') ? filemtime(__DIR__.'/assets/js/rt-enhance.js') : '1' ?>"></script>
<script>
/* 🔴 DM-S6 两侧控件补齐（填无漏 2026-09-13）· Markdown 编辑器挂载
   ★ 反向搬移自智味 `form.php:2547-2556`（实现同源，非新造）
   ★★ 必要性（本席实测钉死）：`md-editor.js` **不自动挂载** ——
      它只提供 `mdEditor(el, opts)` 函数；`.md-mount` 挂载点须**被显式调用**。
      ⇒ ⚠️ 不写这段 ⇒ `.md-mount` 恒为空（实测：`mdInnerLen=0`、无增强标记）⇒ **用户看到空白**
      ⇒ 实证：只加 `<script src>` 时，`richtext` 已生效（`rt-enhance` 自动扫 `data-rt-en`），
        **但 `markdown` 不动** ⇒ 这正属"最后一跳没接通"
   ★ 口径与智味一致：容器 → `mdEditor(容器, {value, onChange→hidden textarea, mode:'split'})` */
document.querySelectorAll('.md-mount').forEach(function (m) {
  if (typeof mdEditor !== 'function') { return; }
  var ta = m.parentElement ? m.parentElement.querySelector('.md-hidden-ta') : null;
  var val = m.getAttribute('data-value') || '';
  mdEditor(m, {
    value: val,
    onChange: function (v) { if (ta) ta.value = v; },
    mode: 'split'
  });
});
</script>
</body>
</html>
