// A tick belongs to the version of the text it was put on (plan-WP-08 decisions 13, 14, 21, 24, 26
// and 50). When a newer text is published while a page is open, the server refuses the save
// (`consent_text_changed`, field `versions`) and the page comes back with the NEW text while it
// keeps its state. The old tick must not stand under the new text: pressing the button again would
// record an agreement to a text nobody ticked. The tick is off, the save waits for a new one, and
// the refusal can be read.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn, stepUp } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import RenewConsent from '@/pages/patient/auth/renew-consent';
import type {
    AccountConsentText,
    AddDependantPageProps,
    CaregiverLinkPageProps,
    ConsentRenewPersonPageProps,
    FamilyMemberPageProps,
    InvitationsPageProps,
} from '@/types/accounts-pages';
import type { RenewConsentPageProps } from '@/types/auth-pages';
import AddDependant from './add-dependant';
import CaregiverLink from './caregiver-link';
import ConsentRenewPerson from './consent-renew-person';
import FamilyMember from './family-member';
import Invitations from './invitations';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const changed =
    'The text has changed. Open the page again, read the new text and tick it.';

function text(
    key: AccountConsentText['key'],
    version: number,
): AccountConsentText {
    return {
        key,
        version,
        locale: 'en',
        required: true,
        title: 'The text',
        body: [`This is version ${version}.`],
        isDraft: false,
    };
}

