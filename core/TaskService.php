<?php
/**
 * TaskService —— 任务域（P0 第一刀，2026-11-06）
 * ============================================================================
 * 产品架构 v1 §3.3/§4/§6 的落地实现。三条铁律在此强制：
 *   T1 权威在服务端：所有状态落库，客户端只读/只提交意图
 *   T2 工作单位唯一：单据、报表、文件都挂在 task_id 上（task_artifact）
 *   T3 幂等：每个写请求带 idem_key；重复提交返回**首次结果**，不重复执行
 *
 * 状态机（唯一权威）：
 *   open → doing → wait_confirm → done
 *          └ fail → failed → (retry) doing
 *   任意非终态 → cancelled
 */
require_once __DIR__ . '/Database.php';

final class TaskService
{
    public const STATUSES = ['open', 'doing', 'wait_confirm', 'done', 'failed', 'cancelled'];
    /** 允许的迁移（from => [to,...]） */
    private const TRANSITIONS = [
        'open'         => ['doing', 'wait_confirm', 'cancelled'],
        'doing'        => ['wait_confirm', 'done', 'failed', 'cancelled'],
        'wait_confirm' => ['done', 'doing', 'failed', 'cancelled'],
        'failed'       => ['doing', 'cancelled'],
        'done'         => [],
        'cancelled'    => [],
    ];

