// PA-54, the health timeline (plan-WP-18 decision 24): the events by month, the newest first; one
// that has no page yet is plain words, and what the reader may not see is not hinted at.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import Timeline from './timeline';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
const states = vaultPageStates['patient/vault/timeline'];
const vault = '/app/people/p1/vault';

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, `${vault}/timeline`);
});

describe.each(looks)('the timeline, %s, %s', (locale, theme) => {
    it.each(['full', 'empty'] as const)(
        'has no axe violation: %s',
        async (name) => {
            wear(theme);

            const { container } = renderKit(
                <Timeline {...states[name].props} />,
                { locale },
            );

            await expectNoAxeViolations(container);
        },
    );
});

describe('the timeline', () => {
    it('puts the events under their month', () => {
        renderKit(<Timeline {...states.full.props} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Health timeline of Rahima Begum',
            }),
        ).toBeInTheDocument();
        expect(
            screen
                .getAllByRole('heading', { level: 2 })
                .map((heading) => heading.textContent),
        ).toEqual(['December 2026', 'November 2026']);

        const december = screen.getByRole('list', { name: 'December 2026' });

        expect(
            within(december).getByRole('link', { name: 'Blood test' }),
        ).toHaveAttribute('href', `${vault}/items/i1`);
        expect(december).toHaveTextContent('Paper · 01/12/2026');
    });

    it('reads no step of a process before an event', () => {
        renderKit(<Timeline {...states.full.props} />);

        expect(screen.queryByText('Done')).toBeNull();
    });

    it('shows an event without a page as words', () => {
        renderKit(<Timeline {...states.full.props} />);

        const november = screen.getByRole('list', { name: 'November 2026' });

        expect(november).toHaveTextContent('Consultation');
        expect(within(november).queryByRole('link')).not.toBeInTheDocument();
    });

    it('writes the months in Bangla with Bangla digits', () => {
        renderKit(<Timeline {...states.full.props} />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(
            screen.getByRole('heading', { name: 'ডিসেম্বর ২০২৬' }),
        ).toBeInTheDocument();
    });

    it('goes back to the list, says when it is empty, and loads more', async () => {
        const { unmount } = renderKit(<Timeline {...states.full.props} />);

        expect(
            screen.getByRole('link', { name: 'Back to the health records' }),
        ).toHaveAttribute('href', vault);
        await userEvent.click(
            screen.getByRole('button', { name: 'Load more' }),
        );
        expect(get.mock.lastCall?.[1]).toEqual({ cursor: 'next-1' });
        unmount();

        renderKit(<Timeline {...states.empty.props} />);
        expect(
            screen.getByText('Nothing on the timeline yet'),
        ).toBeInTheDocument();
    });

    it('says when the next events could not be loaded', async () => {
        renderKit(<Timeline {...states.full.props} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Load more' }),
        );
        const { onNetworkError } = get.mock.lastCall![2] as unknown as {
            onNetworkError: () => false;
        };
        act(() => {
            onNetworkError();
        });

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Could not load more',
        );
        expect(screen.getByText('Blood test')).toBeInTheDocument();
    });
});
