import { useEffect, useState, type ChangeEvent, type FormEvent } from 'react';
import { applyImport, fetchPreviewRows, getRejectsCsvUrl, uploadPreview } from './api';
import type { ActionType, ApplyResponse, PreviewResponse, PreviewRow, RowFilters } from './types';

const ACTION_OPTIONS: ActionType[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];

const REASON_OPTIONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
  'invalid_role',
  'invalid_status',
  'malformed_row',
];

function computeFieldDiffs(row: PreviewRow): string[] {
  if (row.action !== 'update' || !row.existing) {
    return [];
  }

  const fields: Array<{ key: keyof PreviewRow & keyof NonNullable<PreviewRow['existing']>; label: string }> = [
    { key: 'first_name', label: 'first_name' },
    { key: 'last_name', label: 'last_name' },
    { key: 'role', label: 'role' },
    { key: 'status', label: 'status' },
    { key: 'starts_at', label: 'starts_at' },
    { key: 'ends_at', label: 'ends_at' },
    { key: 'source_updated_at', label: 'source_updated_at' },
    { key: 'notes', label: 'notes' },
  ];

  const diffs: string[] = [];
  for (const { key, label } of fields) {
    const prev = row.existing[key] ?? '';
    const next = row[key] ?? '';
    if (prev !== next) {
      diffs.push(`${label}: "${prev}" -> "${next}"`);
    }
  }
  return diffs;
}

