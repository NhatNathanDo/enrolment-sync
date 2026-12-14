export type ActionType = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type ReasonType =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file'
  | 'invalid_role'
  | 'invalid_status'
  | 'malformed_row';

export interface ImportSummary {
  total: number;
  create: number;
  update: number;
  unchanged: number;
  skip: number;
  conflict: number;
  applied: boolean;
}

export interface ExistingSnapshot {
  first_name: string;
  last_name: string;
  role: string;
  starts_at: string;
  ends_at: string;
  status: string;
  source_updated_at: string;
  notes: string;
}

export interface PreviewRow {
  line: number;
  action: ActionType;
  reason: ReasonType;
  detail: string | null;
  email: string | null;
  first_name: string | null;
  last_name: string | null;
  course_code: string | null;
  role: string | null;
  starts_at: string | null;
  ends_at: string | null;
  status: string | null;
  source_updated_at: string | null;
  notes: string | null;
  existing: ExistingSnapshot | null;
}

export interface PreviewResponse {
  upload_id: string;
  preview_token?: string | null;
  filename: string;
  file_size?: number;
  applied?: boolean;
  summary: ImportSummary;
  rows: PreviewRow[];
  filtered_total: number;
  page: number;
  limit: number;
}

export interface ApplyResponse {
  upload_id: string;
  filename: string;
  summary: ImportSummary;
}

export interface RowFilters {
  action: string;
  reason: string;
  search: string;
  page: number;
  limit: number;
}
