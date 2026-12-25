// requestJson: the JSON calls of the admin pages (preview, scope targets, uploads). The CSRF
// cookie goes back as a header, a 422 gives the first message per field, a problem gives its code.
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { requestJson } from './request-json';

function answer(status: number, body: unknown) {
    return vi.fn(async () => new Response(JSON.stringify(body), { status }));
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('requestJson', () => {
    it('sends JSON with the XSRF header and gives the data back', async () => {
        document.cookie = 'XSRF-TOKEN=abc%3D';
        const fetchMock = answer(200, { value: 1 });
        vi.stubGlobal('fetch', fetchMock);

        const result = await requestJson<{ value: number }>('/admin/x', {
            body: { a: 1 },
        });

        expect(result).toEqual({ ok: true, status: 200, data: { value: 1 } });
        const [url, init] = fetchMock.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe('/admin/x');
        expect(init.method).toBe('POST');
        expect(init.body).toBe('{"a":1}');
        expect(init.headers).toMatchObject({
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': 'abc=',
        });
    });

    it('gives the first message per field of a 422', async () => {
        vi.stubGlobal(
            'fetch',
            answer(422, { message: 'x', errors: { value: ['Too big', 'b'] } }),
        );

        const result = await requestJson('/admin/x');

        expect(result).toMatchObject({
            ok: false,
            status: 422,
            errors: { value: 'Too big' },
        });
    });

    it('gives the problem code', async () => {
        vi.stubGlobal(
            'fetch',
            answer(403, { code: 'step_up_required', detail: 'Confirm it' }),
        );

        const result = await requestJson('/admin/x');

        expect(result).toMatchObject({
            ok: false,
            status: 403,
            code: 'step_up_required',
            message: 'Confirm it',
        });
    });

    it('sends FormData as it is (uploads)', async () => {
        const fetchMock = answer(200, { fileId: 'f1' });
        vi.stubGlobal('fetch', fetchMock);
        const form = new FormData();
        form.append('file', new Blob(['x']), 'logo.png');

        await requestJson('/admin/brand/logo', { body: form });

        const init = (
            fetchMock.mock.calls[0] as unknown as [string, RequestInit]
        )[1];
        expect(init.body).toBe(form);
        expect(init.headers).not.toHaveProperty('Content-Type');
    });

    it('sends a search word as the header of the private lists, never in the address', async () => {
        const fetchMock = answer(200, { data: [] });
        vi.stubGlobal('fetch', fetchMock);

        await requestJson('/app/doctors', { method: 'GET', search: ' রক্ত ' });

        const [url, init] = fetchMock.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe('/app/doctors');
        expect(init.headers).toMatchObject({
            'X-Dorodi-Search': encodeURIComponent('রক্ত'),
        });
    });

    const nothing = { errors: {}, code: null, message: null };

    it.each([
        ['a page instead of data', '<!doctype html><title>x</title>'],
        ['half an answer', '{"value":'],
    ])('a 200 with %s is no success', async (_what, text) => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response(text)),
        );

        expect(await requestJson('/admin/x')).toEqual({
            ok: false,
            status: 200,
            ...nothing,
        });
    });

    it.each([
        ['204', new Response(null, { status: 204 })],
        ['200 with an empty body', new Response('')],
        ['200 that says null', new Response('null')],
    ])('a %s stays a success without data', async (_what, response) => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => response),
        );

        expect(await requestJson('/admin/x')).toEqual({
            ok: true,
            status: response.status,
            data: null,
        });
    });

    it('a line that dies in the middle of the answer is a network failure', async () => {
        const body = new ReadableStream({
            start: (stream) => stream.error(new TypeError('cut')),
        });
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response(body)),
        );

        expect(await requestJson('/admin/x')).toEqual({
            ok: false,
            status: 0,
            ...nothing,
        });
    });

    it('a refusal without JSON keeps its status', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('<h1>Broken</h1>', { status: 500 })),
        );

        expect(await requestJson('/admin/x')).toEqual({
            ok: false,
            status: 500,
            ...nothing,
        });
    });

    it('a network failure is status 0', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                throw new TypeError('offline');
            }),
        );

        expect(await requestJson('/admin/x')).toMatchObject({
            ok: false,
            status: 0,
        });
    });
});
