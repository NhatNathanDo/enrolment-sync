import { useEffect, useRef, useState, type ChangeEvent, type DragEvent } from 'react';
import { applyImport, fetchPreviewRows, getRejectsCsvUrl, refreshPreview, uploadPreview } from './api';
import type { ActionType, ApplyResponse, PreviewResponse, PreviewRow, RowFilters } from './types';

function readUploadIdFromUrl(): string | null {
  const params = new URLSearchParams(window.location.search);
  const id = params.get('upload');
  return id && /^[a-f0-9]{32}$/.test(id) ? id : null;
}

function writeUploadIdToUrl(uploadId: string | null): void {
  const url = new URL(window.location.href);
  if (uploadId) {
    url.searchParams.set('upload', uploadId);
  } else {
    url.searchParams.delete('upload');
  }
  window.history.replaceState(null, '', url.pathname + url.search);
}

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

function formatCompactUtcDate(iso: string | null): string {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return new Intl.DateTimeFormat('en-GB', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
  }).format(d);
}

function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function computeFieldDiffs(row: PreviewRow): Array<{ field: string; from: string; to: string }> {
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

  const diffs: Array<{ field: string; from: string; to: string }> = [];
  for (const { key, label } of fields) {
    const prev = row.existing[key] ?? '';
    const next = row[key] ?? '';
    if (prev !== next) {
      diffs.push({ field: label, from: prev || '(empty)', to: next || '(empty)' });
    }
  }
  return diffs;
}

