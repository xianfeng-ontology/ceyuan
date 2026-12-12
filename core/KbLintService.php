<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🧹 KbLintService · 知识库维护闭环（LLM Wiki 的 Lint 动词 · 2026-12-09）
 * ============================================================================
 * 由来：外部文章《企业 AI 六层架构》——LLM Wiki 必须有三动词 Ingest / Query / **Lint**；
 *   「定期检查矛盾、孤立页面、过时声明、缺失链接」。Taktile 实测：源材料会"静默漂移"，
 *   靠每周 Lint + 查询时回验源来兜。
 * 我方实测（2026-12-09 · ceyuan.db）：kb_docs 553 行，其中 545 行是**系统索引**
 *   （term 245 / form 187 / approval 61 / system 40 / enum 12），真人类知识 sop 仅 4 行；
 *   且 511 行 used_count=0、455 行无分类、12 组标题重复、230 行内容 <50 字。
 * ⇒ 判定必须**按 dtype 分层**：索引型天生不参与"孤立/过时"判定，否则 511 条全报 = 噪音。
 * 铁律：只读；阈值走 Config（一切皆可配置）；结果落 data_quality_result 可审计。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class KbLintService
{
    /** 系统索引型条目：由平台自动生成（术语/表单/审批/枚举/系统/标注词条），不按"知识"判孤立。
        —— 2026-12-09 实测修正：`label`（标注词条，如「origin_country=中国」）也是枚举式索引，
           首次跑被判成"知识型孤立/无分类"，属误伤；故并入索引型。 */
    public const INDEX_TYPES = ['term', 'form', 'approval', 'enum', 'system', 'label'];

    private static function cfgInt(string $key, int $def): int
    {
        try {
            require_once __DIR__ . '/Config.php';
            $v = Config::get($key, null);
            return $v === null ? $def : max(1, (int) $v);
        } catch (Throwable $e) { return $def; }
    }

    /**
     * 全量体检。返回各类问题清单 + 结构画像。
     * @return array{summary:array,findings:array}
     */
    public static function lint(): array
    {
        $pdo = Database::pdo();
        $orphanDays  = self::cfgInt('kb:lint:orphan_days', 90);
        $staleDays   = self::cfgInt('kb:lint:stale_days', 365);
        $minLen      = self::cfgInt('kb:lint:min_content_len', 50);

        $rows = $pdo->query("SELECT id, dtype, title, COALESCE(content,'') c, COALESCE(used_count,0) u,
                                    COALESCE(resource_category,'') cat, created_at, updated_at,
                                    COALESCE(kb_owner,'') own, COALESCE(kb_certified,0) cert
                             FROM kb_docs")->fetchAll(PDO::FETCH_ASSOC);

        $idx = array_flip(self::INDEX_TYPES);
        $byType = []; $findings = [];
        $orphan = 0; $stale = 0; $short = 0; $nocat = 0; $noOwner = 0; $uncert = 0;
        $titles = [];

        foreach ($rows as $r) {
            $type = (string) $r['dtype'];
            $byType[$type] = ($byType[$type] ?? 0) + 1;
            $isIndex = isset($idx[$type]);
            $titles[trim((string) $r['title'])][] = (int) $r['id'];

            /* ① 内容过短：全类型都看（索引型多为短句，只作 info 线索，不判失败） */
            if (mb_strlen(trim((string) $r['c'])) < $minLen) {
                $short++;
                if (!$isIndex) {
                    $findings[] = ['code' => 'KBLINT_SHORT', 'severity' => 'high', 'id' => (int) $r['id'],
                        'detail' => '知识型条目内容过短（' . mb_strlen(trim((string) $r['c'])) . ' 字）：' . mb_substr((string) $r['title'], 0, 40)];
                }
            }

            if ($isIndex) { continue; }   /* 🔴 索引型到此为止：不参与孤立/过时/分类判定 */

            /* ② 孤立知识：从未被检索使用且建够久 */
            if ((int) $r['u'] === 0 && (string) $r['created_at'] < date('Y-m-d H:i:s', time() - $orphanDays * 86400)) {
                $orphan++;
                $findings[] = ['code' => 'KBLINT_ORPHAN', 'severity' => 'high', 'id' => (int) $r['id'],
                    'detail' => '知识型条目 ' . $orphanDays . ' 天内零检索（孤立）：' . mb_substr((string) $r['title'], 0, 40)];
            }
            /* ③ 过时声明：仍被使用但很久没更新 */
            if ((int) $r['u'] > 0 && (string) $r['updated_at'] < date('Y-m-d H:i:s', time() - $staleDays * 86400)) {
                $stale++;
                $findings[] = ['code' => 'KBLINT_STALE', 'severity' => 'warn', 'id' => (int) $r['id'],
                    'detail' => '知识型条目 ' . $staleDays . ' 天未更新但仍在被用（疑似过时）：' . mb_substr((string) $r['title'], 0, 40)];
            }
            /* ④ 无分类：知识型必须挂分类，否则 Agent 无法按域收敛 */
            if (trim((string) $r['cat']) === '') {
                $nocat++;
                $findings[] = ['code' => 'KBLINT_NOCAT', 'severity' => 'high', 'id' => (int) $r['id'],
                    'detail' => '知识型条目未挂分类：' . mb_substr((string) $r['title'], 0, 40)];
            }
            /* ⑤ 无责任人（2026-12-09）：字段 kb_owner 早已建好却近乎全空（实测 1/553）——
               说明缺的不是结构而是制度。知识型条目必须有 Owner，否则"没人负责的知识"等于不存在。 */
            if (trim((string) ($r['own'] ?? '')) === '') {
                $noOwner++;
                $findings[] = ['code' => 'KBLINT_NO_OWNER', 'severity' => 'high', 'id' => (int) $r['id'],
                    'detail' => '知识型条目无责任人（kb_owner 空）：' . mb_substr((string) $r['title'], 0, 40)];
            }
            /* ⑥ 未认证：kb_certified 与术语认证同口径，未经人确认的知识不得当权威 */
            if ((int) ($r['cert'] ?? 0) !== 1) {
                $uncert++;
                $findings[] = ['code' => 'KBLINT_UNCERTIFIED', 'severity' => 'warn', 'id' => (int) $r['id'],
                    'detail' => '知识型条目未认证（kb_certified≠1）：' . mb_substr((string) $r['title'], 0, 40)];
            }
        }

        /* ⑤ 标题重复：潜在矛盾/重复沉淀（全类型）——只报组，不猜哪条对 */
        $dupGroups = 0; $dupRows = 0;
        foreach ($titles as $t => $ids) {
            if ($t === '' || count($ids) < 2) { continue; }
            $dupGroups++; $dupRows += count($ids);
            $findings[] = ['code' => 'KBLINT_DUP_TITLE', 'severity' => 'warn', 'id' => 0,
                'detail' => '标题重复 ' . count($ids) . ' 条（疑重复沉淀/口径分裂）：「' . mb_substr($t, 0, 40) . '」ids=' . implode(',', array_slice($ids, 0, 6))];
        }

        $total = count($rows);
        $indexCount = 0;
        foreach (self::INDEX_TYPES as $t) { $indexCount += ($byType[$t] ?? 0); }

        return [
            'summary' => [
                'total' => $total,
                'index_count' => $indexCount,
                'knowledge_count' => $total - $indexCount,
                'by_type' => $byType,
                'orphan' => $orphan,
                'stale' => $stale,
                'too_short' => $short,
                'no_category' => $nocat,
                'no_owner' => $noOwner,
                'uncertified' => $uncert,
                'dup_title_groups' => $dupGroups,
                'dup_title_rows' => $dupRows,
                'thresholds' => ['orphan_days' => $orphanDays, 'stale_days' => $staleDays, 'min_content_len' => $minLen],
                'checked_at' => date('Y-m-d H:i:s'),
            ],
            'findings' => $findings,
        ];
    }

    /**
     * 🕳 知识缺口清单（闭环版 · 2026-12-09）
     * 依据：外部文章「答不上的问题，就是知识缺口清单，反向补库」。
     * **闭环语义**：按 q_key 分组，**只看最近一次**是否命中——
     *   · 最近一次 hit=1 ⇒ `closed`（补库后已能答上，从缺口清单消失）
     *   · 最近一次 hit=0 ⇒ `open`（真缺口，需补库）
     * 为什么这样改：旧版按问题累计所有 miss，**补了知识清单也不会减少**（历史 miss 永远在），
     *   等于只报问题不给闭环反馈。
     */
    public static function gaps(int $limit = 50): array
    {
        $pdo = Database::pdo();
        $has = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='kb_query_log'")->fetchColumn();
        if ($has === 0) {
            return ['available' => false, 'total_asks' => 0, 'gap_count' => 0, 'closed_count' => 0,
                'gaps' => [], 'closed' => [], 'note' => 'kb_query_log 未建，无法分析缺口'];
        }
        $rows = $pdo->query("SELECT id, question, q_key, hit, re_asked, asked_by, at FROM kb_query_log ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $agg = [];
        foreach ($rows as $r) {
            $q = trim((string) ($r['question'] ?? ''));
            if ($q === '') { continue; }
            $key = (string) ($r['q_key'] ?? '');
            if ($key === '') { $key = mb_strtoupper(preg_replace('/[\s，。？！?？、：:；;（）()]+/u', '', $q)); }
            if (!isset($agg[$key])) { $agg[$key] = ['question' => $q, 'miss' => 0, 'retry' => 0, 'last_at' => '', 'last_hit' => 0, 'last_id' => 0]; }
            $agg[$key]['question'] = $q;                      /* 取最近一次的写法 */
            $agg[$key]['last_at'] = (string) ($r['at'] ?? '');
            $agg[$key]['last_hit'] = (int) ($r['hit'] ?? 0);
            $agg[$key]['last_id'] = (int) ($r['id'] ?? 0);
            if ((int) ($r['hit'] ?? 0) === 0) { $agg[$key]['miss']++; }
            if ((int) ($r['re_asked'] ?? 0) > 0) { $agg[$key]['retry']++; }
        }
        $open = []; $closed = [];
        foreach ($agg as $k => $a) {
            if ($a['miss'] === 0 && $a['retry'] === 0) { continue; }   /* 从来没失败过的不进清单 */
            if ($a['last_hit'] === 1) { $closed[] = $a; } else { $open[] = $a; }
        }
        usort($open, fn($a, $b) => ($b['miss'] + $b['retry']) <=> ($a['miss'] + $a['retry']));
        return [
            'available' => true,
            'total_asks' => count($rows),
            'gap_count' => count($open),
            'closed_count' => count($closed),
            'gaps' => array_slice($open, 0, max(1, $limit)),
            'closed' => array_slice($closed, 0, max(1, $limit)),
            'note' => '最近一次仍未命中 = 真缺口；补库后再次问到时会自动转为"已闭环"',
        ];
    }

    /** 把体检结果落 data_quality_result（复用既有结果表，可审计/可比历史） */
    public static function record(array $res): int
    {
        $pdo = Database::pdo();
        $ins = $pdo->prepare("INSERT INTO data_quality_result (rule_code, checked_at, metric_value, passed, detail) VALUES (?,?,?,?,?)");
        $s = $res['summary'];
        $n = 0;
        $map = [
            'KBLINT_ORPHAN'    => [$s['orphan'], 0],
            'KBLINT_NOCAT'     => [$s['no_category'], 0],
            'KBLINT_NO_OWNER'  => [$s['no_owner'] ?? 0, 0],      /* 制度缺：字段有、没人负责 = 等于没有 */
            'KBLINT_UNCERTIFIED' => [$s['uncertified'] ?? 0, null], /* 未认证是线索，不硬失败 */
            'KBLINT_DUP_TITLE' => [$s['dup_title_groups'], 0],
            'KBLINT_STALE'     => [$s['stale'], null],   /* 过时是线索，不作硬失败 */
        ];
        foreach ($map as $code => [$val, $hard]) {
            $passed = $hard === null ? 1 : ($val <= $hard ? 1 : 0);
            $ins->execute([$code, $s['checked_at'], (float) $val, $passed,
                '知识库体检：' . $code . '=' . $val . '（总量 ' . $s['total'] . '，索引型 ' . $s['index_count'] . '，知识型 ' . $s['knowledge_count'] . '）']);
            $n++;
        }
        return $n;
    }
}
