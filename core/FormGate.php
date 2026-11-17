<?php
/* ============================================================
 * FormGate · 空表单拦截闸门（P0-A · 守如铁 · 2026-09-12）
 * ------------------------------------------------------------
 * 使命：**让"渲染出一个空表单"这件事，从"安静地成功"变成"显式地说不知道"。**
 *
 * ── 病根（5 例伪 0 的第 5 例）────────────────────────────────
 *   `ceyuan/core/FormAssistantService::formFields()` L45-53：
 *     `form_defs.category_code` 非空 ⇒ 查 `cat_field`；
 *     **查到 0 行就 `return []`（空数组）—— 不报错、不告警、不回退**。
 *   而 `ceyuan/form.php:431` 的本体绑定模式据此渲染 ⇒ **屏幕上是一个"什么都能填"的空壳表单**。
 *   ⇒ 与 `Insight.php` 的伪 0 **同型**：**系统不知道答案，却给出了一个看起来正常的界面**。
 *
 * ── 实测（2026-09-12 守如铁 · 探针 srt_p0a_probe10/12）──────
 *   绑定本体的表单 19 个，其中 **12 个查 0 字段**：
 *     cost / wo / ppd / eoee / mi / mkt / tms / cip / eem / kpi / sc / pc
 *   （另复现出**第 13、14 例**：`mertail`/`f-mat-doc` 因
 *     `form_defs.ont_type` 与 `cat_field.ont_type` 不匹配而取 0 —— 父节点 `MAT_01_05` 实有 19 字段。
 *     ⚠️ **性质不同（口径不匹配，非真无字段）⇒ 分开登记，不混为一谈**。）
 *
 * ── 设计（承 TruthGate 同一范式：可见 + 不阻断）──────────────
 *   ① **绝不抛异常**（调用点多在 `try{}catch(Throwable){}` 里，抛了会被静默吞掉 = 闸门静默失效）
 *   ② **绝不阻断渲染**（少给一个空壳 ≠ 让整页崩）
 *   ③ 返回**显式结论**，由调用方渲染「⛔ 无法展开（本体 0 字段）」而非空表单
 *   ④ 三通道可见（error_log / 响应头 / 会话）——**自持实现**，见下方跨引擎说明
 *   ⑤ **零 DDL**、零新表 —— 纯判定
 *
 * ── `unknown` vs `pass`（本闸门的判据核心）────────────────────
 *   `0 字段` 本身**不是**撒谎 —— 撒谎的是**把它渲染成"正常可填的空表单"**。
 *   ⇒ 判据：**查不到字段定义时，必须显式说"我不知道这个表单长什么样"**，
 *     而不是给一个"看起来能填"的界面（那才是 `pass` 型）。
 * ============================================================ */
/* ⚠️ 跨引擎纪律（P0-A 实测修正 2026-09-12）：本文件位于 **ceyuan**，
 * 而 `TruthGate.php` 在 **zhiwei** —— **不能 require**（实测报错：
 * `Failed opening required '.../ceyuan/core/TruthGate.php'`）。
 * ⇒ 本闸门**自持告警通道**（`self::channel()`），**不依赖其它引擎**。
 *   `TruthGate` 的三通道范式在此**独立实现一份同构的最小版**（约 20 行）——
 *   这是"跨引擎不跨库 require"铁律（B.5）的必要代价，
 *   **不构成"重复造轮子"**：两处通道彼此独立、无同步义务。 */
require_once __DIR__ . '/Database.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormGate`（平台级治本）。 */
if (class_exists('FormGate', false)) { return; }


final class FormGate
{
    /** 结果常量 */
    public const READY       = 'ready';       // 字段齐备 ⇒ 可正常渲染
    public const NO_FIELDS   = 'no_fields';   // 本体 0 字段 ⇒ 不可渲染（诚实地说"不知道"）
    public const ONT_MISMATCH= 'ont_mismatch';// 口径不匹配（父有字段但 ont_type 不符）⇒ 不可渲染，但根因不同
    public const NO_BINDING  = 'no_binding';  // 未绑本体（走 master_field_defs 轨）⇒ 本闸门不涉
    public const ERROR       = 'error';       // 判定自身故障 ⇒ fail-closed（不渲染空壳）

