// WB-22, PA-34 to PA-37: one consult (plan-WP-12 decisions 28 to 31). Everybody who may open it sees when, with whom and its state.
// What only the patient's side may know and do stands in the group `own`, which is not there for a reader.
//
// Every number of money on this page was worked out by the server. The share that is shown goes back with the cancel, so nobody gets
// less than they read; the version goes back with a move and a cancel, so nobody changes a booking they have not seen.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { BeingChecked } from '@/kit/booking/being-checked';
import { NotHeld } from '@/kit/booking/call-not-held';
import {
    CancelDialog,
    CancelWords,
    isPaidByViewer,
} from '@/kit/booking/cancel-dialog';
import { ConsentSection } from '@/kit/booking/consent-section';
import { IntakeSection } from '@/kit/booking/intake-section';
import { LeaveGuard } from '@/kit/booking/leave-guard';
import { useLeaveWords } from '@/kit/booking/leave-words';
import { LineRules } from '@/kit/booking/line-rules';
import { RefundLine } from '@/kit/booking/refund-line';
import { SlotPicker } from '@/kit/booking/slot-picker';
import { VoiceRecorder } from '@/kit/booking/voice-recorder';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { DateText, MoneyText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { formatDateTime, formatNumber, formatShare } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { Lost } from '@/kit/booking/use-send';
import { keepPage } from '@/lib/keeps-page';
import { useNextPage } from '@/lib/next-page';
import { useOtherPageAtTop } from '@/lib/open-at-top';
import type {
    ActedBy,
    BookingOwnPart,
    BookingShowPage,
    CancelRules,
    DoctorActed,
    EarlierTime,
    MoveOffer,
} from '@/types/booking-pages';

import { BookingBadge, DoctorLine, ModeText, When } from './parts';

const MOVE_ID = 'another-time';

type Data = Record<string, string | number | null>;
type Done = 'moved' | 'cancelled';
type Send = (what: Done, url: string, data: Data, close: () => void) => void;

/** One write at a time, and what became of it. When the line dies or the server fails nobody knows whether the write arrived: `lost` says so, and the page can be asked again. */
function useWrite() {
    const nextPage = useNextPage();
    const otherAtTop = useOtherPageAtTop();
    const [busy, setBusy] = useState(false);
    const [lost, setLost] = useState<Lost | null>(null);
    const [done, setDone] = useState<Done | null>(null);
    // The same refusal can come twice: the count makes the second one news too.
    const [answers, setAnswers] = useState(0);
    // Neither of the two writes has a text field, so the words of a refused field stand with the others at the top.
    const [refused, setRefused] = useState<string | undefined>();

    const send: Send = (what, url, data, close) => {
        if (busy) {
            return;
        }
        let worked = false;
        setLost(null);
        setRefused(undefined);
        setDone(null);
        router.post(
            url,
            data,
            nextPage(
                keepPage(
                    {
                        preserveState: keepUnlessStale,
                        onStart: () => setBusy(true),
                        onSuccess: () => {
                            worked = true;
                        },
                        onError: (errors) =>
                            setRefused(Object.values(errors).find(Boolean)),
                        // Together with the closing of the dialog: while it is open it holds the focus.
                        onFinish: () => {
                            setBusy(false);
                            setDone(worked ? what : null);
                            setAnswers((count) => count + 1);
                            close();
                        },
                        onNetworkError: () => {
                            setLost('line');

                            return false;
                        },
                    },
                    () => setLost('server'),
                ),
            ),
        );
    };

    return {
        busy,
        lost,
        done,
        refused,
        answers,
        send,
        /** Only a part is asked for: when that fails too, no other page comes, and nothing typed on this one is lost. */
        look: () =>
            router.reload({
                only: [
                    'booking',
                    'doctorCannotCome',
                    'callNotHeld',
                    'earlier',
                    'own',
                ],
                onSuccess: (page) => {
                    setLost(null);
                    otherAtTop(page);
                },
                onHttpException: ({ status }) => status < 500,
                onNetworkError: () => false,
            }),
    };
}

export default function BookingShow(props: BookingShowPage) {
    const { t } = useI18n();
    const leaveWords = useLeaveWords();
    const { booking, own } = props;
    const { stale_write: stale, let_go: notLetGo } = usePageErrors() as Record<
        string,
        string | undefined
    >;
    const { busy, lost, done, refused, answers, send, look } = useWrite();
    const [cancelling, setCancelling] = useState(false);
    const news = useRef<HTMLDivElement>(null);
    const title = t('booking_mine.show.title');
    // The form and the recording on this page show their own refusals. A stale save starts the page again, so only its props know it.
    // "Let this time go" of the page before this one, when it was paid meanwhile (BookingProblem::alreadyPaid), has a field of its own.
    const refusal = refused ?? stale ?? notLetGo;

    useEffect(() => {
        if (refusal !== undefined || lost !== null || done !== null) {
            news.current?.scrollIntoView?.({ block: 'center' });
            // The button that was pressed is gone or closed by now: the reading goes on at the answer.
            news.current?.focus({ preventScroll: true });
        }
    }, [refusal, lost, done, answers]);

    return (
        <LeaveGuard words={leaveWords}>
            <AuthWorkArea
                surface="patient_web"
                title={title}
                activeKey="bookings"
                actingFor={
                    props.barName === null ? null : (
                        <ActingForPersonBar name={props.barName} />
                    )
                }
            >
                <Head title={title} />
                <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                    <Link
                        href={props.listUrl}
                        className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <Icon icon={ArrowLeft} size="sm" />
                        {t('booking_mine.show.back')}
                    </Link>
                    <div
                        ref={news}
                        tabIndex={-1}
                        className="flex flex-col gap-4 outline-none empty:hidden"
                    >
                        {done === null ? null : (
                            <Alert
                                tone="success"
                                announce
                                title={t(`booking_mine.done.${done}`)}
                            />
                        )}
                        {refusal === undefined ? null : (
                            <Alert tone="danger" announce title={refusal}>
                                {refusal === notLetGo && own?.cancel ? (
                                    <p>
                                        <CancelWords
                                            offer={own.cancel}
                                            feeTaka={booking.feeTaka}
                                        />
                                    </p>
                                ) : null}
                            </Alert>
                        )}
                        {lost === null ? null : (
                            <Alert
                                tone="warning"
                                announce
                                title={t(
                                    lost === 'line'
                                        ? 'booking_mine.lost.title'
                                        : 'booking_mine.lost.failed',
                                )}
                            >
                                <Button
                                    variant="secondary"
                                    className={wrapButton}
                                    onClick={look}
                                >
                                    {t('booking_mine.lost.look')}
                                </Button>
                            </Alert>
                        )}
                        <LimitLine sending={busy} />
                    </div>
                    {own?.waitUrl ? (
                        <Alert tone="info" title={t('booking_mine.wait.title')}>
                            <Button asChild className={wrapButton}>
                                <Link href={own.waitUrl}>
                                    {t('booking_mine.wait.open')}
                                </Link>
                            </Button>
                        </Alert>
                    ) : null}
                    {props.callNotHeld ? (
                        <NotHeld
                            call={props.callNotHeld}
                            doctorUrl={own?.bookAgainUrl ?? null}
                        />
                    ) : null}
                    {own?.checkedUntil ? (
                        <BeingChecked until={own.checkedUntil} />
                    ) : null}
                    {own?.doctorActed ? (
                        <Acted acted={own.doctorActed} />
                    ) : null}
                    {/* An offer is one question; the other ways on follow when it is answered. */}
                    {props.doctorCannotCome &&
                    own?.doctorActed?.kind !== 'offer' ? (
                        <DoctorOut
                            own={own}
                            feeTaka={booking.feeTaka}
                            onCancel={() => setCancelling(true)}
                        />
                    ) : null}
                    <AccountCard>
                        <div className="flex flex-wrap items-center gap-2">
                            <BookingBadge
                                status={booking.status}
                                isOver={(own?.bookAgainUrl ?? null) !== null}
                                isNotHeld={props.callNotHeld !== null}
                            />
                        </div>
                        <DoctorLine booking={booking} headingLevel={2} />
                        <dl className="grid min-w-0 gap-4 sm:grid-cols-2">
                            {booking.startsAt === null ? null : (
                                <Fact label={t('booking_mine.show.when')}>
                                    <When
                                        from={booking.startsAt}
                                        to={booking.endsAt}
                                    />
                                </Fact>
                            )}
                            <Fact label={t('booking_mine.show.mode')}>
                                <ModeText mode={booking.mode} />
                            </Fact>
                            <Fact label={t('booking_mine.show.label')}>
                                {t(`booking.label.${booking.label}`)}
                            </Fact>
                            <Fact label={t('booking_mine.show.fee')}>
                                <MoneyText taka={booking.feeTaka} />
                            </Fact>
                            <Fact label={t('booking_mine.show.number')}>
                                {booking.number}
                            </Fact>
                            {booking.helpedBy === undefined ? null : (
                                <Fact label={t('booking_mine.show.helped_by')}>
                                    {booking.helpedBy}
                                </Fact>
                            )}
                        </dl>
                        {own?.callUrl ? (
                            <Button
                                asChild
                                className={`${wrapButton} self-start`}
                            >
                                <a href={own.callUrl}>
                                    {t('booking_mine.show.call')}
                                </a>
                            </Button>
                        ) : null}
                        {own?.callClosed ? (
                            <Alert tone="info" title={own.callClosed} />
                        ) : null}
                        {own?.recordingUrl ? (
                            <Button
                                asChild
                                variant="secondary"
                                className={`${wrapButton} self-start`}
                            >
                                <a href={own.recordingUrl}>
                                    {t('booking_mine.show.recording')}
                                </a>
                            </Button>
                        ) : null}
                        {own?.reviewUrl ? (
                            <Button
                                asChild
                                variant="secondary"
                                className={`${wrapButton} self-start`}
                            >
                                <Link href={own.reviewUrl}>
                                    {t('booking_mine.show.review')}
                                </Link>
                            </Button>
                        ) : null}
                        {own === undefined ? null : <WhoDid own={own} />}
                    </AccountCard>
                    {own?.refund ? (
                        <AccountCard title={t('booking_mine.refund.title')}>
                            <RefundLine
                                refund={own.refund}
                                feeTaka={booking.feeTaka}
                            />
                        </AccountCard>
                    ) : null}
                    {own?.formClosed ? (
                        <Alert tone="info" title={own.formClosed} />
                    ) : null}
                    {own?.intake ? (
                        <IntakeSection
                            step={own.intake}
                            readers={own.readers}
                        />
                    ) : null}
                    {own?.voice ? <VoiceRecorder step={own.voice} /> : null}
                    {own?.consent ? (
                        <ConsentSection step={own.consent} />
                    ) : null}
                    {own?.move ? (
                        <MoveCard
                            offer={own.move}
                            version={own.version}
                            busy={busy}
                            send={send}
                        />
                    ) : null}
                    {own?.cancel ? (
                        <AccountCard title={t('booking_mine.cancel.title')}>
                            <p className="text-body text-text-primary">
                                <CancelWords
                                    offer={own.cancel}
                                    feeTaka={booking.feeTaka}
                                />
                            </p>
                            <Button
                                variant="secondary"
                                className={`${wrapButton} self-start`}
                                disabled={busy}
                                onClick={() => setCancelling(true)}
                            >
                                {t('booking_mine.cancel.open')}
                            </Button>
                            <Rules rules={own.rules} />
                        </AccountCard>
                    ) : null}
                    {props.earlier.length > 0 ? (
                        <Earlier times={props.earlier} />
                    ) : null}
                    {own?.bookAgainUrl && !props.callNotHeld?.body ? (
                        <Button asChild className={`${wrapButton} self-start`}>
                            <Link href={own.bookAgainUrl}>
                                {t('booking_mine.show.book_again')}
                            </Link>
                        </Button>
                    ) : null}
                </div>
                {own?.cancel ? (
                    <CancelDialog
                        offer={own.cancel}
                        feeTaka={booking.feeTaka}
                        open={cancelling}
                        onOpenChange={setCancelling}
                        busy={busy}
                        onConfirm={(refundTo) => {
                            if (own.cancel) {
                                send(
                                    'cancelled',
                                    own.cancel.url,
                                    {
                                        share_bp: own.cancel.shareBp,
                                        refund_to: refundTo,
                                        version: own.version,
                                    },
                                    () => setCancelling(false),
                                );
                            }
                        }}
                    />
                ) : null}
            </AuthWorkArea>
        </LeaveGuard>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <dt className="text-small text-text-secondary">{label}</dt>
            <dd className="text-body break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}

/** What the doctor's side did, in one fixed sentence (plan-WP-19 decision 19): never why. */
function Acted({ acted }: { acted: DoctorActed }) {
    const { t } = useI18n();
    const { kind, url } = acted;

    return (
        <Alert
            tone={kind === 'cancelled' ? 'info' : 'warning'}
            title={t(`booking_mine.acted.${kind}`)}
        >
            <div className="flex flex-col items-start gap-3">
                <p>{t(`booking_mine.acted.${kind}_body`)}</p>
                {url === null ? null : (
                    <Button asChild className={wrapButton}>
                        <Link href={url}>
                            {t(`booking_mine.acted.${kind}_open`)}
                        </Link>
                    </Button>
                )}
            </div>
        </Alert>
    );
}

/** "Your doctor cannot come" (decision 31): two ways on for the side, the plain fact for a reader. */
function DoctorOut({
    own,
    feeTaka,
    onCancel,
}: {
    own?: BookingOwnPart;
    feeTaka: number;
    onCancel: () => void;
}) {
    const { t } = useI18n();
    const canMove = (own?.move?.url ?? null) !== null;
    const canCancel = (own?.cancel ?? null) !== null;
    const feeWords = isPaidByViewer(own?.cancel?.paidBy ?? null)
        ? t('booking_mine.doctor_out.money')
        : t('booking_mine.doctor_out.money_other');

    return (
        <Alert tone="warning" title={t('booking_mine.doctor_out.title')}>
            {canMove || canCancel ? (
                <div className="flex flex-col gap-3">
                    <p>
                        {t('booking_mine.doctor_out.choose')}
                        {feeTaka > 0 ? ` ${feeWords}` : null}
                    </p>
                    <div className="flex flex-wrap gap-3">
                        {canMove ? (
                            <Button asChild className={wrapButton}>
                                <a href={`#${MOVE_ID}`}>
                                    {t('booking_mine.doctor_out.move')}
                                </a>
                            </Button>
                        ) : null}
                        {canCancel ? (
                            <Button
                                variant="secondary"
                                className={wrapButton}
                                onClick={onCancel}
                            >
                                {t('booking_mine.cancel.open')}
                            </Button>
                        ) : null}
                    </div>
                </div>
            ) : null}
        </Alert>
    );
}

function WhoDid({ own }: { own: BookingOwnPart }) {
    const { t } = useI18n();
    const words = (what: 'booked' | 'moved' | 'cancelled', by: ActedBy) =>
        by.name === null
            ? t(`booking_mine.by.${what}.${by.who}`)
            : t(`booking_mine.by.${what}.name`, { name: by.name });

    return (
        <ul className="flex flex-col gap-1 text-small text-text-secondary">
            <li>{words('booked', own.bookedBy)}</li>
            {own.movedBy ? <li>{words('moved', own.movedBy)}</li> : null}
            {own.cancelledBy ? (
                <li>{words('cancelled', own.cancelledBy)}</li>
            ) : null}
        </ul>
    );
}

function MoveCard({
    offer,
    version,
    busy,
    send,
}: {
    offer: MoveOffer;
    version: string;
    busy: boolean;
    send: Send;
}) {
    const { t, digits, grouping } = useI18n();
    const { url } = usePage();
    const nextPage = useNextPage();
    const [picked, setPicked] = useState<string | null>(null);
    const [asking, setAsking] = useState(false);
    const time = offer.times.find((one) => one.id === picked) ?? null;
    const nothingFree = offer.days.every((one) => one.free === 0);

    return (
        <div id={MOVE_ID} tabIndex={-1} className="scroll-mt-24 outline-none">
            <AccountCard title={t('booking_mine.move.title')}>
                {offer.url === null ? (
                    <p className="text-body text-text-primary">
                        {offer.movesLeft === 0
                            ? t('booking_mine.move.no_more')
                            : t('booking_mine.move.too_late')}
                    </p>
                ) : (
                    <>
                        <p className="text-body text-text-primary">
                            {offer.movesLeft === null || offer.until === null
                                ? t('booking_mine.move.free')
                                : t(
                                      offer.movesLeft === 1
                                          ? 'booking_mine.move.once'
                                          : 'booking_mine.move.left',
                                      {
                                          count: formatNumber(offer.movesLeft, {
                                              digits,
                                              grouping,
                                          }),
                                          until: formatDateTime(offer.until, {
                                              digits,
                                              grouping,
                                          }),
                                      },
                                  )}
                        </p>
                        {nothingFree ? (
                            <p className="text-body text-text-primary">
                                {t('booking_mine.move.nothing_free')}
                            </p>
                        ) : (
                            <SlotPicker
                                day={offer.day}
                                days={offer.days}
                                times={offer.times}
                                value={time?.id ?? null}
                                disabled={busy}
                                onPick={setPicked}
                                onDay={(day) =>
                                    router.get(
                                        url.split('?')[0],
                                        { day },
                                        nextPage({
                                            preserveState: true,
                                            replace: true,
                                        }),
                                    )
                                }
                            />
                        )}
                        <Button
                            className={`${wrapButton} self-start`}
                            disabled={time === null || busy}
                            onClick={() => setAsking(true)}
                        >
                            {t('booking_mine.move.open')}
                        </Button>
                        <ConfirmDialog
                            open={asking && time !== null}
                            onOpenChange={setAsking}
                            title={t('booking_mine.move.ask')}
                            description={
                                time === null ? null : (
                                    <When
                                        from={time.startsAt}
                                        to={time.endsAt}
                                    />
                                )
                            }
                            confirmLabel={t('booking_mine.move.confirm')}
                            cancelLabel={t('booking_mine.move.keep')}
                            busy={busy}
                            onConfirm={() => {
                                if (time !== null && offer.url !== null) {
                                    send(
                                        'moved',
                                        offer.url,
                                        { slot_id: time.id, version },
                                        () => {
                                            setAsking(false);
                                            setPicked(null);
                                        },
                                    );
                                }
                            }}
                        />
                    </>
                )}
            </AccountCard>
        </div>
    );
}

/** The rules the booking was sold with (RuleSnapshot): a later change of a setting does not change them. */
function Rules({ rules }: { rules: CancelRules }) {
    const { t, digits, grouping } = useI18n();
    const number = (value: number) => formatNumber(value, { digits, grouping });
    const percent = formatShare(rules.lateRefundBp, { digits, grouping });

    if (rules.line !== null) {
        return (
            <div className="border-t border-border-default pt-4">
                <LineRules rules={rules.line} />
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-2 border-t border-border-default pt-4">
            <h3 className="text-body-strong text-text-primary">
                {t('booking_mine.rules.title')}
            </h3>
            <ul className="flex list-disc flex-col gap-1 pl-5 text-body text-text-primary">
                <li>
                    {t('booking_mine.rules.full', {
                        hours: number(rules.fullRefundHours),
                    })}
                </li>
                {rules.fullRefundHours > rules.lastHours ? (
                    <li>
                        {rules.lateRefundBp === 0
                            ? t('booking_mine.rules.late_none')
                            : t('booking_mine.rules.late', { percent })}
                    </li>
                ) : null}
                {rules.lastHours > 0 ? (
                    <li>
                        {t('booking_mine.rules.last', {
                            hours: number(rules.lastHours),
                        })}
                    </li>
                ) : null}
                <li>
                    {rules.maxMoves === 0
                        ? t('booking_mine.rules.moves_none')
                        : t('booking_mine.rules.moves', {
                              count: number(rules.maxMoves),
                          })}
                </li>
            </ul>
        </div>
    );
}

function Earlier({ times }: { times: EarlierTime[] }) {
    const { t } = useI18n();

    return (
        <AccountCard title={t('booking_mine.earlier.title')}>
            <ul className="flex flex-col gap-3">
                {times.map((one) => (
                    <li
                        key={one.movedAt + one.from}
                        className="flex flex-col gap-1 text-body text-text-primary"
                    >
                        <p>
                            {t('booking_mine.earlier.from')}{' '}
                            <When from={one.from} />
                        </p>
                        <p>
                            {t('booking_mine.earlier.to')}{' '}
                            <When from={one.to} />
                        </p>
                        <p className="text-small text-text-secondary">
                            {t('booking_mine.earlier.when')}{' '}
                            <DateText value={one.movedAt} mode="datetime" />
                            {one.doctorCouldNotCome
                                ? `. ${t('booking_mine.earlier.doctor_out')}`
                                : null}
                        </p>
                    </li>
                ))}
            </ul>
        </AccountCard>
    );
}
