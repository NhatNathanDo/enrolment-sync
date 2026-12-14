<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

final class SchemaManager
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                id BIGSERIAL PRIMARY KEY,
                email TEXT NOT NULL,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                course_code TEXT NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at TIMESTAMPTZ NOT NULL,
                notes TEXT NOT NULL DEFAULT '',
                row_hash TEXT NOT NULL DEFAULT '',
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                CONSTRAINT enrolments_email_course_unique UNIQUE (email, course_code),
                CONSTRAINT enrolments_ends_not_before_start CHECK (ends_at >= starts_at)
            )
        SQL);

        // Idempotent migration for databases created before row_hash was added.
        $this->pdo->exec(<<<'SQL'
            ALTER TABLE enrolments
            ADD COLUMN IF NOT EXISTS row_hash TEXT NOT NULL DEFAULT ''
        SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_enrolments_course_code
            ON enrolments (course_code)
        SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_enrolments_status
            ON enrolments (status)
        SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS import_runs (
                id BIGSERIAL PRIMARY KEY,
                filename TEXT NOT NULL,
                file_hash TEXT NOT NULL,
                total_rows INTEGER NOT NULL DEFAULT 0,
                created_count INTEGER NOT NULL DEFAULT 0,
                updated_count INTEGER NOT NULL DEFAULT 0,
                unchanged_count INTEGER NOT NULL DEFAULT 0,
                skipped_count INTEGER NOT NULL DEFAULT 0,
                conflict_count INTEGER NOT NULL DEFAULT 0,
                imported_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
        SQL);

        // UNLOGGED preview cache avoids WAL overhead and lets the Web UI filter/paginate
        // large imports in milliseconds without re-parsing the CSV on every request.
        $this->pdo->exec(<<<'SQL'
            CREATE UNLOGGED TABLE IF NOT EXISTS import_preview_rows (
                upload_id TEXT NOT NULL,
                line INTEGER NOT NULL,
                action TEXT NOT NULL,
                reason TEXT NOT NULL,
                detail TEXT,
                email TEXT,
                first_name TEXT,
                last_name TEXT,
                course_code TEXT,
                role TEXT,
                starts_at TIMESTAMPTZ,
                ends_at TIMESTAMPTZ,
                status TEXT,
                source_updated_at TIMESTAMPTZ,
                notes TEXT,
                raw_json JSONB,
                existing_snapshot JSONB,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                PRIMARY KEY (upload_id, line)
            )
        SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_preview_rows_filter
            ON import_preview_rows (upload_id, action, reason, line)
        SQL);
    }
}
