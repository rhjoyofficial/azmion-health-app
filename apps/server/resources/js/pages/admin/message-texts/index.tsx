// AD-37, the texts of our messages (plan-WP-15 decision 19): one row for a message and the way it goes, with what is sent now and
// whether a draft waits for an admin. No search box: a word somebody searches for would stand in the address.
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type { MessageTextRow, MessageTextsPage } from './types';

const CHANNELS = ['in_app', 'sms', 'email', 'push'] as const;

export default function MessageTexts({ rows, areaKeys }: MessageTextsPage) {
    const { t, locale } = useI18n();

    const columns: Column<MessageTextRow>[] = [
        {
            key: 'message',
            header: t('message_texts.list.message'),
            priority: 1,
            cell: (row) => (
                <span className="flex min-w-0 flex-col">
                    <span>{row.name}</span>
                    <span className="text-small break-all text-text-secondary">
                        {row.key}
                    </span>
                </span>
            ),
        },
        {
            key: 'channel',
            header: t('message_texts.list.channel'),
            priority: 2,
            cell: (row) => t(`message_texts.channel.${row.channel}`),
        },
        {
            key: 'words',
            header: t('message_texts.list.words'),
            cell: (row) => (
                <span className="line-clamp-2 break-words">
                    {row.words[locale]}
                </span>
            ),
        },
        {
            key: 'parts',
            header: t('message_texts.list.parts'),
            priority: 4,
            isEmpty: (row) => row.parts.bn === null || row.parts.en === null,
            cell: (row) =>
                row.parts.bn === null || row.parts.en === null
                    ? t('admin_common.none')
                    : t('message_texts.list.parts_value', {
                          bn: row.parts.bn,
                          en: row.parts.en,
                      }),
        },
        {
            key: 'state',
            header: t('message_texts.list.state'),
            priority: 3,
            cell: (row) =>
                row.waiting.length === 0 ? (
                    <Badge tone="success">
                        {t('message_texts.waiting.none')}
                    </Badge>
                ) : (
                    <span className="flex flex-wrap gap-1">
                        {row.waiting.map((language) => (
                            <Badge key={language} tone="warning">
                                {t(`message_texts.waiting.${language}`)}
                            </Badge>
                        ))}
                    </span>
                ),
        },
    ];

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'area',
            label: t('message_texts.filter.area'),
            options: areaKeys.map((area) => ({
                value: area,
                label: t(`message_texts.area.${area}`),
            })),
        },
        {
            kind: 'select',
            name: 'channel',
            label: t('message_texts.filter.channel'),
            options: CHANNELS.map((channel) => ({
                value: channel,
                label: t(`message_texts.channel.${channel}`),
            })),
        },
        {
            kind: 'select',
            name: 'waiting',
            label: t('message_texts.filter.waiting'),
            options: [{ value: 'yes', label: t('message_texts.waiting.yes') }],
        },
    ];

    return (
        <AdminPage
            title={t('message_texts.title')}
            description={t('message_texts.description')}
        >
            <AdminCard>
                <DataTable
                    prop="rows"
                    data={rows}
                    columns={columns}
                    filters={filters}
                    caption={t('message_texts.list.caption')}
                    captionHidden
                    getRowId={(row) => row.id}
                    rowHref={(row) => `/admin/message-texts/${row.id}`}
                    empty={{
                        title: t('message_texts.list.empty.title'),
                        message: t('message_texts.list.empty.message'),
                    }}
                />
            </AdminCard>
        </AdminPage>
    );
}
