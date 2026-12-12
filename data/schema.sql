-- 鲜锋 · 企业工作台（Portal）schema + 模块注册表种子
CREATE TABLE IF NOT EXISTS portal_users (
  id       INTEGER PRIMARY KEY AUTOINCREMENT,
  username VARCHAR(40) NOT NULL UNIQUE,
  password VARCHAR(64) NOT NULL,
  role     VARCHAR(20) DEFAULT 'user',
  display  VARCHAR(40) DEFAULT '',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS portal_apps (
  id       INTEGER PRIMARY KEY AUTOINCREMENT,
  code     VARCHAR(12) NOT NULL UNIQUE,     -- 命令代号（RCP/MAT…）
  name     VARCHAR(40) NOT NULL,
  icon     VARCHAR(8) DEFAULT '📦',          -- emoji 图标
  url      VARCHAR(200) NOT NULL,           -- 引擎 URL（iframe src）
  engine   VARCHAR(10) DEFAULT 'zhiwei',       -- plm(8082) / ontology(8083)
  category VARCHAR(12) DEFAULT '研发',       -- 研发/经营/系统
  roles    VARCHAR(100) DEFAULT 'admin',    -- 可见角色（逗号分隔，* = 全部）
  sort     INT DEFAULT 0,
  hotkey   VARCHAR(12) DEFAULT ''           -- 关键功能代号（RCP01 浏览…）
);

INSERT OR IGNORE INTO portal_users (username, password, role, display) VALUES
('admin', '0192023a7bbd73250516f069df18b500', 'admin', '系统管理员'),
('zhang', 'e10adc3949ba59abbe56e057f20f883e', 'developer', '张研发'),
('li',    'e10adc3949ba59abbe56e057f20f883e', 'purchase', '李采购'),
('wang',  'e10adc3949ba59abbe56e057f20f883e', 'quality', '王质检'),
('chen',  'e10adc3949ba59abbe56e057f20f883e', 'sales', '陈销售');

-- 研发域（智味 @8082）
INSERT OR IGNORE INTO portal_apps (code, name, icon, url, engine, category, roles, sort, hotkey) VALUES
('RCP', '配方台账', '📒', 'http://127.0.0.1:8082/recipes', 'zhiwei', '研发', 'admin,developer,quality', 1, 'RCP01'),
('RCPN', '新建配方', '✏️', 'http://127.0.0.1:8082/recipes/create', 'zhiwei', '研发', 'admin,developer', 2, 'RCP02'),
('AID', 'AI 配方草案', '✨', 'http://127.0.0.1:8082/recipes/ai-draft', 'zhiwei', '研发', 'admin,developer', 3, 'RCP03'),
('CMP', '配方对比', '⇄', 'http://127.0.0.1:8082/recipes/compare', 'zhiwei', '研发', 'admin,developer,quality', 4, 'RCP04'),
('MAT', '原料库', '🧂', 'http://127.0.0.1:8082/materials', 'zhiwei', '研发', 'admin,developer,quality', 5, 'MAT01'),
('BAT', '批次追溯', '🔗', 'http://127.0.0.1:8082/batches', 'zhiwei', '研发', 'admin,developer,quality', 6, 'BAT01'),
('RPT', '报表中心', '📊', 'http://127.0.0.1:8082/reports', 'zhiwei', '研发', 'admin,developer', 7, 'RPT01'),
('EXP', '实验台', '🧪', 'http://127.0.0.1:8082/admin/experiments', 'zhiwei', '研发', 'admin,developer', 8, 'EXP01'),
('SUG', '建议器', '🤖', 'http://127.0.0.1:8082/admin/suggestions', 'zhiwei', '研发', 'admin,developer', 9, 'SUG01'),
('BRA', '大脑状态', '🧠', 'http://127.0.0.1:8082/brain/status', 'zhiwei', '研发', 'admin,developer', 10, 'BRA01'),
('MAI', '邮件中心', '📮', 'http://127.0.0.1:8082/emails', 'zhiwei', '研发', 'admin,developer', 11, 'MAI01'),
('AIC', 'AI 配置', '🔌', 'http://127.0.0.1:8082/ai/settings', 'zhiwei', '系统', 'admin,developer', 12, 'AIC01'),
('ADM', '控制台', '🛠', 'http://127.0.0.1:8082/admin', 'zhiwei', '系统', 'admin', 13, 'ADM01');

-- 经营域（策元 @8083）
INSERT OR IGNORE INTO portal_apps (code, name, icon, url, engine, category, roles, sort, hotkey) VALUES
('PLN', '计划中枢', '📐', 'http://127.0.0.1:8083/planning-dashboard', 'ceyuan', '经营', 'admin,developer,purchase,sales', 20, 'PLN01'),
('PUR', '采购申请', '🛒', 'http://127.0.0.1:8083/purchase-requests', 'ceyuan', '经营', 'admin,purchase', 21, 'PR01'),
('PURN', '新建采购申请', '🧾', 'http://127.0.0.1:8083/purchase-requests/create', 'ceyuan', '经营', 'admin,purchase', 22, 'PR02'),
('PO', '采购订单', '📦', 'http://127.0.0.1:8083/purchase-orders', 'ceyuan', '经营', 'admin,purchase', 23, 'PO01'),
('WO', '生产工单', '🏭', 'http://127.0.0.1:8083/work-orders', 'ceyuan', '经营', 'admin,developer,purchase', 24, 'WO01'),
('INV', '库存台账', '📦', 'http://127.0.0.1:8083/inventory', 'ceyuan', '经营', 'admin,purchase,quality', 25, 'INV01'),
('SAL', '销售发货', '🚚', 'http://127.0.0.1:8083/sales', 'ceyuan', '经营', 'admin,sales', 26, 'SO01'),
('REL', '配方发布', '📤', 'http://127.0.0.1:8083/plm-releases', 'ceyuan', '经营', 'admin,developer', 27, 'REL01'),
('INT', '集成中枢', '🔌', 'http://127.0.0.1:8083/integration', 'ceyuan', '系统', 'admin', 28, 'INT01'),
('SEC', '安全中心', '🛡', 'http://127.0.0.1:8083/security', 'ceyuan', '系统', 'admin', 29, 'SEC01');

-- ═══════════════════════════════════════════════════════════════════════
-- 调度执行域 sched_*（2026-12-09 · P1）
-- ⚠ 命名区分：task_* 是【业务任务域】（工单流转 TaskService），
--   sched_* 是【调度执行域】（定时执行）。两者不可混用。
-- 口径：时间列 TEXT（与 PG 既有约定一致）；id AUTOINCREMENT（Dialect → BIGSERIAL）。
-- ═══════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS sched_def (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    code            TEXT NOT NULL UNIQUE,
    title           TEXT NOT NULL DEFAULT '',
    handler         TEXT NOT NULL,
    params_json     TEXT NOT NULL DEFAULT '{}',
    schedule_kind   TEXT NOT NULL DEFAULT 'interval',
    schedule_spec   TEXT NOT NULL DEFAULT '{}',
    next_run_at     TEXT,
    timeout_sec     INTEGER NOT NULL DEFAULT 300,
    max_attempts    INTEGER NOT NULL DEFAULT 3,
    retry_delay_sec INTEGER NOT NULL DEFAULT 60,
    concurrency     TEXT NOT NULL DEFAULT 'forbid',
    enabled         INTEGER NOT NULL DEFAULT 1,
    last_run_at     TEXT,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_sched_def_due ON sched_def(enabled, next_run_at);

CREATE TABLE IF NOT EXISTS sched_run (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    def_id       INTEGER NOT NULL,
    code         TEXT NOT NULL,
    scheduled_at TEXT NOT NULL,
    attempt      INTEGER NOT NULL DEFAULT 1,
    status       TEXT NOT NULL DEFAULT 'queued',
    worker       TEXT NOT NULL DEFAULT '',
    lease_until  TEXT,
    heartbeat_at TEXT,
    started_at   TEXT,
    finished_at  TEXT,
    exit_code    INTEGER,
    duration_ms  INTEGER NOT NULL DEFAULT 0,
    output_path  TEXT NOT NULL DEFAULT '',
    error        TEXT NOT NULL DEFAULT '',
    created_at   TEXT NOT NULL,
    UNIQUE (def_id, scheduled_at, attempt)
);
CREATE INDEX IF NOT EXISTS idx_sched_run_status ON sched_run(status, created_at);
CREATE INDEX IF NOT EXISTS idx_sched_run_def ON sched_run(def_id, created_at);

CREATE TABLE IF NOT EXISTS sched_log (
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    run_id   INTEGER NOT NULL,
    level    TEXT NOT NULL DEFAULT 'info',
    ts       TEXT NOT NULL,
    message  TEXT NOT NULL,
    ctx_json TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_sched_log_run ON sched_log(run_id, id);

CREATE TABLE IF NOT EXISTS sched_alert (
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    run_id   INTEGER NOT NULL DEFAULT 0,
    code     TEXT NOT NULL DEFAULT '',
    kind     TEXT NOT NULL,
    channel  TEXT NOT NULL DEFAULT '',
    sent_at  TEXT,
    result   TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_sched_alert_code ON sched_alert(code, id);
