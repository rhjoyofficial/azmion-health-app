// A request without an answer (review of the patient pages, finding 1): somebody who presses "Stop
// sharing" on a dead line must not believe that the doctor is locked out. Every write of the health
// records says it, announced and in view: in the open dialog, or else at the top of the page. Lists
// and picture links have their own words, and nothing is said twice. With the REAL Inertia router
// and a fake network: which events fire is Inertia's doing, so it is not mocked here.
import type { Page } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { signedIn, useBroughtIntoView } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import {
    doctorsFound,
    uploadOpened,
    vaultPageStates,
} from '@/kit/test/vault-pages';
import VaultAdd from '../add';
import VaultIndex from '../index';
import VaultItem from '../item';
import VaultShareNew from '../share-new';
import VaultShares from '../shares';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

// No canvas in jsdom: a photo is ready as it is.
vi.mock('./prepare', async (importOriginal) => ({
    ...(await importOriginal<typeof import('./prepare')>()),
    preparePhoto: async (file: File) => file,
}));

type Answer = { status: number; data: string; headers: Record<string, string> };

const pageAnswer = (props: Record<string, unknown> = {}): Answer => ({
    status: 200,
    data: JSON.stringify({
        component: 'test',
        props: { errors: {}, ...props },
        url: '/app/people/p1/vault',
        version: null,
    }),
    headers: { 'content-type': 'application/json', 'x-inertia': 'true' },
});
const offline = () => Promise.reject(new TypeError('Failed to fetch'));
const broken = (): Promise<Answer> =>
    Promise.resolve({
        status: 500,
        data: '<html><body>Server Error</body></html>',
        headers: { 'content-type': 'text/html' },
    });

let answer: (path: string) => Promise<Answer> = offline;
const sent: string[] = [];
let people = 0;

const item = vaultPageStates['patient/vault/item'];
const shares = vaultPageStates['patient/vault/shares'];
const shareNew = vaultPageStates['patient/vault/share-new'];
const index = vaultPageStates['patient/vault/index'];
const press = (name: string) =>
    userEvent.click(screen.getAllByRole('button', { name })[0]);
const confirm = (name: string) =>
    userEvent.click(
        within(screen.getByRole('alertdialog')).getByRole('button', { name }),
    );

const adding = (
    <VaultAdd {...vaultPageStates['patient/vault/add'].full.props} />
);
const paper = <VaultItem {...item.full.props} />;
const hidden = <VaultItem {...item.hidden.props} />;
const sharing = <VaultShares {...shares.full.props} />;
const form = <VaultShareNew {...shareNew.full.props} />;

const nothing = /take it that nothing was changed/;
const stillShared = /take it that the paper is still shared/;

type Write = [
    name: string,
    page: ReactElement,
    send: () => Promise<void>,
    title: string,
    body: RegExp,
    place: 'page' | 'dialog' | 'alertdialog',
];

const writes: Write[] = [
    [
        'add a paper',
        adding,
        async () => {
            await userEvent.upload(
                document.querySelector<HTMLInputElement>('input[type=file]')!,
                new File(['x'], 'a.jpg', { type: 'image/jpeg' }),
            );
            await userEvent.type(
                await screen.findByLabelText(/Name of the paper/),
                'Blood test',
            );
            await userEvent.selectOptions(
                screen.getByLabelText(/Kind of paper/),
                'Report',
            );
            await userEvent.type(
                screen.getByLabelText(/Date on the paper/),
                '01/12/2026',
            );
            await press('Confirm and upload');
        },
        'We do not know yet whether your paper was saved',
        /Press once more; nothing is saved twice/,
        'page',
    ],
    [
        'stop one paper',
        sharing,
        () => press('Stop sharing'),
        'The sharing was not stopped',
        stillShared,
        'page',
    ],
    [
        'stop everything for a doctor',
        sharing,
        () => press('Stop everything for this doctor'),
        'The sharing was not stopped',
        stillShared,
        'page',
    ],
    [
        'a later end',
        sharing,
        async () => {
            await press('Extend');
            const sheet = within(screen.getByRole('dialog'));
            await userEvent.click(sheet.getByRole('radio', { name: '7 days' }));
            await userEvent.click(
                sheet.getByRole('button', { name: 'Extend' }),
            );
        },
        'Your change did not go through',
        nothing,
        'dialog',
    ],
    [
        'share',
        form,
        async () => {
            await userEvent.type(
                screen.getByLabelText(/Name of the doctor/),
                'Anwar',
            );
            await userEvent.click(
                await screen.findByRole('button', { name: /SAMPLE-1001/ }),
            );
            await userEvent.click(
                screen.getByRole('radio', { name: '7 days' }),
            );
            await press('Look over and share');
            await confirm('Yes, share');
        },
        'We cannot say whether the papers are shared',
        /look at My shares/,
        'alertdialog',
    ],
    [
        'hide',
        paper,
        async () => {
            await press('Hide');
            await confirm('Hide');
        },
        'Your change did not go through',
        nothing,
        'alertdialog',
    ],
    [
        'show again',
        hidden,
        async () => {
            await press('Show again');
            await confirm('Show again');
        },
        'Your change did not go through',
        nothing,
        'alertdialog',
    ],
    [
        'delete',
        paper,
        async () => {
            await press('Delete this upload');
            await confirm('Delete');
        },
        'Your change did not go through',
        nothing,
        'alertdialog',
    ],
    [
        'save a change',
        paper,
        async () => {
            await press('Change name, kind or date');
            await press('Save');
        },
        'Your change did not go through',
        nothing,
        'dialog',
    ],
];

