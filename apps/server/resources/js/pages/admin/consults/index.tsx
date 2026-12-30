// The consults of a day for the office (plan-WP-16, routes): how each call stands and how its line was. No frame of it is drawn, so it is
// built from the kit. No patient and no speciality stands here.
import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Badge } from '@/kit/display/badge';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { parseListState } from '@/kit/data/list-query';
import { dhakaDay } from '@/kit/doctors/shift-parts';
import { Alert } from '@/kit/feedback/alert';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { useNextPage } from '@/lib/next-page';
import type {
    OfficeConsultRow,
    OfficeConsultsPage,
} from '@/types/consults-office-pages';
import { ConsultState, QualityWord, useLength } from './parts';

const LIST = '/admin/consults';

export default function OfficeConsults({
    consults,
    waitingUrl,
}: OfficeConsultsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const length = useLength();
    const { url, props } = usePage();
    const nextPage = useNextPage();
    const [today] = useState(() => dhakaDay(new Date().toISOString()));
    const day = parseListState(url).filters.day ?? today;
    const problem = Object.values(props.errors ?? {}).find(Boolean);
    const columns: Column<OfficeConsultRow>[] = [
        {
            key: 'time',
            header: t('call_office.time'),
            priority: 1,
            // The table makes this cell the link of the row: as high as a finger.
            cell: (row) => (
                <span className="inline-flex min-h-touch items-center">
                    {row.startsAt === null
                        ? t('call_office.none')
                        : format.time(row.startsAt)}
                </span>
            ),
        },
        {
            key: 'number',
            header: t('call_office.number'),
            priority: 2,
            cell: (row) => row.number,
        },
        {
            key: 'doctor',
            header: t('call_office.doctor'),
            priority: 3,
            cell: (row) => row.doctorName ?? t('call_office.none'),
        },
        {
            key: 'state',
            header: t('call_office.state'),
            priority: 4,
            cell: (row) => (
                <span className="flex flex-wrap gap-2">
                    <ConsultState status={row.status} />
                    {row.waitsForOffice ? (
                        <Badge tone="warning">{t('call_office.waits')}</Badge>
                    ) : null}
                    {row.hasTried ? (
                        <Badge tone="warning">{t('call_office.tried')}</Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'together',
            header: t('call_office.together'),
            priority: 5,
            cell: (row) => length(row.togetherSeconds),
        },
        {
            key: 'breaks',
            header: t('call_office.breaks'),
            priority: 6,
            align: 'end',
            cell: (row) => format.number(row.breaks),
        },
        {
            key: 'quality',
            header: t('call_office.line'),
            priority: 7,
            cell: (row) => <QualityWord quality={row.quality} />,
        },
    ];

    return (
        <AdminPage
            title={t('call_office.title')}
            description={t('call_office.description')}
            activeKey="consults"
        >
            {problem === undefined ? null : (
                <Alert tone="danger" title={problem} announce />
            )}
            {waitingUrl === null ? null : (
                <Link
                    href={waitingUrl}
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('call_office.waiting.title')}
                </Link>
            )}
            <AdminCard>
                <FormField
                    label={t('call_office.day')}
                    className="max-w-64 min-w-0 max-sm:max-w-full"
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            key={day}
                            defaultValue={day}
                            today={today}
                            onValueChange={({ value }) => {
                                if (value !== null && value !== day) {
                                    router.get(
                                        LIST,
                                        { filter: { day: value } },
                                        nextPage({ preserveState: true }),
                                    );
                                }
                            }}
                        />
                    )}
                </FormField>
            </AdminCard>
            <DataTable
                prop="consults"
                data={consults}
                columns={columns}
                caption={t('call_office.title')}
                captionHidden
                getRowId={(row) => row.url}
                rowHref={(row) => row.url}
                empty={{
                    title: t('call_office.empty'),
                    message: t('call_office.empty_hint'),
                }}
            />
        </AdminPage>
    );
}
