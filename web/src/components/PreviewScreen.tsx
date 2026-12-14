import { Alert, Anchor, Badge, Button, Group, Loader, Select, Stack, Table, Title } from '@mantine/core'
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { ApiError } from '../api/client'
import { applyImport, getImportRows, getImportSummary, rejectsCsvUrl } from '../api/imports'
import type { Action, Reason } from '../api/types'
import { CountsSummary } from './CountsSummary'
import { ACTION_COLORS, ACTION_LABELS, ACTIONS, REASON_LABELS, REASONS } from './labels'
import { RowDetail } from './RowDetail'

const ROWS_PER_PAGE = 100

const ACTION_OPTIONS = [
  { value: '', label: 'All actions' },
  ...ACTIONS.map((action) => ({ value: action, label: ACTION_LABELS[action] })),
]

const REASON_OPTIONS = [
  { value: '', label: 'All reasons' },
  ...REASONS.map((reason) => ({ value: reason, label: REASON_LABELS[reason] })),
]

interface PreviewScreenProps {
  importId: string
  onApplied: (alreadyApplied: boolean) => void
}

export function PreviewScreen({ importId, onApplied }: PreviewScreenProps) {
  const [actionFilter, setActionFilter] = useState<Action | ''>('')
  const [reasonFilter, setReasonFilter] = useState<Reason | ''>('')
  const action = actionFilter || undefined
  const reason = reasonFilter || undefined
  const queryClient = useQueryClient()

  const summaryQuery = useQuery({
    queryKey: ['import-summary', importId],
    queryFn: () => getImportSummary(importId),
  })

  const applyMutation = useMutation({
    mutationFn: () => applyImport(importId),
    onSuccess: (data) => {
      queryClient.setQueryData(['import-summary', importId], data)
      onApplied(false)
    },
    onError: (error) => {
      // 409 means someone else (or another tab) already applied it — that's not
      // a failure the user needs to retry, so show the result with an explanation.
      if (error instanceof ApiError && error.status === 409) {
        queryClient.invalidateQueries({ queryKey: ['import-summary', importId] })
        onApplied(true)
      }
    },
  })

  const rowsQuery = useInfiniteQuery({
    queryKey: ['import-rows', importId, action, reason] as const,
    initialPageParam: 0,
    queryFn: ({ pageParam }) =>
      getImportRows(importId, { action, reason, after: pageParam, limit: ROWS_PER_PAGE }),
    getNextPageParam: (lastPage) => lastPage.next_after ?? undefined,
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
  // next_after is a monotonic cursor per filter set, so pages never overlap — no dedup needed.
  const rows = rowsQuery.data?.pages.flatMap((page) => page.rows) ?? []

  return (
    <Stack p="md" gap="md">
      <Title order={2}>{summary.file_name}</Title>
      <CountsSummary summary={summary} />

      <Group>
        <Select
          label="Action"
          data={ACTION_OPTIONS}
          value={actionFilter}
          onChange={(value) => setActionFilter((value ?? '') as Action | '')}
          allowDeselect={false}
        />
        <Select
          label="Reason"
          data={REASON_OPTIONS}
          value={reasonFilter}
          onChange={(value) => setReasonFilter((value ?? '') as Reason | '')}
          allowDeselect={false}
        />
      </Group>

      {rowsQuery.isError && (
        <Alert color="red" title="Could not load rows">
          {rowsQuery.error instanceof ApiError
            ? rowsQuery.error.message
            : 'Something went wrong. Please try again.'}
        </Alert>
      )}

      <Table striped>
        <Table.Thead>
          <Table.Tr>
            <Table.Th>Line</Table.Th>
            <Table.Th>Email</Table.Th>
            <Table.Th>Course</Table.Th>
            <Table.Th>Role</Table.Th>
            <Table.Th>Action</Table.Th>
            <Table.Th>Reason</Table.Th>
            <Table.Th>Detail</Table.Th>
          </Table.Tr>
        </Table.Thead>
        <Table.Tbody>
          {rows.map((row) => (
            <Table.Tr key={row.line}>
              <Table.Td>{row.line}</Table.Td>
              <Table.Td>{row.raw.email}</Table.Td>
              <Table.Td>{row.raw.course_code}</Table.Td>
              <Table.Td>{row.raw.role}</Table.Td>
              <Table.Td>
                <Badge color={ACTION_COLORS[row.action]}>{row.action}</Badge>
              </Table.Td>
              <Table.Td>{REASON_LABELS[row.reason]}</Table.Td>
              <Table.Td>
                <RowDetail row={row} />
              </Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
      </Table>

      {rowsQuery.hasNextPage && (
        <Button
          variant="light"
          onClick={() => rowsQuery.fetchNextPage()}
          loading={rowsQuery.isFetchingNextPage}
        >
          Load more
        </Button>
      )}

      {applyMutation.isError && !(applyMutation.error instanceof ApiError && applyMutation.error.status === 409) && (
        <Alert color="red" title="Apply failed">
          {applyMutation.error instanceof ApiError
            ? applyMutation.error.message
            : 'Something went wrong. Please try again.'}
        </Alert>
      )}

      <Group>
        <Button onClick={() => applyMutation.mutate()} loading={applyMutation.isPending}>
          Apply
        </Button>
        <Anchor href={rejectsCsvUrl(importId)}>Download rejects.csv</Anchor>
      </Group>
    </Stack>
  )
}
