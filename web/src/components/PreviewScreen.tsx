import { Alert, Loader, Stack, Title } from '@mantine/core'
import { useQuery } from '@tanstack/react-query'
import { ApiError } from '../api/client'
import { getImportSummary } from '../api/imports'
import { CountsSummary } from './CountsSummary'

interface PreviewScreenProps {
  importId: string
}

export function PreviewScreen({ importId }: PreviewScreenProps) {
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
      <CountsSummary summary={summary} />
    </Stack>
  )
}
