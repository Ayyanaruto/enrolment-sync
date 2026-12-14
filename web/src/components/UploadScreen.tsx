import { Alert, Button, FileInput, Stack, Title } from '@mantine/core'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { ApiError } from '../api/client'
import { uploadImport } from '../api/imports'
import type { ImportSummary } from '../api/types'

interface UploadScreenProps {
  onUploaded: (summary: ImportSummary) => void
}

export function UploadScreen({ onUploaded }: UploadScreenProps) {
  const [file, setFile] = useState<File | null>(null)
  const mutation = useMutation({
    mutationFn: uploadImport,
    onSuccess: onUploaded,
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
