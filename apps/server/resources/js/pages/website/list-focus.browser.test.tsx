// The focus after a search, a chip and a page link of the two lists (review R4 of WP-10). Another state of a
// list is another page to Inertia: everything is mounted again and the pressed control is gone. The real
// Inertia client runs here (router, page swap), in Chromium; only the server is played.
import { createInertiaApp } from '@inertiajs/react';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ComponentType } from 'react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { siteDoctorsProps } from '@/kit/test/site-fixtures-doctors';
import { siteVideosProps } from '@/kit/test/site-fixtures-videos';
import { siteProps } from '@/kit/test/site-props';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import Doctors from './doctors';
import Videos from './videos';

// The real Inertia client in this file (browser-setup.ts mocks it for every other page test).
vi.unmock('@inertiajs/react');

const startUrl = window.location.href;
let place: HTMLElement | null = null;

afterEach(() => {
    cleanup();
    place?.remove();
    // Inertia moved the address to the list; the next test starts where the runner left it.
    window.history.replaceState(null, '', startUrl);
});

// Inertia keeps the first `resolve` of a file for every page after it, so one table serves both lists.
const lists: Record<string, ComponentType<never>> = {
    'website/doctors': Doctors as ComponentType<never>,
    'website/videos': Videos as ComponentType<never>,
};

/** Opens a list; the server answers every visit with it, or with nothing at all while `down`. */
async function open(component: string, props: object, url: string) {
    await browser.viewport(1280, 900);
    await preloadMessages('en');
    const server = { down: false, asked: [] as string[] };
    const answer = (at: string) => ({
        component,
        props: { ...siteProps('en'), ...props },
        url: at,
        version: null,
        clearHistory: false,
        encryptHistory: false,
    });

    place = document.createElement('div');
    place.id = 'app';
    document.body.append(place);
    await createInertiaApp({
        page: answer(url) as never,
        resolve: (name: string) => lists[name] as never,
        layout: () => KitRoot,
        progress: false,
        http: {
            request: async (config: { url: string }) => {
                const asked = new URL(config.url, window.location.origin);
                server.asked.push(asked.pathname + asked.search);

                return server.down
                    ? { status: 502, data: 'Bad gateway', headers: {} }
                    : {
                          status: 200,
                          data: JSON.stringify(
                              answer(asked.pathname + asked.search),
                          ),
                          headers: { 'x-inertia': 'true' },
                      };
            },
        } as never,
        setup: ({ App, props: app }) => {
            render(
                <TooltipProvider delayDuration={0}>
                    <App {...app} />
                </TooltipProvider>,
                { container: place! },
            );
        },
    });

    return server;
}

const main = () => within(screen.getByRole('main'));
const press = async (control: HTMLElement) => {
    control.focus();
    await userEvent.keyboard('{Enter}');
};

describe('the doctor list', () => {
    const show = () =>
        open('website/doctors', siteDoctorsProps('en'), '/en/doctors');
    const heading = () =>
        main().findByRole('heading', { level: 2, name: 'Doctors' });

    it('does not take the focus when the page is opened', async () => {
        await show();
        await heading();

        expect(document.body).toHaveFocus();
    });

    it.each([
        ['a chip', () => main().getAllByRole('link', { name: 'All' })[0]!],
        ['a page link', () => main().getByRole('link', { name: 'Next' })],
        ['the search', () => main().getByRole('button', { name: 'Search' })],
    ])(
        '%s: the focus goes to the heading of the new list',
        async (_, control) => {
            const server = await show();
            await heading();

            await press(control());

            await expect.poll(() => server.asked).toHaveLength(1);
            await expect.poll(heading).toHaveFocus();
            // From there the next Tab stands on the first doctor.
            await userEvent.keyboard('{Tab}');
            expect(main().getAllByRole('article')[0]).toContainElement(
                document.activeElement as HTMLElement,
            );
        },
    );

    it('a list that does not come: the focus stands at the list, where the words are', async () => {
        const server = await show();
        await heading();
        server.down = true;

        await press(main().getByRole('link', { name: 'Next' }));

        expect(
            await screen.findByText('The doctor list could not be loaded'),
        ).toBeVisible();
        expect(await heading()).toHaveFocus();
    });
});

describe('the video list', () => {
    const show = () =>
        open('website/videos', siteVideosProps('en'), '/en/videos');
    const list = () => main().findByRole('region', { name: 'Health videos' });

    it.each([
        ['the topic', () => main().getByRole('button', { name: 'Diabetes' })],
        [
            'a page link',
            () => main().getByRole('link', { name: 'Older videos' }),
        ],
        ['the search', () => main().getByRole('button', { name: 'Search' })],
    ])('%s: the focus goes to the new list', async (_, control) => {
        const server = await show();
        await list();

        await press(control());

        await expect.poll(() => server.asked).toHaveLength(1);
        await expect.poll(list).toHaveFocus();
    });
});
