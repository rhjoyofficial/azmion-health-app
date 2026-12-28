// The page of a video is left while a press waits for its turn or is on its way (plan-WP-23, 23a): it asks first, and when it is left
// all the same the next page says what became of the press. With the real Inertia client in Chromium: a new visit of that client ends
// the write that is under way, which a stand-in would not show. Only the server is played, and it answers when the test lets it.
import { createInertiaApp, router } from '@inertiajs/react';
import {
    cleanup,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import type { ComponentType } from 'react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { toast } from '@/kit/feedback/toast';
import { like, w } from '@/kit/test/lang-words';
import { siteProps } from '@/kit/test/site-props';
import { myVideo, myVideos } from '@/kit/test/video-fixtures';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import EditVideo from './edit';
import MyVideos from './index';

vi.unmock('@inertiajs/react');

const word = (key: string) => w('en', `videos_common.${key}`);
const { actions, version } = myVideo();
const startUrl = window.location.href;
let place: HTMLElement | null = null;

type Asked = { name: string; version?: string };
type Answer = { status: number; data: string; headers: object };

const pages: Record<string, ComponentType<never>> = {
    'console/videos/edit': EditVideo as ComponentType<never>,
    'console/videos/index': MyVideos as ComponentType<never>,
};
const path = (url: string) => new URL(url, window.location.origin).pathname;
const PAGE = '/console/videos/one';

const answerWith = (
    component: string,
    props: object,
    url: string,
    errors: Record<string, string> = {},
) => ({
    component,
    props: { ...siteProps('en'), ...props, errors },
    url,
    version: null,
    clearHistory: false,
    encryptHistory: false,
});
const edit = (now = version, errors = {}) =>
    answerWith('console/videos/edit', myVideo({ version: now }), PAGE, errors);
const list = () =>
    answerWith('console/videos/index', myVideos(), path(actions.back));
const sent = (page: object): Answer => ({
    status: 200,
    data: JSON.stringify(page),
    headers: { 'x-inertia': 'true' },
});

class Server {
    asked: Asked[] = [];
    isListDown = false;
    private held: ((answer: Answer) => void)[] = [];

    get writes() {
        return this.asked.filter(({ name }) => !name.startsWith('GET'));
    }

    request = async ({
        method,
        url,
        data,
    }: {
        method: string;
        url: string;
        data?: unknown;
    }): Promise<Answer> => {
        const name = `${method.toUpperCase()} ${path(url)}`;
        const got =
            data instanceof FormData
                ? data.get('version')
                : (data as { version?: string } | undefined)?.version;
        this.asked.push({ name, version: got as string | undefined });

        if (!name.startsWith('GET')) {
            return new Promise((resolve) => this.held.push(resolve));
        }

        if (path(url) !== path(actions.back)) {
            return sent(edit('W/"fresh"', { stale_write: 'Someone else.' }));
        }

        if (this.isListDown) {
            throw new Error('no line');
        }

        return sent(list());
    };

    /** The answer to the write that is on its way. */
    answer(answer: Answer) {
        this.held.shift()!(answer);
    }
}

async function open(first: object = edit()) {
    await browser.viewport(1280, 900);
    await preloadMessages('en');
    const server = new Server();
    place = document.createElement('div');
    place.id = 'app';
    document.body.append(place);
    await createInertiaApp({
        page: first as never,
        resolve: (name: string) => pages[name] as never,
        layout: () => KitRoot,
        progress: false,
        http: { request: server.request } as never,
        setup: ({ App, props }) => {
            render(
                <TooltipProvider delayDuration={0}>
                    <App {...props} />
                </TooltipProvider>,
                { container: place! },
            );
        },
    });

    return server;
}

const button = (key: string) =>
    screen.findByRole('button', { name: word(key) });
const question = () =>
    screen.findByRole('alertdialog', { name: word('leave.title') });
const inQuestion = async (key: string) =>
    userEvent.click(
        within(await question()).getByRole('button', { name: word(key) }),
    );
const expectList = () =>
    screen.findByRole('heading', {
        level: 1,
        name: w('en', 'console_videos.title'),
    });

async function saveText() {
    await userEvent.click(await button('form.save'));
}

/** The text is on its way, the subtitles wait behind it. */
async function saveTwo(server: Server) {
    await userEvent.upload(
        await screen.findByLabelText(
            like('en', 'videos_common.form.subtitles'),
        ),
        new File(['WEBVTT'], 'one.vtt', { type: 'text/vtt' }),
    );
    await saveText();
    await expect.poll(() => server.writes).toHaveLength(1);
    await userEvent.click(await button('form.subtitles_save'));
}

const leaveByLink = async () =>
    userEvent.click(
        screen.getByRole('link', { name: w('en', 'console_videos.back') }),
    );

afterEach(() => {
    // Sonner keeps what is said for the next region that stands.
    toast.dismiss();
    cleanup();
    place?.remove();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

describe('leaving while a press is not through', () => {
    it('asks, and staying loses nothing', async () => {
        const server = await open();
        await saveTwo(server);
        await leaveByLink();
        await inQuestion('leave.stay');
        expect(server.asked).toHaveLength(1);

        server.answer(sent(edit('W/"2"')));
        await expect.poll(() => server.writes).toHaveLength(2);
        expect(server.writes[1]).toEqual({
            name: `POST ${path(actions.captions!)}`,
            version: 'W/"2"',
        });
        server.answer(sent(edit('W/"3"')));
        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).toBeNull(),
        );
        // Everything is through: the page is left as always.
        await leaveByLink();
        await expectList();
        expect(screen.queryByText(word('form.not_sent_gone'))).toBeNull();
    });

    it('left all the same: the next page says once that the press that waited was not sent', async () => {
        const server = await open();
        await saveTwo(server);
        await leaveByLink();
        await inQuestion('leave.go');

        await expectList();
        expect(
            await screen.findAllByText(word('form.not_sent_gone')),
        ).toHaveLength(1);
        expect(screen.queryByText(word('form.left_unsure'))).toBeNull();
        expect(server.writes).toHaveLength(1);
    });

    it('left while the only press is on its way: the next page says that nobody knows', async () => {
        const server = await open();
        await saveText();
        await expect.poll(() => server.writes).toHaveLength(1);
        await leaveByLink();
        await inQuestion('leave.go');

        await expectList();
        expect(
            await screen.findAllByText(word('form.left_unsure')),
        ).toHaveLength(1);
        expect(screen.queryByText(word('form.not_sent_gone'))).toBeNull();
    });

    it('goes where the person wanted when every press went through while the question stood', async () => {
        const server = await open();
        await saveTwo(server);
        await leaveByLink();
        await question();
        server.answer(sent(edit('W/"2"')));
        await expect.poll(() => server.writes).toHaveLength(2);
        await question();
        server.answer(sent(edit('W/"3"')));

        await expectList();
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.queryByText(word('form.left_unsure'))).toBeNull();
    });

    it('stays when a press was refused while the question stood, and shows why', async () => {
        const server = await open();
        await saveTwo(server);
        await leaveByLink();
        await question();
        server.answer(sent(edit(version, { title: 'Too short.' })));

        expect(await screen.findByText('Too short.')).toBeVisible();
        expect(screen.getByText(word('form.not_sent_after'))).toBeVisible();
        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).toBeNull(),
        );
        expect(server.asked).toHaveLength(1);
    });

    it('asks for "Back" of the browser as well', async () => {
        const server = await open(list());
        // Two pages of Inertia in the history of the browser.
        router.visit(path(actions.back));
        await expect.poll(() => server.asked).toHaveLength(1);
        await expectList();
        router.visit(PAGE);
        await saveTwo(server);
        window.history.back();
        await question();
        expect(window.location.pathname).toBe(PAGE);
        await inQuestion('leave.go');

        await expectList();
        expect(
            await screen.findAllByText(word('form.not_sent_gone')),
        ).toHaveLength(1);
    });

    it('the page that was wanted does not come: this one stays, and says of each press what is known', async () => {
        const server = await open();
        server.isListDown = true;
        const stop = router.on('networkError', () => false);
        await saveTwo(server);
        await leaveByLink();
        await inQuestion('leave.go');

        expect(await screen.findByText(word('form.no_answer'))).toBeVisible();
        expect(screen.getByText(word('form.not_sent_after'))).toBeVisible();
        expect(await button('form.save')).toBeEnabled();
        stop();
    });
});

