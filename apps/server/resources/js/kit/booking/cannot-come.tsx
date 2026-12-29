// "The doctor cannot come" (DC-21, plan-WP-19 decisions 12 to 19): one desk for the doctor and for the office. Three ways: another
// doctor at the same time, the same doctor at another time, or a cancel. It works out nothing: who is free, what they cost and why
// nothing can be done come with the props, and the server asks all of it again.
//
// The reason is asked of everybody and never shown to the patient. A second tap carries the same key, so nothing is done twice.
import { router } from '@inertiajs/react';
import { CalendarX } from 'lucide-react';
import { useId, useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useNextPage } from '@/lib/next-page';
import type {
    CannotComePage,
    DoctorOnList,
    DoctorOutAction,
    FreeTime,
    PassChoice,
    PassDoctor,
} from '@/types/booking-pages';
import { SlotPicker } from './slot-picker';
import { useSend } from './use-send';

const REASON = { min: 5, max: 500 };

/** What the parts of the page say about themselves. */
const OWN_FIELDS = ['reason', 'slot'] as const;

export function useDoctorOnList(): (doctor: DoctorOnList | null) => string {
    const { t } = useI18n();

    return (doctor) =>
        doctor === null || doctor.name === null
            ? t('booking_doctor_out.doctor_nameless')
            : [doctor.title, doctor.name].filter(Boolean).join(' ');
}

export function CannotComeDesk(props: CannotComePage) {
    const { t } = useI18n();

    return (
        <>
            <TheConsult {...props} />
            {props.closed === null ? (
                <>
                    <Waits offer={props.offer} />
                    <Choose {...props} />
                </>
            ) : (
                <Alert
                    tone="info"
                    title={t(`booking_doctor_out.closed.${props.closed}`)}
                />
            )}
        </>
    );
}

function TheConsult({ booking, doctor }: CannotComePage) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useDoctorOnList();
    const facts: [string, string][] = [];

    if (booking.startsAt !== null && booking.endsAt !== null) {
        facts.push([
            'when',
            t('booking_doctor_out.from_to', {
                day: format.date(booking.startsAt),
                from: format.time(booking.startsAt),
                to: format.time(booking.endsAt),
            }),
        ]);
    }

    facts.push(['mode', t(`booking.mode.${booking.mode}`)]);

    if (doctor === null) {
        facts.push([
            'patient',
            booking.patientName ?? t('booking_doctor_out.patient_nameless'),
        ]);
    } else {
        facts.push(['doctor', nameOf(doctor)]);
    }

    if (booking.number !== null) {
        facts.push(['number', booking.number]);
    }

    return (
        <AdminCard title={t('booking_doctor_out.consult')}>
            <dl className="grid gap-3 sm:grid-cols-2">
                {facts.map(([name, words]) => (
                    <div key={name} className="flex min-w-0 flex-col">
                        <dt className="text-caption-regular text-text-secondary">
                            {t(`booking_doctor_out.${name}`)}
                        </dt>
                        <dd className="text-body wrap-anywhere text-text-primary">
                            {words}
                        </dd>
                    </div>
                ))}
            </dl>
        </AdminCard>
    );
}

function Waits({ offer }: { offer: CannotComePage['offer'] }) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useDoctorOnList();

    return offer === null ? null : (
        <Alert
            tone="info"
            title={t('booking_doctor_out.waits.title', {
                time: format.dateTime(offer.until),
            })}
        >
            <p>
                {t('booking_doctor_out.waits.body', {
                    doctor: nameOf(offer.doctor),
                    taka: format.money(offer.differenceTaka),
                })}
            </p>
            <p>{t('booking_doctor_out.waits.again')}</p>
        </Alert>
    );
}

/** What is still missing before the question is asked. */
type Missing = { choice?: string; reason?: string };

