import { MantineProvider } from '@mantine/core'
import { render, screen } from '@testing-library/react'
import type { ReactElement } from 'react'
import type { ImportRow } from '../api/types'
import { RowDetail } from './RowDetail'

function row(overrides: Partial<ImportRow>): ImportRow {
  return {
    line: 1,
    action: 'create',
    reason: 'ok',
    detail: null,
    raw: {},
    ...overrides,
  }
}

function renderWithProvider(ui: ReactElement) {
  return render(<MantineProvider>{ui}</MantineProvider>)
}

describe('RowDetail', () => {
  it('renders each changed field as "field: from → to" for an update row', () => {
    renderWithProvider(
      <RowDetail
        row={row({
          action: 'update',
          reason: 'ok',
          detail: { role: { from: 'student', to: 'teacher' } },
        })}
      />,
    )

    expect(screen.getByText(/role/)).toBeInTheDocument()
    expect(screen.getByText(/student/)).toBeInTheDocument()
    expect(screen.getByText(/teacher/)).toBeInTheDocument()
  })

  it('renders the validation message for a skip row', () => {
    renderWithProvider(
      <RowDetail
        row={row({
          action: 'skip',
          reason: 'invalid_email',
          detail: { message: "'bob@' is not a valid email address" },
        })}
      />,
    )

    expect(screen.getByText("'bob@' is not a valid email address")).toBeInTheDocument()
  })

  it('falls back to a reason-based explanation when detail is null', () => {
    renderWithProvider(
      <RowDetail
        row={row({
          action: 'conflict',
          reason: 'role_conflict_in_file',
          detail: null,
        })}
      />,
    )

    expect(screen.getByText(/different roles/)).toBeInTheDocument()
  })

  it('renders nothing for an ordinary create row', () => {
    // MantineProvider injects its own <style> tags as siblings of its children,
    // so wrap in a marker element and assert that specifically is empty.
    const { getByTestId } = renderWithProvider(
      <div data-testid="target">
        <RowDetail row={row({ action: 'create', reason: 'ok', detail: null })} />
      </div>,
    )

    expect(getByTestId('target')).toBeEmptyDOMElement()
  })
})
