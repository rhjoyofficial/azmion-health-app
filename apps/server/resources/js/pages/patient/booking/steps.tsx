// The steps after a time was picked, on one page (plan-WP-12 decisions 16, 23, 24, 25, 27): what is held and how long, the form,
// the recording, the yes, and paying. Nothing here but the yes stands between a patient and paying: the form and the recording
// can be finished until the consult begins.
//
// The document title is one fixed word (types/booking-pages.d.ts): a family shares the phone and its history.
import { Head, Link, router } from '@inertiajs/react';
import { CalendarClock, Mic, Siren } from 'lucide-react';
import { useRef, useState } from 'react';
import type { RefObject } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { ConsentSection } from '@/kit/booking/consent-section';
import { HelpInWindow } from '@/kit/booking/help-now';
import { HoldClock, useHeldSeconds } from '@/kit/booking/hold-clock';
import { IntakeSection } from '@/kit/booking/intake-section';
import type { IntakeHandle } from '@/kit/booking/intake-section';
import { LeaveGuard, useLeaveGuard } from '@/kit/booking/leave-guard';
import { LostLine } from '@/kit/booking/lost-line';
import { useSend } from '@/kit/booking/use-send';
import { VoiceRecorder } from '@/kit/booking/voice-recorder';
import type { VoiceHandle } from '@/kit/booking/voice-recorder';
import { Badge } from '@/kit/display/badge';
import { DateText, MoneyText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { EmergencyButton } from '@/kit/feedback/emergency';
import { OtherErrors } from '@/kit/forms/other-errors';
import { formatShare } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useNextPage } from '@/lib/next-page';
import type {
    BookingFacts,
    BookingStepsPage,
    CancelOffer,
    CancelRules,
} from '@/types/booking-pages';

export default function BookingSteps(props: BookingStepsPage) {
    const { t } = useI18n();
    const form = useRef<IntakeHandle>(null);
    const voice = useRef<VoiceHandle>(null);
    const consent = useRef<HTMLDivElement>(null);
    /** "Pay" was pressed before the yes was given. */
    const [asksYes, setAsksYes] = useState(false);
    const isOver = useHeldSeconds(props.payBy, props.serverNow) === 0;

    /** Leaves the page only when the typed words are safe, or when the person says so. */
    const saveFirst = (next: () => void, failed: () => void) => {
        if (form.current === null) {
            next();
        } else {
            form.current.saveFirst(next, failed);
        }
    };

    /** Before a recording goes. A form that is not complete stays as it is, and the recording goes all the same. */
    const saveWords = (then: () => void, dropped: () => void) => {
        if (form.current === null) {
            then();
        } else {
            form.current.saveFirst(then, then, { isQuiet: true, dropped });
        }
    };

    return (
        <LeaveGuard>
            <AuthWorkArea
                surface="patient_web"
                title={t('booking_steps.title')}
                activeKey="bookings"
                actingFor={
                    props.barName === null ? null : (
                        <ActingForPersonBar name={props.barName} />
                    )
                }
                sessionWindow={<HelpInWindow />}
            >
                <Head title={t('booking_steps.document_title')} />
                <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                    <Held booking={props.booking} isOver={isOver}>
                        <HoldClock
                            payBy={props.payBy}
                            serverNow={props.serverNow}
                        />
                        {isOver ? (
                            <TimeIsOver
                                timesUrl={props.timesUrl}
                                saveFirst={saveFirst}
                            />
                        ) : null}
                    </Held>
                    <EmergencyLine url={props.emergencyUrl} />
                    {props.formClosed === null ? null : (
                        <Alert
                            tone="info"
                            title={t('booking_steps.form.closed_title')}
                        >
                            {props.formClosed}
                        </Alert>
                    )}
                    {props.intake === null ? null : (
                        <IntakeSection
                            ref={form}
                            step={props.intake}
                            readers={props.readers}
                        />
                    )}
                    {props.voice === null ? null : (
                        <VoiceRecorder
                            ref={voice}
                            step={props.voice}
                            saveWords={saveWords}
                        />
                    )}
                    {isOver ? null : (
                        <>
                            <ConsentSection
                                ref={consent}
                                step={props.consent}
                                isAskedFirst={asksYes}
                            />
                            <PayCard
                                {...props}
                                saveFirst={saveFirst}
                                voice={voice}
                                toConsent={() => {
                                    setAsksYes(true);
                                    consent.current?.scrollIntoView?.({
                                        block: 'start',
                                    });
                                    consent.current?.focus({
                                        preventScroll: true,
                                    });
                                }}
                            />
                            <LetGo cancel={props.cancel} />
                        </>
                    )}
                </div>
            </AuthWorkArea>
        </LeaveGuard>
    );
}

