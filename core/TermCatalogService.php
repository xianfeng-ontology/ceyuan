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

    /* ── T3 术语解析：问题→术语；未认证显式标注 ── */
    public static function resolve(string $question, string $user = ''): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT * FROM term_catalog")->fetchAll(PDO::FETCH_ASSOC);
        $used = [];
        foreach ($rows as $r) {
            $term = (string) $r['term'];
            if ($term !== '' && mb_stripos($question, $term) !== false) {
                $used[] = ['term' => $term, 'status' => $r['status'], 'definition' => $r['definition'], 'owner' => $r['owner'], 'source' => $r['source'], 'version' => (int) $r['version'], 'term_id' => (int) $r['id']];
                if ($user !== '') { $pdo->prepare("INSERT INTO term_usage (term_key,question,asked_by,at) VALUES (?,?,?,?)")->execute([$r['term_key'], mb_substr($question, 0, 300), $user, date('Y-m-d H:i:s')]); }
            }
        }
        $un = array_values(array_filter($used, fn($u) => $u['status'] !== 'certified'));
        return ['ok' => true, 'terms' => $used, 'uncertified' => $un,
            'warning' => $un ? '含未认证术语：' . implode('、', array_map(fn($u) => $u['term'], $un)) : '',
            'definition' => '未认证术语不得当权威；答案须带来源'];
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
    private static function allowedDomains(): array
    {
        $env = getenv('CEYUAN_MCP_DOMAINS');
        if (is_string($env) && trim($env) !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $env)), fn($x) => $x !== ''));
        }
        return ['通用', '流程'];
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
                $hits = KbService::search($q, min(20, $top * 4), $domain);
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
            return $err(-32601, '未知工具：' . $name);
        }
        return $err(-32601, '未知方法：' . $method);
    }
}
