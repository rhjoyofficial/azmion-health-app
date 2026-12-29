// The tabs of AD-12: each key of the contract with the file that draws it (plan-WP-11, 1K-b). A
// group fills its own file and never edits this one. The type makes a tab without a file, or a
// file without a tab, a compile error.
import type { ComponentType, ReactNode } from 'react';
import type { DoctorShowPageProps, DoctorTabKey } from '@/types/doctors-pages';
import CredentialsTab from './credentials';
import DutyTab from './duty';
import FeesTab from './fees';
import HistoryTab from './history';
import ProfileTab from './profile';
import ScheduleTab from './schedule';

/** What a tab gets: its own part of the page, and the page for the doctor's name and version. */
export type DoctorTabProps<K extends DoctorTabKey> = {
    data: NonNullable<DoctorShowPageProps[K]>;
    page: DoctorShowPageProps;
};

const registry: { [K in DoctorTabKey]: ComponentType<DoctorTabProps<K>> } = {
    profile: ProfileTab,
    credentials: CredentialsTab,
    fees: FeesTab,
    schedule: ScheduleTab,
    duty: DutyTab,
    history: HistoryTab,
};

/** The open tab, or nothing while the server sent no content for it. */
export function doctorTab<K extends DoctorTabKey>(
    key: K,
    page: DoctorShowPageProps,
): ReactNode {
    const Tab = registry[key] as ComponentType<DoctorTabProps<K>>;
    const data = page[key] as DoctorTabProps<K>['data'] | null;

    return data === null ? null : <Tab data={data} page={page} />;
}
