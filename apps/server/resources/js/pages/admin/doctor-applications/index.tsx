// AD-10 what waits for a reviewer (plan-WP-11 decisions 17, 20, 47; group B; no Figma frame yet, built from the kit):
// applications, new documents, profile changes, and doctors with a document missing. Each tab is an address and the server
// sends the list of the open one alone. A name opens the page where the work is done; nothing is decided here.
import { Link, router } from '@inertiajs/react';
import { useRef } from 'react';
import type { ReactNode } from 'react';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import type { Paginated } from '@/kit/data/list-query';
import { Badge } from '@/kit/display/badge';
import { Tabs } from '@/kit/forms/tabs';
import { todayInDhaka } from '@/kit/forms/calendar';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type {
    ApplicationRow,
    DocumentMissingRow,
    DoctorApplicationsPageProps,
    ProfileChangeRow,
    RenewalRow,
    SentApplicationStatus,
} from '@/types/doctors-pages';
import { STATUS_TONE, isWaiting } from '../doctors/marks';

type TabKey = DoctorApplicationsPageProps['tab'];

const STATUSES: SentApplicationStatus[] = [
    'applied',
    'under_review',
    'changes_requested',
    'rejected',
    'approved',
    'suspended',
    'left',
];
const WAITING_DAYS = [3, 7, 14, 30];

/** The day that lies `days` back in Dhaka, YYYY-MM-DD. */
function daysAgo(days: number): string {
    const day = new Date(`${todayInDhaka()}T00:00:00Z`);
    day.setUTCDate(day.getUTCDate() - days);

    return day.toISOString().slice(0, 10);
}

export default function DoctorApplicationsIndex(
    props: DoctorApplicationsPageProps,
) {
    const { tab, tabs } = props;
    const { t } = useI18n();
    // The tab list reports one click twice until the new page is there: one visit only.
    const opening = useRef<TabKey | null>(null);

    return (
        <AdminPage
            title={t('doctors_admin.applications.title')}
            description={t('doctors_admin.applications.description')}
        >
            <Tabs<TabKey>
                label={t('doctors_admin.applications.tabs')}
                value={tab}
                onChange={(key) => {
                    const next = tabs.find((item) => item.key === key);

                    if (!next || key === tab || opening.current === key) {
                        return;
                    }

                    opening.current = key;
                    router.visit(next.url, {
                        preserveScroll: true,
                        onFinish: () => {
                            opening.current = null;
                        },
                    });
                }}
                tabs={tabs.map((item) => ({
                    value: item.key,
                    label: t(`doctors_admin.tab.${item.key}`),
                    count: item.count,
                    content:
                        item.key === tab ? <OpenList page={props} /> : null,
                }))}
            />
        </AdminPage>
    );
}

function OpenList({ page }: { page: DoctorApplicationsPageProps }) {
    if (page.applications !== null) {
        return <Applications page={page} rows={page.applications} />;
    }
    if (page.renewals !== null) {
        return <Renewals rows={page.renewals} />;
    }
    if (page.profileChanges !== null) {
        return <ProfileChanges rows={page.profileChanges} />;
    }

    return page.documentsMissing === null ? null : (
        <DocumentsMissing rows={page.documentsMissing} />
    );
}

function RowLink({ href, children }: { href: string; children: ReactNode }) {
    return (
        <Link
            href={href}
            className="text-body-strong text-text-link underline-offset-4 hover:underline"
        >
            {children}
        </Link>
    );
}

