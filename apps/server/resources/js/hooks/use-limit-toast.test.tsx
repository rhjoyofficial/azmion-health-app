// A used-up limit (HTTP 429, problem+json) in the staff area (review RW8E2, L7): the lock of an
// account, the data requests and the search by phone all have limits. Inertia cannot show such an
// answer as a page; the words of the server come as an error toast, the open dialog keeps what was
// typed, and nothing counts as done. With the REAL Inertia router and a fake network. The same
// hook serves the patient pages; its other answers are tested beside the toast (group E1).
import type { Page } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeAll, describe, expect, it, vi } from 'vite-plus/test';
import { KitToaster, toast } from '@/kit/feedback/toast';
import { lookupPage } from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import AccountLookup from '@/pages/admin/accounts/lookup';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

const LIMIT = 'Too many tries. Try again in 12 minutes.';
const sent: string[] = [];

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
            sent.push(
                `${config.method} ${new URL(String(config.url), 'https://dorodi.test').pathname}`,
            );

            return Promise.resolve({
                status: 429,
                data: JSON.stringify({ title: LIMIT, status: 429 }),
                headers: { 'content-type': 'application/problem+json' },
            });
        },
    });
    router.init({
        initialPage: {
            component: 'test',
            props: { errors: {} },
            url: '/admin/accounts',
            version: null,
        } as unknown as Page,
        resolveComponent: () => null as never,
        swapComponent: () => Promise.resolve(),
    });
});

describe('a used-up limit in the staff area', () => {
    it('is said in a toast; the dialog keeps the reason and can be sent again', async () => {
        const user = userEvent.setup();
        setAdminPage('/admin/accounts', {
            permissions: ['accounts.user_admin.search'],
        });
        renderKit(
            <>
                <AccountLookup {...lookupPage} />
                <KitToaster />
            </>,
        );

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        const dialog = () => within(screen.getByRole('alertdialog'));
        await user.type(
            dialog().getByRole('textbox'),
            'The owner reported a lost phone',
        );
        await user.click(
            dialog().getByRole('button', { name: 'Lock account' }),
        );

        expect(
            (await screen.findByText(LIMIT)).closest(
                '[data-testid="kit-toast"]',
            ),
        ).toHaveAttribute('data-tone', 'error');
        expect(document.querySelector('iframe')).toBeNull();
        expect(dialog().getByRole('textbox')).toHaveValue(
            'The owner reported a lost phone',
        );
        await waitFor(() =>
            expect(
                dialog().getByRole('button', { name: 'Lock account' }),
            ).toBeEnabled(),
        );
        await user.click(
            dialog().getByRole('button', { name: 'Lock account' }),
        );
        await waitFor(() => expect(sent).toHaveLength(2));
        act(() => {
            toast.dismiss();
        });
    });
});
