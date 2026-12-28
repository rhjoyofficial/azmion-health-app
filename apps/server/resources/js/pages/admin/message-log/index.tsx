// The message log of the office (plan-WP-15 decision 18): which SMS or mail went when, to which masked number, and what became of
// it. The words of a message are not here. A whole number is searched for by POST and stands in no address: the list of the answer
// carries only the id of the search, which ends after a few minutes.
import { Link, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { PhoneInput } from '@/kit/forms/phone-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { MessageLogPage, MessageLogRow } from './types';

const tones: Record<string, BadgeTone> = {
    sent: 'success',
    delivered: 'success',
    failed: 'danger',
    unknown: 'warning',
    skipped: 'warning',
};

const BEFORE = 'after_unknown_';

/** The id of the search in the address; empty: the whole list. */
const searchIn = (url: string) =>
    new URLSearchParams(url.split('?')[1]).get('search') ?? '';

/** Why a message did not go. A service has words of its own; those are shown as it wrote them. */
function reasonWords(t: Translate, reason: string, known: string[]): string {
    const own = reason.startsWith(BEFORE)
        ? reason.slice(BEFORE.length)
        : reason;
    const words = known.includes(own)
        ? t(`message_texts.log.reason.${own}`)
        : t('message_texts.log.reason.other', { code: own });

    return own === reason
        ? words
        : t('message_texts.log.reason.after_unknown', { why: words });
}

export default function MessageLog({
    rows,
    searchedFor,
    isSearchOver,
    statuses,
    templates,
    reasons,
    searchUrl,
    allUrl,
}: MessageLogPage) {
    const { t } = useI18n();
    const { url } = usePage();
    const format = useFormat();

    const columns: Column<MessageLogRow>[] = [
        {
            key: 'message',
            header: t('message_texts.log.column.message'),
            priority: 1,
            cell: (row) => (
                <span className="flex min-w-0 flex-col">
                    <span className="break-words">{row.name}</span>
                    <span className="text-small text-text-secondary">
                        {t(`message_texts.channel.${row.channel}`)}
                    </span>
                </span>
            ),
        },
        {
            key: 'when',
            header: t('message_texts.log.column.when'),
            priority: 2,
            cell: (row) => format.dateTime(row.at),
        },
        {
            key: 'to',
            header: t('message_texts.log.column.to'),
            priority: 3,
            ownLine: true,
            cell: (row) =>
                row.to === null ? (
                    <span className="text-text-secondary">
                        {t(
                            row.is_receiver_erased
                                ? 'message_texts.log.to_erased'
                                : 'message_texts.log.to_none',
                        )}
                    </span>
                ) : (
                    <span
                        dir="ltr"
                        className={
                            // A number in two pieces is read wrong; only a mail address may break.
                            row.to.includes('@')
                                ? 'break-all'
                                : 'whitespace-nowrap'
                        }
                    >
                        {row.to}
                    </span>
                ),
        },
        {
            key: 'status',
            header: t('message_texts.log.column.status'),
            priority: 4,
            cell: (row) => (
                <span className="flex min-w-0 flex-col items-start gap-1">
                    <Badge tone={tones[row.status] ?? 'neutral'}>
                        {t(`message_texts.log.status.${row.status}`)}
                    </Badge>
                    {row.reason === null ? null : (
                        <span className="text-small break-words text-text-secondary">
                            {reasonWords(t, row.reason, reasons)}
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'parts',
            header: t('message_texts.log.column.parts'),
            align: 'end',
            priority: 5,
            isEmpty: (row) => row.parts === null,
            cell: (row) =>
                row.parts === null
                    ? t('admin_common.none')
                    : format.number(row.parts),
        },
    ];

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'status',
            label: t('message_texts.log.filter.status'),
            options: statuses.map((status) => ({
                value: status,
                label: t(`message_texts.log.status.${status}`),
            })),
        },
        {
            kind: 'select',
            name: 'reason',
            label: t('message_texts.log.filter.reason'),
            options: reasons.map((reason) => ({
                value: reason,
                label: t(`message_texts.log.reason.${reason}`),
            })),
        },
        {
            kind: 'select',
            name: 'template',
            label: t('message_texts.log.filter.template'),
            options: templates.map(({ key, name }) => ({
                value: key,
                label: name,
            })),
        },
        {
            kind: 'select',
            name: 'channel',
            label: t('message_texts.log.filter.channel'),
            options: (['sms', 'email'] as const).map((channel) => ({
                value: channel,
                label: t(`message_texts.channel.${channel}`),
            })),
        },
    ];

    return (
        <AdminPage
            title={t('message_texts.log.title')}
            description={t('message_texts.log.description')}
            activeKey="message-log"
        >
            {/* Mounted anew for every answer: a typed number never stays on the page. */}
            <NumberSearch key={searchIn(url)} url={searchUrl} />
            {isSearchOver ? (
                <Alert
                    tone="warning"
                    title={t('message_texts.log.search.over.title')}
                    announce
                >
                    {t('message_texts.log.search.over.body')}
                </Alert>
            ) : null}
            {searchedFor === null && !isSearchOver ? null : (
                <div className="flex flex-wrap items-center justify-between gap-3">
                    {searchedFor === null ? null : (
                        <h2 className="text-h2 text-text-primary">
                            {t('message_texts.log.search.for', {
                                phone: searchedFor,
                            })}
                        </h2>
                    )}
                    <Link
                        href={allUrl}
                        className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                    >
                        {t('message_texts.log.search.all')}
                    </Link>
                </div>
            )}
            {rows === null ? null : (
                <AdminCard>
                    <DataTable
                        prop="rows"
                        data={rows}
                        columns={columns}
                        filters={filters}
                        caption={t('message_texts.log.caption')}
                        captionHidden
                        getRowId={(row) => row.id}
                        empty={{
                            title: t('message_texts.log.empty.title'),
                            message: t('message_texts.log.empty.message'),
                        }}
                    />
                </AdminCard>
            )}
        </AdminPage>
    );
}

function NumberSearch({ url }: { url: string }) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [phone, setPhone] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    /** A second press can come before the page is drawn with `busy`. */
    const isAsking = useRef(false);

    return (
        <AdminCard title={t('message_texts.log.search.title')}>
            <form
                noValidate
                role="search"
                autoComplete="off"
                className="flex flex-wrap items-start gap-3"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (isAsking.current) {
                        return;
                    }

                    if (phone === null) {
                        setErrors({ phone: t('auth_errors.phone_invalid') });

                        return;
                    }

                    setErrors({});
                    isAsking.current = true;
                    setBusy(true);
                    run(
                        { method: 'post', url, data: { phone } },
                        {
                            onError: (failed) => setErrors(errorWords(failed)),
                            onFinish: () => {
                                isAsking.current = false;
                                setBusy(false);
                            },
                        },
                    );
                }}
            >
                <FormField
                    label={t('message_texts.log.search.label')}
                    hint={t('message_texts.log.search.hint')}
                    error={errors.phone}
                    className="min-w-0 flex-1 basis-64"
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            autoComplete="off"
                            onValueChange={(result) => setPhone(result.value)}
                        />
                    )}
                </FormField>
                <Button
                    type="submit"
                    variant="secondary"
                    icon={Search}
                    loading={busy}
                    className="max-sm:w-full sm:mt-7"
                >
                    {t('message_texts.log.search.go')}
                </Button>
            </form>
            <OtherErrors errors={errors} fields={['phone']} />
            {dialog}
        </AdminCard>
    );
}
