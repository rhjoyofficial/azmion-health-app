// The lines beside a call (plan-WP-16 decision 19): what is there is shown, what comes is added, what was typed is never lost.
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CallMessage, CallMessages } from '@/types/calls-pages';
import { CallChat } from './chat';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));

const URL = '/app/people/p1/consults/c1/call/messages';

const line = (id: string, over: Partial<CallMessage> = {}): CallMessage => ({
    id,
    body: `Line ${id}`,
    name: 'Dr. Farhana Haque',
    isMe: false,
    isDoctor: true,
    sentAt: '2027-01-15T07:05:00Z',
    ...over,
});

const ok = (data: unknown, status = 200) => ({ ok: true, status, data });
const no = (over: Record<string, unknown> = {}) => ({
    ok: false,
    status: 0,
    errors: {},
    code: null,
    message: null,
    ...over,
});

/** What the server has; a question gives what stands behind `after`. */
let lines: CallMessage[];
let isOpen: boolean;
let takenOver: CallMessages['takenOver'];
let answerToWrite: () => unknown;
let pageSize: number;

const asked = () =>
    requestJson.mock.calls
        .filter(([, options]) => options?.method === 'GET')
        .map(([url]) => url as string);
const written = () =>
    requestJson.mock.calls
        .filter(([, options]) => options?.method !== 'GET')
        .map(([, options]) => options.body);
const shown = () =>
    within(screen.getByRole('log'))
        .queryAllByRole('listitem')
        .map((item) => item.textContent ?? '');

beforeEach(() => {
    vi.clearAllMocks();
    lines = [
        line('1'),
        line('2', { isMe: true, isDoctor: false, name: 'Rahima Begum' }),
    ];
    isOpen = true;
    takenOver = null;
    pageSize = 50;
    answerToWrite = () => {
        const mine = line('9', { isMe: true, isDoctor: false, body: 'Hello' });
        lines = [...lines, mine];

        return ok(mine, 201);
    };
    requestJson.mockImplementation(
        async (url: string, options?: { method?: string }) => {
            if (options?.method !== 'GET') {
                return answerToWrite();
            }
            const after = new URLSearchParams(url.split('?')[1]).get('after');
            const from = lines.findIndex(({ id }) => id === after) + 1;
            const page: CallMessages = {
                messages: lines.slice(from, from + pageSize),
                isOpen,
                hasMore: lines.length > from + pageSize,
                takenOver,
            };

            return ok(page);
        },
    );
});

afterEach(() => vi.useRealTimers());

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the lines, %s',
    (_name, { locale, theme }) => {
        it('axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<CallChat url={URL} news={0} />, {
                locale,
            });
            await waitFor(() => expect(shown()).toHaveLength(2));
            await expectNoAxeViolations(container);
        });
    },
);

