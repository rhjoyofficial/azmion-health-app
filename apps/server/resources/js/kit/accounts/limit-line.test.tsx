// A used-up limit (HTTP 429, problem+json) at the form that was sent (review of group E1, H6). The
// toast is gone after a few seconds and a slow reader is left with a form that did nothing, so the
// kit rule holds here too: a toast is never the only place of an error. The words of the server
// stay as ONE line where the person pressed: in the form, or in the open dialog. A send that has no
// form left (a write sent again after the second step, a download, "Restore member") leaves the
// line at the top of the page and brings it into view. With the REAL Inertia router, a fake network.
import type { Page } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { UserEvent } from '@testing-library/user-event';
import type { ReactElement } from 'react';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { useLimitToast } from '@/hooks/use-limit-toast';
import { noteWhoAsked } from '@/lib/who-asked';
import { KitToaster, toast } from '@/kit/feedback/toast';
import { looks, signedIn, stepUp, useLooks, wear } from '@/kit/test/accounts';
import {
    caregiverLinkProps,
    caregiversProps,
    consentsProps,
    dataRequest,
    dataRightsProps,
    familyProps,
    inviteAdultProps,
    memberProps,
    nusrat,
    ownAccountProps,
    profileProps,
    rahima,
    sharingProps,
    waitingInvitation,
} from '@/kit/test/account-pages';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import AddDependant from '@/pages/patient/account/add-dependant';
import CaregiverLink from '@/pages/patient/account/caregiver-link';
import Caregivers from '@/pages/patient/account/caregivers';
import ConsentRenewPerson from '@/pages/patient/account/consent-renew-person';
import Consents from '@/pages/patient/account/consents';
import DataRights from '@/pages/patient/account/data-rights';
import Family from '@/pages/patient/account/family';
import FamilyMember from '@/pages/patient/account/family-member';
import Invitations from '@/pages/patient/account/invitations';
import InviteAdult from '@/pages/patient/account/invite-adult';
import OwnAccount from '@/pages/patient/account/own-account';
import Preferences from '@/pages/patient/account/preferences';
import Profile from '@/pages/patient/account/profile';
import Sharing from '@/pages/patient/account/sharing';
import LostNumber from '@/pages/patient/auth/lost-number';
import RenewConsent from '@/pages/patient/auth/renew-consent';
import Freeze from '@/pages/website/freeze';
import NumberMoveObject from '@/pages/website/number-move-object';
import type {
    AccountConsentText,
    LostNumberPageProps,
} from '@/types/accounts-pages';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

const LIMIT = 'Too many tries. Try again in 12 minutes.';

type Answer = {
    status: number;
    data: string;
    headers: Record<string, string>;
};

const usedUp: Answer = {
    status: 429,
    data: JSON.stringify({ title: LIMIT, status: 429 }),
    headers: { 'content-type': 'application/problem+json' },
};

/** A page of the server: what the router takes as an answer to the visit. */
function pageAnswer(props: Record<string, unknown> = {}): Answer {
    return {
        status: 200,
        data: JSON.stringify({
            component: 'test',
            props: { errors: {}, ...props },
            url: '/app/account',
            version: null,
        }),
        headers: { 'content-type': 'application/json', 'x-inertia': 'true' },
    };
}

const sent: string[] = [];
let answer: (path: string) => Answer | Promise<Answer> = () => usedUp;

/** Takes the raw answer away from Inertia's own dialog, as the toaster of the app does. */
function Catcher() {
    useLimitToast();

    return null;
}

function show(page: ReactElement) {
    return renderKit(
        <>
            {page}
            <Catcher />
        </>,
    );
}

const en = (key: string, values?: Record<string, string | number>) =>
    w('en', key, values);
const press = (user: UserEvent, name: string | RegExp) =>
    user.click(screen.getByRole('button', { name }));
const save = (user: UserEvent) => press(user, en('common.actions.save'));

beforeAll(() => {
    // jsdom has no <dialog> methods; Inertia's own dialog opens with them.
    Object.assign(HTMLDialogElement.prototype, {
        showModal(this: HTMLDialogElement) {
            this.setAttribute('open', '');
        },
        close(this: HTMLDialogElement) {
            this.removeAttribute('open');
        },
    });
    http.setClient({
        request: async (config) => {
            const path = new URL(String(config.url), 'https://dorodi.test')
                .pathname;

            sent.push(`${config.method} ${path}`);

            return await answer(path);
        },
    });
    router.init({
        initialPage: {
            component: 'test',
            props: { errors: {} },
            url: '/app/account',
            version: null,
        } as unknown as Page,
        resolveComponent: () => null as never,
        swapComponent: () => Promise.resolve(),
    });
});

