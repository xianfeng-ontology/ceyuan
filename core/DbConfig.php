<?php
/**
 * 系统外数据库配置读取层（2026-11-11 · SQLite / PostgreSQL 双驱动）
 * ────────────────────────────────────────────────────────────────────────
 * 设计红线：
 *   ① 连接参数【只】来自 webroot 之外的 ini（默认 D:/wnmp/config/database.ini），
 *      项目代码里不写死 host / 账号 / 口令 / 库文件路径。
 *   ② 配置文件缺失时，完整回退到既有 SQLite 行为（按引擎目录名推导库路径），
 *      保证「不改配置 = 与改造前完全一致」。
 *   ③ 切换 driver 只改 ini 一行；ini 每次请求重新解析（PHP 请求级静态缓存），
 *      无需重启 nginx / php-cgi。
 *   ④ 支持环境变量 CEYUAN_DB_CONFIG 指向替代 ini（多环境 / 临时切换 / 应急回滚）。
 */
if (class_exists('DbConfig', false)) { return; }

final class DbConfig
{
    public const DEFAULT_INI = 'D:/wnmp/config/database.ini';

    /** 请求级缓存（PHP-FPM/FastCGI 每个请求自动重置，改 ini 下一请求即生效） */
    private static ?array $cache = null;

    /** ini 路径：环境变量优先 */
    public static function iniPath(): string
    {
        $env = getenv('CEYUAN_DB_CONFIG');
        return (is_string($env) && $env !== '') ? $env : self::DEFAULT_INI;
    }

    /** 解析整个 ini（INI_SCANNER_RAW：避免 on/off/true/null 被隐式转型） */
    public static function all(): array
    {
        if (self::$cache !== null) { return self::$cache; }
        $default = [
            'database' => ['driver' => 'sqlite'],
            'sqlite'   => ['db_path' => '', 'busy_timeout' => '10000'],
            'pgsql'    => ['host' => '', 'port' => '5432', 'dbname' => '', 'user' => '',
                           'password' => '', 'sslmode' => 'disable', 'connect_timeout' => '5'],
        ];
        $ini = is_file(self::iniPath()) ? @parse_ini_file(self::iniPath(), true, INI_SCANNER_RAW) : false;
        if (is_array($ini)) {
            foreach ($default as $section => $keys) {
                foreach (array_keys($keys) as $k) {
                    if (isset($ini[$section][$k])) { $default[$section][$k] = (string) $ini[$section][$k]; }
                }
            }
        }
        return self::$cache = $default;
    }

    /** 当前驱动：sqlite（默认） / pgsql；未知值一律回退 sqlite，绝不因配置笔误让站点崩掉 */
    public static function driver(): string
    {
        $d = strtolower(trim((string) (self::all()['database']['driver'] ?? 'sqlite')));
        return $d === 'pgsql' ? 'pgsql' : 'sqlite';
    }

    public static function isPgsql(): bool { return self::driver() === 'pgsql'; }

    /** 配置文件是否真实存在（诊断用） */
    public static function configured(): bool { return is_file(self::iniPath()); }

    /**
     * SQLite 库路径。
     * 显式配置优先；留空 / 配置缺失时，回退到 Database 类原有的动态推导：
     *   <engine>/data/<engine>.db（core 的上一级目录名 = 引擎目录名）
     */
    public static function sqlitePath(): string
    {
        $p = trim((string) (self::all()['sqlite']['db_path'] ?? ''));
        if ($p !== '') {
            if (!preg_match('#^[A-Za-z]:[\\/]#', $p) && !preg_match('#^\\\\\\\\#', $p)) {
                $p = 'D:/wnmp/' . ltrim(str_replace('\\', '/', $p), '/');
            }
            return str_replace('\\', '/', $p);
        }
        return dirname(__DIR__) . '/data/' . basename(dirname(__DIR__)) . '.db';
    }

    public static function sqliteBusyTimeout(): int
    {
        $n = (int) (self::all()['sqlite']['busy_timeout'] ?? 10000);
        return $n > 0 ? $n : 10000;
    }

    /** PostgreSQL DSN（按需拼装，凭据不落代码） */
    public static function pgsqlDsn(): string
    {
        $c = self::all()['pgsql'];
        $parts = [
            'host=' . ($c['host'] !== '' ? $c['host'] : '127.0.0.1'),
            'port=' . ((int) $c['port'] > 0 ? (int) $c['port'] : 5432),
            'dbname=' . $c['dbname'],
        ];
        foreach (['sslmode', 'connect_timeout', 'application_name'] as $k) {
            if (($c[$k] ?? '') !== '') { $parts[] = $k . '=' . $c[$k]; }
        }
        return 'pgsql:' . implode(';', $parts);
    }

    public static function pgsqlUser(): string { return (string) (self::all()['pgsql']['user'] ?? ''); }
    public static function pgsqlPass(): string { return (string) (self::all()['pgsql']['password'] ?? ''); }

    /** 脱敏诊断信息（可安全打印到探针页 / 日志，绝不含口令） */
    public static function diagnostics(): array
    {
        $c = self::all();
        return [
            'ini_path'    => self::iniPath(),
            'ini_exists'  => self::configured(),
            'driver'      => self::driver(),
            'sqlite_path' => self::sqlitePath(),
            'pgsql_dsn'   => self::pgsqlDsn(),
            'pgsql_user'  => self::pgsqlUser(),
        ];
    }
}
