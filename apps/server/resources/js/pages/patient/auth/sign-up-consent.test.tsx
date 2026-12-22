// WB-15 sign-up consent (plan-WP-07 decision 36): tick 1 required, tick 2 optional, each sent with
// the version read; the draft mark shows on a draft text. Both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SignUpConsentPageProps } from '@/types/auth-pages';
import SignUpConsent, { consentPayload } from './sign-up-consent';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SignUpConsentPageProps = {
    phoneMasked: '*******678',
    documents: [
        {
            key: 'signup_required',
            version: 3,
            locale: 'en',
            required: true,
            title: 'Terms, privacy and recording',
            body: ['We keep your records safe.', 'Consults may be recorded.'],
            isDraft: true,
        },
        {
            key: 'signup_optional',
            version: 1,
            locale: 'en',
            required: false,
            title: 'Improvement and offers',
            body: ['We may send you offers.'],
            isDraft: false,
        },
    ],
    problem: null,
    actions: { submit: '/app/sign-up/consent', cancel: '/app/sign-up/cancel' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('sign-up consent, %s', (locale) => {
    it('has the stepper, both documents and no axe violation', async () => {
        const { container } = renderKit(<SignUpConsent {...props} />, {
            locale,
        });

        expect(screen.getAllByRole('checkbox')).toHaveLength(2);
        expect(document.body).toHaveTextContent('*******678');
        await expectNoAxeViolations(container);
    });
});

describe('sign-up consent', () => {
    it('refuses to continue without the required tick and says why', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpConsent {...props} />);

        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('sends both ticks with the versions read', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpConsent {...props} />);

        await user.click(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        );
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post).toHaveBeenCalledWith(
            '/app/sign-up/consent',
            {
                ticks: { signup_required: true, signup_optional: false },
                versions: { signup_required: 3, signup_optional: 1 },
                shownLocale: 'en',
            },
            expect.any(Object),
        );
    });

    it('cancel posts to its own URL', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpConsent {...props} />);

        await user.click(screen.getByRole('button', { name: 'Cancel' }));

        expect(post.mock.calls[0]?.[0]).toBe('/app/sign-up/cancel');
    });

    it('consentPayload marks a missing tick as false', () => {
        expect(consentPayload(props.documents, {})).toEqual({
            ticks: { signup_required: false, signup_optional: false },
            versions: { signup_required: 3, signup_optional: 1 },
            shownLocale: 'en',
        });
    });

    it('sends the language of the texts on the page, not the language of the interface', async () => {
        const user = userEvent.setup();
        renderKit(
            <SignUpConsent
                {...props}
                documents={props.documents.map((document) => ({
                    ...document,
                    locale: 'bn' as const,
                }))}
            />,
            { locale: 'en' },
        );

        await user.click(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        );
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post.mock.calls[0]?.[1]).toMatchObject({ shownLocale: 'bn' });
    });
});
