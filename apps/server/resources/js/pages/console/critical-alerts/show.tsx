// One dangerous value with the person it is about (plan-WP-18 decisions 32 to 34 and 38). Every opening is written into the access log,
// so this page does not ask again by itself. There is no link to the report: the doctor on duty has no right to it. The number to call
// comes only when it is asked for, and leaves with the page.
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Phone, TriangleAlert, Video } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { unlessExpired } from '@/kit/data/stale-write';
import { Badge } from '@/kit/display/badge';
import { EmergencyLead } from '@/kit/duty/emergency-lead';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { formatPhoneLocal } from '@/kit/forms/parse';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useRangeWords } from '@/kit/vault/value-view';
import type {
    AlertOutcomeWord,
    CallNumber,
    DutyAlertNumber,
    DutyAlertPageProps,
} from '@/types/vault-pages';
import { AlertStateLine } from './parts/alert-state';

const OUTCOMES: AlertOutcomeWord[] = [
    'contacted_patient',
    'called_in_app',
    'advised_emergency',
    'not_reached',
    'false_alarm',
    'other',
];
const NEEDS_NOTE: AlertOutcomeWord[] = ['false_alarm', 'other'];
const NOTE_MAX = 1000;

function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section
            aria-label={title}
            className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <h2 className="text-h2 text-text-primary">{title}</h2>
            {children}
        </section>
    );
}

export default function CriticalAlert(props: DutyAlertPageProps) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const [refusal, setRefusal] = useState<string>();
    const {
        acknowledgeUrl,
        takeOverUrl,
        outcomeUrl,
        numberUrl,
        callUrl,
        holder,
    } = props;

    const send = (url: string, data: Record<string, string | null> = {}) => {
        if (busy) {
            return;
        }

        setBusy(true);
        setRefusal(undefined);
        router.post(url, data, {
            preserveScroll: true,
            preserveState: true,
            onError: unlessExpired((errors) =>
                setRefusal(Object.values(errors)[0]),
            ),
            onFinish: () => setBusy(false),
        });
    };

    // The tab has one fixed word; the name stands only on the page.
    const tab = t('console_vault.alert.tab');

    return (
        <AuthWorkArea surface="console" title={tab} activeKey="critical-alerts">
            <Head title={tab} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-4">
                <Link
                    href={props.backUrl}
                    className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                >
                    <Icon icon={ArrowLeft} size="sm" />
                    {t('console_vault.alert.back')}
                </Link>
                {refusal === undefined ? null : (
                    <Alert tone="danger" title={refusal} announce />
                )}
                <AlertStateLine
                    state={props.state}
                    secondsLeft={props.secondsLeft}
                    isNobodyTold={props.isNobodyTold}
                />
                {acknowledgeUrl === null ? null : (
                    <Button
                        block
                        loading={busy}
                        onClick={() => send(acknowledgeUrl)}
                    >
                        {t('console_vault.alert.acknowledge')}
                    </Button>
                )}
                {holder === null ? null : (
                    <p className="text-body-strong text-text-primary">
                        {holder.isYou
                            ? t('console_vault.alert.holder_you')
                            : t('console_vault.alert.holder', {
                                  name:
                                      holder.name ??
                                      t('console_vault.alert.a_doctor'),
                              })}
                    </p>
                )}
                {takeOverUrl === null || holder === null ? null : (
                    <Button
                        block
                        loading={busy}
                        onClick={() =>
                            send(takeOverUrl, { seen_doctor_id: holder.id })
                        }
                    >
                        {t('console_vault.alert.take_over')}
                    </Button>
                )}
                <div className="grid items-start gap-4 md:grid-cols-2">
                    <Person
                        person={props.person}
                        numberUrl={numberUrl}
                        busy={busy}
                        onCall={callUrl === null ? null : () => send(callUrl)}
                    />
                    <Value
                        title={t(
                            props.latest === null
                                ? 'console_vault.alert.value'
                                : 'console_vault.alert.first_value',
                        )}
                        value={props.value}
                        limits={props.limits}
                    />
                    {props.latest === null ? null : (
                        <Value
                            title={t('console_vault.alert.latest_value')}
                            value={props.latest}
                            limits={props.limits}
                        />
                    )}
                </div>
                {outcomeUrl === null ? null : (
                    <OutcomeForm
                        busy={busy}
                        onSend={(outcome, note) =>
                            send(outcomeUrl, { outcome, note })
                        }
                    />
                )}
                <EmergencyLead url={props.emergencyUrl} />
                <History {...props} />
            </div>
        </AuthWorkArea>
    );
}