// As kit-root does it for the app.
noteWhoAsked();
useLooks();

beforeEach(() => {
    sent.length = 0;
    answer = () => usedUp;
    signedIn({
        prefs: {
            locale: 'en',
            locales: ['bn', 'en'],
            digits: 'latin',
            number_grouping: 'lakh',
            large_text: false,
            low_data: false,
            theme: 'light',
        },
    });
});

// A toast lives outside React: the next case must not find it.
afterEach(() => {
    act(() => {
        toast.dismiss();
    });
});

const text = <Key extends AccountConsentText['key']>(
    key: Key,
    required = true,
): AccountConsentText & { key: Key } => ({
    key,
    version: 1,
    locale: 'en',
    required,
    title: `Text ${key}`,
    body: ['We keep the records safe.'],
    isDraft: false,
});

const allergy = {
    id: 'a1',
    substance: 'Penicillin',
    genericName: null,
    reaction: null,
    severity: 'mild' as const,
    source: 'patient' as const,
    updateUrl: '/app/allergies/a1',
    removeUrl: '/app/allergies/a1',
};
const condition = {
    id: 'c1',
    condition: 'Asthma',
    onsetDate: null,
    status: 'active' as const,
    source: 'patient' as const,
    updateUrl: '/app/conditions/c1',
    removeUrl: '/app/conditions/c1',
};
const withLists = {
    ...profileProps,
    person: {
        ...profileProps.person,
        allergies: [allergy],
        conditions: [condition],
    },
};
const link = {
    linkId: 'l1',
    caregiverName: 'Karim Uddin',
    scopes: ['bookings' as const],
    formClosed: false,
    validUntil: null,
    acceptedAt: '2026-12-01T06:00:00Z',
};
const changeLink = {
    ...caregiverLinkProps,
    link,
    actions: {
        ...caregiverLinkProps.actions,
        submit: '/app/caregiver-links/l1',
        remove: '/app/caregiver-links/l1',
    },
};
const invitations = {
    stay: null,
    invitations: [
        {
            invitationId: 'i1',
            kind: 'family_adult' as const,
            expiresAt: '2026-12-27T04:00:00Z',
            acceptFrom: null,
            codeLength: null,
            documents: [],
            turnsOnTwoStep: false,
            acceptUrl: '/app/invitations/i1/accept',
            declineUrl: '/app/invitations/i1/decline',
        },
        {
            invitationId: 'i2',
            kind: 'family_adult' as const,
            expiresAt: '2026-12-27T04:00:00Z',
            acceptFrom: null,
            codeLength: null,
            documents: [],
            turnsOnTwoStep: false,
            acceptUrl: '/app/invitations/i2/accept',
            declineUrl: '/app/invitations/i2/decline',
        },
    ],
    actions: { back: '/app/family' },
};
const lost: LostNumberPageProps = {
    step: 'number',
    newPhoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    maxUploadMb: 10,
    evidenceKinds: ['nid_photo', 'birth_certificate'],
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/app/lost-number/code',
        verifyCode: '/app/lost-number/verify',
        submit: '/app/lost-number',
        changeNumber: '/app/lost-number/change-number',
        signIn: '/app/sign-in',
    },
};
const renew = {
    documents: [{ ...text('signup_required'), changes: [] }],
    dataRightsUrl: '/app/account/data-rights',
    problem: null,
    actions: { submit: '/app/consent/renew' },
};
const phoneOf = () =>
    document.querySelector<HTMLInputElement>('input[type="tel"]')!;
const inDialog = async (user: UserEvent) => {
    const buttons = within(screen.getByRole('alertdialog')).getAllByRole(
        'button',
    );
    // Cancel stands first, the yes last.
    await user.click(buttons[buttons.length - 1]);
};

type Send = [string, () => ReactElement, (user: UserEvent) => Promise<void>];