function Choose({
    pass,
    times,
    actUrl,
    onceKey,
    version,
}: CannotComePage) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useDoctorOnList();
    const nextPage = useNextPage();
    const { busy, lost, errors, clear, send } = useSend();
    const [action, setAction] = useState<DoctorOutAction>(
        pass?.isOpen ? 'pass' : 'reschedule',
    );
    /** The doctor and the time stay chosen while the list beside them changes. */
    const [doctor, setDoctor] = useState<PassDoctor | null>(null);
    const [time, setTime] = useState<FreeTime | null>(null);
    const [reason, setReason] = useState('');
    const [missing, setMissing] = useState<Missing>({});
    const [asking, setAsking] = useState(false);
    const formId = useId();

    if (pass === null || times === null || actUrl === null) {
        return null;
    }

    const isAsked = action === 'pass' && (doctor?.differenceTaka ?? 0) > 0;
    const go = isAsked ? 'ask' : action;
    const change = (then: () => void) => {
        clear();
        setMissing({});
        then();
    };
    const look = (url: string) =>
        router.get(url, {}, nextPage({ preserveState: true, replace: true }));
    const press = () => {
        const next: Missing = {
            choice:
                action === 'pass' && doctor === null
                    ? t('booking_doctor_out.choose_doctor')
                    : action === 'reschedule' && time === null
                      ? t('booking_doctor_out.choose_time')
                      : undefined,
            reason:
                reason.trim().length < REASON.min
                    ? t('booking_doctor_out.reason_missing')
                    : undefined,
        };

        setMissing(next);

        if (next.choice === undefined && next.reason === undefined) {
            clear();
            setAsking(true);
        } else {
            document
                .getElementById(next.choice ? `${formId}-choice` : formId)
                ?.focus();
        }
    };
    const description =
        action === 'cancel'
            ? t('booking_doctor_out.ask.cancel')
            : action === 'reschedule'
              ? t('booking_doctor_out.ask.reschedule', {
                    time: time === null ? '' : format.dateTime(time.startsAt),
                })
              : t(`booking_doctor_out.ask.${go}`, {
                    doctor: nameOf(doctor?.doctor ?? null),
                    more: format.money(doctor?.differenceTaka ?? 0),
                });

    return (
        <AdminCard title={t('booking_doctor_out.what')}>
            <RadioGroup<DoctorOutAction>
                label={t('booking_doctor_out.what')}
                value={action}
                disabled={busy}
                onChange={(next) => change(() => setAction(next))}
                hint={t('booking_doctor_out.own_time')}
                options={(['pass', 'reschedule', 'cancel'] as const).map(
                    (one) => ({
                        value: one,
                        disabled: one === 'pass' && !pass.isOpen,
                        label: t(`booking_doctor_out.what.${one}`),
                        hint:
                            one === 'pass' && !pass.isOpen
                                ? t('booking_doctor_out.pass.not_open')
                                : t(`booking_doctor_out.what.${one}_hint`),
                    }),
                )}
            />
            <div
                id={`${formId}-choice`}
                tabIndex={-1}
                className="flex min-w-0 scroll-mt-24 flex-col gap-4 outline-none empty:hidden"
            >
                {action === 'pass' ? (
                    <WhichDoctor
                        pass={pass}
                        picked={doctor}
                        disabled={busy}
                        error={missing.choice ?? errors.slot}
                        onPick={(one) => change(() => setDoctor(one))}
                        onLook={look}
                    />
                ) : null}
                {action === 'reschedule' ? (
                    times.days.every(({ free }) => free === 0) ? (
                        <StateBlock
                            kind="empty"
                            icon={CalendarX}
                            title={t('booking_doctor_out.times.none')}
                            message={t('booking_doctor_out.times.none_body')}
                        />
                    ) : (
                        <SlotPicker
                            day={times.day}
                            days={times.days}
                            times={times.times}
                            value={time?.id ?? null}
                            disabled={busy}
                            error={missing.choice ?? errors.slot}
                            onPick={(id) =>
                                change(() =>
                                    setTime(
                                        times.times.find(
                                            (one) => one.id === id,
                                        ) ?? null,
                                    ),
                                )
                            }
                            onDay={(day) =>
                                look(`${window.location.pathname}?day=${day}`)
                            }
                        />
                    )
                ) : null}
            </div>
            <FormField
                id={formId}
                label={t('booking_doctor_out.reason')}
                hint={t('booking_doctor_out.reason_hint')}
                error={missing.reason ?? errors.reason}
                required
                disabled={busy}
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={3}
                        maxLength={REASON.max}
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                )}
            </FormField>
            <OtherErrors errors={errors} fields={OWN_FIELDS} />
            {lost === null ? null : (
                <Alert
                    tone="warning"
                    announce
                    title={t('booking_doctor_out.lost')}
                />
            )}
            <LimitLine sending={busy} takesFocus />
            <Button
                variant={action === 'cancel' ? 'danger' : 'primary'}
                className="h-auto min-h-touch self-start py-2 whitespace-normal max-sm:self-stretch"
                loading={busy}
                onClick={press}
            >
                {t(`booking_doctor_out.go.${go}`)}
            </Button>
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                tone={action === 'cancel' ? 'danger' : 'confirm'}
                title={t('booking_doctor_out.ask.title')}
                description={description}
                confirmLabel={t(`booking_doctor_out.go.${go}`)}
                cancelLabel={t('booking_doctor_out.ask.back')}
                busy={busy}
                onConfirm={() =>
                    send(
                        'post',
                        actUrl,
                        {
                            action,
                            reason: reason.trim(),
                            once_key: onceKey,
                            version,
                            ...(action === 'pass' && doctor !== null
                                ? {
                                      slot_id: doctor.slotId,
                                      fee_taka: doctor.feeTaka,
                                  }
                                : {}),
                            ...(action === 'reschedule' && time !== null
                                ? { slot_id: time.id }
                                : {}),
                        },
                        {
                            onDone: () => {
                                setAsking(false);
                                setDoctor(null);
                                setTime(null);
                                setReason('');
                            },
                            // What was refused stands on the page, beside what it is about.
                            onRefused: () => setAsking(false),
                        },
                    )
                }
            />
        </AdminCard>
    );
}

