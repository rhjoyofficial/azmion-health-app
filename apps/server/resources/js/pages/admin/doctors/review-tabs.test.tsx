// AD-12, what group B draws on the page of one doctor (plan-WP-11 decisions 12, 16, 23, 47; R9): the card "status" and the
// tabs profile, credentials and history. Each form sends the values and the version of the moment it opened.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    sampleCredential,
    sampleIdentity,
    sampleReview,
} from '@/kit/doctors/review-fixtures';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    DoctorCredentialsTab,
    DoctorHistoryTab,
    DoctorProfileTab,
    DoctorShowPageProps,
} from '@/types/doctors-pages';
import DoctorShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const word = (key: string, values = {}) =>
    w('en', `doctors_admin.${key}`, values);

const NAME = 'Karim Uddin (Sample)';

const profile: DoctorProfileTab = {
    sex: 'male',
    languages: ['bn', 'en'],
    bioBn: 'আগের পরিচিতি',
    bioEn: 'The old text',
    photoUrl: null,
    qualifications: sampleIdentity.qualifications,
    specialities: sampleIdentity.specialities,
    pendingChange: null,
    choices: {
        sexes: ['female', 'male', 'other'],
        languages: ['bn', 'en'],
        specialities: [
            { id: 's-1', name: { bn: 'সাধারণ চিকিৎসা', en: 'General practice' } },
            { id: 's-3', name: { bn: 'চর্ম রোগ', en: 'Skin' } },
        ],
        maxSpecialities: 2,
    },
    actions: {
        saveIdentity: '/admin/doctors/d-1/identity',
        saveSpecialities: '/admin/doctors/d-1/specialities',
        correctBmdc: { url: '/admin/doctors/d-1/bmdc', stepUp: true },
    },
};
const pendingChange: DoctorProfileTab['pendingChange'] = {
    bioBn: null,
    bioEn: 'The new text',
    photoUrl: null,
    submittedAt: '2026-12-20T06:00:00Z',
    decideUrl: '/admin/doctors/d-1/profile-change/decision',
};
const credentials: DoctorCredentialsTab = {
    credentials: [
        {
            ...sampleCredential({ isRenewal: true }),
            version: 'W/"c1"',
            decide: {
                url: '/admin/doctors/d-1/credentials/c-1/decision',
                stepUp: true,
            },
            correctDates: null,
        },
        {
            ...sampleCredential({
                id: 'c-2',
                status: 'verified',
                checkNote: 'Seen in the register',
            }),
            version: 'W/"c2"',
            decide: null,
            correctDates: {
                url: '/admin/doctors/d-1/credentials/c-2/dates',
                stepUp: true,
            },
        },
    ],
    afterEnd: null,
    older: null,
    missingDocuments: [
        { typeCode: 'nid', typeName: { bn: 'এনআইডি', en: 'NID' } },
    ],
};
const history: DoctorHistoryTab = {
    statuses: [
        {
            from: 'approved',
            to: 'suspended',
            at: '2026-12-22T06:00:00Z',
            by: 'Sample Lead',
            reason: 'Two complaints',
        },
        {
            from: 'under_review',
            to: 'approved',
            at: '2026-12-10T06:00:00Z',
            by: 'Sample Reviewer',
            reason: null,
        },
    ],
    reviews: [sampleReview],
    audit: {
        data: [
            {
                id: 'a-1',
                occurred_at: '2026-12-22T06:00:00Z',
                action: 'doctor.status_changed',
                actor: { kind: 'user', label: 'Sample Lead', role: 'ADM' },
                acting_for: null,
                reason: 'Two complaints',
                changes: [
                    {
                        field: 'status',
                        kind: 'clear',
                        before: 'approved',
                        after: 'suspended',
                    },
                ],
            },
        ],
        meta: { limit: 20, next_cursor: null, has_more: false },
    } as unknown as DoctorHistoryTab['audit'],
};