/** Every form of the patient Account pages, and how it is sent. */
const forms: Send[] = [
    ['the own profile', () => <Profile {...profileProps} />, save],
    [
        'the NID and address',
        () => (
            <Profile {...{ ...profileProps, editable: ['nid', 'address'] }} />
        ),
        async (user) => {
            await press(user, en('accounts.identity.change'));
            await user.type(document.querySelector('#address')!, ' Road 2');
            await save(user);
        },
    ],
    [
        'a new allergy',
        () => <Profile {...{ ...profileProps, editable: ['allergies'] }} />,
        async (user) => {
            await press(user, en('accounts.health.allergy.add'));
            await user.type(screen.getAllByRole('textbox')[0], 'Penicillin');
            await save(user);
        },
    ],
    [
        'a new condition',
        () => <Profile {...{ ...profileProps, editable: ['conditions'] }} />,
        async (user) => {
            await press(user, en('accounts.health.condition.add'));
            await user.type(screen.getAllByRole('textbox')[0], 'Asthma');
            await save(user);
        },
    ],
    ['a member', () => <FamilyMember {...memberProps} />, save],
    [
        'the first family group',
        () => <Family {...familyProps} groups={[]} />,
        async (user) => {
            await user.type(screen.getByRole('textbox'), 'Our family');
            await press(user, en('accounts.family.create'));
        },
    ],
    [
        'a change of a caregiver link',
        () => <CaregiverLink {...changeLink} />,
        async (user) => {
            await user.click(screen.getAllByRole('radio')[0]);
            await press(user, en('accounts.caregiver_link.save'));
        },
    ],
    [
        'sharing',
        () => <Sharing {...sharingProps} />,
        (user) => press(user, en('accounts.sharing.save')),
    ],
    [
        'the consent of a dependant',
        () => (
            <ConsentRenewPerson
                person={nusrat}
                own={false}
                documents={[{ ...text('signup_optional', false), changes: [] }]}
                aiListeningOff={false}
                problem={null}
                actions={{ submit: '/app/x', back: '/app/family' }}
            />
        ),
        (user) => press(user, en('accounts.consent_person.submit')),
    ],
    [
        'a correction',
        () => <DataRights {...dataRightsProps} />,
        async (user) => {
            await user.type(screen.getByRole('textbox'), 'My name is wrong.');
            await press(user, en('accounts.data_rights.correction_button'));
        },
    ],
    [
        'preferences',
        () => (
            <Preferences
                tabs={dataRightsProps.tabs}
                actions={{ save: '/app/account/preferences' }}
            />
        ),
        save,
    ],
    [
        'the lost number, step 1',
        () => <LostNumber {...lost} />,
        async (user) => {
            await user.type(phoneOf(), '01712345678');
            await press(user, en('auth.send_code'));
        },
    ],
    [
        'the consent renewed by the viewer',
        () => <RenewConsent {...renew} />,
        async (user) => {
            await user.click(screen.getByRole('checkbox'));
            await press(user, en('auth.continue'));
        },
    ],
];

