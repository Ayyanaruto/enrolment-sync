import { useState } from 'react'
import type { ImportSummary } from './api/types'
import { UploadScreen } from './components/UploadScreen'

type Screen =
  | { name: 'upload' }
  | { name: 'preview'; summary: ImportSummary }
  | { name: 'result'; summary: ImportSummary }

function App() {
  const [screen, setScreen] = useState<Screen>({ name: 'upload' })

  switch (screen.name) {
    case 'upload':
      return <UploadScreen onUploaded={(summary) => setScreen({ name: 'preview', summary })} />
    case 'preview':
      return <div>Preview for {screen.summary.file_name} (coming soon)</div>
    case 'result':
      return <div>Result for {screen.summary.file_name} (coming soon)</div>
  }
}

export default App
