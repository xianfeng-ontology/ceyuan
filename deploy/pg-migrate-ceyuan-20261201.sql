-- 策元 PostgreSQL 补表迁移（2026-12-01）
-- 用途：补齐 SQLite 有而 PG 缺失的 5 张表，供生产 80/443 切 pgsql 使用
-- 风格对齐现有 PG 库：id BIGSERIAL，时间字段 TEXT
-- 幂等：全部 CREATE TABLE IF NOT EXISTS

CREATE TABLE IF NOT EXISTS flow_auto_decision (
    id            BIGSERIAL PRIMARY KEY,
    instance_id   BIGINT NOT NULL,
    node_id       BIGINT NOT NULL,
    ai_level      TEXT NOT NULL,
    ai_advice     TEXT NOT NULL DEFAULT '',
    auto_approved INTEGER NOT NULL DEFAULT 0,
    ai_at         TEXT NOT NULL,
    human_action  TEXT NOT NULL DEFAULT '',
    human_by      TEXT NOT NULL DEFAULT '',
    agreement     INTEGER,
    human_at      TEXT,
    UNIQUE (instance_id, node_id)
);

CREATE TABLE IF NOT EXISTS kb_conflicts (
    id         BIGSERIAL PRIMARY KEY,
    subject    TEXT NOT NULL,
    kb_doc_a   BIGINT NOT NULL,
    chunk_a    INTEGER NOT NULL DEFAULT 0,
    value_a    TEXT NOT NULL,
    kb_doc_b   BIGINT NOT NULL,
    chunk_b    INTEGER NOT NULL DEFAULT 0,
    value_b    TEXT NOT NULL,
    note       TEXT NOT NULL DEFAULT '',
    status     TEXT NOT NULL DEFAULT 'open',
    decision   TEXT NOT NULL DEFAULT '',
    decided_by TEXT NOT NULL DEFAULT '',
    decided_at TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT to_char(CURRENT_TIMESTAMP, 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS kb_evidence (
    id          BIGSERIAL PRIMARY KEY,
    kb_doc_id   BIGINT NOT NULL,
    chunk_index INTEGER NOT NULL,
    entity      TEXT NOT NULL,
    canonical   TEXT NOT NULL,
    entity_type TEXT NOT NULL DEFAULT '',
    relation    TEXT NOT NULL DEFAULT 'mentions',
    target      TEXT NOT NULL DEFAULT '',
    quote       TEXT NOT NULL DEFAULT '',
    source_mode TEXT NOT NULL DEFAULT 'local',
    confidence  DOUBLE PRECISION NOT NULL DEFAULT 1.0,
    status      TEXT NOT NULL DEFAULT 'pending',
    decided_by  TEXT NOT NULL DEFAULT '',
    created_at  TEXT NOT NULL DEFAULT to_char(CURRENT_TIMESTAMP, 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS kb_index_checkpoint (
    kb_doc_id     BIGINT PRIMARY KEY,
    content_hash  TEXT NOT NULL DEFAULT '',
    vector_hash   TEXT NOT NULL DEFAULT '',
    vector_at     TEXT,
    vector_chunks INTEGER NOT NULL DEFAULT 0,
    evidence_hash TEXT NOT NULL DEFAULT '',
    evidence_at   TEXT,
    evidence_count INTEGER NOT NULL DEFAULT 0,
    updated_at    TEXT
);

CREATE TABLE IF NOT EXISTS onto_competency (
    id           BIGSERIAL PRIMARY KEY,
    code         VARCHAR(60) NOT NULL UNIQUE,
    question     TEXT NOT NULL,
    domain       VARCHAR(40) DEFAULT '',
    expect       TEXT DEFAULT '',
    owner        VARCHAR(40) DEFAULT '',
    status       VARCHAR(20) DEFAULT 'draft',
    pass_rate    DOUBLE PRECISION DEFAULT 0.0,
    runs         INTEGER DEFAULT 0,
    last_checked TEXT,
    created_at   TEXT DEFAULT to_char(CURRENT_TIMESTAMP, 'YYYY-MM-DD HH24:MI:SS'),
    updated_at   TEXT DEFAULT to_char(CURRENT_TIMESTAMP, 'YYYY-MM-DD HH24:MI:SS')
);
