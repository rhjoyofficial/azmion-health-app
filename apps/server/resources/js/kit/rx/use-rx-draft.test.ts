// The draft that saves itself (plan-WP-17 decisions 2 and 3): after two seconds, with the version it knows, again and again while the
// line is dead, and never over the words of another window.
import { act, renderHook } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { paracetamol, written } from '@/pages/console/consults/samples';
import type { RxDraft } from '@/types/prescriptions-pages';
import { useRxDraft } from './use-rx-draft';

const sent = vi.fn<typeof fetch>();

const json = (body: unknown, status = 200) =>
    new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
const problem = (status: number, code: string, more = {}) =>
    json({ status, code, detail: `Words of ${code}`, ...more }, status);
const bodyOf = (call: number) =>
    JSON.parse(sent.mock.calls[call]![1]!.body as string) as Record<
        string,
        unknown
    > & { lines: { key: string }[] };
const pass = (ms: number) =>
    act(async () => {
        await vi.advanceTimersByTimeAsync(ms);
    });

function start(first: RxDraft | null = written) {
    const { result } = renderHook(() => useRxDraft(first, '/save'));
    const type = (diagnosis: string) =>
        act(() => result.current.change((now) => ({ ...now, diagnosis })));

    return { result, type };
}

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2027-01-15T06:10:00Z') });
    sent.mockReset();
    vi.stubGlobal('fetch', sent);
});

afterEach(() => vi.useRealTimers());

