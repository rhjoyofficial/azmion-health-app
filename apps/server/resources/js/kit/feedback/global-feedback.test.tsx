// The global feedback the lead wired (plan-WP-06 step 6): server flashes show through the kit
// toast in KitToaster, and every layout's banner slot shows the offline Banner when offline.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { LayoutBanners } from '@/kit/layouts/slots';
import { renderKit } from '@/kit/test/render';
import { KitToaster, toast } from './toast';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);

function flash(toast: { type: string; message: string }) {
    const handler = on.mock.calls.find(([name]) => name === 'flash')?.[1] as
        | ((event: CustomEvent) => void)
        | undefined;
    act(() => {
        handler?.(new CustomEvent('flash', { detail: { flash: { toast } } }));
    });
}

afterEach(() => {
    on.mockClear();
    toast.dismiss();
    Object.defineProperty(navigator, 'onLine', {
        configurable: true,
        get: () => true,
    });
});

describe('server flash toast', () => {
    it.each([
        ['success', 'success'],
        ['error', 'error'],
        ['info', 'neutral'],
        ['warning', 'neutral'],
    ])('a %s flash shows the %s kit toast', async (type, tone) => {
        renderKit(<KitToaster />);
        flash({ type, message: `Flash ${type}` });

        const card = (await screen.findByText(`Flash ${type}`)).closest(
            '[data-testid="kit-toast"]',
        );
        expect(card).toHaveAttribute('data-tone', tone);
    });
});

describe('offline banner slot', () => {
    it('is an empty status region online and the offline banner offline', () => {
        renderKit(<LayoutBanners />);
        expect(screen.getByRole('status')).toBeEmptyDOMElement();

        Object.defineProperty(navigator, 'onLine', {
            configurable: true,
            get: () => false,
        });
        act(() => {
            window.dispatchEvent(new Event('offline'));
        });

        expect(screen.getByRole('status')).toHaveTextContent('You are offline');
        // Nothing opens without a connection on the website, and no page says that it does (walk of 26 Dec, L8).
        expect(screen.getByRole('status')).toHaveTextContent(
            'What is on this page stays here. You can open other pages and save changes when you are back online.',
        );
    });
});
