<?php

declare(strict_types=1);

namespace App\Import;

use Generator;

final class CsvFileReader
{
    /**
     * Opens a CSV file, validates its header, and yields each data row lazily.
     *
     * @return array{headers: list<string>, rows: Generator<int, array{line: int, malformed: bool, data: array<string, string>, raw: list<string>}>}
     */
    public function open(string $filePath): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new CsvException(sprintf('File not found or not readable: %s', $filePath));
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new CsvException(sprintf('Unable to open file: %s', $filePath));
        }

        $headerRow = fgetcsv($handle, 0, ',', '"', '');
        if ($headerRow === false || $headerRow === [null]) {
            fclose($handle);
            throw new CsvException('CSV file is empty or missing a header row.');
        }

        // Strip UTF-8 BOM if present on the first header column.
        $headerRow[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headerRow[0]) ?? (string) $headerRow[0];

        $headers = [];
        foreach ($headerRow as $col) {
            $headers[] = mb_strtolower(trim((string) $col), 'UTF-8');
        }

        $missing = array_diff(RowValidator::REQUIRED_FIELDS, $headers);
        if ($missing !== []) {
            fclose($handle);
            throw new CsvException(sprintf(
                'CSV header is missing required column(s): %s',
                implode(', ', $missing),
            ));
        }

        $headerCount = count($headers);

        $generator = (static function () use ($handle, $headers, $headerCount): Generator {
            try {
                $line = 0;
                while (($raw = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    // Skip completely blank lines (e.g. trailing newline).
                    if ($raw === [null] || (count($raw) === 1 && trim((string) $raw[0]) === '')) {
                        continue;
                    }

                    $line++;
                    $stringRaw = array_map(static fn (?string $v): string => $v ?? '', $raw);

                    if (count($stringRaw) < $headerCount) {
                        $padded = array_pad($stringRaw, $headerCount, '');
                        $assoc = array_combine($headers, $padded);
                        yield [
                            'line' => $line,
                            'malformed' => true,
                            'data' => $assoc,
                            'raw' => $stringRaw,
                        ];
                        continue;
                    }

                    $sliced = array_slice($stringRaw, 0, $headerCount);
                    $assoc = array_combine($headers, $sliced);
                    yield [
                        'line' => $line,
                        'malformed' => count($stringRaw) > $headerCount,
                        'data' => $assoc,
                        'raw' => $stringRaw,
                    ];
                }
            } finally {
                fclose($handle);
            }
        })();

        return [
            'headers' => $headers,
            'rows' => $generator,
        ];
    }
}
