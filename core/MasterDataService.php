<?php
/* ═══════════════════════════════════════════════════════════
 * 🧱 MasterDataService · 主数据第一公里（纠偏M1 · 战略复盘六）
 * 2026-10-24 · 基如山位
 * 依据：金蝶创见者大会文章「AI+ERP 第一公里在物料」四层规则：
 *   ①名称同义词归一（必须分级：等价/上下位/下位/相关——不一刀切）
 *   ②规格单位换算归一（1.5KW=1500W、16MPa=160bar、1000mm=1m）
 *   ③规格分隔符与书写格式归一（× * x X - _ / 空格、Φ φ ø D、全半角）
 *   ④编码清洗与规则生长（每条规则带 provenance：谁/何时/为什么）
 * 铁律：AI 只出草案（规则/合并建议）；人裁决才落库；只读检测不改数据。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class MasterDataService
{
    /** 同义词级别：eq=完全等价，hyper=上位（前者属于后者），hypo=下位，rel=相关不等价 */
    public const SYN_LEVELS = ['eq', 'hyper', 'hypo', 'rel'];

    /* ① 字符串规整：全角→半角、大小写、去分隔符/前缀符号/多余空格 */
    public static function normalize(string $s): string
    {
        $s = trim($s);
        if ($s === '') { return ''; }
        // 全角转半角
        $s = mb_convert_kana($s, 'as', 'UTF-8');
        $s = mb_strtoupper($s, 'UTF-8');
        // 前缀符号统一：Φ φ ø Ø D → 直径标记
        $s = preg_replace('/[ΦΦφϕØø]/u', 'Φ', $s);
        // 分隔符统一：× * x X - _ / 空格 → ×（尺寸）/ 空格（其余）
        $s = preg_replace('/\s*[×*xX\*]\s*/u', '×', $s);
        $s = preg_replace('/[\-_\/]+/u', '', $s);
        $s = preg_replace('/\s+/u', '', $s);
        // 去掉多余括号与标点
        $s = preg_replace('/[（）()【】\[\]{}，,。.;；:：]+/u', '', $s);
        return $s;
    }

    /* ② 单位换算归一：返回 [规范值(数值), 规范单位]；识别不了返回 null */
    public static function convertUnit(string $num, string $unit): ?array
    {
        $v = (float) $num;
        $u = mb_strtoupper(trim($unit), 'UTF-8');
        $u = str_replace(['千瓦', 'KW'], 'KW', $u);
        $u = str_replace(['瓦'], 'W', $u);
        $map = [
            'W' => ['W', 1.0], 'KW' => ['W', 1000.0], 'MW' => ['W', 1000000.0],
            'MPA' => ['PA', 1000000.0], 'KPA' => ['PA', 1000.0], 'BAR' => ['PA', 100000.0], 'PA' => ['PA', 1.0],
            'MM' => ['M', 0.001], 'CM' => ['M', 0.01], 'M' => ['M', 1.0], 'KM' => ['M', 1000.0],
            'G' => ['KG', 0.001], 'KG' => ['KG', 1.0], 'T' => ['KG', 1000.0],
            'ML' => ['L', 0.001], 'L' => ['L', 1.0],
            'MIN' => ['MIN', 1.0], 'H' => ['MIN', 60.0], 'HR' => ['MIN', 60.0],
        ];
        if (!isset($map[$u])) { return null; }
        [$base, $factor] = $map[$u];
        return [round($v * $factor, 6), $base];
    }

    /** 从"1.5KW 4极 B3"这类规格串里提取可比较的键（数字+单位归一 + 其余规整） */
    public static function specKey(string $spec): string
    {
        $s = self::normalize($spec);
        if ($s === '') { return ''; }
        // 数字+单位 归一
        $s = preg_replace_callback('/(\d+(?:\.\d+)?)(KW|W|MPA|KPA|BAR|PA|MM|CM|M|KM|G|KG|T|ML|L|MIN|H|HR)/u', function ($m) {
            $c = self::convertUnit($m[1], $m[2]);
            return $c ? ($c[0] . $c[1]) : $m[0];
        }, $s);
        return $s;
    }

    /* ③ 读物料行 → 统一结构 */
    public static function materials(int $limit = 0): array
    {
        $pdo = Database::pdo();
        $sql = "SELECT id, entity, data_json FROM generic_records WHERE entity='prod_master' ORDER BY id";
        if ($limit > 0) { $sql .= " LIMIT $limit"; }
        $out = [];
        foreach ($pdo->query($sql) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $name = trim((string) ($d['name'] ?? ($d['short_name'] ?? '')));
            $spec = trim((string) ($d['spec'] ?? ($d['specification'] ?? ($d['ProductStandardID'] ?? ''))));
            $out[] = [
                'id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'name' => $name, 'spec' => $spec,
                'baseunit' => (string) ($d['baseunit'] ?? ''), 'materialgroup' => (string) ($d['materialgroup'] ?? ''),
                'materialtype' => (string) ($d['materialtype'] ?? ''),
                'name_key' => self::normalize($name), 'spec_key' => self::specKey($spec),
                'has_name' => $name !== '',
            ];
        }
        return $out;
    }

    /* ④ 重复检测：blocking（materialgroup + 名称首2字/编码前缀）→ 名称键+规格键完全相同 */
    public static function duplicates(?string $entity = null): array
    {
        $rows = self::materials();
        $groups = [];
        foreach ($rows as $r) {
            if ($r['name_key'] === '') { continue; }
            $block = $r['materialgroup'] !== '' ? $r['materialgroup'] : mb_substr($r['name_key'], 0, 2);
            $key = $block . '|' . $r['name_key'] . '|' . $r['spec_key'];
            $groups[$key][] = $r;
        }
        $dups = [];
        foreach ($groups as $k => $g) {
            if (count($g) > 1) { $dups[] = ['block_key' => $k, 'count' => count($g), 'items' => $g]; }
        }
        usort($dups, fn($a, $b) => $b['count'] <=> $a['count']);
        $named = count(array_filter($rows, fn($r) => $r['has_name']));
        $dupRows = 0; foreach ($dups as $d) { $dupRows += $d['count'] - 1; }
        return [
            'ok' => true, 'entity' => 'prod_master', 'total' => count($rows), 'named' => $named,
            'unnamed' => count($rows) - $named,
            'groups' => count($dups), 'duplicate_rows' => $dupRows,
            'duplicate_rate' => count($rows) > 0 ? round($dupRows / count($rows) * 100, 1) : 0.0,
            'items' => array_slice($dups, 0, 30),
            'note' => '重复=同分组+名称规整+规格键完全相同；无名称行不参与判重（先补名称）',
        ];
    }

    /** 主数据健康度指标（M5 入仪表） */
    public static function health(): array
    {
        $d = self::duplicates();
        $pdo = Database::pdo();
        $rules = (int) $pdo->query("SELECT COUNT(*) FROM md_rule")->fetchColumn();
        $syn = (int) $pdo->query("SELECT COUNT(*) FROM md_rule WHERE kind='synonym'")->fetchColumn();
        $aliases = (int) $pdo->query("SELECT COUNT(*) FROM entity_alias WHERE decided_by<>'待裁决'")->fetchColumn();
        $drafts = (int) $pdo->query("SELECT COUNT(*) FROM md_merge_draft WHERE status='draft'")->fetchColumn();
        $potential = $d['total'] > 0 ? round(($d['total'] - $d['duplicate_rows']) / $d['total'] * 100, 1) : 0.0;
        return ['ok' => true, 'total' => $d['total'], 'named' => $d['named'], 'unnamed' => $d['unnamed'],
            'name_coverage' => $d['total'] > 0 ? round($d['named'] / $d['total'] * 100, 1) : 0.0,
            'duplicate_rows' => $d['duplicate_rows'], 'duplicate_rate' => $d['duplicate_rate'],
            'merge_drafts' => $drafts, 'potential_rate_after_merge' => $potential,
            'md_rules' => $rules, 'synonym_rules' => $syn, 'aliases_decided' => $aliases,
            'generated_at' => date('Y-m-d H:i:s')];
    }

    /** 合并草案（AI 出草案；人不点不合并） */
    public static function mergeDrafts(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT * FROM md_merge_draft ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'drafts' => $rows,
            'note' => '草案=名称+规格键完全相同的重复组；人工确认后再合并（AI 不自动改业务数据）'];
    }

    /** 规则库：新增（人裁决才落库）；provenance 必填 */
    public static function addRule(array $d, string $user): array
    {
        $kind = (string) ($d['kind'] ?? '');
        if (!in_array($kind, ['synonym', 'unit', 'format', 'encoding', 'merge', 'keep'], true)) { return ['ok' => false, 'error' => 'kind 非法']; }
        $from = trim((string) ($d['from_text'] ?? ''));
        $to = trim((string) ($d['to_text'] ?? ''));
        if ($from === '') { return ['ok' => false, 'error' => 'from_text 必填']; }
        $level = (string) ($d['level'] ?? 'eq');
        if ($kind === 'synonym' && !in_array($level, self::SYN_LEVELS, true)) { return ['ok' => false, 'error' => '同义词 level 须为 eq|hyper|hypo|rel']; }
        $reason = trim((string) ($d['reason'] ?? ''));
        if ($reason === '') { return ['ok' => false, 'error' => 'reason（为什么）必填——规则库要可追溯']; }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id FROM md_rule WHERE kind=? AND from_text=? AND to_text=? AND level=?");
        $st->execute([$kind, $from, $to, $level]);
        if ($st->fetchColumn()) { return ['ok' => false, 'error' => '规则已存在']; }
        $pdo->prepare("INSERT INTO md_rule (kind,from_text,to_text,level,reason,source,decided_by,hit_count,enabled,created_at) VALUES (?,?,?,?,?,?,?,0,1,?)")
            ->execute([$kind, $from, $to, $level, $reason, (string) ($d['source'] ?? 'manual'), $user, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    public static function rules(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT * FROM md_rule ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'rules' => $rows];
    }
}
