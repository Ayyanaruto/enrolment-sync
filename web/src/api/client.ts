import type { ApiErrorBody } from './types'

export class ApiError extends Error {
  readonly status: number
  readonly rawBody?: string

  constructor(status: number, message: string, rawBody?: string) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.rawBody = rawBody
  }
}

/** Fetches `/api${path}` and throws ApiError on a non-OK response. */
export async function request<T>(path: string, init?: RequestInit): Promise<T> {
  const response = await fetch(`/api${path}`, init)

  if (!response.ok) {
    const rawBody = await response.text()
    throw new ApiError(response.status, errorMessage(rawBody, response.status), rawBody)
  }

  return (await response.json()) as T
}

function errorMessage(rawBody: string, status: number): string {
  try {
    const body = JSON.parse(rawBody) as Partial<ApiErrorBody>
    if (typeof body.error === 'string' && body.error !== '') {
      return body.error
    }
  } catch {
    // Not a JSON body — fall through to the generic message.
  }
  return `Request failed with status ${status}`
}
