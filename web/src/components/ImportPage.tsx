import { Alert, Loader } from '@mantine/core'
import { useQuery } from '@tanstack/react-query'
import { getRouteApi } from '@tanstack/react-router'
import { useState } from 'react'
import { ApiError } from '../api/client'
import { getImportSummary } from '../api/imports'
import { PreviewScreen } from './PreviewScreen'
import { ResultScreen } from './ResultScreen'

const routeApi = getRouteApi('/imports/$id')

export function ImportPage() {
  const { id } = routeApi.useParams()
  // Set only when Apply hits 409 here, so the result screen can explain why.
  const [justHitConflict, setJustHitConflict] = useState(false)

  const summaryQuery = useQuery({
    queryKey: ['import-summary', id],
    queryFn: () => getImportSummary(id),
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

  if (summary.status === 'applied') {
    return <ResultScreen summary={summary} alreadyApplied={justHitConflict} />
  }

  return <PreviewScreen summary={summary} onApplyConflict={() => setJustHitConflict(true)} />
}