function page(over: Partial<DoctorShowPageProps> = {}): DoctorShowPageProps {
    const tab = over.tab ?? 'profile';

    return {
        version: 'W/"1"',
        doctor: {
            name: NAME,
            title: 'Dr.',
            bmdcNumber: 'SAMPLE-1042',
            status: 'approved',
            isHidden: false,
            isBookable: true,
            credentialsValidUntil: '2031-01-09',
            approvedAt: '2026-12-10T06:00:00Z',
            approvedBy: 'Sample Reviewer',
            isSample: true,
        },
        tabs: [{ key: tab, url: `/admin/doctors/d-1?tab=${tab}` }],
        tab,
        profile: null,
        credentials: null,
        schedule: null,
        fees: null,
        duty: null,
        history: null,
        status: null,
        account: null,
        actions: { back: '/admin/doctors' },
        ...over,
    };
}

const press = (name: string | RegExp) =>
    userEvent.click(screen.getByRole('button', { name }));
const box = (key: string) =>
    screen.getByRole('textbox', { name: new RegExp(`^${word(key)}`) });
const confirmWith = async (name: string, reason?: string) => {
    const dialog = screen.getByRole('alertdialog');

    if (reason !== undefined) {
        await userEvent.type(
            within(dialog).getByRole('textbox', { name: /reason/i }),
            reason,
        );
    }
    await userEvent.click(within(dialog).getByRole('button', { name }));
};
const visited = () =>
    visit.mock.calls[0]?.[1] as {
        method: string;
        data: Record<string, unknown>;
    };

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctors/d-1', {
        permissions: ['doctors.applications.decide'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-12, group B, %s',
    (_name, look) => {
        it.each([
            ['profile', { profile: { ...profile, pendingChange } }],
            ['credentials', { credentials }],
            ['history', { history }],
        ] as const)(
            'the tab %s has its words and no axe violation',
            async (tab, over) => {
                applyTheme(look.theme);
                const { container } = renderKit(
                    <DoctorShow
                        {...page({
                            tab,
                            ...over,
                            status: {
                                save: {
                                    url: '/admin/doctors/d-1/status',
                                    stepUp: true,
                                },
                                allowed: ['suspend', 'hide'],
                                supervisedShifts: [
                                    {
                                        id: 'sh-1',
                                        startsAt: '2026-12-28T02:00:00Z',
                                        endsAt: '2026-12-28T08:00:00Z',
                                        rosterUrl: '/admin/roster?week=1',
                                    },
                                ],
                            },
                        })}
                    />,
                    { locale: look.locale },
                );
                const say = (key: string) =>
                    w(look.locale, `doctors_admin.${key}`);

                expect(
                    screen.getByRole('button', { name: say('status.suspend') }),
                ).toBeInTheDocument();
                expect(
                    screen.getAllByText(
                        say(
                            {
                                profile: 'profile.pending.title',
                                credentials: 'missing.title',
                                history: 'history.statuses',
                            }[tab],
                        ),
                    ).length,
                ).toBeGreaterThan(0);
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('the card "status"', () => {
    const status = (
        over: Partial<NonNullable<DoctorShowPageProps['status']>> = {},
    ): DoctorShowPageProps['status'] => ({
        save: { url: '/admin/doctors/d-1/status', stepUp: true },
        allowed: ['suspend', 'hide'],
        supervisedShifts: [],
        ...over,
    });

    it('offers the steps the server names and no other', () => {
        renderKit(<DoctorShow {...page({ status: status() })} />);

        expect(
            screen.getByRole('button', { name: word('status.hide') }),
        ).toBeEnabled();
        for (const step of ['reinstate', 'unhide', 'mark_left']) {
            expect(
                screen.queryByRole('button', { name: word(`status.${step}`) }),
            ).toBeNull();
        }
    });

    it('sends the step, the reason and the version it was chosen on', async () => {
        const { rerender } = renderKit(
            <DoctorShow {...page({ status: status() })} />,
        );
        await press(word('status.suspend'));
        expect(screen.getByRole('alertdialog')).toHaveTextContent(NAME);
        rerender(
            <DoctorShow {...page({ status: status(), version: 'W/"2"' })} />,
        );
        await confirmWith(word('status.suspend'), 'Two complaints');

        expect(visit.mock.calls[0]?.[0]).toBe('/admin/doctors/d-1/status');
        expect(visited()).toMatchObject({
            method: 'patch',
            data: {
                action: 'suspend',
                reason: 'Two complaints',
                version: 'W/"1"',
            },
        });
    });

    it('keeps "left" shut while the doctor supervises a coming shift', () => {
        renderKit(
            <DoctorShow
                {...page({
                    status: status({
                        allowed: ['mark_left'],
                        supervisedShifts: [
                            {
                                id: 'sh-1',
                                startsAt: '2026-12-28T02:00:00Z',
                                endsAt: '2026-12-28T08:00:00Z',
                                rosterUrl: null,
                            },
                        ],
                    }),
                })}
            />,
        );

        expect(
            screen.getByRole('button', { name: word('status.mark_left') }),
        ).toBeDisabled();
        expect(screen.queryByText(word('status.shift.open'))).toBeNull();
    });
});

describe('the tab "profile"', () => {
    it('sends the values and the version of the moment the form opened', async () => {
        const { rerender } = renderKit(<DoctorShow {...page({ profile })} />);
        await press(word('profile.edit'));
        await userEvent.clear(box('identity.name'));
        await userEvent.type(box('identity.name'), 'Karim U. Ahmed');
        rerender(<DoctorShow {...page({ profile, version: 'W/"2"' })} />);
        await userEvent.type(box('profile.reason'), 'As on the certificate');
        await press(word('profile.save'));

        expect(visit.mock.calls[0]?.[0]).toBe('/admin/doctors/d-1/identity');
        expect(visited()).toMatchObject({
            method: 'patch',
            data: {
                name: 'Karim U. Ahmed',
                title: 'Dr.',
                sex: 'male',
                qualifications: [
                    {
                        degree: 'MBBS',
                        institute: 'Sample Medical College',
                        year: 2012,
                    },
                    { degree: 'FCPS', institute: '', year: null },
                ],
                reason: 'As on the certificate',
                version: 'W/"1"',
            },
        });
    });

    it('says at the field what is wrong and sends nothing', async () => {
        renderKit(<DoctorShow {...page({ profile })} />);
        await press(word('profile.edit'));
        await press(word('profile.degree.add'));
        await press(word('profile.save'));

        expect(visit).not.toHaveBeenCalled();
        expect(screen.getAllByText(w('en', 'forms.required'))).toHaveLength(2);
    });

    it('keeps a speciality that is no longer offered, and holds the limit', async () => {
        renderKit(<DoctorShow {...page({ profile })} />);
        await press(word('profile.specialities.edit'));

        expect(
            screen.getByRole('checkbox', { name: 'Child health' }),
        ).toBeChecked();
        expect(screen.getByRole('checkbox', { name: 'Skin' })).toBeDisabled();

        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Child health' }),
        );
        await userEvent.click(screen.getByRole('checkbox', { name: 'Skin' }));
        await userEvent.type(box('profile.reason'), 'New degree');
        await press(word('profile.save'));
        expect(visited()).toMatchObject({
            method: 'put',
            data: {
                specialities: ['s-1', 's-3'],
                primary: 's-1',
                reason: 'New degree',
                version: 'W/"1"',
            },
        });
    });

    it('corrects the number with a reason', async () => {
        renderKit(<DoctorShow {...page({ profile })} />);
        await press(word('profile.bmdc.edit'));
        await userEvent.clear(box('profile.bmdc.field'));
        await userEvent.type(box('profile.bmdc.field'), 'SAMPLE-1043');
        await confirmWith(word('profile.save'), 'Typing mistake');

        expect(post.mock.calls[0]?.[0]).toBe('/admin/doctors/d-1/bmdc');
        expect(post.mock.calls[0]?.[1]).toEqual({
            bmdc_number: 'SAMPLE-1043',
            reason: 'Typing mistake',
            version: 'W/"1"',
        });
    });

    it('shows the new text next to the old one, and a refusal says who reads it', async () => {
        renderKit(
            <DoctorShow
                {...page({ profile: { ...profile, pendingChange } })}
            />,
        );
        expect(screen.getAllByText('The old text').length).toBeGreaterThan(0);
        expect(screen.getByText('The new text')).toBeVisible();

        await press(word('profile.pending.decline'));
        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            word('judge.reads'),
        );
        await confirmWith(word('profile.pending.decline'), 'Not about work');
        expect(visited()).toMatchObject({
            data: {
                decision: 'decline',
                reason: 'Not about work',
                version: 'W/"1"',
            },
        });

        // The server failed, or the line died: what was typed is still there.
        const { onError, onFinish } = visited() as unknown as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };
        act(onFinish);
        expect(screen.getByRole('textbox')).toHaveValue('Not about work');

        act(() => {
            onError({ decision: 'It is decided already.' });
            onFinish();
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByText('It is decided already.')).toBeVisible();
    });

    it('keeps the reason of a no until the server has decided', async () => {
        renderKit(
            <DoctorShow
                {...page({ profile: { ...profile, pendingChange } })}
            />,
        );
        await press(word('profile.pending.decline'));
        await confirmWith(word('profile.pending.decline'), 'Not about work');
        const options = visited() as unknown as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };

        // Too old, or no answer at all: nothing was decided that this page knows of.
        act(() => {
            options.onError({ expired: '' });
            options.onFinish();
        });
        expect(screen.getByDisplayValue('Not about work')).toBeVisible();

        act(() => options.onError({ form: 'Somebody was faster.' }));
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        expect(screen.getByText('Somebody was faster.')).toBeVisible();
    });

    it("offers no change of the reader's own record", () => {
        renderKit(
            <DoctorShow
                {...page({
                    profile: {
                        ...profile,
                        pendingChange: { ...pendingChange, decideUrl: null },
                        actions: {
                            saveIdentity: null,
                            saveSpecialities: null,
                            correctBmdc: null,
                        },
                    },
                })}
            />,
        );

        for (const key of [
            'profile.edit',
            'profile.specialities.edit',
            'profile.bmdc.edit',
            'profile.pending.accept',
        ]) {
            expect(
                screen.queryByRole('button', { name: word(key) }),
            ).toBeNull();
        }
    });
});

describe('the tab "credentials"', () => {
    it('decides one document with its own version', async () => {
        renderKit(
            <DoctorShow {...page({ tab: 'credentials', credentials })} />,
        );
        expect(screen.getAllByRole('radio')).toHaveLength(2);
        await userEvent.click(
            screen.getByRole('radio', { name: word('judge.rejected') }),
        );
        await press(word('judge.save'));
        expect(screen.getByText(word('judge.reason_missing'))).toBeVisible();

        await userEvent.type(box('judge.reason'), 'Not readable');
        await press(word('judge.save'));
        await confirmWith(word('judge.rejected'));
        expect(post.mock.calls[0]?.[0]).toBe(
            '/admin/doctors/d-1/credentials/c-1/decision',
        );
        expect(post.mock.calls[0]?.[1]).toEqual({
            decision: 'rejected',
            reason: 'Not readable',
            version: 'W/"c1"',
        });
    });

    it('corrects the dates of an accepted document with a reason, on the version the dialog opened with', async () => {
        const { rerender } = renderKit(
            <DoctorShow {...page({ tab: 'credentials', credentials })} />,
        );
        await press(new RegExp(`^${word('dates.correct')}`));
        rerender(
            <DoctorShow
                {...page({
                    tab: 'credentials',
                    credentials: {
                        ...credentials,
                        credentials: credentials.credentials.map((row) => ({
                            ...row,
                            version: 'W/"c9"',
                        })),
                    },
                })}
            />,
        );
        const dialog = within(screen.getByRole('alertdialog'));
        const day = dialog.getByRole('textbox', {
            name: new RegExp(`^${word('credential.expires')}`),
        });
        await userEvent.clear(day);
        await userEvent.type(day, '31/12/2028');
        await confirmWith(word('dates.save'), 'The year was typed wrong');

        expect(visit.mock.calls[0]?.[0]).toBe(
            '/admin/doctors/d-1/credentials/c-2/dates',
        );
        expect(visited()).toMatchObject({
            method: 'patch',
            data: {
                issued_on: '2026-01-10',
                expires_on: '2028-12-31',
                reason: 'The year was typed wrong',
                version: 'W/"c2"',
            },
        });
    });

    it('sends no correction with an empty or a wrong day', async () => {
        renderKit(
            <DoctorShow {...page({ tab: 'credentials', credentials })} />,
        );
        await press(new RegExp(`^${word('dates.correct')}`));
        const dialog = within(screen.getByRole('alertdialog'));
        await userEvent.clear(
            dialog.getByRole('textbox', {
                name: new RegExp(`^${word('credential.expires')}`),
            }),
        );
        await confirmWith(word('dates.save'), 'x');

        expect(dialog.getByText(word('judge.end_missing'))).toBeVisible();
        expect(visit).not.toHaveBeenCalled();
    });

    it('lists what stands after the last day', () => {
        renderKit(
            <DoctorShow
                {...page({
                    tab: 'credentials',
                    credentials: {
                        ...credentials,
                        afterEnd: {
                            until: '2027-01-16',
                            slots: [
                                {
                                    id: 'sl-1',
                                    startsAt: '2027-01-18T14:00:00Z',
                                    endsAt: '2027-01-18T14:30:00Z',
                                },
                            ],
                            slotCount: 3,
                            shifts: [
                                {
                                    id: 'sh-1',
                                    startsAt: '2027-01-20T05:00:00Z',
                                    endsAt: '2027-01-20T11:00:00Z',
                                    rosterUrl: '/admin/roster?week=2027-01-18',
                                },
                            ],
                        },
                    },
                })}
            />,
        );

        expect(screen.getByText(word('after_end.title'))).toBeVisible();
        expect(
            screen.getByText(word('after_end.more', { count: 2 })),
        ).toBeVisible();
        expect(
            screen.getByRole('link', {
                name: new RegExp(word('status.shift.open')),
            }),
        ).toHaveAttribute('href', '/admin/roster?week=2027-01-18');
    });

    it('says that a corrected number is not the one on the registration', () => {
        renderKit(
            <DoctorShow
                {...page({
                    tab: 'credentials',
                    credentials: {
                        ...credentials,
                        credentials: credentials.credentials.map((row) => ({
                            ...row,
                            numberMatch: 'other' as const,
                        })),
                    },
                })}
            />,
        );

        expect(screen.getByText(word('match.title'))).toBeVisible();
    });

    it('folds the old documents away behind one address', () => {
        renderKit(
            <DoctorShow
                {...page({
                    tab: 'credentials',
                    credentials: {
                        ...credentials,
                        older: {
                            count: 40,
                            url: '/admin/doctors/d-1?tab=credentials&older=1',
                        },
                    },
                })}
            />,
        );

        expect(
            screen.getByRole('link', {
                name: word('credentials.older', { count: 40 }),
            }),
        ).toHaveAttribute('href', '/admin/doctors/d-1?tab=credentials&older=1');
    });

    it('starts the choice again when the document changed', async () => {
        const { rerender } = renderKit(
            <DoctorShow {...page({ tab: 'credentials', credentials })} />,
        );
        await userEvent.click(
            screen.getByRole('radio', { name: word('judge.verified') }),
        );
        rerender(
            <DoctorShow
                {...page({
                    tab: 'credentials',
                    credentials: {
                        ...credentials,
                        credentials: credentials.credentials.map((row) => ({
                            ...row,
                            version: 'W/"c9"',
                        })),
                    },
                })}
            />,
        );

        await waitFor(() =>
            expect(
                screen.getByRole('radio', { name: word('judge.verified') }),
            ).not.toBeChecked(),
        );
    });
});

describe('the tab "history"', () => {
    it('has words for the actions and leaves the decisions out when they were not sent', () => {
        const { rerender } = renderKit(
            <DoctorShow {...page({ tab: 'history', history })} />,
        );
        expect(
            screen.getAllByText(word('action.doctor.status_changed')).length,
        ).toBeGreaterThan(0);
        expect(screen.getByText(word('reviews.title'))).toBeInTheDocument();

        rerender(
            <DoctorShow
                {...page({
                    tab: 'history',
                    history: { ...history, reviews: null },
                })}
            />,
        );
        expect(screen.queryByText(word('reviews.title'))).toBeNull();
    });
});
