// The notes that save themselves (plan-WP-19 decision 9): two seconds after the last key, again while the line is dead, and never over
// the words of another window.
import { act, renderHook } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import type { WorkNotes } from '@/types/work-pages';
import { noNotes } from '@/kit/test/work-samples';
import { useNotes } from './use-notes';

const sent = vi.fn<typeof fetch>();
const json = (body: unknown, status = 200) =>
    new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
const notes = (over: Partial<WorkNotes>) => ({ ...noNotes, ...over });
const stale = () => json({ status: 409, code: 'stale_write' }, 409);
const puts = () =>
    sent.mock.calls
        .filter(([, init]) => init?.method === 'PUT')
        .map(
            ([, init]) =>
                JSON.parse(init!.body as string) as Record<string, unknown>,
        );
const pass = (ms: number) =>
    act(async () => {
        await vi.advanceTimersByTimeAsync(ms);
    });

function start(first: WorkNotes = noNotes) {
    const { result } = renderHook(() => useNotes(first, '/notes'));
    const type = (words: string) =>
        act(() => result.current.change('plan', words));

    return { result, type };
}

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2027-01-15T06:10:00Z') });
    sent.mockReset();
    vi.stubGlobal('fetch', sent);
});

afterEach(() => vi.useRealTimers());

describe('the notes that save themselves', () => {
    it('go two seconds after the last key, with the version of the last answer', async () => {
        sent.mockImplementation(async () =>
            json(notes({ version: 'n1', plan: 'Rest' })),
        );
        const { result, type } = start();
        await pass(20_000);
        expect(sent).not.toHaveBeenCalled();

        type('Re');
        await pass(1_500);
        type('Rest');
        await pass(1_900);
        expect(sent).not.toHaveBeenCalled();
        await pass(200);
        expect(puts()).toEqual([
            expect.objectContaining({ version: null, plan: 'Rest' }),
        ]);
        expect(result.current.state.is).toBe('saved');

        type('Rest, water');
        await pass(2_000);
        expect(puts()[1]).toMatchObject({
            version: 'n1',
            plan: 'Rest, water',
        });
    });

    it('try again by themselves while the line is dead, and send what was typed meanwhile', async () => {
        sent.mockRejectedValueOnce(new TypeError('dead'));
        const { result, type } = start();
        type('Rest');
        await pass(2_000);
        expect(result.current.state.is).toBe('unsaved');

        let answer: (response: Response) => void = () => {};
        sent.mockImplementationOnce(
            () => new Promise((resolve) => (answer = resolve)),
        );
        await pass(2_000);
        type('Rest, water');
        sent.mockImplementation(async () =>
            json(notes({ version: 'n2', plan: 'Rest, water' })),
        );
        await act(async () => {
            answer(json(notes({ version: 'n1', plan: 'Rest' })));
            await vi.advanceTimersByTimeAsync(0);
        });
        await pass(2_000);

        expect(puts().at(-1)).toMatchObject({
            version: 'n1',
            plan: 'Rest, water',
        });
        expect(result.current.state.is).toBe('saved');
    });

    it('know their own save again whose answer was lost', async () => {
        sent.mockRejectedValueOnce(new TypeError('dead'));
        const { result, type } = start();
        type('Rest');
        await pass(2_000);
        sent.mockImplementationOnce(async () => stale());
        sent.mockImplementationOnce(async () =>
            json(notes({ version: 'n1', plan: 'Rest' })),
        );
        await pass(2_000);

        expect(result.current.state.is).toBe('saved');
    });

    it.each([
        ['mine', 'Rest', 2],
        ['theirs', 'Sleep', 1],
    ] as const)(
        'show both texts when another window was faster, and keep %s',
        async (whose, words, saves) => {
            sent.mockImplementationOnce(async () => stale());
            const theirs = notes({ version: 'n9', plan: 'Sleep' });
            sent.mockImplementationOnce(async () => json(theirs));
            const { result, type } = start();
            type('Rest');
            await pass(2_000);
            expect(result.current.state).toEqual({ is: 'stale', theirs });
            expect(result.current.input.plan).toBe('Rest');
            await pass(60_000);
            expect(puts()).toHaveLength(1);

            sent.mockImplementation(async () =>
                json(notes({ version: 'n10', plan: 'Rest' })),
            );
            await act(async () => {
                result.current.choose(whose, theirs);
                await vi.advanceTimersByTimeAsync(0);
            });
            expect(result.current.input.plan).toBe(words);
            expect(puts()).toHaveLength(saves);
            expect(result.current.state.is).toBe('saved');
        },
    );

    it('say no to a closing while the server does not have them', async () => {
        sent.mockRejectedValue(new TypeError('dead'));
        const { result, type } = start();
        type('Rest');
        let isSaved: boolean | null = null;
        await act(async () => {
            isSaved = await result.current.save();
        });

        expect(isSaved).toBe(false);
    });

    it('keep the words when the consult was closed meanwhile, and stop asking', async () => {
        sent.mockImplementation(async () =>
            json(
                { status: 409, code: 'consult_closed', detail: 'Closed' },
                409,
            ),
        );
        const { result, type } = start();
        type('Rest');
        await pass(60_000);

        expect(result.current.state).toMatchObject({ is: 'refused' });
        expect(result.current.input.plan).toBe('Rest');
        expect(puts()).toHaveLength(1);
    });
});
