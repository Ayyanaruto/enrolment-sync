import { Alert, Button, FileInput, Stack, Title } from '@mantine/core'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useNavigate } from '@tanstack/react-router'
import { useState } from 'react'
import { ApiError } from '../api/client'
import { uploadImport } from '../api/imports'

export function UploadScreen() {
  const [file, setFile] = useState<File | null>(null)
  const navigate = useNavigate()
  const queryClient = useQueryClient()

  const mutation = useMutation({
    mutationFn: uploadImport,
    onSuccess: (summary) => {
      // Seed the cache so the import page renders immediately instead of refetching.
      queryClient.setQueryData(['import-summary', summary.id], summary)
      navigate({ to: '/imports/$id', params: { id: summary.id } })
    },
  })

  return (
    <Stack maw={480} mx="auto" mt="xl" gap="md">
      <Title order={2}>Upload enrolment CSV</Title>

      <FileInput
        label="CSV file"
        placeholder="Choose a file"
        accept=".csv,text/csv"
        value={file}
        onChange={setFile}
        clearable
      />

      {mutation.isError && (
        <Alert color="red" title="Upload failed">
          {mutation.error instanceof ApiError
            ? mutation.error.message
            : 'Something went wrong. Please try again.'}
        </Alert>
      )}

      <Button
        onClick={() => file && mutation.mutate(file)}
        disabled={!file}
        loading={mutation.isPending}
      >
        Upload
      </Button>
    </Stack>
  )
}
