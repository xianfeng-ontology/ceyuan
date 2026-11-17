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

    /** 计算：遍历 generic_records 按解析条件聚合（纯 PHP，无 SQL 拼接） */
    public static function compute(string $code): array
    {
        $m = self::get($code);
        if (!$m) { return ['ok' => false, 'error' => '指标不存在：' . $code]; }
        $p = self::parse((string) $m['formula']);
        if (!$p['ok']) { return ['ok' => false, 'error' => '公式不可自动计算：' . $p['error'], 'formula' => $m['formula'], 'note' => '需人工按口径实现']; }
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
        return ['ok' => true, 'metriccode' => $code, 'name' => $m['name'], 'agg' => $p['agg'],
            'value' => $p['agg'] === 'SUM' ? round($sum, 2) : $rows, 'rows' => $rows,
            'formula' => $m['formula'], 'definition' => $m['definition'], 'timebasis' => $m['timebasis'],
            'computed_at' => date('Y-m-d H:i:s')];
    }
}