function Held({
    booking,
    isOver,
    children,
}: {
    booking: BookingFacts;
    isOver: boolean;
    children: React.ReactNode;
}) {
    const { t } = useI18n();
    const { doctor } = booking;

    return (
        <AccountCard
            title={t(
                isOver
                    ? 'booking_steps.held.title_over'
                    : 'booking_steps.held.title',
            )}
        >
            <div className="flex min-w-0 flex-col gap-1">
                <p className="text-h2 break-words text-text-primary">
                    {[doctor.title, doctor.name].filter(Boolean).join(' ') ||
                        t('booking_steps.held.doctor')}
                </p>
                {doctor.speciality === null ? null : (
                    <p className="text-body text-text-secondary">
                        {doctor.speciality}
                    </p>
                )}
                <p className="flex flex-wrap items-center gap-2 text-body-strong text-text-primary">
                    <Icon icon={CalendarClock} size="sm" />
                    {booking.startsAt === null ? null : (
                        <DateText value={booking.startsAt} mode="datetime" />
                    )}
                    <Badge tone="neutral">
                        {t(`booking.mode.${booking.mode}`)}
                    </Badge>
                </p>
                <p className="text-small text-text-secondary">
                    {t('booking_steps.held.number', { number: booking.number })}
                </p>
            </div>
            {children}
        </AccountCard>
    );
}

type SaveFirst = (next: () => void, failed: () => void) => void;

function TimeIsOver({
    timesUrl,
    saveFirst,
}: {
    timesUrl: string;
    saveFirst: SaveFirst;
}) {
    const { t } = useI18n();
    const nextPage = useNextPage();
    const { unsaved, leaveNow } = useLeaveGuard();
    const [failed, setFailed] = useState(false);
    const [busy, setBusy] = useState(false);
    const [lost, setLost] = useState(false);
    // A recording that is not sent stops it with a question (LeaveGuard).
    const leave = () =>
        router.visit(
            timesUrl,
            nextPage({
                onStart: () => {
                    setBusy(true);
                    setLost(false);
                },
                onNetworkError: () => {
                    setLost(true);

                    return false;
                },
                onFinish: () => setBusy(false),
            }),
        );
    // "Go on without saving it" is the answer for the words, not for a recording.
    const leaveTheWords = () => (unsaved.recording ? leave() : leaveNow(leave));

    return (
        <div className="flex flex-col items-start gap-3">
            <p className="text-body text-text-primary">
                {t('booking_steps.over.body')}
            </p>
            {failed ? (
                <Alert
                    tone="warning"
                    announce
                    title={t('booking_steps.over.not_saved')}
                />
            ) : null}
            <LostLine lost={lost ? 'line' : null} what="try_again" />
            <Button
                loading={busy}
                className={wrapButton}
                onClick={() =>
                    failed
                        ? leaveTheWords()
                        : saveFirst(leave, () => setFailed(true))
                }
            >
                {t(
                    failed
                        ? 'booking_steps.over.leave'
                        : 'booking_steps.over.times',
                )}
            </Button>
        </div>
    );
}

/** 999 and the hospitals, one tap away (BR-10). */
function EmergencyLine({ url }: { url: string }) {
    const { t } = useI18n();

    return (
        <aside
            aria-label={t('booking_steps.emergency.label')}
            className="flex flex-wrap items-center gap-3"
        >
            <EmergencyButton className={wrapButton} />
            <Link
                href={url}
                className="inline-flex min-h-touch items-center gap-2 text-label text-text-link underline underline-offset-4"
            >
                <Icon icon={Siren} size="sm" />
                {t('booking_steps.emergency.more')}
            </Link>
        </aside>
    );
}

