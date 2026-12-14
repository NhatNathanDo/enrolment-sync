import type { ApplyResponse, PreviewResponse, RowFilters } from './types';

const API_BASE = import.meta.env.VITE_API_BASE_URL ?? '';

async function parseJsonResponse<T>(res: Response): Promise<T> {
  const data: unknown = await res.json().catch(() => ({ error: 'Unexpected server response.' }));
  if (!res.ok) {
    const message =
      typeof data === 'object' &&
      data !== null &&
      'error' in data &&
      typeof (data as { error: unknown }).error === 'string'
        ? (data as { error: string }).error
        : `Request failed with status ${res.status}`;
    throw new Error(message);
  }
  return data as T;
}

export async function uploadPreview(file: File): Promise<PreviewResponse> {
  const formData = new FormData();
  formData.append('file', file);

  const res = await fetch(`${API_BASE}/api/imports/preview`, {
    method: 'POST',
    body: formData,
  });

  return parseJsonResponse<PreviewResponse>(res);
}

export async function fetchPreviewRows(
  uploadId: string,
  filters: RowFilters,
): Promise<PreviewResponse> {
  const params = new URLSearchParams();
  if (filters.action) params.set('action', filters.action);
  if (filters.reason) params.set('reason', filters.reason);
  if (filters.search.trim()) params.set('search', filters.search.trim());
  params.set('page', String(filters.page));
  params.set('limit', String(filters.limit));

  const res = await fetch(`${API_BASE}/api/imports/${encodeURIComponent(uploadId)}/rows?${params.toString()}`);
  return parseJsonResponse<PreviewResponse>(res);
}

export async function refreshPreview(uploadId: string): Promise<PreviewResponse> {
  const res = await fetch(`${API_BASE}/api/imports/${encodeURIComponent(uploadId)}/refresh`, {
    method: 'POST',
  });

  return parseJsonResponse<PreviewResponse>(res);
}

export async function applyImport(uploadId: string, previewToken: string): Promise<ApplyResponse> {
  const res = await fetch(`${API_BASE}/api/imports/${encodeURIComponent(uploadId)}/apply`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ preview_token: previewToken }),
  });

  return parseJsonResponse<ApplyResponse>(res);
}

export function getRejectsCsvUrl(uploadId: string): string {
  return `${API_BASE}/api/imports/${encodeURIComponent(uploadId)}/rejects.csv`;
}