describe('the draft that saves itself', () => {
    it('sends nothing before a word is typed, and the whole draft two seconds after the last key', async () => {
        sent.mockImplementation(async () =>
            json({ ...written, diagnosis: 'Fever, cough', version: 'v2' }),
        );
        const { result, type } = start();
        await pass(20_000);
        expect(sent).not.toHaveBeenCalled();

        type('Fever, c');
        await pass(1_500);
        type('Fever, cough');
        await pass(1_900);
        expect(sent).not.toHaveBeenCalled();
        expect(result.current.state.is).toBe('waiting');

        await pass(200);
        expect(sent).toHaveBeenCalledTimes(1);
        expect(bodyOf(0)).toMatchObject({
            version: 'v1',
            diagnosis: 'Fever, cough',
            lines: [{ key: 'line-1', contentIds: ['i1'] }],
        });
        expect(result.current.state.is).toBe('saved');
        expect(result.current.saved?.version).toBe('v2');
    });

    it('keeps what is typed while the answer is on its way, and sends it with the new version', async () => {
        let answer: (response: Response) => void = () => {};
        sent.mockImplementationOnce(
            () => new Promise((resolve) => (answer = resolve)),
        );
        sent.mockImplementation(async () =>
            json({ ...written, version: 'v3' }),
        );
        const { result, type } = start();
        type('One');
        await pass(2_000);
        type('One and two');
        await act(async () => {
            answer(json({ ...written, diagnosis: 'One', version: 'v2' }));
            await vi.advanceTimersByTimeAsync(0);
        });
        expect(result.current.input.diagnosis).toBe('One and two');
        expect(result.current.state.is).toBe('waiting');

        await pass(2_000);
        expect(sent).toHaveBeenCalledTimes(2);
        expect(bodyOf(1)).toMatchObject({
            version: 'v2',
            diagnosis: 'One and two',
        });
    });

    it('gives a new line the key of the server, also when it was changed meanwhile', async () => {
        let answer: (response: Response) => void = () => {};
        sent.mockImplementationOnce(
            () => new Promise((resolve) => (answer = resolve)),
        );
        const fresh = { ...paracetamol, key: 'new-1', sentence: null };
        const then = {
            ...paracetamol,
            key: 'new-2',
            sentence: null,
            continuesKey: 'new-1',
        };
        const { result } = start(null);
        act(() =>
            result.current.change((now) => ({ ...now, lines: [fresh, then] })),
        );
        await pass(2_000);
        act(() =>
            result.current.change((now) => ({
                ...now,
                lines: now.lines.map((line) =>
                    line.key === 'new-1' ? { ...line, days: 7 } : line,
                ),
            })),
        );
        await act(async () => {
            answer(
                json({
                    ...written,
                    lines: [
                        { ...paracetamol, key: 'a' },
                        { ...paracetamol, key: 'b', continuesKey: 'a' },
                    ],
                }),
            );
            await vi.advanceTimersByTimeAsync(0);
        });

        expect(
            result.current.input.lines.map(({ key, days, continuesKey }) => [
                key,
                days,
                continuesKey,
            ]),
        ).toEqual([
            ['a', 7, null],
            ['b', 5, 'a'],
        ]);
    });

    it('says since when nothing is saved, and tries again after 2, 5, 10 and then every 15 seconds', async () => {
        sent.mockRejectedValue(new TypeError('no line'));
        const { result, type } = start();
        type('Cough');
        await pass(2_000);
        const since = new Date('2027-01-15T06:10:02Z');
        expect(result.current.state).toEqual({ is: 'unsaved', since });

        for (const [wait, tries] of [
            [2_000, 2],
            [5_000, 3],
            [10_000, 4],
            [15_000, 5],
            [15_000, 6],
        ] as const) {
            await pass(wait - 1);
            expect(sent).toHaveBeenCalledTimes(tries - 1);
            await pass(1);
            expect(sent).toHaveBeenCalledTimes(tries);
        }

        expect(result.current.state).toEqual({ is: 'unsaved', since });

        sent.mockImplementation(async () =>
            json({ ...written, diagnosis: 'Cough', version: 'v2' }),
        );
        await pass(15_000);
        expect(result.current.state.is).toBe('saved');
        expect(result.current.input.diagnosis).toBe('Cough');
    });

    it('never sends again over another window, and keeps the words', async () => {
        sent.mockImplementation(async () => problem(409, 'stale_write'));
        const { result, type } = start();
        type('Mine');
        await pass(2_000);
        expect(result.current.state.is).toBe('stale');
        type('Mine and more');
        await pass(60_000);
        expect(sent).toHaveBeenCalledTimes(1);
        expect(result.current.input.diagnosis).toBe('Mine');
    });

    it('knows its own save again whose answer got lost', async () => {
        sent.mockRejectedValueOnce(new TypeError('no line'));
        sent.mockImplementation(async (_url, options) =>
            options?.method === 'GET'
                ? json({
                      draft: { ...written, diagnosis: 'Mine', version: 'v2' },
                  })
                : (JSON.parse(options!.body as string) as { version: string })
                        .version === 'v2'
                  ? json({ ...written, diagnosis: 'Mine', version: 'v3' })
                  : problem(409, 'stale_write'),
        );
        const { result, type } = start();
        type('Mine');
        await pass(2_000);
        expect(result.current.state.is).toBe('unsaved');
        await pass(2_100);
        expect(result.current.state.is).toBe('saved');
        expect(result.current.saved?.version).toBe('v3');
    });

    it('does not take the words of another window for its own after a lost answer', async () => {
        sent.mockRejectedValueOnce(new TypeError('no line'));
        sent.mockImplementation(async (_url, options) =>
            options?.method === 'GET'
                ? json({
                      draft: { ...written, diagnosis: 'Theirs', version: 'v2' },
                  })
                : problem(409, 'stale_write'),
        );
        const { result, type } = start();
        type('Mine');
        await pass(4_100);
        expect(result.current.state.is).toBe('stale');
    });

    it.each([
        ['a dose of a medicine', { morning: '2' }],
        ['the days', { days: 6 }],
        ['the food', { food: 'before_food' as const }],
        ['the minutes', { foodMinutes: 30 }],
        ['the most in one day', { maxPerDay: '4' }],
        ['the contents', { contents: [{ id: 'i2', name: 'ibuprofen' }] }],
    ])(
        'sees that another window changed %s after a lost answer',
        async (_what, part) => {
            sent.mockRejectedValueOnce(new TypeError('no line'));
            sent.mockImplementation(async (_url, options) =>
                options?.method === 'GET'
                    ? json({
                          draft: {
                              ...written,
                              diagnosis: 'Mine',
                              version: 'v2',
                              lines: [{ ...paracetamol, ...part }],
                          },
                      })
                    : problem(409, 'stale_write'),
            );
            const { result, type } = start();
            type('Mine');
            await pass(4_100);
            expect(result.current.state.is).toBe('stale');
        },
    );

    it('shows what the server refuses, and sends again when it is corrected', async () => {
        sent.mockImplementationOnce(async () =>
            problem(422, 'days_missing', {
                errors: { 'lines.0.days': ['For how long?'] },
            }),
        );
        sent.mockImplementation(async () =>
            json({ ...written, version: 'v2' }),
        );
        const { result, type } = start();
        type('Mine');
        await pass(2_000);
        expect(result.current.state).toEqual({
            is: 'wrong',
            errors: { 'lines.0.days': 'For how long?' },
        });
        await pass(30_000);
        expect(sent).toHaveBeenCalledTimes(1);
        type('Mine too');
        await pass(2_000);
        expect(result.current.state.is).toBe('saved');
    });

    it('stops when nothing can be written any more, with the words of the server', async () => {
        sent.mockImplementation(async () => problem(409, 'signed'));
        const { result, type } = start();
        type('Mine');
        await pass(2_000);
        expect(result.current.state).toEqual({
            is: 'refused',
            words: 'Words of signed',
        });
    });

    it('puts nothing into the storage of the browser', async () => {
        const local = vi.spyOn(Storage.prototype, 'setItem');
        sent.mockRejectedValue(new TypeError('no line'));
        const { type } = start();
        type('An illness');
        await pass(20_000);
        expect(local).not.toHaveBeenCalled();
        local.mockRestore();
    });

    it('save() gives the version only when nothing is unsaved', async () => {
        sent.mockImplementation(async () =>
            json({ ...written, version: 'v2' }),
        );
        const { result, type } = start();
        expect(await result.current.save()).toBe('v1');
        type('Mine');
        let version: string | null = null;
        await act(async () => {
            version = await result.current.save();
        });
        expect(version).toBe('v2');
        sent.mockRejectedValue(new TypeError('no line'));
        type('More');
        await act(async () => {
            version = await result.current.save();
        });
        expect(version).toBeNull();
    });
});
