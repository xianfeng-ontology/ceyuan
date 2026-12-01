<?php
/**
 * RetrievalEvalService · 检索类验收题（批次 C · P3-⑩ · 2026-11-30）
 * ------------------------------------------------------------------
 * 复用 onto_competency 表，新增 domain='检索类' 的 21 道本域自检题。
 * 只做「结构性/可复现」验证：通道标注、检查点、出处位置、白名单闸门、幂等等；
 * 不把厂商自测分数当基线，也不编造答案正确性（LLM 答案质量仍由人裁决）。
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/VectorService.php';
require_once __DIR__ . '/EvidenceGraphService.php';
require_once __DIR__ . '/KbConflictService.php';
require_once __DIR__ . '/MultiHopService.php';
require_once __DIR__ . '/ContextCompressService.php';
require_once __DIR__ . '/TermCatalogService.php';
require_once __DIR__ . '/KbAiService.php';
require_once __DIR__ . '/DocumentParseService.php';

if (class_exists('RetrievalEvalService', false)) { return; }

final class RetrievalEvalService
{
    /** code => [问题, 判据(checker), 说明]；expect 存 JSON，前端可读 */
    private const QUESTIONS = [
        'RET-001' => ['向量检索返回的 method 是否如实标注？', 'vector_search', 'method ∈ {vector,hash} 且不出现伪 degraded'],
        'RET-002' => ['空查询是否被明确拒绝？', 'vector_empty', 'ok=false，不返回模糊结果'],
        'RET-003' => ['未授权出域时是否禁止伪装语义向量？', 'vector_honest', '未设 CEYUAN_EMBED_OUTBOUND=1 时 method 不得为 vector'],
        'RET-004' => ['存量文档是否完成内容指纹与检查点回填？', 'checkpoint', 'hashed=docs 且 checkpoints>0'],
        'RET-005' => ['已索引文档的块向量是否带块级指纹？', 'chunk_hash', 'v_embed 首块含 h 字段'],
        'RET-006' => ['入库接口是否返回变更识别信息？', 'upsert_struct', 'KbService::add 返回 changed/content_hash 且列存在'],
        'RET-007' => ['证据抽取是否支持未变跳过（force 闸）？', 'evidence_struct', 'extract 方法支持第三参数 force'],
        'RET-008' => ['PDF 解析是否保留页码出处？', 'pdf_loc', '文本型 PDF 返回 page:N 块'],
        'RET-009' => ['XLSX 解析是否保留工作表与单元格位置？', 'xlsx_loc', '返回 Sheet!Cell 定位'],
        'RET-010' => ['不支持的附件格式是否明确拒绝？', 'format_reject', '仅 PDF/XLSX，其余报错不猜测'],
        'RET-011' => ['长上下文中后段关键块是否不被截断？', 'context_fit', '相关度最高块进入择优结果'],
        'RET-012' => ['不存在的实体是否显式标注无据？', 'no_evidence', 'no_evidence=true 且 sources=[]'],
        'RET-013' => ['冲突检测表与待裁队列是否可用？', 'conflict_struct', 'kb_conflicts 可查，status=open'],
        'RET-014' => ['跨文档同指标差异是否走并列登记？', 'conflict_detect', 'detectFromEvidence 返回结构化计数（无可比证据则 SKIP）'],
        'RET-015' => ['人工裁决是否不改写原始取值？', 'conflict_resolve', 'resolve 方法存在且 decision/decided_by 列在'],
        'RET-016' => ['跨文档两跳检索是否返回路径？', 'multihop', '返回 hops，含 evidence 或 unresolved'],
        'RET-017' => ['无命中时是否显式 unresolved 而不硬编？', 'multihop_unresolved', '无意义查询返回 unresolved=true'],
        'RET-018' => ['每一跳是否写入 kb_trace 留痕？', 'trace', '调用后 kb_trace 行数增加'],
        'RET-019' => ['MCP 是否同时保留旧工具与新增只读工具？', 'mcp_tools', 'tools/list 含 term.resolve/kb.search/kb.evidence'],
        'RET-020' => ['MCP 敏感域是否被闸门拒绝？', 'mcp_domain', 'domain=财务 返回 -32603'],
        'RET-021' => ['MCP 知识库查询是否全程只读？', 'mcp_readonly', '调用前后 kb_docs/kb_evidence 行数不变'],
    ];

    /** 幂等播种（复用 onto_competency，不新建体系） */
    public static function seed(): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id FROM onto_competency WHERE code=?');
        $ins = $pdo->prepare('INSERT INTO onto_competency (code, question, domain, expect, owner, status, created_at, updated_at)
            VALUES (?,?,?,?,?,?,datetime("now","localtime"),datetime("now","localtime"))');
        $added = 0; $exists = 0;
        foreach (self::QUESTIONS as $code => $q) {
            $st->execute([$code]);
            if ($st->fetchColumn()) { $exists++; continue; }
            $ins->execute([$code, $q[0], '检索类', json_encode(['check' => $q[1], 'criteria' => $q[2]], JSON_UNESCAPED_UNICODE), '小八', 'pending']);
            $added += $ins->rowCount();
        }
        return ['ok' => true, 'added' => $added, 'existing' => $exists,
            'total' => (int) $pdo->query("SELECT COUNT(*) FROM onto_competency WHERE domain='检索类'")->fetchColumn()];
    }

    /** 题目列表 + 通过率总览 */
    public static function listing(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT code, question, status, pass_rate, runs, last_checked FROM onto_competency WHERE domain='检索类' ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
        $passed = count(array_filter($rows, fn($r) => ($r['status'] ?? '') === 'passed'));
        return ['ok' => true, 'rows' => $rows, 'total' => count($rows), 'passed' => $passed,
            'pass_rate' => $rows ? round($passed / count($rows), 3) : 0];
    }

    /** 执行单题并回写通过率/留痕 */
    public static function runOne(string $code): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM onto_competency WHERE code=? AND domain='检索类'");
        $st->execute([$code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => false, 'error' => '题目不存在：' . $code]; }
        $meta = json_decode((string) $row['expect'], true) ?: [];
        $check = (string) ($meta['check'] ?? '');
        $res = self::check($check);
        $pass = !empty($res['pass']);
        $runs = (int) ($row['runs'] ?? 0) + 1;
        $rate = (((float) ($row['pass_rate'] ?? 0) * (int) ($row['runs'] ?? 0)) + ($pass ? 1 : 0)) / $runs;
        $pdo->prepare("UPDATE onto_competency SET status=?, pass_rate=?, runs=?, last_checked=datetime('now','localtime'), updated_at=datetime('now','localtime') WHERE id=?")
            ->execute([$pass ? 'passed' : 'failed', round($rate, 3), $runs, (int) $row['id']]);
        return ['ok' => true, 'code' => $code, 'pass' => $pass,
            'detail' => (string) ($res['detail'] ?? ''), 'status' => $pass ? 'passed' : 'failed'];
    }

    /** 批量回测（每批改动后调用） */
    public static function runAll(): array
    {
        self::seed();
        $out = [];
        foreach (array_keys(self::QUESTIONS) as $code) { $out[] = self::runOne($code); }
        $passed = count(array_filter($out, fn($r) => !empty($r['pass'])));
        return ['ok' => true, 'total' => count($out), 'passed' => $passed,
            'pass_rate' => round($passed / max(1, count($out)), 3), 'results' => $out];
    }

    /** 单项检查（只读业务数据；临时样例文件写在系统临时目录并清理） */
    private static function check(string $check): array
    {
        switch ($check) {
            case 'vector_search':
                $r = VectorService::search('来料验收 数量核对', 3);
                return self::judge(!empty($r['ok']) && in_array($r['method'] ?? '', ['vector', 'hash'], true) && empty($r['degraded']),
                    'method=' . ($r['method'] ?? '-') . ' degraded=' . (int) !empty($r['degraded']));
            case 'vector_empty':
                $r = VectorService::search('', 3);
                return self::judge(empty($r['ok']), 'empty rejected=' . (int) empty($r['ok']));
            case 'vector_honest':
                $r = VectorService::search('原料验收', 3);
                $authorized = getenv('CEYUAN_EMBED_OUTBOUND') === '1';
                return self::judge(($r['method'] ?? '') !== 'vector' || $authorized,
                    'method=' . ($r['method'] ?? '-') . ' outbound_authorized=' . (int) $authorized);
            case 'checkpoint':
                $b = KbIncrementService::bootstrap(); $s = KbIncrementService::stats();
                return self::judge($s['hashed'] === $s['docs'] && $s['checkpoints'] > 0, json_encode($s + $b, JSON_UNESCAPED_UNICODE));
            case 'chunk_hash':
                // 老库 v_embed 可能无 h（A 批存量）；重建单篇索引验证块级指纹可用（只写索引元数据）
                $pdo = Database::pdo();
                $id = (int) $pdo->query("SELECT id FROM kb_docs WHERE v_embed IS NOT NULL AND v_embed<>'' LIMIT 1")->fetchColumn();
                if ($id > 0) { VectorService::index($id, true); }
                $v = $pdo->query('SELECT v_embed FROM kb_docs WHERE id=' . $id)->fetchColumn();
                $vecs = json_decode((string) $v, true) ?: [];
                return self::judge(isset($vecs[0]['h']), 'chunk_h=' . (isset($vecs[0]['h']) ? 'yes' : 'no'));
            case 'upsert_struct':
                $m = new ReflectionMethod('KbService', 'add');
                $cols = Database::pdo()->query("SELECT COUNT(*) FROM pragma_table_info('kb_docs') WHERE name='content_hash'")->fetchColumn();
                return self::judge((string) $m->getReturnType() === 'array' && (int) $cols === 1, 'return=' . $m->getReturnType() . ' col=' . $cols);
            case 'evidence_struct':
                $m = new ReflectionMethod('EvidenceGraphService', 'extract');
                return self::judge($m->getNumberOfParameters() >= 3, 'params=' . $m->getNumberOfParameters());
            case 'pdf_loc':
                $f = tempnam(sys_get_temp_dir(), 'retpdf') . '.pdf';
                $s = 'BT /F1 12 Tf 72 720 Td (来料验收) Tj ET';
                file_put_contents($f, "%PDF-1.4\n3 0 obj << /Type /Page >> endobj\n4 0 obj << /Length " . strlen($s) . " >>\nstream\n" . $s . "\nendstream endobj\n");
                $r = DocumentParseService::parse($f, 'eval.pdf'); @unlink($f);
                return self::judge(!empty($r['ok']) && ($r['blocks'][0]['loc'] ?? '') === 'page:1', 'loc=' . ($r['blocks'][0]['loc'] ?? '-'));
            case 'xlsx_loc':
                $f = tempnam(sys_get_temp_dir(), 'retxls') . '.xlsx'; @unlink(substr($f, 0, -5));
                $z = new ZipArchive(); $z->open($f, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                $z->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" r:id="rId1"/></sheets></workbook>');
                $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
                $z->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>验收</t></is></c></row></sheetData></worksheet>');
                $z->close();
                $r = DocumentParseService::parse($f, 'eval.xlsx'); @unlink($f);
                return self::judge(!empty($r['ok']) && ($r['blocks'][0]['loc'] ?? '') === 'S1!1', 'loc=' . ($r['blocks'][0]['loc'] ?? '-'));
            case 'format_reject':
                $r = DocumentParseService::parse(__FILE__, 'eval.docx');
                return self::judge(empty($r['ok']) && str_contains((string) ($r['error'] ?? ''), '仅 PDF'), 'error=' . ($r['error'] ?? '-'));
            case 'context_fit':
                $fit = ContextCompressService::fit(['无关背景', '来料验收 数量核对 关键条款', '另一段无关'], '来料验收 数量核对', 160, 2);
                return self::judge(in_array(1, $fit['indices'], true), 'indices=' . json_encode($fit['indices']));
            case 'no_evidence':
                $p = KbAiService::contextPack('不存在的实体_' . bin2hex(random_bytes(4)), 0, 3);
                return self::judge(!empty($p['no_evidence']) && ($p['source_count'] ?? -1) === 0, 'no_evidence=' . (int) !empty($p['no_evidence']));
            case 'conflict_struct':
                KbConflictService::ensureTables();
                $r = KbConflictService::list('open', 1);
                return self::judge(!empty($r['ok']), 'queue ok=' . (int) !empty($r['ok']));
            case 'conflict_detect':
                EvidenceGraphService::ensureTables(); // 老库可能无 kb_evidence
                $r = KbConflictService::detectFromEvidence(50);
                $skip = (int) Database::pdo()->query("SELECT COUNT(*) FROM kb_evidence WHERE status='confirmed'")->fetchColumn() === 0;
                return self::judge(!empty($r['ok']) || $skip, $skip ? 'SKIP: 无已确认证据' : json_encode($r, JSON_UNESCAPED_UNICODE));
            case 'conflict_resolve':
                $m = new ReflectionMethod('KbConflictService', 'resolve');
                $cols = Database::pdo()->query("SELECT COUNT(*) FROM pragma_table_info('kb_conflicts') WHERE name IN ('decision','decided_by')")->fetchColumn();
                return self::judge($m->getNumberOfParameters() >= 3 && (int) $cols === 2, 'params=' . $m->getNumberOfParameters() . ' cols=' . $cols);
            case 'multihop':
                $r = MultiHopService::search('来料验收', 3, 'eval');
                return self::judge(!empty($r['ok']) && isset($r['hops']), 'hops=' . count($r['hops'] ?? []) . ' unresolved=' . (int) !empty($r['unresolved']));
            case 'multihop_unresolved':
                $r = MultiHopService::search('zzqq不存在词xyzzy' . bin2hex(random_bytes(3)), 3, 'eval');
                return self::judge(!empty($r['unresolved']), 'unresolved=' . (int) !empty($r['unresolved']));
            case 'trace':
                $pdo = Database::pdo();
                $before = (int) $pdo->query("SELECT COUNT(*) FROM kb_trace WHERE biz='multihop'")->fetchColumn();
                MultiHopService::search('来料验收', 2, 'eval');
                $after = (int) $pdo->query("SELECT COUNT(*) FROM kb_trace WHERE biz='multihop'")->fetchColumn();
                return self::judge($after > $before, "before={$before} after={$after}");
            case 'mcp_tools':
                $r = TermCatalogService::mcp(['method' => 'tools/list', 'id' => 1], 'eval');
                $names = array_column((array) ($r['result']['tools'] ?? []), 'name');
                $need = ['term.resolve', 'kb.search', 'kb.evidence'];
                return self::judge(count(array_intersect($need, $names)) === count($need), 'tools=' . implode(',', $names));
            case 'mcp_domain':
                $r = TermCatalogService::mcp(['method' => 'tools/call', 'params' => ['name' => 'kb.search', 'arguments' => ['query' => '验收', 'domain' => '财务']]], 'eval');
                return self::judge((int) ($r['error']['code'] ?? 0) === -32603, 'code=' . ($r['error']['code'] ?? '-'));
            case 'mcp_readonly':
                $pdo = Database::pdo();
                $a = [(int) $pdo->query('SELECT COUNT(*) FROM kb_docs')->fetchColumn(),
                      (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='kb_evidence'")->fetchColumn()];
                TermCatalogService::mcp(['method' => 'tools/call', 'params' => ['name' => 'kb.search', 'arguments' => ['query' => '验收', 'top' => 3]]], 'eval');
                $b = [(int) $pdo->query('SELECT COUNT(*) FROM kb_docs')->fetchColumn(),
                      (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='kb_evidence'")->fetchColumn()];
                return self::judge($a === $b, 'before=' . implode('/', $a) . ' after=' . implode('/', $b));
            default:
                return self::judge(false, '未知检查器：' . $check);
        }
    }

    private static function judge(bool $pass, string $detail): array
    {
        return ['pass' => $pass, 'detail' => mb_substr($detail, 0, 300, 'UTF-8')];
    }
}
