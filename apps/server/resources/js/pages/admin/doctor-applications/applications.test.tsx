// AD-10 and AD-11 (plan-WP-11 decisions 11, 16, 20, 21; R9): the lists of what waits, and the page where a decision is
// made that lets somebody treat patients. The server asks every rule again; these tests say what the page sends, on
// which version, and that it names what an approval still needs.
import { router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    sampleCredential,
    sampleFile,
    sampleIdentity,
    sampleReview,
} from '@/kit/doctors/review-fixtures';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    DoctorApplicationPageProps,
    DoctorApplicationsPageProps,
} from '@/types/doctors-pages';
import DoctorApplicationsIndex from './index';
import DoctorApplicationShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const word = (key: string, values = {}) =>
    w('en', `doctors_admin.${key}`, values);

const list: DoctorApplicationsPageProps = {
    tab: 'applications',
    tabs: (
        [
            'applications',
            'renewals',
            'profile_changes',
            'documents_missing',
        ] as const
    ).map((key, index) => ({
        key,
        count: index + 1,
        url: `/admin/doctor-applications?tab=${key}`,
    })),
    applications: pageOf([
        {
            name: 'Karim Uddin (Sample)',
            status: 'applied',
            specialities: [{ bn: 'সাধারণ চিকিৎসা', en: 'General practice' }],
            submittedAt: '2026-12-20T06:00:00Z',
            reviewerName: null,
            hasNumberClash: true,
            showUrl: '/admin/doctor-applications/d-1',
        },
    ]) as DoctorApplicationsPageProps['applications'],
    renewals: null,
    profileChanges: null,
    documentsMissing: null,
    filters: {
        status: null,
        speciality: null,
        waitingSince: null,
        numberClash: null,
    },
    specialities: [],
};

const lists: Record<string, Partial<DoctorApplicationsPageProps>> = {
    applications: {},
    renewals: {
        tab: 'renewals',
        applications: null,
        renewals: pageOf([
            {
                doctorName: 'Nadia Rahman (Sample)',
                typeName: {
                    bn: 'বিএমডিসি রেজিস্ট্রেশন',
                    en: 'BMDC registration',
                },
                uploadedAt: '2026-12-20T06:00:00Z',
                currentExpiresOn: '2027-01-05',
                daysUntilTimesLost: 0,
                showUrl: '/admin/doctors/d-2?tab=credentials',
            },
        ]) as DoctorApplicationsPageProps['renewals'],
    },
    profile_changes: {
        tab: 'profile_changes',
        applications: null,
        profileChanges: pageOf([
            {
                doctorName: 'Nadia Rahman (Sample)',
                changes: ['bio', 'photo'],
                submittedAt: '2026-12-20T06:00:00Z',
                showUrl: '/admin/doctors/d-2?tab=profile',
            },
        ]) as DoctorApplicationsPageProps['profileChanges'],
    },
    documents_missing: {
        tab: 'documents_missing',
        applications: null,
        documentsMissing: pageOf([
            {
                doctorName: 'Nadia Rahman (Sample)',
                missing: [{ bn: 'এনআইডি', en: 'NID' }],
                showUrl: '/admin/doctors/d-2?tab=credentials',
            },
        ]) as DoctorApplicationsPageProps['documentsMissing'],
    },
};

function page(
    over: Partial<DoctorApplicationPageProps> = {},
): DoctorApplicationPageProps {
    return {
        version: 'W/"1"',
        status: 'under_review',
        submittedAt: '2026-12-20T06:00:00Z',
        reviewerName: 'Sample Reviewer',
        hasNumberClash: false,
        applicant: {
            fullName: 'Karim Uddin (Sample)',
            title: 'Dr.',
            bmdcNumber: 'SAMPLE-1042',
            sex: 'male',
            languages: ['bn', 'en'],
            bioBn: null,
            bioEn: null,
            photoUrl: null,
            isSample: true,
        },
        qualifications: sampleIdentity.qualifications,
        specialities: sampleIdentity.specialities,
        credentials: [sampleCredential()],
        missingDocuments: [],
        isConsentCurrent: true,
        checklist: [
            { key: 'k1', text: 'The number is in the BMDC register' },
            { key: 'k2', text: 'The photo shows the same person' },
        ],
        reviews: [sampleReview],
        secondApproval: null,
        isOwnApplication: false,
        retention: null,
        actions: {
            startReview: null,
            decide: {
                url: '/admin/doctor-applications/d-1/decision',
                stepUp: true,
            },
            resetSecondStep: null,
            back: '/admin/doctor-applications',
        },
        ...over,
    };
}

