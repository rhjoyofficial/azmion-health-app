// PA-37, WB-32 (plan-WP-19 decisions 16 to 19): the doctor could not come. Three pages in one: a dearer doctor is offered and the
// patient decides, another doctor has it already, or the same doctor has another time. It never says why the doctor could not come.
//
// Every sum was worked out by the server. The wallet pays first; what is left is paid now or, where that is allowed, later. "Pay now" goes
// through the same desk as every payment (kit/booking/pay-desk.ts), so one press pays once and a lost answer is never paid twice.
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { BeingChecked } from '@/kit/booking/being-checked';
import { useCameBack } from '@/kit/booking/came-back';
import { CancelDialog } from '@/kit/booking/cancel-dialog';
import { useHeldSeconds } from '@/kit/booking/held-seconds';
import { HoldClock } from '@/kit/booking/hold-clock';
import { LeaveGuard } from '@/kit/booking/leave-guard';
import { useLeaveWords } from '@/kit/booking/leave-words';
import { LostLine } from '@/kit/booking/lost-line';
import { usePayDesk } from '@/kit/booking/pay-desk';
import { LeftWhilePaying, PayNews } from '@/kit/booking/pay-news';
import { useLook } from '@/kit/booking/use-look';
import { useSend } from '@/kit/booking/use-send';
import { Avatar } from '@/kit/display/avatar';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { formatMoney } from '@/kit/i18n/format';
import { useLowData } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type {
    DoctorOnList,
    NewDoctorConsent,
    NewDoctorPage,
    PassOffer,
} from '@/types/booking-pages';
import { When } from './parts';

/** What "Look" asks for. When the offer is answered or over, another page comes. */
const PARTS = ['kind', 'version', 'booking', 'offer', 'consent', 'cancel'];

type Settle = 'pay_now' | 'due';

export default function NewDoctor(props: NewDoctorPage) {
    const words = useLeaveWords();
    const { t } = useI18n();
    const { kind, offer, consent } = props;
    const nameOf = useNameOf();

    return (
        <LeaveGuard words={words}>
            <AuthWorkArea
                surface="patient_web"
                title={t(`booking_new_doctor.title.${kind}`)}
                activeKey="bookings"
                actingFor={
                    props.barName === null ? null : (
                        <ActingForPersonBar name={props.barName} />
                    )
                }
            >
                <Head title={t('booking_new_doctor.document_title')} />
                <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                    <Link
                        href={props.bookingUrl}
                        className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <Icon icon={ArrowLeft} size="sm" />
                        {t('booking_new_doctor.back')}
                    </Link>
                    <p className="text-body text-text-primary">
                        {t('booking_new_doctor.sorry', {
                            doctor: nameOf(props.firstDoctor),
                        })}
                    </p>
                    {kind === 'new_time' ? (
                        <NewTime {...props} />
                    ) : (
                        <TheDoctor {...props} />
                    )}
                    {offer === null ? (
                        <>
                            {consent?.giveUrl ? (
                                <ConsentAlone
                                    consent={consent}
                                    giveUrl={consent.giveUrl}
                                />
                            ) : null}
                            <OtherWays {...props} />
                        </>
                    ) : (
                        // The desk belongs to one offer: another one starts anew.
                        <Answer
                            key={offer.id}
                            offer={offer}
                            consent={consent}
                            bookingUrl={props.bookingUrl}
                        />
                    )}
                </div>
            </AuthWorkArea>
        </LeaveGuard>
    );
}

function useNameOf() {
    const { t } = useI18n();

    return (doctor: DoctorOnList | null) =>
        doctor === null || doctor.name === null
            ? t('booking_new_doctor.doctor_nameless')
            : [doctor.title, doctor.name].filter(Boolean).join(' ');
}

function useTaka() {
    const { digits, grouping } = useI18n();

    return (taka: number) => formatMoney(taka, { digits, grouping });
}

