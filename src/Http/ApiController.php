<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\CsvException;
use App\Import\EnrolmentImporter;
use PDO;
use RuntimeException;

final class ApiController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly EnrolmentImporter $importer,
        private readonly UploadStore $uploads,
    ) {
    }

    public function health(): void
    {
        $this->pdo->query('SELECT 1');
        $this->json(200, ['status' => 'ok']);
    }

    public function preview(): void
    {
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            $this->json(400, ['error' => 'Missing uploaded CSV file (field name: file).']);
            return;
        }

        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->json(400, ['error' => 'File upload failed. Please try again.']);
            return;
        }

        try {
            $stored = $this->uploads->storeUploadedFile(
                (string) $file['tmp_name'],
                (string) $file['name'],
                (int) $file['size'],
            );

            $limit = 50;
            $summary = $this->importer->persistPreview($stored['csv_path'], $stored['upload_id']);
            $pageData = $this->importer->queryPersistedPreview(
                $stored['upload_id'],
                ['limit' => $limit, 'offset' => 0],
                false,
            );

            $this->json(200, [
                'upload_id' => $stored['upload_id'],
                'preview_token' => $stored['preview_token'],
                'filename' => $stored['filename'],
                'file_size' => $stored['file_size'],
                'summary' => $summary->toArray(),
                'rows' => $pageData['rows'],
                'filtered_total' => $pageData['filtered_total'],
                'page' => 1,
                'limit' => $limit,
            ]);
        } catch (CsvException|RuntimeException $e) {
            $this->json(400, ['error' => $e->getMessage()]);
        }
    }

    public function previewRows(string $uploadId): void
    {
        try {
            $meta = $this->uploads->getUpload($uploadId);

            $action = isset($_GET['action']) && is_string($_GET['action']) ? trim($_GET['action']) : null;
            $reason = isset($_GET['reason']) && is_string($_GET['reason']) ? trim($_GET['reason']) : null;
            $search = isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : null;

            $page = max(1, (int) ($_GET['page'] ?? 1));
            $limit = min(500, max(1, (int) ($_GET['limit'] ?? 100)));
            $offset = ($page - 1) * $limit;

            $pageData = $this->importer->queryPersistedPreview(
                $uploadId,
                [
                    'action' => $action !== '' ? $action : null,
                    'reason' => $reason !== '' ? $reason : null,
                    'search' => $search !== '' ? $search : null,
                    'limit' => $limit,
                    'offset' => $offset,
                ],
                (bool) $meta['applied'],
            );

            $fileSize = isset($meta['file_size']) ? (int) $meta['file_size'] : (int) (@filesize((string) $meta['csv_path']) ?: 0);

            $this->json(200, [
                'upload_id' => $uploadId,
                'preview_token' => !(bool) $meta['applied'] ? (string) $meta['preview_token'] : null,
                'filename' => $meta['filename'],
                'file_size' => $fileSize,
                'applied' => (bool) $meta['applied'],
                'summary' => $pageData['summary']->toArray(),
                'rows' => $pageData['rows'],
                'filtered_total' => $pageData['filtered_total'],
                'page' => $page,
                'limit' => $limit,
            ]);
        } catch (CsvException|RuntimeException $e) {
            $this->json(400, ['error' => $e->getMessage()]);
        }
    }

    public function refreshPreview(string $uploadId): void
    {
        try {
            $meta = $this->uploads->getUpload($uploadId);
            $limit = 50;

            $summary = $this->importer->persistPreview((string) $meta['csv_path'], $uploadId);
            $pageData = $this->importer->queryPersistedPreview(
                $uploadId,
                ['limit' => $limit, 'offset' => 0],
                (bool) $meta['applied'],
            );

            $fileSize = isset($meta['file_size']) ? (int) $meta['file_size'] : (int) (@filesize((string) $meta['csv_path']) ?: 0);

            $this->json(200, [
                'upload_id' => $uploadId,
                'preview_token' => !(bool) $meta['applied'] ? (string) $meta['preview_token'] : null,
                'filename' => $meta['filename'],
                'file_size' => $fileSize,
                'applied' => (bool) $meta['applied'],
                'summary' => $summary->toArray(),
                'rows' => $pageData['rows'],
                'filtered_total' => $pageData['filtered_total'],
                'page' => 1,
                'limit' => $limit,
            ]);
        } catch (CsvException|RuntimeException $e) {
            $this->json(400, ['error' => $e->getMessage()]);
        }
    }

    public function apply(string $uploadId): void
    {
        $rawBody = file_get_contents('php://input');
        $body = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : [];
        $token = is_array($body) && isset($body['preview_token']) && is_string($body['preview_token'])
            ? $body['preview_token']
            : '';

        try {
            $meta = $this->uploads->verifyAndConsumeToken($uploadId, $token);

            $summary = $this->importer->run(
                csvPath: (string) $meta['csv_path'],
                dryRun: false,
                onRow: null,
                filter: null,
                includeDetails: false,
                originalFilename: (string) $meta['filename'],
            );

            $this->uploads->markApplied($uploadId);

            $this->json(200, [
                'upload_id' => $uploadId,
                'filename' => $meta['filename'],
                'summary' => $summary->toArray(),
            ]);
        } catch (CsvException|RuntimeException $e) {
            $this->json(400, ['error' => $e->getMessage()]);
        }
    }

    public function rejectsCsv(string $uploadId): void
    {
        try {
            $meta = $this->uploads->getUpload($uploadId);

            http_response_code(200);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="rejects.csv"');
            header('X-Content-Type-Options: nosniff');

            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }

            fputcsv($out, [
                'line',
                'action',
                'reason',
                'detail',
                'email',
                'first_name',
                'last_name',
                'course_code',
                'role',
                'starts_at',
                'ends_at',
                'status',
                'source_updated_at',
                'notes',
            ], ',', '"', '');

            $this->importer->streamPersistedRejects(
                $uploadId,
                static function (array $row) use ($out): void {
                    $raw = is_array($row['raw'] ?? null) ? $row['raw'] : [];
                    fputcsv($out, [
                        (string) $row['line'],
                        (string) $row['action'],
                        (string) $row['reason'],
                        (string) ($row['detail'] ?? ''),
                        (string) ($raw['email'] ?? $row['email'] ?? ''),
                        (string) ($raw['first_name'] ?? $row['first_name'] ?? ''),
                        (string) ($raw['last_name'] ?? $row['last_name'] ?? ''),
                        (string) ($raw['course_code'] ?? $row['course_code'] ?? ''),
                        (string) ($raw['role'] ?? $row['role'] ?? ''),
                        (string) ($raw['starts_at'] ?? ''),
                        (string) ($raw['ends_at'] ?? ''),
                        (string) ($raw['status'] ?? $row['status'] ?? ''),
                        (string) ($raw['source_updated_at'] ?? ''),
                        (string) ($raw['notes'] ?? $row['notes'] ?? ''),
                    ], ',', '"', '');
                },
            );

            fclose($out);
        } catch (CsvException|RuntimeException $e) {
            $this->json(400, ['error' => $e->getMessage()]);
        }
    }

    public function listEnrolments(): void
    {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = min(200, max(1, (int) ($_GET['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;

        $total = (int) $this->pdo->query('SELECT COUNT(*)::int FROM enrolments')->fetchColumn();

        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                id,
                email,
                first_name,
                last_name,
                course_code,
                role,
                to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS starts_at,
                to_char(ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS ends_at,
                status,
                to_char(source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS source_updated_at,
                notes
            FROM enrolments
            ORDER BY id DESC
            LIMIT :limit OFFSET :offset
        SQL);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $this->json(200, [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'enrolments' => $stmt->fetchAll(),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
