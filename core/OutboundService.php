<?php
/** 🔄 回传过账引擎（老路 2026-08-15：⑧ 收货/完工/发货确认写回 SAP 正式系统 OData）
 * 方向：鲜锋 → SAP（物料凭证过账回传，与"对接只读铁律"互补——只读管"进"，回传管"出"）
 * 设计：过账成功 → 入回传队列 sync_outbound → 调度/手动发送（A_MaterialDocumentHeader POST）
 *      → 成功回写确认状态；失败重试 3 次 + AlertPusher 告警；沙箱写被拒（OPERATION_NOT_SUPPORTED）→ 正式系统生效
 */
declare(strict_types=1);
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class OutboundService`（平台级治本）。 */
if (class_exists('OutboundService', false)) { return; }


class OutboundService
{
    /** 回传开关（D:/wnmp/config/outbound.env：XF_OUTBOUND_ENABLED=1 + XF_OUTBOUND_URL + XF_OUTBOUND_API_KEY） */
    private static function env(): array
    {
        $env = [];
        foreach (glob('D:/wnmp/config/*.env') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
                $l = trim($l);
                if ($l === '' || $l[0] === '#') { continue; }
                $p = explode('=', $l, 2);
                if (count($p) === 2) { $env[trim($p[0])] = trim($p[1]); }
            }
        }
        return $env;
    }
    public static function enabled(): bool
    {
        return (self::env()['XF_OUTBOUND_ENABLED'] ?? '0') === '1';
    }
    public static function targetUrl(): string
    {
        $u = self::env()['XF_OUTBOUND_URL'] ?? '';
        if ($u !== '') { return $u; }
        return 'https://sandbox.api.sap.com/s4hanacloud/sap/opu/odata/sap/API_MATERIAL_DOCUMENT_SRV/A_MaterialDocumentHeader';
    }
    public static function apiKey(): string
    {
        $k = self::env()['XF_OUTBOUND_API_KEY'] ?? '';
        if ($k === '') { $k = self::env()['XF_RAW_API_KEY'] ?? ''; }
        return $k;
    }

    /** 建表 */
    public static function ensureTable(): void
    {
        Database::pdo()->exec('CREATE TABLE IF NOT EXISTS sync_outbound (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_entity TEXT, source_id INTEGER, source_doc TEXT,
            movement_code TEXT, movement_type TEXT, payload TEXT,
            target_url TEXT, status TEXT DEFAULT \'pending\',
            retries INTEGER DEFAULT 0, response TEXT, error TEXT,
            created_by TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            sent_at TEXT, confirmed_at TEXT)');
    }

    /** 入队：本地 mat_doc → SAP 物料凭证 body（过账成功后调用） */
    public static function enqueue(int $docId, string $who = 'system'): array
    {
        self::ensureTable();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE entity=\'mat_doc\' AND id=?');
        $st->execute([$docId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => false, 'error' => '凭证不存在']; }
        $d = json_decode((string) $row['data_json'], true) ?: [];
        $doc = (string) ($d['materialdocument'] ?? '');
        $items = $d['_subs']['items'] ?? [];
        if (!$items) { return ['ok' => false, 'error' => '凭证无行项目']; }
        $movementCode = (string) ($d['goodsmovementcode'] ?? '101');
        $note = (string) ($d['materialdocumentheadertext'] ?? '');
        /* SAP A_MaterialDocumentHeader 结构（materialDocumentHeader + to_MaterialDocumentItem） */
        $sapItems = [];
        foreach ($items as $it) {
            $type = (string) ($it['goodsmovementtype'] ?? '101-收货');
            $code = substr($type, 0, 3);
            $sapItems[] = [
                'Material' => (string) ($it['material'] ?? ''),
                'Plant' => (string) ($it['plant'] ?? '1000'),
                'StorageLocation' => (string) ($it['storagelocation'] ?? ''),
                'Batch' => (string) ($it['batch'] ?? ''),
                'QuantityInBaseUnit' => (string) ($it['quantity'] ?? ''),
                'BaseUnit' => (string) ($it['unit'] ?? ''),
                'GoodsMovementType' => $code,
                'GoodsMovementReasonCode' => '',
            ];
        }
        $body = [
            'materialDocumentHeader' => [
                'PostingDate' => (string) ($d['postingdate'] ?? date('Y-m-d')),
                'DocumentDate' => (string) ($d['documentdate'] ?? date('Y-m-d')),
                'ReferenceDocument' => $doc,
                'HeaderText' => $note !== '' ? $note : ('鲜锋过账 ' . $doc),
                'GoodsMovementCode' => 'MB01',
            ],
            'to_MaterialDocumentItem' => $sapItems,
        ];
        /* 重复入队防护：同凭证未成功的旧队列先标记作废 */
        $pdo->prepare('UPDATE sync_outbound SET status=\'superseded\' WHERE source_doc=? AND status=\'pending\'')->execute([$doc]);
        $pdo->prepare('INSERT INTO sync_outbound (source_entity, source_id, source_doc, movement_code, movement_type, payload, target_url, created_by) VALUES (?,?,?,?,?,?,?,?)')
            ->execute(['mat_doc', $docId, $doc, $movementCode, 'SAP物料凭证', json_encode($body, JSON_UNESCAPED_UNICODE), self::targetUrl(), $who]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'msg' => '回传已入队（' . $doc . ' → ' . count($sapItems) . ' 行）'];
    }

    /** 发送单条回传（POST A_MaterialDocumentHeader） */
    public static function send(int $id, bool $force = false): array
    {
        self::ensureTable();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM sync_outbound WHERE id=?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => false, 'error' => '回传记录不存在']; }
        if (!$force && $row['status'] === 'success') { return ['ok' => false, 'error' => '已回传成功（重复）']; }
        if (!$force && (int) $row['retries'] >= 3) { return ['ok' => false, 'error' => '已重试 3 次，需人工介入']; }
        $url = (string) ($row['target_url'] ?: self::targetUrl());
        $ch = curl_init($url);
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        $key = self::apiKey();
        if ($key !== '') { $headers[] = 'APIKey: ' . $key; }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers, CURLOPT_POST => true, CURLOPT_POSTFIELDS => (string) $row['payload']]);
        curl_setopt($ch, CURLOPT_ENCODING, 'gzip, deflate');
        $resp = (string) curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ok = $http >= 200 && $http < 300;
        $now = date('Y-m-d H:i:s');
        if ($ok) {
            $pdo->prepare('UPDATE sync_outbound SET status=\'success\', response=?, sent_at=?, confirmed_at=? WHERE id=?')
                ->execute([mb_substr($resp, 0, 2000), $now, $now, $id]);
            return ['ok' => true, 'http' => $http, 'resp' => mb_substr($resp, 0, 300), 'msg' => '回传成功（HTTP ' . $http . '）'];
        }
        /* 失败：重试计数 + 告警 */
        $retries = (int) $row['retries'] + 1;
        $err = 'HTTP ' . $http . ' ' . mb_substr($resp, 0, 400);
        $pdo->prepare('UPDATE sync_outbound SET status=?, retries=?, error=?, sent_at=? WHERE id=?')
            ->execute([$retries >= 3 ? 'failed' : 'pending', $retries, $err, $now, $id]);
        if ($retries >= 3) {
            try {
                require_once __DIR__ . '/AlertPusher.php';
                AlertPusher::fire('erp_outbound_fail:' . $id, '🔄 回传失败', '凭证 ' . $row['source_doc'] . ' 回传 SAP 连续 3 次失败：' . $err, 'error');
            } catch (Throwable $e) {}
        }
        return ['ok' => false, 'http' => $http, 'error' => $err, 'retries' => $retries];
    }

    /** 批量处理（供定时 tick：扫 pending 发送） */
    public static function process(int $limit = 10): array
    {
        self::ensureTable();
        if (!self::enabled()) { return ['ok' => true, 'processed' => 0, 'msg' => '回传开关未开启（XF_OUTBOUND_ENABLED=1 开启）']; }
        $rows = [];
        foreach (Database::pdo()->query("SELECT id FROM sync_outbound WHERE status='pending' ORDER BY id LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = (int) $r['id'];
        }
        $done = ['ok' => 0, 'fail' => 0];
        foreach ($rows as $id) {
            $r = self::send($id);
            if (!empty($r['ok'])) { $done['ok']++; } else { $done['fail']++; }
        }
        return ['ok' => true, 'processed' => count($rows), 'done' => $done];
    }

    /** 列表 */
    public static function list(int $limit = 30): array
    {
        self::ensureTable();
        $rows = [];
        foreach (Database::pdo()->query('SELECT * FROM sync_outbound ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id' => (int) $r['id'], 'source_doc' => (string) $r['source_doc'],
                'movement_type' => (string) $r['movement_type'], 'status' => (string) $r['status'],
                'retries' => (int) $r['retries'], 'error' => (string) ($r['error'] ?? ''),
                'response' => (string) ($r['response'] ?? ''),
                'created_at' => (string) $r['created_at'], 'sent_at' => (string) ($r['sent_at'] ?? ''),
                'confirmed_at' => (string) ($r['confirmed_at'] ?? ''),
            ];
        }
        return $rows;
    }
}