const choose = (name: string | RegExp) =>
    userEvent.click(screen.getByRole('radio', { name }));
const press = (name: string | RegExp) =>
    userEvent.click(screen.getByRole('button', { name }));
const tick = async () => {
    for (const box of screen.getAllByRole('checkbox')) {
        await userEvent.click(box);
    }
};
const confirm = async (name: string) =>
    userEvent.click(
        within(screen.getByRole('alertdialog')).getByRole('button', { name }),
    );
const sent = () => post.mock.calls[0]?.[1] as Record<string, unknown>;

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctor-applications', {
        permissions: ['doctors.applications.decide'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-10 and AD-11, %s',
    (_name, look) => {
        it.each(Object.keys(lists))(
            'the list %s has its words and no axe violation',
            async (tab) => {
                applyTheme(look.theme);
                const { container } = renderKit(
                    <DoctorApplicationsIndex {...list} {...lists[tab]} />,
                    { locale: look.locale },
                );

                expect(
                    screen.getByRole('tab', {
                        name: new RegExp(
                            w(look.locale, `doctors_admin.tab.${tab}`),
                        ),
                        selected: true,
                    }),
                ).toBeInTheDocument();
                await expectNoAxeViolations(container);
            },
        );

        it('the application has its words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <DoctorApplicationShow
                    {...page({
                        hasNumberClash: true,
                        isConsentCurrent: false,
                        missingDocuments: [
                            {
                                typeCode: 'nid',
                                typeName: { bn: 'এনআইডি', en: 'NID' },
                            },
                        ],
                    })}
                />,
                { locale: look.locale },
            );

            for (const key of [
                'clash.title',
                'missing.title',
                'consent.title',
                'checklist.title',
                'decide.title',
            ]) {
                expect(
                    screen.getAllByText(w(look.locale, `doctors_admin.${key}`))
                        .length,
                ).toBeGreaterThan(0);
            }
            await expectNoAxeViolations(container);
        });
    },
);

describe('AD-10', () => {
    it('shows the open list alone, and a tab is an address', async () => {
        renderKit(<DoctorApplicationsIndex {...list} />);

        expect(
            screen.getByRole('link', { name: 'Karim Uddin (Sample)' }),
        ).toHaveAttribute('href', '/admin/doctor-applications/d-1');
        expect(screen.getByText(word('clash'))).toBeInTheDocument();

        await userEvent.click(
            screen.getByRole('tab', { name: new RegExp(word('tab.renewals')) }),
        );
        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe(
            '/admin/doctor-applications?tab=renewals',
        );
    });

    it('keeps the day of an address that is not one of today', () => {
        renderKit(
            <DoctorApplicationsIndex
                {...list}
                filters={{ ...list.filters, waitingSince: '2026-11-02' }}
            />,
        );

        expect(
            screen.getByRole('option', {
                name: word('filter.waiting.since', { date: '02/11/2026' }),
            }),
        ).toHaveValue('2026-11-02');
    });
});

describe('AD-11, the start of a review', () => {
    it('sends the version, and nothing can be decided before', async () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    status: 'applied',
                    reviewerName: null,
                    actions: {
                        ...page().actions,
                        startReview:
                            '/admin/doctor-applications/d-1/start-review',
                        decide: null,
                    },
                })}
            />,
        );

        expect(screen.queryByText(word('decide.title'))).toBeNull();
        expect(screen.queryByRole('radio')).toBeNull();
        await press(word('start'));
        expect(visit.mock.calls[0]?.[0]).toBe(
            '/admin/doctor-applications/d-1/start-review',
        );
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            method: 'post',
            data: { version: 'W/"1"' },
        });
    });
});