/** Every dialog that sends something; it stays open when the limit is used up. */
const dialogs: Send[] = [
    [
        'take the NID away',
        () => <Profile {...profileProps} />,
        (user) => press(user, en('accounts.identity.remove_nid')),
    ],
    [
        'take an allergy away',
        () => <Profile {...withLists} />,
        async (user) => {
            const list = screen.getByRole('list', {
                name: en('accounts.health.allergy.title'),
            });
            const buttons = within(list).getAllByRole('button');

            await user.click(buttons[buttons.length - 1]);
        },
    ],
    [
        'take a condition away',
        () => <Profile {...withLists} />,
        async (user) => {
            const list = screen.getByRole('list', {
                name: en('accounts.health.condition.title'),
            });
            const buttons = within(list).getAllByRole('button');

            await user.click(buttons[buttons.length - 1]);
        },
    ],
    [
        'cancel an invitation on the family page',
        () => (
            <Family
                {...familyProps}
                groups={[
                    {
                        ...familyProps.groups[0],
                        pendingInvitations: [waitingInvitation],
                    },
                ]}
            />
        ),
        (user) =>
            // Its name for a screen reader goes on with the number.
            press(user, /^Cancel invitation/),
    ],
    [
        'invite an adult',
        () => <InviteAdult {...inviteAdultProps} />,
        async (user) => {
            await user.type(phoneOf(), '01712345678');
            await user.selectOptions(screen.getByRole('combobox'), 'sibling');
            await press(user, en('accounts.invite.continue'));
        },
    ],
    [
        'cancel an invitation on its own page',
        () => (
            <InviteAdult {...inviteAdultProps} pending={[waitingInvitation]} />
        ),
        (user) =>
            // Its name for a screen reader goes on with the number.
            press(user, /^Cancel invitation/),
    ],
    [
        'start an own account',
        () => <OwnAccount {...ownAccountProps} />,
        async (user) => {
            await user.type(phoneOf(), '01812345678');
            await press(user, en('accounts.own_account.continue'));
        },
    ],
    [
        'stop the move to an own account',
        () => (
            <OwnAccount
                {...ownAccountProps}
                pending={{
                    invitationId: 'i7',
                    phoneMasked: '********432',
                    startedBy: 'Karim Uddin',
                    startedAt: '2026-12-20T04:00:00Z',
                    acceptFrom: null,
                    expiresAt: '2026-12-27T04:00:00Z',
                    cancelUrl: '/app/people/p2/own-account/i7',
                }}
                actions={{ ...ownAccountProps.actions, start: null }}
            />
        ),
        (user) => press(user, en('accounts.own_account.cancel')),
    ],
    [
        'invite a caregiver',
        () => <CaregiverLink {...caregiverLinkProps} />,
        async (user) => {
            await user.type(phoneOf(), '01712345678');
            await user.click(screen.getAllByRole('radio')[0]);
            await press(user, en('accounts.caregiver_link.send'));
        },
    ],
    [
        'remove a caregiver link',
        () => <CaregiverLink {...changeLink} />,
        (user) => press(user, en('accounts.caregiver_link.remove')),
    ],
    [
        'remove a caregiver on the list',
        () => (
            <Caregivers
                {...caregiversProps}
                given={[
                    {
                        ...link,
                        person: rahima,
                        url: '/app/caregiver-links/l1',
                        removeUrl: '/app/caregiver-links/l1',
                    },
                ]}
            />
        ),
        (user) => press(user, en('accounts.caregivers.remove')),
    ],
    [
        'share more',
        () => <Sharing {...sharingProps} />,
        async (user) => {
            const free = screen
                .getAllByRole('checkbox')
                .find((box) => box.getAttribute('aria-checked') === 'false');

            await user.click(free!);
            await press(user, en('accounts.sharing.save'));
        },
    ],
    [
        'show a hidden record again',
        () => (
            <Sharing
                {...sharingProps}
                hidden={[
                    {
                        ruleId: 'r1',
                        itemType: 'prescription',
                        itemId: 'x1',
                        hiddenFrom: null,
                        hiddenAt: '2026-12-04T06:00:00Z',
                        unhideUrl: '/app/people/p1/hidden/r1',
                    },
                ]}
            />
        ),
        (user) => press(user, en('accounts.sharing.hidden.show')),
    ],
    [
        'ask for a copy of the data',
        () => <DataRights {...dataRightsProps} />,
        (user) => press(user, en('accounts.data_rights.export_button')),
    ],
    [
        'decline an invitation',
        () => (
            <Invitations
                {...invitations}
                invitations={invitations.invitations.slice(0, 1)}
            />
        ),
        (user) => press(user, en('accounts.invitations.decline')),
    ],
    [
        'say no to the required consent',
        () => <RenewConsent {...renew} />,
        (user) => press(user, en('auth.continue')),
    ],
];

