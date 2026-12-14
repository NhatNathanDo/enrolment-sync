#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use App\Config\DatabaseConfig;
use App\Database\Connection;
use App\Database\SchemaManager;
use App\Import\CsvFileReader;
use App\Import\EnrolmentImporter;
use App\Import\Normaliser;
use App\Import\Reason;
use App\Import\RowValidator;
use App\Mcp\McpServer;

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;

    public function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "[PASS] {$name}\n";
        } catch (\Throwable $e) {
            $this->failed++;
            echo "[FAIL] {$name}: {$e->getMessage()}\n";
        }
    }

    public function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            $exp = var_export($expected, true);
            $act = var_export($actual, true);
            throw new \RuntimeException($msg !== '' ? "{$msg} (expected {$exp}, got {$act})" : "Expected {$exp}, got {$act}");
        }
    }

    public function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
    {
        if (!$cond) {
            throw new \RuntimeException($msg);
        }
    }

    public function summary(): int
    {
        echo sprintf("\nResults: %d passed, %d failed\n", $this->passed, $this->failed);
        return $this->failed === 0 ? 0 : 1;
    }
}

/**
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runProcess(string $cmd): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        throw new \RuntimeException("Failed to spawn: {$cmd}");
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

$t = new TestRunner();
$root = dirname(__DIR__);

// ---------------- UNIT TESTS ----------------

$t->test('Normaliser normalises email, display names and course codes', static function () use ($t): void {
    $n = new Normaliser();
    $t->assertSame('jane.doe@example.com', $n->normaliseEmail("  JANE.DOE@Example.COM \t"));
    $t->assertSame("Sofia O'Brien", $n->normaliseDisplayName("  Sofia   O'Brien  "));
    $t->assertSame('McDonald', $n->normaliseDisplayName(' McDonald '));
    $t->assertSame('CS101', $n->normaliseCourseCode('  cs 101 '));
});

$t->test('Normaliser converts Pacific/Auckland timestamps to UTC across NZDT and NZST', static function () use ($t): void {
    $n = new Normaliser();

    // March 2026 is NZDT (UTC+13)
    $summer = $n->parseTimestampToUtc('2026-03-11T09:00:00');
    $t->assertTrue($summer !== null, 'Summer date should parse');
    $t->assertSame('2026-03-10T20:00:00Z', $summer->format('Y-m-d\TH:i:s\Z'));

    // July 2026 is NZST (UTC+12)
    $winter = $n->parseTimestampToUtc('2026-07-15T09:00:00');
    $t->assertTrue($winter !== null, 'Winter date should parse');
    $t->assertSame('2026-07-14T21:00:00Z', $winter->format('Y-m-d\TH:i:s\Z'));

    // Calendar rollover like Feb 30 must be rejected
    $t->assertSame(null, $n->parseTimestampToUtc('2026-02-30T09:00:00'));
    $t->assertSame(null, $n->parseTimestampToUtc('not-a-date'));
});

$t->test('RowValidator enforces validation rules and precedence', static function () use ($t): void {
    $v = new RowValidator(new Normaliser());
    $base = [
        'email' => 'student@example.com',
        'first_name' => 'Aroha',
        'last_name' => 'Tran',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-10T09:00:00',
        'ends_at' => '2026-11-10T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-10T08:00:00',
        'notes' => '',
    ];

    $ok = $v->validate(1, $base);
    $t->assertTrue($ok['valid'] === true, 'Valid row should pass');

    $missing = $v->validate(2, array_merge($base, ['last_name' => '   ']));
    $t->assertSame(false, $missing['valid']);
    $t->assertSame(Reason::MissingField, $missing['reason']);

    $badEmail = $v->validate(3, array_merge($base, ['email' => 'john@example.com@example.com']));
    $t->assertSame(false, $badEmail['valid']);
    $t->assertSame(Reason::InvalidEmail, $badEmail['reason']);

    $badDate = $v->validate(4, array_merge($base, ['starts_at' => '2026-02-30T09:00:00']));
    $t->assertSame(false, $badDate['valid']);
    $t->assertSame(Reason::BadDate, $badDate['reason']);

    $endsBefore = $v->validate(5, array_merge($base, [
        'starts_at' => '2026-11-10T17:00:00',
        'ends_at' => '2026-03-10T09:00:00',
    ]));
    $t->assertSame(false, $endsBefore['valid']);
    $t->assertSame(Reason::EndsBeforeStart, $endsBefore['reason']);
});

// ---------------- DATABASE INTEGRATION TESTS ----------------

$pdo = Connection::create(DatabaseConfig::fromEnv());
$schema = new SchemaManager($pdo);
$schema->createSchema();

$resetDb = static function () use ($pdo): void {
    $pdo->exec('TRUNCATE TABLE enrolments, import_runs RESTART IDENTITY');
};

$t->test('CLI create-schema and sample CSV dry-run JSON contract on empty DB', static function () use ($t, $root, $pdo, $resetDb): void {
    $resetDb();

    $schemaRes = runProcess(sprintf('php %s/bin/sync create-schema', escapeshellarg($root)));
    $t->assertSame(0, $schemaRes['exit'], 'create-schema failed: ' . $schemaRes['stderr']);

    $res = runProcess(sprintf(
        'php %s/bin/sync import --file %s/sample/enrolments_sample.csv --dry-run --format=json',
        escapeshellarg($root),
        escapeshellarg($root),
    ));
    $t->assertSame(0, $res['exit'], 'dry-run failed: ' . $res['stderr']);

    $json = json_decode($res['stdout'], true, 512, JSON_THROW_ON_ERROR);
    $t->assertTrue(isset($json['rows']) && is_array($json['rows']), 'JSON must have rows array');
    $t->assertSame(36, count($json['rows']), 'Sample CSV has 36 data rows');

    $byLine = [];
    foreach ($json['rows'] as $row) {
        $t->assertSame(['line', 'action', 'reason'], array_keys($row), 'Exact JSON keys required');
        $byLine[$row['line']] = $row;
    }

    $t->assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $byLine[5]);
    $t->assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $byLine[10]);
    $t->assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $byLine[15]);
    $t->assertSame(['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $byLine[16]);
    $t->assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $byLine[1]);

    // Dry run must not modify database.
    $count = (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
    $t->assertSame(0, $count, 'Dry run must not insert any rows');
});

$t->test('Applying sample CSV twice is idempotent and stores UTC timestamps', static function () use ($t, $root, $pdo, $resetDb): void {
    $resetDb();

    $first = runProcess(sprintf(
        'php %s/bin/sync import --file %s/sample/enrolments_sample.csv --format=json',
        escapeshellarg($root),
        escapeshellarg($root),
    ));
    $t->assertSame(0, $first['exit'], $first['stderr']);

    $count = (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
    $t->assertSame(32, $count, '32 valid non-conflicting rows should be created');

    // Verify user13 O'Brien and user20 notes and UTC timestamp for user1
    $u1 = $pdo->query("SELECT to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS s FROM enrolments WHERE email = 'user1@example.com'")->fetch();
    $t->assertSame('2026-03-10T20:00:00Z', $u1['s'], 'NZDT local time must convert to UTC');

    $u20 = $pdo->query("SELECT notes FROM enrolments WHERE email = 'user20@example.com'")->fetch();
    $t->assertSame('Transferred from campus B; confirm with registrar.', $u20['notes']);

    // Second import must be completely unchanged
    $second = runProcess(sprintf(
        'php %s/bin/sync import --file %s/sample/enrolments_sample.csv --format=json',
        escapeshellarg($root),
        escapeshellarg($root),
    ));
    $t->assertSame(0, $second['exit'], $second['stderr']);
    $json2 = json_decode($second['stdout'], true, 512, JSON_THROW_ON_ERROR);

    $actions = array_count_values(array_column($json2['rows'], 'action'));
    $t->assertSame(32, $actions['unchanged'] ?? 0);
    $t->assertSame(0, $actions['create'] ?? 0);
    $t->assertSame(0, $actions['update'] ?? 0);
});

$t->test('In-file duplicate_in_file, stale_source, DB stale protection, and updates', static function () use ($t, $pdo, $resetDb): void {
    $resetDb();

    $tmpDir = sys_get_temp_dir();
    $csv1 = $tmpDir . '/enrol_test_1_' . bin2hex(random_bytes(4)) . '.csv';
    file_put_contents($csv1, implode("\n", [
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
        'alice@example.com,Alice,Smith,CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,active,2026-02-20T08:00:00',
        'ALICE@example.com,Alice,Smith,CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,active,2026-02-20T08:00:00', // duplicate_in_file
        'alice@example.com,Alice,Smith,CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,active,2026-02-10T08:00:00', // stale_source in file
        'alice@example.com,Alice,,CS101,teacher,2026-03-10T09:00:00,2026-11-10T17:00:00,active,2026-02-25T08:00:00',     // missing_field -> must NOT trigger role_conflict!
    ]) . "\n");

    $importer = new EnrolmentImporter($pdo, new CsvFileReader(), new RowValidator(new Normaliser()));
    $rows1 = [];
    $summary1 = $importer->run($csv1, false, static function (array $r) use (&$rows1): void {
        $rows1[$r['line']] = $r;
    });

    $t->assertSame(1, $summary1->create);
    $t->assertSame(3, $summary1->skip);
    $t->assertSame(0, $summary1->conflict);
    $t->assertSame('create', $rows1[1]['action']);
    $t->assertSame('duplicate_in_file', $rows1[2]['reason']);
    $t->assertSame('stale_source', $rows1[3]['reason']);
    $t->assertSame('missing_field', $rows1[4]['reason']);

    // Second file: older source_updated_at must NOT overwrite stored data; newer one MUST update.
    $csv2 = $tmpDir . '/enrol_test_2_' . bin2hex(random_bytes(4)) . '.csv';
    file_put_contents($csv2, implode("\n", [
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
        'alice@example.com,OldAlice,Smith,CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,suspended,2026-02-15T08:00:00',
    ]) . "\n");

    $rows2 = [];
    $importer->run($csv2, false, static function (array $r) use (&$rows2): void {
        $rows2[$r['line']] = $r;
    });
    $t->assertSame('skip', $rows2[1]['action']);
    $t->assertSame('stale_source', $rows2[1]['reason']);

    $stored = $pdo->query("SELECT first_name, status FROM enrolments WHERE email = 'alice@example.com'")->fetch();
    $t->assertSame('Alice', $stored['first_name']);
    $t->assertSame('active', $stored['status']);

    // Third file: newer source_updated_at updates status and name.
    $csv3 = $tmpDir . '/enrol_test_3_' . bin2hex(random_bytes(4)) . '.csv';
    file_put_contents($csv3, implode("\n", [
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
        'alice@example.com,Alice,Jones,CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,suspended,2026-02-25T08:00:00',
    ]) . "\n");

    $rows3 = [];
    $importer->run($csv3, false, static function (array $r) use (&$rows3): void {
        $rows3[$r['line']] = $r;
    });
    $t->assertSame('update', $rows3[1]['action']);
    $t->assertSame('ok', $rows3[1]['reason']);

    $stored2 = $pdo->query("SELECT last_name, status FROM enrolments WHERE email = 'alice@example.com'")->fetch();
    $t->assertSame('Jones', $stored2['last_name']);
    $t->assertSame('suspended', $stored2['status']);

    @unlink($csv1);
    @unlink($csv2);
    @unlink($csv3);
});

$t->test('CLI handles missing file and invalid arguments gracefully', static function () use ($t, $root): void {
    $missing = runProcess(sprintf('php %s/bin/sync import --file /nonexistent/file.csv', escapeshellarg($root)));
    $t->assertTrue($missing['exit'] !== 0, 'Missing file must exit non-zero');
    $t->assertTrue(str_contains($missing['stderr'], 'CSV error'), 'Should print clear CSV error');

    $badArg = runProcess(sprintf('php %s/bin/sync import --bogus', escapeshellarg($root)));
    $t->assertSame(2, $badArg['exit'], 'Unknown CLI flag must exit 2');
});

$t->test('Concurrent imports serialize cleanly without corrupting data', static function () use ($t, $root, $pdo, $resetDb): void {
    $resetDb();

    $cmd = sprintf(
        'php %s/bin/sync import --file %s/sample/enrolments_sample.csv --format=json',
        escapeshellarg($root),
        escapeshellarg($root),
    );

    $p1 = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    $t->assertTrue(is_resource($p1) && is_resource($p2), 'Both processes should spawn');

    fclose($pipes1[0]);
    fclose($pipes2[0]);
    $out1 = stream_get_contents($pipes1[1]) ?: '';
    $err1 = stream_get_contents($pipes1[2]) ?: '';
    $out2 = stream_get_contents($pipes2[1]) ?: '';
    $err2 = stream_get_contents($pipes2[2]) ?: '';
    fclose($pipes1[1]);
    fclose($pipes1[2]);
    fclose($pipes2[1]);
    fclose($pipes2[2]);

    $exit1 = proc_close($p1);
    $exit2 = proc_close($p2);

    $t->assertSame(0, $exit1, 'Process 1 failed: ' . $err1);
    $t->assertSame(0, $exit2, 'Process 2 failed: ' . $err2);

    $count = (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
    $t->assertSame(32, $count, 'Exactly 32 rows should exist after concurrent imports');
});

$t->test('MCP server enforces preview_import token before apply_import', static function () use ($t, $pdo, $resetDb): void {
    $resetDb();

    $csv = sys_get_temp_dir() . '/enrol_mcp_' . bin2hex(random_bytes(4)) . '.csv';
    file_put_contents($csv, implode("\n", [
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
        'mcp@example.com,Mcp,User,CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,active,2026-02-20T08:00:00',
    ]) . "\n");

    $importer = new EnrolmentImporter($pdo, new CsvFileReader(), new RowValidator(new Normaliser()));
    $mcp = new McpServer($importer);

    // 1. Refuse apply without token
    $noToken = $mcp->handleRequest([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'apply_import', 'arguments' => ['file_path' => $csv]],
    ]);
    $t->assertSame(true, $noToken['result']['isError']);

    // 2. Preview issues token without modifying DB
    $preview = $mcp->handleRequest([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'preview_import', 'arguments' => ['file_path' => $csv]],
    ]);
    $t->assertSame(false, $preview['result']['isError']);
    $previewPayload = json_decode($preview['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    $token = (string) $previewPayload['token'];
    $t->assertTrue($token !== '', 'Token must be issued');
    $t->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

    // 3. Apply with valid token succeeds
    $apply = $mcp->handleRequest([
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => ['name' => 'apply_import', 'arguments' => ['file_path' => $csv, 'token' => $token]],
    ]);
    $t->assertSame(false, $apply['result']['isError']);
    $t->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

    // 4. Reusing consumed token is refused
    $replay = $mcp->handleRequest([
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/call',
        'params' => ['name' => 'apply_import', 'arguments' => ['file_path' => $csv, 'token' => $token]],
    ]);
    $t->assertSame(true, $replay['result']['isError']);

    @unlink($csv);
});

$t->test('200,000-row CSV dry-run completes within PHP memory_limit=128M', static function () use ($t, $root, $resetDb): void {
    $resetDb();

    $bigCsv = sys_get_temp_dir() . '/enrol_200k_' . bin2hex(random_bytes(4)) . '.csv';
    $outJson = sys_get_temp_dir() . '/enrol_200k_' . bin2hex(random_bytes(4)) . '.json';

    $fh = fopen($bigCsv, 'wb');
    if ($fh === false) {
        throw new \RuntimeException('Unable to create 200k benchmark CSV');
    }
    fwrite($fh, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");
    for ($i = 1; $i <= 200000; $i++) {
        fwrite($fh, "user{$i}@example.com,First{$i},Last{$i},CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,active,2026-02-10T08:00:00\n");
    }
    fclose($fh);

    $start = microtime(true);
    $res = runProcess(sprintf(
        'php -d memory_limit=128M %s/bin/sync import --file %s --dry-run --format=json > %s',
        escapeshellarg($root),
        escapeshellarg($bigCsv),
        escapeshellarg($outJson),
    ));
    $elapsed = microtime(true) - $start;

    $t->assertSame(0, $res['exit'], '200k dry-run failed: ' . $res['stderr']);
    $t->assertTrue(is_file($outJson) && filesize($outJson) > 5_000_000, 'JSON output should contain 200k rows');

    // Verify start and end of JSON stream without loading whole file into memory.
    $rf = fopen($outJson, 'rb');
    $head = fread($rf, 64);
    fseek($rf, -64, SEEK_END);
    $tail = fread($rf, 64);
    fclose($rf);

    $t->assertTrue(str_starts_with((string) $head, '{"rows":[{"line":1,"action":"create","reason":"ok"}'), 'Unexpected JSON prefix');
    $t->assertTrue(str_contains((string) $tail, '{"line":200000,"action":"create","reason":"ok"}]}'), 'Unexpected JSON suffix');

    echo sprintf("       (200,000 rows dry-run finished in %.2fs under memory_limit=128M)\n", $elapsed);

    @unlink($bigCsv);
    @unlink($outJson);
});

$t->test('Persisted preview cache serves filtered queries and rejects without re-parsing CSV', static function () use ($t, $root, $pdo, $resetDb): void {
    $resetDb();

    $importer = new EnrolmentImporter($pdo, new CsvFileReader(), new RowValidator(new Normaliser()));
    $uploadId = bin2hex(random_bytes(16));
    $summary = $importer->persistPreview($root . '/sample/enrolments_sample.csv', $uploadId);

    $t->assertSame(36, $summary->total);
    $t->assertSame(32, $summary->create);
    $t->assertSame(2, $summary->skip);
    $t->assertSame(2, $summary->conflict);

    // Persisting preview must NOT write to enrolments table
    $t->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

    $filtered = $importer->queryPersistedPreview($uploadId, ['action' => 'conflict', 'limit' => 50, 'offset' => 0], false);
    $t->assertSame(2, $filtered['filtered_total']);
    $t->assertSame(2, count($filtered['rows']));

    $rejects = [];
    $importer->streamPersistedRejects($uploadId, static function (array $row) use (&$rejects): void {
        $rejects[] = $row;
    });
    $t->assertSame(4, count($rejects));
});

$t->test('500,000-row CSV dry-run completes within PHP memory_limit=128M', static function () use ($t, $root, $resetDb): void {
    $resetDb();

    $bigCsv = sys_get_temp_dir() . '/enrol_500k_' . bin2hex(random_bytes(4)) . '.csv';
    $outJson = sys_get_temp_dir() . '/enrol_500k_' . bin2hex(random_bytes(4)) . '.json';

    $fh = fopen($bigCsv, 'wb');
    if ($fh === false) {
        throw new \RuntimeException('Unable to create 500k benchmark CSV');
    }
    fwrite($fh, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");
    for ($i = 1; $i <= 500000; $i++) {
        fwrite($fh, "user{$i}@example.com,First{$i},Last{$i},CS101,student,2026-03-10T09:00:00,2026-11-10T17:00:00,active,2026-02-10T08:00:00\n");
    }
    fclose($fh);

    $start = microtime(true);
    $res = runProcess(sprintf(
        'php -d memory_limit=128M %s/bin/sync import --file %s --dry-run --format=json > %s',
        escapeshellarg($root),
        escapeshellarg($bigCsv),
        escapeshellarg($outJson),
    ));
    $elapsed = microtime(true) - $start;

    $t->assertSame(0, $res['exit'], '500k dry-run failed: ' . $res['stderr']);
    $rf = fopen($outJson, 'rb');
    fseek($rf, -64, SEEK_END);
    $tail = fread($rf, 64);
    fclose($rf);
    $t->assertTrue(str_contains((string) $tail, '{"line":500000,"action":"create","reason":"ok"}]}'), 'Unexpected 500k JSON suffix');

    echo sprintf("       (500,000 rows dry-run finished in %.2fs under memory_limit=128M)\n", $elapsed);

    @unlink($bigCsv);
    @unlink($outJson);
});

exit($t->summary());
