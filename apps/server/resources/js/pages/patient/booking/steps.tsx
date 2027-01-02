// The steps after a time was picked, on one page (plan-WP-12 decisions 16, 23, 24, 25, 27): what is held and how long, the form,
// the recording, the yes, and paying. Nothing here but the yes stands between a patient and paying: the form and the recording
// can be finished until the consult begins.
//
// The document title is one fixed word (types/booking-pages.d.ts): a family shares the phone and its history.
import { Head, Link, router } from '@inertiajs/react';
import { CalendarClock, Mic, Siren } from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode, RefObject } from 'react';
import { flushSync } from 'react-dom';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { BeingChecked } from '@/kit/booking/being-checked';
import { isDocumentOfBack, useCameBack } from '@/kit/booking/came-back';
import { ConsentSection } from '@/kit/booking/consent-section';
import { HelpInWindow } from '@/kit/booking/help-now';
import { useHeldSeconds } from '@/kit/booking/held-seconds';
import { HoldClock } from '@/kit/booking/hold-clock';
import { IntakeSection } from '@/kit/booking/intake-section';
import type {
    IntakeHandle,
    SaveOptions,
    Waiting,
} from '@/kit/booking/intake-section';
import { LeaveGuard, useLeaveGuard } from '@/kit/booking/leave-guard';
import { useLeaveWords } from '@/kit/booking/leave-words';
import { LineRules } from '@/kit/booking/line-rules';
import { LostLine } from '@/kit/booking/lost-line';
import { usePayDesk } from '@/kit/booking/pay-desk';
import type { PayDesk, PayStep } from '@/kit/booking/pay-desk';
import { LeftWhilePaying, PayNews } from '@/kit/booking/pay-news';
import { useLook } from '@/kit/booking/use-look';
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
    const words = useLeaveWords();

    return (
        <LeaveGuard words={words}>
            <Steps {...props} />
        </LeaveGuard>
    );
}

function Steps(props: BookingStepsPage) {
    const { t } = useI18n();
    const form = useRef<IntakeHandle>(null);
    const voice = useRef<VoiceHandle>(null);
    const consent = useRef<HTMLDivElement>(null);
    /** "Pay" was pressed before the yes was given. */
    const [asksYes, setAsksYes] = useState(false);
    const hasRunOut = useHeldSeconds(props.payBy, props.serverNow) === 0;
    const desk = usePayDesk(props.pay, hasRunOut);
    /** The page with the sum is on its way, and it takes this one away. */
    const isPaying = desk.phase === 'opening';
    const { look } = useLook();

    // Back from the bank by way of the page with the sum: this window has never heard the time that stands in the history.
    useCameBack(() => {
        if (isDocumentOfBack()) {
            look(() => {});
        }
    });

    // Not while the next page is on its way, nor while nobody knows what became of one: then there is only to wait, or to look.
    const isOver = hasRunOut && !isPaying && desk.doubt === null;
    /** Money for it may buy it yet: no clock, and nothing to pay until that is decided. */
    const isChecked = props.checkedUntil !== null;

    /** Leaves the page only when the typed words are safe, or when the person says so. */
    const saveFirst: SaveWords = (waiting, options) => {
        if (form.current === null) {
            waiting.next(false);
        } else {
            form.current.saveFirst(waiting, options);
        }
    };

    return (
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
                {desk.doubt === 'left' ? <LeftWhilePaying desk={desk} /> : null}
                <Held booking={props.booking} isOver={isOver || isChecked}>
                    {props.checkedUntil === null ? (
                        <HoldClock
                            payBy={props.payBy}
                            serverNow={props.serverNow}
                        />
                    ) : (
                        <BeingChecked until={props.checkedUntil} />
                    )}
                    {isOver && !isChecked ? (
                        <TimeIsOver
                            kind={kindOf(props.booking)}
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
                {/* While the page with the sum is on its way nothing else can be pressed or typed: the page that comes would take it away. */}
                <fieldset disabled={isPaying} className="contents">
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
                            isLeaving={isPaying}
                            // A form that is not complete stays as it is, and the recording goes all the same.
                            saveWords={(waiting) =>
                                saveFirst(waiting, { isQuiet: true })
                            }
                        />
                    )}
                    {isOver ? null : (
                        <ConsentSection
                            ref={consent}
                            step={props.consent}
                            isAskedFirst={asksYes}
                        />
                    )}
                </fieldset>
                {isOver ? null : (
                    <>
                        {isChecked ? null : (
                            <PayCard
                                {...props}
                                desk={desk}
                                hasRunOut={hasRunOut}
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
                        )}
                        {/* Not while there is something to look at first. */}
                        {isPaying ||
                        desk.doubt !== null ||
                        desk.ended === 'changed' ? null : (
                            <LetGo
                                cancel={props.cancel}
                                kind={kindOf(props.booking)}
                            />
                        )}
                    </>
                )}
            </div>
        </AuthWorkArea>
    );
}

