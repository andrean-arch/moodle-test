export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const
export type Action = (typeof ACTIONS)[number]

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
] as const
export type Reason = (typeof REASONS)[number]

export interface Summary {
  rows: number
  actions: Record<Action, number>
  reasons: Record<Reason, number>
  removals: number
}

export interface ImportReport {
  applied: boolean
  revision_before: number
  revision_after: number
  file_sha256: string
  schema_missing: boolean
  summary: Summary
}

export interface Preview {
  id: string
  file_name: string
  created_at: string
  preview: ImportReport
  apply: (ImportReport & { applied_at: string }) | null
}

export interface PreviewRow {
  line: number
  action: Action
  reason: Reason
  message: string
  email: string | null
  course_code: string | null
  changes: Record<string, { from: string; to: string }>
  /** Original values; only present for rows that were not imported. */
  raw?: Record<string, string>
}

export interface Removal {
  id: number
  email: string
  course_code: string
}

export interface Page<T> {
  total: number
  offset: number
  limit: number
  items: T[]
}

export interface RowFilters {
  action: Action | ''
  reason: Reason | ''
}

export class ApiError extends Error {
  readonly status: number
  readonly code: string

  constructor(status: number, code: string, message: string) {
    super(message)
    this.status = status
    this.code = code
  }
}

function isErrorBody(body: unknown): body is { error: { code: string; message: string } } {
  if (typeof body !== 'object' || body === null || !('error' in body)) return false
  const error = (body as { error: unknown }).error
  return typeof error === 'object' && error !== null && 'code' in error && 'message' in error
}

async function request<T>(path: string, init?: RequestInit): Promise<T> {
  let response: Response
  try {
    response = await fetch(path, init)
  } catch (cause) {
    if (cause instanceof DOMException && cause.name === 'AbortError') throw cause
    throw new ApiError(0, 'network_error', 'Cannot reach the API. Is it running?')
  }

  const text = await response.text()
  let body: unknown = null
  try {
    body = text === '' ? null : JSON.parse(text)
  } catch {
    body = null
  }

  if (!response.ok) {
    if (isErrorBody(body)) throw new ApiError(response.status, body.error.code, body.error.message)
    throw new ApiError(response.status, `http_${response.status}`, `The API answered HTTP ${response.status}.`)
  }
  // The API is ours and documented in src/Http/Api.php; responses are trusted to match these types.
  return body as T
}

export function createPreview(file: File): Promise<Preview> {
  const form = new FormData()
  form.append('file', file)
  return request<Preview>('/api/previews', { method: 'POST', body: form })
}

export function applyPreview(id: string): Promise<Preview> {
  return request<Preview>(`/api/previews/${id}/apply`, { method: 'POST' })
}

export function fetchRows(
  id: string,
  filters: RowFilters,
  offset: number,
  limit: number,
  signal?: AbortSignal,
): Promise<Page<PreviewRow>> {
  const query = new URLSearchParams({ offset: String(offset), limit: String(limit) })
  if (filters.action !== '') query.set('action', filters.action)
  if (filters.reason !== '') query.set('reason', filters.reason)
  return request<Page<PreviewRow>>(`/api/previews/${id}/rows?${query}`, { signal })
}

export function fetchRemovals(id: string, offset: number, limit: number, signal?: AbortSignal): Promise<Page<Removal>> {
  const query = new URLSearchParams({ offset: String(offset), limit: String(limit) })
  return request<Page<Removal>>(`/api/previews/${id}/removals?${query}`, { signal })
}

export function rejectsUrl(id: string): string {
  return `/api/previews/${id}/rejects.csv`
}
