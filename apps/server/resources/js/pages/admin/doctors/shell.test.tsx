// AD-12, the shell (plan-WP-11 1K-b): the list, the facts of one doctor, the tabs the server names
// and nothing else, a tab as an address, and the registry that has a file for every tab. What the
// tabs show is tested by the group that writes them.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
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
    DoctorRow,
    DoctorShowPageProps,
    DoctorTabKey,
    DoctorsIndexPageProps,
} from '@/types/doctors-pages';
import DoctorsIndex from './index';
import DoctorShow from './show';
import { doctorTab } from './tabs/registry';

const ALL: DoctorTabKey[] = [
    'profile',
    'credentials',
    'fees',
    'schedule',
    'duty',
    'history',
];

const row: DoctorRow = {
    name: 'Karim Uddin',
    title: 'Dr.',
    bmdcNumber: 'A-12345',
    specialities: [{ bn: 'সাধারণ চিকিৎসা', en: 'General practice' }],
    status: 'approved',
    isHidden: true,
    isBookable: false,
    credentialsValidUntil: '2030-12-31',
    hasRenewalWaiting: true,
    isDocumentMissing: true,
    isSample: true,
    showUrl: '/admin/doctors/d-1',
};

const list: DoctorsIndexPageProps = {
    doctors: pageOf([row]) as DoctorsIndexPageProps['doctors'],
    filters: { status: null, speciality: null, bookable: null, expiring: null },
    specialities: [{ id: 's-1', name: row.specialities[0] }],
    findByPhone: null,
};

function page(
    keys: DoctorTabKey[],
    over: Partial<DoctorShowPageProps> = {},
): DoctorShowPageProps {
    return {
        version: 'W/"1"',
        doctor: {
            name: 'Karim Uddin',
            title: 'Dr.',
            bmdcNumber: 'A-12345',
            status: 'approved',
            isHidden: false,
            isBookable: true,
            credentialsValidUntil: '2030-12-31',
            approvedAt: '2027-01-15T06:00:00Z',
            approvedBy: 'Sample Lead',
            isSample: false,
        },
        tabs: keys.map((key) => ({
            key,
            url: `/admin/doctors/d-1?tab=${key}`,
        })),
        tab: keys[0] ?? null,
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

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctors/d-1', {
        permissions: ['doctors.applications.decide'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-12, %s',
    (_name, look) => {
        it('lists a doctor with every mark and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<DoctorsIndex {...list} />, {
                locale: look.locale,
            });
            const word = (key: string) =>
                w(look.locale, `doctors_common.${key}`);

            expect(
                screen.getAllByRole('link', { name: 'Dr. Karim Uddin' })[0],
            ).toHaveAttribute('href', '/admin/doctors/d-1');
            for (const key of [
                'mark.hidden',
                'mark.not_bookable',
                'mark.renewal_waiting',
                'mark.document_missing',
                'status.approved',
            ]) {
                expect(screen.getAllByText(word(key)).length).toBeGreaterThan(
                    0,
                );
            }
            await expectNoAxeViolations(container);
        });

        it('shows the facts and exactly the tabs the server names', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <DoctorShow {...page(['schedule', 'duty', 'history'])} />,
                { locale: look.locale },
            );

            expect(
                screen
                    .getAllByRole('tab')
                    .map((tab) => tab.textContent?.trim()),
            ).toEqual(
                ['schedule', 'duty', 'history'].map((key) =>
                    w(look.locale, `doctors_common.tab.${key}`),
                ),
            );
            expect(screen.getByText('A-12345')).toBeInTheDocument();
            expect(
                screen.getByText(
                    w(look.locale, 'doctors_common.show.approved.by', {
                        date: '15/01/2027',
                        name: 'Sample Lead',
                    }),
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

it('opens another tab at its own address and stays where it is for the open one', async () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
    renderKit(<DoctorShow {...page(ALL)} />, { locale: 'en' });
    const tabs = within(screen.getByRole('tablist'));

    await userEvent.click(tabs.getByRole('tab', { name: 'Profile' }));
    expect(visit).not.toHaveBeenCalled();
    await userEvent.click(tabs.getByRole('tab', { name: 'History' }));
    expect(visit).toHaveBeenCalledTimes(1);
    expect(visit.mock.calls[0][0]).toBe('/admin/doctors/d-1?tab=history');
});

it('shows an applicant with the status alone: no mark of booking, only the tab the server names', () => {
    const { doctor } = page([]);
    renderKit(
        <DoctorShow
            {...page(['fees'], {
                doctor: {
                    ...doctor,
                    status: 'draft',
                    isBookable: false,
                    credentialsValidUntil: null,
                    approvedAt: null,
                    approvedBy: null,
                },
            })}
        />,
        { locale: 'en' },
    );

    expect(
        screen.getByText(w('en', 'doctors_common.status.draft')),
    ).toBeInTheDocument();
    expect(
        screen.queryByText(w('en', 'doctors_common.mark.not_bookable')),
    ).toBeNull();
    expect(screen.getAllByRole('tab')).toHaveLength(1);
});

it('says so when no tab is open to the reader', () => {
    renderKit(<DoctorShow {...page([])} />, { locale: 'en' });

    expect(screen.queryByRole('tab')).toBeNull();
    expect(
        screen.getByText(w('en', 'doctors_common.show.tabs.none')),
    ).toBeInTheDocument();
});

it('has a file for every tab, drawn only when the server sent its content', () => {
    for (const key of ALL) {
        expect(doctorTab(key, page(ALL))).toBeNull();
        expect(
            doctorTab(
                key,
                page(ALL, { [key]: {} } as Partial<DoctorShowPageProps>),
            ),
        ).not.toBeNull();
    }
});
