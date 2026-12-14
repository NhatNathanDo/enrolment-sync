<?php

declare(strict_types=1);

namespace App\Cli;

use App\Config\DatabaseConfig;
use App\Database\Connection;
use App\Database\SchemaManager;
use App\Import\CsvException;
use App\Import\CsvFileReader;
use App\Import\EnrolmentImporter;
use App\Import\Normaliser;
use App\Import\RowValidator;

final class SyncCommand
{
    /**
     * @param list<string> $argv
     * @param resource $stdout
     * @param resource $stderr
     */
    public function run(array $argv, $stdout, $stderr): int
    {
        $args = array_slice($argv, 1);
        if ($args === [] || in_array($args[0], ['-h', '--help', 'help'], true)) {
            $this->printUsage($stdout);
            return 0;
        }

        $subcommand = array_shift($args);

        return match ($subcommand) {
            'create-schema' => $this->handleCreateSchema($args, $stdout, $stderr),
            'import' => $this->handleImport($args, $stdout, $stderr),
            default => $this->fail($stderr, sprintf('Unknown command: %s', $subcommand), 2),
        };
    }

    /**
     * @param list<string> $args
     * @param resource $stdout
     * @param resource $stderr
     */
    private function handleCreateSchema(array $args, $stdout, $stderr): int
    {
        if ($args !== []) {
            return $this->fail($stderr, 'create-schema does not accept any arguments.', 2);
        }

        try {
            $pdo = Connection::create(DatabaseConfig::fromEnv());
            $schema = new SchemaManager($pdo);
            $schema->createSchema();
            fwrite($stdout, "Schema created successfully.\n");
            return 0;
        } catch (\Throwable $e) {
            return $this->fail($stderr, sprintf('Database error: %s', $e->getMessage()), 1);
        }
    }

    /**
     * @param list<string> $args
     * @param resource $stdout
     * @param resource $stderr
     */
    private function handleImport(array $args, $stdout, $stderr): int
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];

            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($arg === '--file') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    return $this->fail($stderr, 'Missing value for --file.', 2);
                }
                $file = $args[++$i];
                continue;
            }

            if (str_starts_with($arg, '--file=')) {
                $file = substr($arg, strlen('--file='));
                continue;
            }

            if ($arg === '--format') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    return $this->fail($stderr, 'Missing value for --format.', 2);
                }
                $format = $args[++$i];
                continue;
            }

            if (str_starts_with($arg, '--format=')) {
                $format = substr($arg, strlen('--format='));
                continue;
            }

            return $this->fail($stderr, sprintf('Unknown option: %s', $arg), 2);
        }

        if ($file === null || trim($file) === '') {
            return $this->fail($stderr, 'Missing required option: --file <csv>', 2);
        }

        if (!in_array($format, ['json', 'text'], true)) {
            return $this->fail($stderr, sprintf('Invalid --format "%s"; expected json or text.', $format), 2);
        }

        try {
            $pdo = Connection::create(DatabaseConfig::fromEnv());
            $importer = new EnrolmentImporter(
                $pdo,
                new CsvFileReader(),
                new RowValidator(new Normaliser()),
            );

            if ($format === 'json') {
                fwrite($stdout, '{"rows":[');
                $first = true;
                $importer->run(
                    csvPath: $file,
                    dryRun: $dryRun,
                    onRow: static function (array $row) use ($stdout, &$first): void {
                        if (!$first) {
                            fwrite($stdout, ',');
                        }
                        $first = false;
                        fwrite($stdout, json_encode([
                            'line' => (int) $row['line'],
                            'action' => (string) $row['action'],
                            'reason' => (string) $row['reason'],
                        ], JSON_THROW_ON_ERROR));
                    },
                    includeDetails: false,
                );
                fwrite($stdout, "]}\n");
                return 0;
            }

            $issues = [];
            $maxIssuesToPrint = 50;
            $summary = $importer->run(
                csvPath: $file,
                dryRun: $dryRun,
                onRow: static function (array $row) use (&$issues, $maxIssuesToPrint): void {
                    if (count($issues) < $maxIssuesToPrint) {
                        $issues[] = $row;
                    }
                },
                filter: ['only_rejects' => true],
                includeDetails: true,
            );

            $mode = $dryRun ? 'DRY RUN (no database changes)' : 'APPLIED';
            fwrite($stdout, sprintf("Enrolment Sync [%s]\n", $mode));
            fwrite($stdout, sprintf("File:      %s\n", $file));
            fwrite($stdout, sprintf("Total:     %d\n", $summary->total));
            fwrite($stdout, sprintf("Create:    %d\n", $summary->create));
            fwrite($stdout, sprintf("Update:    %d\n", $summary->update));
            fwrite($stdout, sprintf("Unchanged: %d\n", $summary->unchanged));
            fwrite($stdout, sprintf("Skip:      %d\n", $summary->skip));
            fwrite($stdout, sprintf("Conflict:  %d\n", $summary->conflict));

            if ($issues !== []) {
                fwrite($stdout, "\nSkipped / Conflicted rows:\n");
                foreach ($issues as $issue) {
                    fwrite($stdout, sprintf(
                        "  Line %d [%s / %s]: %s\n",
                        (int) $issue['line'],
                        (string) $issue['action'],
                        (string) $issue['reason'],
                        (string) ($issue['detail'] ?? ''),
                    ));
                }
                $totalIssues = $summary->skip + $summary->conflict;
                if ($totalIssues > $maxIssuesToPrint) {
                    fwrite($stdout, sprintf("  ... and %d more.\n", $totalIssues - $maxIssuesToPrint));
                }
            }

            return 0;
        } catch (CsvException $e) {
            return $this->fail($stderr, sprintf('CSV error: %s', $e->getMessage()), 1);
        } catch (\PDOException $e) {
            return $this->fail($stderr, sprintf('Database error: %s', $e->getMessage()), 1);
        } catch (\Throwable $e) {
            return $this->fail($stderr, sprintf('Error: %s', $e->getMessage()), 1);
        }
    }

    /**
     * @param resource $stream
     */
    private function printUsage($stream): void
    {
        fwrite($stream, <<<'TXT'
Usage:
  php bin/sync create-schema
  php bin/sync import --file <csv> [--dry-run] [--format=json|text]

TXT);
    }

    /**
     * @param resource $stderr
     */
    private function fail($stderr, string $message, int $code): int
    {
        fwrite($stderr, $message . "\n");
        return $code;
    }
}
