// A used-up limit (HTTP 429, problem+json) is an answer Inertia cannot show as a page: it would open
// its own dialog with the raw JSON. One handler for the whole app says the words of the answer as an
// error toast instead (review of group E1, H6). Here with the REAL Inertia router and a fake network:
// a patient write, an admin write, a list with its own handler, and every other status as before.
import { http, router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { sendAction } from '@/kit/auth/step-up-dialog';
import { useListVisit } from '@/kit/data/use-list';
import { signedIn } from '@/kit/test/accounts';
import { dataRightsProps } from '@/kit/test/account-pages';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import AreasIndex from '@/pages/admin/areas/index';
import DataRights from '@/pages/patient/account/data-rights';
import type { AreasPageProps } from '@/types/admin-pages';
import { KitToaster, toast } from './toast';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

const LIMIT = 'Too many tries. Try again in 12 minutes.';

type Sent = { method: string; url: string };

const sent: Sent[] = [];
let answer: { status: number; type: string; body: unknown };

const limit = (over: Partial<typeof answer> = {}) => {
    answer = {
        status: 429,
        type: 'application/problem+json',
        body: {
            type: 'https://dorodi.test/problems/too-many-attempts',
            title: LIMIT,
            status: 429,
            code: 'too_many_attempts',
            retry_after_seconds: 720,
        },
        ...over,
    };
};

/** Inertia's own dialog for an answer it cannot show: an iframe in a <dialog>. */
const inertiaDialog = () => document.querySelector('dialog, iframe');
// The words stand at the form too (kit/accounts/limit-line): this is the one in the toast.
const toastOf = async (words: string) => {
    const found = await screen.findAllByText(words);

    return found
        .map((node) => node.closest('[data-testid="kit-toast"]'))
        .find((node) => node !== null);
};

beforeAll(() => {
    // jsdom has no <dialog> methods; Inertia's own dialog opens with them.
    Object.assign(HTMLDialogElement.prototype, {
        showModal(this: HTMLDialogElement) {
            this.setAttribute('open', '');
        },
        close(this: HTMLDialogElement) {
            this.removeAttribute('open');
        },
    });
    http.setClient({
        request: (config) => {
            sent.push({
                method: config.method,
                url: String(config.url),
            });

            return Promise.resolve({
                status: answer.status,
                data:
                    typeof answer.body === 'string'
                        ? answer.body
                        : JSON.stringify(answer.body),
                headers: { 'content-type': answer.type },
            });
        },
    });
    router.init({
        initialPage: {
            component: 'test',
            props: { errors: {} },
            url: '/test',
            version: null,
        } as unknown as Page,
        resolveComponent: () => null as never,
        swapComponent: () => Promise.resolve(),
    });
});

beforeEach(() => {
    sent.length = 0;
    limit();
    signedIn();
});

afterEach(() => {
    act(() => {
        toast.dismiss();
    });
    inertiaDialog()?.remove();
});

describe('a used-up limit', () => {
    it('on a patient write: the words as an error toast, nothing counts as sent, the form works again', async () => {
        const user = userEvent.setup();
        renderKit(
            <>
                <DataRights {...dataRightsProps} />
                <KitToaster />
            </>,
        );

        const box = () =>
            screen.getByRole('textbox', {
                name: /What is wrong, and what is right\?/,
            });
        const button = () =>
            within(
                screen.getByRole('region', { name: 'Ask for a correction' }),
            ).getByRole('button');

        await user.type(box(), 'The asthma line is wrong.');
        await user.click(button());

        expect(await toastOf(LIMIT)).toHaveAttribute('data-tone', 'error');
        expect(inertiaDialog()).toBeNull();
        expect(screen.queryByText('We have received your request')).toBeNull();
        expect(box()).toHaveValue('The asthma line is wrong.');

        await waitFor(() => expect(button()).toBeEnabled());
        await user.click(button());
        await waitFor(() => expect(sent).toHaveLength(2));
    });

    it('on an admin write: the open dialog keeps its words and can be used again', async () => {
        const props: AreasPageProps = {
            nodes: [
                {
                    id: 'u1',
                    code: '100401',
                    level: 'upazila',
                    nameBn: 'বরগুনা সদর',
                    nameEn: 'Barguna Sadar',
                    sort: 1,
                    inCoverage: true,
                    childCount: 0,
                    coveredChildCount: 0,
                    version: 'W/"u1"',
                    childrenUrl: null,
                    updateUrl: '/admin/areas/u1',
                    deleteUrl: '/admin/areas/u1',
                    historyUrl: '/admin/areas/u1/history',
                },
            ],
            parent: null,
            actions: {
                coverage: '/admin/areas/coverage',
                import: '/admin/areas/import',
            },
        } as AreasPageProps;
        const user = userEvent.setup();
        setAdminPage('/admin/areas');
        renderKit(
            <>
                <AreasIndex {...props} />
                <KitToaster />
            </>,
        );

        await user.click(
            screen.getByRole('button', { name: 'Edit Barguna Sadar' }),
        );

        const dialog = screen.getByRole('dialog');

        await user.type(
            within(dialog).getByRole('textbox', { name: /reason/i }),
            'Name as in the gazette',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Save area' }),
        );

        expect(await toastOf(LIMIT)).toHaveAttribute('data-tone', 'error');
        expect(document.querySelector('iframe')).toBeNull();
        expect(
            sent.map(({ method, url }) => [method, new URL(url).pathname]),
        ).toEqual([['patch', '/admin/areas/u1']]);
        // Not closed (that is what a success does), and Save answers a second press.
        expect(screen.getByRole('dialog')).toBeVisible();

        const save = () =>
            within(screen.getByRole('dialog')).getByRole('button', {
                name: 'Save area',
            });

        await waitFor(() => expect(save()).toBeEnabled());
        await user.click(save());
        await waitFor(() => expect(sent).toHaveLength(2));
    });

    it('calls no onSuccess and no onError, and says that the visit is over', async () => {
        const calls: string[] = [];
        renderKit(<KitToaster />);

        act(() => {
            sendAction(
                { method: 'post', url: '/app/data-requests' },
                {
                    onSuccess: () => calls.push('success'),
                    onError: () => calls.push('error'),
                    onFinish: () => calls.push('finish'),
                },
            );
        });

        await toastOf(LIMIT);
        await waitFor(() => expect(calls).toEqual(['finish']));
    });

    it('on a list with its own handler: the list says it failed, without a toast', async () => {
        const data = { rows: [] };

        function List() {
            const list = useListVisit(
                'entries',
                { filters: [], sorts: [] },
                data,
            );

            return (
                <button type="button" onClick={list.retry}>
                    {list.failed ? 'It did not load' : 'Load'}
                </button>
            );
        }

        const user = userEvent.setup();
        renderKit(
            <>
                <List />
                <KitToaster />
            </>,
        );

        await user.click(screen.getByRole('button', { name: 'Load' }));

        expect(
            await screen.findByRole('button', { name: 'It did not load' }),
        ).toBeVisible();
        expect(screen.queryByText(LIMIT)).toBeNull();
        expect(inertiaDialog()).toBeNull();
    });
});

describe('any other failure has the words for the whole app', () => {
    it.each([
        ['another status', { status: 500 }],
        ['a limit that is no problem+json', { type: 'application/json' }],
        [
            'a limit without words',
            { body: { status: 429, code: 'too_many_attempts' } },
        ],
        ['a limit page', { type: 'text/html', body: '<h1>Too many</h1>' }],
    ])('%s: said in a toast, never in the box of Inertia', async (_, over) => {
        limit(over);
        renderKit(<KitToaster />);

        act(() => {
            sendAction({ method: 'post', url: '/app/data-requests' });
        });

        expect(await screen.findByTestId('kit-toast')).toHaveTextContent(
            w('en', 'feedback.failed_answer.unknown'),
        );
        expect(inertiaDialog()).toBeNull();
    });
});
