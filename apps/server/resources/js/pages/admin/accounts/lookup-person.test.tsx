// AD-09 after the review RW8E2: the ids a staff form asks for stand on the page (H1), a refusal
// about one person never stands over the next (M7), an old refusal goes with the next act, and the
// confirm button works once (guards M12, M13).
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    AMINA,
    RAFI,
    TUNI,
    answer,
    askStepUp,
    confirmWithReason,
    foundAccount,
    lookupPage,
    refuse,
} from '@/kit/test/accounts-admin';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import AccountLookup from './lookup';

const KARIM = {
    ...foundAccount,
    userId: 'user-2',
    personId: '019b3f6e-0000-7000-8000-00000000b001',
    name: 'Karim Uddin',
    families: [],
    removedDependants: [],
};

async function search(user: ReturnType<typeof userEvent.setup>) {
    await user.type(
        screen.getByRole('textbox', { name: /^Phone/ }),
        '01812345678',
    );
    await user.type(
        screen.getByRole('textbox', { name: /^Reason for opening/ }),
        'The patient called about it',
    );
    await user.click(screen.getByRole('button', { name: 'Find account' }));
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/accounts', {
        permissions: ['accounts.patient_lookup'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the ids of a looked-up account, %s',
    (_name, look) => {
        it('has the removed dependants in words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<AccountLookup {...lookupPage} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 2,
                    name: en ? 'Removed dependants' : 'বাদ দেওয়া নির্ভরশীল সদস্য',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('the ids of a looked-up account', () => {
    it('shows the id of the account and of every family member, each with its own copy button', () => {
        renderKit(<AccountLookup {...lookupPage} />);
        const card = screen
            .getByRole('heading', { level: 2, name: 'Amina Begum' })
            .closest('section')!;
        const family = screen
            .getByRole('heading', { level: 2, name: 'Family' })
            .closest('section')!;

        expect(within(card).getByText(AMINA)).toBeInTheDocument();
        expect(
            within(card).getByRole('button', {
                name: 'Copy the ID of Amina Begum',
            }),
        ).toBeInTheDocument();
        expect(within(family).getByText(AMINA)).toBeInTheDocument();
        expect(within(family).getByText(RAFI)).toBeInTheDocument();
        expect(
            within(family).getByRole('button', { name: 'Copy the ID of Rafi' }),
        ).toBeInTheDocument();
    });

    it('lists the removed dependants with the day in Dhaka and where the id is used', () => {
        renderKit(<AccountLookup {...lookupPage} />);
        const removed = within(
            screen
                .getByRole('heading', { level: 2, name: 'Removed dependants' })
                .closest('section')!,
        );

        expect(removed.getByText('Tuni')).toBeInTheDocument();
        expect(removed.getByText(TUNI)).toBeInTheDocument();
        expect(removed.getByText('Removed 20/11/2026')).toBeInTheDocument();
        expect(removed.getByText(/Data rights requests/)).toBeInTheDocument();
    });

    it('no removed dependant, no list', () => {
        renderKit(<AccountLookup {...lookupPage} account={KARIM} />);

        expect(
            screen.queryByRole('heading', { name: 'Removed dependants' }),
        ).toBeNull();
    });
});

describe('a refusal on the look-up page', () => {
    it('about one person does not stand above the next person', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<AccountLookup {...lookupPage} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        await confirmWithReason(user, 'Lock account');
        refuse('post', { form: 'Refused about Amina' });
        expect(screen.getByText('Refused about Amina')).toBeInTheDocument();

        await search(user);
        rerender(<AccountLookup {...lookupPage} account={KARIM} />);
        answer('post');

        expect(
            screen.getByRole('heading', { level: 2, name: 'Karim Uddin' }),
        ).toBeInTheDocument();
        expect(screen.queryByText('Refused about Amina')).toBeNull();
    });

    it('goes when the next act is sent, before its answer is there', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...lookupPage} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        await confirmWithReason(user, 'Lock account');
        refuse('post', { form: 'Refused about Amina' });

        await user.click(
            screen.getByRole('button', { name: 'Sign out all devices' }),
        );
        await confirmWithReason(user, 'Sign out all devices');

        expect(screen.queryByText('Refused about Amina')).toBeNull();
    });

    it('the confirm button is off while the act is on its way', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...lookupPage} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        await confirmWithReason(user, 'Lock account');

        expect(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: /Lock account$/,
            }),
        ).toHaveAttribute('aria-disabled', 'true');
    });

    it('that comes as a problem without errors is not taken for a success (L6)', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...lookupPage} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        await confirmWithReason(user, 'Lock account');
        answer('post', { problem: { code: 'last_admin' } });

        expect(screen.getByRole('alert')).toHaveTextContent(/admin/i);
    });

    it('a step-up is no refusal', async () => {
        const user = userEvent.setup();
        setAdminPage('/admin/accounts', {
            permissions: ['accounts.patient_lookup'],
            stepUp: { url: '/admin/step-up', method: 'pin', minutes: 10 },
        });
        renderKit(<AccountLookup {...lookupPage} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        await confirmWithReason(user, 'Lock account');
        askStepUp('post');

        expect(
            screen.getByRole('alertdialog', { name: 'Confirm it is you' }),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alert')).toBeNull();
    });
});
