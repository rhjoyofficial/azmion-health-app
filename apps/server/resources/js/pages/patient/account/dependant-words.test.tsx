// The heavy words name the right person (plan-WP-08 decisions 24, 29 and 50). A manager can withdraw
// the required consent of a dependant and ask for the deletion of a dependant's record. A dependant
// has no login: "your account" and "you will be signed out" would be false there, and could make a
// parent delete a child's record while believing it is about something else. The own person keeps
// the words of the glossary.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn, stepUp, tabs } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import type {
    ConsentsPageProps,
    DataRightsPageProps,
} from '@/types/accounts-pages';
import Consents from './consents';
import DataRights from './data-rights';

const me = { personId: 'p1', name: 'Rahima Begum' };
const child = { personId: 'p2', name: 'Nusrat Jahan' };
const none = {
    data: [],
    meta: { page: 1, limit: 20, total: 0, last_page: 1 },
    links: {},
};

const consents: ConsentsPageProps = {
    tabs,
    person: child,
    people: [
        { ...me, url: '/app/people/p1/consents' },
        { ...child, url: '/app/people/p2/consents' },
    ],
    records: none,
    aiListening: true,
    requiredGiven: true,
    optionalGiven: true,
    neverGiven: { required: false, optional: false },
    stepUp,
    problem: null,
    actions: {
        aiListening: '/app/people/p2/ai-listening',
        withdrawOptional: '/app/people/p2/consents/withdraw-optional',
        withdrawRequired: '/app/people/p2/consents/withdraw-required',
        agree: null,
        agreeOptional: null,
        dataRights: '/app/account/data-rights',
    },
};

const dataRights: DataRightsPageProps = {
    tabs,
    people: [
        { ...me, removed: false, requestUrl: '/app/people/p1/data-requests' },
        {
            ...child,
            removed: false,
            requestUrl: '/app/people/p2/data-requests',
        },
    ],
    requests: none,
    exportLinkHours: 24,
    selectedPersonId: null,
    exportMaxDownloads: 3,
    stepUp,
    problem: null,
};

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('withdrawing the required consent of a dependant', () => {
    it('says that the record of the dependant is deleted, never "your account"', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...consents} />);

        await user.click(
            screen.getByRole('button', { name: 'Withdraw required consent' }),
        );

        const dialog = screen.getByRole('alertdialog');

        expect(dialog).toHaveTextContent(
            'This asks us to delete the health record of Nusrat Jahan.',
        );
        expect(dialog).toHaveTextContent(
            'Until you agree again, Nusrat Jahan cannot book or join a consult. You can still download the data and cancel the request.',
        );
        expect(dialog).not.toHaveTextContent('your account');
        expect(dialog).not.toHaveTextContent('signed out');
    });

    it('keeps the words about the own account for the own person', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...consents} person={me} />);

        await user.click(
            screen.getByRole('button', { name: 'Withdraw required consent' }),
        );

        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            'This asks us to close and delete your account.',
        );
    });
});

describe('asking for the deletion of a dependant', () => {
    it('names the dependant on the button and in the words, never "my account"', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRights} />);

        const card = () =>
            screen.getByRole('region', { name: 'Delete the account and data' });

        expect(
            within(card()).getByRole('button', {
                name: 'Ask to delete my account and data',
            }),
        ).toBeVisible();

        await user.selectOptions(screen.getByLabelText('For whom'), 'p2');

        expect(card()).toHaveTextContent(
            'We delete or anonymise the profile of Nusrat Jahan and the health data you gave us.',
        );
        await user.click(
            within(card()).getByRole('button', {
                name: 'Ask to delete the data of Nusrat Jahan',
            }),
        );

        const dialog = screen.getByRole('alertdialog');

        expect(dialog).toHaveTextContent(
            'Ask to delete the account and data of Nusrat Jahan?',
        );
        expect(dialog).toHaveTextContent(
            'We delete or anonymise the profile of Nusrat Jahan',
        );
        expect(dialog).not.toHaveTextContent('your profile');
    });
});