describe('AD-11, the decision', () => {
    it('sends nothing while an approval still needs something, and says what', async () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    isConsentCurrent: false,
                    missingDocuments: [
                        {
                            typeCode: 'nid',
                            typeName: { bn: 'এনআইডি', en: 'NID' },
                        },
                    ],
                })}
            />,
        );
        await choose(new RegExp(`^${word('decide.approve')}`));

        for (const key of ['ticks', 'documents', 'missing', 'consent']) {
            expect(
                screen.getAllByText(word(`decide.open.${key}`)).length,
            ).toBeGreaterThan(0);
        }
        await press(word('decide.save'));
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('approves with every tick, a choice for each waiting document, and the version it was read on', async () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    credentials: [
                        sampleCredential(),
                        sampleCredential({
                            id: 'c-2',
                            status: 'verified',
                            typeName: { bn: 'ডিগ্রি', en: 'Degree' },
                        }),
                    ],
                })}
            />,
        );
        await tick();
        await choose(word('judge.verified'));
        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(`^${word('judge.note')}`),
            }),
            'Seen in the register',
        );
        await choose(new RegExp(`^${word('decide.approve')}`));
        await press(word('decide.save'));
        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            word('decide.confirm.approve.body'),
        );
        expect(post).not.toHaveBeenCalled();
        await confirm(word('decide.approve'));

        expect(post.mock.calls[0]?.[0]).toBe(
            '/admin/doctor-applications/d-1/decision',
        );
        expect(sent()).toEqual({
            decision: 'approve',
            checklist: ['k1', 'k2'],
            credentials: [
                {
                    id: 'c-1',
                    decision: 'verified',
                    issued_on: '2026-01-10',
                    expires_on: '2031-01-09',
                    note: 'Seen in the register',
                },
            ],
            version: 'W/"1"',
        });
    });

    it('never sends the note of an accepted document as the reason of a refused one', async () => {
        renderKit(<DoctorApplicationShow {...page()} />);
        await choose(word('judge.verified'));
        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(`^${word('judge.note')}`),
            }),
            'For colleagues only',
        );
        await choose(word('judge.rejected'));

        expect(screen.queryByDisplayValue('For colleagues only')).toBeNull();
        expect(screen.getByText(word('judge.reads'))).toBeVisible();
        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(`^${word('judge.reason')}`),
            }),
            'Not readable',
        );
        await choose(new RegExp(`^${word('decide.request_changes')}`));
        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(`^${word('decide.reason')}`),
            }),
            'Send a clear picture',
        );
        await press(word('decide.save'));
        await confirm(word('decide.request_changes'));

        expect(sent()).toMatchObject({
            decision: 'request_changes',
            reason: 'Send a clear picture',
            credentials: [
                { id: 'c-1', decision: 'rejected', reason: 'Not readable' },
            ],
        });
        expect(JSON.stringify(sent())).not.toContain('For colleagues only');
    });

    it('asks for the words the applicant reads before a rejection', async () => {
        renderKit(<DoctorApplicationShow {...page()} />);
        await choose(new RegExp(`^${word('decide.reject')}`));
        await press(word('decide.save'));

        expect(
            screen.getByText(word('decide.reason_missing')),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('never lets an emptied day stand as the day the doctor typed', async () => {
        renderKit(<DoctorApplicationShow {...page()} />);
        await tick();
        await choose(word('judge.verified'));
        await userEvent.clear(
            screen.getByRole('textbox', {
                name: new RegExp(`^${word('credential.issued')}`),
            }),
        );
        await choose(new RegExp(`^${word('decide.approve')}`));
        await press(word('decide.save'));

        expect(screen.getByText(word('judge.issued_missing'))).toBeVisible();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('keeps the ticks with the version they were made on: a new version starts them again', async () => {
        const { rerender } = renderKit(<DoctorApplicationShow {...page()} />);
        await tick();
        await choose(word('judge.verified'));

        // The same version with fresh links (a document whose time was over): the work stays.
        rerender(
            <DoctorApplicationShow
                {...page({
                    credentials: [
                        sampleCredential({
                            files: [sampleFile({ link: '/f?signature=two' })],
                        }),
                    ],
                })}
            />,
        );
        expect(screen.getAllByRole('checkbox')[0]).toBeChecked();
        expect(
            screen.getByRole('radio', { name: word('judge.verified') }),
        ).toBeChecked();

        // Another version is another application: nothing of the old look may be sent with it.
        rerender(<DoctorApplicationShow {...page({ version: 'W/"2"' })} />);
        expect(screen.getAllByRole('checkbox')[0]).not.toBeChecked();
        expect(
            screen.getByRole('radio', { name: word('judge.verified') }),
        ).not.toBeChecked();
    });

    it('says who approved first, and what the first of two approvals does', async () => {
        const { rerender } = renderKit(
            <DoctorApplicationShow
                {...page({
                    credentials: [],
                    secondApproval: {
                        firstApprovedBy: null,
                        isFirstApprover: false,
                        firstChoices: [],
                    },
                })}
            />,
        );
        await tick();
        await choose(new RegExp(`^${word('decide.approve')}`));
        await press(word('decide.save'));
        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            word('decide.confirm.approve.first'),
        );

        rerender(
            <DoctorApplicationShow
                {...page({
                    version: 'W/"2"',
                    secondApproval: {
                        firstApprovedBy: 'Sample Reviewer',
                        isFirstApprover: true,
                        firstChoices: [],
                    },
                })}
            />,
        );
        expect(screen.getByText(word('second.mine'))).toBeInTheDocument();
    });

    it('shows the dates the first person typed: they count where this one leaves a document out', () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    secondApproval: {
                        firstApprovedBy: 'Sample Reviewer',
                        isFirstApprover: false,
                        firstChoices: [
                            {
                                credentialId: 'c-1',
                                decision: 'verified',
                                issuedOn: '2026-01-10',
                                expiresOn: '2029-06-30',
                            },
                        ],
                    },
                })}
            />,
        );
        const line = screen.getByText(
            new RegExp(`^${word('second.first_choice.verified')}`),
        );

        expect(line).toHaveTextContent('BMDC registration');
        expect(line).toHaveTextContent('2029');
        expect(line).not.toHaveTextContent('2031');
    });

    it('says that the registration shows another number, and sends no approval with it', async () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    credentials: [
                        sampleCredential({
                            number: 'SAMPLE-7777',
                            numberMatch: 'other',
                        }),
                    ],
                })}
            />,
        );
        // Beside both numbers: the claimed one above and the one on the document.
        expect(screen.getAllByText(word('match.other'))).toHaveLength(2);

        await tick();
        await choose(word('judge.verified'));
        await choose(new RegExp(`^${word('decide.approve')}`));
        await press(word('decide.save'));
        expect(screen.getByText(word('decide.open.number'))).toBeVisible();
        expect(screen.queryByRole('alertdialog')).toBeNull();

        // Everything else can still be decided.
        await choose(new RegExp(`^${word('decide.request_changes')}`));
        expect(screen.queryByText(word('decide.open.number'))).toBeNull();
    });

    it('lets the right registration take the place of one with another number', async () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    credentials: [
                        sampleCredential(),
                        sampleCredential({
                            id: 'c-2',
                            status: 'verified',
                            numberMatch: 'other',
                        }),
                    ],
                })}
            />,
        );
        await tick();
        await choose(new RegExp(`^${word('decide.approve')}`));
        expect(screen.getByText(word('decide.open.number'))).toBeVisible();
        await choose(word('judge.verified'));
        expect(screen.queryByText(word('decide.open.number'))).toBeNull();

        await press(word('decide.save'));
        expect(screen.getByRole('alertdialog')).toBeInTheDocument();
    });

    it('says when a typed day is not the day the doctor gave', async () => {
        renderKit(<DoctorApplicationShow {...page()} />);
        await choose(word('judge.verified'));
        expect(screen.queryByText(/^The doctor gave /)).toBeNull();

        const box = screen.getByRole('textbox', {
            name: new RegExp(`^${word('credential.expires')}`),
        });
        await userEvent.clear(box);
        await userEvent.type(box, '09/01/2032');

        expect(screen.getByText(/^The doctor gave .*2031/)).toBeVisible();
    });

    it('shows a refusal of the server and keeps the work', async () => {
        renderKit(<DoctorApplicationShow {...page({ credentials: [] })} />);
        await tick();
        await choose(new RegExp(`^${word('decide.approve')}`));
        await press(word('decide.save'));
        await confirm(word('decide.approve'));
        const options = post.mock.calls[0]?.[2] as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };
        options.onError({ form: 'This application is decided already.' });
        options.onFinish();

        expect(
            await screen.findByText('This application is decided already.'),
        ).toBeVisible();
        expect(screen.getAllByRole('checkbox')[0]).toBeChecked();
        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).toBeNull(),
        );
    });
});

