import { Alert, Anchor, Loader, Stack, Title } from '@mantine/core'
import { useQuery } from '@tanstack/react-query'
import { ApiError } from '../api/client'
import { getImportSummary, rejectsCsvUrl } from '../api/imports'
import { CountsSummary } from './CountsSummary'

interface ResultScreenProps {
  importId: string
  alreadyApplied: boolean
}

export function ResultScreen({ importId, alreadyApplied }: ResultScreenProps) {
  const summaryQuery = useQuery({
    queryKey: ['import-summary', importId],
    queryFn: () => getImportSummary(importId),
  })

  if (summaryQuery.isPending) {
    return <Loader m="xl" />
  }

  if (summaryQuery.isError) {
    return (
      <Alert color="red" title="Could not load this import" m="xl">
        {summaryQuery.error instanceof ApiError
          ? summaryQuery.error.message
          : 'Something went wrong. Please try again.'}
      </Alert>
    )
  }

  const summary = summaryQuery.data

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
      <Anchor href={rejectsCsvUrl(importId)}>Download rejects.csv</Anchor>
    </Stack>
  )
}