const answerTo = (url: string) =>
    url.endsWith('/uploads')
        ? uploadOpened
        : url.endsWith('/pages')
          ? { page: 1 }
          : doctorsFound;

beforeAll(() => {
    http.setClient({
        request: async (config) => {
            const { pathname } = new URL(
                String(config.url),
                'https://dorodi.test',
            );
            sent.push(`${config.method} ${pathname}`);

            return await answer(pathname);
        },
    });
    router.init({
        initialPage: {
            component: 'test',
            props: { errors: {} },
            url: '/app/people/p1/vault',
            version: null,
        } as unknown as Page,
        resolveComponent: () => null as never,
        swapComponent: () => Promise.resolve(),
    });
});

beforeEach(() => {
    sent.length = 0;
    answer = offline;
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2026-12-24T06:00:00Z'),
    });
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string) =>
            Promise.resolve(
                new Response(JSON.stringify(answerTo(url)), {
                    headers: { 'Content-Type': 'application/json' },
                }),
            ),
        ),
    );
    // jsdom's own cannot read jsdom blobs; the preview only needs an address.
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:1');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);
    // Somebody new each time: the page of a new paper remembers a save without an answer.
    signedIn(
        { auth: { user: { id: `user-${++people}` }, permissions: [] } },
        '/app/people/p1/vault',
    );
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('a write without an answer', () => {
    const seen = useBroughtIntoView();

    it.each(writes)(
        '%s, no connection: says so where the person looks',
        async (_name, page, send, title, body, place) => {
            renderKit(page);
            await send();
            const alert = await screen.findByRole('alert');

            expect(alert).toHaveTextContent(title);
            expect(alert).toHaveTextContent('The connection broke off.');
            expect(alert).toHaveTextContent(body);
            expect(screen.getAllByText(title)).toHaveLength(1);
            expect(seen.join()).toContain(title);

            const dialog = alert.closest('[role=dialog], [role=alertdialog]');
            expect(dialog?.getAttribute('role') ?? 'page').toBe(place);
        },
    );

    it.each(writes)(
        '%s, a fault of the server: the same words, not its raw page',
        async (_name, page, send, title, body) => {
            answer = broken;
            renderKit(page);
            await send();
            const alert = await screen.findByRole('alert');

            expect(alert).toHaveTextContent(title);
            expect(alert).toHaveTextContent(
                'Something went wrong on our side.',
            );
            expect(alert).toHaveTextContent(body);
            expect(document.querySelector('dialog')).toBeNull();
        },
    );

    it('takes the words away when the person tries again, and says them again', async () => {
        renderKit(sharing);
        await press('Stop sharing');
        await screen.findByRole('alert');

        let fail = () => {};
        answer = () =>
            new Promise((_resolve, reject) => {
                fail = () => reject(new TypeError('Failed to fetch'));
            });
        await press('Stop sharing');
        await waitFor(() =>
            expect(screen.queryByRole('alert')).not.toBeInTheDocument(),
        );
        act(() => fail());
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'The sharing was not stopped',
        );
    });

    it('says it also for the PIN, and for the write that goes again after it', async () => {
        const asksPin = pageAnswer({
            own: { problem: { code: 'step_up_required' } },
        });
        answer = () => Promise.resolve(asksPin);
        renderKit(hidden);
        await press('Show again');
        await confirm('Show again');

        const pin = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });
        const field = () => pin.querySelector<HTMLInputElement>('input')!;
        answer = offline;
        await userEvent.type(field(), '482913');
        await waitFor(() =>
            expect(pin).toHaveTextContent(
                'Something went wrong. Please try again.',
            ),
        );
        // The dialog is the only place that says it.
        expect(screen.queryByText(nothing)).not.toBeInTheDocument();

        answer = (path) =>
            path.includes('hidden-items')
                ? offline()
                : Promise.resolve(pageAnswer());
        await userEvent.clear(field());
        await userEvent.type(field(), '482913');
        expect(
            await screen.findByText('Your change did not go through'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        expect(sent.filter((line) => line.startsWith('delete'))).toHaveLength(
            2,
        );
    });
});

describe('a page or a list without an answer', () => {
    it('says that the next page did not open', async () => {
        renderKit(sharing);
        await userEvent.click(
            screen.getByRole('link', { name: 'Share with a doctor' }),
        );

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'The next page did not open',
        );
    });

    it.each([
        ['no connection', offline],
        ['a fault of the server', broken],
    ])('leaves a list to its own words: %s', async (_name, how) => {
        answer = how;
        renderKit(<VaultIndex {...index.full.props} />);
        await userEvent.click(screen.getByRole('button', { name: 'Report' }));

        expect(
            await screen.findByRole('button', { name: 'Try again' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByText(/connection broke off|on our side/),
        ).not.toBeInTheDocument();
    });

    it('leaves a picture to its own words', async () => {
        renderKit(paper);
        fireEvent.error(screen.getByRole('img'));

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This page did not open',
        );
        expect(
            screen.queryByText(/connection broke off/),
        ).not.toBeInTheDocument();
    });
});