describe('a used-up limit leaves one line where the person pressed', () => {
    it.each(forms)('in the form: %s', async (_, page, send) => {
        const user = userEvent.setup();
        show(page());
        expect(screen.queryByText(LIMIT)).toBeNull();

        await send(user);

        const line = await screen.findByText(LIMIT);

        expect(sent).toHaveLength(1);
        expect(line.closest('form')).not.toBeNull();
        expect(line.closest('[data-tone="danger"]')).not.toBeNull();
    });

    it.each(dialogs)('in the open dialog: %s', async (_, page, open) => {
        const user = userEvent.setup();
        show(page());
        await open(user);
        await inDialog(user);

        const line = await screen.findByText(LIMIT);

        expect(sent).toHaveLength(1);
        expect(line.closest('[role="alertdialog"]')).not.toBeNull();
        // Closed and opened again: the old words are gone.
        await user.click(
            within(screen.getByRole('alertdialog')).getAllByRole('button')[0],
        );
        await waitFor(() => expect(screen.queryByText(LIMIT)).toBeNull());
    });

    it('in the consents dialog', async () => {
        const user = userEvent.setup();
        show(<Consents {...consentsProps} />);

        await press(user, en('accounts.consents.optional.withdraw'));
        await inDialog(user);

        expect(
            (await screen.findByText(LIMIT)).closest('[role="alertdialog"]'),
        ).not.toBeNull();
    });

    it('in the card of the invitation that was accepted, not in the other card', async () => {
        const user = userEvent.setup();
        show(<Invitations {...invitations} />);
        const buttons = screen.getAllByRole('button', {
            name: en('accounts.invitations.accept'),
        });

        await user.click(buttons[1]);

        const line = await screen.findByText(LIMIT);

        expect(line.closest('form')).toBe(buttons[1].closest('form'));
    });

    it('in the form of a new dependant', async () => {
        const user = userEvent.setup();
        show(
            <AddDependant
                ownAccountAge={18}
                group={{ groupId: 'g1', name: 'Family' }}
                areas={profileProps.areas}
                languages={['bn', 'en']}
                documents={[text('signup_required')]}
                declaration={text('dependant_permission')}
                seenBy={[]}
                actions={{
                    submit: '/app/family/g1/dependants',
                    back: '/app/family',
                }}
            />,
        );

        fireEvent.change(screen.getByLabelText(/Full name/), {
            target: { value: 'Tuni Akter' },
        });
        await user.type(
            screen.getByLabelText(/Date of birth/),
            `01/06/${new Date().getFullYear() - 9}`,
        );
        await user.click(screen.getByRole('radio', { name: 'Female' }));
        await user.selectOptions(screen.getByLabelText(/District/), 'd1');
        await user.selectOptions(screen.getByLabelText(/Upazila/), 'u2');
        await user.selectOptions(
            screen.getByLabelText(/Who is this to you/),
            'daughter',
        );
        await user.click(screen.getAllByRole('checkbox')[0]);
        await press(user, en('accounts.add_dependant.submit'));

        expect((await screen.findByText(LIMIT)).closest('form')).not.toBeNull();
    });

    it('at the code step and at the details step of the lost number', async () => {
        const user = userEvent.setup();
        answer = () => pageAnswer();
        const view = renderKit(
            <>
                <LostNumber {...lost} />
                <Catcher />
            </>,
        );

        await user.type(phoneOf(), '01712345678');
        await press(user, en('auth.send_code'));
        await waitFor(() => expect(sent).toHaveLength(1));
        answer = () => usedUp;
        view.rerender(
            <>
                <LostNumber {...lost} step="code" newPhoneMasked="*******678" />
                <Catcher />
            </>,
        );
        await user.type(document.querySelector('input')!, '123456');

        if (sent.length === 1) {
            await press(user, en('auth.verify'));
        }

        expect(await screen.findByText(LIMIT)).toBeVisible();
    });

    it.each([
        [
            'the objection to a move',
            <NumberMoveObject
                key="o"
                state="confirm"
                returns={false}
                actions={{ confirm: '/number-move/x', home: '/' }}
            />,
            'accounts.number_move.confirm',
        ],
        [
            'the freeze link',
            <Freeze
                key="f"
                state="confirm"
                actions={{ confirm: '/freeze/x', home: '/' }}
            />,
            'auth.freeze.confirm',
        ],
    ] as const)('beside the button of %s', async (_, page, button) => {
        const user = userEvent.setup();
        show(page);
        const pressed = screen.getByRole('button', { name: en(button) });

        await user.click(pressed);

        expect((await screen.findByText(LIMIT)).closest('section')).toBe(
            pressed.closest('section'),
        );
    });
});

