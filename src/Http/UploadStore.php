<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

final class UploadStore
{
    public const int MAX_BYTES = 157_286_400; // 150 MB (handles 1M+ row CSVs)

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        $dir = $baseDir ?? (getenv('UPLOAD_DIR') ?: sys_get_temp_dir() . '/enrolment-sync-uploads');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to initialize upload storage directory.');
        }

        $resolved = realpath($dir);
        if ($resolved === false) {
            throw new RuntimeException('Unable to resolve upload storage directory.');
        }

        $this->baseDir = $resolved;
    }

    /**
     * Validates and stores an uploaded CSV file with an unpredictable random ID.
     *
     * @return array{upload_id: string, preview_token: string, csv_path: string, filename: string, file_hash: string}
     */
    public function storeUploadedFile(string $tmpPath, string $originalName, int $size): array
    {
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new RuntimeException(sprintf('File size must be between 1 byte and %d MB.', self::MAX_BYTES / 1048576));
        }

        $safeDisplayName = basename($originalName);
        if (strtolower(pathinfo($safeDisplayName, PATHINFO_EXTENSION)) !== 'csv') {
            throw new RuntimeException('Only .csv files are permitted.');
        }

        $this->assertLooksLikeTextCsv($tmpPath);

        // TODO(security): Integrate antivirus/malware scanning before persisting uploads in production.
        $uploadId = bin2hex(random_bytes(16));
        $previewToken = bin2hex(random_bytes(24));

        $csvPath = $this->resolvePath($uploadId . '.csv');
        if (!move_uploaded_file($tmpPath, $csvPath)) {
            if (!copy($tmpPath, $csvPath)) {
                throw new RuntimeException('Failed to store uploaded file.');
            }
        }
        @chmod($csvPath, 0600);

        $fileHash = hash_file('sha256', $csvPath);
        if ($fileHash === false) {
            @unlink($csvPath);
            throw new RuntimeException('Failed to hash uploaded file.');
        }

        $meta = [
            'upload_id' => $uploadId,
            'preview_token' => $previewToken,
            'filename' => $safeDisplayName,
            'file_size' => $size,
            'file_hash' => $fileHash,
            'applied' => false,
            'created_at' => gmdate('c'),
        ];

        $metaPath = $this->resolvePath($uploadId . '.json');
        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($metaPath, 0600);

        return [
            'upload_id' => $uploadId,
            'preview_token' => $previewToken,
            'csv_path' => $csvPath,
            'filename' => $safeDisplayName,
            'file_size' => $size,
            'file_hash' => $fileHash,
        ];
    }

    /**
     * @return array{upload_id: string, preview_token: string, filename: string, file_hash: string, applied: bool, csv_path: string}
     */
    public function getUpload(string $uploadId): array
    {
        $this->assertValidUploadId($uploadId);

        $metaPath = $this->resolvePath($uploadId . '.json');
        $csvPath = $this->resolvePath($uploadId . '.csv');

        if (!is_file($metaPath) || !is_file($csvPath)) {
            throw new RuntimeException('Upload not found.');
        }

        $raw = file_get_contents($metaPath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read upload metadata.');
        }

        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($meta)) {
            throw new RuntimeException('Corrupted upload metadata.');
        }

        $meta['csv_path'] = $csvPath;
        return $meta;
    }

    public function verifyAndConsumeToken(string $uploadId, string $token): array
    {
        $meta = $this->getUpload($uploadId);

        if ($meta['applied'] === true) {
            throw new RuntimeException('This preview has already been applied.');
        }

        if ($token === '' || !hash_equals((string) $meta['preview_token'], $token)) {
            throw new RuntimeException('Invalid or missing preview token.');
        }

        $currentHash = hash_file('sha256', (string) $meta['csv_path']);
        if ($currentHash === false || !hash_equals((string) $meta['file_hash'], $currentHash)) {
            throw new RuntimeException('Uploaded file changed after preview.');
        }

        return $meta;
    }

    public function markApplied(string $uploadId): void
    {
        $meta = $this->getUpload($uploadId);
        $meta['applied'] = true;
        unset($meta['csv_path']);

        $metaPath = $this->resolvePath($uploadId . '.json');
        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    private function assertValidUploadId(string $uploadId): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $uploadId) !== 1) {
            throw new RuntimeException('Invalid upload identifier.');
        }
    }

    private function resolvePath(string $filename): string
    {
        $safeName = basename($filename);
        $target = $this->baseDir . DIRECTORY_SEPARATOR . $safeName;
        if (!str_starts_with($target, $this->baseDir . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Invalid storage path.');
        }
        return $target;
    }

    private function assertLooksLikeTextCsv(string $path): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read uploaded file.');
        }
        $sample = fread($handle, 4096);
        fclose($handle);

        if ($sample === false || $sample === '') {
            throw new RuntimeException('Uploaded file is empty.');
        }

        // Reject NUL bytes (binary files) and common binary magic headers (PDF, ZIP, PNG, ELF).
        if (str_contains($sample, "\0")) {
            throw new RuntimeException('Uploaded file appears to be binary rather than CSV.');
        }
        $binaryPrefixes = ["%PDF-", "PK\x03\x04", "\x89PNG", "\x7fELF", "\xFF\xD8\xFF"];
        foreach ($binaryPrefixes as $prefix) {
            if (str_starts_with($sample, $prefix)) {
                throw new RuntimeException('Uploaded file content does not match CSV format.');
            }
        }
    }
}
