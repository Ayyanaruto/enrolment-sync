CREATE TABLE IF NOT EXISTS people (
    id                 BIGSERIAL PRIMARY KEY,
    email              TEXT        NOT NULL UNIQUE,
    first_name         TEXT        NOT NULL,
    last_name          TEXT        NOT NULL,
    source_updated_at  TIMESTAMPTZ NOT NULL,
    created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at         TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS enrolments (
    id                 BIGSERIAL PRIMARY KEY,
    person_id          BIGINT      NOT NULL REFERENCES people(id) ON DELETE CASCADE,
    course_code        TEXT        NOT NULL,
    role               TEXT        NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at          TIMESTAMPTZ NOT NULL,
    ends_at            TIMESTAMPTZ NOT NULL,
    status             TEXT        NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at  TIMESTAMPTZ NOT NULL,
    created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (person_id, course_code),
    CHECK (ends_at >= starts_at)
);

CREATE TABLE IF NOT EXISTS imports (
    id           UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
    file_name    TEXT        NOT NULL,
    file_sha256  TEXT        NOT NULL,
    status       TEXT        NOT NULL DEFAULT 'previewed'
                             CHECK (status IN ('previewed', 'applied', 'failed')),
    counts       JSONB       NOT NULL DEFAULT '{}'::jsonb,
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    applied_at   TIMESTAMPTZ
);


CREATE TABLE IF NOT EXISTS import_rows (
    import_id          UUID    NOT NULL REFERENCES imports(id) ON DELETE CASCADE,
    line               INTEGER NOT NULL,         
    raw                JSONB   NOT NULL,         
    email              TEXT,
    first_name         TEXT,
    last_name          TEXT,
    course_code        TEXT,
    role               TEXT,
    starts_at          TIMESTAMPTZ,
    ends_at            TIMESTAMPTZ,
    status             TEXT,
    source_updated_at  TIMESTAMPTZ,
    action             TEXT,                   
    reason             TEXT,                      
    detail             JSONB,                     
    PRIMARY KEY (import_id, line)
);

CREATE INDEX IF NOT EXISTS import_rows_filter_idx
    ON import_rows (import_id, action, reason);

CREATE INDEX IF NOT EXISTS import_rows_key_idx
    ON import_rows (import_id, email, course_code);