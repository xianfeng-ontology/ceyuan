<?php
/* ═══════════════════════════════════════════════════════════
   /api/voice · 鲜锋语音助手后端（本体版 · 老路 2026-08-14）
   指令解析逻辑在共享核心 core/voice-cmd.php（平台一致）；
   本文件只注入本系统的 open 目标解析（form_defs + 主数据工作台）
   ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/../core/voice-cmd.php';

if (str_starts_with($path, '/api/voice')) {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }

    if ($path === '/api/voice/command' && $method === 'POST') {
        $pdo = db();
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $text = trim((string) ($body['text'] ?? ''));
        $cfgFile = __DIR__ . '/../config/engines.php';
        $ekey = is_file($cfgFile) ? ((require $cfgFile)['secret'] ?? '') : '';
        $result = VoiceCmd::parse($text, $ekey, function (string $t) use ($pdo): array {
            /* 语音→智能填报（create）：t = __CREATE__docType__fieldsJson */
            if (str_starts_with($t, '__CREATE__')) {
                $rest = substr($t, 10);
                $p1 = strpos($rest, '__');
                if ($p1 === false) { return ['url' => '', 'found' => '', 'prefill' => []]; }
                $dt = substr($rest, 0, $p1);
                $fields = json_decode(substr($rest, $p1 + 2), true) ?: [];
                /* 表单清单：采购/销售/生产（首刀采购 f-po-master） */
                $formCodes = [];
                $st = $pdo->query("SELECT code, name FROM form_defs WHERE code IN ('f-po-master','f-sales-order','f-prod-order') AND enabled=1");
                foreach ($st as $f) { $formCodes[$f['code']] = $f['name']; }
                /* doc_type 中文 → 分类本体叶子（孙项归属） */
                $catMap = ['采购' => 'DOC_PO_NB', '销售' => 'DOC_SO_OR', '生产' => 'DOC_PP_YBSM'];
                /* 表单字段映射：field_label → field_name（master_field_defs） */
                $formFields = [];
                foreach (array_keys($formCodes) as $fc) {
                    $fm = [];
                    $mst = $pdo->prepare("SELECT field_name, COALESCE(field_label,'') fl FROM master_field_defs WHERE master_code=?");
                    $mst->execute([$fc]);
                    foreach ($mst as $mf) { if ($mf['fl'] !== '') { $fm[$mf['fl']] = $mf['field_name']; } }
                    $formFields[$fc] = $fm;
                }
                return VoiceCmd::resolveCreate($pdo, $dt, $fields, [
                    'form_codes' => $formCodes, 'category_map' => $catMap, 'form_fields' => $formFields,
                ]);
            }
            $url = ''; $found = ''; $cands = 0;
            /* ① 表单码直查 */
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9\-_]*$/', $t)) {
                $st = $pdo->prepare('SELECT code, name FROM form_defs WHERE code=?'); $st->execute([$t]);
                if ($f = $st->fetch(PDO::FETCH_ASSOC)) { $url = '/form.php?f=' . $f['code']; $found = $f['name']; }
            }
            /* ② form_defs 名称模糊匹配 */
            if ($url === '') {
                $st = $pdo->prepare("SELECT code, name FROM form_defs WHERE name LIKE ? ORDER BY code LIMIT 8"); $st->execute(['%' . $t . '%']);
                $cand = $st->fetchAll(PDO::FETCH_ASSOC); $cands = count($cand);
                if ($cand) { $f = $cand[0]; $url = '/form.php?f=' . $f['code']; $found = $f['name'] . ($cands > 1 ? '（共' . $cands . '个匹配）' : ''); }
            }
            /* ②b app_defs 工作台匹配（语音直达 32 工作台 · 2026-08-17 C5） */
            if ($url === '') {
                $st = $pdo->prepare("SELECT name, COALESCE(url,'') u FROM app_defs WHERE enabled=1 AND url IS NOT NULL AND url != '' AND (name LIKE ? OR shortcut LIKE ?) ORDER BY id LIMIT 5");
                $st->execute(['%' . $t . '%', '%' . $t . '%']);
                $cand = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($cand) { $url = $cand[0]['u']; $found = $cand[0]['name'] . (count($cand) > 1 ? '（共' . count($cand) . '个匹配）' : ''); }
            }
            /* ③ 常用页面兜底（主数据工作台等） */
            if ($url === '' && (mb_strpos($t, '主数据') !== false || mb_strpos($t, '工作台') !== false)) {
                $url = '/master-center.php'; $found = '主数据工作台';
            }
            return ['url' => $url, 'found' => $found];
        });
        json_out($result);
    }

    /* 纠错：用户说"不对" → 停用该口语词记忆（v1.1 · 老路 2026-08-14） */
    if ($path === '/api/voice/forget' && $method === 'POST') {
        $pdo = db();
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS voice_memory (id INTEGER PRIMARY KEY AUTOINCREMENT, phrase TEXT NOT NULL, target_url TEXT NOT NULL, target_name TEXT NOT NULL DEFAULT '', hit_count INTEGER DEFAULT 1, last_hit TEXT, status INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT)");
        } catch (Throwable $e) {}
        $b = json_decode(file_get_contents('php://input'), true) ?: [];
        $phrase = trim((string) ($b['phrase'] ?? ''));
        if ($phrase === '') { json_out(['ok' => false, 'error' => '缺少 phrase']); }
        $n = $pdo->prepare('UPDATE voice_memory SET status=0, updated_at=datetime(\'now\',\'localtime\') WHERE phrase=?')->execute([$phrase]);
        json_out(['ok' => true, 'disabled' => $n]);
    }

    json_out(['ok' => false, 'error' => '未知操作']);
}
