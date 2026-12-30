// WB-11, who to call and where to go (plan-WP-15 decision 33): 999 is in the page itself, and what is shown stays when the line is down.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import Emergency from './emergency';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

describeSitePage(Emergency, 'emergency');

beforeEach(() => {
    vi.clearAllMocks();
});

const hrefs = () =>
    main()
        .getAllByRole('link')
        .map((link) => link.getAttribute('href'));

describe('the emergency page', () => {
    it('has 999 first, then a line for every number, as plain links', () => {
        showSitePage(Emergency, 'emergency');

        expect(hrefs()[0]).toBe('tel:999');
        expect(hrefs()).toEqual(
            expect.arrayContaining(['tel:16263', 'tel:+8801711000095']),
        );
        expect(hrefs()).toContain(
            'https://www.google.com/maps/search/?api=1&query=23.70%2C90.40',
        );
    });

    it('has 999 with nothing published at all', () => {
        showSitePage(Emergency, 'emergency', {
            props: {
                helplines: [{ name: '999', number: '999', available: null }],
                hospitals: null,
                district: null,
                upazila: null,
                upazilas: [],
            },
        });

        expect(hrefs()).toEqual(['tel:999']);
    });

    it('asks for one place, and keeps the page when no answer comes', async () => {
        showSitePage(Emergency, 'emergency');
        await userEvent
            .setup()
            .selectOptions(
                screen.getByRole('combobox', { name: 'Upazila' }),
                'u-1',
            );

        const [, place, visit] = get.mock.calls[0]!;
        expect(place).toEqual({ upazila: 'u-1' });
        let kept: unknown;
        act(() => {
            kept = visit!.onNetworkError!(new Error('offline'));
        });
        expect(kept).toBe(false);
        expect(screen.getByRole('alert')).toBeInTheDocument();
        expect(
            screen.getByText('Sample district hospital'),
        ).toBeInTheDocument();
    });
});
