// AD-19, the complaints for our own people (plan-WP-15 decisions 27, 30 and 31): what is due first stands on top, danger words that nobody
// has looked at above everything. No word and no name of a person is on this page; what somebody may not read has no link.
import { Link } from '@inertiajs/react';
import { Download, Siren } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { dhakaDay } from '@/kit/doctors/shift-parts';
import { Icon } from '@/kit/icons/icon';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useFresh } from '@/kit/support/use-fresh';
import type { ComplaintRow, ComplaintsPage } from '@/types/complaint-pages';
import { DeskPage, DeskState } from './parts';
import type { DeskFrame } from './parts';

const EVERY_MS = 60_000;

export function DeskComplaints({
    frame,
    page: { list, urgent, fileUrl },
}: {
    frame: DeskFrame;
    page: ComplaintsPage;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [year] = useState(() =>
        dhakaDay(new Date().toISOString()).slice(0, 4),
    );
    // Only the danger words: the list keeps its place while somebody reads in it.
    useFresh(['urgent'], EVERY_MS);

    const columns: Column<ComplaintRow>[] = [
        {
            key: 'number',
            header: t('complaints_desk.column.number'),
            priority: 1,
            cell: (row) => <CaseLink row={row} />,
        },
        {
            key: 'topic',
            header: t('complaints_desk.column.topic'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    {t(`complaints_desk.topic.${row.topic}`)}
                    {row.isClinical ? (
                        <Badge tone="info">
                            {t('complaints_desk.clinical')}
                        </Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'due',
            header: t('complaints_desk.column.due'),
            priority: 3,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    {format.date(row.dueAt)}
                    {row.isLate ? (
                        <Badge tone="danger">{t('complaints_desk.late')}</Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'state',
            header: t('complaints_desk.column.state'),
            priority: 4,
            cell: (row) => <DeskState state={row.state} />,
        },
        {
            key: 'handled_by',
            header: t('complaints_desk.column.handled_by'),
            priority: 5,
            isEmpty: (row) => row.handledBy === null,
            cell: (row) => row.handledBy ?? t('complaints_desk.nobody'),
        },
    ];
    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'state',
            label: t('complaints_desk.filter.state'),
            options: (['open', 'answered', 'closed'] as const).map((value) => ({
                value,
                label: t(`complaints_desk.filter.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'mine',
            label: t('complaints_desk.filter.mine'),
            options: [
                { value: '1', label: t('complaints_desk.filter.mine_yes') },
            ],
        },
        {
            kind: 'select',
            name: 'late',
            label: t('complaints_desk.filter.late'),
            options: [
                { value: '1', label: t('complaints_desk.filter.late_yes') },
            ],
        },
    ];

    return (
        <DeskPage
            frame={frame}
            title={t('complaints_desk.title')}
            description={t('complaints_desk.description')}
            actions={
                fileUrl === null ? undefined : (
                    <Button asChild variant="secondary">
                        <a href={`${fileUrl}?year=${year}`} download>
                            <Icon icon={Download} size="sm" />
                            {t('complaints_desk.file', { year })}
                        </a>
                    </Button>
                )
            }
        >
            {urgent.length === 0 ? null : (
                <section
                    aria-labelledby="urgent"
                    className="flex flex-col gap-3 rounded-lg border-[1.5px] border-border-danger bg-surface-danger-subtle p-4"
                >
                    <h2
                        id="urgent"
                        className="flex items-center gap-2 text-h2 text-text-danger"
                    >
                        <Siren aria-hidden className="size-6 shrink-0" />
                        {t('complaints_desk.urgent.title')}
                    </h2>
                    <ul className="flex flex-col">
                        {urgent.map((row) => (
                            <li
                                key={row.id}
                                className="flex flex-wrap items-center gap-x-4"
                            >
                                <CaseLink row={row} />
                                <span className="text-body text-text-primary">
                                    {format.dateTime(row.createdAt)}
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            <AdminCard>
                <DataTable
                    prop="list"
                    data={list}
                    columns={columns}
                    filters={filters}
                    caption={t('complaints_desk.list')}
                    captionHidden
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('complaints_desk.empty.title'),
                        message: t('complaints_desk.empty.message'),
                    }}
                />
            </AdminCard>
        </DeskPage>
    );
}

function CaseLink({ row }: { row: ComplaintRow }) {
    const { t } = useI18n();

    return (
        <span className="flex min-w-0 flex-wrap items-center gap-2">
            {row.url === null ? (
                <span className="flex flex-col">
                    <span className="text-body-strong whitespace-nowrap text-text-primary">
                        {row.number}
                    </span>
                    <span className="text-small text-text-secondary">
                        {t('complaints_desk.no_words')}
                    </span>
                </span>
            ) : (
                <Link
                    href={row.url}
                    className="inline-flex min-h-touch items-center text-body-strong whitespace-nowrap text-text-link underline-offset-4 hover:underline"
                >
                    {row.number}
                </Link>
            )}
            {row.isUrgent ? (
                <Badge tone="danger" icon={Siren}>
                    {t('complaints_desk.danger')}
                </Badge>
            ) : null}
        </span>
    );
}
