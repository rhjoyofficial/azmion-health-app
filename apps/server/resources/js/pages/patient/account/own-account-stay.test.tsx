// The end of an own-account move (plan-WP-08 decision 38): stay in the family as an adult or not now.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { OwnAccountStayPageProps } from '@/types/accounts-pages';
import OwnAccountStay from './own-account-stay';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: OwnAccountStayPageProps = {
    familyName: 'Family of Karim',
    until: '2027-01-22T04:00:00Z',
    documents: [
        {
            key: 'family_membership',
            version: 3,
            locale: 'en',
            required: true,
            title: 'Being in a family',
            body: ['The family sees your name.'],
            isDraft: false,
        },
    ],
    actions: { stay: '/app/family/stay', back: '/app/family' },
};

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/family/stay');
});

describe.each(looks)('stay in the family, %s, %s', (locale, theme) => {
    it('has no axe violation', async () => {
        wear(theme);

        const { container } = renderKit(<OwnAccountStay {...props} />, {
            locale,
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en'
                ? 'Your record is yours now'
                : 'আপনার রেকর্ড এখন আপনার',
        );
        await expectNoAxeViolations(container);
    });
});

describe('stay in the family', () => {
    it('names the family and says that staying shares nothing', () => {
        renderKit(<OwnAccountStay {...props} />);

        expect(screen.getByText(/Family of Karim/)).toBeVisible();
        expect(screen.getByText(/Staying shares nothing/)).toBeVisible();
        expect(screen.getByRole('link', { name: 'Not now' })).toHaveAttribute(
            'href',
            '/app/family',
        );
    });

    it('sends nothing without the tick, then the tick with the version shown', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccountStay {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Stay in the family' }),
        );
        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText('Tick the required box to go on.'),
        ).toBeVisible();

        await user.click(screen.getByRole('checkbox'));
        await user.click(
            screen.getByRole('button', { name: 'Stay in the family' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/family/stay');
        expect(post.mock.calls[0]?.[1]).toEqual({
            ticks: { family_membership: true },
            versions: { family_membership: 3 },
            shownLocale: 'en',
        });
    });
});
