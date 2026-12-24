// The forms of the Account pages (review of group E1: M2, M4, M8, M10, M11 and the low ones): what
// is asked stands only while it is true, a save says that it saved, the next form starts clean, and
// a confirm says what it is about.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn } from '@/kit/test/accounts';
import {
    caregiverLinkProps,
    consentsProps,
    familyProps,
    memberProps,
    nusrat,
    ownAccountProps,
    profileProps,
    sharingProps,
} from '@/kit/test/account-pages';
import { renderKit } from '@/kit/test/render';
import CaregiverLink from './caregiver-link';
import Consents from './consents';
import Family from './family';
import FamilyMember from './family-member';
import OwnAccount from './own-account';
import Profile from './profile';
import Sharing from './sharing';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

type Options = {
    data?: Record<string, unknown>;
    onSuccess?: (page: Page) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const options = (index = 0) => visit.mock.calls[index]?.[1] as Options;
const details = () => screen.getByRole('region', { name: 'Personal details' });
const saved = () => screen.queryByText('Your changes are saved.');

/** The server took the write and sent this page again. */
function took(answer: Options, props: object): void {
    act(() => {
        answer.onSuccess?.({
            props: { ...props, errors: {}, problem: null },
        } as unknown as Page);
        answer.onFinish?.();
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('the declaration of a member who becomes an adult', () => {
    const tick = () =>
        screen.queryByRole('checkbox', { name: /has agreed that I manage/ });
    const birth = () => within(details()).getByLabelText(/Date of birth/);
    const save = () => within(details()).getByRole('button', { name: 'Save' });

    async function typeYear(
        user: ReturnType<typeof userEvent.setup>,
        text: string,
    ) {
        await user.clear(birth());
        await user.type(birth(), text);
        await user.tab();
    }

    it('is asked only while the birth date that asked for it stands in the form', async () => {
        const user = userEvent.setup();
        const view = renderKit(<FamilyMember {...memberProps} />);

        // A slip of the year: 2001 for a child born in 2017.
        await typeYear(user, '01/06/2001');
        await user.click(save());
        expect(options().data).toMatchObject({ birth_date: '01/06/2001' });

        signedIn({ errors: { declaration: 'Confirm that they agreed.' } });
        act(() => {
            options().onError?.({ declaration: 'Confirm that they agreed.' });
            options().onFinish?.();
        });
        view.rerender(<FamilyMember {...memberProps} />);
        expect(tick()).not.toBeNull();

        // Corrected: a child gives no such agreement, and the save goes out without one.
        await typeYear(user, '01/06/2016');
        expect(tick()).toBeNull();
        expect(screen.queryByText('Confirm that they agreed.')).toBeNull();

        // The date that asked for it again: so is the question.
        await typeYear(user, '01/06/2001');
        expect(tick()).not.toBeNull();

        await typeYear(user, '01/06/2016');
        await user.click(save());

        expect(visit).toHaveBeenCalledTimes(2);
        expect(options(1).data).toMatchObject({ birth_date: '01/06/2016' });
        expect(options(1).data).not.toHaveProperty('declaration');
    });
});

describe('a save says that it saved', () => {
    const pages = [
        ['profile', () => <Profile {...profileProps} />, profileProps],
        ['a member', () => <FamilyMember {...memberProps} />, memberProps],
    ] as const;

    it.each(pages)(
        '%s: a green line after the save, gone with the next change',
        async (_, render, props) => {
            const user = userEvent.setup();
            renderKit(render());

            const name = () => within(details()).getByLabelText(/Full name/);

            await user.type(name(), ' Mim');
            expect(saved()).toBeNull();
            await user.click(
                within(details()).getByRole('button', { name: 'Save' }),
            );
            expect(saved()).toBeNull();
            took(options(), props);

            expect(saved()).not.toBeNull();
            expect(saved()!.closest('[role="status"]')).not.toBeNull();

            await user.type(name(), ' A');
            expect(saved()).toBeNull();
        },
    );

    it('a refused save says nothing of the kind', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...profileProps} />);

        await user.click(
            within(details()).getByRole('button', { name: 'Save' }),
        );
        act(() => {
            options().onError?.({ name: 'Letters only.' });
            options().onFinish?.();
        });

        expect(saved()).toBeNull();
    });

    it('sharing: after less is shared, gone with the next tick', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...sharingProps} />);

        await user.click(
            screen.getByRole('checkbox', {
                name: 'See my consults',
            }),
        );
        await user.click(screen.getByRole('button', { name: 'Save sharing' }));
        took(options(), sharingProps);

        expect(saved()).not.toBeNull();
        expect(saved()!.closest('[role="status"]')).not.toBeNull();

        await user.click(
            screen.getByRole('checkbox', {
                name: 'See my consults',
            }),
        );
        expect(saved()).toBeNull();
    });
});

