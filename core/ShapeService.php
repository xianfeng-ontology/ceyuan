<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 📐 ShapeService · 概念级形状校验（2026-12-10）
 * ============================================================================
 * 依据：外部《2026 Ontology 版图》——「OWL 管推理、SHACL 管校验；企业数据场景校验比推理更实用」。
 * 与既有 `data_quality_rule` 的分工（两者不重复）：
 *   · data_quality_rule：**表级判定式**（写一条 SQL 数出违规行数，跨行/聚合/关联）
 *   · entity_shape  ：**概念级形状**（单个概念上必须成立的约束：必填 / 上下界 / 取值域）
 * 判据：形状是数据不是代码；新增一条约束 = 插一行，不改代码。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class ShapeService
{
    public const RULE_TYPES = ['required', 'min', 'max', 'enum'];

    public static function rules(string $entity = ''): array
    {
        $pdo = Database::pdo();
        $sql = "SELECT id, entity, field, rule_type, rule_value, severity, note FROM entity_shape WHERE enabled=1";
        $args = [];
        if ($entity !== '') { $sql .= ' AND entity=?'; $args[] = $entity; }
        $sql .= ' ORDER BY entity, field, rule_type';
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 校验单行（$row 为已 decode 的业务数组）→ 违规数组 */
    public static function checkRow(array $rules, array $row): array
    {
        $bad = [];
        foreach ($rules as $r) {
            $f = (string) $r['field'];
            $v = $row[$f] ?? null;
            $sv = is_scalar($v) ? trim((string) $v) : ($v === null ? '' : json_encode($v, JSON_UNESCAPED_UNICODE));
            $t = (string) $r['rule_type'];
            $rv = (string) $r['rule_value'];
            $ok = true; $why = '';
            switch ($t) {
                case 'required':
                    if ($sv === '') { $ok = false; $why = '必填但为空'; }
                    break;
                case 'min':
                    if ($sv !== '' && is_numeric($sv) && (float) $sv < (float) $rv) { $ok = false; $why = '小于下界 ' . $rv . '（实际 ' . $sv . '）'; }
                    break;
                case 'max':
                    if ($sv !== '' && is_numeric($sv) && (float) $sv > (float) $rv) { $ok = false; $why = '大于上界 ' . $rv . '（实际 ' . $sv . '）'; }
                    break;
                case 'enum':
                    $set = array_filter(array_map('trim', explode(',', $rv)));
                    if ($sv !== '' && $set && !in_array($sv, $set, true)) { $ok = false; $why = '不在取值域 [' . implode('/', $set) . '] 内（实际 ' . $sv . '）'; }
                    break;
                default:
                    $ok = false; $why = '未知规则类型 ' . $t;
            }
            if (!$ok) {
                $bad[] = ['entity' => (string) $r['entity'], 'field' => $f, 'rule' => $t,
                    'severity' => (string) $r['severity'], 'reason' => $why];
            }
        }
        return $bad;
    }

    /**
     * 全实体校验（对存量数据跑形状约束）。
     * @return array{entity:string,checked:int,violation_rows:int,violations:array,by_rule:array}
     */
    public static function checkAll(string $entity, int $maxRows = 2000): array
    {
        $pdo = Database::pdo();
        $rules = self::rules($entity);
        if (!$rules) { return ['entity' => $entity, 'checked' => 0, 'violation_rows' => 0, 'violations' => [], 'by_rule' => [], 'note' => '该实体无形约束']; }
        $st = $pdo->prepare("SELECT id, data_json FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT " . max(1, min(5000, $maxRows)));
        $st->execute([$entity]);
        $checked = 0; $badRows = 0; $violations = []; $byRule = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true);
            if (!is_array($d)) { continue; }
            $checked++;
            $bad = self::checkRow($rules, $d);
            if ($bad) {
                $badRows++;
                foreach ($bad as $b) {
                    $b['row_id'] = (int) $r['id'];
                    $violations[] = $b;
                    $k = $b['field'] . '.' . $b['rule'];
                    $byRule[$k] = ($byRule[$k] ?? 0) + 1;
                }
            }
        }
        return ['entity' => $entity, 'checked' => $checked, 'violation_rows' => $badRows,
            'violations' => array_slice($violations, 0, 100), 'by_rule' => $byRule];
    }

    /** 已配置形状的实体清单 + 各自违规数（供报告/闸门） */
    public static function audit(): array
    {
        $pdo = Database::pdo();
        $ents = $pdo->query("SELECT DISTINCT entity FROM entity_shape WHERE enabled=1 ORDER BY entity")->fetchAll(PDO::FETCH_COLUMN);
        $out = []; $totalBad = 0;
        foreach ($ents as $e) {
            $r = self::checkAll((string) $e);
            $totalBad += (int) $r['violation_rows'];
            /* ⚠ 必须带上 violations：否则调用方只能报"有几行违规"却列不出是哪行（实测踩过） */
            $out[] = ['entity' => (string) $e, 'checked' => $r['checked'], 'violation_rows' => $r['violation_rows'],
                'by_rule' => $r['by_rule'], 'violations' => $r['violations']];
        }
        return ['entities' => $out, 'total_violation_rows' => $totalBad];
    }

    public static function stats(): array
    {
        $pdo = Database::pdo();
        return [
            'rules' => (int) $pdo->query("SELECT COUNT(*) FROM entity_shape WHERE enabled=1")->fetchColumn(),
            'entities' => (int) $pdo->query("SELECT COUNT(DISTINCT entity) FROM entity_shape WHERE enabled=1")->fetchColumn(),
            'by_type' => $pdo->query("SELECT rule_type, COUNT(*) c FROM entity_shape WHERE enabled=1 GROUP BY rule_type")->fetchAll(PDO::FETCH_KEY_PAIR),
        ];
    }
}