describe('the line itself', () => {
    it('stands beside the toast, once, and is not read out a second time', async () => {
        const user = userEvent.setup();
        renderKit(
            <>
                <Profile {...profileProps} />
                <KitToaster />
            </>,
        );

        await save(user);

        await waitFor(() => expect(screen.getAllByText(LIMIT)).toHaveLength(2));

        const [line] = screen
            .getAllByText(LIMIT)
            .filter((node) => node.closest('form'));

        expect(line).toBeDefined();
        expect(line.closest('[role="alert"], [role="status"]')).toBeNull();
    });

    it('says nothing when the page behind the write is over a limit: nobody knows then whether it was saved', async () => {
        const user = userEvent.setup();
        renderKit(
            <>
                <Profile {...profileProps} />
                <KitToaster />
            </>,
        );
        answer = () => ({
            ...usedUp,
            headers: { ...usedUp.headers, 'x-dorodi-failed': 'GET' },
        });

        await save(user);

        // The page itself says it (FailedNote), and no message does.
        await screen.findByText(en('feedback.failed.change'));
        expect(
            screen.queryByText(en('feedback.failed_answer.unknown')),
        ).toBeNull();
        expect(screen.queryByText(LIMIT)).toBeNull();
    });

    it('goes as soon as the form is sent again', async () => {
        const user = userEvent.setup();
        show(<Profile {...profileProps} />);
        await save(user);
        await screen.findByText(LIMIT);

        let finish: (value: Answer) => void = () => undefined;

        answer = () =>
            new Promise<Answer>((resolve) => {
                finish = resolve;
            });
        await save(user);

        await waitFor(() => expect(sent).toHaveLength(2));
        expect(screen.queryByText(LIMIT)).toBeNull();
        await act(async () => {
            finish(pageAnswer({ ...profileProps }));
            await Promise.resolve();
        });
        expect(screen.queryByText(LIMIT)).toBeNull();
    });

    it.each(looks)('has no axe violation, %s, %s', async (locale, theme) => {
        wear(theme);
        const user = userEvent.setup();
        const { container } = renderKit(
            <>
                <Preferences
                    tabs={dataRightsProps.tabs}
                    actions={{ save: '/app/account/preferences' }}
                />
                <Catcher />
            </>,
            { locale },
        );

        await user.click(
            screen.getByRole('button', {
                name: w(locale, 'common.actions.save'),
            }),
        );
        await screen.findByText(LIMIT);
        await expectNoAxeViolations(container);
    });
});

describe('a send that has no form on the page', () => {
    const top = async (seen: string[]) => {
        const line = await screen.findByText(LIMIT);

        expect(line.closest('form, [role="alertdialog"], section')).toBeNull();
        expect(seen.some((words) => words.includes(LIMIT))).toBe(true);
    };
    const watch = () => {
        const seen: string[] = [];

        Element.prototype.scrollIntoView = function (this: Element) {
            seen.push(this.textContent ?? '');
        };

        return seen;
    };

    it('a download: the line stands at the top and is brought into view', async () => {
        const seen = watch();
        const user = userEvent.setup();
        show(
            <DataRights
                {...dataRightsProps}
                requests={{
                    data: [
                        dataRequest({
                            status: 'done',
                            export: {
                                status: 'ready',
                                expiresAt: '2026-12-24T04:00:00Z',
                                downloadsLeft: 2,
                            },
                            downloadUrl: '/app/data-requests/r1/download',
                        }),
                    ],
                    meta: { page: 1, limit: 20, total: 1, last_page: 1 },
                    links: {},
                }}
            />,
        );

        await press(user, en('accounts.data_rights.download'));

        await top(seen);
    });

    it('a write sent again after the second step', async () => {
        const seen = watch();
        const user = userEvent.setup();
        let asked = 0;

        // The write asks for the second step, the step is accepted, the write is over its limit.
        answer = (path) => {
            if (path === stepUp.url) {
                return pageAnswer();
            }

            asked += 1;

            return asked === 1
                ? pageAnswer({ problem: { code: 'step_up_required' } })
                : usedUp;
        };
        show(<DataRights {...dataRightsProps} />);

        await press(user, en('accounts.data_rights.export_button'));
        await inDialog(user);
        // The confirm dialog made way for the second step, which sends itself at the last digit.
        await waitFor(() =>
            expect(
                document.querySelector('[role="alertdialog"] input'),
            ).not.toBeNull(),
        );
        await user.type(
            document.querySelector('[role="alertdialog"] input')!,
            '482913',
        );

        await top(seen);
        expect(asked).toBe(2);
    });

    it('goes with the next send', async () => {
        watch();
        const user = userEvent.setup();
        show(<Profile {...profileProps} />);
        // Nobody on this page sent it.
        router.post('/app/elsewhere', {});
        await screen.findByText(LIMIT);

        answer = () => pageAnswer({ ...profileProps });
        await save(user);

        await waitFor(() => expect(screen.queryByText(LIMIT)).toBeNull());
    });
});