function Person({
    person,
    numberUrl,
    busy,
    onCall,
}: Pick<DutyAlertPageProps, 'person' | 'numberUrl'> & {
    busy: boolean;
    onCall: (() => void) | null;
}) {
    const { t } = useI18n();
    const facts = [
        person.age === null
            ? null
            : t('console_vault.alert.age', { count: person.age }),
        person.sex === null ? null : t(`console_vault.alert.sex.${person.sex}`),
    ].filter((words): words is string => words !== null);

    return (
        <Card title={t('console_vault.alert.patient')}>
            <p className="text-body-strong wrap-anywhere text-text-primary">
                {person.name ?? t('console_vault.alert.no_name')}
            </p>
            {facts.length === 0 ? null : (
                <p className="text-body text-text-secondary">
                    {facts.join(' · ')}
                </p>
            )}
            {onCall === null ? null : (
                <div className="flex flex-col items-start gap-2">
                    <Button icon={Video} loading={busy} onClick={onCall}>
                        {t('console_vault.alert.call')}
                    </Button>
                    <p className="text-caption-regular text-text-secondary">
                        {t('console_vault.alert.call_hint')}
                    </p>
                </div>
            )}
            {numberUrl === null ? null : <ToCall url={numberUrl} />}
        </Card>
    );
}

/** The number is asked for with a press, because every look at it is written down. */
function ToCall({ url }: { url: string }) {
    const { t, digits } = useI18n();
    const [phone, setPhone] = useState<CallNumber | null>(null);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);

    const ask = async () => {
        setBusy(true);
        setFailed(false);
        const answer = await requestJson<DutyAlertNumber>(url);
        setBusy(false);

        if (answer.ok) {
            setPhone(answer.data.data);
        } else {
            setFailed(true);
        }
    };

    if (phone === null) {
        return (
            <div className="flex flex-col items-start gap-2">
                <Button
                    variant="secondary"
                    icon={Phone}
                    loading={busy}
                    onClick={() => void ask()}
                >
                    {t('console_vault.alert.phone')}
                </Button>
                <p className="text-caption-regular text-text-secondary">
                    {t('console_vault.alert.phone_hint')}
                </p>
                {failed ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('console_vault.alert.phone_failed')}
                    />
                ) : null}
            </div>
        );
    }

    return (
        <div role="status" className="flex flex-col items-start gap-2">
            {phone.number === null ? (
                <p className="text-body-strong text-text-danger">
                    {t('console_vault.alert.phone_none')}
                </p>
            ) : (
                <>
                    <Button asChild>
                        <a href={`tel:${phone.number.replace(/[^\d+]/g, '')}`}>
                            <Icon icon={Phone} size="sm" />
                            {applyDigits(
                                formatPhoneLocal(phone.number),
                                digits,
                            )}
                        </a>
                    </Button>
                    <p className="text-body wrap-anywhere text-text-primary">
                        {phone.isOwn || phone.whose === null
                            ? t('console_vault.alert.phone_own')
                            : t('console_vault.alert.phone_of', {
                                  name: phone.whose,
                              })}
                    </p>
                </>
            )}
        </div>
    );
}

function Value({
    title,
    value,
    limits,
}: { title: string } & Pick<DutyAlertPageProps, 'value' | 'limits'>) {
    const { t, digits } = useI18n();
    const format = useFormat();
    const rangeWords = useRangeWords();
    const shown = (text: string) => applyDigits(text, digits);
    const lines = [
        limits.low === null
            ? null
            : t('console_vault.alert.below', { low: shown(limits.low) }),
        limits.high === null
            ? null
            : t('console_vault.alert.above', { high: shown(limits.high) }),
        value.range === null ? null : rangeWords(value.range),
        t('vault_values.view.measured', {
            date: format.dateTime(value.observedAt),
        }),
        value.isReportWithdrawn
            ? t('vault_values.view.report_withdrawn')
            : null,
        `${t('console_vault.alert.by_hand')}, ${t(
            value.isFromReport
                ? 'console_vault.alert.from_report'
                : 'console_vault.alert.from_home',
        )}`,
    ].filter((words): words is string => words !== null);

    return (
        <Card title={title}>
            <p className="text-label text-text-secondary">{value.name}</p>
            <p className="text-h1 wrap-anywhere text-text-primary tabular-nums">
                {shown(value.number)}{' '}
                <span className="text-body">{value.unit}</span>
            </p>
            <Badge tone="danger" icon={TriangleAlert} className="self-start">
                {t('vault_values.view.dangerous')}
            </Badge>
            <ul className="flex flex-col gap-1 text-body text-text-secondary">
                {lines.map((words) => (
                    <li key={words}>{words}</li>
                ))}
            </ul>
        </Card>
    );
}