describe('reading', () => {
    it('shows every line with who wrote it, over several pages, and "you" at the own one', async () => {
        pageSize = 1;
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        await waitFor(() => expect(shown()).toHaveLength(2));

        expect(asked()).toEqual([URL, `${URL}?after=1`]);
        expect(shown()[0]).toContain('Dr. Farhana Haque');
        expect(shown()[1]).toContain('You');
    });

    it('asks only for what is new when the live line says so', async () => {
        const { rerender } = renderKit(<CallChat url={URL} news={0} />, {
            locale: 'en',
        });
        await waitFor(() => expect(shown()).toHaveLength(2));
        lines = [...lines, line('3', { body: 'One tablet at night' })];
        rerender(<CallChat url={URL} news={1} />);
        await waitFor(() => expect(shown()).toHaveLength(3));

        expect(asked().at(-1)).toBe(`${URL}?after=2`);
        expect(shown()[2]).toContain('One tablet at night');
    });

    it('asks every ten seconds without the live line, and that is no use of the login', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        await waitFor(() => expect(shown()).toHaveLength(2));
        const before = asked().length;
        await act(() => vi.advanceTimersByTimeAsync(10_000));

        expect(asked()).toHaveLength(before + 1);
        expect(requestJson.mock.calls.at(-1)?.[1].headers).toEqual({
            'X-Dorodi-Poll': '1',
        });
    });

    it('says where another doctor took over, between the lines of before and after', async () => {
        takenOver = { name: 'Dr. Karim Uddin', at: '2027-01-15T07:05:00Z' };
        lines = [...lines, line('3', { sentAt: '2027-01-15T07:06:00Z' })];
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        await waitFor(() => expect(shown()).toHaveLength(4));

        expect(shown()[2]).toBe(
            'Dr. Karim Uddin has taken over. They can see what you have sent here.',
        );
        expect(shown()[3]).toContain('Line 3');
    });

    it('says it at the end, and also when nothing was written yet', async () => {
        takenOver = { name: 'Dr. Karim Uddin', at: '2027-01-15T07:30:00Z' };
        lines = [];
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        await waitFor(() => expect(shown()).toHaveLength(1));

        expect(shown()[0]).toContain('Dr. Karim Uddin has taken over.');
    });

    it('says so when nothing was written yet, and when the lines cannot be had', async () => {
        lines = [];
        const { unmount } = renderKit(<CallChat url={URL} news={0} />, {
            locale: 'en',
        });
        expect(await screen.findByText('No messages yet.')).toBeVisible();
        unmount();
        requestJson.mockResolvedValue(no());
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });

        expect(
            await screen.findByText('The messages cannot be loaded just now.'),
        ).toBeVisible();
    });
});

describe('writing', () => {
    it('sends a line once, shows it once, and empties the field', async () => {
        const user = userEvent.setup();
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        const field = await screen.findByLabelText('Your message');
        await user.type(field, 'Hello');
        await user.click(screen.getByRole('button', { name: 'Send' }));
        await waitFor(() => expect(shown()).toHaveLength(3));

        expect(written()).toEqual([{ body: 'Hello' }]);
        expect(field).toHaveValue('');
    });

    it('shows the own line although the next question fails', async () => {
        const user = userEvent.setup();
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        await waitFor(() => expect(shown()).toHaveLength(2));
        const own = line('9', { isMe: true, body: 'Hello' });
        requestJson.mockImplementation(
            async (_url: string, options?: { method?: string }) =>
                options?.method === 'GET' ? no() : ok(own, 201),
        );
        await user.type(screen.getByLabelText('Your message'), 'Hello');
        await user.click(screen.getByRole('button', { name: 'Send' }));

        await waitFor(() => expect(shown()).toHaveLength(3));
        expect(shown()[2]).toContain('Hello');
    });

    it('keeps what was typed when it did not go, and says why', async () => {
        const user = userEvent.setup();
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        const field = await screen.findByLabelText('Your message');
        await user.type(field, 'Hello');
        answerToWrite = () => no();
        await user.click(screen.getByRole('button', { name: 'Send' }));
        expect(
            await screen.findByText('Your message was not sent. Try again.'),
        ).toBeVisible();
        expect(field).toHaveValue('Hello');

        answerToWrite = () =>
            no({ status: 422, errors: { body: 'This is too long.' } });
        await user.click(screen.getByRole('button', { name: 'Send' }));
        expect(await screen.findByText('This is too long.')).toBeVisible();
        expect(field).toHaveValue('Hello');
    });

    it('sends nothing when the field is empty', async () => {
        const user = userEvent.setup();
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        await user.type(await screen.findByLabelText('Your message'), '  ');
        await user.click(screen.getByRole('button', { name: 'Send' }));

        expect(written()).toEqual([]);
    });

    it('has no field before and after the time of the messages', async () => {
        isOpen = false;
        renderKit(<CallChat url={URL} news={0} />, { locale: 'en' });
        expect(
            await screen.findByText('You can only read here now.'),
        ).toBeVisible();

        expect(screen.queryByLabelText('Your message')).toBeNull();
    });
});
