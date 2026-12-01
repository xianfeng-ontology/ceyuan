<?php
/* ============================================================
 * 知识库 AI 服务（智味 2026-08-21 · P1 AI 增强）
 * - evaluate：AI 知识评估（价值/完整度/分类建议）→ 草案人工确认
 * - reviewAssist：AI 评审助手（复核/审定要点+风险+建议）
 * - suggestTags：AI 自动标签建议
 * 铁律：AI 只出草案、人工确认才上线；提示词走 PromptService（可编辑）
 * ============================================================ */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PromptService.php';
require_once __DIR__ . '/KbService.php';   /* D2 修：contextPack 降级路径用 KbService::search（缺 require ⇒ class not found 被 catch 吞掉） */
require_once __DIR__ . '/ContextCompressService.php'; /* P2-⑨：按相关度动态压缩知识层上下文 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class KbAiService`（平台级治本）。 */
if (class_exists('KbAiService', false)) { return; }


final class KbAiService
{
    /** 取知识条目 */
    private static function entry(int $id): ?array
    {
        try {
            $st = Database::pdo()->prepare("SELECT * FROM generic_records WHERE id=? AND entity='kb_entry'");
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) { return null; }
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $d['id'] = (int) $r['id'];
            return $d;
        } catch (Throwable $e) { return null; }
    }

    /** 取 LLM 模型 */
    private static function llm(): ?array
    {
        try {
            $pdo = Database::pdo();
            return $pdo->query("SELECT * FROM model_pool WHERE mtype='llm' AND enabled=1 ORDER BY (last_ok IS NULL OR last_ok=1) DESC, id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { return null; }
    }

    /** 调用 LLM */
    private static function ask(string $system, string $user): ?string
    {
        try {
            @set_time_limit(90);
            $m = self::llm();
            if (!$m) { return null; }
            $url = rtrim((string) $m['base_url'], '/') . '/chat/completions';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'model' => $m['model'],
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                    'temperature' => 0.3, 'max_tokens' => 800,
                ], JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . (string) $m['api_key']],
                CURLOPT_TIMEOUT => 60, CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $resp = curl_exec($ch);
            $j = json_decode((string) $resp, true);
            return (string) ($j['choices'][0]['message']['content'] ?? '');
        } catch (Throwable $e) { return null; }
    }

    /** AI 知识评估（草案）：价值分/完整度/分类建议/改进建议 */
    public static function evaluate(int $id): array
    {
        $e = self::entry($id);
        if (!$e) { return ['ok' => false, 'error' => '知识不存在']; }
        $sys = (string) PromptService::get(Database::pdo(), 'kb_evaluate',
            '你是食品研发知识库管理员。根据知识条目输出 JSON：{"value_score":"价值分0-100","completeness":"完整度0-100","category":"建议分类","summary":"一句话价值概述60字","suggest":"改进建议60字"}。只输出 JSON。');
        $user = "标题：" . ($e['title'] ?? '') . "
类型：" . ($e['type'] ?? '') . "
分类：" . ($e['category_name'] ?? '')
            . "
标签：" . ($e['tags'] ?? '') . "
正文：" . mb_substr((string) ($e['content'] ?? ''), 0, 800) . "
请评估该知识条目。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        $clean = preg_replace('/```(json)?|```/', '', (string) $raw);
        $j = json_decode(trim($clean), true) ?: [];
        return ['ok' => true,
            'value_score' => (int) ($j['value_score'] ?? 0),
            'completeness' => (int) ($j['completeness'] ?? 0),
            'category' => (string) ($j['category'] ?? ''),
            'summary' => (string) ($j['summary'] ?? ''),
            'suggest' => (string) ($j['suggest'] ?? ''),
            'draft' => true, 'raw' => $raw];
    }

    /** AI 评审助手（复核/审定草案） */
    public static function reviewAssist(int $id): array
    {
        $e = self::entry($id);
        if (!$e) { return ['ok' => false, 'error' => '知识不存在']; }
        $sys = (string) PromptService::get(Database::pdo(), 'kb_review_assist',
            '你是食品研发知识库审核专家。根据知识条目输出 JSON：{"summary":"内容要点60字","risks":["风险1"],"suggest":"审核建议60字","action":"通过/需修改"}。只输出 JSON。');
        $user = "标题：" . ($e['title'] ?? '') . "
类型：" . ($e['type'] ?? '') . "
当前审核状态：" . ($e['audit_status'] ?? '')
            . "
正文：" . mb_substr((string) ($e['content'] ?? ''), 0, 800) . "
请给出审核意见草案。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        $clean = preg_replace('/```(json)?|```/', '', (string) $raw);
        $j = json_decode(trim($clean), true) ?: [];
        return ['ok' => true,
            'summary' => (string) ($j['summary'] ?? ''),
            'risks' => (array) ($j['risks'] ?? []),
            'suggest' => (string) ($j['suggest'] ?? ''),
            'action' => (string) ($j['action'] ?? '需修改'),
            'draft' => true, 'raw' => $raw];
    }

    /** 🤖 AI 模板生成（模板设计器超越 2026-08-21：一句话需求 → 模板名称+章节结构+正文草案；AI 输出 JSON 或 Markdown 双解析） */
    public static function generateTemplate(string $demand, string $category = ''): array
    {
        $sys = (string) PromptService::get(Database::pdo(), 'tpl_generate',
            '你是研发文档模板设计专家。根据用户需求生成一个研发文档模板。用 Markdown 输出：第一行是模板名称（# 模板名称），然后按章节输出，每个章节用 ## 章节标题 开头（章节 5-9 个，如 ## 一、项目基本信息），章节内用 - 列表、表格（| 列 | 内容 |）、【填写说明】占位。正文要完整可直接填报。只输出 Markdown 内容，不要解释。');
        $user = '需求：' . $demand . ($category !== '' ? ' 文档分类：' . $category : '') . ' 请生成模板。';
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        // 解析：先剥代码块包裹 → json_decode → 提取 JSON → 最后 Markdown 兜底
        $clean = trim((string) $raw);
        $clean = preg_replace('/^\s*```(json)?\s*/mi', '', $clean);
        $clean = preg_replace('/\s*```\s*$/m', '', $clean);
        $j = json_decode($clean, true);
        if (!is_array($j)) {
            // 括号匹配提取最外层 JSON（忽略字符串内的 {}）
            $depth = 0; $inStr = false; $jsonSeg = '';
            $len2 = strlen($clean);
            for ($i2 = 0; $i2 < $len2; $i2++) {
                $c2 = $clean[$i2];
                if ($c2 === '"' && ($i2 === 0 || $clean[$i2-1] !== '\\')) { $inStr = !$inStr; $jsonSeg .= $c2; continue; }
                if (!$inStr && $c2 === '{') { $depth++; $jsonSeg .= $c2; continue; }
                if (!$inStr && $c2 === '}') { $depth--; $jsonSeg .= $c2; if ($depth === 0) { break; } continue; }
                if ($depth > 0) { $jsonSeg .= $c2; }
            }
            if ($jsonSeg !== '') {
                $j = json_decode($jsonSeg, true);
                if (!is_array($j)) { $j = self::decodeLooseJson($jsonSeg); }
            }
        }
        if (is_array($j) && !empty($j['name'])) {
            return ['ok' => true,
                'name' => (string) ($j['name'] ?? ''),
                'summary' => (string) ($j['summary'] ?? ''),
                'structure' => (array) ($j['structure'] ?? []),
                'content' => (string) ($j['content'] ?? ''),
                'draft' => true, 'raw' => $raw];
        }
        // Markdown 兜底
        $chaps = []; $n = 1;
        if (preg_match_all('/^#{2,3}\s+(.+)$/m', $clean, $mm)) {
            foreach ($mm[1] as $tt) { $chaps[] = ['num' => (string) $n, 'title' => mb_substr(trim($tt), 0, 24), 'tag' => '必填', 'desc' => '']; $n++; }
        }
        if (!$chaps) { $chaps[] = ['num' => '1', 'title' => mb_substr($demand, 0, 24), 'tag' => '必填', 'desc' => '']; }
        $html = $clean;
        $html = preg_replace('/^##\s+(.+)$/m', '<h2>$1</h2>', $html);
        $html = preg_replace('/^###\s+(.+)$/m', '<h3>$1</h3>', $html);
        $html = preg_replace('/^[-*]\s+(.+)$/m', '<li>$1</li>', $html);
        $html = nl2br(trim($html));
        $name = $demand;
        return ['ok' => true, 'name' => $name, 'summary' => '', 'structure' => $chaps, 'content' => $html, 'draft' => true, 'raw' => $raw];    }
    /** 🤖 AI 复杂表格生成（复杂表格超越 2026-08-25：一句话需求 → HTML 表格含合并单元格/列宽/嵌套） */
    public static function generateTable(string $demand): array
    {
        $sys = (string) PromptService::get(Database::pdo(), 'table_generate',
            '你是研发文档表格设计专家。根据用户需求生成一个复杂 HTML 表格。要求：
1. 只输出一个 <table> 的 HTML 代码，不要 Markdown 表格、不要解释、不要代码块包裹，直接以 <table 开头。
2. 按需求使用：合并单元格（colspan/rowspan）、列宽（<colgroup><col style="width:xx%">）、单元格内换行（<br>）、表头（<th>）、单元格内嵌套列表（<ul><li>）。
3. 表格样式：<table style="border-collapse:collapse;width:100%">，单元格 style="border:1px solid #ddd;padding:6px 8px"。
4. 内容填入合理的示例数据；需要填报的空白处用【填写说明】占位。');
        $user = '需求：' . $demand . ' 请生成 HTML 表格。';
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        $html = '';
        if (preg_match('/<table[\s\S]*?<\/table>/i', (string) $raw, $m)) { $html = trim($m[0]); }
        else { $html = trim((string) $raw); }
        return ['ok' => true, 'html' => $html, 'draft' => true, 'raw' => $raw];
    }

    private static function decodeLooseJson(string $s): ?array
    {
        /* 压平所有换行与行首缩进 → 格式化 JSON 变单行（合法），值内换行也合并（content HTML 显示不受影响） */
        $flat = preg_replace('/\n\s*/', '', $s);
        $j = json_decode($flat, true);
        if (!is_array($j)) {
            /* 兜底：值内已是 \n 字面量的情况 */
            $j = json_decode($s, true);
        }
        return is_array($j) ? $j : null;
    }

    /** AI 综合总结源业务（老路 2026-08-21：结题后 AI 根据文案/评论/评审/附件文档总结后才转知识库）
     *  输入源记录 + 评论 + 评审意见 + 附件 → LLM 生成结构化知识内容草案（markdown）
     *  返回 ['ok'=>true,'summary'=>'AI 总结草案','key_points'=>[], 'suggest_tags'=>''] */
    public static function summarizeSource(string $biz, int $sid): array
    {
        $pdo = Database::pdo();
        $entity = $biz === 'clue' ? 'clue' : 'plm_project';
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity=?");
        $st->execute([$sid, $entity]);
        $src = json_decode((string) $st->fetchColumn(), true) ?: [];
        if (!$src) { return ['ok' => false, 'error' => '源记录不存在']; }
        // 1) 主体文案
        if ($biz === 'clue') {
            $body = "线索：「" . (string) ($src['title'] ?? '') . "」
来源：" . (string) ($src['source'] ?? '') . "
类型：" . (string) ($src['type'] ?? '')
                . "
优先级：" . (string) ($src['priority'] ?? '') . "
描述：" . (string) ($src['description'] ?? '')
                . "
预期目标：" . (string) ($src['expect_goal'] ?? '') . "
预算估算：" . (string) ($src['budget_est'] ?? '')
                . "
负责人：" . (string) ($src['owner_name'] ?? '') . "
部门：" . (string) ($src['dept_name'] ?? '')
                . "
标签：" . (string) ($src['tags'] ?? '') . "
备注：" . (string) ($src['remark'] ?? '');
        } else {
            $body = "项目：「" . (string) ($src['name'] ?? '') . "」
类型：" . (string) ($src['type'] ?? '') . "
阶段：" . (string) ($src['phase'] ?? '')
                . "
优先级：" . (string) ($src['priority'] ?? '') . "
预算：" . (string) ($src['budget'] ?? '') . "
目标：" . (string) ($src['goal'] ?? '')
                . "
负责人：" . (string) ($src['manager'] ?? '') . "
部门：" . (string) ($src['department'] ?? '') . "
备注：" . (string) ($src['remark'] ?? '');
        }
        // 2) 评论/变更（clue_comment 通用表）
        $comments = [];
        try {
            $cs = $pdo->prepare("SELECT content, created_name, created_at FROM clue_comment WHERE clue_id=? ORDER BY id");
            $cs->execute([$sid]);
            foreach ($cs->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $comments[] = (string) ($c['created_name'] ?? '') . '：' . (string) ($c['content'] ?? '');
            }
        } catch (Throwable $e) {}
        // 3) 项目变更
        $changes = [];
        if ($biz === 'plm_project') {
            try {
                $cc = $pdo->prepare("SELECT title, content, status FROM project_changes WHERE project_id=? AND deleted_at IS NULL");
                $cc->execute([$sid]);
                foreach ($cc->fetchAll(PDO::FETCH_ASSOC) as $c) {
                    $changes[] = (string) ($c['title'] ?? '') . '(' . (string) ($c['status'] ?? '') . ')：' . (string) ($c['content'] ?? '');
                }
            } catch (Throwable $e) {}
        }
        // 4) 评审意见（flow_logs → flow_instances.biz_id）
        $reviews = [];
        try {
            $fi = $pdo->prepare("SELECT id FROM flow_instances WHERE biz_type=? AND biz_id=? AND status IN ('approved','finished','rejected') ORDER BY id DESC LIMIT 1");
            $fi->execute([$biz === 'clue' ? 'form:clue-form' : 'form:proj-form', $sid]);
            $iid = (int) $fi->fetchColumn();
            if ($iid > 0) {
                $fl = $pdo->prepare("SELECT action, comment, actor FROM flow_logs WHERE instance_id=? AND comment != '' ORDER BY id");
                $fl->execute([$iid]);
                foreach ($fl->fetchAll(PDO::FETCH_ASSOC) as $l) {
                    $reviews[] = ($l['action'] === 'approve' ? '通过：' : '驳回/意见：') . (string) ($l['comment'] ?? '') . '（' . (string) ($l['actor'] ?? '') . '）';
                }
            }
        } catch (Throwable $e) {}
        // 5) 附件文档（kb_attachment，biz 扩展）
        $atts = [];
        try {
            $as = $pdo->prepare("SELECT file_name FROM kb_attachment WHERE biz=? AND ref_id=? AND deleted_at IS NULL");
            $as->execute([$biz, $sid]);
            foreach ($as->fetchAll(PDO::FETCH_ASSOC) as $a) { $atts[] = (string) ($a['file_name'] ?? ''); }
        } catch (Throwable $e) {}
        // 组装给 LLM
        $sys = (string) PromptService::get(Database::pdo(), 'kb_summarize_source',
            '你是食品研发知识库资深编辑。根据业务对象的【主体文案】【评论与变更】【评审意见】【附件文档】四类素材，综合提炼成结构化知识条目内容。'
            . '输出 Markdown 格式：## 概述（一段话总结该业务的核心价值/背景/结论）→ ## 要点（- 列表列出关键信息：技术要点/经验/问题/决策等，3-8 条）→ ## 评审与反馈（若有：归纳各方意见与结论）→ ## 附件（若有：列出文档名）。'
            . '语言精炼专业，保留具体数字/参数/结论，不编造素材中没有的信息。只输出 Markdown 内容。');
        $user = "【主体文案】
" . $body
            . "

【评论与变更】
" . ($comments ? implode("
", array_map(fn($c) => '- ' . $c, $comments)) : '（无）')
            . "

【评审意见】
" . ($reviews ? implode("
", array_map(fn($c) => '- ' . $c, $reviews)) : '（无）')
            . "

【附件文档】
" . ($atts ? implode("
", array_map(fn($a) => '- ' . $a, $atts)) : '（无）')
            . "

请综合以上素材，总结为结构化知识条目内容（Markdown）。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用（模型池无 llm 或调用失败）']; }
        return ['ok' => true, 'summary' => trim((string) $raw), 'raw' => $raw, 'source_body' => $body];
    }

    /** AI 自动标签建议（草案） */
    public static function suggestTags(int $id): array
    {
        $e = self::entry($id);
        if (!$e) { return ['ok' => false, 'error' => '知识不存在']; }
        $sys = (string) PromptService::get(Database::pdo(), 'kb_suggest_tags',
            '你是食品研发知识库标签专家。根据知识标题与正文，输出 3-5 个中文标签（逗号分隔），覆盖主题/场景/类型。只输出标签，不要解释。');
        $user = "标题：" . ($e['title'] ?? '') . "
类型：" . ($e['type'] ?? '') . "
正文：" . mb_substr((string) ($e['content'] ?? ''), 0, 600) . "
请给出标签建议。";
        $raw = self::ask($sys, $user);
        if (!$raw) { return ['ok' => false, 'error' => 'AI 暂不可用']; }
        return ['ok' => true, 'tags' => trim((string) $raw), 'draft' => true, 'raw' => $raw];
    }

    /* ═══════════════ 🔒 D2（填无漏 2026-09-16）· 语义上下文包（降幻觉的落点） ═══════════════
       老路 2026-09-16 设想的落地：**本体 → 实体 → 聚合数据 → 知识库** 四层"有出处"的上下文，
       让 AI 幻觉率趋近 0。本方法把四层组装成一个**可引用、可溯源、可降级**的包。
       四条硬口径（每条可验）：
         ① 【可溯源】每段必带 `source` 指针（表名+主键/配置键），可点回原文；
         ② 【分层降级】精准层（本体定义＋实体字段＋运行时状态）→ 缺则模糊层（KbService 全文/向量检索）
                        → **都缺 ⇒ 明示 `no_evidence=true`**（不许模型自由发挥）；
         ③ 【边界知识】把"约束/红线"单独成段（`constraints`），让 AI 知道"什么不许说"；
         ④ 【只读】本方法**不写任何业务库**（只读上下文；bumpUsed 除外——那是检索热度，非业务数据）。
       判据：① 每段有 source；② 给不存在的实体 ⇒ `no_evidence=true` 且 `sources=[]`；
            ③ 有本体码的实体 ⇒ `ontology` 段非空且带 cat_category 出处；④ 无知识命中 ⇒ 明确 `degraded`。
       证伪：出现无 source 的段／不存在实体仍返回"有据"／把无命中伪装成命中。 */
    /** P0-③（2026-11-30）：给 knowledge 类出处补块级定位（kb_doc_id / chunk_index / quote）。
     *  不改既有 kind/ref/label 语义；无块级证据时字段留空，绝不编造原文。 */
    private static function attachBlockEvidence(array &$sources): void
    {
        try {
            $pdo = Database::pdo();
            foreach ($sources as &$s) {
                if (($s['kind'] ?? '') !== 'knowledge') { continue; }
                $ref = (string) ($s['ref'] ?? '');
                $docId = 0; $ev = null;
                if (preg_match('/^kb_docs:(\d+)$/', $ref, $m)) {
                    $docId = (int) $m[1];
                } elseif (preg_match('/^kb_relation:(\d+)$/', $ref, $m)) {
                    $sr = $pdo->prepare('SELECT note FROM kb_relation WHERE id=?');
                    $sr->execute([(int) $m[1]]);
                    $note = (string) $sr->fetchColumn();
                    if (preg_match('/evidence:#(\d+)/', $note, $em)) {
                        $se = $pdo->prepare('SELECT kb_doc_id, chunk_index, quote FROM kb_evidence WHERE id=?');
                        $se->execute([(int) $em[1]]);
                        $ev = $se->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                }
                if ($ev && $docId === 0) { $docId = (int) ($ev['kb_doc_id'] ?? 0); }
                if ($docId > 0 && !$ev) {
                    $se = $pdo->prepare('SELECT kb_doc_id, chunk_index, quote FROM kb_evidence WHERE kb_doc_id=? AND quote<>\'\' ORDER BY chunk_index LIMIT 1');
                    $se->execute([$docId]);
                    $ev = $se->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                $quote = (string) ($ev['quote'] ?? '');
                if ($quote === '' && $docId > 0) {
                    // 兜底：向量索引里保留的原文块（VectorService 已切块）
                    $sv = $pdo->prepare('SELECT v_embed FROM kb_docs WHERE id=?');
                    $sv->execute([$docId]);
                    $vecs = json_decode((string) $sv->fetchColumn(), true) ?: [];
                    $quote = (string) ($vecs[0]['chunk'] ?? '');
                }
                $s['kb_doc_id'] = $docId > 0 ? $docId : null;
                $s['chunk_index'] = $ev ? (int) $ev['chunk_index'] : ($quote !== '' ? 0 : null);
                $s['quote'] = $quote !== '' ? mb_substr($quote, 0, 160, 'UTF-8') : '';
            }
            unset($s);
        } catch (Throwable $e) { /* 表不存在/旧库不影响上下文包 */ }
    }

    public static function contextPack(string $entity, int $recordId = 0, int $top = 5): array
    {
        $pdo = Database::pdo();
        /* 🔴 判据②（不存在实体 ⇒ no_evidence）：**先验实体存在性**再谈检索 ——
           否则全文检索会用实体名模糊命中无关文档，把"无据"伪装成"有据"（本席实测踩到并修正）。 */
        $entityExists = false;
        try {
            $ce = $pdo->prepare("SELECT (SELECT COUNT(*) FROM field_meta WHERE entity=?)+(SELECT COUNT(*) FROM form_defs WHERE entity=?)+(SELECT COUNT(*) FROM generic_records WHERE entity=?)");
            $ce->execute([$entity, $entity, $entity]);
            $entityExists = ((int) $ce->fetchColumn()) > 0;
        } catch (Throwable $e) { $entityExists = false; }
        $pack = [
            'entity_exists' => $entityExists,
            'entity' => $entity,
            'record_id' => $recordId,
            'generated_at' => date('Y-m-d H:i:s'),
            'layers' => [],
            'sources' => [],
            'degraded' => [],
            'no_evidence' => false,
        ];
        /* ── 层① 本体定义（精准层·权威）── */
        $onto = [];
        try {
            $codes = [];
            $q = $pdo->prepare("SELECT code, source FROM dict_meta WHERE dict_key=? AND enabled=1");
            $q->execute(['entity_ontology:' . $entity]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $codes[] = (string) $r['code']; }
            if (!$codes) {
                $q2 = $pdo->prepare("SELECT DISTINCT category_code FROM form_defs WHERE entity=? AND category_code<>''");
                $q2->execute([$entity]);
                $codes = array_values(array_filter(array_map('strval', $q2->fetchAll(PDO::FETCH_COLUMN))));
                if ($codes) { $pack['degraded'][] = 'ontology: 实体级配置缺位，改用表单码派生'; }
            }
            if ($codes) {
                $ph = implode(',', array_fill(0, count($codes), '?'));
                $so = $pdo->prepare("SELECT category_code, category_name, ont_type, description FROM cat_category WHERE category_code IN ($ph)");
                $so->execute($codes);
                foreach ($so->fetchAll(PDO::FETCH_ASSOC) as $o) {
                    $onto[] = ['code' => $o['category_code'], 'name' => $o['category_name'], 'ont_type' => $o['ont_type'], 'desc' => mb_substr((string) $o['description'], 0, 200)];
                    $pack['sources'][] = ['kind' => 'ontology', 'ref' => 'cat_category:' . $o['category_code'], 'label' => (string) $o['category_name']];
                }
            }
        } catch (Throwable $e) { $pack['degraded'][] = 'ontology: ' . $e->getMessage(); }
        $pack['layers']['ontology'] = $onto;

        /* ── 层② 实体字段定义（精准层·结构）── */
        $fields = [];
        try {
            $sf = $pdo->prepare("SELECT field, label, ftype, required, dict_key FROM field_meta WHERE entity=? ORDER BY sort LIMIT 80");
            $sf->execute([$entity]);
            foreach ($sf->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $fields[] = ['field' => $r['field'], 'label' => $r['label'], 'ftype' => $r['ftype'], 'required' => (int) $r['required'], 'dict' => (string) $r['dict_key']];
            }
            if ($fields) { $pack['sources'][] = ['kind' => 'fields', 'ref' => 'field_meta.entity=' . $entity, 'label' => count($fields) . ' 个字段定义']; }
            else { $pack['degraded'][] = 'fields: 该实体无 field_meta 定义'; }
        } catch (Throwable $e) { $pack['degraded'][] = 'fields: ' . $e->getMessage(); }
        $pack['layers']['fields'] = $fields;

        /* ── 层③ 运行时数据（该实体最近记录 / 指定记录）── */
        $runtime = [];
        try {
            if ($recordId > 0) {
                $sr = $pdo->prepare("SELECT id, data_json, created_by, updated_at FROM generic_records WHERE id=? AND entity=?");
                $sr->execute([$recordId, $entity]);
            } else {
                $sr = $pdo->prepare("SELECT id, data_json, created_by, updated_at FROM generic_records WHERE entity=? ORDER BY id DESC LIMIT 5");
                $sr->execute([$entity]);
            }
            foreach ($sr->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $runtime[] = ['id' => (int) $r['id'], 'by' => (string) $r['created_by'], 'at' => (string) $r['updated_at'], 'data' => mb_substr((string) $r['data_json'], 0, 500)];
                $pack['sources'][] = ['kind' => 'record', 'ref' => 'generic_records:' . (int) $r['id'], 'label' => '记录 #' . (int) $r['id']];
            }
            if (!$runtime) { $pack['degraded'][] = 'runtime: 该实体暂无记录'; }
        } catch (Throwable $e) { $pack['degraded'][] = 'runtime: ' . $e->getMessage(); }
        $pack['layers']['runtime'] = $runtime;

        /* ── 层④ 边界知识（约束/红线 + 知识库命中 · 模糊层降级）── */
        $constraints = [];
        try {
            $sc = $pdo->prepare("SELECT category_code, rule_name, rule_type, severity, description FROM cat_infer_rule WHERE category_code IN (SELECT code FROM dict_meta WHERE dict_key=? AND enabled=1) AND enabled=1 LIMIT 20");
            $sc->execute(['entity_ontology:' . $entity]);
            foreach ($sc->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $constraints[] = ['rule' => $r['rule_name'], 'type' => $r['rule_type'], 'severity' => $r['severity'], 'desc' => mb_substr((string) $r['description'], 0, 200)];
                $pack['sources'][] = ['kind' => 'constraint', 'ref' => 'cat_infer_rule:' . $r['category_code'] . '/' . $r['rule_name'], 'label' => (string) $r['rule_name']];
            }
        } catch (Throwable $e) { $pack['degraded'][] = 'constraints: ' . $e->getMessage(); }
        $pack['layers']['constraints'] = $constraints;

        /* ── 层⑤ 知识（先按本体码桥接，再降级到全文检索）· P2-⑨ 动态压缩 ── */
        $kb = []; $kbRaw = []; $kbHit = false;
        try {
            $codes4 = [];
            foreach ($onto as $o) { $codes4[] = (string) $o['code']; }
            if ($codes4) {
                $ph4 = implode(',', array_fill(0, count($codes4), '?'));
                $sk = $pdo->prepare("SELECT r.entry_id, r.target_code, COALESCE(e.title, json_extract(g.data_json,'$.title')) AS title, COALESCE(e.content, json_extract(g.data_json,'$.content')) AS content, COALESCE(e.status, json_extract(g.data_json,'$.status')) AS status FROM kb_relation r LEFT JOIN kb_entry e ON e.id=r.entry_id LEFT JOIN generic_records g ON g.id=r.entry_id AND g.entity='kb_entry' WHERE (r.deleted_at IS NULL OR r.deleted_at='') AND r.target_code IN ($ph4) LIMIT 20");
                $sk->execute($codes4);
                foreach ($sk->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $kbRaw[] = ['text' => (string) $r['content'], 'title' => (string) $r['title'],
                        'via' => 'ontology:' . $r['target_code'], 'status' => (string) $r['status']];
                    $pack['sources'][] = ['kind' => 'knowledge', 'ref' => 'kb_relation:' . (int) $r['entry_id'], 'label' => (string) $r['title']];
                    $kbHit = true;
                }
            }
            if (!$kbHit && $entityExists) {
                /* 降级：全文检索（用实体名+字段标签作查询词）——**仅实体真实存在时**才降级，防"无据伪装有据" */
                $terms = $entity . ' ' . implode(' ', array_slice(array_map(fn($x) => (string) $x['label'], $fields), 0, 5));
                $hits = KbService::search(trim($terms), $top);
                foreach ($hits as $h) {
                    $kbRaw[] = ['text' => (string) $h['content'], 'title' => (string) $h['title'],
                        'via' => 'fts(fallback)', 'status' => ''];
                    $pack['sources'][] = ['kind' => 'knowledge', 'ref' => 'kb_docs:' . (int) $h['id'], 'label' => (string) $h['title']];
                }
                if ($hits) { $pack['degraded'][] = 'knowledge: 本体桥无命中，已降级为全文检索（模糊层）'; }
            }
        } catch (Throwable $e) { $pack['degraded'][] = 'knowledge: ' . $e->getMessage(); }
        if ($kbRaw) {
            $fit = ContextCompressService::fit($kbRaw, $entity . ' ' . implode(' ', array_slice(array_map(fn($x) => (string) $x['label'], $fields), 0, 5)), 1600, 8);
            foreach ($fit['blocks'] as $bk) {
                $meta = $kbRaw[$bk['index']];
                $kb[] = ['title' => $meta['title'], 'via' => $meta['via'], 'status' => $meta['status'],
                    'excerpt' => $bk['text'], 'relevance' => $bk['score']];
            }
            $pack['layers']['compression'] = ['used' => $fit['used'], 'budget' => $fit['budget'],
                'omitted' => $fit['omitted'], 'truncated' => $fit['truncated'], 'method' => 'relevance-fit'];
        }
        $pack['layers']['knowledge'] = $kb;

        /* ── 终判：无任何出处 ⇒ 明示"无据"（不许模型自由发挥）── */
        if (!$entityExists) { $pack['sources'] = []; $pack['degraded'][] = 'entity: 该实体在平台内不存在（field_meta/form_defs/generic_records 三处均无命中）'; }
        self::attachBlockEvidence($pack['sources']); // P0-③：knowledge 出处下沉到块级
        $pack['no_evidence'] = (count($pack['sources']) === 0);
        $pack['source_count'] = count($pack['sources']);
        return $pack;
    }

    /** 把上下文包渲染成【给 LLM 的文本】（每段带出处编号，供引用回注） */
    public static function contextToText(array $pack): string
    {
        if (!empty($pack['no_evidence'])) {
            return "【平台内无依据】未检索到与实体「" . (string) $pack['entity'] . "」相关的本体定义/字段/记录/知识。请直接回答「平台内没有相关资料」，禁止推测或编造。";
        }
        $out = "以下是平台内与该实体相关的【有出处】资料，回答时请引用编号 [n]：\n";
        $n = 0; $idx = [];
        foreach ($pack['sources'] as $s) { $idx[$s['kind']][] = $s; }
        foreach (['ontology' => '本体定义', 'fields' => '字段定义', 'runtime' => '运行时记录', 'constraints' => '约束与红线', 'knowledge' => '知识'] as $k => $label) {
            if (empty($idx[$k])) { continue; }
            $out .= "\n## " . $label . "\n";
            foreach ($idx[$k] as $s) {
                $n++;
                $out .= '[' . $n . '] ' . (string) $s['label'] . '（出处：' . (string) $s['ref'] . '）';
                if (!empty($s['quote'])) {
                    $out .= "\n    原文[" . (int) ($s['chunk_index'] ?? 0) . ']：' . (string) $s['quote'];
                }
                $out .= "\n";
            }
        }
        if (!empty($pack['degraded'])) { $out .= "\n（注意：本次有降级/缺失项：" . implode('；', array_map('strval', $pack['degraded'])) . "）\n"; }
        return $out;
    }
}