export function App() {
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [previewToken, setPreviewToken] = useState<string | null>(null);
  const [applyResult, setApplyResult] = useState<ApplyResponse | null>(null);
  const [loading, setLoading] = useState(false);
  const [applying, setApplying] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const [filters, setFilters] = useState<RowFilters>({
    action: '',
    reason: '',
    search: '',
    page: 1,
    limit: 50,
  });

  const handleFileChange = (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0] ?? null;
    setSelectedFile(file);
    setError(null);
  };

  const handleUploadSubmit = async (event: FormEvent) => {
    event.preventDefault();
    if (!selectedFile) {
      setError('Please choose a CSV file first.');
      return;
    }

    setLoading(true);
    setError(null);
    setApplyResult(null);

    try {
      const data = await uploadPreview(selectedFile);
      setPreview(data);
      setPreviewToken(data.preview_token ?? null);
      setFilters({ action: '', reason: '', search: '', page: 1, limit: 50 });
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to preview CSV.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (!preview?.upload_id) {
      return;
    }

    let cancelled = false;
    const uploadId = preview.upload_id;

    const loadRows = async () => {
      setLoading(true);
      setError(null);
      try {
        const data = await fetchPreviewRows(uploadId, filters);
        if (!cancelled) {
          setPreview((prev) => (prev ? { ...prev, ...data } : data));
        }
      } catch (err) {
        if (!cancelled) {
          setError(err instanceof Error ? err.message : 'Failed to filter preview rows.');
        }
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    };

    void loadRows();

    return () => {
      cancelled = true;
    };
  }, [preview?.upload_id, filters.action, filters.reason, filters.search, filters.page, filters.limit]);

  const handleApply = async () => {
    if (!preview || !previewToken) {
      return;
    }
    setApplying(true);
    setError(null);

    try {
      const result = await applyImport(preview.upload_id, previewToken);
      setApplyResult(result);
      setPreviewToken(null);
      setPreview((prev) => (prev ? { ...prev, applied: true } : prev));
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to apply import.');
    } finally {
      setApplying(false);
    }
  };

  const totalPages = preview ? Math.max(1, Math.ceil(preview.filtered_total / filters.limit)) : 1;
  const rejectCount = preview ? preview.summary.skip + preview.summary.conflict : 0;

  return (
    <div className="container">
      <header className="header">
        <h1>Enrolment Sync</h1>
        <p className="subtitle">
          Upload a SIS enrolment CSV to preview changes, review validation issues, and apply updates to PostgreSQL.
        </p>
      </header>

      <section className="card upload-section">
        <form onSubmit={handleUploadSubmit} className="upload-form">
          <label className="file-label" htmlFor="csv-file">
            CSV File
          </label>
          <input
            id="csv-file"
            type="file"
            accept=".csv,text/csv"
            onChange={handleFileChange}
            disabled={loading || applying}
          />
          <button type="submit" className="btn btn-primary" disabled={!selectedFile || loading || applying}>
            {loading ? 'Processing...' : 'Preview Import'}
          </button>
        </form>
      </section>

      {error && (
        <div className="banner banner-error" role="alert">
          {error}
        </div>
      )}

      {applyResult && (
        <div className="banner banner-success" role="status">
          <strong>Import applied ({applyResult.filename}):</strong>{' '}
          {applyResult.summary.create} created, {applyResult.summary.update} updated,{' '}
          {applyResult.summary.unchanged} unchanged, {applyResult.summary.skip} skipped,{' '}
          {applyResult.summary.conflict} conflicts.
        </div>
      )}

      {preview && (
        <>
          <section className="summary-grid" aria-label="Import summary">
            <button
              type="button"
              className={`summary-card ${filters.action === '' ? 'active' : ''}`}
              onClick={() => setFilters((f) => ({ ...f, action: '', page: 1 }))}
            >
              <span className="summary-label">Total</span>
              <span className="summary-value">{preview.summary.total}</span>
            </button>
            <button
              type="button"
              className={`summary-card card-create ${filters.action === 'create' ? 'active' : ''}`}
              onClick={() => setFilters((f) => ({ ...f, action: 'create', page: 1 }))}
            >
              <span className="summary-label">Create</span>
              <span className="summary-value">{preview.summary.create}</span>
            </button>
            <button
              type="button"
              className={`summary-card card-update ${filters.action === 'update' ? 'active' : ''}`}
              onClick={() => setFilters((f) => ({ ...f, action: 'update', page: 1 }))}
            >
              <span className="summary-label">Update</span>
              <span className="summary-value">{preview.summary.update}</span>
            </button>
            <button
              type="button"
              className={`summary-card card-unchanged ${filters.action === 'unchanged' ? 'active' : ''}`}
              onClick={() => setFilters((f) => ({ ...f, action: 'unchanged', page: 1 }))}
            >
              <span className="summary-label">Unchanged</span>
              <span className="summary-value">{preview.summary.unchanged}</span>
            </button>
            <button
              type="button"
              className={`summary-card card-skip ${filters.action === 'skip' ? 'active' : ''}`}
              onClick={() => setFilters((f) => ({ ...f, action: 'skip', page: 1 }))}
            >
              <span className="summary-label">Skip</span>
              <span className="summary-value">{preview.summary.skip}</span>
            </button>
            <button
              type="button"
              className={`summary-card card-conflict ${filters.action === 'conflict' ? 'active' : ''}`}
              onClick={() => setFilters((f) => ({ ...f, action: 'conflict', page: 1 }))}
            >
              <span className="summary-label">Conflict</span>
              <span className="summary-value">{preview.summary.conflict}</span>
            </button>
          </section>

          <section className="card actions-bar">
            <div className="filters">
              <select
                aria-label="Filter by action"
                value={filters.action}
                onChange={(e) => setFilters((f) => ({ ...f, action: e.target.value, page: 1 }))}
              >
                <option value="">All actions</option>
                {ACTION_OPTIONS.map((action) => (
                  <option key={action} value={action}>
                    {action}
                  </option>
                ))}
              </select>

              <select
                aria-label="Filter by reason"
                value={filters.reason}
                onChange={(e) => setFilters((f) => ({ ...f, reason: e.target.value, page: 1 }))}
              >
                <option value="">All reasons</option>
                {REASON_OPTIONS.map((reason) => (
                  <option key={reason} value={reason}>
                    {reason}
                  </option>
                ))}
              </select>

              <input
                type="search"
                aria-label="Search rows"
                placeholder="Search email, name, course..."
                value={filters.search}
                onChange={(e) => setFilters((f) => ({ ...f, search: e.target.value, page: 1 }))}
              />
            </div>

            <div className="action-buttons">
              {rejectCount > 0 && (
                <a
                  href={getRejectsCsvUrl(preview.upload_id)}
                  download="rejects.csv"
                  className="btn btn-secondary"
                >
                  Download rejects.csv ({rejectCount})
                </a>
              )}

              <button
                type="button"
                className="btn btn-success"
                onClick={handleApply}
                disabled={applying || !previewToken || preview.applied}
              >
                {applying
                  ? 'Applying...'
                  : preview.applied
                    ? 'Applied'
                    : `Apply Import (${preview.summary.create + preview.summary.update} changes)`}
              </button>
            </div>
          </section>

          <section className="card table-wrapper">
            <div className="table-meta">
              <span>
                Showing {preview.rows.length} of {preview.filtered_total} matching rows (file: {preview.filename})
              </span>
              <div className="pagination">
                <button
                  type="button"
                  className="btn btn-small"
                  disabled={filters.page <= 1 || loading}
                  onClick={() => setFilters((f) => ({ ...f, page: Math.max(1, f.page - 1) }))}
                >
                  Previous
                </button>
                <span>
                  Page {filters.page} / {totalPages}
                </span>
                <button
                  type="button"
                  className="btn btn-small"
                  disabled={filters.page >= totalPages || loading}
                  onClick={() => setFilters((f) => ({ ...f, page: Math.min(totalPages, f.page + 1) }))}
                >
                  Next
                </button>
              </div>
            </div>

            <table className="preview-table">
              <thead>
                <tr>
                  <th>Line</th>
                  <th>Action</th>
                  <th>Reason</th>
                  <th>Email</th>
                  <th>Name</th>
                  <th>Course</th>
                  <th>Role / Status</th>
                  <th>Window (UTC)</th>
                  <th>Details / Diff</th>
                </tr>
              </thead>
              <tbody>
                {preview.rows.length === 0 ? (
                  <tr>
                    <td colSpan={9} className="empty-cell">
                      No rows match the current filter.
                    </td>
                  </tr>
                ) : (
                  preview.rows.map((row) => {
                    const diffs = computeFieldDiffs(row);
                    return (
                      <tr key={row.line} className={`row-${row.action}`}>
                        <td>{row.line}</td>
                        <td>
                          <span className={`badge badge-${row.action}`}>{row.action}</span>
                        </td>
                        <td>
                          <code>{row.reason}</code>
                        </td>
                        <td>{row.email ?? '—'}</td>
                        <td>{[row.first_name, row.last_name].filter(Boolean).join(' ') || '—'}</td>
                        <td>{row.course_code ?? '—'}</td>
                        <td>
                          {row.role ?? '—'} / {row.status ?? '—'}
                        </td>
                        <td className="dates-cell">
                          {row.starts_at && row.ends_at ? `${row.starts_at} -> ${row.ends_at}` : '—'}
                        </td>
                        <td className="detail-cell">
                          {diffs.length > 0 ? (
                            <ul className="diff-list">
                              {diffs.map((d) => (
                                <li key={d}>{d}</li>
                              ))}
                            </ul>
                          ) : (
                            row.detail ?? ''
                          )}
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </section>
        </>
      )}
    </div>
  );
}