function Rules({ rules }: { rules: CancelRules }) {
    const { t, digits, grouping } = useI18n();
    const hours = { full: rules.fullRefundHours, last: rules.lastHours };

    return (
        <div className="flex flex-col gap-2">
            <h3 className="text-body-strong text-text-primary">
                {t('booking_steps.rules.title')}
            </h3>
            <ul className="flex list-disc flex-col gap-1 pl-5 text-body text-text-secondary">
                <li>{t('booking_steps.rules.full', hours)}</li>
                {rules.fullRefundHours > rules.lastHours ? (
                    <li>
                        {t('booking_steps.rules.late', {
                            ...hours,
                            share: formatShare(rules.lateRefundBp, {
                                digits,
                                grouping,
                            }),
                        })}
                    </li>
                ) : null}
                {rules.lastHours > 0 ? (
                    <li>{t('booking_steps.rules.last', hours)}</li>
                ) : null}
                <li>
                    {rules.maxMoves > 0
                        ? t('booking_steps.rules.moves', {
                              count: rules.maxMoves,
                          })
                        : t('booking_steps.rules.no_moves')}
                </li>
                <li>{t('booking_steps.rules.doctor')}</li>
            </ul>
        </div>
    );
}

function PayCard({
    booking,
    rules,
    pay,
    consent,
    saveFirst,
    voice,
    toConsent,
}: Omit<BookingStepsPage, 'voice'> & {
    saveFirst: SaveFirst;
    voice: RefObject<VoiceHandle | null>;
    toConsent: () => void;
}) {
    const { t } = useI18n();
    const { busy, lost, errors, clear, send } = useSend();
    const [looking, setLooking] = useState(false);
    /** The person looked after a failure, and this page came again: it still waits for the payment. */
    const [notPaid, setNotPaid] = useState(false);
    const [formFailed, setFormFailed] = useState(false);
    const { leaveNow } = useLeaveGuard();
    /** The payment that waits for the answer about a recording that is not sent. */
    const [waiting, setWaiting] = useState<(() => void) | null>(null);
    const [sending, setSending] = useState(false);
    const [voiceFailed, setVoiceFailed] = useState(false);
    const { url } = pay;

    /**
     * The address of a booking shows the steps until it is paid, and then the consult. Only a part is asked for: when the server
     * fails again it answers with no other page, and nothing on this one is lost.
     */
    const look = () =>
        router.reload({
            only: ['booking', 'payBy', 'serverNow', 'consent', 'pay'],
            onStart: () => setLooking(true),
            onSuccess: () => {
                clear();
                setNotPaid(true);
            },
            onHttpException: ({ status }) => status < 500,
            onNetworkError: () => false,
            onFinish: () => setLooking(false),
        });

    const goWithTheWords = (leave: () => void) => {
        if (formFailed) {
            leave();
        } else {
            saveFirst(leave, () => setFormFailed(true));
        }
    };

    const go = (leave: () => void) => {
        setNotPaid(false);

        if (consent.state === 'due') {
            toConsent();

            return;
        }

        setVoiceFailed(false);

        if (voice.current?.hasUnsent()) {
            setWaiting(() => leave);
        } else {
            goWithTheWords(leave);
        }
    };

    const sendThenPay = () => {
        if (waiting === null || sending) {
            return;
        }

        const close = () => {
            setSending(false);
            setWaiting(null);
        };

        setSending(true);
        voice.current?.sendFirst(
            () => {
                close();
                goWithTheWords(waiting);
            },
            () => {
                close();
                setVoiceFailed(true);
            },
        );
    };

    return (
        <AccountCard title={t('booking_steps.pay.title')}>
            <p className="flex flex-wrap items-baseline justify-between gap-2 text-body text-text-primary">
                {t('booking_steps.pay.fee')}
                <MoneyText taka={booking.feeTaka} className="text-h2" />
            </p>
            <Rules rules={rules} />
            <OtherErrors errors={errors} fields={[]} />
            {formFailed ? (
                <Alert
                    tone="warning"
                    announce
                    title={t('booking_steps.pay.form_not_saved')}
                >
                    {t('booking_steps.pay.form_not_saved_body')}
                </Alert>
            ) : null}
            {voiceFailed ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('booking_steps.pay.unsent_failed')}
                />
            ) : null}
            <LostLine lost={lost} what="payment">
                {lost === 'server' ? (
                    <Button
                        variant="secondary"
                        loading={looking}
                        className={wrapButton}
                        onClick={look}
                    >
                        {t('booking_steps.failed.look')}
                    </Button>
                ) : null}
            </LostLine>
            {notPaid ? (
                <Alert
                    tone="info"
                    announce
                    title={t('booking_steps.failed.not_paid')}
                />
            ) : null}
            <LimitLine sending={busy} />
            {url === null ? (
                <p className="text-body text-text-primary">
                    {t('booking_steps.pay.patient_pays')}
                </p>
            ) : pay.kind === 'practice' ? (
                <div className="flex flex-col gap-3">
                    <p className="text-body text-text-secondary">
                        {t('booking_steps.pay.practice')}
                    </p>
                    <div className="flex flex-wrap gap-3">
                        <Button
                            loading={busy}
                            className={wrapButton}
                            onClick={() =>
                                go(() =>
                                    send(
                                        'post',
                                        url,
                                        { practice: 'paid' },
                                        { leaves: true },
                                    ),
                                )
                            }
                        >
                            {t('booking_steps.pay.practice_paid')}
                        </Button>
                        <Button
                            variant="secondary"
                            disabled={busy}
                            className={wrapButton}
                            onClick={() =>
                                go(() =>
                                    send(
                                        'post',
                                        url,
                                        { practice: 'failed' },
                                        { leaves: true },
                                    ),
                                )
                            }
                        >
                            {t('booking_steps.pay.practice_failed')}
                        </Button>
                    </div>
                </div>
            ) : (
                <Button
                    className={`${wrapButton} self-start`}
                    onClick={() =>
                        go(() => leaveNow(() => window.location.assign(url)))
                    }
                >
                    {t('booking_steps.pay.go')}
                </Button>
            )}
            <ConfirmDialog
                open={waiting !== null}
                onOpenChange={() => setWaiting(null)}
                icon={Mic}
                title={t('booking_steps.pay.unsent_title')}
                description={t('booking_steps.pay.unsent_body')}
                confirmLabel={t('booking_steps.pay.unsent_send')}
                other={{
                    label: t('booking_steps.pay.unsent_without'),
                    onPress: () => {
                        setWaiting(null);

                        if (waiting !== null) {
                            goWithTheWords(waiting);
                        }
                    },
                }}
                cancelLabel={t('booking_steps.pay.unsent_back')}
                busy={sending}
                onConfirm={sendThenPay}
            />
        </AccountCard>
    );
}

/** An unpaid time goes back at once and costs nothing (decision 30). */
function LetGo({ cancel }: { cancel: CancelOffer }) {
    const { t } = useI18n();
    const [asking, setAsking] = useState(false);
    const { busy, lost, errors, clear, send } = useSend();

    return (
        <div>
            <Button
                variant="ghost"
                className={wrapButton}
                onClick={() => {
                    clear();
                    setAsking(true);
                }}
            >
                {t('booking_steps.let_go.button')}
            </Button>
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                tone="danger"
                title={t('booking_steps.let_go.title')}
                description={t('booking_steps.let_go.body')}
                confirmLabel={t('booking_steps.let_go.button')}
                cancelLabel={t('booking_steps.let_go.keep')}
                busy={busy}
                onConfirm={() =>
                    send(
                        'post',
                        cancel.url,
                        {
                            share_bp: cancel.shareBp,
                            version: null,
                        },
                        { leaves: true },
                    )
                }
            >
                <OtherErrors errors={errors} fields={[]} />
                <LostLine lost={lost} what="try_again" />
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </div>
    );
}
