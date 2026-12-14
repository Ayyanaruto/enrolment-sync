import { ApiError, request } from './client'

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('request', () => {
  it('returns the parsed JSON body on success', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ ok: true }), { status: 200 })),
    )

    await expect(request('/health')).resolves.toEqual({ ok: true })
  })

  it('throws an ApiError with the server message when the body has {error}', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ error: 'Import not found' }), { status: 404 })),
    )

    const error: unknown = await request('/imports/x').catch((e: unknown) => e)

    expect(error).toBeInstanceOf(ApiError)
    expect(error).toMatchObject({ status: 404, message: 'Import not found' })
  })

  it('falls back to a generic message when the error body is not JSON', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('Internal Server Error', { status: 500 })))

    await expect(request('/imports/x')).rejects.toMatchObject({
      status: 500,
      message: 'Request failed with status 500',
    })
  })

  it('falls back to a generic message when the JSON body has no error field', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 400 })))

    await expect(request('/imports/x')).rejects.toMatchObject({
      status: 400,
      message: 'Request failed with status 400',
    })
  })
})
