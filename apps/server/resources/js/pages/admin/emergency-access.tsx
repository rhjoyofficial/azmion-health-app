// The emergency accesses that nobody has looked at (AD-30, plan-WP-19 decision 23): who opened whose record, why, what was opened, and one
// answer, saved once. The own ones stand there without the patient and the reason, for somebody else.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    EmergencyReviewRow,
    EmergencyReviewsPage,
} from '@/types/recording-pages';

const OUTCOMES = ['justified', 'not_justified', 'needs_followup'] as const;

type Outcome = (typeof OUTCOMES)[number];

export default function EmergencyAccesses({
    accesses,
    severities,
    noteMin,
    noteMax,
}: EmergencyReviewsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [chosen, setChosen] = useState<EmergencyReviewRow | null>(null);
    const columns: Column<EmergencyReviewRow>[] = [
        {
            key: 'who',
            header: t('recording_office.emergency.who'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col gap-1">
                    {row.doctor}
                    <span className="text-small text-text-secondary">
                        {t(`recording_office.emergency.role.${row.role}`)}
                    </span>
                </span>
            ),
        },
        {
            key: 'for',
            header: t('recording_office.emergency.for'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col gap-1">
                    {row.isOwn
                        ? t('recording_office.emergency.own')
                        : row.patient}
                    <span className="text-small text-text-secondary">
                        {t(`recording_office.emergency.place.${row.place}`)}
                    </span>
                </span>
            ),
        },
        {
            key: 'reason',
            header: t('recording_office.reason'),
            priority: 2,
            cell: (row) => (
                <span className="whitespace-pre-wrap">{row.reason}</span>
            ),
        },
        {
            key: 'seen',
            header: t('recording_office.emergency.seen'),
            priority: 3,
            cell: (row) =>
                t('recording_office.emergency.seen_line', { ...row.seen }),
        },
        {
            key: 'opened',
            header: t('recording_office.emergency.opened'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    {format.dateTime(row.openedAt)}
                    {row.isLate ? (
                        <Badge tone="danger">
                            {t('recording_office.emergency.late')}
                        </Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'action',
            header: t('recording_office.requests.action'),
            align: 'end',
            priority: 1,
            cell: (row) => {
                if (row.isOwn) {
                    return null;
                }

                return row.reviewUrl === null ? (
                    <Badge tone="neutral">
                        {t('recording_office.emergency.still_open')}
                    </Badge>
                ) : (
                    <Button
                        size="sm"
                        aria-label={t('recording_office.emergency.review_of', {
                            doctor: row.doctor,
                        })}
                        onClick={() => setChosen(row)}
                    >
                        {t('recording_office.emergency.review')}
                    </Button>
                );
            },
        },
    ];

    return (
        <AdminPage
            title={t('recording_office.emergency.title')}
            description={t('recording_office.emergency.description')}
            dialog={dialog}
        >
            {chosen === null ? null : (
                <Review
                    key={chosen.accessId}
                    row={chosen}
                    severities={severities}
                    noteMin={noteMin}
                    noteMax={noteMax}
                    run={run}
                    onSaved={() => setChosen(null)}
                />
            )}
            <DataTable
                prop="accesses"
                data={accesses}
                columns={columns}
                caption={t('recording_office.emergency.title')}
                captionHidden
                getRowId={(row) => row.accessId}
                empty={{
                    title: t('recording_office.emergency.none'),
                    message: t('recording_office.emergency.none_message'),
                }}
            />
        </AdminPage>
    );
}

function Review({
    row,
    severities,
    noteMin,
    noteMax,
    run,
    onSaved,
}: {
    row: EmergencyReviewRow;
    severities: string[];
    noteMin: number;
    noteMax: number;
    run: ReturnType<typeof useAdminRun>['run'];
    onSaved: () => void;
}) {
    const { t } = useI18n();
    const [outcome, setOutcome] = useState<Outcome | undefined>();
    const [severity, setSeverity] = useState<string | undefined>();
    const [note, setNote] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const words = note.trim();
    const asksSeverity = outcome === 'needs_followup';

    const save = () => {
        if (row.reviewUrl === null || outcome === undefined || isBusy) {
            return;
        }
        if (
            (outcome !== 'justified' || words !== '') &&
            words.length < noteMin
        ) {
            setError(t('recording_office.error.emergency_note'));

            return;
        }
        if (asksSeverity && severity === undefined) {
            setError(t('recording_office.error.emergency_severity'));

            return;
        }
        setError(null);
        setIsBusy(true);
        run(
            {
                method: 'post',
                url: row.reviewUrl,
                data: {
                    outcome,
                    severity: asksSeverity ? severity : null,
                    note: words || null,
                },
            },
            {
                onSuccess: onSaved,
                onError: (failed) =>
                    setError(
                        String(
                            Object.values(failed)[0] ??
                                t('recording_office.not_saved'),
                        ),
                    ),
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <form
            noValidate
            className="flex min-w-0 flex-col gap-6 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <h2 className="text-h2 text-text-primary">
                {t('recording_office.emergency.review_of', {
                    doctor: row.doctor,
                })}
            </h2>
            <p className="text-body whitespace-pre-wrap text-text-primary">
                {row.reason}
            </p>
            {error === null ? null : (
                <Alert tone="danger" title={error} announce />
            )}
            <RadioGroup
                label={t('recording_office.emergency.was_it')}
                value={outcome}
                onChange={(value) => setOutcome(value as Outcome)}
                options={OUTCOMES.map((value) => ({
                    value,
                    label: t(`recording_office.emergency.outcome.${value}`),
                }))}
            />
            {asksSeverity ? (
                <RadioGroup
                    label={t('recording_office.emergency.severity')}
                    value={severity}
                    onChange={setSeverity}
                    options={severities.map((value) => ({
                        value,
                        label: t(`recording_office.severity.${value}`),
                    }))}
                />
            ) : null}
            <FormField
                label={t('recording_office.emergency.note')}
                hint={t('recording_office.emergency.note_hint')}
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={4}
                        maxLength={noteMax}
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                loading={isBusy}
                disabled={outcome === undefined}
                className="self-start"
            >
                {t('recording_office.emergency.save')}
            </Button>
        </form>
    );
}
