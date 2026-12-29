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
import { ConsentSection } from '@/kit/booking/consent-section';
import { HelpInWindow } from '@/kit/booking/help-now';
import { HoldClock, useHeldSeconds } from '@/kit/booking/hold-clock';
import { IntakeSection } from '@/kit/booking/intake-section';
import type {
    IntakeHandle,
    SaveOptions,
    Waiting,
} from '@/kit/booking/intake-section';
import { LeaveGuard, useLeaveGuard } from '@/kit/booking/leave-guard';
import type { Unsaved } from '@/kit/booking/leave-guard';
import { useLeaveWords } from '@/kit/booking/leave-words';
import { LostLine } from '@/kit/booking/lost-line';
import { useFocusOnNews } from '@/kit/booking/news-focus';
import { usePayDesk } from '@/kit/booking/pay-desk';
import type { PayDesk, PayStep } from '@/kit/booking/pay-desk';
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
    const isPaying = desk.phase === 'paying';
    // Not while a payment is out, nor while nobody knows what became of one: then there is only to wait, or to look.
    const isOver = hasRunOut && !isPaying && desk.doubt === null;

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
                {/* While the payment is on its way nothing else can be pressed or typed: the page that comes would take it away. */}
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
                        {/* Not while there is something to look at first. */}
                        {isPaying ||
                        desk.doubt !== null ||
                        desk.ended === 'changed' ? null : (
                            <LetGo cancel={props.cancel} />
                        )}
                    </>
                )}
            </div>
        </AuthWorkArea>
    );
}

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

type SaveWords = (waiting: Waiting, options?: SaveOptions) => void;

