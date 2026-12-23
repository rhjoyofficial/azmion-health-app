// Group B messages (plan-WP-06 decision 26, rows 32 to 36, R15, R21): Toast over Sonner, Banner,
// OfflineBanner, Alert, Emergency button and block, Tooltip, ErrorPage.
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { Button } from '@/kit/actions/button';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { Alert } from './alert';
import type { AlertTone } from './alert';
import { Banner, OfflineBanner } from './banner';
import type { BannerKind } from './banner';
import { EmergencyBlock, EmergencyButton } from './emergency';
import { ErrorPage } from './error-page';
import type { ErrorStatus } from './error-page';
import { KitToaster, toast } from './toast';
import { Tooltip } from './tooltip';

describe('Toast', () => {
    afterEach(() => {
        act(() => {
            toast.dismiss();
        });
    });

    it('shows a neutral toast inside one polite live region named in the page language', async () => {
        renderKit(<KitToaster />, { locale: 'bn' });

        act(() => {
            toast.show('Link copied');
        });

        const region = screen.getByRole('region', { name: 'বিজ্ঞপ্তি' });
        expect(region).toHaveAttribute('aria-live', 'polite');
        expect(await screen.findByText('Link copied')).toBeInTheDocument();
        expect(region).toContainElement(screen.getByText('Link copied'));
        await expectNoAxeViolations(region);
    });

    it.each([
        ['show', 'neutral'],
        ['success', 'success'],
        ['error', 'error'],
    ] as const)('toast.%s renders the %s tone', async (method, tone) => {
        renderKit(<KitToaster />);

        act(() => {
            toast[method]('Prescription saved');
        });

        const card = await screen.findByTestId('kit-toast');
        expect(card).toHaveAttribute('data-tone', tone);
        expect(card).toHaveTextContent('Prescription saved');
    });

    it('an action runs once and closes the toast', async () => {
        const user = userEvent.setup();
        const retry = vi.fn();
        renderKit(<KitToaster />);

        act(() => {
            toast.error('Could not send. Will try again.', {
                action: { label: 'Retry', onClick: retry },
            });
        });

        await user.click(await screen.findByRole('button', { name: 'Retry' }));
        expect(retry).toHaveBeenCalledOnce();
        await waitFor(() =>
            expect(
                screen.queryByText('Could not send. Will try again.'),
            ).toBeNull(),
        );
    });

    it('Alt+T does not grab the browser key', () => {
        renderKit(<KitToaster />);
        act(() => {
            toast.show('Saved');
        });

        fireEvent.keyDown(document, { key: 't', code: 'KeyT', altKey: true });

        expect(
            screen.getByRole('region').contains(document.activeElement),
        ).toBe(false);
    });
});

