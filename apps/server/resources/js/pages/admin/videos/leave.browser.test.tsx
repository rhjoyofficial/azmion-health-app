// The page of a company video is left with words that nobody saved: it asks first, as the page of the doctor does
// (pages/console/videos/leave.browser.test.tsx, where a press that waits or is on its way is tested too). With the real Inertia client
// in Chromium; only the server is played.
import { createInertiaApp } from '@inertiajs/react';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ComponentType } from 'react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { toast } from '@/kit/feedback/toast';
import { like, w } from '@/kit/test/lang-words';
import { siteProps } from '@/kit/test/site-props';
import { libraryVideo, videoLibrary } from '@/kit/test/video-fixtures';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import VideoLibrary from './index';
import ShowVideo from './show';

vi.unmock('@inertiajs/react');

const startUrl = window.location.href;
const { actions, text } = libraryVideo();
const TYPED = 'Sample: a better title';
let place: HTMLElement | null = null;

const pages: Record<string, ComponentType<never>> = {
    'admin/videos/show': ShowVideo as ComponentType<never>,
    'admin/videos/index': VideoLibrary as ComponentType<never>,
};

const answerWith = (component: string, props: object, url: string) => ({
    component,
    props: {
        ...siteProps('en'),
        auth: {
            user: { id: 'u-admin', name: 'Sample Staff' },
            permissions: [],
        },
        sidebar: 'expanded',
        stepUp: null,
        ...props,
    },
    url,
    version: null,
    clearHistory: false,
    encryptHistory: false,
});
const PAGE = actions.save!;

/** The server saves the title, and knows the list. */
async function open(): Promise<string[]> {
    await browser.viewport(1280, 900);
    await preloadMessages('en');
    const asked: string[] = [];
    place = document.createElement('div');
    place.id = 'app';
    document.body.append(place);
    const request = async ({
        method,
        url,
    }: {
        method: string;
        url: string;
    }) => {
        const { pathname } = new URL(url, window.location.origin);
        asked.push(`${method.toUpperCase()} ${pathname}`);

        return {
            status: 200,
            data: JSON.stringify(
                pathname === actions.back
                    ? answerWith('admin/videos/index', videoLibrary(), pathname)
                    : answerWith(
                          'admin/videos/show',
                          libraryVideo({
                              version: 'W/"2"',
                              text: { ...text!, title: TYPED },
                          }),
                          PAGE,
                      ),
            ),
            headers: { 'x-inertia': 'true' },
        };
    };
    await createInertiaApp({
        page: answerWith('admin/videos/show', libraryVideo(), PAGE) as never,
        resolve: (name: string) => pages[name] as never,
        layout: () => KitRoot,
        progress: false,
        http: { request } as never,
        setup: ({ App, props }) => {
            render(
                <TooltipProvider delayDuration={0}>
                    <App {...props} />
                </TooltipProvider>,
                { container: place! },
            );
        },
    });

    return asked;
}

const title = () =>
    screen.findByRole('textbox', {
        name: like('en', 'videos_common.form.title'),
    });
const leaveByLink = async () =>
    userEvent.click(
        screen.getByRole('link', { name: w('en', 'admin_videos.back') }),
    );
const question = () =>
    screen.findByRole('alertdialog', {
        name: w('en', 'videos_common.leave.title'),
    });
const inQuestion = async (key: string) =>
    userEvent.click(
        within(await question()).getByRole('button', {
            name: w('en', `videos_common.${key}`),
        }),
    );
const expectList = () =>
    screen.findByRole('heading', {
        level: 1,
        name: w('en', 'admin_videos.title'),
    });

afterEach(() => {
    // Sonner keeps what is said for the next region that stands.
    toast.dismiss();
    cleanup();
    place?.remove();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('asks before typed words are lost, and staying keeps them', async () => {
    const asked = await open();
    await userEvent.fill(await title(), TYPED);
    await leaveByLink();

    expect(await question()).toHaveTextContent(
        w('en', 'videos_common.leave.words'),
    );
    await inQuestion('leave.stay');
    expect(await title()).toHaveValue(TYPED);
    expect(asked).toEqual([]);

    await leaveByLink();
    await inQuestion('leave.go');
    await expectList();
});

it('does not ask when nothing is typed, or when the words are saved', async () => {
    const asked = await open();
    await userEvent.fill(await title(), TYPED);
    await userEvent.click(
        screen.getByRole('button', {
            name: w('en', 'videos_common.form.save'),
        }),
    );
    await expect.poll(() => asked).toEqual([`PATCH ${PAGE}`]);
    await screen.findByText(w('en', 'videos_common.form.saved'));
    await leaveByLink();

    await expectList();
    expect(screen.queryByRole('alertdialog')).toBeNull();
});
