// The messages of the public contact page (plan-WP-15 decision 32): danger words that nobody has looked at above all, then whoever is
// shown in a video and does not want it, then what is due first. No words and no name here; what this reader may not open has no link.
import { Link } from '@inertiajs/react';
import { Siren } from 'lucide-react';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { useFresh } from '@/kit/support/use-fresh';
import { cn } from '@/lib/utils';
import type { ContactListPage, ContactRow } from '@/types/support-pages';
import { ContactStateBadge } from './parts';

const EVERY_MS = 60_000;

export default function ContactMessages({
    list,
    urgent,
    videos,
    topics,
}: ContactListPage) {
    const { t } = useI18n();
    const format = useFormat();
    // Only what stands on top: the list keeps its place while somebody reads in it.
    useFresh(['urgent', 'videos'], EVERY_MS);

    const columns: Column<ContactRow>[] = [
        {
            key: 'number',
            header: t('contact_desk.column.number'),
            priority: 1,
            cell: (row) => <MessageLink row={row} />,
        },
        {
            key: 'topic',
            header: t('contact_desk.column.topic'),
            priority: 2,
            cell: (row) => t(`contact_desk.topic.${row.topic}`),
        },
        {
            key: 'due',
            header: t('contact_desk.column.due'),
            priority: 3,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    {format.dateTime(row.dueAt)}
                    {row.isLate ? (
                        <Badge tone="danger">{t('contact_desk.late')}</Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'state',
            header: t('contact_desk.column.state'),
            priority: 4,
            cell: (row) => <ContactStateBadge state={row.state} />,
        },
        {
            key: 'handled_by',
            header: t('contact_desk.column.handled_by'),
            priority: 5,
            isEmpty: (row) => row.handledBy === null,
            cell: (row) => row.handledBy ?? t('contact_desk.nobody'),
        },
    ];
    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'state',
            label: t('contact_desk.filter.state'),
            options: [
                { value: 'open', label: t('contact_desk.filter.open') },
                { value: 'done', label: t('contact_desk.state.done') },
                { value: 'spam', label: t('contact_desk.state.spam') },
            ],
        },
        {
            kind: 'select',
            name: 'topic',
            label: t('contact_desk.filter.topic'),
            options: topics.map((value) => ({
                value,
                label: t(`contact_desk.topic.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'mine',
            label: t('contact_desk.filter.mine'),
            options: [{ value: '1', label: t('contact_desk.filter.mine_yes') }],
        },
    ];

    return (
        <AdminPage
            title={t('contact_desk.title')}
            description={t('contact_desk.description')}
            activeKey="contact"
        >
            <OnTop title={t('contact_desk.urgent')} rows={urgent} isDanger />
            <OnTop title={t('contact_desk.videos')} rows={videos} />
            <AdminCard>
                <DataTable
                    prop="list"
                    data={list}
                    columns={columns}
                    filters={filters}
                    caption={t('contact_desk.list')}
                    captionHidden
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('contact_desk.empty.title'),
                        message: t('contact_desk.empty.message'),
                    }}
                />
            </AdminCard>
        </AdminPage>
    );
}

function OnTop({
    title,
    rows,
    isDanger = false,
}: {
    title: string;
    rows: ContactRow[];
    isDanger?: boolean;
}) {
    const format = useFormat();

    if (rows.length === 0) {
        return null;
    }

    return (
        <section
            aria-label={title}
            className={cn(
                'flex flex-col gap-3 rounded-lg border-[1.5px] p-4',
                isDanger
                    ? 'border-border-danger bg-surface-danger-subtle'
                    : 'border-border-default bg-surface-card',
            )}
        >
            <h2
                className={cn(
                    'flex items-center gap-2 text-h2',
                    isDanger ? 'text-text-danger' : 'text-text-primary',
                )}
            >
                {isDanger ? (
                    <Siren aria-hidden className="size-6 shrink-0" />
                ) : null}
                {title}
            </h2>
            <ul className="flex flex-col">
                {rows.map((row) => (
                    <li
                        key={row.id}
                        className="flex flex-wrap items-center gap-x-4"
                    >
                        <MessageLink row={row} />
                        <span className="text-body text-text-primary">
                            {format.dateTime(row.createdAt)}
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function MessageLink({ row }: { row: ContactRow }) {
    const { t } = useI18n();

    return (
        <span className="flex min-w-0 flex-wrap items-center gap-2">
            {row.url === null ? (
                <span className="flex flex-col">
                    <span className="text-body-strong whitespace-nowrap text-text-primary">
                        {row.number}
                    </span>
                    <span className="text-small text-text-secondary">
                        {t('contact_desk.private')}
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
                    {t('contact_desk.danger')}
                </Badge>
            ) : null}
        </span>
    );
}
