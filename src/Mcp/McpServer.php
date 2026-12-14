<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Import\CsvException;
use App\Import\EnrolmentImporter;

final class McpServer
{
    private const string PROTOCOL_VERSION = '2024-11-05';

    /**
     * @var array<string, array{realpath: string, sha256: string, issued_at: int}>
     */
    private array $issuedTokens = [];

    public function __construct(private readonly EnrolmentImporter $importer)
    {
    }

    /**
     * Runs the JSON-RPC 2.0 stdio loop.
     *
     * @param resource $stdin
     * @param resource $stdout
     */
    public function serve($stdin, $stdout): void
    {
        while (($line = fgets($stdin)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            try {
                $request = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $this->writeJson($stdout, [
                    'jsonrpc' => '2.0',
                    'id' => null,
                    'error' => ['code' => -32700, 'message' => 'Parse error'],
                ]);
                continue;
            }

            if (!is_array($request)) {
                continue;
            }

            $response = $this->handleRequest($request);
            if ($response !== null) {
                $this->writeJson($stdout, $response);
            }
        }
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    public function handleRequest(array $request): ?array
    {
        $method = (string) ($request['method'] ?? '');
        $id = $request['id'] ?? null;
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        // Notifications have no id and expect no response.
        if ($id === null && str_starts_with($method, 'notifications/')) {
            return null;
        }

        return match ($method) {
            'initialize' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => self::PROTOCOL_VERSION,
                    'capabilities' => [
                        'tools' => new \stdClass(),
                    ],
                    'serverInfo' => [
                        'name' => 'enrolment-sync-mcp',
                        'version' => '1.0.0',
                    ],
                ],
            ],
            'ping' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => new \stdClass(),
            ],
            'tools/list' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'tools' => [
                        [
                            'name' => 'preview_import',
                            'description' => 'Dry-run an enrolment CSV import without modifying the database. Returns a diff summary, sample rows, and a single-use token required by apply_import.',
                            'inputSchema' => [
                                'type' => 'object',
                                'properties' => [
                                    'file_path' => [
                                        'type' => 'string',
                                        'description' => 'Path to the CSV file to preview.',
                                    ],
                                    'limit' => [
                                        'type' => 'integer',
                                        'description' => 'Maximum number of preview rows to include (default 50, max 200).',
                                    ],
                                ],
                                'required' => ['file_path'],
                            ],
                        ],
                        [
                            'name' => 'apply_import',
                            'description' => 'Apply a previously previewed enrolment CSV import to PostgreSQL. Requires the exact token issued by preview_import for the same unmodified file.',
                            'inputSchema' => [
                                'type' => 'object',
                                'properties' => [
                                    'file_path' => [
                                        'type' => 'string',
                                        'description' => 'Path to the CSV file to apply.',
                                    ],
                                    'token' => [
                                        'type' => 'string',
                                        'description' => 'Preview token returned by preview_import for this file.',
                                    ],
                                ],
                                'required' => ['file_path', 'token'],
                            ],
                        ],
                    ],
                ],
            ],
            'tools/call' => $this->handleToolCall($id, $params),
            default => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => [
                    'code' => -32601,
                    'message' => sprintf('Method not found: %s', $method),
                ],
            ],
        };
    }

    /**
     * @param mixed $id
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolCall(mixed $id, array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        return match ($name) {
            'preview_import' => $this->toolPreviewImport($id, $args),
            'apply_import' => $this->toolApplyImport($id, $args),
            default => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32602, 'message' => sprintf('Unknown tool: %s', $name)],
            ],
        };
    }

    /**
     * @param mixed $id
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function toolPreviewImport(mixed $id, array $args): array
    {
        $filePath = isset($args['file_path']) && is_string($args['file_path']) ? trim($args['file_path']) : '';
        if ($filePath === '') {
            return $this->toolError($id, 'Missing required argument: file_path');
        }

        $realPath = realpath($filePath);
        if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
            return $this->toolError($id, sprintf('File not found or not readable: %s', $filePath));
        }

        $limit = isset($args['limit']) && is_int($args['limit'])
            ? min(200, max(1, $args['limit']))
            : 50;

        try {
            $rows = [];
            $summary = $this->importer->run(
                csvPath: $realPath,
                dryRun: true,
                onRow: static function (array $row) use (&$rows): void {
                    $rows[] = $row;
                },
                filter: ['limit' => $limit, 'offset' => 0],
                includeDetails: true,
            );

            $sha256 = hash_file('sha256', $realPath);
            if ($sha256 === false) {
                return $this->toolError($id, 'Failed to compute file hash.');
            }

            $token = bin2hex(random_bytes(24));
            $this->issuedTokens[$token] = [
                'realpath' => $realPath,
                'sha256' => $sha256,
                'issued_at' => time(),
            ];

            return $this->toolSuccess($id, [
                'file_path' => $realPath,
                'token' => $token,
                'summary' => $summary->toArray(),
                'sample_rows' => $rows,
            ]);
        } catch (CsvException $e) {
            return $this->toolError($id, $e->getMessage());
        } catch (\Throwable $e) {
            return $this->toolError($id, sprintf('Preview failed: %s', $e->getMessage()));
        }
    }

    /**
     * @param mixed $id
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function toolApplyImport(mixed $id, array $args): array
    {
        $filePath = isset($args['file_path']) && is_string($args['file_path']) ? trim($args['file_path']) : '';
        $token = isset($args['token']) && is_string($args['token']) ? trim($args['token']) : '';

        if ($filePath === '') {
            return $this->toolError($id, 'Missing required argument: file_path');
        }
        if ($token === '') {
            return $this->toolError($id, 'Refused: apply_import requires a token issued by preview_import.');
        }

        $matchedKey = null;
        foreach ($this->issuedTokens as $storedToken => $_meta) {
            if (hash_equals($storedToken, $token)) {
                $matchedKey = $storedToken;
                break;
            }
        }

        if ($matchedKey === null) {
            return $this->toolError($id, 'Refused: invalid or already consumed preview token. Run preview_import first.');
        }

        $realPath = realpath($filePath);
        if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
            return $this->toolError($id, sprintf('File not found or not readable: %s', $filePath));
        }

        $meta = $this->issuedTokens[$matchedKey];
        if ($meta['realpath'] !== $realPath) {
            return $this->toolError($id, 'Refused: preview token was issued for a different file.');
        }

        $currentHash = hash_file('sha256', $realPath);
        if ($currentHash === false || !hash_equals($meta['sha256'], $currentHash)) {
            return $this->toolError($id, 'Refused: file contents changed since preview_import was run.');
        }

        try {
            $summary = $this->importer->run(
                csvPath: $realPath,
                dryRun: false,
                onRow: null,
                filter: null,
                includeDetails: false,
            );

            unset($this->issuedTokens[$matchedKey]);

            return $this->toolSuccess($id, [
                'file_path' => $realPath,
                'summary' => $summary->toArray(),
            ]);
        } catch (CsvException $e) {
            return $this->toolError($id, $e->getMessage());
        } catch (\Throwable $e) {
            return $this->toolError($id, sprintf('Apply failed: %s', $e->getMessage()));
        }
    }

    /**
     * @param mixed $id
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function toolSuccess(mixed $id, array $payload): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ],
                ],
                'isError' => false,
            ],
        ];
    }

    /**
     * @param mixed $id
     * @return array<string, mixed>
     */
    private function toolError(mixed $id, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => $message,
                    ],
                ],
                'isError' => true,
            ],
        ];
    }

    /**
     * @param resource $stdout
     * @param array<string, mixed> $payload
     */
    private function writeJson($stdout, array $payload): void
    {
        fwrite($stdout, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        fflush($stdout);
    }
}
