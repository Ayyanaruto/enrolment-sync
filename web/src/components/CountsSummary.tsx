import { Badge, Group, Stack } from '@mantine/core'
import type { Action, ImportSummary, Reason } from '../api/types'

const ACTION_COLORS: Record<Action, string> = {
  create: 'green',
  update: 'blue',
  unchanged: 'gray',
  skip: 'yellow',
  conflict: 'red',
}

const REASON_LABELS: Record<Reason, string> = {
  ok: 'OK',
  invalid_email: 'Invalid email',
  missing_field: 'Missing field',
  bad_date: 'Bad date',
  ends_before_start: 'Ends before start',
  role_conflict_in_file: 'Role conflict in file',
  stale_source: 'Stale source',
  duplicate_in_file: 'Duplicate in file',
}

interface CountsSummaryProps {
  summary: ImportSummary
}

export function CountsSummary({ summary }: CountsSummaryProps) {
  const counts = Object.entries(summary.counts) as [Action, number][]
  const reasons = Object.entries(summary.reasons) as [Reason, number][]

  return (
    <Stack gap="xs">
      <Group gap="xs">
        {counts.map(([action, n]) => (
          <Badge key={action} color={ACTION_COLORS[action]} size="lg">
            {action}: {n}
          </Badge>
        ))}
      </Group>

      {reasons.length > 0 && (
        <Group gap="xs">
          {reasons.map(([reason, n]) => (
            <Badge key={reason} variant="light" color="gray">
              {REASON_LABELS[reason]}: {n}
            </Badge>
          ))}
        </Group>
      )}
    </Stack>
  )
}
