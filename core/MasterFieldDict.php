<?php
/**
 * 主数据字段类型/输入方式字典（配置源 = dict_meta）
 * 落点：dict_key='master_data_type'(9) / 'master_input_type'(14)
 * 配置动作后无需改代码即生效（进程内缓存）。
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class MasterFieldDict`（平台级治本）。 */
if (class_exists('MasterFieldDict', false)) { return; }

final class MasterFieldDict
{
    private static array $cache = [];

    public static function all(PDO $pdo, string $key): array
    {
        if (!isset(self::$cache[$key])) {
            $st = $pdo->prepare('SELECT code,label FROM dict_meta WHERE dict_key=? AND enabled=1 ORDER BY sort');
            $st->execute([$key]);
            $map = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $map[(string) $r['code']] = (string) $r['label'];
            }
            self::$cache[$key] = $map;
        }
        return self::$cache[$key];
    }

    public static function dataTypes(PDO $pdo): array { return self::all($pdo, 'master_data_type'); }
    public static function inputTypes(PDO $pdo): array { return self::all($pdo, 'master_input_type'); }

    /** 无损回显：当前值不在配置集 ⇒ 追加「原值（历史值·非标准）」项并 selected */
    public static function optionsHtml(array $map, string $cur, string $extraLabel = ''): string
    {
        $html = '';
        foreach ($map as $v => $l) {
            $html .= '<option value="' . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '"'
                . ($cur === $v ? ' selected' : '') . '>' . htmlspecialchars($l, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        if ($cur !== '' && !isset($map[$cur])) {
            $html .= '<option value="' . htmlspecialchars($cur, ENT_QUOTES, 'UTF-8') . '" selected>⚠ '
                . htmlspecialchars($cur, ENT_QUOTES, 'UTF-8') . '（历史值·非标准）' . htmlspecialchars($extraLabel, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        return $html;
    }
}
