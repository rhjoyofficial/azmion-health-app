// app.tsx loads the words of a page before it shows (plan-WP-10, lead decision K5). KitRoot would fetch missing
// words a moment later, so the end of the visit says nothing: this test watches every state of the page
// for a key that stands where a word belongs.
import { screen } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import { appIsAtRest } from '@/kit/test/app-at-rest';
import { messagesFor } from '@/kit/test/render';
import { siteProps } from '@/kit/test/site-props';

// The setup file replaces Inertia; this test is about the real one.
vi.mock('@inertiajs/react', (importOriginal) => importOriginal());
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));

it('a page outside the website never shows a key, not even for a moment', async () => {
    (
        globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
    ).IS_REACT_ACT_ENVIRONMENT = false;
    document.documentElement.lang = 'bn';
    const page = document.createElement('script');
    page.type = 'application/json';
    page.dataset.page = 'app';
    page.textContent = JSON.stringify({
        component: 'website/freeze',
        url: '/account/freeze',
        version: null,
        props: {
            ...siteProps('bn'),
            state: 'invalid',
            actions: { home: '/bn' },
        },
    });
    const place = document.createElement('div');
    place.id = 'app';
    document.body.append(page, place);
    const keys: string[] = [];
    new MutationObserver(() => {
        keys.push(...(place.textContent.match(/auth\.freeze\.\w+/g) ?? []));
    }).observe(place, { childList: true, subtree: true, characterData: true });

    await import('./app');
    await screen.findByRole(
        'heading',
        { level: 1, name: messagesFor('bn')['auth.freeze.title']! },
        { timeout: 20_000 },
    );

    expect(keys).toEqual([]);
    await appIsAtRest();
}, 60_000);
