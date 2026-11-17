<?php
/**
 * AlertLoopService —— 灵萃最小闭环服务（T16 → G2/T16-UI，2026-10-27）
 * ------------------------------------------------------------------
 * 四步：① 采（读智味预警）② 决策（规则型 + 备选/否决理由）③ 人确认 ④ 回填（真 HTTP 到智味）
 * 纪律：
 *   · 决策轨迹只写**策元 decision_trace**（G2 单轨，唯一真源）；
 *   · 回填只走**智味 API**（复用 lib_login 取会话），不直改对侧库；
 *   · **人未确认不回填**（confirm 才 writeback），AI 不替人拍板；
 *   · 幂等：同一 alert 已有 pending 轨迹则复用，不重复建。
 */
if (class_exists('AlertLoopService', false)) { return; }

class AlertLoopService
{
    /* 2026-11-12：拆分部署下策元本机已无 zhiwei.db，且智味线上真源为 pgsql。
       ZW_DB 仅在 mode=local 单机回退时使用；split 模式一律经 CrossSso 签名
       调用智味 /api/alert-loop/open-alerts 与 /api/alert-loop/alerts 只读端点。 */
    const ZW_DB   = 'D:/wnmp/WWW/zhiwei/data/zhiwei.db';

    /** 拆分部署：对端基址由系统外 cross-sso.ini 注入（可回退单机） */
    private static function zwBase(): string
    {
        require_once __DIR__ . '/CrossSso.php';
        return CrossSso::base('zhiwei');
    }

    public static function pdo(): PDO
    {
        return Database::pdo();
    }