    /** 会话告警桶（与 zhiwei 侧 TruthGate 的桶名**故意不同**，避免互相覆盖：
     *  两侧可能跑在同一 PHP worker 里，用同名键会把对方的告警挤掉） */
    private const SESS_KEY = '__form_gate_warn';

    /* ==================== 自持三通道告警（照 TruthGate 范式 · 绝不抛） ==================== */

    /** 三通道：error_log / 响应头 / 会话；**绝不抛异常**（调用点可能在 try/catch 内） */
    public static function channel(string $reason): void
    {
        try { error_log('[FormGate] ' . $reason); } catch (Throwable $e) {}

        try {
            if (PHP_SAPI !== 'cli' && !headers_sent() && function_exists('mb_substr')) {
                header('X-FORMGATE-WARN: ' . rawurlencode(mb_substr($reason, 0, 120)));
            }
        } catch (Throwable $e) {}

        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                if (!isset($_SESSION[self::SESS_KEY]) || !is_array($_SESSION[self::SESS_KEY])) {
                    $_SESSION[self::SESS_KEY] = [];
                }
                if (count($_SESSION[self::SESS_KEY]) < 20) {
                    $_SESSION[self::SESS_KEY][] = function_exists('mb_substr') ? mb_substr($reason, 0, 300) : substr($reason, 0, 300);
                }
            }
        } catch (Throwable $e) {}
    }

    /** 读取当前会话累积的闸门告警（供页面呈现，可选） */
    public static function sessionWarnings(): array
    {
        try { return (array) ($_SESSION[self::SESS_KEY] ?? []); } catch (Throwable $e) { return []; }
    }

    /** UI 标签（与 TruthGate::label() 同一措辞风格） */
    public static function label(array $res): string
    {
        return match ($res['status']) {
            self::NO_FIELDS    => '⛔ 无法展开（本体 0 字段）',
            self::ONT_MISMATCH => '⛔ 无法展开（本体口径不匹配）',
            self::ERROR        => '⛔ 无法展开（字段定义不可读）',
            default            => '',
        };
    }

    /**
     * 校验一个"本体绑定表单"的字段可展开性。
     *
     * ⛔ 绝不抛异常（见文件头铁律 ①）。
     *
     * @param PDO    $pdo     ceyuan 库连接（由调用方传入，闸门不自建连接）
     * @param string $formCode 表单 code（form_defs.code）
     * @return array{status:string,ok:bool,form_code:string,category_code:string,ont_type:string,
     *               declared_fields:int,parent_fallback:int,label:string,reason:string}
     */
    public static function checkForm(\PDO $pdo, string $formCode): array
    {
        $res = [
            'status' => self::ERROR, 'ok' => false, 'form_code' => $formCode,
            'category_code' => '', 'ont_type' => '',
            'declared_fields' => 0, 'parent_fallback' => 0,
            'label' => '', 'reason' => '',
        ];
        try {
            $st = $pdo->prepare("SELECT category_code, ont_type FROM form_defs WHERE code=?");
            $st->execute([$formCode]);
            $fd = $st->fetch(PDO::FETCH_ASSOC);
            if (!$fd || trim((string) ($fd['category_code'] ?? '')) === '') {
                // 未绑本体 ⇒ 走 master_field_defs 轨，本闸门不涉
                $res['status'] = self::NO_BINDING;
                $res['ok'] = true;
                return $res;
            }
            $cat = trim((string) $fd['category_code']);
            $ont = trim((string) ($fd['ont_type'] ?? ''));
            $ont = $ont !== '' ? $ont : 'doc';
            $res['category_code'] = $cat;
            $res['ont_type'] = $ont;

            // ① 与 FormAssistantService::formFields() 逐字同口径（严口径）
            $s1 = $pdo->prepare("SELECT COUNT(*) FROM cat_field WHERE category_code=? AND ont_type=? AND disabled=0");
            $s1->execute([$cat, $ont]);
            $n = (int) $s1->fetchColumn();
            $res['declared_fields'] = $n;

            if ($n > 0) { $res['status'] = self::READY; $res['ok'] = true; return $res; }

            // ② 0 字段 —— 分清两种根因（**性质不同，措辞必须不同**，承 B.10.1 精神）
            $s2 = $pdo->prepare("SELECT COUNT(*) FROM cat_field WHERE category_code=? AND disabled=0");
            $s2->execute([$cat]);
            $anyOnt = (int) $s2->fetchColumn();

            // 沿 parent_code 向上回溯一层（类成纲 R2 / 烛照微 §4.5 的"字段向上回溯"口径）
            $parentFields = 0; $parentCode = '';
            try {
                $s3 = $pdo->prepare("SELECT parent_code FROM cat_category WHERE category_code=?");
                $s3->execute([$cat]);
                $parentCode = trim((string) $s3->fetchColumn());
                if ($parentCode !== '') {
                    $s4 = $pdo->prepare("SELECT COUNT(*) FROM cat_field WHERE category_code=? AND disabled=0");
                    $s4->execute([$parentCode]);
                    $parentFields = (int) $s4->fetchColumn();
                }
            } catch (Throwable $e) { /* 回溯失败不影响主判 */ }
            $res['parent_fallback'] = $parentFields;

            if ($anyOnt > 0) {
                // 本体**有**字段，只是 ont_type 对不上 ⇒ 口径不匹配（可修，非"真无字段"）
                $res['status'] = self::ONT_MISMATCH;
                $res['reason'] = "表单「{$formCode}」绑定本体「{$cat}」：cat_field 有 {$anyOnt} 个字段，"
                    . "但 ont_type「{$ont}」下为 0 ⇒ 口径不匹配（改 ont_type 即可通，非真无字段）";
            } else {
                $res['status'] = self::NO_FIELDS;
                $res['reason'] = "表单「{$formCode}」绑定本体「{$cat}」：cat_field 中该本体**一个字段都没有**"
                    . ($parentFields > 0 ? "（父节点「{$parentCode}」有 {$parentFields} 个字段，须向上回溯或补挂字段）" : '（连父节点也没有字段 ⇒ 本体侧未定义）');
            }
            $res['label'] = self::label($res);
            self::channel($res['reason'] . ' ⇒ 该表单不可渲染为空壳，将显式显示「' . $res['label'] . '」');
        } catch (Throwable $e) {
            // 判定故障 ⇒ fail-closed（宁可不渲染，也不给一个"看起来能填"的空壳）
            $res['status'] = self::ERROR;
            $res['reason'] = '字段定义不可读（按不可展开处理）：' . $e->getMessage();
            $res['label'] = self::label($res);
            try { self::channel($res['reason']); } catch (Throwable $e2) {}
        }
        return $res;
    }

    /**
     * 批量巡检：一次扫出全部"不可展开"的本体绑定表单（供巡检脚本/文档一键复跑）。
     * @return array{ok:bool,scanned:int,blocked:array,error:string}
     */
    public static function audit(\PDO $pdo): array
    {
        $out = ['ok' => false, 'scanned' => 0, 'blocked' => [], 'error' => ''];
        try {
            $rows = $pdo->query("SELECT code FROM form_defs WHERE category_code IS NOT NULL AND category_code<>'' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $code) {
                $out['scanned']++;
                $r = self::checkForm($pdo, (string) $code);
                if ($r['status'] === self::NO_FIELDS || $r['status'] === self::ONT_MISMATCH || $r['status'] === self::ERROR) {
                    $out['blocked'][] = [
                        'form_code' => $r['form_code'], 'status' => $r['status'],
                        'category_code' => $r['category_code'], 'ont_type' => $r['ont_type'],
                        'declared_fields' => $r['declared_fields'], 'parent_fallback' => $r['parent_fallback'],
                        'reason' => $r['reason'],
                    ];
                }
            }
            $out['ok'] = true;
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
        }
        return $out;
    }
}