describe('AD-11, limits', () => {
    it('gives the applicant who is staff too nothing to decide, and tells them so', () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    isOwnApplication: true,
                    reviewerName: null,
                    reviews: [],
                    actions: { ...page().actions, decide: null },
                })}
            />,
        );

        expect(screen.getByText(word('own.title'))).toBeInTheDocument();
        expect(screen.queryByRole('radio')).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(screen.queryByText(word('reviews.title'))).toBeNull();
        expect(screen.queryByText(word('facts.reviewer'))).toBeNull();
    });

    it('changes the days of a rejected application with a reason, and sends only the day that was typed', async () => {
        renderKit(
            <DoctorApplicationShow
                {...page({
                    status: 'rejected',
                    actions: { ...page().actions, decide: null },
                    retention: {
                        rejectedAt: '2026-12-01T06:00:00Z',
                        reapplyFrom: '2027-03-01T06:00:00Z',
                        eraseAfter: '2027-06-01T06:00:00Z',
                        latestEraseAfter: '2031-12-01T06:00:00Z',
                        notErasedYet: false,
                        changed: null,
                        save: {
                            url: '/admin/doctor-applications/d-1/retention',
                            stepUp: true,
                        },
                    },
                })}
            />,
        );
        await press(word('retention.edit'));
        const dialog = screen.getByRole('alertdialog');
        const [reapply] = within(dialog).getAllByPlaceholderText(/DD/i);
        await userEvent.type(reapply!, '15/01/2027');
        await userEvent.type(
            within(dialog).getByRole('textbox', { name: /reason/i }),
            'New documents came',
        );
        await confirm(word('retention.save'));

        expect(visit.mock.calls[0]?.[0]).toBe(
            '/admin/doctor-applications/d-1/retention',
        );
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            method: 'put',
            data: {
                reapply_allowed_from: '2027-01-15',
                reason: 'New documents came',
                version: 'W/"1"',
            },
        });
        expect(
            (visit.mock.calls[0]![1] as { data: Record<string, unknown> }).data,
        ).not.toHaveProperty('erase_after');
    });

    it.each([true, false])(
        'says that it cannot be erased yet only when the server says so: %s',
        (notErasedYet) => {
            renderKit(
                <DoctorApplicationShow
                    {...page({
                        status: 'rejected',
                        actions: { ...page().actions, decide: null },
                        retention: {
                            rejectedAt: '2026-12-01T06:00:00Z',
                            reapplyFrom: '2027-03-01T06:00:00Z',
                            eraseAfter: '2027-06-01T06:00:00Z',
                            latestEraseAfter: '2031-12-01T06:00:00Z',
                            notErasedYet,
                            changed: null,
                            save: { url: '/x', stepUp: true },
                        },
                    })}
                />,
            );

            expect(
                screen.queryAllByText(word('retention.not_erased_yet')),
            ).toHaveLength(notErasedYet ? 1 : 0);
        },
    );
});
