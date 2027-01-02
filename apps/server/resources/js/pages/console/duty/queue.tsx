// The whole line of "a doctor now" for the supervisor of the shift that runs (plan-WP-12 decisions 40 and 41). It names the patients and
// says who stands first, never why. Three things can be done by hand, each with a written reason that goes into the audit log.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { TriangleAlert, UsersRound } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { unlessExpired } from '@/kit/data/stale-write';
import { Badge } from '@/kit/display/badge';
import { EmergencyLead } from '@/kit/duty/emergency-lead';
import { StaleNote } from '@/kit/duty/stale-note';
import { ALERT_PARTS, useFresh } from '@/kit/duty/use-fresh';
import { WaitingAlerts } from '@/kit/duty/waiting-alerts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { DutyLinePage, LineRow } from '@/types/queue-pages';

const LINE = '/console/duty/queue';
const FRESH = ['rows', 'nextUrl', 'doctors', ...ALERT_PARTS];
const REASON = { minLength: 10, maxLength: 500 };
const STATE_TONES = {
    waiting: 'neutral',
    offered: 'info',
    assigned: 'success',
} as const;

type Deed = 'offer' | 'back' | 'not_taken_place';
type Asked = { deed: Deed; row: LineRow; url: string };

export default function DutyLine({
    rows,
    nextUrl,
    doctors,
    deskUrl,
}: DutyLinePage) {
    const { t } = useI18n();
    const format = useFormat();
    const { url } = usePage();
    const [asked, setAsked] = useState<Asked | null>(null);
    const [doctorId, setDoctorId] = useState('');
    const [isDoctorMissing, setIsDoctorMissing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [refusal, setRefusal] = useState<string>();
    const fresh = useFresh(FRESH, false);
    const isFirstPage = !url.includes('cursor=');

    const open = (next: Asked) => {
        const { offerTo } = next.row;

        setRefusal(undefined);
        setIsDoctorMissing(false);
        setDoctorId(offerTo.length === 1 ? offerTo[0].id : '');
        setAsked(next);
    };

    const send = (reason: string | undefined) => {
        if (asked === null) {
            return;
        }

        if (asked.deed === 'offer' && doctorId === '') {
            setIsDoctorMissing(true);

            return;
        }

        fresh.drop();
        setBusy(true);
        router.post(
            asked.url,
            {
                reason: reason ?? '',
                ...(asked.deed === 'offer' ? { doctor_id: doctorId } : {}),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setAsked(null),
                onError: unlessExpired((errors) => {
                    setAsked(null);
                    setRefusal(Object.values(errors)[0]);
                }),
                onFinish: () => {
                    setBusy(false);
                    fresh.ask();
                },
            },
        );
    };

    return (
        <AuthWorkArea
            surface="console"
            title={t('duty_desk.line.title')}
            activeKey="duty"
        >
            <Head title={t('duty_desk.line.title')} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                <div className="flex flex-col gap-3">
                    <p className="text-body text-text-secondary">
                        {t('duty_desk.line.intro')}
                    </p>
                    <p
                        aria-live="polite"
                        className="text-body-strong text-text-primary"
                    >
                        {t('duty_desk.line.doctors', {
                            count: format.number(doctors),
                        })}
                    </p>
                    <div>
                        <Button asChild variant="secondary">
                            <Link href={deskUrl}>
                                {t('duty_desk.line.desk')}
                            </Link>
                        </Button>
                    </div>
                </div>
                {refusal === undefined ? null : (
                    <Alert tone="danger" title={refusal} announce />
                )}
                {fresh.isStale ? <StaleNote onAsk={fresh.ask} /> : null}
                <WaitingAlerts />
                {rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={UsersRound}
                        title={t('duty_desk.line.empty.title')}
                        message={t('duty_desk.line.empty.message')}
                    />
                ) : (
                    <ol className="flex flex-col gap-3">
                        {rows.map((row) => (
                            <li key={row.entryId}>
                                <PatientOfLine row={row} onAsk={open} />
                            </li>
                        ))}
                    </ol>
                )}
                <div className="flex flex-wrap gap-3">
                    {isFirstPage ? null : (
                        <Button asChild variant="secondary">
                            <Link href={LINE}>{t('duty_desk.line.start')}</Link>
                        </Button>
                    )}
                    {nextUrl === null ? null : (
                        <Button asChild variant="secondary">
                            <Link href={nextUrl}>
                                {t('duty_desk.line.next')}
                            </Link>
                        </Button>
                    )}
                </div>
            </div>
            <ConfirmDialog
                open={asked !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setAsked(null);
                    }
                }}
                {...wordsOf(asked, t)}
                tone={asked?.deed === 'not_taken_place' ? 'danger' : 'confirm'}
                reasonRequired={{
                    ...REASON,
                    label: t('duty_desk.ask.reason'),
                    hint: t('duty_desk.ask.reason_hint'),
                }}
                busy={busy}
                onConfirm={send}
            >
                {asked?.deed === 'offer' ? (
                    <FormField
                        label={t('duty_desk.ask.doctor')}
                        error={
                            isDoctorMissing
                                ? t('duty_desk.ask.doctor_missing')
                                : undefined
                        }
                        required
                        disabled={busy}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={doctorId}
                                onChange={(event) => {
                                    setDoctorId(event.target.value);
                                    setIsDoctorMissing(false);
                                }}
                                options={asked.row.offerTo.map((doctor) => ({
                                    value: doctor.id,
                                    label: doctor.name,
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
            </ConfirmDialog>
        </AuthWorkArea>
    );
}

function wordsOf(asked: Asked | null, t: ReturnType<typeof useI18n>['t']) {
    const deed = asked?.deed ?? 'offer';

    return {
        title: t(`duty_desk.ask.${deed}.title`, {
            name: asked?.row.name ?? t('duty_desk.patient.nameless'),
        }),
        description: t(`duty_desk.ask.${deed}.body`),
        confirmLabel: t(`duty_desk.ask.${deed}.confirm`),
    };
}

function PatientOfLine({
    row,
    onAsk,
}: {
    row: LineRow;
    onAsk: (asked: Asked) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const name = row.name ?? t('duty_desk.patient.nameless');
    const { offerUrl, backUrl, notTakenPlaceUrl } = row;
    const mayOffer = offerUrl !== null && row.offerTo.length > 0;
    const deed = (
        what: Deed,
        url: string,
        variant: 'secondary' | 'ghost' = 'secondary',
    ) => {
        const action = t(`duty_desk.line.${what}`);

        return (
            <Button
                variant={variant}
                className="h-auto min-h-touch py-2 whitespace-normal max-sm:w-full"
                aria-label={t('duty_desk.line.of', { action, name })}
                onClick={() => onAsk({ deed: what, row, url })}
            >
                {action}
            </Button>
        );
    };

    return (
        <article className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <div className="flex flex-col gap-1">
                <h2 className="text-h3 wrap-anywhere text-text-primary">
                    {name}
                </h2>
                <p className="text-body text-text-primary">
                    {t(`duty_desk.patient.mode.${row.mode}`)}
                </p>
                <p className="text-body text-text-secondary">
                    {t('duty_desk.line.since', {
                        time: format.moment(row.enteredAt),
                    })}
                </p>
                {row.waitUntil === null ? null : (
                    <p className="text-body text-text-secondary">
                        {t('duty_desk.line.until', {
                            time: format.moment(row.waitUntil),
                        })}
                    </p>
                )}
                {row.doctorName === null ? null : (
                    <p className="text-body text-text-primary">
                        {row.assignedAt === null
                            ? t('duty_desk.line.asked', {
                                  name: row.doctorName,
                              })
                            : t('duty_desk.line.with', {
                                  name: row.doctorName,
                                  time: format.moment(row.assignedAt),
                              })}
                    </p>
                )}
            </div>
            <div className="flex flex-wrap gap-2">
                <Badge tone={STATE_TONES[row.state]}>
                    {t(`duty_desk.line.state.${row.state}`)}
                </Badge>
                {row.isFirst ? (
                    <Badge tone="warning">{t('duty_desk.line.first')}</Badge>
                ) : null}
                {row.needsPerson ? (
                    <Badge tone="danger" icon={TriangleAlert}>
                        {t('duty_desk.line.needs_person')}
                    </Badge>
                ) : null}
            </div>
            {offerUrl !== null && !mayOffer ? (
                <p className="text-body text-text-secondary">
                    {t('duty_desk.line.nobody_free')}
                </p>
            ) : null}
            {mayOffer || backUrl !== null || notTakenPlaceUrl !== null ? (
                <div className="flex flex-wrap gap-3">
                    {mayOffer ? deed('offer', offerUrl) : null}
                    {backUrl === null ? null : deed('back', backUrl)}
                    {notTakenPlaceUrl === null
                        ? null
                        : deed('not_taken_place', notTakenPlaceUrl, 'ghost')}
                </div>
            ) : null}
            <EmergencyLead url={row.emergencyUrl} name={name} />
        </article>
    );
}
