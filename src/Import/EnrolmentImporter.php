<?php

declare(strict_types=1);

namespace App\Import;

use PDO;

final class EnrolmentImporter
{
    private const int ADVISORY_LOCK_KEY = 728391045;
    private const int INSERT_BATCH_SIZE = 500;
    private const int FETCH_BATCH_SIZE = 2000;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CsvFileReader $csvReader,
        private readonly RowValidator $validator,
    ) {
    }

    /**
     * Runs the import pipeline (Parse -> Validate -> Diff -> optional Apply).
     *
     * @param callable(array<string, mixed>): void|null $onRow Invoked in line order for matching rows.
     * @param array{
     *     action?: string|null,
     *     reason?: string|null,
     *     search?: string|null,
     *     limit?: int|null,
     *     offset?: int|null,
     *     only_rejects?: bool
     * }|null $filter Optional row filter for streaming callbacks (e.g. Web UI pagination or rejects.csv).
     */
    public function run(
        string $csvPath,
        bool $dryRun,
        ?callable $onRow = null,
        ?array $filter = null,
        bool $includeDetails = false,
        ?string $originalFilename = null,
        ?callable $onFilteredCount = null,
    ): ImportSummary {
        $opened = $this->csvReader->open($csvPath);
        $fileHash = hash_file('sha256', $csvPath) ?: '';
        $filename = $originalFilename ?? basename($csvPath);

        $this->pdo->beginTransaction();

        try {
            if (!$dryRun) {
                $stmt = $this->pdo->prepare('SELECT pg_advisory_xact_lock(:key)');
                $stmt->execute([':key' => self::ADVISORY_LOCK_KEY]);
            }

            $this->createStagingTable();
            $this->stageCsvRows($opened['rows'], $includeDetails);
            $this->classifyStagingRows($includeDetails);

            $summary = $this->computeSummary(!$dryRun);

            if ($onRow !== null || $onFilteredCount !== null) {
                $this->streamClassifiedRows($onRow, $filter, $includeDetails, $onFilteredCount);
            }

            if (!$dryRun) {
                $this->applyChanges($filename, $fileHash, $summary);
                $this->pdo->commit();
            } else {
                $this->pdo->rollBack();
            }

            return $summary;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function createStagingTable(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TEMP TABLE import_staging (
                line INTEGER PRIMARY KEY,
                is_valid BOOLEAN NOT NULL,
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
                action TEXT,
                reason TEXT,
                detail TEXT,
                raw_json JSONB,
                existing_snapshot JSONB
            ) ON COMMIT DROP
        SQL);
    }

    /**
     * @param iterable<array{line: int, malformed: bool, data: array<string, string>, raw: list<string>}> $rows
     */
    private function stageCsvRows(iterable $rows, bool $includeDetails): void
    {
        $batch = [];

        foreach ($rows as $entry) {
            $line = $entry['line'];
            $rawJson = $includeDetails
                ? json_encode($entry['data'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : null;

            if ($entry['malformed']) {
                $batch[] = [
                    $line,
                    false,
                    $entry['data']['email'] ?? null,
                    $entry['data']['first_name'] ?? null,
                    $entry['data']['last_name'] ?? null,
                    $entry['data']['course_code'] ?? null,
                    $entry['data']['role'] ?? null,
                    null,
                    null,
                    $entry['data']['status'] ?? null,
                    null,
                    $entry['data']['notes'] ?? null,
                    Action::Skip->value,
                    Reason::MalformedRow->value,
                    'Malformed CSV row: column count does not match header',
                    $rawJson,
                ];
            } else {
                $validation = $this->validator->validate($line, $entry['data']);

                if ($validation['valid']) {
                    $v = $validation['row'];
                    $batch[] = [
                        $v->line,
                        true,
                        $v->email,
                        $v->firstName,
                        $v->lastName,
                        $v->courseCode,
                        $v->role,
                        $v->startsAtUtc->format('Y-m-d H:i:s.u+00'),
                        $v->endsAtUtc->format('Y-m-d H:i:s.u+00'),
                        $v->status,
                        $v->sourceUpdatedAtUtc->format('Y-m-d H:i:s.u+00'),
                        $v->notes,
                        null,
                        null,
                        null,
                        $rawJson,
                    ];
                } else {
                    $batch[] = [
                        $line,
                        false,
                        $entry['data']['email'] ?? null,
                        $entry['data']['first_name'] ?? null,
                        $entry['data']['last_name'] ?? null,
                        $entry['data']['course_code'] ?? null,
                        $entry['data']['role'] ?? null,
                        null,
                        null,
                        $entry['data']['status'] ?? null,
                        null,
                        $entry['data']['notes'] ?? null,
                        Action::Skip->value,
                        $validation['reason']->value,
                        $validation['detail'],
                        $rawJson,
                    ];
                }
            }

            if (count($batch) >= self::INSERT_BATCH_SIZE) {
                $this->flushStagingBatch($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->flushStagingBatch($batch);
        }
    }

    /**
     * @param list<list<mixed>> $batch
     */
    private function flushStagingBatch(array $batch): void
    {
        $rowCount = count($batch);
        $placeholders = implode(', ', array_fill(0, $rowCount, '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb)'));

        $sql = 'INSERT INTO import_staging (
            line, is_valid, email, first_name, last_name, course_code, role,
            starts_at, ends_at, status, source_updated_at, notes,
            action, reason, detail, raw_json
        ) VALUES ' . $placeholders;

        $params = [];
        foreach ($batch as $row) {
            foreach ($row as $value) {
                if (is_bool($value)) {
                    $params[] = $value ? 'true' : 'false';
                } else {
                    $params[] = $value;
                }
            }
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function classifyStagingRows(bool $includeDetails): void
    {
        $this->pdo->exec('CREATE INDEX idx_staging_email_course_line ON import_staging (email, course_code, line) WHERE is_valid = TRUE');

        // 1. Role conflicts within the same file: same email + course_code, different roles.
        $this->pdo->exec(<<<'SQL'
            UPDATE import_staging s
            SET action = 'conflict',
                reason = 'role_conflict_in_file',
                detail = 'Conflicting roles for ' || s.email || ' in ' || s.course_code || ' within file'
            WHERE s.is_valid = TRUE
              AND (s.email, s.course_code) IN (
                  SELECT email, course_code
                  FROM import_staging
                  WHERE is_valid = TRUE
                  GROUP BY email, course_code
                  HAVING COUNT(DISTINCT role) > 1
              )
        SQL);

        // 2. Duplicates / stale source within the same file: same email + course_code + role.
        // First occurrence wins; later occurrences are skipped as stale_source (if older) or duplicate_in_file.
        $this->pdo->exec(<<<'SQL'
            WITH ranked AS (
                SELECT
                    line,
                    source_updated_at,
                    ROW_NUMBER() OVER (PARTITION BY email, course_code, role ORDER BY line ASC) AS rn,
                    FIRST_VALUE(source_updated_at) OVER (PARTITION BY email, course_code, role ORDER BY line ASC) AS first_updated_at,
                    FIRST_VALUE(line) OVER (PARTITION BY email, course_code, role ORDER BY line ASC) AS first_line
                FROM import_staging
                WHERE is_valid = TRUE AND action IS NULL
            )
            UPDATE import_staging s
            SET action = 'skip',
                reason = CASE
                    WHEN r.source_updated_at < r.first_updated_at THEN 'stale_source'
                    ELSE 'duplicate_in_file'
                END,
                detail = CASE
                    WHEN r.source_updated_at < r.first_updated_at
                        THEN 'Older source_updated_at than line ' || r.first_line || ' in this file'
                    ELSE 'Duplicate of line ' || r.first_line || ' in this file'
                END
            FROM ranked r
            WHERE s.line = r.line AND r.rn > 1
        SQL);

        // 3. Diff remaining winning valid rows against the stored enrolments table.
        $snapshotExpr = $includeDetails
            ? <<<'SQL'
                CASE
                    WHEN e.id IS NOT NULL THEN jsonb_build_object(
                        'first_name', e.first_name,
                        'last_name', e.last_name,
                        'role', e.role,
                        'starts_at', to_char(e.starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                        'ends_at', to_char(e.ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                        'status', e.status,
                        'source_updated_at', to_char(e.source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                        'notes', e.notes
                    )
                    ELSE NULL
                END
            SQL
            : 'NULL';

        $this->pdo->exec(<<<SQL
            UPDATE import_staging s
            SET action = CASE
                    WHEN e.id IS NULL THEN 'create'
                    WHEN s.source_updated_at < e.source_updated_at THEN 'skip'
                    WHEN e.first_name = s.first_name
                     AND e.last_name = s.last_name
                     AND e.role = s.role
                     AND e.starts_at = s.starts_at
                     AND e.ends_at = s.ends_at
                     AND e.status = s.status
                     AND e.source_updated_at = s.source_updated_at
                     AND e.notes = s.notes
                        THEN 'unchanged'
                    ELSE 'update'
                END,
                reason = CASE
                    WHEN e.id IS NOT NULL AND s.source_updated_at < e.source_updated_at THEN 'stale_source'
                    ELSE 'ok'
                END,
                detail = CASE
                    WHEN e.id IS NULL THEN 'New enrolment'
                    WHEN s.source_updated_at < e.source_updated_at THEN 'Stored record has a newer source_updated_at'
                    WHEN e.first_name = s.first_name
                     AND e.last_name = s.last_name
                     AND e.role = s.role
                     AND e.starts_at = s.starts_at
                     AND e.ends_at = s.ends_at
                     AND e.status = s.status
                     AND e.source_updated_at = s.source_updated_at
                     AND e.notes = s.notes
                        THEN 'Matches stored record'
                    ELSE 'Will update stored enrolment'
                END,
                existing_snapshot = {$snapshotExpr}
            FROM import_staging s2
            LEFT JOIN enrolments e
              ON e.email = s2.email AND e.course_code = s2.course_code
            WHERE s.line = s2.line
              AND s.is_valid = TRUE
              AND s.action IS NULL
        SQL);
    }

    private function computeSummary(bool $applied): ImportSummary
    {
        $stmt = $this->pdo->query('SELECT action, COUNT(*)::int AS cnt FROM import_staging GROUP BY action');
        $counts = [
            'create' => 0,
            'update' => 0,
            'unchanged' => 0,
            'skip' => 0,
            'conflict' => 0,
        ];

        $total = 0;
        if ($stmt !== false) {
            foreach ($stmt->fetchAll() as $row) {
                $action = (string) $row['action'];
                $cnt = (int) $row['cnt'];
                if (array_key_exists($action, $counts)) {
                    $counts[$action] = $cnt;
                }
                $total += $cnt;
            }
        }

        return new ImportSummary(
            total: $total,
            create: $counts['create'],
            update: $counts['update'],
            unchanged: $counts['unchanged'],
            skip: $counts['skip'],
            conflict: $counts['conflict'],
            applied: $applied,
        );
    }

    /**
     * @param callable(array<string, mixed>): void|null $onRow
     * @param array<string, mixed>|null $filter
     * @param callable(int): void|null $onFilteredCount
     */
    private function streamClassifiedRows(
        ?callable $onRow,
        ?array $filter,
        bool $includeDetails,
        ?callable $onFilteredCount = null,
    ): void {
        $where = [];
        $params = [];

        if (!empty($filter['only_rejects'])) {
            $where[] = "action IN ('skip', 'conflict')";
        }
        if (isset($filter['action']) && is_string($filter['action']) && $filter['action'] !== '') {
            $where[] = 'action = :action';
            $params[':action'] = $filter['action'];
        }
        if (isset($filter['reason']) && is_string($filter['reason']) && $filter['reason'] !== '') {
            $where[] = 'reason = :reason';
            $params[':reason'] = $filter['reason'];
        }
        if (isset($filter['search']) && is_string($filter['search']) && trim($filter['search']) !== '') {
            $where[] = '(COALESCE(email, \'\') ILIKE :search OR COALESCE(course_code, \'\') ILIKE :search OR COALESCE(first_name, \'\') ILIKE :search OR COALESCE(last_name, \'\') ILIKE :search OR COALESCE(detail, \'\') ILIKE :search)';
            $params[':search'] = '%' . trim($filter['search']) . '%';
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        if ($onFilteredCount !== null) {
            $countStmt = $this->pdo->prepare("SELECT COUNT(*)::int FROM import_staging {$whereSql}");
            $countStmt->execute($params);
            $onFilteredCount((int) $countStmt->fetchColumn());
        }

        if ($onRow === null) {
            return;
        }

        $columns = $includeDetails
            ? "line, action, reason, detail, email, first_name, last_name, course_code, role,
               CASE WHEN starts_at IS NOT NULL THEN to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') ELSE NULL END AS starts_at,
               CASE WHEN ends_at IS NOT NULL THEN to_char(ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') ELSE NULL END AS ends_at,
               status,
               CASE WHEN source_updated_at IS NOT NULL THEN to_char(source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') ELSE NULL END AS source_updated_at,
               notes, raw_json, existing_snapshot"
            : 'line, action, reason';

        $limitOffsetSql = '';
        if (isset($filter['limit']) && is_int($filter['limit'])) {
            $limitOffsetSql .= ' LIMIT ' . max(1, $filter['limit']);
        }
        if (isset($filter['offset']) && is_int($filter['offset'])) {
            $limitOffsetSql .= ' OFFSET ' . max(0, $filter['offset']);
        }

        $sql = "DECLARE staging_cursor NO SCROLL CURSOR FOR SELECT {$columns} FROM import_staging {$whereSql} ORDER BY line ASC{$limitOffsetSql}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $fetchSql = sprintf('FETCH %d FROM staging_cursor', self::FETCH_BATCH_SIZE);
        while (true) {
            $batchStmt = $this->pdo->query($fetchSql);
            if ($batchStmt === false) {
                break;
            }
            $rows = $batchStmt->fetchAll();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $row['line'] = (int) $row['line'];
                if ($includeDetails) {
                    if (is_string($row['raw_json'])) {
                        $row['raw'] = json_decode($row['raw_json'], true);
                    } else {
                        $row['raw'] = null;
                    }
                    unset($row['raw_json']);

                    if (is_string($row['existing_snapshot'])) {
                        $row['existing'] = json_decode($row['existing_snapshot'], true);
                    } else {
                        $row['existing'] = null;
                    }
                    unset($row['existing_snapshot']);
                }
                $onRow($row);
            }
        }

        $this->pdo->exec('CLOSE staging_cursor');
    }

    private function applyChanges(string $filename, string $fileHash, ImportSummary $summary): void
    {
        $this->pdo->exec(<<<'SQL'
            INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, notes
            )
            SELECT
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, notes
            FROM import_staging
            WHERE action = 'create'
        SQL);

        $this->pdo->exec(<<<'SQL'
            UPDATE enrolments e
            SET first_name = s.first_name,
                last_name = s.last_name,
                role = s.role,
                starts_at = s.starts_at,
                ends_at = s.ends_at,
                status = s.status,
                source_updated_at = s.source_updated_at,
                notes = s.notes,
                updated_at = NOW()
            FROM import_staging s
            WHERE s.action = 'update'
              AND e.email = s.email
              AND e.course_code = s.course_code
        SQL);

        $runStmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO import_runs (
                filename, file_hash, total_rows, created_count, updated_count,
                unchanged_count, skipped_count, conflict_count
            ) VALUES (
                :filename, :file_hash, :total, :created, :updated,
                :unchanged, :skipped, :conflict
            )
        SQL);

        $runStmt->execute([
            ':filename' => $filename,
            ':file_hash' => $fileHash,
            ':total' => $summary->total,
            ':created' => $summary->create,
            ':updated' => $summary->update,
            ':unchanged' => $summary->unchanged,
            ':skipped' => $summary->skip,
            ':conflict' => $summary->conflict,
        ]);
    }
}
