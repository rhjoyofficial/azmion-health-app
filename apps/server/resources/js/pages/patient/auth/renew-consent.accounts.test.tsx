// What WP-08 adds to the re-consent page (plan-WP-08 decisions 24 and 50), all from optional props
// the page contract does not have yet, so the page of WP-07 is unchanged without them
// (renew-consent.test.tsx): "AI listening: off (your choice)", the pages a person can still reach
// (consent history, devices, sign out, beside the data rights), and "Consent needed for {name}"
// for each dependant, which opens that dependant's own consent page. Nothing is sent for a
// dependant from this page.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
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
    dataRightsUrl: '/app/account/data-rights',
    problem: null,
    actions: { submit: '/app/consent/renew' },
};

const links = {
    consentHistory: '/app/people/p1/consents',
    devices: '/app/settings/security',
    signOut: '/app/sign-out',
};

const dependantsDue = [
    {
        personId: 'p2',
        name: 'Nusrat Jahan',
        consentUrl: '/app/people/p2/consents/renew',
    },
    {
        personId: 'p3',
        name: 'Farid Ahmed',
        consentUrl: '/app/people/p3/consents/renew',
    },
];

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(looks)(
    'renew consent with the WP-08 parts, %s, %s',
    (locale, theme) => {
        it('has one h1 and no axe violation', async () => {
            wear(theme);

            const { container } = renderKit(
                <RenewConsent
                    {...props}
                    aiListeningOff
                    links={links}
                    dependantsDue={dependantsDue}
                />,
                { locale },
            );

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            await expectNoAxeViolations(container);
        });
    },
);

describe('renew consent with the WP-08 parts', () => {
    it('shows none of them with the props of WP-07', () => {
        renderKit(<RenewConsent {...props} />);

        expect(screen.queryByText(/AI listening/)).toBeNull();
        expect(screen.queryByText(/Consent needed/)).toBeNull();
        expect(
            screen.queryByRole('navigation', { name: 'You can still open' }),
        ).toBeNull();
        expect(screen.queryByRole('button', { name: 'Sign out' })).toBeNull();
    });

    it("says that AI listening stays off by the person's own choice", () => {
        const view = renderKit(<RenewConsent {...props} aiListeningOff />);

        expect(
            screen.getByText('AI listening: off (your choice)'),
        ).toBeVisible();

        view.rerender(<RenewConsent {...props} aiListeningOff={false} />);

        expect(screen.queryByText(/AI listening/)).toBeNull();
    });

    it('links the pages that stay open: data rights, consent history, devices', () => {
        renderKit(<RenewConsent {...props} links={links} />);

        const nav = screen.getByRole('navigation', {
            name: 'You can still open',
        });

        expect(
            within(nav).getByRole('link', { name: 'My data rights' }),
        ).toHaveAttribute('href', '/app/account/data-rights');
        expect(
            within(nav).getByRole('link', { name: 'Consent history' }),
        ).toHaveAttribute('href', '/app/people/p1/consents');
        expect(
            within(nav).getByRole('link', { name: 'Devices' }),
        ).toHaveAttribute('href', '/app/settings/security');
    });

    it('"Sign out" POSTs to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<RenewConsent {...props} links={links} />);

        await user.click(screen.getByRole('button', { name: 'Sign out' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/app/sign-out',
            {},
            expect.any(Object),
        );
    });

    it("lists each dependant whose consent is due as a link to that person's consent page", () => {
        renderKit(<RenewConsent {...props} dependantsDue={dependantsDue} />);

        const list = screen.getByRole('list', {
            name: 'Consent for your family members',
        });
        const items = within(list).getAllByRole('link');

        expect(items).toHaveLength(2);
        expect(items[0]).toHaveTextContent('Consent needed for Nusrat Jahan');
        expect(items[0]).toHaveAttribute(
            'href',
            '/app/people/p2/consents/renew',
        );
        expect(items[1]).toHaveTextContent('Consent needed for Farid Ahmed');
        expect(items[1]).toHaveAttribute(
            'href',
            '/app/people/p3/consents/renew',
        );
        expect(
            screen.getByText(
                'You can do this later. It does not stop your own care.',
            ),
        ).toBeVisible();
    });

    it('shows no family list for an empty list', () => {
        renderKit(<RenewConsent {...props} dependantsDue={[]} />);

        expect(
            screen.queryByRole('list', {
                name: 'Consent for your family members',
            }),
        ).toBeNull();
    });

    it("agreeing still sends only the person's own ticks and versions", async () => {
        const user = userEvent.setup();
        renderKit(
            <RenewConsent
                {...props}
                aiListeningOff
                links={links}
                dependantsDue={dependantsDue}
            />,
        );

        await user.click(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        );
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post).toHaveBeenCalledTimes(1);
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
});
