// AD-57 after the review RW8E2: the key is chosen from the keys that exist (M5: the server compares
// the whole key), the days are filters (M6), keys and places are words and never a bare code where
// the page knows them (L9), the id of the person can be copied (H1), and an old miss goes when a
// new search is sent (guard M15).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { AMINA, consentLog, refuse } from '@/kit/test/accounts-admin';
import { pageOf, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import ConsentLog from './consent-log';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const HERE = '/admin/consent-log/searches/s1';

const contexts = {
    signup: ['At sign-up', 'সাইন আপের সময়'],
    reconsent: ['When asked again', 'আবার সম্মতি চাওয়া হলে'],
    consult: ['For a consult', 'পরামর্শের জন্য'],
    pharmacy_send: ['Sending to a pharmacy', 'ফার্মেসিতে পাঠানোর সময়'],
    referral: ['For a referral', 'রেফারেলের সময়'],
    bionic_link: ['Linking a Bionic account', 'বায়োনিক অ্যাকাউন্ট যুক্ত করার সময়'],
    caregiver_link: ['Adding a caregiver', 'পরিচর্যাকারী যুক্ত করার সময়'],
    settings: ['In the settings', 'সেটিংস থেকে'],
    doctor_onboarding: ['When the doctor joined', 'ডাক্তার যোগ দেওয়ার সময়'],
    call_invite: ['Invited to a call', 'কলে আমন্ত্রণের সময়'],
    family: ['Joining a family', 'পরিবারে যোগ দেওয়ার সময়'],
    dependant: ['For a dependant', 'নির্ভরশীল সদস্যের জন্য'],
} as const;

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(HERE, { permissions: ['accounts.consent_log.read'] });
});

describe('the filters of the consent log', () => {
    it('the key is a choice of the keys the server sent, in words, and is sent whole', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...consentLog} />);
        const select = screen.getByRole('combobox', { name: 'Consent text' });

        expect(screen.queryByRole('searchbox')).toBeNull();
        expect(
            within(select)
                .getAllByRole('option')
                .map((option) => option.textContent),
        ).toEqual([
            'Consent text: all',
            'Adding a caregiver',
            'Permission for an adult dependant',
            'Joining a family',
            // A key without words of its own yet.
            'offers_sms',
            'Service improvement and offers',
            'Terms and privacy',
        ]);

        await user.selectOptions(select, 'Terms and privacy');
        expect(get).toHaveBeenLastCalledWith(
            HERE,
            { filter: { key: 'signup_required' } },
            expect.objectContaining({ only: ['records'] }),
        );
    });

    it('the days are two filters', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentLog {...consentLog} />);

        await user.type(
            screen.getByRole('textbox', { name: 'From' }),
            '01/12/2026',
        );
        expect(get).toHaveBeenLastCalledWith(
            HERE,
            { filter: { from: '2026-12-01' } },
            expect.anything(),
        );
        await user.type(
            screen.getByRole('textbox', { name: 'Until' }),
            '31/12/2026',
        );
        expect(get).toHaveBeenLastCalledWith(
            HERE,
            // No answer yet: the first day goes with the last one.
            { filter: { from: '2026-12-01', to: '2026-12-31' } },
            expect.anything(),
        );
    });
});

describe('the rows of the consent log', () => {
    it('a Bangla page has no English code for what it knows', () => {
        renderKit(<ConsentLog {...consentLog} />, { locale: 'bn' });
        const table = within(screen.getByRole('table'));

        expect(table.getByText('শর্তাবলি ও গোপনীয়তা')).toBeInTheDocument();
        expect(table.getByText('সেটিংস থেকে')).toBeInTheDocument();
        expect(table.queryByText('signup_required')).toBeNull();
        expect(table.queryByText('settings')).toBeNull();
        // What has no words yet stays readable for support.
        expect(table.getByText('offers_sms')).toBeInTheDocument();
        expect(table.getByText('new_place')).toBeInTheDocument();
    });

    it.each(Object.entries(contexts))(
        'the place %s has words in both languages',
        (context, words) => {
            for (const [at, locale] of (['en', 'bn'] as const).entries()) {
                const { unmount } = renderKit(
                    <ConsentLog
                        {...consentLog}
                        records={pageOf([
                            { ...consentLog.records!.data[0], context },
                        ])}
                    />,
                    { locale },
                );

                expect(
                    within(screen.getByRole('table')).getByText(words[at]),
                ).toBeInTheDocument();
                unmount();
            }
        },
    );

    it('the version stands under the consent, so that the time fits beside it', () => {
        renderKit(<ConsentLog {...consentLog} />);
        const table = within(screen.getByRole('table'));

        expect(
            table.queryByRole('columnheader', { name: 'Version' }),
        ).toBeNull();
        expect(
            within(
                table.getByRole('cell', { name: /^Terms and privacy/ }),
            ).getByText('Version 2, Bangla'),
        ).toBeInTheDocument();
    });
});

it('shows the id of the person with its copy button', () => {
    renderKit(<ConsentLog {...consentLog} />);

    expect(screen.getByText(AMINA)).toBeInTheDocument();
    expect(
        screen.getByRole('button', { name: 'Copy the ID of Amina Begum' }),
    ).toBeInTheDocument();
});

it('an old miss goes when a new search is sent, before its answer is there', async () => {
    const user = userEvent.setup();
    renderKit(<ConsentLog {...consentLog} person={null} records={null} />);
    const search = async () => {
        await user.type(
            screen.getByRole('textbox', { name: /^Phone number/ }),
            '01712345678',
        );
        await user.click(
            screen.getByRole('button', { name: 'Show the consent log' }),
        );
    };

    await search();
    refuse('post', { search: 'Nobody was found.' });
    expect(screen.getByText('Nobody was found.')).toBeInTheDocument();
    await search();

    expect(screen.queryByText('Nobody was found.')).toBeNull();
});

it.each([
    ['en', 'This day is not valid.'],
    ['bn', 'এই তারিখটি ঠিক নয়।'],
] as const)(
    'a day the server refuses comes under `list` and is said once, %s',
    (locale, words) => {
        setAdminPage(HERE, {
            permissions: ['accounts.consent_log.read'],
            errors: { list: words },
        });
        renderKit(<ConsentLog {...consentLog} />, { locale });

        expect(screen.getAllByText(words)).toHaveLength(1);
    },
);
