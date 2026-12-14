import { Alert, Anchor, Button, Stack, Title } from '@mantine/core'
import { useNavigate } from '@tanstack/react-router'
import { rejectsCsvUrl } from '../api/imports'
import type { ImportSummary } from '../api/types'
import { CountsSummary } from './CountsSummary'

interface ResultScreenProps {
  summary: ImportSummary
  alreadyApplied: boolean
}

export function ResultScreen({ summary, alreadyApplied }: ResultScreenProps) {
  const navigate = useNavigate()

  return (
    <Stack p="md" gap="md">
      <Title order={2}>{summary.file_name}</Title>

      {alreadyApplied && (
        <Alert color="blue" title="Already applied">
          This import had already been applied — possibly from another tab, or by
          someone else — so nothing was applied just now. The counts below are
          from when it was applied.
        </Alert>
      )}

      <CountsSummary summary={summary} />
      <Anchor href={rejectsCsvUrl(summary.id)}>Download rejects.csv</Anchor>

      <Button variant="light" onClick={() => navigate({ to: '/' })}>
        Import another file
      </Button>
    </Stack>
  )
}
