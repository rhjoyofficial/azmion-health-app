// AD-17, the conversations (plan-WP-15 decisions 21 and 22): who waits longest comes first, and danger words that nobody has looked at
// stand above everything. No word of a conversation is on this page: each opening is written down.
import { Link } from '@inertiajs/react';
import { Siren } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { useFresh } from '@/kit/support/use-fresh';
import type { SupportInboxPage, SupportThreadRow } from '@/types/support-pages';
import { ThreadState } from './parts';

const EVERY_MS = 60_000;

export default function SupportInbox({
    list,
    urgent,
    wakesNobody,
    phonesUrl,
}: SupportInboxPage) {
    const { t } = useI18n();
    const format = useFormat();
    // Only the danger words: the list keeps its place while somebody reads in it.
    useFresh(['urgent', 'wakesNobody'], EVERY_MS);

    const columns: Column<SupportThreadRow>[] = [
        {
            key: 'name',
            header: t('support_office.column.name'),
            priority: 1,
            cell: (row) => <ThreadLink row={row} />,
        },
        {
            key: 'kind',
            header: t('support_office.column.kind'),
            priority: 3,
            cell: (row) => (
                <span className="flex flex-col">
                    {t(`support_office.kind.${row.kind}`)}
                    {row.callAt === null ? null : (
                        <span className="text-small text-text-secondary">
                            {format.dateTime(row.callAt)}
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'last',
            header: t('support_office.column.last'),
            priority: 2,
            cell: (row) => format.dateTime(row.lastAt),
        },
        {
            key: 'state',
            header: t('support_office.column.state'),
            priority: 4,
            cell: (row) => <ThreadState state={row.state} />,
        },
        {
            key: 'handled_by',
            header: t('support_office.column.handled_by'),
            priority: 5,
            isEmpty: (row) => row.handledBy === null,
            cell: (row) => row.handledBy ?? t('support_office.nobody'),
        },
    ];
    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'state',
            label: t('support_office.filter.state'),
            options: (['waiting', 'answered', 'closed'] as const).map(
                (value) => ({
                    value,
                    label: t(`support_office.state.${value}`),
                }),
            ),
        },
        {
            kind: 'select',
            name: 'kind',
            label: t('support_office.filter.kind'),
            options: (['chat', 'call_back'] as const).map((value) => ({
                value,
                label: t(`support_office.kind.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'mine',
            label: t('support_office.filter.mine'),
            options: [
                { value: '1', label: t('support_office.filter.mine_yes') },
            ],
        },
    ];

    return (
        <AdminPage
            title={t('support_office.title')}
            description={t('support_office.description')}
            activeKey="support"
        >
            {wakesNobody ? (
                <Alert
                    tone="danger"
                    title={t('support_office.nobody_woken.title')}
                >
                    <p>{t('support_office.nobody_woken.body')}</p>
                    {phonesUrl === null ? null : (
                        <Button asChild variant="secondary" className="mt-3">
                            <Link href={phonesUrl}>
                                {t('support_office.nobody_woken.open')}
                            </Link>
                        </Button>
                    )}
                </Alert>
            ) : null}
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
                        {t('support_office.urgent.title')}
                    </h2>
                    <ul className="flex flex-col">
                        {urgent.map((row) => (
                            <li
                                key={row.id}
                                className="flex flex-wrap items-center gap-x-4"
                            >
                                <ThreadLink row={row} />
                                <span className="text-body text-text-primary">
                                    {format.dateTime(row.lastAt)}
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
                    caption={t('support_office.list')}
                    captionHidden
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('support_office.empty.title'),
                        message: t('support_office.empty.message'),
                    }}
                />
            </AdminCard>
        </AdminPage>
    );
}

function ThreadLink({ row }: { row: SupportThreadRow }) {
    const { t } = useI18n();

    return (
        <span className="flex min-w-0 flex-wrap items-center gap-2">
            {row.url === null ? (
                <span className="flex flex-col">
                    <span className="text-body-strong break-words">
                        {row.name ?? t('support_office.nameless')}
                    </span>
                    <span className="text-small text-text-secondary">
                        {t('support_office.colleague_does')}
                    </span>
                </span>
            ) : (
                <Link
                    href={row.url}
                    className="inline-flex min-h-touch items-center text-body-strong break-words text-text-link underline-offset-4 hover:underline"
                >
                    {row.name ?? t('support_office.nameless')}
                </Link>
            )}
            {row.isUrgent ? (
                <Badge tone="danger" icon={Siren}>
                    {t('support_office.urgent.badge')}
                </Badge>
            ) : null}
        </span>
    );
}
