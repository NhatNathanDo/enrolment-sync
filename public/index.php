<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use App\Config\DatabaseConfig;
use App\Database\Connection;
use App\Database\SchemaManager;
use App\Http\ApiController;
use App\Http\UploadStore;
use App\Import\CsvFileReader;
use App\Import\EnrolmentImporter;
use App\Import\Normaliser;
use App\Import\RowValidator;

// Security headers.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Cache-Control: no-store');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

// Strict CORS allow-list (never wildcard).
$allowedOrigin = getenv('CORS_ORIGIN') ?: 'http://localhost:5173';
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($requestOrigin !== '' && $requestOrigin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

// TODO(security): Add authentication (OIDC/OAuth2) and API rate limiting before exposing beyond local development.
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

try {
    $pdo = Connection::create(DatabaseConfig::fromEnv());
    (new SchemaManager($pdo))->createSchema();

    $importer = new EnrolmentImporter(
        $pdo,
        new CsvFileReader(),
        new RowValidator(new Normaliser()),
    );
    $controller = new ApiController($pdo, $importer, new UploadStore());

    if ($method === 'GET' && $path === '/api/health') {
        $controller->health();
        exit;
    }

    if ($method === 'POST' && $path === '/api/imports/preview') {
        $controller->preview();
        exit;
    }

    if ($method === 'GET' && preg_match('#^/api/imports/([a-f0-9]{32})/rows$#', $path, $m) === 1) {
        $controller->previewRows($m[1]);
        exit;
    }

    if ($method === 'POST' && preg_match('#^/api/imports/([a-f0-9]{32})/refresh$#', $path, $m) === 1) {
        $controller->refreshPreview($m[1]);
        exit;
    }

    if ($method === 'POST' && preg_match('#^/api/imports/([a-f0-9]{32})/apply$#', $path, $m) === 1) {
        $controller->apply($m[1]);
        exit;
    }

    if ($method === 'GET' && preg_match('#^/api/imports/([a-f0-9]{32})/rejects\.csv$#', $path, $m) === 1) {
        $controller->rejectsCsv($m[1]);
        exit;
    }

    if ($method === 'GET' && $path === '/api/enrolments') {
        $controller->listEnrolments();
        exit;
    }

    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Not found.']);
} catch (\Throwable $e) {
    error_log(sprintf('[enrolment-sync] Unhandled error: %s', $e->getMessage()));
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'An internal server error occurred.']);
}