/** Who it is, with the registration number, and what they cost beside the fee of before. */
function TheDoctor({
    kind,
    newDoctor,
    booking,
    oldTaka,
    newTaka,
    offer,
}: NewDoctorPage) {
    const { t } = useI18n();
    const lowData = useLowData();
    const money = useTaka();
    const name = useNameOf()(newDoctor);
    const less =
        oldTaka !== null && newTaka !== null
            ? Math.max(0, oldTaka - newTaka)
            : 0;
    const lines: [string, number][] =
        offer === null
            ? []
            : [
                  ['old', oldTaka ?? 0],
                  ['new', newTaka ?? 0],
                  ['more', offer.differenceTaka],
                  // While a payment is looked at there is no next one to work out.
                  ...(offer.walletTaka > 0 && offer.checkedUntil === null
                      ? ([
                            ['wallet', offer.walletTaka],
                            ['left', offer.leftTaka],
                        ] as [string, number][])
                      : []),
              ];

    return (
        <AccountCard title={t('booking_new_doctor.new_doctor')}>
            <div className="flex min-w-0 items-start gap-3">
                <Avatar
                    name={newDoctor?.name ?? name}
                    src={lowData ? null : (newDoctor?.photoSmallUrl ?? null)}
                    size="l"
                />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <h3 className="text-body-strong break-words text-text-primary">
                        {name}
                    </h3>
                    {booking.doctor.speciality ? (
                        <p className="text-body break-words text-text-primary">
                            {booking.doctor.speciality}
                        </p>
                    ) : null}
                    {newDoctor?.bmdcNumber ? (
                        <p className="text-small break-words text-text-secondary">
                            {t('data.doctor.bmdc')} {newDoctor.bmdcNumber}
                        </p>
                    ) : null}
                </div>
            </div>
            {booking.startsAt === null ? null : (
                <p className="text-body text-text-primary">
                    <When from={booking.startsAt} to={booking.endsAt} />
                </p>
            )}
            <p className="text-body text-text-primary">
                {kind === 'offer'
                    ? t('booking_new_doctor.offer.body')
                    : less > 0
                      ? t('booking_new_doctor.done.less', { taka: money(less) })
                      : t('booking_new_doctor.done.body')}
            </p>
            {lines.length === 0 ? null : (
                <dl
                    aria-label={t('booking_new_doctor.price')}
                    className="flex flex-col gap-2 border-t border-border-default pt-4"
                >
                    {lines.map(([line, taka], index) => (
                        <div
                            key={line}
                            className={`flex items-baseline justify-between gap-4 text-text-primary ${index === lines.length - 1 ? 'text-body-strong' : 'text-body'}`}
                        >
                            <dt>{t(`booking_new_doctor.price.${line}`)}</dt>
                            <dd className="whitespace-nowrap tabular-nums">
                                {money(taka)}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}
        </AccountCard>
    );
}

/** "Yes" with how it is paid and the consent, or "No". */
function Answer({
    offer,
    consent,
    bookingUrl,
}: {
    offer: PassOffer;
    consent: NewDoctorConsent | null;
    bookingUrl: string;
}) {
    const { t } = useI18n();
    const money = useTaka();
    const isOver = useHeldSeconds(offer.until, offer.serverNow) === 0;
    const desk = usePayDesk({ url: offer.acceptUrl }, isOver);
    const later = useSend();
    const no = useSend();
    const { look } = useLook(PARTS);
    const [settle, setSettle] = useState<Settle>('pay_now');
    const [ticked, setTicked] = useState<string | null>(null);
    const [isMissing, setIsMissing] = useState(false);
    const [asksNo, setAsksNo] = useState(false);
    const total = offer.leftTaka;
    const isOwed = settle === 'due' && total > 0 && offer.dueAllowed;
    const isBusy = desk.phase !== 'idle' || later.busy || no.busy;
    const isTicked =
        consent === null || ticked === `${consent.version}.${consent.locale}`;

    useCameBack(() => look(desk.settleIfOut));

    const said =
        consent === null
            ? {}
            : ({
                  consent: true,
                  version: consent.version,
                  shown_locale: consent.locale,
              } as const);
    const yes = () => {
        const { acceptUrl } = offer;

        setIsMissing(!isTicked);
        desk.clear();
        later.clear();

        if (!isTicked || acceptUrl === null) {
            return;
        }

        if (isOwed) {
            later.send('post', acceptUrl, {
                offer_id: offer.id,
                settle: 'due',
                ...said,
            });
        } else {
            desk.press(
                {
                    use_wallet: offer.walletTaka > 0,
                    total,
                    instead: false,
                    offer_id: offer.id,
                    settle: 'pay_now',
                    ...said,
                },
                [],
            );
        }
    };

    const checked =
        offer.checkedUntil === null ? null : (
            <BeingChecked
                until={offer.checkedUntil}
                title={t('booking_new_doctor.checked.title')}
                body={(time) => t('booking_new_doctor.checked.body', { time })}
            />
        );

    if (isOver && !isBusy && desk.doubt === null) {
        return (
            <>
                {checked}
                <Alert
                    tone="warning"
                    announce
                    title={t('booking_new_doctor.clock.over')}
                >
                    <div className="flex flex-col items-start gap-3">
                        <p>{t('booking_new_doctor.over.body')}</p>
                        <Button asChild className={wrapButton}>
                            <Link href={bookingUrl}>
                                {t('booking_new_doctor.back')}
                            </Link>
                        </Button>
                    </div>
                </Alert>
            </>
        );
    }

    return (
        <>
            {desk.doubt === 'left' ? (
                <LeftWhilePaying desk={desk} parts={PARTS} />
            ) : null}
            <HoldClock
                payBy={offer.until}
                serverNow={offer.serverNow}
                words={{
                    left: t('booking_new_doctor.clock.left'),
                    short: t('booking_new_doctor.clock.short'),
                    over: t('booking_new_doctor.clock.over'),
                    spoken: (minutes) =>
                        t('booking_new_doctor.clock.spoken', { minutes }),
                }}
            />
            {checked !== null ? (
                checked
            ) : offer.acceptUrl === null ? (
                <Alert
                    tone="info"
                    title={t('booking_new_doctor.may_not_pay')}
                />
            ) : (
                <>
                    {consent === null ? null : (
                        <ReadAndTick
                            consent={consent}
                            isTicked={isTicked}
                            isMissing={isMissing && !isTicked}
                            disabled={isBusy}
                            onTick={(is) => {
                                setIsMissing(false);
                                setTicked(
                                    is
                                        ? `${consent.version}.${consent.locale}`
                                        : null,
                                );
                            }}
                        />
                    )}
                    <AccountCard
                        title={
                            total === 0
                                ? t('booking_new_doctor.wallet_all')
                                : offer.dueAllowed
                                  ? t('booking_new_doctor.answer')
                                  : t('booking_new_doctor.how', {
                                        taka: money(total),
                                    })
                        }
                    >
                        {total === 0 ? null : offer.dueAllowed ? (
                            <RadioGroup<Settle>
                                label={t('booking_new_doctor.how', {
                                    taka: money(total),
                                })}
                                value={settle}
                                disabled={isBusy}
                                onChange={(next) => {
                                    desk.clear();
                                    later.clear();
                                    setSettle(next);
                                }}
                                options={[
                                    {
                                        value: 'pay_now',
                                        label: t(
                                            'booking_new_doctor.how.pay_now',
                                        ),
                                        hint: t(
                                            'booking_new_doctor.how.pay_now_hint',
                                        ),
                                    },
                                    {
                                        value: 'due',
                                        label: t('booking_new_doctor.how.due'),
                                        hint: t(
                                            'booking_new_doctor.how.due_hint',
                                            { taka: money(total) },
                                        ),
                                    },
                                ]}
                            />
                        ) : (
                            <p className="text-body text-text-primary">
                                {t('booking_new_doctor.how.pay_now_hint')}{' '}
                                {t('booking_new_doctor.how.due_no')}
                            </p>
                        )}
                        <OtherErrors errors={later.errors} fields={[]} />
                        <LostLine lost={later.lost} what="try_again" />
                        <LimitLine sending={isBusy} takesFocus />
                        <Button
                            className={`${wrapButton} self-start`}
                            loading={desk.phase !== 'idle' || later.busy}
                            // As long as nobody knows what became of a payment, the way on is to look.
                            disabled={isOver || no.busy || desk.doubt !== null}
                            onClick={yes}
                        >
                            {isOwed
                                ? t('booking_new_doctor.yes.due')
                                : total === 0
                                  ? t('booking_new_doctor.yes.wallet')
                                  : t('booking_new_doctor.yes.pay', {
                                        taka: money(total),
                                    })}
                        </Button>
                        <PayNews desk={desk} parts={PARTS} />
                    </AccountCard>
                </>
            )}
            <Button
                variant="secondary"
                className={`${wrapButton} self-start`}
                disabled={isBusy}
                onClick={() => {
                    no.clear();
                    setAsksNo(true);
                }}
            >
                {t('booking_new_doctor.no')}
            </Button>
            <ConfirmDialog
                open={asksNo}
                onOpenChange={setAsksNo}
                title={t('booking_new_doctor.no.ask')}
                description={t('booking_new_doctor.no.body')}
                confirmLabel={t('booking_new_doctor.no')}
                cancelLabel={t('booking_new_doctor.no.keep')}
                busy={no.busy}
                onConfirm={() =>
                    no.send(
                        'post',
                        offer.declineUrl,
                        { offer_id: offer.id },
                        { leaves: true, onDone: () => setAsksNo(false) },
                    )
                }
            >
                <OtherErrors errors={no.errors} fields={[]} />
                <LostLine lost={no.lost} what="try_again" />
                <LimitLine sending={no.busy} />
            </ConfirmDialog>
        </>
    );
}

/** The published text and its tick. A tick belongs to the version it was put on. */
function ReadAndTick({
    consent,
    isTicked,
    isMissing,
    disabled,
    onTick,
    children,
}: {
    consent: NewDoctorConsent;
    isTicked: boolean;
    isMissing: boolean;
    disabled: boolean;
    onTick: (is: boolean) => void;
    children?: ReactNode;
}) {
    const { t } = useI18n();

    return (
        <AccountCard title={consent.title}>
            <p className="text-body text-text-primary">
                {t('booking_new_doctor.consent.why')}
            </p>
            <div
                role="group"
                aria-label={consent.title}
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the text box scrolls; the keyboard must reach it to read the text (WCAG 2.1.1)
                tabIndex={0}
                lang={consent.locale}
                className="max-h-64 overflow-y-auto rounded-sm bg-surface-sunken p-3 text-body whitespace-pre-line text-text-primary"
            >
                {consent.body}
            </div>
            <Checkbox
                label={t('booking_new_doctor.consent.tick')}
                required
                checked={isTicked}
                disabled={disabled}
                onCheckedChange={(is) => onTick(is === true)}
                error={
                    isMissing
                        ? t('booking_new_doctor.consent.first')
                        : undefined
                }
            />
            {children}
        </AccountCard>
    );
}

/** The other doctor has the consult already: only the yes to them is missing. */
function ConsentAlone({
    consent,
    giveUrl,
}: {
    consent: NewDoctorConsent;
    giveUrl: string;
}) {
    const { t } = useI18n();
    const { busy, lost, errors, send } = useSend();
    const [ticked, setTicked] = useState<string | null>(null);
    const [isMissing, setIsMissing] = useState(false);
    const isTicked = ticked === `${consent.version}.${consent.locale}`;

    return (
        <ReadAndTick
            consent={consent}
            isTicked={isTicked}
            isMissing={isMissing && !isTicked}
            disabled={busy}
            onTick={(is) => {
                setIsMissing(false);
                setTicked(is ? `${consent.version}.${consent.locale}` : null);
            }}
        >
            <OtherErrors errors={errors} fields={[]} />
            <LostLine lost={lost} what="try_again" />
            <LimitLine sending={busy} takesFocus />
            <Button
                className={`${wrapButton} self-start`}
                loading={busy}
                onClick={() => {
                    setIsMissing(!isTicked);

                    if (isTicked) {
                        send('post', giveUrl, {
                            consent: true,
                            version: consent.version,
                            shown_locale: consent.locale,
                        });
                    }
                }}
            >
                {t('booking_new_doctor.consent.give')}
            </Button>
        </ReadAndTick>
    );
}

function NewTime({ oldStart, booking, agreeUrl }: NewDoctorPage) {
    const { t } = useI18n();
    const { busy, lost, errors, send } = useSend();

    return (
        <AccountCard title={t('booking_new_doctor.when')}>
            <dl className="grid min-w-0 gap-4 sm:grid-cols-2">
                <div className="flex min-w-0 flex-col gap-1">
                    <dt className="text-small text-text-secondary">
                        {t('booking_new_doctor.time.old')}
                    </dt>
                    <dd className="text-body text-text-primary">
                        <When from={oldStart} />
                    </dd>
                </div>
                {booking.startsAt === null ? null : (
                    <div className="flex min-w-0 flex-col gap-1">
                        <dt className="text-small text-text-secondary">
                            {t('booking_new_doctor.time.new')}
                        </dt>
                        <dd className="text-body-strong text-text-primary">
                            <When from={booking.startsAt} to={booking.endsAt} />
                        </dd>
                    </div>
                )}
            </dl>
            <OtherErrors errors={errors} fields={[]} />
            <LostLine lost={lost} what="try_again" />
            <LimitLine sending={busy} takesFocus />
            {agreeUrl === null ? null : (
                <Button
                    className={`${wrapButton} self-start`}
                    loading={busy}
                    onClick={() => send('post', agreeUrl, {})}
                >
                    {t('booking_new_doctor.time.ok')}
                </Button>
            )}
        </AccountCard>
    );
}

/** Another time, or all the money back: both stay open until the consult begins. */
function OtherWays({ booking, bookingUrl, cancel, version }: NewDoctorPage) {
    const { t } = useI18n();
    const { busy, lost, errors, clear, send } = useSend();
    const [asks, setAsks] = useState(false);

    return (
        <AccountCard title={t('booking_new_doctor.other')}>
            <p className="text-body text-text-primary">
                {t('booking_new_doctor.other.body')}
            </p>
            <OtherErrors errors={errors} fields={[]} />
            <LostLine lost={lost} what="try_again" />
            <LimitLine sending={busy} takesFocus />
            <div className="flex flex-wrap gap-3">
                <Button
                    variant="secondary"
                    className={wrapButton}
                    disabled={busy}
                    onClick={() => router.visit(`${bookingUrl}#another-time`)}
                >
                    {t('booking_new_doctor.other_time')}
                </Button>
                {cancel === null ? null : (
                    <Button
                        variant="secondary"
                        className={wrapButton}
                        disabled={busy}
                        onClick={() => {
                            clear();
                            setAsks(true);
                        }}
                    >
                        {t('booking_new_doctor.cancel')}
                    </Button>
                )}
            </div>
            {cancel === null ? null : (
                <CancelDialog
                    offer={cancel}
                    feeTaka={booking.feeTaka}
                    open={asks}
                    onOpenChange={setAsks}
                    busy={busy}
                    onConfirm={(refundTo) =>
                        send(
                            'post',
                            cancel.url,
                            {
                                share_bp: cancel.shareBp,
                                refund_to: refundTo,
                                version,
                            },
                            {
                                leaves: true,
                                onDone: () => setAsks(false),
                                onRefused: () => setAsks(false),
                            },
                        )
                    }
                />
            )}
        </AccountCard>
    );
}
