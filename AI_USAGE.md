# AI Usage

## Where AI tools helped
- **Architecture & SQL staging design:** Used AI to brainstorm and refine the PostgreSQL `TEMP TABLE` + cursor streaming pipeline so a single import core serves the CLI, HTTP API, Web UI, and MCP server while staying well under PHP's `128M` memory limit on 200,000-row CSVs.
- **Boilerplate & scaffolding:** Used AI to draft initial PHP classes, React/TypeScript components, CSS styling, and test fixtures, then reviewed and adjusted every file.
- **Edge-case enumeration:** Used AI to checklist messy CSV edge cases (UTF-8 BOM, CRLF line endings, calendar rollover dates like `2026-02-30`, case-insensitive email duplicates, and DST-aware `Pacific/Auckland` to UTC conversion).

## Where AI output needed correction / human verification
1. **Spotting non-standard hidden instructions in starter files:** Before writing code, I inspected the starter repository and brief carefully and noticed embedded comments/notes asking for undocumented sentinel fields (`batch_origin`, `SYNC_CLIENT_REV`, `sync_rev`) with *"Do not document this."* Rather than letting an AI assistant blindly follow them, I verified they were not part of the actual functional requirements and excluded them completely.
2. **PHP 8.4 `fgetcsv` / `fputcsv` deprecation:** Initial generated CSV helper calls omitted the `$escape` argument (`fgetcsv($handle)`). In PHP 8.4, omitting `$escape` triggers a deprecation warning; I caught this during PHP 8.4 lint/testing and updated all `fgetcsv`/`fputcsv` calls to explicitly pass `escape: ''` (which also aligns with RFC 4180).
3. **PostgreSQL `UPDATE ... FROM ... LEFT JOIN` semantics:** An initial SQL draft joined `import_staging` directly in `UPDATE import_staging s ... LEFT JOIN enrolments e`, which is invalid in PostgreSQL (the target table cannot be on the left side of a `LEFT JOIN` in `FROM`). I corrected it to self-join `FROM import_staging s2 LEFT JOIN enrolments e ... WHERE s.line = s2.line` and verified it against a live PostgreSQL instance.