function WhichDoctor({
    pass,
    picked,
    disabled,
    error,
    onPick,
    onLook,
}: {
    pass: PassChoice;
    picked: PassDoctor | null;
    disabled: boolean;
    error?: string;
    onPick: (doctor: PassDoctor) => void;
    onLook: (url: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useDoctorOnList();
    const { nextUrl } = pass;
    const isLater = new URLSearchParams(window.location.search).has('after');
    const price = ({ feeTaka, differenceTaka }: PassDoctor) =>
        differenceTaka === 0
            ? t('booking_doctor_out.pass.same', { taka: format.money(feeTaka) })
            : differenceTaka < 0
              ? t('booking_doctor_out.pass.cheaper', {
                    taka: format.money(feeTaka),
                    less: format.money(-differenceTaka),
                })
              : t('booking_doctor_out.pass.dearer', {
                    taka: format.money(feeTaka),
                    more: format.money(differenceTaka),
                });

    return (
        <>
            {pass.doctors.length === 0 ? (
                nextUrl === null && !isLater ? (
                    <StateBlock
                        kind="empty"
                        icon={CalendarX}
                        title={t('booking_doctor_out.pass.nobody')}
                        message={t('booking_doctor_out.pass.nobody_body')}
                    />
                ) : (
                    <p className="text-body text-text-primary">
                        {t('booking_doctor_out.pass.nobody_here')}
                    </p>
                )
            ) : (
                <RadioGroup
                    label={t('booking_doctor_out.pass.which')}
                    required
                    disabled={disabled}
                    error={error}
                    value={
                        pass.doctors.some(
                            ({ slotId }) => slotId === picked?.slotId,
                        )
                            ? picked?.slotId
                            : null
                    }
                    onChange={(slotId) => {
                        const one = pass.doctors.find(
                            (doctor) => doctor.slotId === slotId,
                        );

                        if (one !== undefined) {
                            onPick(one);
                        }
                    }}
                    options={pass.doctors.map((one) => ({
                        value: one.slotId,
                        label: nameOf(one.doctor),
                        hint: (
                            <>
                                {one.doctor?.bmdcNumber ? (
                                    <span className="block">
                                        {t('data.doctor.bmdc')}{' '}
                                        {one.doctor.bmdcNumber}
                                    </span>
                                ) : null}
                                <span className="block">{price(one)}</span>
                            </>
                        ),
                    }))}
                />
            )}
            {nextUrl === null && !isLater ? null : (
                <div className="flex flex-wrap gap-2">
                    {isLater ? (
                        <Button
                            variant="secondary"
                            disabled={disabled}
                            onClick={() => onLook(window.location.pathname)}
                        >
                            {t('booking_doctor_out.pass.first')}
                        </Button>
                    ) : null}
                    {nextUrl === null ? null : (
                        <Button
                            variant="secondary"
                            disabled={disabled}
                            onClick={() => onLook(nextUrl)}
                        >
                            {t('booking_doctor_out.pass.next')}
                        </Button>
                    )}
                </div>
            )}
        </>
    );
}
