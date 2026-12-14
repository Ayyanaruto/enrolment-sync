import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import type { ImportSummary } from './api/types'
import { PreviewScreen } from './components/PreviewScreen'
import { ResultScreen } from './components/ResultScreen'
import { UploadScreen } from './components/UploadScreen'

type Screen =
  | { name: 'upload' }
  | { name: 'preview'; importId: string }
  | { name: 'result'; importId: string; alreadyApplied: boolean }

function App() {
  const [screen, setScreen] = useState<Screen>({ name: 'upload' })
  const queryClient = useQueryClient()

  function handleUploaded(summary: ImportSummary) {
    // Seed the cache so PreviewScreen renders immediately instead of refetching.
    queryClient.setQueryData(['import-summary', summary.id], summary)
    setScreen({ name: 'preview', importId: summary.id })
  }

  switch (screen.name) {
    case 'upload':
      return <UploadScreen onUploaded={handleUploaded} />
    case 'preview':
      return (
        <PreviewScreen
          importId={screen.importId}
          onApplied={(alreadyApplied) =>
            setScreen({ name: 'result', importId: screen.importId, alreadyApplied })
          }
        />
      )
    case 'result':
      return <ResultScreen importId={screen.importId} alreadyApplied={screen.alreadyApplied} />
  }
}

export default App