describe('an adult of another family can start an own group', () => {
    it('with a dependant or an adult, beside the group they are in', () => {
        renderKit(
            <Family
                {...familyProps}
                actions={{
                    ...familyProps.actions,
                    addDependant: '/app/family/dependants/new',
                    inviteAdult: '/app/family/invite',
                }}
            />,
        );

        const card = within(
            screen.getByRole('region', { name: 'Start your own family group' }),
        );

        expect(
            card.getByRole('link', { name: 'Add dependant' }),
        ).toHaveAttribute('href', '/app/family/dependants/new');
        expect(
            card.getByRole('link', { name: 'Invite a family adult' }),
        ).toHaveAttribute('href', '/app/family/invite');
        expect(
            screen.getByRole('region', { name: "Salma's family" }),
        ).toBeVisible();
    });

    it('but not when they already hold one', () => {
        renderKit(<Family {...familyProps} />);

        expect(
            screen.queryByRole('region', {
                name: 'Start your own family group',
            }),
        ).toBeNull();
    });
});

describe('a withdrawn required consent can be given again from its page', () => {
    it('by the link of the server, only while it is withdrawn', () => {
        const view = renderKit(
            <Consents
                {...consentsProps}
                requiredGiven={false}
                aiListening={false}
                actions={{
                    ...consentsProps.actions,
                    agree: '/app/consent/renew',
                }}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'Read and agree again' }),
        ).toHaveAttribute('href', '/app/consent/renew');
        view.unmount();

        renderKit(<Consents {...consentsProps} />);

        expect(
            screen.queryByRole('link', { name: 'Read and agree again' }),
        ).toBeNull();
    });
});

describe('the invitation of a caregiver', () => {
    const tick = (name: string) => screen.getByRole('checkbox', { name });

    async function fill(user: ReturnType<typeof userEvent.setup>) {
        await user.type(
            screen.getByRole('textbox', { name: /Caregiver's mobile number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('radio', { name: 'For 30 days' }));
    }

    const send = (user: ReturnType<typeof userEvent.setup>) =>
        user.click(screen.getByRole('button', { name: 'Send invitation' }));

    it('lists in the confirm what the caregiver may do', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...caregiverLinkProps} />);

        await fill(user);
        await user.click(tick('See health records'));
        await user.click(tick('Pay'));
        await send(user);

        const list = within(screen.getByRole('alertdialog')).getByRole('list', {
            name: 'What they may see and do',
        });

        expect(
            within(list)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['See health records', 'Pay']);
    });

    it('says so when nothing was ticked', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...caregiverLinkProps} />);

        await fill(user);
        await send(user);

        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            'Only the name, age and sex',
        );
    });

    it('starts the next one without the ticks and the end of the last', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...caregiverLinkProps} />);

        await fill(user);
        await user.click(tick('See health records'));
        await send(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Send invitation',
            }),
        );
        took(post.mock.calls[0]?.[2] as Options, caregiverLinkProps);

        expect(
            screen.getByRole('textbox', { name: /Caregiver's mobile number/ }),
        ).toHaveValue('');
        expect(tick('See health records')).not.toBeChecked();

        for (const radio of screen.getAllByRole('radio')) {
            expect(radio).not.toBeChecked();
        }
    });

    it('keeps them after a refusal: nothing was sent', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...caregiverLinkProps} />);

        await fill(user);
        await user.click(tick('See health records'));
        await send(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Send invitation',
            }),
        );

        const answer = post.mock.calls[0]?.[2] as Options;

        act(() => {
            answer.onError?.({ phone: 'This number cannot be invited.' });
            answer.onFinish?.();
        });

        expect(tick('See health records')).toBeChecked();
        expect(
            screen.getByRole('radio', { name: 'For 30 days' }),
        ).toBeChecked();
    });
});

describe('the NID of a dependant', () => {
    it('is removed after a confirm that names the dependant', async () => {
        const user = userEvent.setup();
        renderKit(<FamilyMember {...memberProps} />);

        await user.click(screen.getByRole('button', { name: 'Remove NID' }));

        expect(
            screen.getByRole('alertdialog', {
                name: 'Remove the saved NID of Nusrat Jahan?',
            }),
        ).toBeVisible();
    });

    it('while the own one needs no name', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...profileProps} />);

        await user.click(screen.getByRole('button', { name: 'Remove NID' }));

        expect(
            screen.getByRole('alertdialog', { name: 'Remove the saved NID?' }),
        ).toBeVisible();
    });
});

describe('the words of the move to an own account, in Bangla', () => {
    it('are polite and say what moves', async () => {
        const user = userEvent.setup();
        renderKit(
            <OwnAccount
                {...ownAccountProps}
                person={nusrat}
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
            />,
            { locale: 'bn' },
        );

        expect(
            screen.getByText('Nusrat Jahan এখন নিজের অ্যাকাউন্ট খুলতে পারবেন'),
        ).toBeVisible();
        expect(
            screen.getByRole('region', {
                name: 'অ্যাকাউন্ট সরানোর একটি অনুরোধ অপেক্ষায় আছে',
            }),
        ).toBeVisible();

        await user.click(screen.getByRole('button', { name: 'সরানো বাতিল করুন' }));

        expect(
            screen.getByRole('alertdialog', {
                name: 'Nusrat Jahan-এর অ্যাকাউন্ট সরানো বাতিল করবেন?',
            }),
        ).toBeVisible();
    });
});
