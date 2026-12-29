// A reading in the background never takes a person away from another page (plan-WP-15, "The live line"): somebody may be filling in a
// form there. When a required text is open, the server answers every page with that text; only the next press of the person's own may
// lead to it. With the REAL client of Inertia, because it is the one that shows the answer; only the server is played.
import { createInertiaApp, router } from '@inertiajs/react';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createRoot } from 'react-dom/client';
import {
    afterAll,
    beforeAll,
    beforeEach,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import { playServer } from '@/kit/test/played-server';
import type { Asked } from '@/kit/test/played-server';
import { serverPage } from '@/kit/test/real-app';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import type { NoticesPage } from '@/types/notices-pages';
import { NoticesBell } from './bell';
import { NoticeCentre } from './notice-centre';
import { centre, notice, pageOf } from './samples';

vi.unmock('@inertiajs/react');

const live = vi.hoisted(() => ({ news: () => {}, listeners: 0 }));

vi.mock('@/lib/echo', () => ({
    useEcho: (_channel: string, _event: string, news: () => void) => {
        live.news = news;
        live.listeners += 1;
    },
}));

const NOTICES = '/app/notices';
const FORM = '/app/family';
const CONSENT = '/app/consent/renew';

function Form() {
    return (
        <main>
            <NoticesBell href={NOTICES} />
            <label>
                Name of the child
                <input />
            </label>
        </main>
    );
}

const pages: Record<string, unknown> = {
    notices: (props: NoticesPage) => <NoticeCentre {...props} />,
    form: Form,
    consent: () => <h1>Read the new text</h1>,
};
const shared = {
    auth: {
        user: { id: 'u1', name: 'Rahima' },
        permissions: ['support.notifications.read_own'],
    },
    unreadNotices: 1,
};
const noticesPage = () =>
    serverPage('notices', NOTICES, {
        ...shared,
        ...centre([notice(9, { href: FORM })], {
            list: pageOf([notice(9, { href: FORM })], 'c9'),
        }),
    });

/** What the server plays now. */
const server = {
    isTextOpen: false,
    asked: [] as Asked[],
    reading: undefined as Promise<void> | undefined,
    marking: undefined as Promise<void> | undefined,
    older: undefined as Promise<void> | undefined,
};
const held = () => Promise.withResolvers<void>();
const pause = (ms: number) =>
    new Promise((resolve) => {
        setTimeout(resolve, ms);
    });
const field = () => screen.findByLabelText('Name of the child');

/** The words are there, and nobody asked the server for anything since `asked`. */
async function expectTheFormStays(asked: number) {
    await pause(1_000);
    expect(server.asked.slice(asked)).toEqual([]);
    expect(await field()).toHaveValue('Rahim');
    expect(window.location.pathname).toBe(FORM);
}

beforeAll(async () => {
    // The app stands for the whole file, outside of act(): Inertia moves the pages by itself.
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', false);
    server.asked = playServer(({ path }, headers) => ({
        page: server.isTextOpen
            ? serverPage('consent', CONSENT, shared)
            : path === NOTICES
              ? noticesPage()
              : serverPage('form', FORM, shared),
        after:
            'x-dorodi-poll' in headers
                ? server.reading
                : headers['x-inertia-partial-data'] === 'list'
                  ? server.older
                  : undefined,
    }));
    vi.stubGlobal('fetch', async () => {
        await server.marking;

        return new Response(null, { status: 204 });
    });
    await preloadMessages('en');
    await import('./live');
    window.history.replaceState(null, '', NOTICES);
    const mount = document.createElement('div');
    document.body.append(mount);
    await createInertiaApp({
        page: noticesPage() as never,
        resolve: (name) => pages[name] as never,
        layout: () => KitRoot,
        progress: false,
        setup: ({ App, props }) => {
            createRoot(mount).render(
                <TooltipProvider>
                    <App {...props} />
                </TooltipProvider>,
            );
        },
    });
    // The client can be asked for another page from now on.
    await screen.findByRole('article');
});

beforeEach(async () => {
    Object.assign(server, {
        isTextOpen: false,
        reading: undefined,
        marking: undefined,
        older: undefined,
    });
    router.visit(NOTICES);
    await screen.findByRole('article');
    await waitFor(() => expect(live.listeners).toBeGreaterThan(0));
});

afterAll(() => vi.unstubAllGlobals());

it('a notice that was opened is marked when the next page stands: that page is not asked again', async () => {
    const marking = held();
    server.marking = marking.promise;
    await userEvent.click(screen.getByRole('link', { name: 'Open' }));
    await userEvent.type(await field(), 'Rahim');

    server.isTextOpen = true;
    const asked = server.asked.length;
    marking.resolve();

    await expectTheFormStays(asked);
});

it('news that came while a reading was under way is not asked for on the next page', async () => {
    const reading = held();
    server.reading = reading.promise;
    const before = server.asked.length;
    live.news();
    await waitFor(() => expect(server.asked).toHaveLength(before + 1));
    live.news();
    await pause(600);

    router.visit(FORM);
    await userEvent.type(await field(), 'Rahim');
    server.isTextOpen = true;
    // The page of the notices, the one reading, and the form.
    expect(server.asked.slice(before).map(({ path }) => path)).toEqual([
        NOTICES,
        FORM,
    ]);
    const asked = server.asked.length;
    reading.resolve();

    await expectTheFormStays(asked);
});

it('older notices that do not come end after 10 seconds, and what comes later takes nobody from the next page', async () => {
    const older = held();
    server.older = older.promise;
    const before = server.asked.length;
    vi.useFakeTimers();
    screen.getByRole('button', { name: 'Load more' }).click();
    await vi.advanceTimersByTimeAsync(9_000);
    expect(server.asked).toHaveLength(before + 1);
    expect(screen.queryByRole('alert')).toBeNull();
    await vi.advanceTimersByTimeAsync(1_500);
    vi.useRealTimers();
    expect(await screen.findByRole('alert')).toHaveTextContent(
        /Could not load more/,
    );
    expect(
        screen.getByRole('button', { name: 'Load more' }),
    ).not.toHaveAttribute('aria-disabled');

    router.visit(FORM);
    await userEvent.type(await field(), 'Rahim');
    server.isTextOpen = true;
    const asked = server.asked.length;
    older.resolve();

    await expectTheFormStays(asked);
});

it('the bell asks nothing by itself, not after an hour and not when somebody comes back; a press on it leads to the text', async () => {
    router.visit(FORM);
    await userEvent.type(await field(), 'Rahim');
    server.isTextOpen = true;
    const asked = server.asked.length;
    const { listeners } = live;

    vi.useFakeTimers();
    await vi.advanceTimersByTimeAsync(3_600_000);
    vi.useRealTimers();
    live.news();
    window.dispatchEvent(new Event('focus'));
    document.dispatchEvent(new Event('visibilitychange'));

    await expectTheFormStays(asked);
    expect(live.listeners).toBe(listeners);

    await userEvent.click(screen.getByRole('link', { name: /notification/i }));
    expect(
        await screen.findByRole('heading', { name: 'Read the new text' }),
    ).toBeInTheDocument();
});
