# Design Decisions & Ambiguities

This document records every ambiguity or tension identified in the challenge brief and how this implementation resolves it.

## 1. "File is the source of truth" vs. "Files come from several exporting systems"
- **Ambiguity:** The brief states both *"The file is the source of truth: after an import, the database must match the file"* and *"Files come from several exporting systems."* If an enrolment exists in PostgreSQL from System A and is absent from a CSV exported by System B, deleting absent rows would wipe System A's enrolments.
- **Decision:** Imports are **non-destructive upserts** keyed on `(email, course_code)`. Every valid non-stale row in the file is brought into exact alignment with the database (`create` / `update` / `unchanged`), while rows not mentioned in the file are left untouched. If full-snapshot deletion is ever required, it should be an explicit opt-in flag scoped to a source system identifier.

## 2. Extra `notes` column in `sample/enrolments_sample.csv`
- **Ambiguity:** The brief lists 9 columns (`email` through `source_updated_at`), while `sample/enrolments_sample.csv` includes a 10th column, `notes` (populated on line 21).
- **Decision:** The 9 documented columns are required in the CSV header; `notes` is treated as an optional column (defaulting to `''` when absent or empty) and persisted in `enrolments.notes`. Any other unknown extra columns from external SIS exports are ignored rather than causing the file to fail.

## 3. Natural key of an enrolment & role changes across imports
- **Ambiguity:** The brief specifies that `role_conflict_in_file` triggers when two rows in the same file share `(email, course_code)` with different roles, implying one active role per person per course. It does not explicitly say what happens when a *later* file changes a user's role for a course already in the database.
- **Decision:** The `enrolments` table enforces `UNIQUE (email, course_code)`. Within a single file, conflicting roles for the same `(email, course_code)` mark **every** such row as `conflict` (`role_conflict_in_file`) and none of them are written. Across separate imports, if a newer file (`source_updated_at >= stored`) changes the role for an existing `(email, course_code)`, it is classified as `update` (`ok`).

## 4. Duplicate rows in the same file when the later row has a newer `source_updated_at`
- **Ambiguity:** The brief defines:
  - `duplicate_in_file`: *"a later row with the same email, course and role as an earlier row in the same file. The first occurrence wins and the later row is skipped."*
  - `stale_source`: *"as above, but the later row has an older source_updated_at than the earlier row. The later row is skipped."*
  It does not state whether a later row with a *newer* `source_updated_at` should supersede the earlier row or still lose under "first occurrence wins".
- **Decision:** Strictly follow *"The first occurrence wins and the later row is skipped"*: for matching `(email, course_code, role)` within a file, the earliest line wins; any later line is skipped as `stale_source` if its `source_updated_at` is older than the first occurrence, or `duplicate_in_file` otherwise (equal or newer).

## 5. Equal `source_updated_at` against stored database record
- **Ambiguity:** The rule says *"if `source_updated_at` is older than the stored value, keep the stored value."*
- **Decision:**
  - `incoming < stored` → `skip` (`stale_source`).
  - `incoming == stored` and all stored fields match → `unchanged` (`ok`) — guarantees idempotency when re-importing the same file.
  - `incoming >= stored` and any field differs → `update` (`ok`).

## 6. Display name & field normalisation
- **Ambiguity:** *"Normalise display names before saving"* and *"Store email addresses normalised."*
- **Decision:**
  - **Email:** Trim whitespace, apply Unicode NFC normalisation, and lowercase (`mb_strtolower(..., 'UTF-8')`).
  - **Display names (`first_name`, `last_name`):** Trim leading/trailing whitespace, collapse internal runs of whitespace to a single space, and apply Unicode NFC normalisation. Internal casing is intentionally preserved so names such as `O'Brien` (line 14 of the sample file), `McDonald`, or `de Vries` are not mangled by naive title-casing.
  - **Course code:** Trim, remove internal whitespace, and uppercase.
  - **Role & status:** Trim and lowercase before allow-list validation.

## 7. Invalid `role`, invalid `status`, and malformed CSV rows
- **Ambiguity:** The brief lists 8 reason codes (`ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`) and also requires rejecting invalid values and malformed CSV rows.
- **Decision:** Validation checks run first and skip invalid rows before any cross-row checks. For values outside the allowed `role` or `status` enums, or rows whose column count does not match the header, the importer classifies them as `skip` with explicit reason codes (`invalid_role`, `invalid_status`, `malformed_row`) and descriptive detail messages rather than misreporting them under an unrelated code.

## 8. `Pacific/Auckland` local timestamps & DST transitions
- **Ambiguity:** Input timestamps are institution-local (`Pacific/Auckland`) without an offset.
- **Decision:** Each timestamp is strictly validated (regex + `checkdate` to reject calendar rollovers like `2026-02-30`), parsed using `new DateTimeZone('Pacific/Auckland')`, and converted to UTC for storage in PostgreSQL `TIMESTAMPTZ`. If an input timestamp already includes an explicit offset (e.g. `Z` or `+13:00`), that offset is respected and converted to UTC. `ends_at == starts_at` is allowed; strictly `ends_at < starts_at` fails with `ends_before_start`.

## 9. Handling 200,000 rows within `PHP memory_limit=128M`
- **Decision:** Rather than holding 200,000 rows in PHP arrays for cross-row conflict/duplicate detection and diffing, `EnrolmentImporter` streams the CSV via a generator in batches of 500 rows into a session-local PostgreSQL `TEMP TABLE import_staging (...) ON COMMIT DROP`, performs all set-based classification and diffing in SQL, and streams results back through a PostgreSQL cursor (`FETCH 2000`). Peak PHP memory stays well under 25 MB even for 200,000 rows, while `--dry-run` rolls back the transaction so persistent tables are never modified.

## 10. Concurrency control
- **Decision:** Applying an import acquires a transaction-scoped PostgreSQL advisory lock (`pg_advisory_xact_lock`) before diffing against `enrolments` and writing changes. Two concurrent imports serialize cleanly without deadlocks, lost updates, or partial writes.
