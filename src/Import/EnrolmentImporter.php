<?php

declare(strict_types=1);

namespace App\Import;

use PDO;
use Pdo\Pgsql;

final class EnrolmentImporter
{
    private const int ADVISORY_LOCK_KEY = 728391045;
    private const int COPY_BATCH_SIZE = 5000;
    private const int INSERT_FALLBACK_BATCH_SIZE = 500;
    private const int FETCH_BATCH_SIZE = 2000;

    private const string STAGING_COLUMNS = 'line,is_valid,email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes,row_hash,action,reason,detail,raw_json';

    public function __construct(
        private readonly PDO $pdo,
        private readonly CsvFileReader $csvReader,
        private readonly RowValidator $validator,
    ) {
    }

    /**
     * Runs the import pipeline (Parse -> Validate -> COPY Stage -> Single-pass Diff -> optional Apply).
     *
     * @param callable(array<string, mixed>): void|null $onRow Invoked in line order for matching rows.
     * @param array{
     *     action?: string|null,
     *     reason?: string|null,
     *     search?: string|null,
     *     limit?: int|null,
     *     offset?: int|null,
     *     only_rejects?: bool
     * }|null $filter
     * @param callable(int): void|null $onFilteredCount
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

            $summary = $this->computeSummary('import_classified', !$dryRun);

            if ($onRow !== null || $onFilteredCount !== null) {
                $this->streamClassifiedRows('import_classified', null, $onRow, $filter, $includeDetails, $onFilteredCount);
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

    /**
     * Runs a dry-run classification and caches the result into the UNLOGGED import_preview_rows
     * table so Web UI filtering, pagination, and rejects.csv downloads do not re-parse the CSV.
     */
    public function persistPreview(string $csvPath, string $uploadId): ImportSummary
    {
        $opened = $this->csvReader->open($csvPath);

        $this->pdo->beginTransaction();

        try {
            $this->createStagingTable();
            $this->stageCsvRows($opened['rows'], true);
            $this->classifyStagingRows(true);

            $summary = $this->computeSummary('import_classified', false);

            // Purge stale previews older than 2 hours and replace any existing rows for this uploadId.
            $this->pdo->exec("DELETE FROM import_preview_rows WHERE created_at < NOW() - INTERVAL '2 hours'");
            $delStmt = $this->pdo->prepare('DELETE FROM import_preview_rows WHERE upload_id = :upload_id');
            $delStmt->execute([':upload_id' => $uploadId]);

            $insStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO import_preview_rows (
                    upload_id, line, action, reason, detail,
                    email, first_name, last_name, course_code, role,
                    starts_at, ends_at, status, source_updated_at, notes,
                    raw_json, existing_snapshot
                )
                SELECT
                    :upload_id, line, action, reason, detail,
                    email, first_name, last_name, course_code, role,
                    starts_at, ends_at, status, source_updated_at, notes,
                    raw_json, existing_snapshot
                FROM import_classified
            SQL);
            $insStmt->execute([':upload_id' => $uploadId]);

            $this->pdo->commit();

            return $summary;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Queries cached preview rows from import_preview_rows using indexed SQL (sub-10ms).
     *
     * @param array{
     *     action?: string|null,
     *     reason?: string|null,
     *     search?: string|null,
     *     limit?: int|null,
     *     offset?: int|null
     * } $filter
     * @return array{summary: ImportSummary, rows: list<array<string, mixed>>, filtered_total: int}
     */
    public function queryPersistedPreview(string $uploadId, array $filter, bool $applied): array
    {
        $this->pdo->beginTransaction();

        try {
            $summary = $this->computeSummary('import_preview_rows', $applied, $uploadId);
            $rows = [];
            $filteredTotal = 0;

            $this->streamClassifiedRows(
                table: 'import_preview_rows',
                uploadId: $uploadId,
                onRow: static function (array $row) use (&$rows): void {
                    $rows[] = $row;
                },
                filter: $filter,
                includeDetails: true,
                onFilteredCount: static function (int $count) use (&$filteredTotal): void {
                    $filteredTotal = $count;
                },
            );

            $this->pdo->commit();

            return [
                'summary' => $summary,
                'rows' => $rows,
                'filtered_total' => $filteredTotal,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Streams rejected rows (skip + conflict) directly from the cached preview table.
     *
     * @param callable(array<string, mixed>): void $onRow
     */
    public function streamPersistedRejects(string $uploadId, callable $onRow): void
    {
        $this->pdo->beginTransaction();

        try {
            $this->streamClassifiedRows(
                table: 'import_preview_rows',
                uploadId: $uploadId,
                onRow: $onRow,
                filter: ['only_rejects' => true],
                includeDetails: true,
                onFilteredCount: null,
            );
            $this->pdo->commit();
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
                line INTEGER NOT NULL,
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
                row_hash TEXT,
                action TEXT,
                reason TEXT,
                detail TEXT,
                raw_json JSONB
            ) ON COMMIT DROP
        SQL);
    }

    /**
     * @param iterable<array{line: int, malformed: bool, data: array<string, string>, raw: list<string>}> $rows
     */
    private function stageCsvRows(iterable $rows, bool $includeDetails): void
    {
        $useCopy = $this->pdo instanceof Pgsql;
        $batchLimit = $useCopy ? self::COPY_BATCH_SIZE : self::INSERT_FALLBACK_BATCH_SIZE;
        $batch = [];

        foreach ($rows as $entry) {
            $line = $entry['line'];
            $rawJson = $includeDetails
                ? json_encode($entry['data'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : null;

            if ($entry['malformed']) {
                $tuple = [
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
                    null,
                    Action::Skip->value,
                    Reason::MalformedRow->value,
                    'Malformed CSV row: column count does not match header',
                    $rawJson,
                ];
            } else {
                $validation = $this->validator->validate($line, $entry['data']);

                if ($validation['valid']) {
                    $v = $validation['row'];
                    $startsStr = $v->startsAtUtc->format('Y-m-d H:i:s.u+00');
                    $endsStr = $v->endsAtUtc->format('Y-m-d H:i:s.u+00');
                    $updatedStr = $v->sourceUpdatedAtUtc->format('Y-m-d H:i:s.u+00');
                    $rowHash = md5(implode("\0", [
                        $v->firstName,
                        $v->lastName,
                        $v->role,
                        $startsStr,
                        $endsStr,
                        $v->status,
                        $updatedStr,
                        $v->notes,
                    ]));

                    $tuple = [
                        $v->line,
                        true,
                        $v->email,
                        $v->firstName,
                        $v->lastName,
                        $v->courseCode,
                        $v->role,
                        $startsStr,
                        $endsStr,
                        $v->status,
                        $updatedStr,
                        $v->notes,
                        $rowHash,
                        null,
                        null,
                        null,
                        $rawJson,
                    ];
                } else {
                    $tuple = [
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
                        null,
                        Action::Skip->value,
                        $validation['reason']->value,
                        $validation['detail'],
                        $rawJson,
                    ];
                }
            }

            if ($useCopy) {
                $batch[] = $this->formatCopyLine($tuple);
            } else {
                $batch[] = $tuple;
            }

            if (count($batch) >= $batchLimit) {
                if ($useCopy) {
                    $this->flushCopyBatch($batch);
                } else {
                    $this->flushInsertBatch($batch);
                }
                $batch = [];
            }
        }

        if ($batch !== []) {
            if ($useCopy) {
                $this->flushCopyBatch($batch);
            } else {
                $this->flushInsertBatch($batch);
            }
        }
    }

    /**
     * @param list<mixed> $tuple
     */
    private function formatCopyLine(array $tuple): string
    {
        $fields = [];
        foreach ($tuple as $value) {
            if ($value === null) {
                $fields[] = '\\N';
            } elseif (is_bool($value)) {
                $fields[] = $value ? 't' : 'f';
            } else {
                $fields[] = strtr((string) $value, [
                    '\\' => '\\\\',
                    "\t" => '\\t',
                    "\n" => '\\n',
                    "\r" => '\\r',
                ]);
            }
        }
        return implode("\t", $fields);
    }

    /**
     * @param list<string> $lines
     */
    private function flushCopyBatch(array $lines): void
    {
        assert($this->pdo instanceof Pgsql);
        $ok = $this->pdo->copyFromArray('import_staging', $lines, "\t", '\\\\N', self::STAGING_COLUMNS);
        if (!$ok) {
            throw new \RuntimeException('PostgreSQL COPY into staging table failed.');
        }
    }

    /**
     * Fallback for non-Pdo\Pgsql PDO instances.
     *
     * @param list<list<mixed>> $batch
     */
    private function flushInsertBatch(array $batch): void
    {
        $rowCount = count($batch);
        $placeholders = implode(', ', array_fill(0, $rowCount, '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb)'));

        $sql = 'INSERT INTO import_staging (' . self::STAGING_COLUMNS . ') VALUES ' . $placeholders;

        $params = [];
        foreach ($batch as $row) {
            foreach ($row as $value) {
                $params[] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
            }
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function classifyStagingRows(bool $includeDetails): void
    {
        $this->pdo->exec("SET LOCAL work_mem = '128MB'");
        $this->pdo->exec('ANALYZE import_staging');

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
            : 'NULL::jsonb';

        // Single-pass CTE avoids multi-pass UPDATE MVCC dead-tuple bloat on large files.
        $this->pdo->exec(<<<SQL
            CREATE TEMP TABLE import_classified ON COMMIT DROP AS
            WITH conflicts AS (
                SELECT email, course_code
                FROM import_staging
                WHERE is_valid = TRUE
                GROUP BY email, course_code
                HAVING COUNT(DISTINCT role) > 1
            ),
            non_conflict_valid AS (
                SELECT
                    s.*,
                    ROW_NUMBER() OVER (PARTITION BY s.email, s.course_code, s.role ORDER BY s.line ASC) AS rn,
                    FIRST_VALUE(s.source_updated_at) OVER (PARTITION BY s.email, s.course_code, s.role ORDER BY s.line ASC) AS first_updated_at,
                    FIRST_VALUE(s.line) OVER (PARTITION BY s.email, s.course_code, s.role ORDER BY s.line ASC) AS first_line
                FROM import_staging s
                LEFT JOIN conflicts c ON c.email = s.email AND c.course_code = s.course_code
                WHERE s.is_valid = TRUE AND c.email IS NULL
            )
            SELECT
                s.line, s.is_valid, s.email, s.first_name, s.last_name, s.course_code, s.role,
                s.starts_at, s.ends_at, s.status, s.source_updated_at, s.notes, s.row_hash,
                s.action, s.reason, s.detail, s.raw_json, NULL::jsonb AS existing_snapshot
            FROM import_staging s
            WHERE s.is_valid = FALSE

            UNION ALL

            SELECT
                s.line, s.is_valid, s.email, s.first_name, s.last_name, s.course_code, s.role,
                s.starts_at, s.ends_at, s.status, s.source_updated_at, s.notes, s.row_hash,
                'conflict'::text AS action,
                'role_conflict_in_file'::text AS reason,
                'Conflicting roles for ' || s.email || ' in ' || s.course_code || ' within file' AS detail,
                s.raw_json, NULL::jsonb AS existing_snapshot
            FROM import_staging s
            INNER JOIN conflicts c ON c.email = s.email AND c.course_code = s.course_code
            WHERE s.is_valid = TRUE

            UNION ALL

            SELECT
                r.line, r.is_valid, r.email, r.first_name, r.last_name, r.course_code, r.role,
                r.starts_at, r.ends_at, r.status, r.source_updated_at, r.notes, r.row_hash,
                'skip'::text AS action,
                CASE WHEN r.source_updated_at < r.first_updated_at THEN 'stale_source' ELSE 'duplicate_in_file' END AS reason,
                CASE
                    WHEN r.source_updated_at < r.first_updated_at
                        THEN 'Older source_updated_at than line ' || r.first_line || ' in this file'
                    ELSE 'Duplicate of line ' || r.first_line || ' in this file'
                END AS detail,
                r.raw_json, NULL::jsonb AS existing_snapshot
            FROM non_conflict_valid r
            WHERE r.rn > 1

            UNION ALL

            SELECT
                r.line, r.is_valid, r.email, r.first_name, r.last_name, r.course_code, r.role,
                r.starts_at, r.ends_at, r.status, r.source_updated_at, r.notes, r.row_hash,
                CASE
                    WHEN e.id IS NULL THEN 'create'
                    WHEN r.source_updated_at < e.source_updated_at THEN 'skip'
                    WHEN (e.row_hash <> '' AND e.row_hash = r.row_hash)
                      OR (e.row_hash = ''
                          AND e.first_name = r.first_name
                          AND e.last_name = r.last_name
                          AND e.role = r.role
                          AND e.starts_at = r.starts_at
                          AND e.ends_at = r.ends_at
                          AND e.status = r.status
                          AND e.source_updated_at = r.source_updated_at
                          AND e.notes = r.notes)
                        THEN 'unchanged'
                    ELSE 'update'
                END AS action,
                CASE
                    WHEN e.id IS NOT NULL AND r.source_updated_at < e.source_updated_at THEN 'stale_source'
                    ELSE 'ok'
                END AS reason,
                CASE
                    WHEN e.id IS NULL THEN 'New enrolment'
                    WHEN r.source_updated_at < e.source_updated_at THEN 'Stored record has a newer source_updated_at'
                    WHEN (e.row_hash <> '' AND e.row_hash = r.row_hash)
                      OR (e.row_hash = ''
                          AND e.first_name = r.first_name
                          AND e.last_name = r.last_name
                          AND e.role = r.role
                          AND e.starts_at = r.starts_at
                          AND e.ends_at = r.ends_at
                          AND e.status = r.status
                          AND e.source_updated_at = r.source_updated_at
                          AND e.notes = r.notes)
                        THEN 'Matches stored record'
                    ELSE 'Will update stored enrolment'
                END AS detail,
                r.raw_json,
                {$snapshotExpr} AS existing_snapshot
            FROM non_conflict_valid r
            LEFT JOIN enrolments e ON e.email = r.email AND e.course_code = r.course_code
            WHERE r.rn = 1
        SQL);
    }

    private function computeSummary(string $table, bool $applied, ?string $uploadId = null): ImportSummary
    {
        if ($uploadId !== null) {
            $stmt = $this->pdo->prepare("SELECT action, COUNT(*)::int AS cnt FROM {$table} WHERE upload_id = :upload_id GROUP BY action");
            $stmt->execute([':upload_id' => $uploadId]);
        } else {
            $stmt = $this->pdo->query("SELECT action, COUNT(*)::int AS cnt FROM {$table} GROUP BY action");
        }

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
        string $table,
        ?string $uploadId,
        ?callable $onRow,
        ?array $filter,
        bool $includeDetails,
        ?callable $onFilteredCount,
    ): void {
        $where = [];
        $params = [];

        if ($uploadId !== null) {
            $where[] = 'upload_id = :upload_id';
            $params[':upload_id'] = $uploadId;
        }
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
            $countStmt = $this->pdo->prepare("SELECT COUNT(*)::int FROM {$table} {$whereSql}");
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

        $sql = "DECLARE classified_cursor NO SCROLL CURSOR FOR SELECT {$columns} FROM {$table} {$whereSql} ORDER BY line ASC{$limitOffsetSql}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $fetchSql = sprintf('FETCH %d FROM classified_cursor', self::FETCH_BATCH_SIZE);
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
                    $row['raw'] = is_string($row['raw_json']) ? json_decode($row['raw_json'], true) : null;
                    unset($row['raw_json']);

                    $row['existing'] = is_string($row['existing_snapshot']) ? json_decode($row['existing_snapshot'], true) : null;
                    unset($row['existing_snapshot']);
                }
                $onRow($row);
            }
        }

        $this->pdo->exec('CLOSE classified_cursor');
    }

    private function applyChanges(string $filename, string $fileHash, ImportSummary $summary): void
    {
        $this->pdo->exec(<<<'SQL'
            INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, notes, row_hash
            )
            SELECT
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, notes, row_hash
            FROM import_classified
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
                row_hash = s.row_hash,
                updated_at = NOW()
            FROM import_classified s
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