    private static function pdo(): PDO { return Database::pdo(); }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** 幂等包裹：若 key 已有 done 结果 ⇒ 直接返回旧结果 */
    private static function withIdem(string $key, string $op, array $payload, callable $fn): array
    {
        $key = trim($key);
        if ($key === '') return $fn();                       // 无 key 不做幂等（兼容期）
        $pdo = self::pdo();
        $sha = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
        $st = $pdo->prepare('SELECT state, result_json, payload_sha FROM task_idem WHERE key=?');
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if ($row['state'] === 'done') {
                $old = json_decode((string)$row['result_json'], true);
                return is_array($old) ? ($old + ['deduped' => true]) : ['ok' => true, 'deduped' => true];
            }
            return ['ok' => false, 'error' => '同一幂等键正在处理中，请稍后重试', 'code' => 'IDEM_INFLIGHT'];
        }
        $pdo->prepare('INSERT INTO task_idem (key,op,payload_sha,state,created_at) VALUES (?,?,?,?,?)')
            ->execute([$key, $op, $sha, 'inflight', date('Y-m-d H:i:s')]);
        try {
            $res = $fn();
        } catch (Throwable $e) {
            $pdo->prepare("UPDATE task_idem SET state='failed' WHERE key=?")->execute([$key]);
            return ['ok' => false, 'error' => '执行失败：' . $e->getMessage()];
        }
        $pdo->prepare("UPDATE task_idem SET state='done', result_json=? WHERE key=?")
            ->execute([json_encode($res, JSON_UNESCAPED_UNICODE), $key]);
        return $res;
    }

    /* ---------------- 建任务 ---------------- */
    public static function create(array $d, string $actor = ''): array
    {
        $title = trim((string)($d['title'] ?? ''));
        $kind  = trim((string)($d['kind'] ?? ''));
        if ($title === '' || $kind === '') return ['ok' => false, 'error' => 'kind 与 title 必填'];
        $idem = (string)($d['idem_key'] ?? '');
        return self::withIdem($idem, 'task.create', $d, function () use ($d, $title, $kind, $actor) {
            $pdo = self::pdo();
            $id = self::uuid();
            $now = date('Y-m-d H:i:s');
            $pdo->prepare('INSERT INTO task (task_id,kind,title,biz_type,biz_id,biz_no,status,owner,origin_msg,trace_id,sla_due_at,created_by,created_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $kind, $title,
                    (string)($d['biz_type'] ?? ''), (int)($d['biz_id'] ?? 0), (string)($d['biz_no'] ?? ''),
                    'open', (string)($d['owner'] ?? ''), (string)($d['origin_msg'] ?? ''),
                    (string)($d['trace_id'] ?? ''), (string)($d['sla_due_at'] ?? ''),
                    $actor, $now]);
            return ['ok' => true, 'task_id' => $id, 'status' => 'open'];
        });
    }

    /* ---------------- 状态迁移 ---------------- */
    public static function transition(string $taskId, string $to, string $actor = '', string $idem = ''): array
    {
        if (!in_array($to, self::STATUSES, true)) return ['ok' => false, 'error' => '未知状态：' . $to];
        return self::withIdem($idem, 'task.transition', [$taskId, $to, $actor], function () use ($taskId, $to, $actor) {
            $pdo = self::pdo();
            $st = $pdo->prepare('SELECT * FROM task WHERE task_id=?');
            $st->execute([$taskId]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t) return ['ok' => false, 'error' => '任务不存在'];
            $from = (string)$t['status'];
            if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                return ['ok' => false, 'error' => "非法迁移：{$from} → {$to}", 'code' => 'BAD_TRANSITION'];
            }
            $now = date('Y-m-d H:i:s');
            $closed = in_array($to, ['done', 'cancelled'], true) ? $now : null;
            $pdo->prepare('UPDATE task SET status=?, closed_at=COALESCE(?, closed_at) WHERE task_id=?')
                ->execute([$to, $closed, $taskId]);
            self::audit($taskId, $actor, 'transition', "{$from}→{$to}");
            return ['ok' => true, 'task_id' => $taskId, 'from' => $from, 'to' => $to];
        });
    }

    /* ---------------- 人工确认（=飞轮标注入口） ---------------- */
    public static function confirm(array $d, string $actor = ''): array
    {
        $taskId = (string)($d['task_id'] ?? '');
        $decision = (string)($d['decision'] ?? '');
        if ($taskId === '' || !in_array($decision, ['accept', 'edit', 'reject'], true)) {
            return ['ok' => false, 'error' => 'task_id 必填，decision ∈ accept|edit|reject'];
        }
        $idem = (string)($d['idem_key'] ?? '');
        return self::withIdem($idem, 'task.confirm', $d, function () use ($d, $taskId, $decision, $actor) {
            $pdo = self::pdo();
            $st = $pdo->prepare('SELECT status FROM task WHERE task_id=?');
            $st->execute([$taskId]);
            $status = $st->fetchColumn();
            if ($status === false) return ['ok' => false, 'error' => '任务不存在'];
            if (!in_array((string)$status, ['wait_confirm', 'doing'], true)) {
                return ['ok' => false, 'error' => '当前状态不可确认：' . $status, 'code' => 'BAD_STATE'];
            }
            $now = date('Y-m-d H:i:s');
            $diff = $d['diff'] ?? null;
            $pdo->prepare('INSERT INTO task_confirm (task_id,user_name,decision,diff_json,comment,ts) VALUES (?,?,?,?,?,?)')
                ->execute([$taskId, $actor, $decision,
                    $diff === null ? null : json_encode($diff, JSON_UNESCAPED_UNICODE),
                    (string)($d['comment'] ?? ''), $now]);
            $to = $decision === 'reject' ? 'cancelled' : 'done';
            $pdo->prepare('UPDATE task SET status=?, closed_at=? WHERE task_id=?')->execute([$to, $now, $taskId]);
            self::audit($taskId, $actor, 'confirm', $decision);
            return ['ok' => true, 'task_id' => $taskId, 'decision' => $decision, 'to' => $to];
        });
    }

    /* ---------------- 挂产物 ---------------- */
    public static function attach(array $d, string $actor = ''): array
    {
        $taskId = (string)($d['task_id'] ?? '');
        $ref = trim((string)($d['ref'] ?? ''));
        $kind = trim((string)($d['kind'] ?? 'file'));
        if ($taskId === '' || $ref === '') return ['ok' => false, 'error' => 'task_id 与 ref 必填'];
        return self::withIdem((string)($d['idem_key'] ?? ''), 'task.attach', $d, function () use ($taskId, $ref, $kind, $actor) {
            $pdo = self::pdo();
            $st = $pdo->prepare('SELECT task_id FROM task WHERE task_id=?');
            $st->execute([$taskId]);
            if (!$st->fetchColumn()) return ['ok' => false, 'error' => '任务不存在'];
            $aid = self::uuid();
            $pdo->prepare('INSERT INTO task_artifact (artifact_id,task_id,kind,ref,sha256,created_by,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$aid, $taskId, $kind, $ref, (string)($d['sha256'] ?? ''), $actor, date('Y-m-d H:i:s')]);
            return ['ok' => true, 'artifact_id' => $aid, 'task_id' => $taskId];
        });
    }

    /* ---------------- 查询 ---------------- */
    public static function mine(string $owner, string $status = '', int $limit = 50): array
    {
        $pdo = self::pdo();
        $sql = 'SELECT * FROM task WHERE owner=?';
        $p = [$owner];
        if ($status !== '') { $sql .= ' AND status=?'; $p[] = $status; }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . max(1, min(200, $limit));
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 详情：任务 + 产物 + 确认（D3 的反查路径） */
    public static function detail(string $taskId): ?array
    {
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT * FROM task WHERE task_id=?');
        $st->execute([$taskId]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) return null;
        $a = $pdo->prepare('SELECT * FROM task_artifact WHERE task_id=? ORDER BY created_at');
        $a->execute([$taskId]);
        $c = $pdo->prepare('SELECT * FROM task_confirm WHERE task_id=? ORDER BY id');
        $c->execute([$taskId]);
        $m = $pdo->prepare('SELECT * FROM msg_ref WHERE ref_kind=? AND ref_id=?');
        $m->execute(['task', $taskId]);
        return ['task' => $t, 'artifacts' => $a->fetchAll(PDO::FETCH_ASSOC),
                'confirms' => $c->fetchAll(PDO::FETCH_ASSOC), 'messages' => $m->fetchAll(PDO::FETCH_ASSOC)];
    }

    private static function audit(string $taskId, string $actor, string $action, string $detail): void
    {
        try {
            self::pdo()->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$actor, 'task_' . $action, 'task', 'task', 0, mb_substr("{$taskId} {$detail}", 0, 200), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) { /* 审计失败不影响业务 */ }
    }
}