function OutcomeForm({
    busy,
    onSend,
}: {
    busy: boolean;
    onSend: (outcome: AlertOutcomeWord, note: string | null) => void;
}) {
    const { t } = useI18n();
    const [outcome, setOutcome] = useState<AlertOutcomeWord | null>(null);
    const [note, setNote] = useState('');
    const [missing, setMissing] = useState<'outcome' | 'note' | null>(null);

    const write = () => {
        if (outcome === null) {
            setMissing('outcome');

            return;
        }

        if (NEEDS_NOTE.includes(outcome) && note.trim() === '') {
            setMissing('note');

            return;
        }

        setMissing(null);
        onSend(outcome, note.trim() === '' ? null : note.trim());
    };

    return (
        <Card title={t('console_vault.alert.outcome')}>
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    write();
                }}
            >
                <RadioGroup
                    label={t('console_vault.alert.outcome')}
                    required
                    options={OUTCOMES.map((value) => ({
                        value,
                        label: t(`console_vault.alert.outcome.${value}`),
                        hint:
                            value === 'not_reached'
                                ? t('console_vault.alert.not_reached_hint')
                                : undefined,
                    }))}
                    value={outcome}
                    onChange={(value) => {
                        setOutcome(value);
                        setMissing(null);
                    }}
                    error={
                        missing === 'outcome'
                            ? t('console_vault.alert.choose')
                            : undefined
                    }
                />
                <FormField
                    label={t('console_vault.alert.note')}
                    hint={t('console_vault.alert.note_hint')}
                    required={outcome !== null && NEEDS_NOTE.includes(outcome)}
                    error={
                        missing === 'note'
                            ? t('console_vault.alert.note_missing')
                            : undefined
                    }
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            value={note}
                            maxLength={NOTE_MAX}
                            onChange={(event) => {
                                setNote(event.target.value);
                                setMissing(null);
                            }}
                        />
                    )}
                </FormField>
                <Button type="submit" loading={busy} className="self-start">
                    {t('console_vault.alert.write')}
                </Button>
            </form>
        </Card>
    );
}

function History({
    raisedAt,
    escalatedAt,
    escalation,
    taken,
    outcomes,
}: DutyAlertPageProps) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <Card title={t('console_vault.alert.history')}>
            <ul className="flex flex-col gap-2 text-body text-text-primary">
                <li>
                    {t('console_vault.alert.raised_at', {
                        time: format.dateTime(raisedAt),
                    })}
                </li>
                {taken === null ? null : (
                    <li>
                        {t('console_vault.alert.taken', {
                            name: taken.by ?? t('console_vault.alert.a_doctor'),
                            time: format.dateTime(taken.at),
                        })}
                    </li>
                )}
                {outcomes.map((row) => (
                    <li key={row.at} className="flex flex-col gap-1">
                        <span className="text-body-strong">
                            {t(`console_vault.alert.outcome.${row.outcome}`)}
                        </span>
                        {row.note === null ? null : (
                            <span className="wrap-anywhere whitespace-pre-line">
                                {row.note}
                            </span>
                        )}
                        <span className="text-caption-regular text-text-secondary">
                            {[
                                row.by ?? t('console_vault.alert.a_doctor'),
                                format.dateTime(row.at),
                            ].join(' · ')}
                        </span>
                    </li>
                ))}
                {escalatedAt === null ? null : (
                    <li>
                        {t('console_vault.alert.escalated_at', {
                            time: format.dateTime(escalatedAt),
                        })}{' '}
                        {escalation === null
                            ? null
                            : t(`console_vault.alert.why.${escalation}`)}
                    </li>
                )}
            </ul>
        </Card>
    );
}
