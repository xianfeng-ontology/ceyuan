<?php
/**
 * DocumentParseService · 附件内容解析入知识库（批次 C · P2-⑧ · 2026-11-30）
 * ------------------------------------------------------------------
 * 范围（按老路推荐）：PDF 文本流 + Excel xlsx 表格结构；不做音视频、不做 OCR。
 * - 块级出处：PDF 页码 / xlsx 工作表!单元格，写入 kb_docs.content 的位置标记；
 *   向量索引仍按 500 字切块，溯源 quote 会带上位置标记。
 * - 安全：只解析本地已落盘附件；加密/扫描件明确报错，不伪造内容；
 *   入库 domain=''（不进入 MCP 默认白名单），需人工确认后再开放。
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/KbService.php';

if (class_exists('DocumentParseService', false)) { return; }

final class DocumentParseService
{
    private const MAX_BLOCKS = 1200;   // 防爆：单附件最多块数
    private const MAX_TEXT = 400000;   // 防爆：单附件最多字符

    /** 按扩展名分派（只支持 pdf / xlsx） */
    public static function parse(string $path, string $name): array
    {
        if (!is_file($path)) { return ['ok' => false, 'error' => '附件文件不存在']; }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'pdf') { return self::parsePdf($path); }
        if ($ext === 'xlsx') { return self::parseXlsx($path); }
        return ['ok' => false, 'error' => '暂不解析该格式（仅 PDF / XLSX）：' . ($ext ?: '无扩展名')];
    }

    /** PDF：best-effort 提取 Tj/TJ 文本流；扫描件/加密/CID 字体明确标注 */
    private static function parsePdf(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false || !str_starts_with($raw, '%PDF')) { return ['ok' => false, 'error' => '不是有效 PDF（魔数校验失败）']; }
        if (preg_match('~/Encrypt\b~', $raw)) { return ['ok' => false, 'error' => '加密 PDF 不解析']; }
        $warnings = [];
        $pages = [];
        preg_match_all('~/Type\s*/Page\b~', $raw, $pm, PREG_OFFSET_CAPTURE);
        $offsets = array_map(fn($x) => (int) $x[1], $pm[0] ?? []);
        if (!$offsets) { $offsets = [0]; $warnings[] = '未找到页对象，按单一文本流处理'; }
        $offsets[] = strlen($raw);
        for ($p = 0; $p < count($offsets) - 1; $p++) {
            $seg = substr($raw, $offsets[$p], $offsets[$p + 1] - $offsets[$p]);
            preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $seg, $sm, PREG_OFFSET_CAPTURE);
            $lines = [];
            foreach ($sm[1] as $i => $pair) {
                $stream = (string) $pair[0];
                $head = substr($seg, max(0, (int) $sm[0][$i][1] - 400), 400);
                if (str_contains($head, '/FlateDecode')) {
                    $inflated = @gzuncompress($stream);
                    if ($inflated !== false) { $stream = $inflated; }
                }
                foreach (self::pdfTextOps($stream) as $line) {
                    if ($line !== '') { $lines[] = $line; }
                }
            }
            $lines = array_values(array_unique($lines));
            if ($lines) { $pages[] = ['loc' => 'page:' . ($p + 1), 'text' => implode(' ', $lines)]; }
            if (count($pages) >= self::MAX_BLOCKS) { $warnings[] = '达到块数上限，后续页未解析'; break; }
        }
        if (!$pages) {
            $warnings[] = '未提取到文本：可能是扫描件、CID 字体或非常规编码（不做 OCR）';
            return ['ok' => false, 'error' => 'PDF 无可提取文本', 'warnings' => $warnings, 'blocks' => []];
        }
        return ['ok' => true, 'format' => 'pdf', 'blocks' => $pages, 'warnings' => $warnings];
    }

    /** 提取 PDF 内容流中的 (...) Tj / <hex> Tj / [...] TJ 文本 */
    private static function pdfTextOps(string $stream): array
    {
        $out = [];
        /* best-effort：匹配简单文本显示操作符；复杂转义/字体编码不强求。 */
        if (!preg_match_all('~\(([^\)]*)\)\s*Tj|<([0-9A-Fa-f\s]+)>\s*Tj|\[([^\]]*)\]\s*TJ~s', $stream, $mm, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($mm as $m) {
            if (str_starts_with((string) $m[0], '[')) {
                preg_match_all('~\(([^\)]*)\)|<([0-9A-Fa-f\s]+)>~s', (string) $m[3], $inner, PREG_SET_ORDER);
                $txt = '';
                foreach ($inner as $it) {
                    $tok = ($it[1] ?? '') !== '' ? '(' . $it[1] . ')' : '<' . ($it[2] ?? '') . '>';
                    $txt .= self::pdfString($tok);
                }
            } elseif (str_starts_with((string) $m[0], '<')) {
                $txt = self::pdfString((string) $m[0]);
            } else {
                $txt = self::pdfString('(' . (string) ($m[1] ?? '') . ')');
            }
            $txt = trim(preg_replace('/\s+/u', ' ', $txt));
            if ($txt !== '') { $out[] = $txt; }
        }
        return $out;
    }

    /** PDF 字符串字面量/十六进制串 → UTF-8（支持 UTF-16BE BOM） */
    private static function pdfString(string $tok): string
    {
        $tok = trim($tok);
        if (str_starts_with($tok, '<')) {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', trim($tok, '<>'));
            $bytes = @hex2bin((string) $hex);
            if ($bytes === false) { return ''; }
        } else {
            // 手写扫描，避免正则转义歧义（PDF 字面量转义/八进制）
            $body = substr($tok, 1, -1);
            $bytes = ''; $len = strlen($body);
            $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c", '(' => '(', ')' => ')', '\\' => '\\'];
            for ($i = 0; $i < $len; $i++) {
                $ch = $body[$i];
                if ($ch !== '\\' || $i + 1 >= $len) { $bytes .= $ch; continue; }
                $e = $body[++$i];
                if (isset($map[$e])) { $bytes .= $map[$e]; continue; }
                if ($e >= '0' && $e <= '7') {
                    $oct = $e;
                    for ($j = 0; $j < 2 && $i + 1 < $len && $body[$i + 1] >= '0' && $body[$i + 1] <= '7'; $j++) { $oct .= $body[++$i]; }
                    $bytes .= chr(octdec($oct) & 0xFF);
                } else { $bytes .= $e; }
            }
        }
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        return mb_convert_encoding($bytes, 'UTF-8', 'UTF-8');
    }

    /** XLSX：zip + XML 流式解析，保留 sheet!cell 位置（不依赖第三方库） */
    private static function parseXlsx(string $path): array
    {
        if (!class_exists('ZipArchive')) { return ['ok' => false, 'error' => 'PHP 未启用 zip 扩展']; }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) { return ['ok' => false, 'error' => 'XLSX 打开失败（文件损坏或加密）']; }
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $shared = [];
        $ss = $zip->getFromName('xl/sharedStrings.xml');
        if ($ss !== false) {
            $sx = simplexml_load_string($ss);
            if ($sx !== false) {
                $sx->registerXPathNamespace('x', $ns);
                foreach ($sx->xpath('//x:si') ?: [] as $si) {
                    $si->registerXPathNamespace('x', $ns); // 子节点需各自注册，否则前缀未定义
                    $t = '';
                    foreach ($si->xpath('.//x:t') ?: [] as $node) { $t .= (string) $node; }
                    $shared[] = $t;
                }
            }
        }
        // sheet 名与文件路径映射（workbook.xml + rels；失败时按 sheetN 回退）
        $names = [];
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb !== false && $rels !== false) {
            $wx = simplexml_load_string($wb); $rx = simplexml_load_string($rels);
            if ($wx !== false && $rx !== false) {
                $wx->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $wx->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $map = [];
                foreach ($rx->children('http://schemas.openxmlformats.org/package/2006/relationships') as $rel) {
                    $id = (string) $rel['Id']; $target = (string) $rel['Target'];
                    $map[$id] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . ltrim(str_replace('../', '', $target), '/');
                }
                $i = 0;
                foreach ($wx->xpath('//x:sheet') ?: [] as $sh) {
                    $i++;
                    $sh->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $ridAttr = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $rid = $ridAttr ? (string) ($ridAttr['id'] ?? '') : '';
                    $names[$map[$rid] ?? ('xl/worksheets/sheet' . $i . '.xml')] = (string) $sh['name'] ?: ('Sheet' . $i);
                }
            }
        }
        $blocks = []; $warnings = [];
        for ($i = 1; $i <= $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $file = (string) ($entry['name'] ?? '');
            if (!preg_match('~^xl/worksheets/sheet\d+\.xml$~', $file)) { continue; }
            $xml = $zip->getFromIndex($i);
            $sx = $xml === false ? false : simplexml_load_string($xml);
            if ($sx === false) { $warnings[] = $file . ' XML 解析失败'; continue; }
            $sx->registerXPathNamespace('x', $ns);
            $sheet = $names[$file] ?? basename($file, '.xml');
            foreach ($sx->xpath('//x:row') ?: [] as $row) {
                $row->registerXPathNamespace('x', $ns);
                $cells = [];
                foreach ($row->xpath('./x:c') ?: [] as $c) {
                    $c->registerXPathNamespace('x', $ns);
                    $ref = (string) $c['r']; $t = (string) $c['t'];
                    if ($t === 'inlineStr') {
                        $v = ''; foreach ($c->xpath('.//x:t') ?: [] as $n) { $v .= (string) $n; }
                    } else {
                        $vals = $c->xpath('./x:v') ?: [];
                        $v = isset($vals[0]) ? (string) $vals[0] : '';
                        if ($t === 's') { $v = (string) ($shared[(int) $v] ?? ''); }
                    }
                    if ($v !== '') { $cells[] = $ref . '=' . $v; }
                }
                if (!$cells) { continue; }
                $blocks[] = ['loc' => $sheet . '!' . (string) $row['r'], 'text' => implode(' | ', $cells)];
                if (count($blocks) >= self::MAX_BLOCKS) { $warnings[] = '达到块数上限，后续行未解析'; break 2; }
            }
        }
        $zip->close();
        if (!$blocks) { return ['ok' => false, 'error' => 'XLSX 无可读单元格', 'warnings' => $warnings, 'blocks' => []]; }
        return ['ok' => true, 'format' => 'xlsx', 'blocks' => $blocks, 'warnings' => $warnings];
    }

    /** 解析附件并入 kb_docs（不自动索引；domain='' 不对外开放） */
    public static function ingestAttachment(string $table, int $attId): array
    {
        if (!in_array($table, ['kb_attachment', 'doc_attachment'], true)) {
            return ['ok' => false, 'error' => '附件表仅 kb_attachment / doc_attachment'];
        }
        if ($attId <= 0) { return ['ok' => false, 'error' => '附件 ID 必填']; }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM {$table} WHERE id=? AND (deleted_at IS NULL OR deleted_at='')");
        $st->execute([$attId]);
        $att = $st->fetch(PDO::FETCH_ASSOC);
        if (!$att) { return ['ok' => false, 'error' => '附件不存在或已删除']; }
        $dir = $table === 'kb_attachment' ? '/../uploads/knowledge/' : '/../uploads/doc/';
        $path = __DIR__ . $dir . basename((string) $att['file_path']);
        $name = (string) $att['file_name'];
        $r = self::parse($path, $name);
        if (empty($r['ok'])) { return $r; }
        $parts = [];
        $total = 0;
        foreach ($r['blocks'] as $bk) {
            $line = '【' . $bk['loc'] . '】' . mb_substr((string) $bk['text'], 0, 1500, 'UTF-8');
            $total += mb_strlen($line, 'UTF-8');
            if ($total > self::MAX_TEXT) { $r['warnings'][] = '达到字符上限，后续块未入库'; break; }
            $parts[] = $line;
        }
        $content = implode("\n", $parts);
        $res = KbService::add('doc', 'attach:' . $table . ':' . $attId, 0,
            mb_substr($name, 0, 100, 'UTF-8') . '（解析·' . $r['format'] . '）', $content, 1.0, '');
        return ['ok' => true, 'doc_id' => $res['doc_id'], 'changed' => $res['changed'],
            'format' => $r['format'], 'blocks' => count($parts), 'content_len' => $total,
            'warnings' => $r['warnings'], 'hint' => '内容已入库（domain 未开放）；如需检索请执行向量索引'];
    }
}
