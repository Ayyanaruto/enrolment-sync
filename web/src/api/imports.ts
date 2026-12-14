import { request } from './client'
import type { Action, ImportSummary, Reason, RowsPage } from './types'

export function uploadImport(file: File): Promise<ImportSummary> {
  const body = new FormData()
  body.append('file', file)
  return request<ImportSummary>('/imports', { method: 'POST', body })
}

export function getImportSummary(id: string): Promise<ImportSummary> {
  return request<ImportSummary>(`/imports/${id}`)
}

export interface RowsQuery {
  action?: Action
  reason?: Reason
  after?: number
  limit?: number
}

export function getImportRows(id: string, query: RowsQuery = {}): Promise<RowsPage> {
  const params = new URLSearchParams()
  if (query.action) params.set('action', query.action)
  if (query.reason) params.set('reason', query.reason)
  if (query.after != null) params.set('after', String(query.after))
  if (query.limit != null) params.set('limit', String(query.limit))

  const qs = params.toString()
  return request<RowsPage>(`/imports/${id}/rows${qs ? `?${qs}` : ''}`)
}

export function applyImport(id: string): Promise<ImportSummary> {
  return request<ImportSummary>(`/imports/${id}/apply`, { method: 'POST' })
}

export function rejectsCsvUrl(id: string): string {
  return `/api/imports/${id}/rejects.csv`
}