function Applications({
    page,
    rows,
}: {
    page: DoctorApplicationsPageProps;
    rows: Paginated<ApplicationRow>;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const since = page.filters.waitingSince;
    const days = WAITING_DAYS.map((count) => ({
        value: daysAgo(count),
        label: t('doctors_admin.filter.waiting.days', {
            days: format.number(count),
        }),
    }));

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'status',
            label: t('doctors_admin.filter.status'),
            options: STATUSES.map((status) => ({
                value: status,
                label: t(`doctors_common.status.${status}`),
            })),
        },
        {
            kind: 'select',
            name: 'speciality',
            label: t('doctors_admin.filter.speciality'),
            options: page.specialities.map((speciality) => ({
                value: speciality.id,
                label: speciality.name[locale],
            })),
        },
        {
            kind: 'select',
            name: 'waitingSince',
            label: t('doctors_admin.filter.waiting'),
            // An address from another day keeps its day in the list, else the box would show nothing chosen.
            options:
                since === null || days.some((day) => day.value === since)
                    ? days
                    : [
                          {
                              value: since,
                              label: t('doctors_admin.filter.waiting.since', {
                                  date: format.date(since),
                              }),
                          },
                          ...days,
                      ],
        },
        {
            kind: 'select',
            name: 'numberClash',
            label: t('doctors_admin.filter.clash'),
            options: [
                { value: '1', label: t('doctors_admin.filter.clash.yes') },
                { value: '0', label: t('doctors_admin.filter.clash.no') },
            ],
        },
    ];
    const columns: Column<ApplicationRow>[] = [
        {
            key: 'applicant',
            header: t('doctors_admin.column.applicant'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    <RowLink href={row.showUrl}>{row.name}</RowLink>
                    {row.hasNumberClash ? (
                        <Badge tone="danger">{t('doctors_admin.clash')}</Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('doctors_admin.column.status'),
            priority: 2,
            cell: (row) => (
                <Badge
                    tone={STATUS_TONE[row.status]}
                    className="whitespace-nowrap"
                >
                    {t(`doctors_common.status.${row.status}`)}
                </Badge>
            ),
        },
        {
            key: 'specialities',
            header: t('doctors_admin.column.specialities'),
            cell: (row) =>
                row.specialities.map((name) => name[locale]).join(', '),
        },
        {
            key: 'sent',
            header: t('doctors_admin.column.sent'),
            priority: 3,
            cell: (row) =>
                row.submittedAt === null ? null : (
                    <span className="whitespace-nowrap">
                        {format.date(row.submittedAt)}
                    </span>
                ),
        },
        {
            key: 'reviewer',
            header: t('doctors_admin.column.reviewer'),
            priority: 4,
            cell: (row) =>
                row.reviewerName ??
                (isWaiting(row.status) ? (
                    <span className="text-text-secondary">
                        {t('doctors_admin.reviewer.none')}
                    </span>
                ) : null),
        },
    ];

    return (
        <DataTable
            prop="applications"
            data={rows}
            columns={columns}
            filters={filters}
            caption={t('doctors_admin.tab.applications')}
            captionHidden
            getRowId={(row) => row.showUrl}
            empty={{
                title: t('doctors_admin.empty.applications.title'),
                message: t('doctors_admin.empty.applications.message'),
            }}
        />
    );
}

function Renewals({ rows }: { rows: Paginated<RenewalRow> }) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const columns: Column<RenewalRow>[] = [
        {
            key: 'doctor',
            header: t('doctors_admin.column.doctor'),
            priority: 1,
            cell: (row) => (
                <RowLink href={row.showUrl}>{row.doctorName}</RowLink>
            ),
        },
        {
            key: 'document',
            header: t('doctors_admin.column.document'),
            priority: 2,
            cell: (row) => row.typeName[locale],
        },
        {
            key: 'uploaded',
            header: t('doctors_admin.column.uploaded'),
            priority: 4,
            cell: (row) => (
                <span className="whitespace-nowrap">
                    {format.date(row.uploadedAt)}
                </span>
            ),
        },
        {
            key: 'valid_until',
            header: t('doctors_admin.column.valid_until'),
            cell: (row) =>
                row.currentExpiresOn === null ? (
                    <span className="text-text-secondary">
                        {t('doctors_admin.valid_until.none')}
                    </span>
                ) : (
                    <span className="whitespace-nowrap">
                        {format.date(row.currentExpiresOn)}
                    </span>
                ),
        },
        {
            key: 'times_lost',
            header: t('doctors_admin.column.times_lost'),
            priority: 3,
            cell: (row) =>
                row.daysUntilTimesLost === null ? null : (
                    <span
                        className={
                            row.daysUntilTimesLost <= 0
                                ? 'text-text-danger'
                                : undefined
                        }
                    >
                        {row.daysUntilTimesLost <= 0
                            ? t('doctors_admin.times_lost.begun')
                            : t('doctors_admin.times_lost.soon', {
                                  count: row.daysUntilTimesLost,
                              })}
                    </span>
                ),
        },
    ];

    return (
        <DataTable
            prop="renewals"
            data={rows}
            columns={columns}
            caption={t('doctors_admin.tab.renewals')}
            captionHidden
            getRowId={(row) =>
                `${row.showUrl} ${row.typeName.en} ${row.uploadedAt}`
            }
            empty={{
                title: t('doctors_admin.empty.renewals.title'),
                message: t('doctors_admin.empty.renewals.message'),
            }}
        />
    );
}

function ProfileChanges({ rows }: { rows: Paginated<ProfileChangeRow> }) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<ProfileChangeRow>[] = [
        {
            key: 'doctor',
            header: t('doctors_admin.column.doctor'),
            priority: 1,
            cell: (row) => (
                <RowLink href={row.showUrl}>{row.doctorName}</RowLink>
            ),
        },
        {
            key: 'changes',
            header: t('doctors_admin.column.changes'),
            priority: 2,
            cell: (row) =>
                row.changes
                    .map((change) => t(`doctors_admin.change.${change}`))
                    .join(', '),
        },
        {
            key: 'sent',
            header: t('doctors_admin.column.sent'),
            priority: 3,
            cell: (row) => (
                <span className="whitespace-nowrap">
                    {format.date(row.submittedAt)}
                </span>
            ),
        },
    ];

    return (
        <DataTable
            prop="profileChanges"
            data={rows}
            columns={columns}
            caption={t('doctors_admin.tab.profile_changes')}
            captionHidden
            getRowId={(row) => row.showUrl}
            empty={{
                title: t('doctors_admin.empty.profile_changes.title'),
                message: t('doctors_admin.empty.profile_changes.message'),
            }}
        />
    );
}

function DocumentsMissing({ rows }: { rows: Paginated<DocumentMissingRow> }) {
    const { t, locale } = useI18n();
    const columns: Column<DocumentMissingRow>[] = [
        {
            key: 'doctor',
            header: t('doctors_admin.column.doctor'),
            priority: 1,
            cell: (row) => (
                <RowLink href={row.showUrl}>{row.doctorName}</RowLink>
            ),
        },
        {
            key: 'missing',
            header: t('doctors_admin.column.missing'),
            priority: 2,
            cell: (row) => row.missing.map((name) => name[locale]).join(', '),
        },
    ];

    return (
        <DataTable
            prop="documentsMissing"
            data={rows}
            columns={columns}
            caption={t('doctors_admin.tab.documents_missing')}
            captionHidden
            getRowId={(row) => row.showUrl}
            empty={{
                title: t('doctors_admin.empty.documents_missing.title'),
                message: t('doctors_admin.empty.documents_missing.message'),
            }}
        />
    );
}
