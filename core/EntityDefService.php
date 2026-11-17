<?php
/**
 * EntityDefService.php — 实体建模服务层（颜如栅 · 2026-09-15 · EM 线落码）
 * ===========================================================================
 * 职责：
 *   ① 三轨统一读：把一个 entity_def 行 → 展开为「实体 + 字段清单」（不分轨差异对上层暴露）
 *   ② 三轨统一写：字段增/改/删 ⇒ 落到该实体所属的那一轨的真实表
 *   ③ 三型写闸：主数据(master) 受保护 ⇒ 服务端强制（fail-closed），非 UI 灰化
 *
 * 依据（EM 线五份报告）：
 *   · EM-01 §8.3：track 指向三套字段表（master / onto / legacy）
 *   · EM-02 §2：主数据「不可轻易改」⇒ **服务端强制**（403 + 留痕），非仅 UI
 *   · EM-02 §3：**「默认通用」语义** —— 未配置 ≠ 已允许（fail-closed）
 *   · EM-05 §6 P-2：写闸**不跨文件生效** ⇒ 本服务**自带**（不依赖别的页面的保护）
 *   · EM-05 §6 P-5：ent_kind 默认 unknown（⛔ 禁 biz）
 *   · EM-03 §2.4：字段类型复用 dict_meta（⛔ 不新造枚举）
 *
 * 纪律：B.4 P0-5（100% prepared statement）｜P0-4（对接只读）
 */
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/OpLogService.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class EntityDefService`（平台级治本）。 */
if (class_exists('EntityDefService', false)) { return; }


class EntityDefService
{
    /** 三型（老路定义）*/
    public const KIND_MASTER = 'master';   // 主数据 · 起草-提交-复核 · 管理员设流程 · 高保护
    public const KIND_BIZ    = 'biz';      // 业务   · 起草-提交-复核-核定 · 业务域角色 · 可一人兼多
    public const KIND_MGR    = 'mgr';      // 管理   · 自定义审批节点 · 提交人自定
    public const KIND_UNKNOWN = 'unknown'; // 未确认（**默认**，禁自动判 biz）

    /** 三轨 → 真实字段表映射 */
    private const TRACK_MAP = [
        'master' => ['table' => 'master_field_defs', 'key' => 'master_code', 'name' => 'field_name',  'label' => 'field_label', 'type' => 'input_type', 'req' => 'required'],
        'onto'   => ['table' => 'cat_field',         'key' => 'category_code','name' => 'field_code',  'label' => 'field_name',  'type' => 'data_type',  'req' => ''],
        'legacy' => ['table' => 'field_meta',        'key' => 'entity',       'name' => 'field',       'label' => 'label',       'type' => 'ftype',      'req' => 'required'],
    ];

    /** 🔐 主数据写闸白名单（**同构照抄** master-fields.php L31-40 口径）*/
    private const PROTECTED_WRITE_ROLES = ['admin', 'developer'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::pdo();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ══════════════════════════════════════════════════════════════════
       一、读：实体清单（按三型分组）
       ══════════════════════════════════════════════════════════════════ */

    /** 实体类型中文名（UI 与 API 共用，单一事实源）*/
    public static function kindLabel(string $k): string
    {
        return [self::KIND_MASTER => '主数据', self::KIND_BIZ => '业务', self::KIND_MGR => '管理', self::KIND_UNKNOWN => '未确认'][$k] ?? $k;
    }

    /** 三型定义（流程模式 + 字段可改性 —— 供 UI 展示"类型意味着什么"）*/
    public static function kindSpecs(): array
    {
        return [
            self::KIND_MASTER => [
                'label' => '主数据', 'icon' => '🔒', 'protect' => 1,
                'flow' => '起草 → 提交 → 复核', 'flow_setter' => '管理员设定流程',
                'who' => '管理员集中管控', 'field_editable' => '不可轻易更改（需管理员 + 留痕）',
                'desc' => '企业基础档案：原料/客户/供应商/物料等。字段变更影响全平台，须高等级管控。',
            ],
            self::KIND_BIZ => [
                'label' => '业务', 'icon' => '🧾', 'protect' => 0,
                'flow' => '起草 → 提交 → 复核 → 核定', 'flow_setter' => '业务域角色（可一人兼多）',
                'who' => '业务域 + 角色', 'field_editable' => '域内可改',
                'desc' => '业务单据：采购/销售/检验/生产等。按业务域分权，同一人可兼多角色。',
            ],
            self::KIND_MGR => [
                'label' => '管理', 'icon' => '📋', 'protect' => 0,
                'flow' => '自定义审批节点', 'flow_setter' => '提交人自定义（记住上次）',
                'who' => '按人', 'field_editable' => '自由',
                'desc' => '管理事项：请假/报销/临时审批等。提交人自定审批链，下次默认沿用。',
            ],
            self::KIND_UNKNOWN => [
                'label' => '未确认', 'icon' => '❓', 'protect' => 0,
                'flow' => '待确认类型后确定', 'flow_setter' => '—',
                'who' => '—', 'field_editable' => '待确认',
                'desc' => '从三轨自动收口而来，尚未人工确认类型。确认类型后才会启用对应的流程/权限模型。',
            ],
        ];
    }

    /** 按型分组列出实体（含字段数）*/
    public function listByKind(): array
    {
        $out = [];
        foreach ([self::KIND_MASTER, self::KIND_BIZ, self::KIND_MGR, self::KIND_UNKNOWN] as $k) {
            $out[$k] = [];
        }
        $rows = $this->pdo->query('SELECT * FROM entity_def ORDER BY track, ent_key')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = (string) $r['ent_kind'];
            if (!isset($out[$k])) { $out[$k] = []; }
            $r['field_count'] = $this->fieldCount($r);
            $r['kind_label'] = self::kindLabel($k);
            $out[$k][] = $r;
        }
        return $out;
    }

    /** 单实体详情 */
    public function get(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM entity_def WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 该实体在三轨中的真实字段数 */
    public function fieldCount(array $ent): int
    {
        $m = self::TRACK_MAP[$ent['track'] ?? ''] ?? null;
        if (!$m) { return 0; }
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $m['table'] . ' WHERE ' . $m['key'] . '=?');
        $st->execute([(string) ($ent['track_key'] ?? '')]);
        return (int) $st->fetchColumn();
    }

    /* ══════════════════════════════════════════════════════════════════
       二、读：字段清单（三轨统一视图）
       ══════════════════════════════════════════════════════════════════ */

    /**
     * 取某实体的字段清单（**统一结构**，上层不必关心轨差异）
     * @return array<int, array{name:string,label:string,type:string,required:int,len:int,raw:array}>
     */
    public function fields(array $ent): array
    {
        $m = self::TRACK_MAP[$ent['track'] ?? ''] ?? null;
        if (!$m) { return []; }
        $t = $m['table'];
        $hasLen = (int) $this->pdo->query("SELECT COUNT(*) FROM pragma_table_info('$t') WHERE name IN ('field_len','f_len')")->fetchColumn() > 0;
        $lenCol = ($t === 'field_meta') ? 'f_len' : 'field_len';
        $order = ($t === 'master_field_defs') ? 'sort_order' : (($t === 'field_meta') ? 'sort' : 'id');
        $sql = "SELECT * FROM $t WHERE {$m['key']}=? ORDER BY $order";
        $st = $this->pdo->prepare($sql);
        $st->execute([(string) ($ent['track_key'] ?? '')]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'name'     => (string) ($r[$m['name']] ?? ''),
                'label'    => (string) ($r[$m['label']] ?? ''),
                'type'     => (string) ($r[$m['type']] ?? ''),
                'required' => (int) ($r['required'] ?? 0),
                'len'      => $hasLen ? (int) ($r[$lenCol] ?? 0) : 0,
                'id'       => (int) ($r['id'] ?? 0),
                'raw'      => $r,
            ];
        }
        return $out;
    }

    /* ══════════════════════════════════════════════════════════════════
       三、写闸（🔐 服务端强制 · fail-closed · 同构照抄 master-fields.php）
       ══════════════════════════════════════════════════════════════════ */

    /**
     * 当前用户是否可写某实体（**服务端强制** —— 不依赖 UI 灰化）
     * @param array|null $me 会话用户
     * @param array      $ent entity_def 行
     * @return array{ok:bool, reason:string}
     */
    public function canWrite(?array $me, array $ent): array
    {
        if (!$me) { return ['ok' => false, 'reason' => '未登录']; }
        $roles = (array) ($me['roles'] ?? [$me['role'] ?? '']);
        $isAdmin = (bool) array_intersect(self::PROTECTED_WRITE_ROLES, $roles);

        /* ① 主数据（含 protect_level=1）：**仅管理员** —— 老路「不可轻易更改」*/
        if (($ent['ent_kind'] ?? '') === self::KIND_MASTER || (int) ($ent['protect_level'] ?? 0) === 1) {
            if (!$isAdmin) {
                return ['ok' => false, 'reason' => '主数据字段属高等级基础管理，仅管理员可改'];
            }
            return ['ok' => true, 'reason' => ''];
        }
        /* ② 未确认类型：**保守拒写**（防"没确认就当普通数据改"）—— fail-closed */
        if (($ent['ent_kind'] ?? '') === self::KIND_UNKNOWN) {
            if (!$isAdmin) {
                return ['ok' => false, 'reason' => '该实体类型尚未确认，仅管理员可先确认类型'];
            }
            return ['ok' => true, 'reason' => ''];
        }
        /* ③ 业务 / 管理型：**当前阶段仅管理员**（角色/域权限为二期，先保守）*/
        if (!$isAdmin) {
            return ['ok' => false, 'reason' => '业务/管理型实体的字段维护（二期开放业务域角色）'];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /** 写闸拦截 + 留痕（**同构照抄** master-fields.php L33-40）
     *  ⚠️ **分层修正（颜如栅 2026-09-15 · L3 测试发现）**：
     *    原实现**在服务层 `http_response_code` + `exit`** ⇒ 两个问题：
     *      ① 服务层被 CLI/测试复用时 `headers already sent` ⇒ PHP Warning（**污染**）；
     *      ② **服务层强杀进程** ⇒ 违反分层（服务层应可复用，HTTP 语义属路由层）。
     *    ⇒ 现改为：**服务层只返回 `['ok'=>false,'error'=>...]` 并留痕**；
     *      **是否 403/exit 由【路由层】决定**（见 `routes/entity_modeling.php`）。
     *    ★ 安全不变：**拦截仍在服务端**（不是 UI），且**留痕照做**。
     */
    public function enforceWrite(?array $me, array $ent, string $act): array
    {
        $r = $this->canWrite($me, $ent);
        if ($r['ok']) { return ['ok' => true]; }
        try {
            OpLogService::log('deny_write', 'entity_def', (int) ($ent['id'] ?? 0),
                '实体建模写操作被拒：act=' . $act . ' ent=' . ($ent['ent_key'] ?? '') . ' 原因=' . $r['reason'],
                ['module' => 'entity-modeling', 'app_code' => 'BZ04', 'domain' => '基础域']);
        } catch (Throwable $e) { /* 留痕失败不阻断拒绝 */ }
        return ['ok' => false, 'error' => $r['reason'], 'guard' => 'EM-EM01'];
    }

    /* ══════════════════════════════════════════════════════════════════
       四、写：类型确认（**本 APP 的核心动作**）
       ══════════════════════════════════════════════════════════════════ */

    /** 确认/修改实体类型（**仅管理员**）*/
    public function setKind(?array $me, int $id, string $kind): array
    {
        $ent = $this->get($id);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        if (!in_array($kind, [self::KIND_MASTER, self::KIND_BIZ, self::KIND_MGR, self::KIND_UNKNOWN], true)) {
            return ['ok' => false, 'error' => '非法类型'];
        }
        $roles = (array) ($me['roles'] ?? [$me['role'] ?? '']);
        if (!array_intersect(self::PROTECTED_WRITE_ROLES, $roles)) {
            try {
                OpLogService::log('deny_write', 'entity_def', $id, '非管理员尝试确认实体类型：' . $kind, ['module' => 'entity-modeling']);
            } catch (Throwable $e) {}
            return ['ok' => false, 'error' => '确认实体类型需管理员权限'];
        }
        $now = date('Y-m-d H:i:s');
        /* 主数据 ⇒ 自动置 protect_level=1（类型即保护，符合老路「主数据不可轻易改」）*/
        $protect = ($kind === self::KIND_MASTER) ? 1 : 0;
        $st = $this->pdo->prepare('UPDATE entity_def SET ent_kind=?, protect_level=?, updated_at=? WHERE id=?');
        $st->execute([$kind, $protect, $now, $id]);
        try {
            OpLogService::log('update', 'entity_def', $id,
                '确认实体类型 → ' . self::kindLabel($kind) . '（protect_level=' . $protect . '）', ['module' => 'entity-modeling']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'kind' => $kind, 'protect_level' => $protect];
    }

    /* ══════════════════════════════════════════════════════════════════
       五、写：字段增 / 改 / 删（落到该实体所属轨的真实表）
       ══════════════════════════════════════════════════════════════════ */

    /** 字段类型清单（**复用 dict_meta**，⛔ 不新造枚举 —— EM-01 §4.3）*/
    public function fieldTypes(): array
    {
        $out = [];
        try {
            $st = $this->pdo->prepare("SELECT DISTINCT master_data_type FROM dict_meta WHERE master_data_type IS NOT NULL AND master_data_type <> '' ORDER BY master_data_type");
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) { $out[(string) $v] = (string) $v; }
        } catch (Throwable $e) { /* 降级：给最小集合 */ }
        if (!$out) {
            $out = ['text' => '文本', 'number' => '数字', 'date' => '日期', 'select' => '下拉', 'bool' => '开关', 'textarea' => '多行文本'];
        }
        return $out;
    }

    /** 新增字段 */
    public function addField(?array $me, int $entId, array $d): array
    {
        $ent = $this->get($entId);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $g = $this->enforceWrite($me, $ent, 'field_add');
        if (!$g['ok']) { return $g; }

        $m = self::TRACK_MAP[$ent['track']] ?? null;
        if (!$m) { return ['ok' => false, 'error' => '未知轨：' . $ent['track']]; }

        $name  = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($d['field_name'] ?? '')));
        $label = trim((string) ($d['field_label'] ?? ''));
        $type  = (string) ($d['field_type'] ?? 'text');
        $req   = (int) ($d['required'] ?? 0);
        $len   = (int) ($d['field_len'] ?? 0);
        if ($name === '') { return ['ok' => false, 'error' => '字段名不能为空（仅字母数字下划线）']; }
        if ($label === '') { $label = $name; }

        $now = date('Y-m-d H:i:s');
        $key = (string) $ent['track_key'];
        $tbl = $m['table'];

        /* 唯一性预检：同轨同实体下字段名不得重复 */
        $chk = $this->pdo->prepare("SELECT COUNT(*) FROM $tbl WHERE {$m['key']}=? AND {$m['name']}=?");
        $chk->execute([$key, $name]);
        if ((int) $chk->fetchColumn() > 0) { return ['ok' => false, 'error' => "字段 {$name} 已存在"]; }

        /* 分轨写（每轨列名不同 —— 这是"三轨真实差异"，不做假统一）*/
        try {
            if ($ent['track'] === 'master') {
                $max = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order),0)+1 FROM master_field_defs WHERE master_code=?');
                $max->execute([$key]);
                $so = (int) $max->fetchColumn();
                $this->pdo->prepare('INSERT INTO master_field_defs (master_code,tab_key,group_title,field_name,field_label,data_type,input_type,fill_type,width,required,field_len,sort_order,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$key, (string) ($d['tab_key'] ?? 'base'), (string) ($d['group_title'] ?? '基础档案'), $name, $label,
                               (string) ($d['data_type'] ?? 'string'), $type, 'manual', (string) ($d['width'] ?? '1/4'),
                               $req, $len, $so, 'active', $now, $now]);
            } elseif ($ent['track'] === 'legacy') {
                $max = $this->pdo->prepare('SELECT COALESCE(MAX(sort),0)+1 FROM field_meta WHERE entity=?');
                $max->execute([$key]);
                $so = (int) $max->fetchColumn();
                $this->pdo->prepare('INSERT INTO field_meta (entity,field,label,ftype,required,f_len,sort,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?,?,1,?,?)')
                    ->execute([$key, $name, $label, $type, $req, $len, $so, $now, $now]);
            } else { /* onto */
                $this->pdo->prepare('INSERT INTO cat_field (category_code,ont_type,field_code,field_name,data_type,disabled,field_len) VALUES (?,?,?,?,?,0,?)')
                    ->execute([$key, (string) ($d['ont_type'] ?? 'org'), $name, $label, $type, $len]);
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '写库失败：' . $e->getMessage()];
        }

        try {
            OpLogService::log('add', $tbl, 0, "实体建模新增字段 {$name}（{$label}）→ {$tbl}.{$key}", ['module' => 'entity-modeling']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'field' => $name];
    }

    /** 修改字段（仅改「显示名 / 类型 / 必填 / 长度」—— 改名会牵动绑定，本版禁改）*/
    public function updateField(?array $me, int $entId, int $fid, array $d): array
    {
        $ent = $this->get($entId);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $g = $this->enforceWrite($me, $ent, 'field_update');
        if (!$g['ok']) { return $g; }
        $m = self::TRACK_MAP[$ent['track']] ?? null;
        if (!$m) { return ['ok' => false, 'error' => '未知轨']; }

        $label = trim((string) ($d['field_label'] ?? ''));
        $type  = (string) ($d['field_type'] ?? '');
        $req   = (int) ($d['required'] ?? 0);
        $len   = (int) ($d['field_len'] ?? 0);
        $now   = date('Y-m-d H:i:s');
        $tbl   = $m['table'];

        try {
            if ($ent['track'] === 'master') {
                $this->pdo->prepare('UPDATE master_field_defs SET field_label=?, input_type=?, required=?, field_len=?, updated_at=? WHERE id=?')
                    ->execute([$label, $type, $req, $len, $now, $fid]);
            } elseif ($ent['track'] === 'legacy') {
                $this->pdo->prepare('UPDATE field_meta SET label=?, ftype=?, required=?, f_len=?, updated_at=? WHERE id=?')
                    ->execute([$label, $type, $req, $len, $now, $fid]);
            } else {
                $this->pdo->prepare('UPDATE cat_field SET field_name=?, data_type=?, field_len=? WHERE id=?')
                    ->execute([$label, $type, $len, $fid]);
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '更新失败：' . $e->getMessage()];
        }
        try { OpLogService::log('update', $tbl, $fid, "实体建模改字段 id={$fid}", ['module' => 'entity-modeling']); } catch (Throwable $e) {}
        return ['ok' => true];
    }

    /** 删除字段（**先引用预检** —— 承「表单删除 7 引用方预检」先例，EM-02 C-2）*/
    public function deleteField(?array $me, int $entId, int $fid): array
    {
        $ent = $this->get($entId);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $g = $this->enforceWrite($me, $ent, 'field_delete');
        if (!$g['ok']) { return $g; }
        $m = self::TRACK_MAP[$ent['track']] ?? null;
        if (!$m) { return ['ok' => false, 'error' => '未知轨']; }

        /* 取该字段名（供引用预检）*/
        $st = $this->pdo->prepare('SELECT * FROM ' . $m['table'] . ' WHERE id=?');
        $st->execute([$fid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => false, 'error' => '字段不存在']; }
        $fname = (string) ($row[$m['name']] ?? '');
        $key = (string) $ent['track_key'];

        /* ① 引用预检：该字段是否被表单控件绑定（layout.controls[*].name）*/
        $refs = $this->countFieldRefs($key, $fname);
        if ($refs > 0) {
            try { OpLogService::log('delete_refused', $m['table'], $fid, "字段 {$fname} 被 {$refs} 处引用，拒绝删除", ['module' => 'entity-modeling']); } catch (Throwable $e) {}
            return ['ok' => false, 'error' => "字段「{$fname}」被 {$refs} 张表单引用，不能删除（请先在设计器中解绑）", 'refs' => $refs];
        }
        try {
            $this->pdo->prepare('DELETE FROM ' . $m['table'] . ' WHERE id=?')->execute([$fid]);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '删除失败：' . $e->getMessage()];
        }
        try { OpLogService::log('delete', $m['table'], $fid, "实体建模删除字段 {$fname}", ['module' => 'entity-modeling']); } catch (Throwable $e) {}
        return ['ok' => true];
    }

    /** 该字段被多少张表单的控件绑定（扫 form_defs.layout.controls[*].name）*/
    public function countFieldRefs(string $entityKey, string $fieldName): int
    {
        if ($fieldName === '') { return 0; }
        $n = 0;
        $st = $this->pdo->prepare('SELECT layout FROM form_defs WHERE entity=? OR code=?');
        $st->execute([$entityKey, $entityKey]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lay) {
            $j = json_decode((string) $lay, true);
            if (!is_array($j)) { continue; }
            foreach ((array) ($j['controls'] ?? []) as $c) {
                if (is_array($c) && (string) ($c['name'] ?? '') === $fieldName) { $n++; break; }
            }
        }
        return $n;
    }

    /* ══════════════════════════════════════════════════════════════════
       六、该实体名下的表单（⚠️ 修「表单不存在」—— 颜如栅 2026-09-15 · 老路实测报）
       ══════════════════════════════════════════════════════════════════
       ★ **根因**：我把 `ent_key`（**实体键**）当 `form_defs.code`（**表单代号**）用
         ⇒ 跳设计器报「表单不存在」（**老路实测**）。
       ★ **实测对应关系**：`form_defs.entity == entity_def.ent_key`
         —— **实体键是"实体"，表单代号是"表单"**，且 **一对多**
         （实测：`custom_form_52` ⇒ 3 张表单 f-custom_form_52 / F1786250657022 / mertail）。
       ★ **正解**：本方法按实体查其名下表单；**UI 侧策略**：
         0 张 ⇒ 明确提示"该实体暂无表单"；1 张 ⇒ 直达设计器；**多张 ⇒ 列出让用户选**。
       ⚠️ **注意**：`entity_def.track_key` 在 legacy 轨 == ent_key 本身，**也不是表单代号**
          ⇒ **同样不可当 `code` 用**（这是同一个坑的第二种踩法）。
     */
    public function formsOf(array $ent): array
    {
        $k = (string) ($ent['ent_key'] ?? '');
        if ($k === '') { return []; }
        $st = $this->pdo->prepare('SELECT code, name, design_mode, published, entity FROM form_defs WHERE entity=? ORDER BY id');
        $st->execute([$k]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /* ══════════════════════════════════════════════════════════════════
       七、🔴 P-3 · `unconfigured` 态（EM-05 F2 / EM-02 §3.3 L-2）
       ══════════════════════════════════════════════════════════════════
       ★ **病根**：`Perm::fieldMode()` 无规则时 `return 'write'`（**fail-open**）
         ⇒ **"没设防"与"已允许"在 UI 上长得一样** ⇒ 管理者会把「没配过」看成「配好了」——
         **EM-05 F2 判定：这比不设防更危险（安全误判）**。
       ★ **我的做法（守 B.5「不重复造轮子」+ 不越界改他人核心文件）**：
         **不改 `core/Perm.php`**（它是全平台共享件、61 路由消费 ⇒ 改返回值语义风险极高）
         ⇒ **在本服务层做【包装】**：先问 `Perm::fieldMode()` 拿原值，**再补判"是否真的配过"**
           —— 判据 = `perm_rules` 里是否存在 **`obj_type='field' AND obj_key=<字段>` 且对当前用户命中** 的行。
       ★ **四态 + 一态**：`write / read / mask / hidden`（Perm 原有）＋ **`unconfigured`**（本次新增）
       ⚠️ **边界**：`unconfigured` **不是**第 5 种权限，而是**"尚未配置"的可见态** ——
          它**不改变运行期写入效力**（运行期仍按 `Perm::fieldMode` 的 `write` 走），
          **只改变【呈现】**：UI 显示"空心灰点 / ⚠ 未配置"，让管理者**看见"这里没设防"**。
     */
    public const FIELD_UNCONFIGURED = 'unconfigured';

    /**
     * 字段权限模式（**带 unconfigured 态**）
     * @return array{mode:string, configured:bool, source:string}
     */
    public function fieldModeEx(string $entity, string $field, array $u): array
    {
        /* ① 先用 Perm 拿运行期真实效力（**不改它**）*/
        $mode = 'write';
        try {
            require_once __DIR__ . '/Perm.php';
            $mode = (string) Perm::fieldMode($entity, $field, $u);
        } catch (Throwable $e) { /* 降级：保守当 write（与 Perm 原行为一致）*/ }

        /* ② 再独立判"是否配过"（**这才是 unconfigured 的判据**）*/
        $configured = false;
        try {
            $st = $this->pdo->prepare("SELECT roles FROM perm_rules WHERE enabled=1 AND obj_type='field' AND entity=? AND obj_key=?");
            $st->execute([$entity, $field]);
            $mine = (array) ($u['roles'] ?? [$u['role'] ?? '']);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $roles) {
                $rs = array_map('trim', array_filter(explode(',', (string) $roles)));
                if (!$rs) { $configured = true; break; }              /* 空 roles = 所有人 */
                if (array_intersect($mine, $rs)) { $configured = true; break; }
            }
        } catch (Throwable $e) { /* 查不到 ⇒ 当未配置（保守）*/ }

        return [
            'mode' => $configured ? $mode : self::FIELD_UNCONFIGURED,
            'configured' => $configured,
            'source' => $configured ? 'perm_rules' : 'none',
            /* ⚠️ **L5 实测修正（颜如栅 2026-09-15）**：加一个"该字段在库中是否有任何规则"的独立标记。
               原因：管理员配了规则给「clerk」，但他自己是「admin」⇒ 对他来说仍是 unconfigured
               ⇒ 从**管理员视角**看像"没配成功"（**体验缺陷**）。
               ⇒ 补 `has_any_rule`：**"对谁的"区分开** ——
                 · `configured` = **对我命中**（运行期真实效力口径）← 保持原义不变
                 · `has_any_rule` = **库中存在规则**（配置管理视角）⇒ UI 据此显示「已配(N)对他人」 */
            'has_any_rule' => $this->fieldHasAnyRule($entity, $field),
        ];
    }

    /** 该字段在 `perm_rules` 里是否存在**任何** field 规则（不限角色）—— 供配置管理视角 */
    private function fieldHasAnyRule(string $entity, string $field): bool
    {
        try {
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM perm_rules WHERE enabled=1 AND obj_type='field' AND entity=? AND obj_key=?");
            $st->execute([$entity, $field]);
            return (int) $st->fetchColumn() > 0;
        } catch (Throwable $e) { return false; }
    }

    /* ══════════════════════════════════════════════════════════════════
       八、业务域 + 角色（老路：「业务域角色：起草-提交-复核-核定，可一人兼多」）
       ══════════════════════════════════════════════════════════════════
       ★ **底座已存在**（本席实测）：`domain_role_tpl` **32 行 = 8 域 × 4 级**
           · 域：人事行政／库存物流／生产／研发／财务／质量／采购／销售
           · 级：clerk 职员=**经办** ｜ supervisor 主管=**复核** ｜ manager 经理=**审核** ｜ director 总监=**核定**
         ⚠️ 实测 `action` 列值是「经办/复核/审核/核定」，而老路说的是「**起草-提交**-复核-核定」
            ⇒ **口径差异**：「经办」≈「起草+提交」（**同一级的两个动作**）。
            **本版不擅自改 tpl 数据**（守 B.5 不造数据），**在代码层做映射**并**显式标注该差异**。
       ★ **"可一人兼多"**：`org_roles.action` 一列（实测 13 行）⇒ 同一人可有多条记录 ⇒ **天然支持兼多**。
     */

    /** 业务域清单（从 domain_role_tpl 取，**复用而非新造**）*/
    public function bizDomains(): array
    {
        $out = [];
        try {
            foreach ($this->pdo->query("SELECT DISTINCT domain FROM domain_role_tpl WHERE domain <> '' ORDER BY domain")->fetchAll(PDO::FETCH_COLUMN) as $d) {
                $out[(string) $d] = (string) $d;
            }
        } catch (Throwable $e) { /* 降级为空 */ }
        return $out;
    }

    /** 某业务域的"级 → 动作"清单（老路要的 **起草/提交/复核/核定** 映射）*/
    public function domainRoles(string $domain): array
    {
        $rows = [];
        try {
            $st = $this->pdo->prepare("SELECT level_code, level_name, action FROM domain_role_tpl WHERE domain=? ORDER BY id");
            $st->execute([$domain]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return []; }

        /* ⚠️ 口径映射（**代码层映射，注明差异、不改数据**）：
             tpl.action「经办」⇒ 老路口径的「起草 + 提交」（**同一级的两个动作**）
             tpl.action「复核/审核/核定」⇒ 一一对应 */
        $ACTION_MAP = ['经办' => ['起草', '提交'], '复核' => ['复核'], '审核' => ['审核'], '核定' => ['核定']];
        foreach ($rows as &$r) {
            $a = (string) $r['action'];
            $r['actions'] = $ACTION_MAP[$a] ?? [$a];
            $r['action_raw'] = $a;
        }
        unset($r);
        return $rows;
    }

    /** 用户在某业务域下的可执行动作（**合并多级 ⇒ 支持"一人兼多"**）
     *  ⚠️ 修正（颜如栅 2026-09-15 · L5 实测发现）：
     *    管理员显示"无动作" —— 因为 `admin` 不是 `domain_role_tpl.level_code` 里的任何值。
     *    ⇒ 补：**管理员 = 全域全动作**（与 `Perm::can` 的「admin 永远有全部动作权」**同口径**，承 P0 权限一致性）。
     */
    public function myDomainActions(string $domain, array $u): array
    {
        /* ① 管理员：全域全动作（与 Perm::can L102 同口径） */
        $roles = (array) ($u['roles'] ?? [$u['role'] ?? '']);
        if (array_intersect(['admin', 'developer'], $roles)) {
            $all = [];
            foreach ($this->domainRoles($domain) as $r) {
                foreach ((array) $r['actions'] as $a) { $all[$a] = 1; }
            }
            return array_keys($all);
        }
        /* ② 普通用户：按域内角色级别取动作 */
        $actions = [];
        $myLevels = (array) ($u['domain_levels'][$domain] ?? []);
        /* 兼容：user_roles/org_roles 未提供时，按 roles 里的 level_code 兜底 */
        if (!$myLevels) { $myLevels = $roles; }
        foreach ($this->domainRoles($domain) as $r) {
            if (in_array((string) $r['level_code'], $myLevels, true)) {
                foreach ((array) $r['actions'] as $a) { $actions[$a] = 1; }
            }
        }
        return array_keys($actions);
    }

    /** 设置实体所属业务域（**仅管理员**；业务型才需要，主数据/管理型可留空）*/
    public function setBizDomain(?array $me, int $id, string $domain): array
    {
        $ent = $this->get($id);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $roles = (array) ($me['roles'] ?? []);
        if (!array_intersect(self::PROTECTED_WRITE_ROLES, $roles)) {
            return ['ok' => false, 'error' => '设置业务域需管理员权限'];
        }
        /* 域必须在 tpl 里存在（**防造第 9 套域** —— EM-01 §8.3 红线③） */
        if ($domain !== '' && !isset($this->bizDomains()[$domain])) {
            return ['ok' => false, 'error' => '未知业务域：' . $domain];
        }
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE entity_def SET biz_domain=?, updated_at=? WHERE id=?')->execute([$domain, $now, $id]);
        try {
            OpLogService::log('update', 'entity_def', $id, '设置业务域 → ' . ($domain !== '' ? $domain : '(清空)'), ['module' => 'entity-modeling']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'biz_domain' => $domain];
    }

    /* ══════════════════════════════════════════════════════════════════
       九、子表主外键（**老路：「有主表唯一，子表可多个」**）
       ══════════════════════════════════════════════════════════════════
       ★★ **关键收敛（颜如栅 2026-09-15 · 我自纠）**：
         我原先建的 `entity_def.sub_links` **是"第四套载体"** —— 而**实测事实源已存在**：
         · **`form_defs.sub_tables`** = **真实子表定义**（**6 张表单**已有完整结构：
           `key/name/min_rows/cols[]{field,label,ftype,width,required,sum,expr}/sum_pos/row_height/max_rows`）
         · `entity_meta.sub_tables`（空）｜ `entity_def.sub_links`（我建的，**0/61 非空 = 空壳**）
         ⚠️ 这违背了 **EM-01 §8.3 红线「必须先决定在管哪一轨，否则新 APP 建成第四套并行」** —— **我认账**。
       ★★ **正解（本版）**：**不再自存子表结构**，改为**在既有事实源上做"实体级主外键声明"**：
         · **子表定义** = `form_defs.sub_tables`（**只读引用，不复制**）
         · **主外键关系** = `entity_def.sub_links`（**存"引用"而非"副本"**）：
             `[{form: 'po-order', sub_key: 'items', fk: 'order_no', ref: 'po_no'}]`
             含义：表单 `po-order` 的子表 `items`，其外键字段 `order_no` →
                   指向【本实体】的主键字段 `po_no`。
         · 「**主表唯一**」= 一个实体对每个子表只有一组 (fk→ref)；「**子表可多个**」= 数组可多元素。
     */

    /** 取该实体名下**所有子表**（**只读引用 form_defs.sub_tables**，并合并已声明的主外键）*/
    public function subTablesOf(array $ent): array
    {
        $out = [];
        $links = $this->subLinksOf($ent);              /* [{form, sub_key, fk, ref}] */
        $byKey = [];
        foreach ($links as $l) { $byKey[$l['form'] . '|' . $l['sub_key']] = $l; }

        /* ⚠️🔴 **关联机制判据（颜如栅 2026-09-15 · 老路问「主表和子表通过什么关联？」·实测 form.php L285-315）**：
           · 子表控件的 **`table` 属性为空** ⇒ 走 **JSON 内嵌**：
               子表行存在 `generic_records.data_json._subs[子表键]` ⇒ **关联 = 同一个 JSON 对象**（无外键）
           · 子表控件的 **`table` 属性有值** ⇒ 走 **独立表**：
               `SubTableService::ensureTable()` 建表（含 `parent_id INTEGER`）
               ＋ `replaceRows($tbl, $retId, …)` ⇒ **关联 = `parent_id` → 主记录 id（真外键）**
           ⇒ **两种机制必须显式讲明白**（否则用户以为"有关联"却不知道靠什么关联）。 */
        foreach ($this->formsOf($ent) as $f) {
            /* 先取该表单里所有 subtable 控件：name → table（判机制用） */
            $ctlTable = [];
            $stL = $this->pdo->prepare('SELECT layout FROM form_defs WHERE code=?');
            $stL->execute([(string) $f['code']]);
            $lay = json_decode((string) $stL->fetchColumn(), true);
            if (is_array($lay)) {
                foreach ((array) ($lay['controls'] ?? []) as $c) {
                    if (is_array($c) && ($c['type'] ?? '') === 'subtable') {
                        $ctlTable[(string) ($c['name'] ?? '')] = (string) ($c['table'] ?? '');
                    }
                }
            }
            $st = $this->pdo->prepare('SELECT sub_tables FROM form_defs WHERE code=?');
            $st->execute([(string) $f['code']]);
            $raw = (string) $st->fetchColumn();
            $defs = json_decode($raw, true);
            if (!is_array($defs)) { continue; }
            foreach ($defs as $d) {
                if (!is_array($d)) { continue; }
                $k = (string) ($d['key'] ?? '');
                $lk = $byKey[$f['code'] . '|' . $k] ?? null;
                $tbl = (string) ($ctlTable[$k] ?? '');
                $mech = ($tbl !== '') ? 'table' : 'json';
                $out[] = [
                    'form'      => (string) $f['code'],
                    'form_name' => (string) $f['name'],
                    'sub_key'   => $k,
                    'sub_name'  => (string) ($d['name'] ?? $k),
                    'cols'      => count((array) ($d['cols'] ?? [])),
                    'cols_list' => (array) ($d['cols'] ?? []),
                    'min_rows'  => (int) ($d['min_rows'] ?? 0),
                    'max_rows'  => (int) ($d['max_rows'] ?? 0),
                    /* 🆕 关联机制（本版核心）*/
                    'mechanism'      => $mech,
                    'table_name'     => $tbl,
                    'json_path'      => '_subs.' . $k,
                    'table_exists'   => $mech === 'table' ? $this->tableExists($tbl) : null,
                    'table_row_count' => ($mech === 'table' && $tbl !== '') ? $this->tableRowCount($tbl) : null,
                    /* 主外键声明（**可能未声明** ⇒ 前端显示"未声明"而非假装有）*/
                    'fk'        => $lk['fk'] ?? '',
                    'ref'       => $lk['ref'] ?? '',
                    'declared'  => (bool) $lk,
                ];
            }
        }
        return $out;
    }

    /** 该独立表是否存在 */
    private function tableExists(string $t): bool
    {
        if ($t === '') { return false; }
        try {
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?");
            $st->execute([$t]);
            return (int) $st->fetchColumn() > 0;
        } catch (Throwable $e) { return false; }
    }

    /** 独立表行数（供"数据量"提示）*/
    private function tableRowCount(string $t): int
    {
        if ($t === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $t)) { return 0; }
        try { return (int) $this->pdo->query("SELECT COUNT(*) FROM \"$t\"")->fetchColumn(); }
        catch (Throwable $e) { return 0; }
    }

    /**
     * 🧭 关联机制推荐（**老路口径** · 颜如栅 2026-09-15）
     * ══════════════════════════════════════════════════════════════════
     * 老路原话：「**一般情况下主数据用 json 问题不大。数据定死后不怎么增长，
     *            但是业务数据可能几十上百条子表行，就需要用 table。**」
     * ⇒ 判据：**按实体类型（ent_kind）给推荐**，并**说明理由**（不空推荐）。
     */
    public function recommendMechanism(array $ent, int $subCount = 0): array
    {
        $kind = (string) ($ent['ent_kind'] ?? 'unknown');
        if ($kind === self::KIND_MASTER) {
            return ['rec' => 'json', 'level' => 'ok', 'title' => '推荐 JSON 内嵌',
                'why' => '主数据子表行**定死、不增长**（如物料规格、科目明细）⇒ JSON 内嵌足够，且**读写更简单**（同一条记录一并保存）。'];
        }
        if ($kind === self::KIND_BIZ) {
            return ['rec' => 'table', 'level' => 'warn', 'title' => '建议改用独立表',
                'why' => '业务数据子表行**可能几十上百条**（如采购明细、会计分录）⇒ **JSON 会拖大主记录、查询/分页/汇总都变慢**，应配 `table` 走独立表 + `parent_id` 外键。'];
        }
        if ($kind === self::KIND_MGR) {
            return ['rec' => 'json', 'level' => 'ok', 'title' => '推荐 JSON 内嵌',
                'why' => '管理类（请假/报销）子表行通常**很少** ⇒ JSON 内嵌足够。'];
        }
        return ['rec' => '?', 'level' => 'info', 'title' => '类型未确认，暂不推荐',
            'why' => '确认实体类型后（主数据/业务/管理）会给出对应推荐。'];
    }

    /** 读该实体的主外键声明（容错解析）*/
    public function subLinksOf(array $ent): array
    {
        $raw = (string) ($ent['sub_links'] ?? '[]');
        $j = json_decode($raw, true);
        if (!is_array($j)) { return []; }
        $out = [];
        foreach ($j as $x) {
            if (!is_array($x)) { continue; }
            $out[] = [
                'form'    => (string) ($x['form'] ?? ''),
                'sub_key' => (string) ($x['sub_key'] ?? ''),
                'fk'      => (string) ($x['fk'] ?? ''),
                'ref'     => (string) ($x['ref'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * 声明/修改某子表的主外键（**仅管理员**）
     * @param string $form 该子表所属表单代号（**必须是本实体名下的表单**）
     * @param string $subKey 子表键（form_defs.sub_tables[].key）
     * @param string $fk 子表侧外键字段
     * @param string $ref 本实体侧主键字段
     */
    public function setSubLink(?array $me, int $id, string $form, string $subKey, string $fk, string $ref): array
    {
        $ent = $this->get($id);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $roles = (array) ($me['roles'] ?? []);
        if (!array_intersect(self::PROTECTED_WRITE_ROLES, $roles)) {
            return ['ok' => false, 'error' => '声明主外键需管理员权限'];
        }
        /* ① 该表单必须是本实体名下的（**防跨实体乱挂**）*/
        $ok = false;
        foreach ($this->formsOf($ent) as $f) { if ((string) $f['code'] === $form) { $ok = true; break; } }
        if (!$ok) { return ['ok' => false, 'error' => '表单 ' . $form . ' 不属于本实体']; }
        /* ② 子表键必须真实存在（**防造不存在的子表**）*/
        $st = $this->pdo->prepare('SELECT sub_tables FROM form_defs WHERE code=?');
        $st->execute([$form]);
        $defs = json_decode((string) $st->fetchColumn(), true);
        $keys = [];
        if (is_array($defs)) { foreach ($defs as $d) { if (is_array($d)) { $keys[] = (string) ($d['key'] ?? ''); } } }
        if (!in_array($subKey, $keys, true)) { return ['ok' => false, 'error' => '子表键不存在：' . $subKey]; }

        /* ③ 合并写入（**同 form+sub_key 覆盖；否则追加** —— 保证"主表唯一"）*/
        $links = $this->subLinksOf($ent);
        $found = false;
        foreach ($links as &$l) {
            if ($l['form'] === $form && $l['sub_key'] === $subKey) { $l['fk'] = $fk; $l['ref'] = $ref; $found = true; }
        }
        unset($l);
        if (!$found) { $links[] = ['form' => $form, 'sub_key' => $subKey, 'fk' => $fk, 'ref' => $ref]; }

        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE entity_def SET sub_links=?, updated_at=? WHERE id=?')
            ->execute([json_encode($links, JSON_UNESCAPED_UNICODE), $now, $id]);
        try {
            OpLogService::log('update', 'entity_def', $id,
                "声明子表主外键：{$form}.{$subKey} 的 {$fk} → 本实体 {$ref}", ['module' => 'entity-modeling']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'links' => $links];
    }

    /**
     * 清除某子表的主外键声明
     */
    public function clearSubLink(?array $me, int $id, string $form, string $subKey): array
    {
        $ent = $this->get($id);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $roles = (array) ($me['roles'] ?? []);
        if (!array_intersect(self::PROTECTED_WRITE_ROLES, $roles)) {
            return ['ok' => false, 'error' => '清除主外键需管理员权限'];
        }
        $links = array_values(array_filter($this->subLinksOf($ent), function ($l) use ($form, $subKey) {
            return !($l['form'] === $form && $l['sub_key'] === $subKey);
        }));
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE entity_def SET sub_links=?, updated_at=? WHERE id=?')
            ->execute([json_encode($links, JSON_UNESCAPED_UNICODE), $now, $id]);
        try { OpLogService::log('update', 'entity_def', $id, "清除子表主外键：{$form}.{$subKey}", ['module' => 'entity-modeling']); } catch (Throwable $e) {}
        return ['ok' => true, 'links' => $links];
    }

    /* ══════════════════════════════════════════════════════════════════
       十、字段权限的**读写配置**（让 P-3 的「○未配置」可点开配置，闭环）
       ══════════════════════════════════════════════════════════════════
       ★ 落点 = **既有 `perm_rules`**（obj_type='field'）—— **不新造表**（守 B.10.3 元数据设施铁律）
       ★ 语义：为【实体 × 字段 × 角色】写一条 mode（write/read/mask/hidden）
         · 空 roles = 所有人
         · 「未配置」= 无任何行 ⇒ P-3 的 unconfigured 态
     */

    /** 读某实体全部字段权限规则（供 UI 展示/编辑）*/
    public function fieldPermRules(array $ent): array
    {
        $rows = [];
        try {
            $st = $this->pdo->prepare("SELECT id, obj_key AS `field`, roles, mode, enabled FROM perm_rules WHERE obj_type='field' AND entity=? ORDER BY id");
            $st->execute([(string) $ent['ent_key']]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return []; }
        return $rows;
    }

    /** 设置某字段对某角色的权限（**仅管理员**）—— `roles=''` 表示所有人 */
    public function setFieldPerm(?array $me, int $id, string $field, string $roles, string $mode): array
    {
        $ent = $this->get($id);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $myRoles = (array) ($me['roles'] ?? []);
        if (!array_intersect(self::PROTECTED_WRITE_ROLES, $myRoles)) {
            return ['ok' => false, 'error' => '配置字段权限需管理员权限'];
        }
        if (!in_array($mode, ['write', 'read', 'mask', 'hidden'], true)) {
            return ['ok' => false, 'error' => '非法权限模式（write/read/mask/hidden）'];
        }
        /* 字段必须真实存在（**防给幽灵字段配权限**）*/
        $names = array_column($this->fields($ent), 'name');
        if (!in_array($field, $names, true)) { return ['ok' => false, 'error' => '字段不存在：' . $field]; }

        $entKey = (string) $ent['ent_key'];
        $now = date('Y-m-d H:i:s');

        /* 规则角色清单一律**规范化排序**（防 'a,b' 与 'b,a' 存成两条 —— 破坏"主表唯一"）*/
        $rs = array_values(array_unique(array_filter(array_map('trim', explode(',', $roles)))));
        sort($rs);
        $rolesN = implode(',', $rs);

        /* upsert：同 entity+field+roles ⇒ 更新；否则插入 */
        $st = $this->pdo->prepare("SELECT id FROM perm_rules WHERE obj_type='field' AND entity=? AND obj_key=? AND roles=? LIMIT 1");
        $st->execute([$entKey, $field, $rolesN]);
        $rid = (int) $st->fetchColumn();
        if ($rid > 0) {
            $this->pdo->prepare('UPDATE perm_rules SET mode=?, enabled=1, updated_at=? WHERE id=?')->execute([$mode, $now, $rid]);
        } else {
            $this->pdo->prepare("INSERT INTO perm_rules (obj_type, obj_key, entity, roles, mode, enabled, created_by, created_at, updated_at) VALUES ('field',?,?,?,?,1,?,?,?)")
                ->execute([$field, $entKey, $rolesN, $mode, (string) ($me['username'] ?? ''), $now, $now]);
        }
        try {
            OpLogService::log('perm', 'perm_rules', 0,
                "配置字段权限：{$entKey}.{$field} 对【" . ($rolesN !== '' ? $rolesN : '所有人') . "】= {$mode}", ['module' => 'entity-modeling']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'field' => $field, 'roles' => $rolesN, 'mode' => $mode];
    }

    /** 删除某字段权限规则（**回到"未配置"**）*/
    public function delFieldPerm(?array $me, int $id, int $ruleId): array
    {
        $ent = $this->get($id);
        if (!$ent) { return ['ok' => false, 'error' => '实体不存在']; }
        $myRoles = (array) ($me['roles'] ?? []);
        if (!array_intersect(self::PROTECTED_WRITE_ROLES, $myRoles)) {
            return ['ok' => false, 'error' => '删除字段权限需管理员权限'];
        }
        /* 只允许删本实体的规则（**防跨实体误删**）*/
        $st = $this->pdo->prepare("SELECT id FROM perm_rules WHERE id=? AND obj_type='field' AND entity=?");
        $st->execute([$ruleId, (string) $ent['ent_key']]);
        if (!$st->fetchColumn()) { return ['ok' => false, 'error' => '规则不存在或不属于本实体']; }
        $this->pdo->prepare('DELETE FROM perm_rules WHERE id=?')->execute([$ruleId]);
        try { OpLogService::log('perm', 'perm_rules', $ruleId, '删除字段权限规则', ['module' => 'entity-modeling']); } catch (Throwable $e) {}
        return ['ok' => true];
    }
}
