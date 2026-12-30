// AD-19, reviews before anybody else reads them (plan-WP-15 decision 36). Nobody can change a word: a press sends no words, only what is
// decided and why. No patient is named. The admins see below who decided what, so nobody can polish the picture quietly.
import { TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FieldError } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { Stars } from '@/kit/reviews/stars';
import { ActButton } from '@/kit/support/office-parts';
import type { ReviewRow, ReviewState, ReviewsPage } from '@/types/review-pages';
import { ReviewCounts } from './counts';
import { useListState } from './list-state';

const STATES: ReviewState[] = [
    'waiting',
    'published',
    'stars_only',
    'refused',
    'taken_down',
];

type Asked = { row: ReviewRow; what: 'stars_only' | 'refuse' | 'take_down' };

const PATHS = {
    stars_only: 'publish-stars',
    refuse: 'refuse',
    take_down: 'take-down',
} as const;

export default function Reviews({
    list,
    reasons,
    numbers,
    listUrl,
}: ReviewsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const state = useListState();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [asked, setAsked] = useState<Asked | null>(null);

    const columns: Column<ReviewRow>[] = [
        {
            key: 'words',
            header: t('reviews_desk.column.words'),
            priority: 1,
            ownLine: true,
            cell: (row) => (
                <span className="flex min-w-0 flex-col items-start gap-2">
                    {row.stars === null ? null : (
                        <span className="flex flex-wrap items-center gap-2 text-body-strong">
                            <Stars count={row.stars} />
                            {t('reviews_desk.stars', { n: row.stars })}
                        </span>
                    )}
                    <span className="max-w-prose break-words whitespace-pre-line">
                        {row.words ?? t('reviews_desk.no_words')}
                    </span>
                    {row.marks.map((mark) => (
                        <Badge key={mark} tone="warning" icon={TriangleAlert}>
                            {t(`reviews_desk.mark.${mark}`)}
                        </Badge>
                    ))}
                </span>
            ),
        },
        {
            key: 'doctor',
            header: t('reviews_desk.column.doctor'),
            priority: 2,
            cell: (row) => row.doctor ?? t('reviews_desk.no_doctor'),
        },
        {
            key: 'given',
            header: t('reviews_desk.column.given'),
            priority: 3,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    {format.dateTime(row.givenAt)}
                    {row.isLate ? (
                        <Badge tone="danger">{t('reviews_desk.late')}</Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'decided',
            header: t('reviews_desk.column.decided'),
            priority: 4,
            isEmpty: (row) => row.decidedAt === null,
            cell: (row) =>
                row.decidedAt === null ? null : (
                    <span className="flex flex-col items-start gap-1">
                        {row.reason === null ? null : (
                            <span className="text-body-strong">
                                {t(`reviews_desk.reason.${row.reason}`)}
                            </span>
                        )}
                        <span>{row.decidedBy}</span>
                        <span className="text-small text-text-secondary">
                            {format.dateTime(row.decidedAt)}
                        </span>
                    </span>
                ),
        },
        {
            key: 'actions',
            header: t('reviews_desk.column.actions'),
            priority: 5,
            cell: (row) => (
                <span className="flex flex-col items-start gap-2">
                    {state === 'waiting' ||
                    state === 'refused' ||
                    state === 'taken_down' ? (
                        <ActButton
                            url={`${listUrl}/${row.id}/publish`}
                            label={t(
                                row.stars === null
                                    ? 'reviews_desk.read'
                                    : 'reviews_desk.publish',
                            )}
                            run={run}
                            onRefused={setErrors}
                        />
                    ) : null}
                    {row.stars !== null &&
                    row.words !== null &&
                    state !== 'stars_only' ? (
                        <Ask row={row} what="stars_only" onAsk={setAsked} />
                    ) : null}
                    {state === 'waiting' ? (
                        <Ask row={row} what="refuse" onAsk={setAsked} />
                    ) : null}
                    {state === 'published' || state === 'stars_only' ? (
                        <Ask row={row} what="take_down" onAsk={setAsked} />
                    ) : null}
                </span>
            ),
        },
    ];
    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'state',
            label: t('reviews_desk.filter.state'),
            options: STATES.map((value) => ({
                value,
                label: t(`reviews_desk.state.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'side',
            label: t('reviews_desk.filter.side'),
            options: (['patient', 'doctor'] as const).map((value) => ({
                value,
                label: t(`reviews_desk.side.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'stars',
            label: t('reviews_desk.filter.stars'),
            options: ['1', '2', '3', '4', '5'].map((value) => ({
                value,
                label: t('reviews_desk.stars', { n: Number(value) }),
            })),
        },
    ];

    return (
        <AdminPage
            title={t('reviews_desk.title')}
            description={t('reviews_desk.description')}
            activeKey="reviews"
            dialog={dialog}
        >
            <OtherErrors errors={errors} fields={[]} />
            <AdminCard>
                <DataTable
                    prop="list"
                    data={list}
                    columns={columns}
                    filters={filters}
                    caption={t('reviews_desk.list')}
                    captionHidden
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('reviews_desk.empty.title'),
                        message: t('reviews_desk.empty.message'),
                    }}
                />
            </AdminCard>
            {numbers === null ? null : <ReviewCounts numbers={numbers} />}
            {asked === null ? null : (
                <Why
                    key={`${asked.row.id}-${asked.what}`}
                    asked={asked}
                    reasons={
                        asked.what === 'stars_only'
                            ? reasons.words
                            : asked.what === 'refuse'
                              ? reasons.whole
                              : [...reasons.words, ...reasons.whole]
                    }
                    url={`${listUrl}/${asked.row.id}/${PATHS[asked.what]}`}
                    run={run}
                    onClose={() => setAsked(null)}
                />
            )}
        </AdminPage>
    );
}

function Ask({ row, what, onAsk }: Asked & { onAsk: (asked: Asked) => void }) {
    const { t } = useI18n();

    return (
        <Button
            variant="secondary"
            className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
            onClick={() => onAsk({ row, what })}
        >
            {t(`reviews_desk.${what}`)}
        </Button>
    );
}

/** Always with a reason from the list. A refusal stays in the window. */
function Why({
    asked,
    reasons,
    url,
    run,
    onClose,
}: {
    asked: Asked;
    reasons: NonNullable<ReviewRow['reason']>[];
    url: string;
    run: ReturnType<typeof useAdminRun>['run'];
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [reason, setReason] = useState<ReviewRow['reason']>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    return (
        <ConfirmDialog
            open
            onOpenChange={(isOpen) => {
                if (!isOpen) {
                    onClose();
                }
            }}
            title={t(`reviews_desk.ask.${asked.what}`)}
            description={t(`reviews_desk.ask.${asked.what}_body`)}
            confirmLabel={t(`reviews_desk.${asked.what}`)}
            busy={busy}
            onConfirm={() => {
                if (reason === null) {
                    setErrors({ reason: t('forms.required') });

                    return;
                }

                setErrors({});
                setBusy(true);
                run(
                    { method: 'post', url, data: { reason } },
                    {
                        onSuccess: onClose,
                        onError: (found) =>
                            setErrors(found as Record<string, string>),
                        onFinish: () => setBusy(false),
                    },
                );
            }}
        >
            <div className="flex w-full flex-col gap-4 text-left">
                <FieldError>{errors.form}</FieldError>
                <RadioGroup
                    label={t('reviews_desk.why')}
                    hint={
                        asked.row.stars === null
                            ? undefined
                            : t('reviews_desk.why_hint')
                    }
                    required
                    disabled={busy}
                    value={reason}
                    error={errors.reason}
                    options={reasons.map((value) => ({
                        value,
                        label: t(`reviews_desk.reason.${value}`),
                    }))}
                    onChange={setReason}
                />
            </div>
        </ConfirmDialog>
    );
}
