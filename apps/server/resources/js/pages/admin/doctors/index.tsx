// AD-12 list of doctors (plan-WP-11 routes, 1K-b; the lead's file). Approved, suspended and left
// doctors with the marks of their state. Applications that were never approved are on AD-10. Any
// one of seven keys opens the list; the server sends the same row to each of them, so nothing of a
// document, a phone number or a fee is here. Who may reset a PIN also finds one login by its number. Filters go through the URL and hold nothing personal.
import { Link } from '@inertiajs/react';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { DoctorRow, DoctorsIndexPageProps } from '@/types/doctors-pages';
import { FindByPhone } from './cards/find-by-phone';
import { DoctorMarks, STATUS_TONE } from './marks';

export default function DoctorsIndex({
    doctors,
    specialities,
    findByPhone,
}: DoctorsIndexPageProps) {
    const { t, locale } = useI18n();
    const format = useFormat();

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'status',
            label: t('doctors_common.filter.status'),
            options: (['approved', 'suspended', 'left'] as const).map(
                (status) => ({
                    value: status,
                    label: t(`doctors_common.status.${status}`),
                }),
            ),
        },
        {
            kind: 'select',
            name: 'speciality',
            label: t('doctors_common.filter.speciality'),
            options: specialities.map((speciality) => ({
                value: speciality.id,
                label: speciality.name[locale],
            })),
        },
        {
            kind: 'select',
            name: 'bookable',
            label: t('doctors_common.filter.bookable'),
            options: [
                { value: '1', label: t('doctors_common.filter.bookable.yes') },
                { value: '0', label: t('doctors_common.filter.bookable.no') },
            ],
        },
        {
            kind: 'select',
            name: 'expiring',
            label: t('doctors_common.filter.expiring'),
            options: [
                { value: '1', label: t('doctors_common.filter.expiring.yes') },
            ],
        },
    ];

    const columns: Column<DoctorRow>[] = [
        {
            key: 'doctor',
            header: t('doctors_common.column.doctor'),
            priority: 1,
            cell: (row) => (
                <div className="flex min-w-0 flex-col gap-1">
                    <span className="flex flex-wrap items-center gap-2">
                        <Link
                            href={row.showUrl}
                            className="min-w-0 text-body-strong break-words text-text-link underline-offset-4 hover:underline"
                        >
                            {[row.title, row.name].filter(Boolean).join(' ')}
                        </Link>
                        {row.isSample ? (
                            <Badge tone="sample">
                                {t('common.badge.sample')}
                            </Badge>
                        ) : null}
                    </span>
                    <DoctorMarks doctor={row} />
                </div>
            ),
        },
        {
            key: 'bmdc',
            header: t('doctors_common.column.bmdc'),
            cell: (row) => <span className="text-mono">{row.bmdcNumber}</span>,
        },
        {
            key: 'specialities',
            header: t('doctors_common.column.specialities'),
            cell: (row) =>
                row.specialities.map((name) => name[locale]).join(', '),
        },
        {
            key: 'status',
            header: t('doctors_common.column.status'),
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
            key: 'valid_until',
            header: t('doctors_common.column.valid_until'),
            cell: (row) =>
                row.credentialsValidUntil === null ? (
                    <span className="text-text-secondary">
                        {t('doctors_common.valid_until.none')}
                    </span>
                ) : (
                    <span className="whitespace-nowrap">
                        {format.date(row.credentialsValidUntil)}
                    </span>
                ),
        },
    ];

    return (
        <AdminPage
            title={t('doctors_common.list.title')}
            description={t('doctors_common.list.description')}
            actions={
                findByPhone === null ? null : <FindByPhone find={findByPhone} />
            }
        >
            <DataTable
                prop="doctors"
                data={doctors}
                columns={columns}
                filters={filters}
                caption={t('doctors_common.list.caption')}
                captionHidden
                getRowId={(row) => row.showUrl}
                empty={{
                    title: t('doctors_common.list.empty.title'),
                    message: t('doctors_common.list.empty.message'),
                }}
            />
        </AdminPage>
    );
}
