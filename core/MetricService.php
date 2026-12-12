<?php
/* ═══════════════════════════════════════════════════════════
 * 📏 MetricService · 指标单一实现（K3 · 战略复盘四）
 * 2026-10-24 · 基如山位
 * 为什么：metric_defs 只有定义（12 条），各页各算一套会口径分裂。
 * 本服务把"能自动算的"统一算（安全解析公式，不执行 SQL），算不了的明确报 unsupported（透明）。
 * 铁律：只读；不 eval、不拼接 SQL；公式解析失败即报错并附原公式。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class MetricService
{
    public static function list(): array
    {
        $pdo = Database::pdo();
        $out = [];
        foreach ($pdo->query("SELECT data_json FROM generic_records WHERE entity='metric_defs' ORDER BY id") as $r) {
            $m = json_decode((string) $r['data_json'], true) ?: [];
            if (!$m) { continue; }
            $out[] = [
                'name' => $m['name'] ?? '', 'metriccode' => $m['metriccode'] ?? '', 'definition' => $m['definition'] ?? '',
                'formula' => $m['formula'] ?? '', 'timebasis' => $m['timebasis'] ?? '', 'datasource' => $m['datasource'] ?? '',
                'dependencies' => $m['dependencies'] ?? '', 'status' => $m['status'] ?? '',
                /* 🆕 2026-12-03 口径版本三元（补丁①）：AI 答复必须能回指「哪一版口径」 */
                'version' => (int) ($m['version'] ?? 1),
                'owner_dept' => (string) ($m['owner_dept'] ?? ''),
                'effective_from' => (string) ($m['effective_from'] ?? ''),
                /* 🆕 2026-12-10 指标属性（外部《可信问数》：工具必须按指标属性校验操作合法性） */
                'unit' => (string) ($m['unit'] ?? ''),
                'additive' => $m['additive'] ?? null,
                'granularity' => (string) ($m['granularity'] ?? ''),
                'applies_to' => (string) ($m['applies_to'] ?? ''),
                'synonyms' => (string) ($m['synonyms'] ?? ''),
                /* 🆕 2026-12-03 人工核对留痕（补丁③）：未核对 = 未核对，不假装 */
                'verified' => trim((string) ($m['verified_by'] ?? '')) !== '',
                'verified_by' => (string) ($m['verified_by'] ?? ''),
                'verified_at' => (string) ($m['verified_at'] ?? ''),
                'verified_against' => (string) ($m['verified_against'] ?? ''),
                'computable' => self::parse($m['formula'] ?? '')['ok'],
            ];
        }
        return $out;
    }

    public static function get(string $code): ?array
    {
        foreach (self::list() as $m) { if ($m['metriccode'] === $code) { return $m; } }
        return null;
    }

    /**
     * 口径改版（补丁①·2026-12-03）：**旧版先归档，再升版**，禁止原地覆盖。
     * 归档落 generic_records(entity=metric_defs_hist)，零 DDL，旧版随时可查（可追溯）。
     * @param array $patch 只改传入的键（其余沿用旧值），version 由本方法自增
     * @return array {ok, metriccode, from_version, to_version}
     */
    public static function supersede(string $code, array $patch, string $note = '', string $user = ''): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, data_json FROM generic_records WHERE entity='metric_defs'");
        $st->execute();
        $hit = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            if ((string) ($d['metriccode'] ?? '') === $code) { $hit = ['id' => (int) $r['id'], 'data' => $d]; break; }
        }
        if ($hit === null) { return ['ok' => false, 'error' => '指标不存在：' . $code]; }
        $old = $hit['data'];
        $fromV = (int) ($old['version'] ?? 1);

        /* ① 归档旧版（含归档时点，便于 as-of 查询） */
        require_once __DIR__ . '/Database.php';
        try {
            $arch = ['metriccode' => $code, 'version' => $fromV, 'archived_at' => date('Y-m-d H:i:s'),
                'archived_by' => $user, 'note' => $note, 'snapshot' => $old];
            $pdo->prepare("INSERT INTO generic_records (entity, data_json, created_by, created_at, updated_at) VALUES ('metric_defs_hist', ?, ?, ?, ?)")
                ->execute([json_encode($arch, JSON_UNESCAPED_UNICODE), $user, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '旧版归档失败，已中止升版（不允许覆盖丢史）：' . $e->getMessage()];
        }

        /* ② 升版：只改传入键；version +1；生效日期默认今天 */
        $new = array_merge($old, $patch);
        $new['version'] = $fromV + 1;
        if (!isset($patch['effective_from']) || trim((string) $patch['effective_from']) === '') {
            $new['effective_from'] = date('Y-m-d');
        }
        $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")
            ->execute([json_encode($new, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $hit['id']]);
        return ['ok' => true, 'metriccode' => $code, 'from_version' => $fromV, 'to_version' => $new['version'],
            'effective_from' => $new['effective_from'], 'archived' => true];
    }

    /** 某指标的历史版本（含当前版）——供"AI 引用旧口径"追溯 */
    public static function history(string $code): array
    {
        $pdo = Database::pdo();
        $out = [];
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity='metric_defs_hist' ORDER BY id DESC");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) {
            $a = json_decode((string) $j, true) ?: [];
            if ((string) ($a['metriccode'] ?? '') === $code) {
                $out[] = ['version' => (int) ($a['version'] ?? 0), 'archived_at' => $a['archived_at'] ?? '',
                    'archived_by' => $a['archived_by'] ?? '', 'note' => $a['note'] ?? '',
                    'formula' => (string) ($a['snapshot']['formula'] ?? '')];
            }
        }
        $cur = self::get($code);
        if ($cur) { $out[] = ['version' => $cur['version'], 'archived_at' => '', 'archived_by' => '', 'note' => '当前生效版', 'formula' => (string) $cur['formula']]; }
        return $out;
    }

    /**
     * 人工核对留痕（补丁③·2026-12-03）：记录"谁、哪天、拿什么"核过口径。
     * 只允许由人工调用（业务侧表单或显式接口），**AI 不得自证**。
     * @param string $against 核对依据（如"系统前台 2026-11 销售报表合计 37,000"）
     */
    public static function verify(string $code, string $against, string $user): array
    {
        $against = trim($against);
        $user = trim($user);
        if ($against === '') { return ['ok' => false, 'error' => '核对依据必填（拿什么和系统前台/单据对上的？）']; }
        if ($user === '' || str_starts_with($user, 'agent:')) { return ['ok' => false, 'error' => '核对人必须是真实用户；AI/Agent 不得自证口径']; }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, data_json FROM generic_records WHERE entity='metric_defs'");
        $st->execute();
        $hit = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            if ((string) ($d['metriccode'] ?? '') === $code) { $hit = ['id' => (int) $r['id'], 'data' => $d]; break; }
        }
        if ($hit === null) { return ['ok' => false, 'error' => '指标不存在：' . $code]; }
        $d = $hit['data'];
        $d['verified_by'] = $user;
        $d['verified_at'] = date('Y-m-d');
        $d['verified_against'] = $against;
        $pdo->prepare("UPDATE generic_records SET data_json=?, updated_at=? WHERE id=?")
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $hit['id']]);
        return ['ok' => true, 'metriccode' => $code, 'verified_by' => $user, 'verified_at' => $d['verified_at'],
            'version' => (int) ($d['version'] ?? 1)];
    }

    /** 未核对口径清单（AI 答复披露用 / 合规自查用） */
    public static function unverified(): array
    {
        $out = [];
        foreach (self::list() as $m) {
            if (empty($m['verified'])) { $out[] = ['metriccode' => $m['metriccode'], 'name' => $m['name'], 'version' => $m['version']]; }
        }
        return $out;
    }

    /** 解析公式：只支持 SUM(entity.field [WHERE cond]) / COUNT(entity [WHERE cond])，cond 支持 field=值 / field!=值 / field IN(a,b) */
    public static function parse(string $formula): array
    {
        $f = trim($formula);
        if ($f === '') { return ['ok' => false, 'error' => '空公式']; }
        if (preg_match('/^(SUM|COUNT)\s*\(\s*([a-z_][a-z0-9_]*)(?:\.([a-z_][a-z0-9_]*))?\s*(?:WHERE\s+(.+?))?\s*\)\s*$/is', $f, $m)) {
            $agg = strtoupper($m[1]);
            $entity = strtolower($m[2]);
            $field = strtolower($m[3] ?? '');
            if ($agg === 'SUM' && $field === '') { return ['ok' => false, 'error' => 'SUM 缺字段']; }
            $cond = trim((string) ($m[4] ?? ''));
            $where = [];
            if ($cond !== '') {
                if (preg_match('/^([a-z_][a-z0-9_]*)\s+IN\s*\(([^)]*)\)$/i', $cond, $w)) {
                    $vals = array_map(fn($x) => trim(trim($x), "'\""), explode(',', $w[2]));
                    $where = ['op' => 'in', 'field' => strtolower($w[1]), 'values' => $vals];
                } elseif (preg_match('/^([a-z_][a-z0-9_]*)\s*(!=|=)\s*(.+)$/i', $cond, $w)) {
                    $where = ['op' => $w[2] === '!=' ? 'ne' : 'eq', 'field' => strtolower($w[1]), 'value' => trim(trim($w[3]), "'\"")];
                } else {
                    return ['ok' => false, 'error' => '条件不支持（仅 field=值 / field!=值 / field IN(...)）'];
                }
            }
            return ['ok' => true, 'agg' => $agg, 'entity' => $entity, 'field' => $field, 'where' => $where];
        }
        return ['ok' => false, 'error' => '公式形态不支持（仅 SUM/COUNT 单实体）'];
    }

    /** 可加性三态（2026-12-10）：比布尔准确——存量指标"同一时点可加、跨时点不可加" */
    public const ADDITIVE_YES = 1;      /* 可加 */
    public const ADDITIVE_NO = 0;       /* 不可加（比率/百分比） */
    public const ADDITIVE_POINT = 2;    /* 仅同一时点可加（库存量、未结单数） */

    /** 取指标属性（缺失返回空值，不猜） */
    public static function attributes(string $code): array
    {
        $m = self::get($code);
        if (!$m) { return ['ok' => false, 'error' => '指标不存在：' . $code]; }
        return ['ok' => true, 'metriccode' => $code, 'name' => $m['name'],
            'unit' => (string) ($m['unit'] ?? ''), 'additive' => $m['additive'] ?? null,
            'granularity' => (string) ($m['granularity'] ?? ''),
            'applies_to' => (string) ($m['applies_to'] ?? ''), 'synonyms' => (string) ($m['synonyms'] ?? ''),
            'version' => (int) ($m['version'] ?? 1)];
    }

    /**
     * 🔒 求和守卫（外部《可信问数》核心要求：不能相加的指标不允许直接求和）
     * 返回 ['ok'=>true] 放行；['ok'=>false,'reason'=>...] 拒绝并说明原因。
     * @param string $op sum（求和）/ avg（求均值）/ diff（跨期比较）
     */
    public static function sumGuard(string $code, string $op = 'sum'): array
    {
        $a = self::attributes($code);
        if (empty($a['ok'])) { return ['ok' => false, 'reason' => (string) ($a['error'] ?? '指标不存在')]; }
        $add = $a['additive'];
        if ($add === null || $add === '') {
            return ['ok' => false, 'reason' => '指标「' . $a['name'] . '」未声明可加性，禁止聚合（先补 additive 属性）'];
        }
        $add = (int) $add;
        if ($op === 'sum') {
            if ($add === self::ADDITIVE_NO) {
                return ['ok' => false, 'reason' => '指标「' . $a['name'] . '」是比率（' . $a['unit'] . '），**不可相加**——跨期/跨维度汇总须用加权或重算'];
            }
            if ($add === self::ADDITIVE_POINT) {
                return ['ok' => false, 'reason' => '指标「' . $a['name'] . '」是时点存量（粒度：' . $a['granularity'] . '），**跨时点相加会重复计数**——请按单一时点取值'];
            }
        }
        return ['ok' => true, 'additive' => $add, 'unit' => $a['unit'], 'granularity' => $a['granularity']];
    }

    /** 计算：遍历 generic_records 按解析条件聚合（纯 PHP，无 SQL 拼接） */
    public static function compute(string $code): array
    {
        $m = self::get($code);
        if (!$m) { return ['ok' => false, 'error' => '指标不存在：' . $code]; }
        $p = self::parse((string) $m['formula']);
        if (!$p['ok']) { return ['ok' => false, 'error' => '公式不可自动计算：' . $p['error'], 'formula' => $m['formula'], 'note' => '需人工按口径实现']; }
        /* 🔒 求和守卫：SUM 类计算前先验可加性（不可加/存量指标直接拒，不给"算得出来但没意义"的数） */
        if (($p['agg'] ?? '') === 'SUM') {
            $g = self::sumGuard($code, 'sum');
            if (empty($g['ok'])) {
                return ['ok' => false, 'metriccode' => $code, 'name' => $m['name'],
                    'error' => '违反指标属性：' . ($g['reason'] ?? ''), 'formula' => $m['formula'],
                    'additive' => $m['additive'] ?? null, 'unit' => (string) ($m['unit'] ?? '')];
            }
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE entity=?");
        $st->execute([$p['entity']]);
        $rows = 0; $sum = 0.0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dj) {
            $d = json_decode((string) $dj, true) ?: [];
            if ($p['where']) {
                $w = $p['where'];
                $v = (string) ($d[$w['field']] ?? '');
                if ($w['op'] === 'eq' && $v !== (string) $w['value']) { continue; }
                if ($w['op'] === 'ne' && $v === (string) $w['value']) { continue; }
                if ($w['op'] === 'in' && !in_array($v, array_map('strval', $w['values']), true)) { continue; }
            }
            $rows++;
            if ($p['agg'] === 'SUM') { $sum += (float) ($d[$p['field']] ?? 0); }
        }
        $out = ['ok' => true, 'metriccode' => $code, 'name' => $m['name'], 'agg' => $p['agg'],
            'value' => $p['agg'] === 'SUM' ? round($sum, 2) : $rows, 'rows' => $rows,
            'formula' => $m['formula'], 'definition' => $m['definition'], 'timebasis' => $m['timebasis'],
            /* 口径版本随结果一起返回：AI 把数字交出去时必须能说清「按哪一版口径算的」 */
            'version' => (int) ($m['version'] ?? 1), 'owner_dept' => (string) ($m['owner_dept'] ?? ''),
            'effective_from' => (string) ($m['effective_from'] ?? ''),
            'verified' => !empty($m['verified']),
            'verified_note' => !empty($m['verified'])
                ? ('口径已人工核对（' . $m['verified_by'] . ' · ' . $m['verified_at'] . '）')
                : '⚠ 该口径尚未经人工核对，请勿直接用于对外结论',
            'computed_at' => date('Y-m-d H:i:s')];
        /* 🧾 证据链（2026-12-10）：指标计算也要留痕——哪版口径、什么公式、算出多少 */
        try {
            require_once __DIR__ . '/AnswerTraceService.php';
            $tid = AnswerTraceService::record([
                'question' => '指标计算：' . $code, 'source' => 'metric', 'metric_code' => $code,
                'sql' => (string) $m['formula'], 'row_state' => 'data',
                'rows' => [['metriccode' => $code, 'value' => $out['value'], 'version' => $out['version']]],
            ]);
            if ($tid > 0) { $out['trace_id'] = $tid; }
        } catch (Throwable $e) { /* 留痕失败不影响计算 */ }
        return $out;
    }
}