describe('leaving with words that are typed and not saved', () => {
    const title = () =>
        screen.findByRole('textbox', {
            name: like('en', 'videos_common.form.title'),
        });
    const TYPED = 'Sample: a better title';

    it('asks, and staying keeps the words', async () => {
        const server = await open();
        await userEvent.fill(await title(), TYPED);
        await leaveByLink();

        expect(await question()).toHaveTextContent(word('leave.words'));
        await inQuestion('leave.stay');
        expect(await title()).toHaveValue(TYPED);
        expect(server.asked).toHaveLength(0);
    });

    it('left all the same: the next page says nothing of a press, there was none', async () => {
        await open();
        await userEvent.fill(await title(), TYPED);
        await leaveByLink();
        await inQuestion('leave.go');

        await expectList();
        expect(screen.queryByText(word('form.not_sent_gone'))).toBeNull();
        expect(screen.queryByText(word('form.left_unsure'))).toBeNull();
    });

    it('goes on by itself when the words are saved while the question stands, and asks no more', async () => {
        const server = await open();
        await userEvent.fill(await title(), TYPED);
        await saveText();
        await expect.poll(() => server.writes).toHaveLength(1);
        await leaveByLink();
        await question();
        const saved = edit('W/"2"');
        server.answer(
            sent({
                ...saved,
                props: {
                    ...saved.props,
                    text: { ...myVideo().text, title: TYPED },
                },
            }),
        );

        await expectList();
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.queryByText(word('form.left_unsure'))).toBeNull();
    });
});

describe('the page is loaded again or closed', () => {
    const isAsked = () => {
        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);

        return event.defaultPrevented;
    };

    it('the browser asks, and the page that comes says once what was not sent', async () => {
        const server = await open();
        expect(isAsked()).toBe(false);
        await saveTwo(server);
        expect(isAsked()).toBe(true);
        window.dispatchEvent(new PageTransitionEvent('pagehide'));
        cleanup();
        place?.remove();

        await open();
        expect(
            await screen.findAllByText(word('form.not_sent_gone')),
        ).toHaveLength(1);
        expect(window.sessionStorage.getItem('dorodi-press')).toBeNull();
    });
});

it('a stale write leads to the page of today by itself: no question, and nothing is said of a lost answer', async () => {
    const server = await open();
    await saveTwo(server);
    server.answer({
        status: 409,
        data: '{}',
        headers: {
            'content-type': 'application/problem+json',
            'x-inertia-redirect': `${window.location.origin}${PAGE}`,
        },
    });

    expect(await screen.findByText(word('form.not_sent_after'))).toBeVisible();
    expect(screen.queryByRole('alertdialog')).toBeNull();
    expect(screen.queryByText(word('form.no_answer'))).toBeNull();
    expect(await button('form.save')).toBeEnabled();
});
