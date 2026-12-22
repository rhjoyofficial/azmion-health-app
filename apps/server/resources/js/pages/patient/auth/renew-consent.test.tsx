// Re-consent at sign-in (FR-ACC-08, FL-43): what changed, agree again; declining the required
// tick says plainly it signs the person out and links the data rights page first.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { RenewConsentPageProps } from '@/types/auth-pages';
import RenewConsent from './renew-consent';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: RenewConsentPageProps = {
    documents: [
        {
            key: 'signup_required',
            version: 4,
            locale: 'en',
            required: true,
            title: 'Terms, privacy and recording',
            body: ['We keep your records safe.'],
            isDraft: false,
            changes: ['Recordings are now kept for 90 days.'],
        },
    ],
    dataRightsUrl: '/app/data-rights',
    problem: null,
    actions: { submit: '/app/consent/renew' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('renew consent, %s', (locale) => {
    it('shows what changed with no axe violation', async () => {
        const { container } = renderKit(<RenewConsent {...props} />, {
            locale,
        });

        expect(
            screen.getByText('Recordings are now kept for 90 days.'),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('renew consent', () => {
    it('agreeing sends the tick and the new version', async () => {
        const user = userEvent.setup();
        renderKit(<RenewConsent {...props} />);

        await user.click(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        );
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post).toHaveBeenCalledWith(
            '/app/consent/renew',
            {
                ticks: { signup_required: true },
                versions: { signup_required: 4 },
                shownLocale: 'en',
            },
            expect.any(Object),
        );
    });

    it('declining the required tick warns first, with the data rights link', async () => {
        const user = userEvent.setup();
        renderKit(<RenewConsent {...props} />);

        await user.click(screen.getByRole('button', { name: 'Continue' }));
        expect(post).not.toHaveBeenCalled();

        const dialog = screen.getByRole('alertdialog', {
            name: 'Continue without agreeing?',
        });
        expect(
            within(dialog).getByRole('link', { name: 'Your data rights' }),
        ).toHaveAttribute('href', '/app/data-rights');

        await user.click(
            within(dialog).getByRole('button', { name: 'Sign me out' }),
        );
        expect(post).toHaveBeenCalledWith(
            '/app/consent/renew',
            {
                ticks: { signup_required: false },
                versions: { signup_required: 4 },
                shownLocale: 'en',
            },
            expect.any(Object),
        );
    });

    it('"Go back" closes the warning and sends nothing', async () => {
        const user = userEvent.setup();
        renderKit(<RenewConsent {...props} />);

        await user.click(screen.getByRole('button', { name: 'Continue' }));
        await user.click(screen.getByRole('button', { name: 'Go back' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });
});
