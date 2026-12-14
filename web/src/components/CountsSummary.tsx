import { Badge, Group, Stack } from '@mantine/core'
import type { Action, ImportSummary, Reason } from '../api/types'
import { ACTION_COLORS, REASON_LABELS } from './labels'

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