/** "A doctor now" holds no time and has no doctor yet, so its words are others: `booking_steps.now.*`. */
const kindOf = (booking: BookingFacts): '' | 'now.' =>
    booking.startsAt === null ? 'now.' : '';

function Held({
    booking,
    isOver,
    children,
}: {
    booking: BookingFacts;
    isOver: boolean;
    children: ReactNode;
}) {
    const { t } = useI18n();
    const { doctor } = booking;
    const kind = kindOf(booking);

    return (
        <AccountCard
            title={t(
                isOver
                    ? `booking_steps.${kind}held.title_over`
                    : `booking_steps.${kind}held.title`,
            )}
        >
            <div className="flex min-w-0 flex-col gap-1">
                <p className="text-h2 break-words text-text-primary">
                    {[doctor.title, doctor.name].filter(Boolean).join(' ') ||
                        t(`booking_steps.${kind}held.doctor`)}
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

type SaveWords = (waiting: Waiting, options?: SaveOptions) => void;

function TimeIsOver({
    kind,
    timesUrl,
    saveFirst,
}: {
    kind: ReturnType<typeof kindOf>;
    timesUrl: string;
    saveFirst: SaveWords;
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
                {t(`booking_steps.${kind}over.body`)}
            </p>
            {failed ? (
                <Alert
                    tone="warning"
                    announce
                    title={t('booking_steps.over.not_saved')}
                />
            ) : null}
            <LostLine lost={lost ? 'line' : null} what="next_page" />
            <Button
                loading={busy}
                className={wrapButton}
                onClick={() =>
                    failed
                        ? leaveTheWords()
                        : saveFirst({
                              next: () => {
                                  leave();

                                  return true;
                              },
                              failed: () => setFailed(true),
                              dropped: () => {},
                          })
                }
            >
                {t(
                    failed
                        ? 'booking_steps.over.leave'
                        : `booking_steps.${kind}over.times`,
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

    if (rules.line !== null) {
        return <LineRules rules={rules.line} />;
    }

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
    desk,
    hasRunOut,
    saveFirst,
    voice,
    toConsent,
}: Omit<BookingStepsPage, 'voice'> & {
    desk: PayDesk;
    /** Seen only while nobody knows what became of a payment: then there is nothing to press but "Look". */
    hasRunOut: boolean;
    saveFirst: SaveWords;
    voice: RefObject<VoiceHandle | null>;
    toConsent: () => void;
}) {
    const { t } = useI18n();
    const { unsaved } = useLeaveGuard();
    /** "Pay" was pressed while a recording is not sent. The question about it is open. */
    const [asks, setAsks] = useState(false);
    const busy = desk.phase !== 'idle';
    const isShut = hasRunOut || desk.ended === 'changed';

    const words = (isQuiet: boolean): PayStep => ({
        fails: 'words',
        run: ({ next, failed, dropped }) =>
            saveFirst(
                { next, failed: isQuiet ? () => next(false) : failed, dropped },
                { isQuiet, isAnswered: true },
            ),
    });
    const recording: PayStep = {
        fails: 'recording',
        run: (answer) =>
            voice.current === null
                ? answer.next(false)
                : voice.current.sendFirst(answer),
    };
    const lastWords = desk.knowsWords ? [] : [words(false)];

    const press = () => {
        desk.clear();

        if (consent.state === 'due') {
            toConsent();
        } else if (voice.current?.hasUnsent()) {
            setAsks(true);
        } else {
            desk.press('go', lastWords);
        }
    };

    /** An answer to the question is a new press on "Pay". The window has to be gone: an open one ends every wish. */
    const answer = (steps: PayStep[]) => {
        flushSync(() => setAsks(false));
        desk.press('go', steps);
    };

    return (
        <AccountCard title={t('booking_steps.pay.title')}>
            <p className="flex flex-wrap items-baseline justify-between gap-2 text-body text-text-primary">
                {t('booking_steps.pay.fee')}
                <MoneyText taka={booking.feeTaka} className="text-h2" />
            </p>
            <Rules rules={rules} />
            <LimitLine sending={busy} takesFocus />
            {pay.url === null ? (
                <p className="text-body text-text-primary">
                    {t('booking_steps.pay.patient_pays')}
                </p>
            ) : (
                <Button
                    loading={busy}
                    disabled={isShut}
                    className={`${wrapButton} self-start`}
                    onClick={press}
                >
                    {t('booking_steps.pay.go')}
                </Button>
            )}
            <PayNews desk={desk} unsaved={unsaved} />
            <ConfirmDialog
                open={asks}
                onOpenChange={setAsks}
                icon={Mic}
                title={t('booking_steps.pay.unsent_title')}
                description={t('booking_steps.pay.unsent_body')}
                confirmLabel={t('booking_steps.pay.unsent_send')}
                other={{
                    label: t('booking_steps.pay.unsent_without'),
                    onPress: () => answer(lastWords),
                }}
                cancelLabel={t('booking_steps.pay.unsent_back')}
                onConfirm={() =>
                    // The words first: when the held time is over, the answer to the recording is another page.
                    answer([words(true), recording, ...lastWords])
                }
            />
        </AccountCard>
    );
}

/** An unpaid time goes back at once and costs nothing (decision 30). */
function LetGo({
    cancel,
    kind,
}: {
    cancel: CancelOffer;
    kind: ReturnType<typeof kindOf>;
}) {
    const { t } = useI18n();
    const [asking, setAsking] = useState(false);
    const { busy, lost, errors, clear, send } = useSend();
    const { look, looking } = useLook();
    /** It may be gone. The page of the booking shows it then. */
    const lookNow = () =>
        look(() => {
            clear();
            setAsking(false);
        });
    const lostLine = (
        <LostLine lost={lost} what="let_go">
            <Button
                variant="secondary"
                loading={looking}
                className={wrapButton}
                onClick={lookNow}
            >
                {t('booking_steps.failed.look_let_go')}
            </Button>
        </LostLine>
    );

    return (
        <div className="flex flex-col gap-3">
            {asking ? null : lostLine}
            <Button
                variant="ghost"
                className={`${wrapButton} self-start`}
                onClick={() => {
                    clear();
                    setAsking(true);
                }}
            >
                {t(`booking_steps.${kind}let_go.button`)}
            </Button>
            <ConfirmDialog
                open={asking}
                onOpenChange={(open) => {
                    setAsking(open);

                    // "Keep it" after a lost answer: the page may not go on saying that the time is kept.
                    if (!open && lost !== null) {
                        lookNow();
                    }
                }}
                tone="danger"
                title={t(`booking_steps.${kind}let_go.title`)}
                description={t(`booking_steps.${kind}let_go.body`)}
                confirmLabel={t(`booking_steps.${kind}let_go.button`)}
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
                {lostLine}
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </div>
    );
}