describe('Banner', () => {
    it.each([
        ['offline', 'You are offline'],
        ['ai_unavailable', 'AI helper is resting'],
        ['sandbox', 'Sandbox: test data only'],
        ['call_service_down', 'Video calls have a problem'],
    ] as const)('%s: default title and body', async (kind, title) => {
        const { container } = renderKit(<Banner kind={kind} />);

        expect(screen.getByText(title)).toBeInTheDocument();
        expect(container.querySelector('svg')).toHaveAttribute(
            'aria-hidden',
            'true',
        );
        await expectNoAxeViolations(container);
    });

    it('info: caller words and an action button', async () => {
        const user = userEvent.setup();
        const add = vi.fn();
        renderKit(
            <Banner
                kind="info"
                title="New: family profiles"
                message="Add your parents and children to book for them."
                action={{ label: 'Add family', onClick: add }}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Add family' }));
        expect(add).toHaveBeenCalledOnce();
    });

    it('Bangla words on a Bangla page', () => {
        renderKit(<Banner kind="offline" />, { locale: 'bn' });

        expect(screen.getByText('আপনি অফলাইনে আছেন')).toBeInTheDocument();
    });

    // Owner decision (verifier round 3): banners follow the theme through tokens, never a fixed
    // ink on a fixed tint (that stayed Light in Night).
    it('paints with theme tokens only, so it follows Light and Night', () => {
        const kinds: BannerKind[] = [
            'offline',
            'ai_unavailable',
            'sandbox',
            'call_service_down',
        ];

        for (const kind of kinds) {
            const { container, unmount } = renderKit(<Banner kind={kind} />);
            expect(container.innerHTML).toContain('text-text-primary');
            expect(container.innerHTML).toContain('bg-surface-');
            expect(container.innerHTML).not.toMatch(
                /text-ink-|bg-(warning|danger|info|ai)-\d/u,
            );
            unmount();
        }
    });
});

describe('OfflineBanner', () => {
    function setOnline(online: boolean) {
        Object.defineProperty(navigator, 'onLine', {
            configurable: true,
            get: () => online,
        });
        window.dispatchEvent(new Event(online ? 'online' : 'offline'));
    }

    afterEach(() => {
        setOnline(true);
    });

    it('shows inside a live region only while offline', () => {
        renderKit(<OfflineBanner />);
        const region = screen.getByRole('status');

        expect(region).toBeEmptyDOMElement();

        act(() => setOnline(false));
        expect(region).toHaveTextContent('You are offline');

        act(() => setOnline(true));
        expect(region).toBeEmptyDOMElement();
    });
});

describe('Alert', () => {
    it.each([
        ['danger', 'Error:'],
        ['warning', 'Warning:'],
        ['info', 'Information:'],
        ['ai', 'AI:'],
        ['success', 'Done:'],
    ] as const)(
        '%s: icon plus words, a hidden tone word for screen readers',
        async (tone, prefix) => {
            const { container } = renderKit(
                <Alert tone={tone as AlertTone} title="Alert title">
                    Alert body text goes here.
                </Alert>,
            );

            expect(container).toHaveTextContent(`${prefix} Alert title`);
            expect(container.querySelector('svg')).toBeInTheDocument();
            await expectNoAxeViolations(container);
        },
    );

    it('announce=true: danger is an alert, others a status', () => {
        const { unmount } = renderKit(
            <Alert tone="danger" title="Payment failed" announce />,
        );
        expect(screen.getByRole('alert')).toHaveTextContent('Payment failed');
        unmount();

        renderKit(<Alert tone="success" title="Saved" announce />);
        expect(screen.getByRole('status')).toHaveTextContent('Saved');
    });

    it('without announce it is plain content', () => {
        renderKit(<Alert tone="danger" title="Static" />);

        expect(screen.queryByRole('alert')).toBeNull();
    });
});

describe('Emergency', () => {
    it('block: title, body, the other language line, a tel:999 call link with Latin digits', async () => {
        const { container } = renderKit(
            <EmergencyBlock hospitalsHref="/hospitals" />,
            { locale: 'bn', digits: 'bangla' },
        );

        expect(
            screen.getByRole('heading', { name: 'বিপদের লক্ষণ? এখনই সাহায্য নিন' }),
        ).toBeInTheDocument();
        const call = screen.getByRole('link', { name: '999 নম্বরে কল করুন' });
        expect(call).toHaveAttribute('href', 'tel:999');
        expect(container).toHaveTextContent('999');
        expect(container).not.toHaveTextContent('৯৯৯');
        expect(screen.getByText(/Danger signs\? Call 999/)).toHaveAttribute(
            'lang',
            'en',
        );
        expect(
            screen.getByRole('link', { name: 'কাছের হাসপাতাল' }),
        ).toHaveAttribute('href', '/hospitals');
        await expectNoAxeViolations(container);
    });

    it('block on an English page carries the Bangla line marked lang=bn; no hospitals link without a target', () => {
        renderKit(<EmergencyBlock />);

        expect(screen.getByText(/বিপদের লক্ষণ থাকলে/)).toHaveAttribute(
            'lang',
            'bn',
        );
        expect(
            screen.queryByRole('link', { name: 'Nearest hospitals' }),
        ).toBeNull();
    });

    it('button: a red link to tel:999 that takes keyboard focus', async () => {
        const user = userEvent.setup();
        const { container } = renderKit(<EmergencyButton />);
        const link = screen.getByRole('link', { name: 'Emergency: call 999' });

        expect(link).toHaveAttribute('href', 'tel:999');
        await user.tab();
        expect(link).toHaveFocus();
        await expectNoAxeViolations(container);
    });
});

describe('Tooltip', () => {
    it('shows its label on keyboard focus and hides on Escape', async () => {
        const user = userEvent.setup();
        renderKit(
            <Tooltip label="Saved on this device only">
                <Button>Status</Button>
            </Tooltip>,
        );

        await user.tab();
        expect(screen.getByRole('button', { name: 'Status' })).toHaveFocus();
        expect(await screen.findByRole('tooltip')).toHaveTextContent(
            'Saved on this device only',
        );

        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('tooltip')).toBeNull());
    });

    it('shows on hover', async () => {
        const user = userEvent.setup();
        renderKit(
            <Tooltip label="More">
                <Button>Hover me</Button>
            </Tooltip>,
        );

        await user.hover(screen.getByRole('button', { name: 'Hover me' }));
        expect(await screen.findByRole('tooltip')).toHaveTextContent('More');
    });
});

describe('ErrorPage', () => {
    it.each([
        [403, 'You do not have permission'],
        [404, 'We could not find this page'],
        [419, 'This page has expired'],
        [500, 'Something went wrong'],
        [503, 'We will be back soon'],
    ] as const)('%s: heading and words', async (status, title) => {
        const { container } = renderKit(
            <ErrorPage status={status as ErrorStatus} />,
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            `Error ${status}`,
        );
        expect(screen.getByText(title)).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('419 and 500 offer Reload, which calls onReload', async () => {
        const user = userEvent.setup();
        const reload = vi.fn();
        renderKit(<ErrorPage status={419} onReload={reload} />, {
            locale: 'bn',
        });

        await user.click(
            screen.getByRole('button', { name: 'পাতাটি আবার লোড করুন' }),
        );
        expect(reload).toHaveBeenCalledOnce();
    });

    it('429 asks for a moment and offers Reload', async () => {
        const user = userEvent.setup();
        const reload = vi.fn();
        const { container } = renderKit(
            <ErrorPage status={429} onReload={reload} />,
        );

        expect(screen.getByText('Please wait a moment')).toBeInTheDocument();
        expect(container.querySelector('svg')).toBeInTheDocument();
        await user.click(
            screen.getByRole('button', { name: 'Reload the page' }),
        );
        expect(reload).toHaveBeenCalledOnce();
        await expectNoAxeViolations(container);
    });

    it('404 links home; 403 inline (compact) has no page heading', () => {
        const { unmount } = renderKit(
            <ErrorPage status={404} homeHref="/patient" />,
        );
        expect(
            screen.getByRole('link', { name: 'Go to the home page' }),
        ).toHaveAttribute('href', '/patient');
        unmount();

        renderKit(<ErrorPage status={403} compact />);
        expect(screen.queryByRole('heading', { level: 1 })).toBeNull();
        expect(
            screen.getByText('You do not have permission'),
        ).toBeInTheDocument();
    });
});
