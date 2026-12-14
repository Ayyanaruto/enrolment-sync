import type { Action, Reason } from '../api/types'

export const ACTIONS: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict']

export const REASONS: Reason[] = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
]

export const ACTION_LABELS: Record<Action, string> = {
  create: 'Create',
  update: 'Update',
  unchanged: 'Unchanged',
  skip: 'Skip',
  conflict: 'Conflict',
}

export const ACTION_COLORS: Record<Action, string> = {
  create: 'green',
  update: 'blue',
  unchanged: 'gray',
  skip: 'yellow',
  conflict: 'red',
}

export const REASON_LABELS: Record<Reason, string> = {
  ok: 'OK',
  invalid_email: 'Invalid email',
  missing_field: 'Missing field',
  bad_date: 'Bad date',
  ends_before_start: 'Ends before start',
  role_conflict_in_file: 'Role conflict in file',
  stale_source: 'Stale source',
  duplicate_in_file: 'Duplicate in file',
}
