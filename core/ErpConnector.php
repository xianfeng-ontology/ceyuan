<?php
/** 🔌 通用 ERP 连接器核心服务（老路 2026-08-15：SAP 基准 · 契约驱动 · 用友/金蝶同引擎）
 * 五层：接入(协议适配器) → 契约(integration_contracts+contract_tpl) → 调度(sync_schedules) → 落地(原生湖→转换→确认→业务库) → 出接口
 * 本服务职责：原生湖管理 / 调度执行 / 字段变化监控 / 转换确认（对接只读铁律最后一步） */
declare(strict_types=1);
require_once __DIR__ . '/../app/Services/IntegrationBrainService.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class ErpConnector`（平台级治本）。 */
if (class_exists('ErpConnector', false)) { return; }


class ErpConnector
{
    /** 原生湖根目录（每个来源一个独立 SQLite，只追加，绝不直接进业务库） */
    public static function rawRoot(): string
    {
        $dir = dirname(__DIR__, 1) . '/data/raw';
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        return $dir;
    }

    /** 打开（或创建）某来源的原生湖 */
    public static function rawLake(string $source): PDO
    {
        $file = self::rawRoot() . '/' . preg_replace('/[^A-Za-z0-9_\-]/u', '_', $source) . '.db'; /* /u 按字符替换（中文 1 字=1 下划线，防 UTF-8 字节漂移） */
        $pdo = new PDO('sqlite:' . $file);
        $pdo->exec('CREATE TABLE IF NOT EXISTS raw_payload (
            id INTEGER PRIMARY KEY AUTOINCREMENT, endpoint TEXT, method TEXT,
            payload TEXT, fetched_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS metadata_snapshot (
            id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, body TEXT, captured_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS sync_breakpoint (
            id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, val TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
        return $pdo;
    }

    /** 原生湖数据写入（只追加；供适配器/测试落盘） */
    public static function rawAppend(string $source, string $endpoint, string $method, string $payload): void
    {
        $pdo = self::rawLake($source);
        $st = $pdo->prepare('INSERT INTO raw_payload (endpoint, method, payload) VALUES (?,?,?)');
        /* 原生湖存完整原始数据（只读铁律：原始性不可损）；超大 payload 放宽到 100KB */
        $st->execute([$endpoint, $method, mb_substr($payload, 0, 5000000)]);
    }

    /** 原生湖列表：所有湖 + 行数 + 最近时间 */
    public static function rawList(): array
    {
        $out = [];
        foreach (glob(self::rawRoot() . '/*.db') ?: [] as $f) {
            $name = basename($f, '.db');
            try {
                $pdo = new PDO('sqlite:' . $f);
                $cnt = (int) $pdo->query('SELECT COUNT(*) FROM raw_payload')->fetchColumn();
                $last = (string) $pdo->query('SELECT COALESCE(MAX(fetched_at),\'—\') FROM raw_payload')->fetchColumn();
                $out[] = ['source' => $name, 'rows' => $cnt, 'last' => $last, 'size' => round(filesize($f) / 1024, 1) . 'KB'];
            } catch (Throwable $e) { continue; }
        }
        usort($out, fn($a, $b) => strcmp($a['source'], $b['source']));
        return $out;
    }

    /** 原生湖数据查询（endpoint 尾部精确匹配：'A_Product' 只命中 /.../A_Product，不误伤 Description/Sales 等） */
    public static function rawQuery(string $source, string $endpoint = '', int $limit = 50): array
    {
        $pdo = self::rawLake($source);
        $sql = 'SELECT id, endpoint, method, payload, fetched_at FROM raw_payload';
        $args = [];
        if ($endpoint !== '') { $sql .= ' WHERE endpoint LIKE ?'; $args[] = '%/' . trim($endpoint, '/'); }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit));
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 增量断点读写 */
    public static function breakpoint(string $source, string $kind): string
    {
        $pdo = self::rawLake($source);
        $st = $pdo->prepare('SELECT val FROM sync_breakpoint WHERE kind=? ORDER BY id DESC LIMIT 1');
        $st->execute([$kind]);
        $v = $st->fetchColumn();
        return (string) ($v ?: '');
    }
    public static function setBreakpoint(string $source, string $kind, string $val): void
    {
        $pdo = self::rawLake($source);
        $pdo->prepare('UPDATE sync_breakpoint SET val=?, updated_at=CURRENT_TIMESTAMP WHERE kind=?')->execute([$val, $kind]);
        if ((int) $pdo->query('SELECT COUNT(*) FROM sync_breakpoint WHERE kind=' . $pdo->quote($kind))->fetchColumn() === 0) {
            $pdo->prepare('INSERT INTO sync_breakpoint (kind, val) VALUES (?,?)')->execute([$kind, $val]);
        }
    }

    /* ─────────────────── 调度层（sync_schedules）─────────────────── */
    public static function ensureScheduleTable(): void
    {
        $pdo = Database::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS sync_schedules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            contract_id INTEGER NOT NULL, name TEXT, cron TEXT NOT NULL,
            status TEXT DEFAULT \'启用\', last_key TEXT DEFAULT \'\',
            last_run_at TEXT, last_status TEXT, last_msg TEXT,
            retries INTEGER DEFAULT 0, note TEXT, created_by TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
    }

    public static function createSchedule(int $contractId, string $name, string $cron, string $note = ''): array
    {
        self::ensureScheduleTable();
        $pdo = Database::pdo();
        $st = $pdo->prepare('INSERT INTO sync_schedules (contract_id, name, cron, note, created_by) VALUES (?,?,?,?,?)');
        $st->execute([$contractId, $name !== '' ? $name : ('调度-' . $contractId), $cron, $note, (string) ($_SESSION['portal_user']['username'] ?? 'admin')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'msg' => '调度已创建（cron: ' . $cron . '）'];
    }

    public static function listSchedules(): array
    {
        self::ensureScheduleTable();
        $pdo = Database::pdo();
        $rows = [];
        foreach ($pdo->query('SELECT s.*, c.source_name, c.status AS contract_status FROM sync_schedules s LEFT JOIN integration_contracts c ON c.id=s.contract_id ORDER BY s.id DESC')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id' => (int) $r['id'], 'contract_id' => (int) $r['contract_id'],
                'source_name' => (string) ($r['source_name'] ?? ''),
                'name' => (string) $r['name'], 'cron' => (string) $r['cron'],
                'status' => (string) $r['status'], 'last_key' => (string) $r['last_key'],
                'last_run_at' => (string) ($r['last_run_at'] ?? ''), 'last_status' => (string) ($r['last_status'] ?? ''),
                'last_msg' => (string) ($r['last_msg'] ?? ''), 'note' => (string) ($r['note'] ?? ''),
            ];
        }
        return $rows;
    }

    /** cron 5 段匹配（分 时 日 月 周；支持步长、数字、星号、逗号） */
    public static function cronMatch(string $cron, int $ts): bool
    {
        $parts = preg_split('/\s+/', trim($cron));
        if (count($parts) !== 5) { return false; }
        $vals = [date('i', $ts), date('G', $ts), date('j', $ts), date('n', $ts), date('w', $ts)];
        foreach ($parts as $i => $part) {
            $ok = false;
            foreach (explode(',', $part) as $seg) {
                if ($seg === '*') { $ok = true; break; }
                if (strpos($seg, '*/') === 0) {
                    $step = (int) substr($seg, 2);
                    if ($step > 0 && (int) $vals[$i] % $step === 0) { $ok = true; break; }
                } elseif (is_numeric($seg) && (int) $seg === (int) $vals[$i]) { $ok = true; break; }
            }
            if (!$ok) { return false; }
        }
        return true;
    }

    /** 执行调度（跑契约 → 落原生湖 → 记录断点；失败自动重试 3 次） */
    public static function runSchedule(int $id, bool $manual = false): array
    {
        /* 加载对接凭证（sap.env 等，凭证不落代码/数据库——对接只读+安全铁律） */
        foreach (glob(dirname(__DIR__, 1) . '/../config/*.env') ?: [] as $envFile) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') { continue; }
                if (strpos($line, '=') !== false) {
                    [$k, $v] = explode('=', $line, 2);
                    putenv(trim($k) . '=' . trim($v));
                }
            }
        }
        self::ensureScheduleTable();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM sync_schedules WHERE id=?');
        $st->execute([$id]);
        $sch = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sch) { return ['ok' => false, 'error' => '调度不存在']; }
        if ((string) $sch['status'] !== '启用') { return ['ok' => false, 'error' => '调度已停用']; }
        $now = date('Y-m-d H:i:s');
        $result = ['ok' => false, 'error' => '未执行'];
        for ($try = 1; $try <= 3; $try++) {
            $r = IntegrationBrainService::run((int) $sch['contract_id']);
            if (!empty($r['ok'])) {
                $result = ['ok' => true, 'msg' => (string) ($r['msg'] ?? '执行成功')];
                $rawDb = (string) ($r['raw_db'] ?? '');
                if ($rawDb !== '') { $result['raw_db'] = $rawDb; }
                break;
            }
            $result = ['ok' => false, 'error' => (string) ($r['error'] ?? '执行失败')];
            if ($try < 3) { usleep(500000 * $try); }
        }
        /* 更新调度状态 + 增量断点（LastRun 时间断点，UTC 格式匹配 SAP DateTimeOffset；写到契约源湖而非调度名湖——防怪名湖） */
        $lastKey = gmdate('Y-m-d\TH:i:s') . 'Z';
        $srcName = '';
        try {
            $sc = $pdo->prepare('SELECT source_name FROM integration_contracts WHERE id=?');
            $sc->execute([(int) $sch['contract_id']]);
            $srcName = (string) ($sc->fetchColumn() ?: '');
        } catch (Throwable $e) {}
        if ($srcName === '') { $srcName = 'sched-' . $id; }
        self::setBreakpoint($srcName, 'last_run', $lastKey);
        $up = $pdo->prepare('UPDATE sync_schedules SET last_run_at=?, last_status=?, last_msg=?, last_key=?, retries=? WHERE id=?');
        $up->execute([$now, $result['ok'] ? '成功' : '失败', mb_substr($result['ok'] ? $result['msg'] : $result['error'], 0, 500), $lastKey, $result['ok'] ? 0 : 3, $id]);
        /* 失败告警（AlertPusher 企微/钉钉） */
        if (!$result['ok']) {
            try {
                require_once __DIR__ . '/AlertPusher.php';
                AlertPusher::fire('erp_sync_fail:' . $id, '🔌 ERP 同步失败', '调度「' . (string) $sch['name'] . '」（契约 ' . (int) $sch['contract_id'] . '）连续 3 次失败：' . mb_substr($result['error'], 0, 200), 'warning');
            } catch (Throwable $e) {}
        }
        return $result;
    }

    /** 调度 tick（供外部定时调用：扫全部启用调度，cron 匹配即执行） */
    public static function tick(): array
    {
        self::ensureScheduleTable();
        $ran = [];
        foreach (self::listSchedules() as $s) {
            if ($s['status'] !== '启用') { continue; }
            if (self::cronMatch($s['cron'], time())) {
                self::runSchedule($s['id']);
                $ran[] = $s['name'];
            }
        }
        return ['ok' => true, 'ran' => $ran];
    }

    public static function toggleSchedule(int $id, string $status): array
    {
        self::ensureScheduleTable();
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE sync_schedules SET status=? WHERE id=?')->execute([$status === '启用' ? '启用' : '停用', $id]);
        return ['ok' => true, 'msg' => '调度已' . ($status === '启用' ? '启用' : '停用')];
    }

    public static function deleteSchedule(int $id): array
    {
        self::ensureScheduleTable();
        Database::pdo()->prepare('DELETE FROM sync_schedules WHERE id=?')->execute([$id]);
        return ['ok' => true, 'msg' => '调度已删除'];
    }

    /* ─────────────────── 字段变化监控（metadata 快照比对）─────────────────── */
    /** 保存元数据快照（SAP $metadata / 接口文档字段清单） */
    public static function saveMetadata(string $source, string $body): array
    {
        $pdo = self::rawLake($source);
        $pdo->prepare('INSERT INTO metadata_snapshot (kind, body) VALUES (?,?)')->execute(['metadata', mb_substr($body, 0, 20000)]);
        return ['ok' => true, 'msg' => '元数据快照已保存（' . mb_strlen($body) . ' 字）'];
    }

    /** 比对最新两份快照 → 字段差异 → 告警（治"字段改了没人知道"） */
    public static function checkMetadata(string $source): array
    {
        $pdo = self::rawLake($source);
        $rows = $pdo->query('SELECT id, body, captured_at FROM metadata_snapshot ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) < 2) {
            return ['ok' => false, 'error' => '快照不足 2 份（先保存两次元数据才能比对）', 'snapshots' => count($rows)];
        }
        $new = $rows[0]; $old = $rows[1];
        $diff = self::diffFields((string) $old['body'], (string) $new['body']);
        if ($diff) {
            try {
                require_once __DIR__ . '/AlertPusher.php';
                AlertPusher::fire('erp_field_change:' . $source, '🔄 接口字段变化', '源 ' . $source . ' 元数据变化：' . implode('；', array_slice($diff, 0, 6)), 'warning');
            } catch (Throwable $e) {}
        }
        return ['ok' => true, 'changed' => count($diff), 'diff' => $diff,
            'new_at' => (string) ($new['captured_at'] ?? ''), 'old_at' => (string) ($old['captured_at'] ?? ''),
            'msg' => $diff ? '检测到 ' . count($diff) . ' 处字段变化，已告警' : '字段无变化，链路稳定'];
    }

    /** 简单字段差异：提取形如 name="Xxx" 或 <Xxx> 的字段名做集合差 */
    private static function diffFields(string $old, string $new): array
    {
        $extract = function (string $s): array {
            $set = [];
            preg_match_all('/name="([A-Za-z_][A-Za-z0-9_]*)"/', $s, $m1);
            foreach ($m1[1] as $v) { $set[$v] = true; }
            preg_match_all('/<([A-Za-z_][A-Za-z0-9_]*)>/', $s, $m2);
            foreach ($m2[1] as $v) { $set[$v] = true; }
            return $set;
        };
        $o = $extract($old); $n = $extract($new);
        $diff = [];
        foreach ($n as $k => $_) { if (!isset($o[$k])) { $diff[] = '新增字段 ' . $k; } }
        foreach ($o as $k => $_) { if (!isset($n[$k])) { $diff[] = '移除字段 ' . $k; } }
        return $diff;
    }

    /* ─────────────────── 转换确认（原生湖 → 业务库，只读铁律最后一步）─────────────────── */
    /** 源记录展开：兼容 OData d.results 数组 / 单对象 / 数组——每条映射一行 */
    private static function expandRecords(array $src): array
    {
        if (isset($src['d']['results']) && is_array($src['d']['results'])) { return $src['d']['results']; }
        if (isset($src['value']) && is_array($src['value'])) { return $src['value']; } /* OData v4 形态 */
        if (array_is_list($src)) { return $src; }
        return [$src];
    }

    /** 预览：原生湖最新 payload → 按 field_mappings 转换 → 目标表/字段/值（$endpoint 可选：只预览指定端点，如 /A_Product） */
    public static function previewImport(int $contractId, int $limit = 5, string $endpoint = ''): array
    {
        $row = IntegrationBrainService::find($contractId);
        if (!$row) { return ['ok' => false, 'error' => '契约不存在']; }
        $source = (string) $row['source_name'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT source, source_desc, target_table, target_field FROM field_mappings WHERE contract_id=? AND status!=\'rejected\'');
        $st->execute([$contractId]);
        $maps = $st->fetchAll(PDO::FETCH_ASSOC);
        $preview = [];
        $shown = 0;
        foreach (self::rawQuery($source, $endpoint, $limit) as $row2) {
            $src = json_decode((string) $row2['payload'], true);
            if (!is_array($src)) { $src = ['raw' => mb_substr((string) $row2['payload'], 0, 200)]; }
            foreach (self::expandRecords($src) as $ri => $one) {
                if ($shown >= $limit) { break 2; }
                if (!is_array($one)) { continue; }
                $rec = ['_id' => (int) $row2['id'], '_row' => $ri, '_endpoint' => (string) $row2['endpoint'], '_fetched_at' => (string) $row2['fetched_at'], '_fields' => []];
                foreach ($maps as $m) {
                    $v = self::jsonPath($one, (string) $m['source']);
                    if ($v !== null) { $rec['_fields'][(string) $m['target_table'] . '.' . (string) $m['target_field']] = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE); }
                }
                $preview[] = $rec;
                $shown++;
            }
        }
        return ['ok' => true, 'source' => $source, 'mapping_count' => count($maps), 'preview' => $preview];
    }

    /** 人工确认后写入业务库（转换+确认后才进——对接只读铁律；$endpoint 可选：只导入指定端点） */
    public static function confirmImport(int $contractId, string $targetEntity, array $ids, string $endpoint = ''): array
    {
        $row = IntegrationBrainService::find($contractId);
        if (!$row) { return ['ok' => false, 'error' => '契约不存在']; }
        $source = (string) $row['source_name'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT source, target_table, target_field FROM field_mappings WHERE contract_id=? AND status!=\'rejected\'');
        $st->execute([$contractId]);
        $maps = $st->fetchAll(PDO::FETCH_ASSOC);
        $raw = self::rawQuery($source, $endpoint, 100);
        $who = (string) ($_SESSION['portal_user']['username'] ?? 'admin');
        $now = date('Y-m-d H:i:s');
        $imported = 0;
        foreach ($raw as $r) {
            if (!in_array((int) $r['id'], $ids, true)) { continue; }
            $src = json_decode((string) $r['payload'], true);
            if (!is_array($src)) { continue; }
            foreach (self::expandRecords($src) as $ri => $one) {
                if (!is_array($one)) { continue; }
                $d = [];
                foreach ($maps as $m) {
                    $v = self::jsonPath($one, (string) $m['source']);
                    if ($v !== null && (string) $m['target_table'] === $targetEntity) {
                        $d[(string) $m['target_field']] = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
                    }
                }
                if (!$d) { continue; }
                $d['source_ref'] = $source . ':' . (int) $r['id'] . '#' . $ri;
                $d['confirmed_by'] = $who;
                $d['confirmed_at'] = $now;
                /* upsert 语义：业务库已有相同业务键（code）则更新，否则新增——防重复同步产生重复记录 */
                $bizKey = (string) ($d['code'] ?? '');
                $exists = null;
                if ($bizKey !== '') {
                    $st = $pdo->prepare("SELECT id, data_json FROM generic_records WHERE entity=? AND json_extract(data_json, '$.code')=? LIMIT 1");
                    $st->execute([$targetEntity, $bizKey]);
                    $exists = $st->fetch(PDO::FETCH_ASSOC);
                }
                if ($exists) {
                    $old = json_decode((string) $exists['data_json'], true) ?: [];
                    $merged = array_merge($old, $d); /* 保留人工维护的本地字段，SAP 字段覆盖更新 */
                    $pdo->prepare('UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?')
                        ->execute([json_encode($merged, JSON_UNESCAPED_UNICODE), $now, (int) $exists['id']]);
                } else {
                    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (?,?,?,?)')
                        ->execute([$targetEntity, json_encode($d, JSON_UNESCAPED_UNICODE), $who, $now]);
                }
                $imported++;
            }
        }
        return ['ok' => true, 'imported' => $imported, 'msg' => '人工确认导入完成：' . $imported . ' 条 → 业务库 ' . $targetEntity];
    }

    /** JSONPath 取值（点路径 + 数组 [n] 下标） */
    public static function jsonPath(array $data, string $path): mixed
    {
        $cur = $data;
        foreach (preg_split('/\./', trim($path, '.')) as $seg) {
            if ($seg === '') { continue; }
            if (preg_match('/^(\w+)\[(\d+)\]$/', $seg, $m)) {
                if (!isset($cur[$m[1]][(int) $m[2]])) { return null; }
                $cur = $cur[$m[1]][(int) $m[2]];
            } elseif (isset($cur[$seg])) {
                $cur = $cur[$seg];
            } else {
                return null;
            }
        }
        return $cur;
    }
}