    /** ① 读智味未处置预警（只读）
     *  2026-11-12 拆分部署：不再直读本机 zhiwei.db（该库在策元服务器上不存在，
     *  且智味线上真源已切到 pgsql）。split 模式经 CrossSso 签名调用智味只读端点
     *  /api/alert-loop/open-alerts；mode=local 时保留原单机直读，行为不变。 */
    public static function openAlerts(int $limit = 20): array
    {
        require_once __DIR__ . '/CrossSso.php';
        require_once __DIR__ . '/CrossSsoApi.php';
        if (CrossSsoApi::active('zhiwei')) {
            $r = CrossSsoApi::call('zhiwei', self::zwBase(), '/api/alert-loop/open-alerts',
                ['limit' => max(1, min(100, $limit))], null, 'GET',
                function_exists('currentUser') ? currentUser() : null, 10);
            $j = $r['json'];
            /* 对端不可达 / 验签失败：返回空列表，不冒充"没有预警"写进决策轨迹 */
            return (is_array($j) && !empty($j['ok']) && is_array($j['alerts'] ?? null))
                ? $j['alerts'] : [];
        }
        $zw = new PDO('sqlite:file:' . self::ZW_DB . '?mode=ro', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $st = $zw->prepare("SELECT id,level,status,title,ref_type,ref_name,created_at FROM quality_alert
                            WHERE status='open' AND deleted_at IS NULL
                            ORDER BY CASE level WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END, created_at DESC
                            LIMIT ?");
        $st->execute([$limit]);
        return $st->fetchAll();
    }

    /** ② 生成决策草案（规则型；幂等：已有 pending 则返回旧 id） */
    public static function decide(array $alert, string $actor = 'ai:draft'): array
    {
        $pdo = self::pdo();
        $st = $pdo->prepare("SELECT id FROM decision_trace WHERE subject_type='quality_alert' AND subject_id=? AND COALESCE(outcome_metric,'')='' ORDER BY id DESC LIMIT 1");
        $st->execute([(int)$alert['id']]);
        $exist = $st->fetchColumn();
        if ($exist) return ['ok' => true, 'id' => (int)$exist, 'reused' => true];

        if ($alert['level'] === 'high') {
            $options = ['升级并通知质量负责人（限期整改）', '转供应商评审/暂停采购', '仅记录观察'];
            $chosen = $options[0];
            $reject = 'high 级 + 连续批次不合格 ⇒ 观察档不足以止损（否决第 3 项）；转供应商评审属后续动作，先执行升级通知。';
        } elseif ($alert['level'] === 'medium') {
            $options = ['责任人确认并限期复核', '升级为 high', '仅记录观察'];
            $chosen = $options[0];
            $reject = 'medium 级先由责任人确认（成本最低且可追溯）；48h 未处置再升级（否决第 3 项）。';
        } else {
            $options = ['记录观察', '转责任人确认'];
            $chosen = $options[0];
            $reject = 'low 级不占用审批带宽。';
        }
        $ins = $pdo->prepare("INSERT INTO decision_trace (subject_type,subject_id,intent_id,options_json,chosen,rejected_reason,rules_applied,decided_by,outcome,outcome_metric,outcome_at,created_at,derived_from)
                              VALUES ('quality_alert',?,0,?,?,?,?,?,'','',NULL,?,'[]')");
        $ins->execute([
            (int)$alert['id'], json_encode($options, JSON_UNESCAPED_UNICODE), $chosen, $reject,
            'rule:quality_alert.level→处置档位', $actor, date('Y-m-d H:i:s'),
        ]);
        return ['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'reused' => false,
                'chosen' => $chosen, 'options' => $options, 'rejected_reason' => $reject];
    }

    /** ③+④ 人确认 → 回填智味 → 写回轨迹 */
    public static function confirm(int $traceId, string $operator, ?string $choice = null): array
    {
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT * FROM decision_trace WHERE id=?');
        $st->execute([$traceId]);
        $tr = $st->fetch(PDO::FETCH_ASSOC);
        if (!$tr) return ['ok' => false, 'error' => '轨迹不存在'];
        if ((string)$tr['subject_type'] !== 'quality_alert') return ['ok' => false, 'error' => '非预警轨迹，拒绝对此回填'];
        $om = trim((string)$tr['outcome_metric']);
        if ($om === 'acked') return ['ok' => false, 'error' => '该轨迹已处置（幂等拒绝）'];
        // ack_failed.* 允许重试：回填失败不能把人锁死（2026-10-27 实测踩到）

        $alertId = (int)$tr['subject_id'];
        $chosen  = $choice !== null && $choice !== '' ? $choice : (string)$tr['chosen'];
        $now     = date('Y-m-d H:i:s');

        // 人确认（先落，后回填；回填失败也留得住"人已确认"这件事）
        $pdo->prepare('UPDATE decision_trace SET decided_by=?, chosen=?, outcome=?, outcome_at=? WHERE id=?')
            ->execute([$operator, $chosen, '人工确认：' . $chosen, $now, $traceId]);

        // 回填：只调智味 API
        $resp = self::callZw('POST', '/api/inspect/risk', ['act' => 'ack', 'id' => $alertId]);
        $ok = (bool)($resp['json']['ok'] ?? false);
        $pdo->prepare('UPDATE decision_trace SET outcome_metric=?, outcome_at=? WHERE id=?')
            ->execute([$ok ? 'acked' : 'ack_failed:' . mb_substr((string)($resp['body'] ?? ''), 0, 60), $now, $traceId]);

        return ['ok' => $ok, 'trace_id' => $traceId, 'alert_id' => $alertId,
                'http' => $resp['code'] ?? 0, 'response' => $resp['json'] ?? null,
                'status' => $ok ? 'acked' : 'ack_failed'];
    }

    /* 2026-11-11 拆分部署：删除「模拟账号登录 + PHPSESSID」链路。
       原实现把 admin/admin123 硬编码在代码中，且依赖验证码 / 设备指纹，
       跨服务器既不可靠也不安全；改为统一走 CrossSso 签名通道
       （互信关闭时由 CrossSsoApi 回退原回环 + EngineAuth 签名，行为不变）。 */
    private static function callZw(string $method, string $path, array $body = []): array
    {
        require_once __DIR__ . '/CrossSso.php';
        require_once __DIR__ . '/CrossSsoApi.php';
        $m = strtoupper($method);
        $payload = $m === 'GET' ? null : json_encode($body, JSON_UNESCAPED_UNICODE);
        $r = CrossSsoApi::call('zhiwei', self::zwBase(), $path, [], $payload, $m,
            function_exists('currentUser') ? currentUser() : null, 10);
        return ['code' => $r['status'], 'body' => $r['body'], 'json' => $r['json']];
    }

    /** 待确认清单（页面用）：未处置的预警轨迹 + 对应预警 */
    public static function pending(): array
    {
        $pdo = self::pdo();
        $rows = $pdo->query("SELECT id,subject_id,chosen,options_json,rejected_reason,decided_by,created_at
                             FROM decision_trace WHERE subject_type='quality_alert' AND COALESCE(outcome_metric,'')=''
                             ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        $alerts = [];
        /* 2026-11-12 拆分部署：预警摘要同样改走智味签名只读端点 /api/alert-loop/alerts */
        require_once __DIR__ . '/CrossSso.php';
        require_once __DIR__ . '/CrossSsoApi.php';
        if (CrossSsoApi::active('zhiwei')) {
            $r = CrossSsoApi::call('zhiwei', self::zwBase(), '/api/alert-loop/alerts',
                [], null, 'GET', function_exists('currentUser') ? currentUser() : null, 10);
            $j = $r['json'];
            if (is_array($j) && !empty($j['ok']) && is_array($j['alerts'] ?? null)) {
                foreach ($j['alerts'] as $k => $a) {
                    if (is_array($a)) { $alerts[(int) ($a['id'] ?? $k)] = $a; }
                }
            }
        } else {
            try {
                $zw = new PDO('sqlite:file:' . self::ZW_DB . '?mode=ro', null, null,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
                foreach ($zw->query("SELECT id,level,title,status FROM quality_alert") as $a) $alerts[(int)$a['id']] = $a;
            } catch (Throwable $e) {}
        }
        foreach ($rows as &$r) $r['alert'] = $alerts[(int)$r['subject_id']] ?? null;
        unset($r);
        return $rows;
    }
}
