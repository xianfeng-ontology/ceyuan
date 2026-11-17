<?php
/* ============================================================
 * AutoException · 统一异常推送人工中枢（P0-6 B · 2026-10-17 · 基如山位）
 * 老路文章口径："全自动执行 + 异常事件自动推送人工复核——无人值守，仅异常介入"
 * 各散装自动执行点（预警/核验/校验/作业链）统一调 raise() 递异常：
 *   agent_tasks(kind=exception) + assistant 待办 + EventBus + operation_log
 * 防重：同 source+entity+bizId 未处理（status=exception）不重复推。
 * ============================================================ */
if (class_exists('AutoException', false)) { return; }

class AutoException
{
    /**
     * 推送一条异常给人工复核
     * @param string $source  来源标识（如 'flow_agent' | 'quality_alert' | 'orchestrate' | 'pipeline:<名>'）
     * @param string $entity  业务实体（如 'flow_instances' | 'purchase_order'）
     * @param int    $bizId   业务记录 id（0=无绑定）
     * @param string $level   red | yellow（red=阻塞类，yellow=提示类）
     * @param string $title   异常标题（人待办里显示）
     * @param string $detail  异常详情（证据/疑点/建议，禁臆造）
     * @param string $user    触发者（机器名或用户名）
     * @return array ['ok'=>bool, 'id'=>int, 'duplicated'=>bool]
     */
    public static function raise(string $source, string $entity, int $bizId, string $level, string $title, string $detail, string $user = 'system'): array
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $level = $level === 'red' ? 'red' : 'yellow';

        /* 防重：同源同对象未处理的异常只推一次（⚠️ query_text 尾部带 level，防重键按 summary+前缀匹配——LIKE 前缀而非全等） */
        $st = $pdo->prepare("SELECT COUNT(*) FROM agent_tasks WHERE status='exception' AND summary=? AND query_text LIKE ?");
        $st->execute(["[{$source}] {$title}", "source={$source};entity={$entity};bizId={$bizId};%"]);
        if ((int) $st->fetchColumn() > 0) {
            return ['ok' => true, 'id' => 0, 'duplicated' => true];
        }

        $pdo->prepare("INSERT INTO agent_tasks (summary,query_text,cards_json,status,created_by,created_at) VALUES (?,?,?,?,?,?)")
            ->execute([
                "[{$source}] {$title}",
                "source={$source};entity={$entity};bizId={$bizId};level={$level}",
                json_encode(['entity' => $entity, 'biz_id' => $bizId, 'level' => $level, 'detail' => mb_substr($detail, 0, 1000)], JSON_UNESCAPED_UNICODE),
                'exception', $user, $now,
            ]);
        $tid = (int) $pdo->lastInsertId();

        /* 人工待办（复用既有 assistant/action 待办设施——禁静默，#1276 家族） */
        try {
            require_once __DIR__ . '/EventBus.php';
            EventBus::publish('auto.exception', 'agent_tasks', $tid, ['source' => $source, 'entity' => $entity, 'biz_id' => $bizId, 'level' => $level, 'title' => $title], $user, 'user');
        } catch (Throwable $e) { /* 留痕可丢，异常记录不可丢 */ }
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('insert', 'agent_tasks', $tid, "自动作业异常推送（{$level}）[{$source}] {$title}", ['module' => 'auto:exception']);
        } catch (Throwable $e) {}
        /* 2026-10-24：禁止带同一会话 Cookie 自回调 /api/assistant/action。
           自请求会与当前流程请求争 PHPSESSID/SQLite 写锁，导致 flow_logs 写入 database is locked。
           agent_tasks 已落库，EventBus 已在上面统一发布异常待办。 */

        return ['ok' => true, 'id' => $tid, 'duplicated' => false];
    }

    /** 处理完成（人工复核后关闭）：exception → done */
    public static function resolve(int $taskId, string $user, string $note = ''): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT status FROM agent_tasks WHERE id=?'); $st->execute([$taskId]);
        if ($st->fetchColumn() !== 'exception') { return ['ok' => false, 'error' => '该异常不存在或已处理']; }
        $pdo->prepare("UPDATE agent_tasks SET status='done', result_json=?, finished_at=? WHERE id=?")
            ->execute([json_encode(['resolved_by' => $user, 'note' => mb_substr($note, 0, 300)], JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $taskId]);
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('update', 'agent_tasks', $taskId, "异常复核关闭 by {$user}" . ($note !== '' ? '：' . mb_substr($note, 0, 100) : ''), ['module' => 'auto:exception']);
        } catch (Throwable $e) {}
        return ['ok' => true];
    }
}
