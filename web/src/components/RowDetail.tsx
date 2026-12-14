import { List, Text } from '@mantine/core'
import type { ImportRow, Reason } from '../api/types'
import { narrowDetail } from '../api/types'

/** Mirrors ImportService::explain() on the backend, so the UI and rejects.csv agree. */
const REASON_FALLBACK: Partial<Record<Reason, string>> = {
  role_conflict_in_file: 'The same person and course appear in the file with different roles.',
  duplicate_in_file: 'The same person, course and role appear earlier in the file.',
  stale_source: 'Newer data for this enrolment already exists.',
}

interface RowDetailProps {
  row: ImportRow
}

export function RowDetail({ row }: RowDetailProps) {
  const detail = narrowDetail(row)

  if (detail.kind === 'update') {
    const fields = Object.entries(detail.changes)
    if (fields.length === 0) return null

    return (
      <List size="sm" spacing={2}>
        {fields.map(([field, change]) => (
          <List.Item key={field}>
            <Text span fw={500}>
              {field}
            </Text>
            : {change.from ?? '—'} → {change.to ?? '—'}
          </List.Item>
        ))}
      </List>
    )
  }

  if (detail.kind === 'message') {
    return <Text size="sm">{detail.message}</Text>
  }

  const fallback = REASON_FALLBACK[row.reason]
  return fallback ? (
    <Text size="sm" c="dimmed">
      {fallback}
    </Text>
  ) : null
}
