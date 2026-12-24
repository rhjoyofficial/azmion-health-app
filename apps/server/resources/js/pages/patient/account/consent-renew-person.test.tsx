// Consent for a dependant (plan-WP-08 decision 50, FR-ACC-08): the sign-up texts due for one managed
// person, with what changed, each with its own tick; the manager gives them (context `reconsent`).
// The required tick is needed to save; leaving it for later is always possible and the page says
// what waits until then. A withdrawn AI listening stays off and the page says so (decision 24).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ConsentRenewPersonPageProps } from '@/types/accounts-pages';
import ConsentRenewPerson from './consent-renew-person';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: ConsentRenewPersonPageProps = {
    person: { personId: 'p2', name: 'Nusrat Jahan' },
    documents: [
        {
            key: 'signup_required',
            version: 4,
            locale: 'en',
            required: true,
            title: 'Terms, privacy and recording',
            body: ['We keep the records safe.', 'Calls are recorded.'],
            isDraft: true,
            changes: ['Recordings are now kept for 5 years.'],
        },
        {
            key: 'signup_optional',
            version: 2,
            locale: 'en',
            required: false,
            title: 'Offers and updates',
            body: ['We may send offers.'],
            isDraft: false,
            changes: [],
        },
    ],
    own: false,
    aiListeningOff: false,
    problem: null,
    actions: {
        submit: '/app/people/p2/consents/renew',
        back: '/app/family',
    },
};

const requiredTick = /I agree for Nusrat Jahan \(required\)/;
const optionalTick = 'I agree for Nusrat Jahan (optional)';

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/people/p2/consents/renew');
});

describe.each(looks)('consent for a dependant, %s, %s', (locale, theme) => {
    it('has no axe violation: the texts, the error of a missing tick, nothing due', async () => {
        wear(theme);

        const user = userEvent.setup();
        const first = renderKit(
            <ConsentRenewPerson {...props} aiListeningOff />,
            { locale },
        );

        await expectNoAxeViolations(first.container);
        await user.click(
            screen.getByRole('button', {
                name: messagesFor(locale)['accounts.consent_person.submit'],
            }),
        );
        await expectNoAxeViolations(first.container);
        first.unmount();

        const second = renderKit(
            <ConsentRenewPerson {...props} documents={[]} />,
            { locale },
        );

        await expectNoAxeViolations(second.container);
    });
});

