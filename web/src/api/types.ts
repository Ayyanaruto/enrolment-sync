export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict'

export type Reason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file'

export interface ImportSummary {
  id: string
  file_name: string
  status: 'previewed' | 'applied'
  created_at: string
  applied_at: string | null
  counts: Partial<Record<Action, number>>
  reasons: Partial<Record<Reason, number>>
}

export interface FieldChange {
  from: string | null
  to: string | null
}

export interface ImportRow {
  line: number
  action: Action
  reason: Reason
  /** Shape depends on (action, reason) — see narrowDetail(). */
  detail: unknown
  raw: Record<string, string>
}

export interface RowsPage {
  rows: ImportRow[]
  next_after: number | null
}

export interface ApiErrorBody {
  error: string
}

export type RowDetailView =
  | { kind: 'update'; changes: Record<string, FieldChange> }
  | { kind: 'message'; message: string }
  | { kind: 'none' }

/**
 * The backend only ever populates `detail` for update rows (changed fields) and
 * for skip rows that failed validation (a human-readable message) — everything
 * else (conflicts, in-file duplicates, stale-source skips) sends `detail: null`.
 * This narrows defensively on shape rather than hardcoding "reason X implies Y",
 * so an unexpected pairing degrades to 'none' instead of throwing.
 */
export function narrowDetail(row: ImportRow): RowDetailView {
  const { detail } = row

  if (row.action === 'update' && isRecord(detail)) {
    const changes: Record<string, FieldChange> = {}
    for (const [field, value] of Object.entries(detail)) {
      if (isFieldChange(value)) {
        changes[field] = value
      }
    }
    return { kind: 'update', changes }
  }

  if (isRecord(detail) && typeof detail.message === 'string') {
    return { kind: 'message', message: detail.message }
  }

  return { kind: 'none' }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null
}

function isFieldChange(value: unknown): value is FieldChange {
  if (!isRecord(value)) return false
  const { from, to } = value
  return (from === null || typeof from === 'string') && (to === null || typeof to === 'string')
}