function TimeIsOver({
    timesUrl,
    saveFirst,
}: {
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
                {t('booking_steps.over.body')}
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
    /** The button that was pressed while a recording is not sent. The question about it is open. */
    const [asksAbout, setAsksAbout] = useState<
        Parameters<PayDesk['press']>[0] | null
    >(null);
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

    const press = (how: Parameters<PayDesk['press']>[0]) => {
        desk.clear();

        if (consent.state === 'due') {
            toConsent();
        } else if (voice.current?.hasUnsent()) {
            setAsksAbout(how);
        } else {
            desk.press(how, lastWords);
        }
    };

    /** An answer to the question is a new press on "Pay". The window has to be gone: an open one ends every wish. */
    const answer = (steps: PayStep[]) => {
        if (asksAbout !== null) {
            flushSync(() => setAsksAbout(null));
            desk.press(asksAbout, steps);
        }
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
            ) : pay.kind === 'practice' ? (
                <div className="flex flex-col gap-3">
                    <p className="text-body text-text-secondary">
                        {t('booking_steps.pay.practice')}
                    </p>
                    <div className="flex flex-wrap gap-3">
                        <Button
                            loading={busy}
                            disabled={isShut}
                            className={wrapButton}
                            onClick={() => press('paid')}
                        >
                            {t('booking_steps.pay.practice_paid')}
                        </Button>
                        <Button
                            variant="secondary"
                            disabled={busy || isShut}
                            className={wrapButton}
                            onClick={() => press('failed')}
                        >
                            {t('booking_steps.pay.practice_failed')}
                        </Button>
                    </div>
                </div>
            ) : (
                <Button
                    loading={busy}
                    disabled={isShut}
                    className={`${wrapButton} self-start`}
                    onClick={() => press('go')}
                >
                    {t('booking_steps.pay.go')}
                </Button>
            )}
            <PayNews desk={desk} unsaved={unsaved} />
            <ConfirmDialog
                open={asksAbout !== null}
                onOpenChange={() => setAsksAbout(null)}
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

/** What happens to the press on "Pay", beside its button. Below it, so that a double press does not fall on "Stop". */
function PayNews({ desk, unsaved }: { desk: PayDesk; unsaved: Unsaved }) {
    const { t } = useI18n();
    const { phase, ended, doubt, errors } = desk;
    // Said only for as long as it is so.
    const isTrue =
        (ended !== 'words' || unsaved.words) &&
        ((ended !== 'recording' && ended !== 'recording_lost') ||
            unsaved.recording);
    const told =
        phase !== 'idle'
            ? phase
            : ended !== null
              ? isTrue
                  ? ended
                  : null
              : Object.keys(errors).length > 0
                ? 'refused'
                : null;
    const news = useFocusOnNews(told);

    return (
        <>
            <div
                ref={news}
                tabIndex={-1}
                // As high in every state: else "Let this time go" moves up under the second press of a double press on "Stop".
                className="flex min-h-28 scroll-mt-24 scroll-mb-6 flex-col items-start gap-3 outline-none empty:hidden"
            >
                {told === 'saving' || told === 'paying' ? (
                    <p
                        role="status"
                        className="text-body-strong text-text-primary"
                    >
                        {t(`booking_steps.pay.${told}`)}
                    </p>
                ) : null}
                {told === 'saving' ? (
                    <Button variant="secondary" onClick={desk.stop}>
                        {t('booking_steps.pay.stop')}
                    </Button>
                ) : null}
                {told === 'refused' ? (
                    <OtherErrors errors={errors} fields={[]} />
                ) : null}
                {told === 'stopped' || told === 'by_page' ? (
                    <Alert
                        tone="info"
                        announce
                        title={t(
                            told === 'stopped'
                                ? 'booking_steps.pay.stopped'
                                : 'booking_steps.pay.stopped_by_page',
                        )}
                    />
                ) : null}
                {told === 'changed' ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_steps.pay.changed')}
                    >
                        <div className="flex flex-col items-start gap-3">
                            <p>{t('booking_steps.pay.changed_body')}</p>
                            <LookButton
                                desk={desk}
                                label={t('booking_steps.failed.look_let_go')}
                            />
                        </div>
                    </Alert>
                ) : null}
                {told === 'not_paid' ? (
                    <Alert
                        tone="info"
                        announce
                        title={t('booking_steps.failed.not_paid')}
                    />
                ) : null}
                {told === 'words' ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_steps.pay.form_not_saved')}
                    >
                        {t('booking_steps.pay.form_not_saved_body')}
                    </Alert>
                ) : null}
                {told === 'recording' ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('booking_steps.pay.unsent_failed')}
                    />
                ) : null}
                {told === 'recording_lost' ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_steps.pay.unsent_unknown')}
                    />
                ) : null}
            </div>
            {phase === 'idle' && doubt === 'left' ? (
                // Said in full at the top. "Back" of the browser opens the page where it was left, and that is here.
                <Alert tone="warning" title={t('booking_steps.pay.left')} />
            ) : null}
            {phase === 'idle' && doubt !== 'left' ? (
                <LostLine lost={doubt} what="payment">
                    <LookButton
                        desk={desk}
                        label={t('booking_steps.failed.look')}
                    />
                </LostLine>
            ) : null}
        </>
    );
}

/** The way to find out what became of a payment: when it is paid or over, another page comes. */
function LookButton({ desk, label }: { desk: PayDesk; label: string }) {
    const { look, looking } = useLook();

    return (
        <Button
            variant="secondary"
            loading={looking}
            className={wrapButton}
            onClick={() => look(desk.settle)}
        >
            {label}
        </Button>
    );
}

/** The booking was opened again in the window that sent a payment and never saw its answer. At the top: whoever comes back reads it. */
function LeftWhilePaying({ desk }: { desk: PayDesk }) {
    const { t } = useI18n();

    return (
        <Alert tone="warning" title={t('booking_steps.pay.left')}>
            <div className="flex flex-col items-start gap-3">
                <p>{t('booking_steps.pay.left_body')}</p>
                <LookButton
                    desk={desk}
                    label={t('booking_steps.failed.look')}
                />
            </div>
        </Alert>
    );
}

/** An unpaid time goes back at once and costs nothing (decision 30). */
function LetGo({ cancel }: { cancel: CancelOffer }) {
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
                {t('booking_steps.let_go.button')}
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
                {lostLine}
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </div>
    );
}
