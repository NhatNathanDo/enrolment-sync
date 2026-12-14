# Enrolment Sync

An enrolment synchronisation tool that loads SIS CSV exports into PostgreSQL 16 through a **CLI**, **HTTP API**, **React + TypeScript Web UI**, and **stdio MCP server**, all sharing a single streaming PHP 8.4 import core.

## Architecture

```
CSV Input ──▶ CsvFileReader (stream) ──▶ RowValidator & Normaliser
                                                │
                                                ▼ (batched 500 rows)
                                   PostgreSQL TEMP TABLE (import_staging)
                                                │
                         ┌──────────────────────┼──────────────────────┐
                         ▼                      ▼                      ▼
              1. role_conflict_in_file   2. duplicate/stale_source   3. Diff vs enrolments
                                                │
                         ┌──────────────────────┴──────────────────────┐
                         ▼                                             ▼
                  --dry-run (ROLLBACK)                     Apply (pg_advisory_xact_lock + COMMIT)
```

- **Shared Import Core (`src/Import/`)**: Streams CSV files line-by-line, normalises emails/names/course codes, converts `Pacific/Auckland` local timestamps to UTC, stages rows into a session-local PostgreSQL `TEMP TABLE`, classifies every row in SQL, and streams results back via a PostgreSQL cursor. This handles 200,000+ rows well inside PHP's `memory_limit=128M`.
- **CLI (`bin/sync`)**: Schema creation and streaming import / dry-run (`text` or `json`).
- **HTTP API (`public/index.php`, `src/Http/`)**: Preview upload, filtered/paginated preview rows, preview-token-gated apply, and streaming `rejects.csv` download.
- **Web UI (`web/`)**: React + TypeScript (Vite) interface for uploading CSVs, filtering the diff preview, inspecting field-level update diffs, applying imports, and downloading `rejects.csv`.
- **MCP Server (`bin/mcp-server`, `src/Mcp/`)**: Stdio JSON-RPC 2.0 server exposing `preview_import` and `apply_import`, enforcing that `apply_import` cannot run without a single-use cryptographic token issued by `preview_import` for the exact unmodified file.

## Quick Start (Docker Compose)

```bash
docker compose up --build
```

Services started:
- **PostgreSQL 16**: `localhost:5432`
- **PHP 8.4 HTTP API**: `http://localhost:8000` (automatically runs `php bin/sync create-schema` on startup)
- **React + Vite Web UI**: `http://localhost:5173`

## Configuration

All database and server settings are read from environment variables (never hard-coded):

| Variable | Default | Description |
| --- | --- | --- |
| `DB_HOST` | `127.0.0.1` | PostgreSQL hostname (`db` inside Docker) |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | PostgreSQL database name |
| `DB_USER` | `sync` | PostgreSQL username |
| `DB_PASSWORD` | `""` | PostgreSQL password |
| `CORS_ORIGIN` | `http://localhost:5173` | Allowed frontend origin for CORS |
| `UPLOAD_DIR` | `/tmp/enrolment-sync-uploads` | Non-webroot directory for temporary uploaded CSVs |

## CLI Usage

Create or verify the PostgreSQL schema:

```bash
php bin/sync create-schema
```

Run a dry-run preview (does not modify the database) with JSON output:

```bash
php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

Run a dry-run preview with human-readable output:

```bash
php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=text
```

Apply an import to PostgreSQL:

```bash
php bin/sync import --file sample/enrolments_sample.csv
```

With Docker Compose:

```bash
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

## HTTP API Endpoints

- `GET /api/health` — Database connectivity check.
- `POST /api/imports/preview` — Multipart upload (`file`) returning `upload_id`, `preview_token`, `summary`, and first page of `rows`.
- `GET /api/imports/{uploadId}/rows?action=&reason=&search=&page=1&limit=50` — Filter and paginate preview rows.
- `POST /api/imports/{uploadId}/apply` — JSON body `{"preview_token":"..."}` to apply the previewed import.
- `GET /api/imports/{uploadId}/rejects.csv` — Download all `skip` and `conflict` rows as CSV with line numbers and reasons.
- `GET /api/enrolments?page=1&limit=50` — Paginated list of stored enrolments.

## MCP Server (Optional Extra)

Start the stdio MCP server:

```bash
php bin/mcp-server
```

Exposed tools:
- `preview_import(file_path, limit?)` — Runs a dry-run preview and returns a single-use `token` bound to the file's real path and SHA-256 hash.
- `apply_import(file_path, token)` — Refuses to run unless given the exact valid token issued by `preview_import` for the same unmodified file.

## Running Tests

Run the automated test suite (unit tests, PostgreSQL integration tests, concurrency test, MCP server test, and 200,000-row `memory_limit=128M` benchmark):

```bash
php tests/run.php
```

Frontend typecheck and production build:

```bash
cd web && npm install && npm run typecheck && npm run build
```
