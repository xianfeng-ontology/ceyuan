<?php
/* ═══════════════════════════════════════════════════════════
 * 📖 TermCatalogService · 本体上下文层（T0–T5 · 对标 Auto Ontology）
 * 2026-10-26 · 基如山位
 * 原则：未认证术语不得当权威；冲突未裁决不得自动选；答案必须带来源。
 * 铁律：认证才回灌版本；只读词元按所有者鉴权；不引入外部技术栈。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class TermCatalogService
{
    public static function key(string $term): string
    {
        return mb_strtoupper(preg_replace('/[\s，。？！?？、：:；;（）()]+/u', '', trim($term)));
    }

    /* ── T0 发现：从 field_meta / cat_field / dict_meta 抽候选并排序 ── */
    public static function discover(int $top = 50): array
    {
        $pdo = Database::pdo();
        $cand = [];
        foreach ($pdo->query("SELECT entity, field, label, fd_desc FROM field_meta") as $r) {
            $term = trim((string) (($r['label'] !== '' ? $r['label'] : $r['field'])));
            if ($term === '') { continue; }
            $k = self::key($term);
            if (!isset($cand[$k])) { $cand[$k] = ['term' => $term, 'entity' => $r['entity'], 'field' => $r['field'], 'definition' => trim((string) $r['fd_desc']), 'hits' => 0, 'source' => 'field_meta']; }
            $cand[$k]['hits']++;
            if ($cand[$k]['definition'] === '' && trim((string) $r['fd_desc']) !== '') { $cand[$k]['definition'] = trim((string) $r['fd_desc']); }
        }
        foreach ($pdo->query("SELECT field_name, description, COUNT(*) n FROM cat_field GROUP BY field_name LIMIT 500") as $r) {
            $term = trim((string) $r['field_name']);
            if ($term === '') { continue; }
            $k = self::key($term);
            if (!isset($cand[$k])) { $cand[$k] = ['term' => $term, 'entity' => '', 'field' => (string) $r['field_name'], 'definition' => trim((string) $r['description']), 'hits' => 0, 'source' => 'cat_field']; }
            $cand[$k]['hits'] += (int) $r['n'];
        }
        uasort($cand, fn($a, $b) => $b['hits'] <=> $a['hits']);
        $top = array_slice(array_values($cand), 0, $top);
        $certified = (int) $pdo->query("SELECT COUNT(*) FROM term_catalog WHERE status='certified'")->fetchColumn();
        return ['ok' => true, 'candidates' => $top, 'total_candidates' => count($cand), 'certified_now' => $certified,
            'definition_coverage' => count(array_filter($top, fn($c) => $c['definition'] !== '')) . '/' . count($top)];
    }

    /* ── T1 种子：把候选写成 draft（幂等；有定义的保留定义） ── */
    public static function seed(int $top = 50): array
    {
        $d = self::discover($top);
        $pdo = Database::pdo();
        $ins = $pdo->prepare("INSERT OR IGNORE INTO term_catalog (term,term_key,entity,field,definition,source,status,created_at,updated_at) VALUES (?,?,?,?,?,?, 'draft', ?, ?)");
        $n = 0;
        foreach ($d['candidates'] as $c) {
            $ins->execute([$c['term'], self::key($c['term']), (string) $c['entity'], (string) $c['field'], (string) $c['definition'], (string) $c['source'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
            $n += $ins->rowCount();
        }
        return ['ok' => true, 'seeded' => $n] + self::stats();
    }

    public static function list(string $status = '', int $limit = 200): array
    {
        $pdo = Database::pdo();
        $sql = "SELECT * FROM term_catalog";
        $args = [];
        if ($status !== '') { $sql .= " WHERE status=?"; $args[] = $status; }
        $sql .= " ORDER BY status, term LIMIT $limit";
        $st = $pdo->prepare($sql); $st->execute($args);
        return ['ok' => true, 'terms' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    /* ── T1 认证：draft→review→certified/rejected；认证才升版本 ── */
    public static function certify(int $id, string $user, array $d = []): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM term_catalog WHERE id=?"); $st->execute([$id]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { return ['ok' => false, 'error' => '术语不存在']; }
        $def = trim((string) ($d['definition'] ?? $t['definition']));
        $owner = trim((string) ($d['owner'] ?? $t['owner']));
        if ($def === '' || $owner === '') { return ['ok' => false, 'error' => '认证须有 definition 与 owner（不许空认证）']; }
        $status = (string) ($d['action'] ?? 'certified') === 'reject' ? 'rejected' : 'certified';
        $pdo->prepare("UPDATE term_catalog SET definition=?, owner=?, status=?, version=version+1, decided_by=?, decided_at=?, updated_at=? WHERE id=?")
            ->execute([$def, $owner, $status, $user, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $id]);
        return ['ok' => true, 'status' => $status, 'version' => (int) $t['version'] + 1];
    }

    /* ── T2 冲突：同词多条（不同实体/不同定义） ── */
    public static function detectConflicts(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT * FROM term_catalog")->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        foreach ($rows as $r) { $by[$r['term_key']][] = $r; }
        $n = 0;
        foreach ($by as $k => $group) {
            $defs = array_unique(array_filter(array_map(fn($x) => trim((string) $x['definition']), $group)));
            $ents = array_unique(array_filter(array_map(fn($x) => trim((string) $x['entity']), $group)));
            if (count($group) > 1 && (count($defs) > 1 || count($ents) > 1)) {
                $exists = $pdo->prepare("SELECT COUNT(*) FROM term_conflicts WHERE term_key=? AND status='open'"); $exists->execute([$k]);
                if ((int) $exists->fetchColumn() === 0) {
                    $pdo->prepare("INSERT INTO term_conflicts (term_key,term,candidates_json,status,created_at) VALUES (?,?,?, 'open', ?)")
                        ->execute([$k, $group[0]['term'], json_encode(array_map(fn($x) => ['id' => (int) $x['id'], 'entity' => $x['entity'], 'field' => $x['field'], 'definition' => $x['definition']], $group), JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s')]);
                    $n++;
                }
            }
        }
        return ['ok' => true, 'new_conflicts' => $n, 'open_total' => (int) $pdo->query("SELECT COUNT(*) FROM term_conflicts WHERE status='open'")->fetchColumn()];
    }

    public static function conflicts(): array
    {
        $pdo = Database::pdo();
        return ['ok' => true, 'conflicts' => $pdo->query("SELECT * FROM term_conflicts ORDER BY status, id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC)];
    }

    public static function resolveConflict(int $id, string $decision, string $user): array
    {
        if (trim($decision) === '') { return ['ok' => false, 'error' => '裁决内容必填']; }
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE term_conflicts SET status='resolved', decision=?, decided_by=?, decided_at=? WHERE id=?")
            ->execute([$decision, $user, date('Y-m-d H:i:s'), $id]);
        return ['ok' => true];
    }

    /* ── T3 术语解析：问题→术语；**认证即闸门**（2026-12-09）──
       依据：外部文章《Auto Ontology》——「只有被打上认证徽章的语义模型，才允许通过 MCP 等出口
       被 Agent 当作可信事实使用」；坑#2「不认证就开放给 Agent ⇒ 基于错误语义给结论」。
       改前实测：resolve() 返回全部命中术语，未认证只打 warning（软提示）⇒ 照样能被当权威用。
       现改：区分 authoritative（certified）与 draft，**未认证的 definition 一律加"草案不可作为结论依据"前缀**，
       并给出 gate 状态供上层硬判。 */
    public static function resolve(string $question, string $user = ''): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT * FROM term_catalog")->fetchAll(PDO::FETCH_ASSOC);
        $used = [];
        foreach ($rows as $r) {
            $term = (string) $r['term'];
            if ($term !== '' && mb_stripos($question, $term) !== false) {
                $cert = ((string) $r['status'] === 'certified');
                $def = (string) $r['definition'];
                $rank = (int) ($r['source_rank'] ?? 0);
                $used[] = [
                    'term' => $term,
                    'status' => $r['status'],
                    'authoritative' => $cert,
                    /* 未认证定义一律降级标注：防止上层把草案当权威 */
                    'definition' => $cert ? $def : ('[未认证草案·不可作为结论依据] ' . $def),
                    'owner' => $r['owner'], 'source' => $r['source'],
                    /* 🏅 来源权威度（2026-12-10）：100 人工认证 / 60 人工起草 / 30 机器推断 / 10 测试 */
                    'source_rank' => $rank,
                    'rank_label' => self::rankLabel($rank),
                    /* ⚠ 测试数据即使 certified 也不得冒充权威（2026-12-10） */
                    'testing' => ($rank > 0 && $rank <= 10),
                    'version' => (int) $r['version'], 'term_id' => (int) $r['id'],
                ];
                if ($user !== '') {
                    $pdo->prepare("INSERT INTO term_usage (term_key,question,asked_by,at) VALUES (?,?,?,?)")
                        ->execute([$r['term_key'], mb_substr($question, 0, 300), $user, date('Y-m-d H:i:s')]);
                }
            }
        }
        /* 🏅 按权威度降序（人工认证优先于机器推断）；同分保持原序 */
        usort($used, fn($a, $b) => ($b['source_rank'] <=> $a['source_rank']));
        $auth = array_values(array_filter($used, fn($u) => !empty($u['authoritative'])));
        $un = array_values(array_filter($used, fn($u) => empty($u['authoritative'])));
        return [
            'ok' => true,
            'terms' => $used,
            'authoritative_terms' => $auth,
            'uncertified' => $un,
            /* 🔒 闸门三态：pass=有已认证术语可作依据；no_authoritative=只命中草案（不得下结论）；none=没命中任何术语 */
            'gate' => $auth ? 'pass' : ($used ? 'no_authoritative' : 'none'),
            'warning' => $un ? ('含未认证术语：' . implode('、', array_map(fn($u) => $u['term'], $un))) : '',
            'guidance' => $auth
                ? '可基于已认证术语作答，答案须带术语来源与版本'
                : '未命中已认证术语 ⇒ 只能说明「该说法存在但未认证」，**不得作为结论依据**；如确需使用，请先走认证',
        ];
    }

    /** 🏅 权威度标签（一处定义，多处复用） */
    public static function rankLabel(int $rank): string
    {
        if ($rank >= 100) { return '人工认证'; }
        if ($rank >= 60) { return '人工起草'; }
        if ($rank >= 30) { return '机器推断'; }
        if ($rank >= 10) { return '测试数据'; }
        return '未定级';
    }

    /** 🔒 单术语闸门：能否被当作权威使用（certified + 有可执行 SQL 跑通） */
    public static function gate(string $termKey): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT term, status, sql_text, sql_status FROM term_catalog WHERE term_key=? OR term=? LIMIT 1");
        $st->execute([$termKey, $termKey]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return ['ok' => false, 'gate' => 'not_found', 'error' => '术语不存在：' . $termKey]; }
        $cert = ((string) $r['status'] === 'certified');
        $sqlOk = ((string) ($r['sql_status'] ?? '') === 'passed') && trim((string) ($r['sql_text'] ?? '')) !== '';
        return [
            'ok' => $cert && $sqlOk,
            'term' => (string) $r['term'],
            'certified' => $cert,
            'sql_status' => (string) ($r['sql_status'] ?? 'none'),
            'gate' => (!$cert ? 'uncertified' : (!$sqlOk ? 'no_verified_sql' : 'pass')),
            'reason' => !$cert ? '术语未认证（不可作为权威事实）'
                : (!$sqlOk ? '术语已认证但无可执行 SQL（取不到真实数字）' : ''),
        ];
    }

    /* ══════════════════════════════════════════════════════════════════
     * 🧩 术语 → 可执行 SQL（第三元锚定 · 2026-12-09）
     * 依据：外部《Auto Ontology》——Terms + Relations + **SQL** 三元组；
     *   「没有 SQL 的图谱只能聊天取不到数」。我方现状：82 条术语 0 条有 SQL。
     * 安全约束（全部硬编码，不靠调用方自觉）：
     *   ① 只允许单条 SELECT；禁写/DDL/ATTACH/PRAGMA 关键字
     *   ② 执行走**只读连接**（mode=ro），术语 SQL 永远不可能写库
     *   ③ 强制限行（外层包 LIMIT），防一次拉爆
     *   ④ 闸门：必须 certified 且 sql_status=passed 才允许取数
     * ══════════════════════════════════════════════════════════════════ */

    /** SQL 安全校验：通过返回 null，否则返回拒绝原因 */
    public static function sqlGuard(string $sql): ?string
    {
        $s = trim($sql);
        if ($s === '') { return 'SQL 为空'; }
        if (!preg_match('/^SELECT\b/i', $s)) { return '只允许 SELECT 语句'; }
        if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|ATTACH|DETACH|PRAGMA|VACUUM|REINDEX|CREATE|REPLACE|TRUNCATE)\b/i', $s)) {
            return 'SQL 含禁止的关键字（只允许只读查询）';
        }
        if (substr_count(rtrim($s, "; \t\n"), ';') > 0) { return '不允许多语句'; }
        return null;
    }

    /** 只读连接（术语 SQL 永不写库） */
    private static function roPdo(): PDO
    {
        $pdo = Database::pdo();
        $file = '';
        foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((string) ($r['name'] ?? '') === 'main') { $file = (string) ($r['file'] ?? ''); break; }
        }
        if ($file === '') { throw new RuntimeException('无法定位主库文件，拒绝执行术语 SQL'); }
        return new PDO('sqlite:file:' . $file . '?mode=ro', null, null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    }

    /** 写入/更新术语 SQL（状态置 untested，必须自检通过才算数） */
    public static function setSql(string $termKey, string $sql, string $user = ''): array
    {
        $bad = self::sqlGuard($sql);
        if ($bad !== null) { return ['ok' => false, 'error' => $bad]; }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, term FROM term_catalog WHERE term_key=? OR term=? LIMIT 1");
        $st->execute([$termKey, $termKey]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return ['ok' => false, 'error' => '术语不存在：' . $termKey]; }
        $pdo->prepare("UPDATE term_catalog SET sql_text=?, sql_status='untested', sql_tested_at=NULL, sql_test_error=NULL, updated_at=? WHERE id=?")
            ->execute([trim($sql), date('Y-m-d H:i:s'), (int) $r['id']]);
        return ['ok' => true, 'term' => (string) $r['term'], 'sql_status' => 'untested',
            'note' => 'SQL 已写入但未自检；必须 testSql 通过才允许被取数'];
    }

    /** 自检：真跑一遍（文章要求"SQL 必须实际执行验证，不能只看语法"） */
    public static function testSql(string $termKey): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, term, sql_text FROM term_catalog WHERE term_key=? OR term=? LIMIT 1");
        $st->execute([$termKey, $termKey]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return ['ok' => false, 'error' => '术语不存在：' . $termKey]; }
        $sql = trim((string) ($r['sql_text'] ?? ''));
        if ($sql === '') { return ['ok' => false, 'error' => '该术语还没有 SQL']; }
        $bad = self::sqlGuard($sql);
        $now = date('Y-m-d H:i:s');
        if ($bad !== null) {
            $pdo->prepare("UPDATE term_catalog SET sql_status='failed', sql_tested_at=?, sql_test_error=? WHERE id=?")
                ->execute([$now, $bad, (int) $r['id']]);
            return ['ok' => false, 'error' => $bad];
        }
        try {
            $ro = self::roPdo();
            $stmt = $ro->query('SELECT * FROM (' . $sql . ') LIMIT 3');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $cols = $rows ? array_keys($rows[0]) : [];
            /* 0 行也要分：语法/映射错会抛异常；能跑通但 0 行 ⇒ 提示核对口径（文章三态） */
            $pdo->prepare("UPDATE term_catalog SET sql_status='passed', sql_tested_at=?, sql_test_error=NULL WHERE id=?")
                ->execute([$now, (int) $r['id']]);
            return ['ok' => true, 'term' => (string) $r['term'], 'sql_status' => 'passed',
                'columns' => $cols, 'sample_rows' => count($rows),
                'row_state' => $rows ? 'data' : 'empty',
                'empty_hint' => $rows ? '' : 'SQL 可执行但 0 行：请确认是真无数据还是口径/映射有误'];
        } catch (Throwable $e) {
            $pdo->prepare("UPDATE term_catalog SET sql_status='failed', sql_tested_at=?, sql_test_error=? WHERE id=?")
                ->execute([$now, mb_substr($e->getMessage(), 0, 300), (int) $r['id']]);
            return ['ok' => false, 'error' => '执行失败：' . $e->getMessage(), 'sql_status' => 'failed'];
        }
    }

    /**
     * 取数（供 MCP term.query / 问数链路）：**闸门在此**——
     * 未认证 ⇒ 拒；已认证但无 passed SQL ⇒ 拒；通过 ⇒ 只读执行 + 三态。
     */
    public static function runSql(string $termKey, int $limit = 50): array
    {
        $g = self::gate($termKey);
        if (empty($g['ok'])) {
            return ['ok' => false, 'gate' => $g['gate'] ?? 'blocked',
                'error' => ($g['reason'] ?? '闸门未通过') . ' —— 该术语不得被当作可信事实取数'];
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT sql_text, version, status FROM term_catalog WHERE term_key=? OR term=? LIMIT 1");
        $st->execute([$termKey, $termKey]);
        $row0 = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $sql = trim((string) ($row0['sql_text'] ?? ''));
        $limit = max(1, min(200, $limit));
        try {
            $ro = self::roPdo();
            $rows = $ro->query('SELECT * FROM (' . $sql . ') LIMIT ' . $limit)->fetchAll(PDO::FETCH_ASSOC);
            $res = ['ok' => true, 'term' => $g['term'], 'rows' => $rows, 'total' => count($rows),
                'row_state' => $rows ? 'data' : 'empty',
                'empty_hint' => $rows ? '' : '查询成功但 0 行：可能确无数据，也可能口径/映射有误 —— 请核对后再下结论'];
            $tid = self::traceTerm($g['term'], $sql, $res, $row0);
            if ($tid > 0) { $res['trace_id'] = $tid; }
            return $res;
        } catch (Throwable $e) {
            $res = ['ok' => false, 'row_state' => 'error',
                'error' => '执行失败（不是"没有数据"）：' . mb_substr($e->getMessage(), 0, 200)];
            self::traceTerm($g['term'], $sql, $res, $row0);
            return $res;
        }
    }

    /** 🧾 术语取数留证据链（2026-12-10）：哪条术语(版本) → 哪条 SQL → 什么结果 */
    private static function traceTerm(string $term, string $sql, array $res, array $meta): int
    {
        try {
            require_once __DIR__ . '/AnswerTraceService.php';
            return AnswerTraceService::record([
                'question' => '术语取数：' . $term,
                'source' => 'term',
                'terms' => [['key' => $term, 'version' => (int) ($meta['version'] ?? 0), 'status' => (string) ($meta['status'] ?? '')]],
                'sql' => $sql,
                'row_state' => (string) ($res['row_state'] ?? ''),
                'rows' => (array) ($res['rows'] ?? []),
                'error' => (string) ($res['error'] ?? ''),
            ]);
        } catch (Throwable $e) { return 0; }
    }

    /* ── T4 API 词元 ── */
    public static function createToken(string $name, string $owner, int $ttlDays = 30): array
    {
        $raw = 'ao_' . bin2hex(random_bytes(16));
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO api_tokens (name,owner,token_hash,scope,created_at,expires_at) VALUES (?,?,?, 'read', ?, ?)")
            ->execute([mb_substr($name, 0, 60), $owner, hash('sha256', $raw), date('Y-m-d H:i:s'), $ttlDays > 0 ? date('Y-m-d H:i:s', time() + $ttlDays * 86400) : '']);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'token' => $raw, 'note' => '只显示一次；只存哈希；只读'];
    }

    public static function revokeToken(int $id, string $owner): array
    {
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE api_tokens SET revoked_at=? WHERE id=? AND owner=?")->execute([date('Y-m-d H:i:s'), $id, $owner]);
        return ['ok' => true];
    }

    public static function listTokens(string $owner): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id,name,owner,scope,created_at,expires_at,revoked_at,last_used_at FROM api_tokens WHERE owner=? ORDER BY id DESC");
        $st->execute([$owner]);
        return ['ok' => true, 'tokens' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** 词元鉴权：返回 owner 或 null（只读） */
    public static function verifyToken(string $raw): ?string
    {
        if ($raw === '') { return null; }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM api_tokens WHERE token_hash=? AND (revoked_at IS NULL OR revoked_at='')");
        $st->execute([hash('sha256', $raw)]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { return null; }
        if ($t['expires_at'] !== '' && strtotime((string) $t['expires_at']) < time()) { return null; }
        $pdo->prepare("UPDATE api_tokens SET last_used_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), (int) $t['id']]);
        return (string) $t['owner'];
    }

    /* ── T5 统计与版本 ── */
    public static function stats(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM term_catalog")->fetchColumn();
        $cert = (int) $pdo->query("SELECT COUNT(*) FROM term_catalog WHERE status='certified'")->fetchColumn();
        $open = (int) $pdo->query("SELECT COUNT(*) FROM term_conflicts WHERE status='open'")->fetchColumn();
        $tok = (int) $pdo->query("SELECT COUNT(*) FROM api_tokens WHERE revoked_at=''")->fetchColumn();
        return ['ok' => true, 'terms' => $total, 'certified' => $cert,
            'certified_rate' => $total > 0 ? round($cert / $total * 100, 1) : 0.0,
            'open_conflicts' => $open, 'active_tokens' => $tok,
            'definition' => '认证率=认证术语/术语总数；冲突=未裁决同词异议；词元=未吊销只读令牌'];
    }

    /** MCP 知识库域白名单（2026-11-30）：默认仅通用/流程；配方、财务、审批等不对外暴露 */
    /**
     * MCP 出口可用域（知识库检索的白名单）。
     * 🔓 2026-12-09 老路令「放开」：由 ['通用','流程'] 扩为含 **研发/质量** ——
     *   起因是闭环暴露的真缺口：工艺/检验知识在研发·质量域，Agent 却看不到（问"留样取多少克"答不上）。
     * 仍然**不放开**：财务(35)/人力(3)/采购(34)/仓储/销售 —— 这些域不对外。
     * 另有两道硬闸与域白名单并存（见 mcp() kb.search 分支）：
     *   ① dtype=approval / recipe 一律拦（审批意见、配方不暴露）
     *   ② 输出走只读 + 限流（RateGateService）；财务域请求仍返回 -32603（RET-020 口径不变）
     * 可用环境变量 CEYUAN_MCP_DOMAINS 覆盖（逗号分隔）。
     */
    private static function allowedDomains(): array
    {
        $env = getenv('CEYUAN_MCP_DOMAINS');
        if (is_string($env) && trim($env) !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $env)), fn($x) => $x !== ''));
        }
        return ['通用', '流程', '研发', '质量'];
    }

    /* ── T4 MCP：JSON-RPC 最小实现（initialize/tools.list/tools.call） ── */
    public static function mcp(array $req, string $actor): array
    {
        $method = (string) ($req['method'] ?? '');
        $id = $req['id'] ?? null;
        $ok = fn($result) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        $err = fn($code, $msg) => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]];
        if ($method === 'initialize') {
            return $ok(['protocolVersion' => '2024-11-05', 'serverInfo' => ['name' => 'ceyuan-terms', 'version' => '1.0'], 'capabilities' => ['tools' => new stdClass()]]);
        }
        if ($method === 'tools/list') {
            return $ok(['tools' => [
                ['name' => 'term.resolve', 'description' => '解析问题中的术语，返回认证定义与来源（未认证显式标注）', 'inputSchema' => ['type' => 'object', 'properties' => ['question' => ['type' => 'string']], 'required' => ['question']]],
                ['name' => 'term.list', 'description' => '列出术语（可按状态过滤）', 'inputSchema' => ['type' => 'object', 'properties' => ['status' => ['type' => 'string']]]],
                /* P1-⑤：知识库只读查询，域白名单默认仅通用/流程 */
                ['name' => 'kb.search', 'description' => '检索知识库（仅通用/流程域可见；配方、财务、审批类不可见）', 'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string'], 'top' => ['type' => 'integer'], 'domain' => ['type' => 'string']], 'required' => ['query']]],
                ['name' => 'kb.evidence', 'description' => '按 kb_docs.id 取块级证据出处（含原文片段；仅开放域可见）', 'inputSchema' => ['type' => 'object', 'properties' => ['doc_id' => ['type' => 'integer']], 'required' => ['doc_id']]],
                /* 🧩 2026-12-09：术语→SQL 三级锚定的两个出口（只暴露已认证 + SQL 已跑通的术语） */
                ['name' => 'term.sql', 'description' => '取术语对应的可执行 SQL（仅已认证且 SQL 自检通过的术语；否则拒绝）', 'inputSchema' => ['type' => 'object', 'properties' => ['term' => ['type' => 'string']], 'required' => ['term']]],
                ['name' => 'term.query', 'description' => '执行术语 SQL 取真实数字（只读·限行·三态返回；未认证或 SQL 未跑通一律拒绝）', 'inputSchema' => ['type' => 'object', 'properties' => ['term' => ['type' => 'string'], 'limit' => ['type' => 'integer']], 'required' => ['term']]],
            ]]);
        }
        if ($method === 'tools/call') {
            $params = (array) ($req['params'] ?? []);
            $name = (string) ($params['name'] ?? '');
            $args = (array) ($params['arguments'] ?? []);
            if ($name === 'term.resolve') {
                $r = self::resolve((string) ($args['question'] ?? ''), $actor);
                return $ok(['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE)]]]);
            }
            if ($name === 'term.list') {
                $r = self::list((string) ($args['status'] ?? ''));
                return $ok(['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE)]]]);
            }
            /* ── P1-⑤ 知识库只读查询 ── */
            $allowed = self::allowedDomains();
            if ($name === 'kb.search') {
                $q = trim((string) ($args['query'] ?? ''));
                if ($q === '') { return $err(-32602, 'query 必填'); }
                $top = max(1, min(20, (int) ($args['top'] ?? 5)));
                $domain = (string) ($args['domain'] ?? '');
                if ($domain !== '' && !in_array($domain, $allowed, true)) {
                    return $err(-32603, 'domain 未开放：' . $domain . '；可用：' . implode('/', $allowed));
                }
                require_once __DIR__ . '/KbService.php';
                // KbService::search 的 domain 是软加权，必须再硬过滤，防敏感域泄露
                // 🔁 $log=false：本层还会二次过滤，日志必须记"过滤后的最终结果"，否则 hit 会失真
                $hits = KbService::search($q, min(20, $top * 4), $domain, false);
                $rows = [];
                foreach ($hits as $h) {
                    $d = (string) ($h['domain'] ?? '');
                    $dt = (string) ($h['dtype'] ?? '');
                    // 二次闸门：审批意见/配方类即便标成「流程」也不对外暴露
                    if (!in_array($d, $allowed, true) || in_array($dt, ['approval', 'recipe'], true)) { continue; }
                    $rows[] = ['id' => (int) $h['id'], 'title' => (string) $h['title'],
                        'snippet' => mb_substr((string) $h['content'], 0, 200, 'UTF-8'), 'domain' => $d, 'dtype' => $dt];
                    if (count($rows) >= $top) { break; }
                }
                /* 🔁 只在"最终结果"上记一次日志（缺口清单要反映调用方真实是否拿到答案） */
                KbService::logRetrieval($q, $rows, $actor !== '' ? $actor : 'mcp');
                $r = ['ok' => true, 'rows' => $rows, 'count' => count($rows),
                    'note' => '仅返回白名单域知识：' . implode('/', $allowed)];
                return $ok(['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE)]]]);
            }
            if ($name === 'kb.evidence') {
                $docId = (int) ($args['doc_id'] ?? 0);
                if ($docId <= 0) { return $err(-32602, 'doc_id 必填'); }
                try {
                    $pdo = Database::pdo();
                    $sd = $pdo->prepare('SELECT title, domain, dtype FROM kb_docs WHERE id=?');
                    $sd->execute([$docId]);
                    $doc = $sd->fetch(PDO::FETCH_ASSOC);
                    if (!$doc) { return $err(-32602, '文档不存在'); }
                    if (!in_array((string) ($doc['domain'] ?? ''), $allowed, true)) {
                        return $err(-32603, '该文档域未开放：' . (string) ($doc['domain'] ?? ''));
                    }
                    if (in_array((string) ($doc['dtype'] ?? ''), ['approval', 'recipe'], true)) {
                        return $err(-32603, '该文档类型未开放：' . (string) $doc['dtype']);
                    }
                    // 只读：表不存在时返回空，不在 MCP 内建表
                    $has = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='kb_evidence'")->fetchColumn();
                    $rows = [];
                    if ($has > 0) {
                        $se = $pdo->prepare('SELECT chunk_index, entity, canonical, relation, target, quote, status FROM kb_evidence WHERE kb_doc_id=? ORDER BY chunk_index LIMIT 50');
                        $se->execute([$docId]);
                        $rows = $se->fetchAll(PDO::FETCH_ASSOC);
                    }
                    $r = ['ok' => true, 'doc_id' => $docId, 'title' => (string) $doc['title'], 'rows' => $rows,
                        'note' => $has > 0 ? '块级出处；未确认证据仅供核对' : '证据链未初始化'];
                    return $ok(['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE)]]]);
                } catch (Throwable $e) { return $err(-32603, '读取失败：' . $e->getMessage()); }
            }
            if ($name === 'term.sql') {
                $tk = trim((string) ($args['term'] ?? ''));
                if ($tk === '') { return $err(-32602, 'term 必填'); }
                $g = self::gate($tk);
                if (empty($g['ok'])) { return $err(-32603, ($g['reason'] ?? '闸门未通过') . '：' . $tk); }
                $pdo = Database::pdo();
                $st = $pdo->prepare("SELECT term, sql_text, sql_status, sql_tested_at FROM term_catalog WHERE term_key=? OR term=? LIMIT 1");
                $st->execute([$tk, $tk]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
                $r = ['ok' => true, 'term' => (string) ($row['term'] ?? $tk), 'sql' => (string) ($row['sql_text'] ?? ''),
                    'sql_status' => (string) ($row['sql_status'] ?? ''), 'tested_at' => (string) ($row['sql_tested_at'] ?? ''),
                    'note' => '只读查询；执行请用 term.query（0 行与执行失败是两种不同情况）'];
                return $ok(['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE)]]]);
            }
            if ($name === 'term.query') {
                $tk = trim((string) ($args['term'] ?? ''));
                if ($tk === '') { return $err(-32602, 'term 必填'); }
                $res = self::runSql($tk, (int) ($args['limit'] ?? 50));
                if (empty($res['ok'])) {
                    /* 闸门拒 / 执行失败：都按错误返回，**绝不返回"暂无数据"** */
                    return $err(-32603, (string) ($res['error'] ?? '取数失败'));
                }
                return $ok(['content' => [['type' => 'text', 'text' => json_encode($res, JSON_UNESCAPED_UNICODE)]]]);
            }
            return $err(-32601, '未知工具：' . $name);
        }
        return $err(-32601, '未知方法：' . $method);
    }
}