export function App() {
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [dragging, setDragging] = useState(false);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [previewToken, setPreviewToken] = useState<string | null>(null);
  const [applyResult, setApplyResult] = useState<ApplyResponse | null>(null);
  const [loading, setLoading] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [applying, setApplying] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const [filters, setFilters] = useState<RowFilters>({
    action: '',
    reason: '',
    search: '',
    page: 1,
    limit: 50,
  });

  // Restore last active preview across page refreshes (F5) via URL ?upload=<id>.
  useEffect(() => {
    const initialUploadId = readUploadIdFromUrl();
    if (!initialUploadId) {
      return;
    }

    let cancelled = false;
    setLoading(true);

    fetchPreviewRows(initialUploadId, { action: '', reason: '', search: '', page: 1, limit: 50 })
      .then((data) => {
        if (!cancelled) {
          setPreview(data);
          setPreviewToken(data.preview_token ?? null);
        }
      })
      .catch(() => {
        if (!cancelled) {
          writeUploadIdToUrl(null);
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, []);

  const runUploadPreview = async (file: File) => {
    setSelectedFile(file);
    setLoading(true);
    setError(null);
    setApplyResult(null);

    try {
      const data = await uploadPreview(file);
      setPreview(data);
      setPreviewToken(data.preview_token ?? null);
      writeUploadIdToUrl(data.upload_id);
      setFilters({ action: '', reason: '', search: '', page: 1, limit: 50 });
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to preview CSV.');
    } finally {
      setLoading(false);
    }
  };

  const handleFileChange = (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0] ?? null;
    event.target.value = '';
    if (file) {
      void runUploadPreview(file);
    }
  };

  const handleDrop = (event: DragEvent<HTMLDivElement>) => {
    event.preventDefault();
    setDragging(false);
    const file = event.dataTransfer.files?.[0] ?? null;
    if (file) {
      void runUploadPreview(file);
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
          setError(err instanceof Error ? err.message : 'Failed to load preview rows.');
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

  // Auto-dismiss success banner after 5 seconds.
  useEffect(() => {
    if (!applyResult) {
      return;
    }
    const timer = window.setTimeout(() => {
      setApplyResult(null);
    }, 5000);
    return () => window.clearTimeout(timer);
  }, [applyResult]);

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
      const refreshed = await refreshPreview(preview.upload_id);
      setPreview(refreshed);
      setFilters((f) => ({ ...f, page: 1 }));
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to apply import.');
    } finally {
      setApplying(false);
    }
  };

  const handleRefresh = async () => {
    if (!preview) {
      return;
    }
    setRefreshing(true);
    setError(null);

    try {
      const data = await refreshPreview(preview.upload_id);
      setPreview(data);
      setPreviewToken(data.preview_token ?? null);
      setFilters((f) => ({ ...f, page: 1 }));
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to refresh preview.');
    } finally {
      setRefreshing(false);
    }
  };

  const handleClear = () => {
    setSelectedFile(null);
    setPreview(null);
    setPreviewToken(null);
    setApplyResult(null);
    setError(null);
    setFilters({ action: '', reason: '', search: '', page: 1, limit: 50 });
    writeUploadIdToUrl(null);
    if (fileInputRef.current) {
      fileInputRef.current.value = '';
    }
  };

  const totalPages = preview ? Math.max(1, Math.ceil(preview.filtered_total / filters.limit)) : 1;
  const rejectCount = preview ? preview.summary.skip + preview.summary.conflict : 0;
  const pendingWrites = preview ? preview.summary.create + preview.summary.update : 0;

  return (
    <div className="page">
      <header className="topbar">
        <div className="topbar-inner">
          <div className="brand">
            <span className="brand-mark" aria-hidden="true" />
            <div>
              <h1>Enrolment Sync</h1>
              <p>SIS CSV import &amp; diff review</p>
            </div>
          </div>

          <div className="upload-bar">
            <div
              className={`file-picker ${dragging ? 'is-dragging' : ''}`}
              onDragOver={(e) => {
                e.preventDefault();
                setDragging(true);
              }}
              onDragLeave={() => setDragging(false)}
              onDrop={handleDrop}
              onClick={() => {
                if (!loading && !applying) {
                  fileInputRef.current?.click();
                }
              }}
              role="button"
              tabIndex={0}
              onKeyDown={(e) => {
                if ((e.key === 'Enter' || e.key === ' ') && !loading && !applying) {
                  e.preventDefault();
                  fileInputRef.current?.click();
                }
              }}
            >
              <input
                ref={fileInputRef}
                type="file"
                accept=".csv,text/csv"
                onChange={handleFileChange}
                disabled={loading || applying}
                className="sr-only"
                aria-label="Choose CSV file"
              />
              {loading ? (
                <span className="file-placeholder">Analysing CSV...</span>
              ) : selectedFile ? (
                <span className="file-selected">
                  <span className="file-name">{selectedFile.name}</span>
                  <span className="file-size">{formatBytes(selectedFile.size)}</span>
                </span>
              ) : preview ? (
                <span className="file-selected">
                  <span className="file-name">{preview.filename}</span>
                  <span className="file-size">
                    {preview.file_size ? formatBytes(preview.file_size) : 'Loaded'}
                  </span>
                </span>
              ) : (
                <span className="file-placeholder">Choose or drop a .csv file</span>
              )}
            </div>
          </div>
        </div>
      </header>

      <main className="main">
        {error && (
          <div className="notice notice-error" role="alert">
            <span>{error}</span>
          </div>
        )}

        {applyResult && (
          <div className="notice notice-success" role="status">
            <span>
              Applied <strong>{applyResult.filename}</strong> — {applyResult.summary.create} created,{' '}
              {applyResult.summary.update} updated, {applyResult.summary.unchanged} unchanged,{' '}
              {applyResult.summary.skip} skipped, {applyResult.summary.conflict} conflicts.
            </span>
          </div>
        )}

        {!preview ? (
          <section className="empty-state">
            <h2>No file loaded</h2>
            <p>
              Select a CSV export above to validate records, convert <code>Pacific/Auckland</code>{' '}
              timestamps to UTC, and inspect the database diff before applying changes.
            </p>
          </section>
        ) : (
          <>
            <section className="metrics-strip" aria-label="Import summary">
              {(
                [
                  { key: '', label: 'Total', value: preview.summary.total, tone: 'neutral' },
                  { key: 'create', label: 'Create', value: preview.summary.create, tone: 'create' },
                  { key: 'update', label: 'Update', value: preview.summary.update, tone: 'update' },
                  { key: 'unchanged', label: 'Unchanged', value: preview.summary.unchanged, tone: 'unchanged' },
                  { key: 'skip', label: 'Skip', value: preview.summary.skip, tone: 'skip' },
                  { key: 'conflict', label: 'Conflict', value: preview.summary.conflict, tone: 'conflict' },
                ] as const
              ).map((item) => (
                <button
                  key={item.label}
                  type="button"
                  className={`metric-cell tone-${item.tone} ${filters.action === item.key ? 'is-active' : ''}`}
                  onClick={() => setFilters((f) => ({ ...f, action: item.key, page: 1 }))}
                >
                  <span className="metric-label">{item.label}</span>
                  <span className="metric-value">{item.value.toLocaleString()}</span>
                </button>
              ))}
            </section>

            <section className="panel">
              <div className="toolbar">
                <div className="toolbar-filters">
                  <input
                    type="search"
                    className="input-search"
                    aria-label="Search rows"
                    placeholder="Filter by email, name, course..."
                    value={filters.search}
                    onChange={(e) => setFilters((f) => ({ ...f, search: e.target.value, page: 1 }))}
                  />

                  <select
                    className="select"
                    aria-label="Filter by action"
                    value={filters.action}
                    onChange={(e) => setFilters((f) => ({ ...f, action: e.target.value, page: 1 }))}
                  >
                    <option value="">Action: All</option>
                    {ACTION_OPTIONS.map((action) => (
                      <option key={action} value={action}>
                        {action}
                      </option>
                    ))}
                  </select>

                  <select
                    className="select"
                    aria-label="Filter by reason"
                    value={filters.reason}
                    onChange={(e) => setFilters((f) => ({ ...f, reason: e.target.value, page: 1 }))}
                  >
                    <option value="">Reason: All</option>
                    {REASON_OPTIONS.map((reason) => (
                      <option key={reason} value={reason}>
                        {reason}
                      </option>
                    ))}
                  </select>
                </div>

                <div className="toolbar-actions">
                  <button
                    type="button"
                    className="btn btn-outline"
                    onClick={handleRefresh}
                    disabled={loading || refreshing || applying}
                    title="Re-evaluate this CSV against the current database state"
                  >
                    {refreshing ? 'Refreshing...' : 'Refresh'}
                  </button>

                  <button
                    type="button"
                    className="btn btn-outline"
                    onClick={handleClear}
                    disabled={loading || refreshing || applying}
                    title="Clear current preview and reset"
                  >
                    Clear
                  </button>

                  {rejectCount > 0 && (
                    <a
                      href={getRejectsCsvUrl(preview.upload_id)}
                      download="rejects.csv"
                      className="btn btn-outline"
                    >
                      rejects.csv ({rejectCount})
                    </a>
                  )}

                  <button
                    type="button"
                    className="btn btn-primary"
                    onClick={handleApply}
                    disabled={applying || !previewToken || preview.applied}
                  >
                    {applying
                      ? 'Applying...'
                      : preview.applied
                        ? 'Applied'
                        : pendingWrites > 0
                          ? `Apply ${pendingWrites.toLocaleString()} change${pendingWrites === 1 ? '' : 's'}`
                          : 'Apply (no changes)'}
                  </button>
                </div>
              </div>

              <div className="table-scroll">
                <table className="data-table">
                  <thead>
                    <tr>
                      <th className="col-line">#</th>
                      <th className="col-status">Status</th>
                      <th className="col-person">Person</th>
                      <th className="col-course">Enrolment</th>
                      <th className="col-window">Window (UTC)</th>
                      <th className="col-detail">Notes / Diff</th>
                    </tr>
                  </thead>
                  <tbody>
                    {preview.rows.length === 0 ? (
                      <tr>
                        <td colSpan={6} className="empty-row">
                          No rows match the current filter.
                        </td>
                      </tr>
                    ) : (
                      preview.rows.map((row) => {
                        const diffs = computeFieldDiffs(row);
                        const fullName = [row.first_name, row.last_name].filter(Boolean).join(' ');
                        const isoTitle =
                          row.starts_at && row.ends_at ? `${row.starts_at} -> ${row.ends_at}` : undefined;

                        return (
                          <tr key={row.line}>
                            <td className="col-line mono">{row.line}</td>
                            <td className="col-status">
                              <span className={`status-tag status-${row.action}`}>
                                <span className="status-dot" aria-hidden="true" />
                                {row.action}
                              </span>
                              <div className="sub-mono">{row.reason}</div>
                            </td>
                            <td className="col-person">
                              <div className="cell-primary">{fullName || '—'}</div>
                              <div className="cell-secondary mono">{row.email ?? '—'}</div>
                            </td>
                            <td className="col-course">
                              <div className="cell-primary">{row.course_code ?? '—'}</div>
                              <div className="cell-secondary">
                                {row.role ?? '—'} · {row.status ?? '—'}
                              </div>
                            </td>
                            <td className="col-window" title={isoTitle}>
                              {row.starts_at && row.ends_at ? (
                                <span className="window-range">
                                  {formatCompactUtcDate(row.starts_at)} – {formatCompactUtcDate(row.ends_at)}
                                </span>
                              ) : (
                                <span className="muted">—</span>
                              )}
                            </td>
                            <td className="col-detail">
                              {diffs.length > 0 ? (
                                <ul className="diff-list">
                                  {diffs.map((d) => (
                                    <li key={d.field}>
                                      <span className="diff-field">{d.field}:</span>{' '}
                                      <span className="diff-old">{d.from}</span>{' '}
                                      <span className="diff-arrow">-&gt;</span>{' '}
                                      <span className="diff-new">{d.to}</span>
                                    </li>
                                  ))}
                                </ul>
                              ) : (
                                <span className="detail-text">{row.detail ?? '—'}</span>
                              )}
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>

              <div className="table-footer">
                <span className="footer-info">
                  Showing <strong>{preview.rows.length}</strong> of{' '}
                  <strong>{preview.filtered_total.toLocaleString()}</strong> rows ·{' '}
                  <span className="mono">{preview.filename}</span>
                </span>
                <div className="pagination">
                  <button
                    type="button"
                    className="btn btn-outline btn-sm"
                    disabled={filters.page <= 1 || loading}
                    onClick={() => setFilters((f) => ({ ...f, page: Math.max(1, f.page - 1) }))}
                  >
                    Previous
                  </button>
                  <span className="page-indicator">
                    {filters.page} / {totalPages}
                  </span>
                  <button
                    type="button"
                    className="btn btn-outline btn-sm"
                    disabled={filters.page >= totalPages || loading}
                    onClick={() => setFilters((f) => ({ ...f, page: Math.min(totalPages, f.page + 1) }))}
                  >
                    Next
                  </button>
                </div>
              </div>
            </section>
          </>
        )}
      </main>
    </div>
  );
}