const agree = () =>
    screen.getByRole('checkbox', { name: /I agree.*\(required\)/ });

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('a tick belongs to the version it was put on', () => {
    it('consent for a dependant: the newer text starts unticked and is not sent', async () => {
        const user = userEvent.setup();
        const props = (version: number): ConsentRenewPersonPageProps => ({
            person: { personId: 'p2', name: 'Nusrat Jahan' },
            documents: [
                {
                    key: 'signup_required',
                    version,
                    locale: 'en',
                    required: true,
                    title: 'The text',
                    body: [`This is version ${version}.`],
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
        });
        const view = renderKit(<ConsentRenewPerson {...props(4)} />);

        await user.click(agree());
        expect(agree()).toBeChecked();

        signedIn({ errors: { versions: changed } });
        view.rerender(<ConsentRenewPerson {...props(5)} />);

        expect(screen.getByText('This is version 5.')).toBeVisible();
        expect(agree()).not.toBeChecked();
        expect(screen.getAllByText(changed).length).toBeGreaterThan(0);

        await user.click(screen.getByRole('button', { name: 'Save consent' }));
        expect(post).not.toHaveBeenCalled();

        await user.click(agree());
        await user.click(screen.getByRole('button', { name: 'Save consent' }));
        expect(post.mock.calls[0]?.[1]).toEqual({
            ticks: { signup_required: true },
            versions: { signup_required: 5 },
            shownLocale: 'en',
        });
    });

    it('an invitation: the newer text starts unticked, and the refusal can be read', async () => {
        const user = userEvent.setup();
        const props = (version: number): InvitationsPageProps => ({
            stay: null,
            invitations: [
                {
                    invitationId: 'i1',
                    kind: 'own_account',
                    expiresAt: '2026-12-27T04:00:00Z',
                    acceptFrom: null,
                    codeLength: null,
                    documents: [text('signup_required', version)],
                    turnsOnTwoStep: false,
                    acceptUrl: '/app/invitations/i1/accept',
                    declineUrl: '/app/invitations/i1/decline',
                },
            ],
            actions: { back: '/app/family' },
        });
        const view = renderKit(<Invitations {...props(4)} />);

        await user.click(agree());
        await user.click(screen.getByRole('button', { name: 'Accept' }));
        expect(post).toHaveBeenCalledTimes(1);

        const callbacks = post.mock.calls[0]?.[2] as {
            onError?: (errors: Record<string, string>) => void;
            onFinish?: () => void;
        };

        signedIn({ errors: { versions: changed } });
        view.rerender(<Invitations {...props(5)} />);
        callbacks.onError?.({ versions: changed });
        callbacks.onFinish?.();

        expect(await screen.findByText(changed)).toBeVisible();
        expect(agree()).not.toBeChecked();
    });

    it('add a dependant: both the sign-up text and the declaration start unticked', async () => {
        const user = userEvent.setup();
        const props = (version: number): AddDependantPageProps => ({
            seenBy: [],
            group: null,
            ownAccountAge: 16,
            areas: { districts: [], upazilas: [] },
            languages: ['bn', 'en'],
            documents: [
                {
                    key: 'signup_required',
                    version,
                    locale: 'en',
                    required: true,
                    title: 'The text',
                    body: [`This is version ${version}.`],
                    isDraft: false,
                },
            ],
            declaration: text('dependant_permission', version),
            actions: { submit: '/app/family/dependants', back: '/app/family' },
        });
        const view = renderKit(<AddDependant {...props(4)} />);
        const declaration = () =>
            screen.getByRole('checkbox', { name: /has agreed that I manage/ });

        // The refusal of an old text can be read, also for a child (no declaration block shows it).
        signedIn({ errors: { versions: changed } });
        view.rerender(<AddDependant {...props(4)} />);
        expect(screen.getByText(changed)).toBeVisible();
        signedIn();
        view.rerender(<AddDependant {...props(4)} />);

        await user.type(screen.getByLabelText(/Date of birth/), '01/06/1950');
        await user.click(agree());
        await user.click(declaration());
        expect(agree()).toBeChecked();
        expect(declaration()).toBeChecked();

        view.rerender(<AddDependant {...props(5)} />);

        expect(agree()).not.toBeChecked();
        expect(declaration()).not.toBeChecked();
    });

    it('a new caregiver link: the newer text starts unticked and is not sent', async () => {
        const user = userEvent.setup();
        const props = (version: number): CaregiverLinkPageProps => ({
            person: { personId: 'p1', name: 'Rahima Begum' },
            link: null,
            scopesOffered: ['bookings'],
            endPresetsDays: [30],
            document: text('caregiver_link', version),
            issuedCode: null,
            stepUp,
            problem: null,
            actions: {
                submit: '/app/people/p1/caregivers',
                remove: null,
                back: '/app/caregivers',
            },
        });
        const view = renderKit(<CaregiverLink {...props(3)} />);

        await user.type(
            screen.getByRole('textbox', { name: /Caregiver's mobile number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('radio', { name: 'No end date' }));
        await user.click(agree());
        view.rerender(<CaregiverLink {...props(4)} />);

        expect(agree()).not.toBeChecked();

        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );
        // No confirm dialog either: the agreement comes first.
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('a family member: the declaration of a newer text starts unticked and is not sent', async () => {
        const user = userEvent.setup();
        const props = (version: number): FamilyMemberPageProps => ({
            seenBy: [],
            person: {
                personId: 'p2',
                name: 'Nusrat Jahan',
                age: 16,
                sex: 'female',
                birthDate: '2010-06-01',
            },
            membership: null,
            version: 'v-3',
            editable: ['display_name', 'birth_date'],
            areas: null,
            languages: ['bn', 'en'],
            declaration: text('dependant_permission', version),
            stepUp,
            problem: null,
            actions: {
                saveProfile: '/app/people/p2',
                saveIdentity: null,
                showNid: null,
                addAllergy: null,
                addCondition: null,
                sharing: null,
                consents: null,
                ownAccount: null,
                corrections: null,
                back: '/app/family',
            },
        });
        const tick = () =>
            screen.getByRole('checkbox', { name: /has agreed that I manage/ });

        signedIn({ errors: { declaration: 'Confirm that they agreed.' } });

        const view = renderKit(<FamilyMember {...props(3)} />);

        await user.click(tick());
        expect(tick()).toBeChecked();

        signedIn({ errors: { versions: changed } });
        view.rerender(<FamilyMember {...props(4)} />);

        expect(tick()).not.toBeChecked();
        expect(screen.getAllByText(changed).length).toBeGreaterThan(0);

        await user.click(screen.getByRole('button', { name: 'Save' }));
        expect(visit).not.toHaveBeenCalled();
    });

    it('the re-consent page: a newer text is asked again, and is never sent as agreed', async () => {
        const user = userEvent.setup();
        const props = (version: number): RenewConsentPageProps => ({
            documents: [
                {
                    key: 'signup_required',
                    version,
                    locale: 'en',
                    required: true,
                    title: 'The text',
                    body: [`This is version ${version}.`],
                    isDraft: false,
                    changes: [],
                },
            ],
            dataRightsUrl: '/app/account/data-rights',
            problem: null,
            actions: { submit: '/app/consent/renew' },
        });
        const view = renderKit(<RenewConsent {...props(4)} />);

        await user.click(agree());
        view.rerender(<RenewConsent {...props(5)} />);

        expect(agree()).not.toBeChecked();

        await user.click(screen.getByRole('button', { name: 'Continue' }));
        expect(post).not.toHaveBeenCalled();
    });
});