describe('consent for a dependant', () => {
    it('names the person, says what waits until then, and has the way back', () => {
        renderKit(<ConsentRenewPerson {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Consent needed for Nusrat Jahan',
        );
        expect(
            screen.getByText(
                'Until you agree, Nusrat Jahan cannot book or join a consult.',
            ),
        ).toBeVisible();
        expect(screen.getByRole('link', { name: 'Go back' })).toHaveAttribute(
            'href',
            '/app/family',
        );
        expect(
            screen.getByRole('link', { name: 'Do it later' }),
        ).toHaveAttribute('href', '/app/family');
    });

    it('shows each text with what changed, its draft mark and its own tick, none ticked', () => {
        renderKit(<ConsentRenewPerson {...props} />);

        expect(
            screen.getByRole('heading', {
                name: 'Terms, privacy and recording',
            }),
        ).toBeVisible();
        expect(screen.getByText('What changed')).toBeVisible();
        expect(
            screen.getByText('Recordings are now kept for 5 years.'),
        ).toBeVisible();
        expect(screen.getAllByText('Draft')).toHaveLength(1);
        expect(
            screen.getByRole('region', {
                name: 'Text of Terms, privacy and recording',
            }),
        ).toHaveTextContent('Calls are recorded.');
        expect(
            screen.getByRole('checkbox', { name: requiredTick }),
        ).not.toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: optionalTick }),
        ).not.toBeChecked();
    });

    it('does not save without the required tick, and says what to do', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentRenewPerson {...props} />);

        await user.click(screen.getByRole('checkbox', { name: optionalTick }));
        await user.click(screen.getByRole('button', { name: 'Save consent' }));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('checkbox', { name: requiredTick }),
        ).toHaveAccessibleDescription(
            /Tick the required agreement for Nusrat Jahan, or do it later\./,
        );
    });

    it('saves the ticks with the versions shown: a POST, once', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentRenewPerson {...props} />);

        await user.click(screen.getByRole('checkbox', { name: requiredTick }));

        const save = screen.getByRole('button', { name: 'Save consent' });

        await user.click(save);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p2/consents/renew');
        expect(post.mock.calls[0]?.[1]).toEqual({
            ticks: { signup_required: true, signup_optional: false },
            versions: { signup_required: 4, signup_optional: 2 },
            shownLocale: 'en',
        });

        // Saving: busy, and a second press sends nothing.
        expect(save).toHaveAttribute('aria-busy', 'true');
        await user.click(save);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('sends both ticks when both are given', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentRenewPerson {...props} />);

        await user.click(screen.getByRole('checkbox', { name: requiredTick }));
        await user.click(screen.getByRole('checkbox', { name: optionalTick }));
        await user.click(screen.getByRole('button', { name: 'Save consent' }));

        expect(post.mock.calls[0]?.[1]).toMatchObject({
            ticks: { signup_required: true, signup_optional: true },
        });
    });

    it('when only the optional text is due, saving without its tick is allowed', async () => {
        const user = userEvent.setup();
        renderKit(
            <ConsentRenewPerson {...props} documents={[props.documents[1]]} />,
        );

        await user.click(screen.getByRole('button', { name: 'Save consent' }));

        expect(post.mock.calls[0]?.[1]).toEqual({
            ticks: { signup_optional: false },
            versions: { signup_optional: 2 },
            shownLocale: 'en',
        });
    });

    // The page of `actions.agreeOptional` for the viewer (`own`): the optional text alone. The page of a
    // dependant names them: consent-own.test.tsx.
    it('with the optional text alone: nothing is needed, nothing waits, and nobody is acted for', async () => {
        const user = userEvent.setup();
        renderKit(
            <ConsentRenewPerson
                {...props}
                own
                documents={[props.documents[1]]}
            />,
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Offers and making the service better (optional)',
        );
        expect(
            screen.getByText(
                'This is about you. You can agree or leave it. Your care stays the same.',
            ),
        ).toBeVisible();
        expect(screen.queryByText(/Consent needed/)).toBeNull();
        expect(screen.queryByText(/cannot book/)).toBeNull();
        expect(screen.queryByText(/Acting for/)).toBeNull();

        await user.click(
            screen.getByRole('checkbox', { name: 'I agree (optional)' }),
        );
        await user.click(screen.getByRole('button', { name: 'Save consent' }));
        expect(post.mock.calls[0]?.[1]).toEqual({
            ticks: { signup_optional: true },
            versions: { signup_optional: 2 },
            shownLocale: 'en',
        });
    });

    it.each(['ticks', 'versions'])(
        'with the optional text alone: a refusal on %s stands at its tick',
        async (field) => {
            const user = userEvent.setup();
            signedIn({ errors: { [field]: 'Nothing was saved.' } });
            renderKit(
                <ConsentRenewPerson
                    {...props}
                    documents={[props.documents[1]]}
                />,
            );
            const tick = screen.getByRole('checkbox');

            expect(tick).toHaveAccessibleDescription(/Nothing was saved\./);
            await user.click(tick);
            expect(tick).toHaveAccessibleDescription(/Nothing was saved\./);
        },
    );

    it('says AI listening stays off when it was withdrawn alone', () => {
        const { rerender } = renderKit(
            <ConsentRenewPerson {...props} aiListeningOff />,
        );

        expect(
            screen.getByText('AI listening: off (your choice)'),
        ).toBeVisible();

        rerender(<ConsentRenewPerson {...props} />);
        expect(
            screen.queryByText('AI listening: off (your choice)'),
        ).toBeNull();
    });

    it('shows a refusal of a tick at that tick, the page problem and a refusal of the whole form', () => {
        signedIn(
            {
                errors: {
                    signup_required: 'A newer version was published.',
                    form: 'You no longer manage this person.',
                },
            },
            '/app/people/p2/consents/renew',
        );
        renderKit(
            <ConsentRenewPerson
                {...props}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        expect(
            screen.getByRole('checkbox', { name: requiredTick }),
        ).toHaveAccessibleDescription(/A newer version was published\./);

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain('You no longer manage this person.');
        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
    });

    it('says so when nothing is due, with the way back and no form', () => {
        renderKit(<ConsentRenewPerson {...props} documents={[]} />);

        expect(
            screen.getByText('Nothing to agree to for Nusrat Jahan right now.'),
        ).toBeVisible();
        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Save consent' }),
        ).toBeNull();
        expect(screen.getByRole('link', { name: 'Go back' })).toHaveAttribute(
            'href',
            '/app/family',
        );
    });

    it('speaks Bangla, with the glossary title', () => {
        renderKit(<ConsentRenewPerson {...props} />, { locale: 'bn' });

        const words = messagesFor('bn');

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            words['accounts.picker.consent_needed'].replace(
                '{name}',
                'Nusrat Jahan',
            ),
        );
        expect(
            within(screen.getByRole('main')).getByText('কী বদলেছে'),
        ).toBeVisible();
    });
});
