// What it costs and how to pay (plan-WP-13 decisions 4 to 9). The sum on the button is the sum that is sent, and the server refuses every
// other one: a price that changed is shown with its words, and only a new press pays it. The page of the bank comes in place of this one.
import { Head, Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { flushSync } from 'react-dom';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { BeingChecked } from '@/kit/booking/being-checked';
import { useCameBack } from '@/kit/booking/came-back';
import { HelpInWindow } from '@/kit/booking/help-now';
import { useHeldSeconds } from '@/kit/booking/held-seconds';
import { HoldClock } from '@/kit/booking/hold-clock';
import { LeaveGuard } from '@/kit/booking/leave-guard';
import { useLeaveWords } from '@/kit/booking/leave-words';
import { LostLine } from '@/kit/booking/lost-line';
import { usePayDesk } from '@/kit/booking/pay-desk';
import { LeftWhilePaying, PayNews } from '@/kit/booking/pay-news';
import { useLook } from '@/kit/booking/use-look';
import { useSend } from '@/kit/booking/use-send';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Switch } from '@/kit/forms/switch';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { PriceChoices } from '@/kit/money/price-choices';
import { PriceLines } from '@/kit/money/price-lines';
import { usePrice } from '@/kit/money/use-price';
import type { PaymentProblemFlash, PayPage } from '@/types/payment-pages';

/** What "Look" asks for: all that may change while the page is open. */
const PARTS = [
    'payBy',
    'checkedUntil',
    'firstGoesBack',
    'serverNow',
    'walletTaka',
    'usesWallet',
    'withWallet',
    'withoutWallet',
    'discount',
    'isPaidByAnother',
    'running',
    'runningUrl',
    'stopUrl',
    'payUrl',
];

/** A sum that the server changed stands on the page this long before it can be paid: a second, impatient press never pays it unseen. */
const SEEN_AFTER_MS = 800;

export default function Pay(props: PayPage) {
    const words = useLeaveWords();

    return (
        <LeaveGuard words={words}>
            <PayDeskPage {...props} />
        </LeaveGuard>
    );
}

/** False for a moment after the sum of the SAME way to pay has changed. Whoever switches the wallet or uses a code has changed it on purpose; the server has not. */
function useSeen(way: string, taka: number): boolean {
    const [seen, setSeen] = useState({ way, taka });

    if (seen.way !== way) {
        setSeen({ way, taka });
    }

    useEffect(() => {
        const timer = window.setTimeout(
            () => setSeen({ way, taka }),
            SEEN_AFTER_MS,
        );

        return () => window.clearTimeout(timer);
    }, [way, taka]);

    return seen.taka === taka;
}

function PayDeskPage(props: PayPage) {
    const { t, digits, grouping } = useI18n();
    const { flash } = usePage();
    const problem = (flash as { payment_problem?: PaymentProblemFlash })
        ?.payment_problem?.code;
    const isOver = useHeldSeconds(props.payBy, props.serverNow) === 0;
    const desk = usePayDesk({ url: props.payUrl }, isOver);
    const { look, looking } = useLook(PARTS);
    /** Null until the person switches it: then it stands as the payment that runs has it. */
    const [wantsWallet, setWantsWallet] = useState<boolean | null>(null);
    const [asksInstead, setAsksInstead] = useState(false);
    const price = usePrice(props);
    /** A code that stands in the field and not in the sum. */
    const [typed, setTyped] = useState('');
    /** The press on "Pay" put that code into the sum first: it has to be seen before it is paid. */
    const [isCodeFirst, setIsCodeFirst] = useState(false);
    const useWallet =
        (wantsWallet ?? props.usesWallet) && price.withWallet !== null;
    const quote = (useWallet ? price.withWallet : null) ?? price.withoutWallet;
    const total = quote.to_pay_taka;
    const isSeen = useSeen(`${wantsWallet} ${price.turn}`, total);
    const taka = formatMoney(total, { digits, grouping });
    const isBusy = desk.phase !== 'idle';
    const isThisRunning = props.running === 'this';
    /** Money for it may buy it yet: there is nothing to pay until that is decided. */
    const isChecked = props.checkedUntil !== null;

    useCameBack(() => look(desk.settleIfOut));

    const send = (instead: boolean) =>
        desk.press(
            {
                use_wallet: useWallet,
                total,
                instead,
                coupon: price.discount?.code ?? null,
                use_tokens: price.wish.usesTokens,
            },
            [],
        );
    const hasTyped =
        typed.trim() !== '' &&
        price.discount !== null &&
        price.discount.takesCodes &&
        price.discount.code === null;
    const press = () => {
        desk.clear();
        setIsCodeFirst(hasTyped);

        if (hasTyped) {
            price.ask({ ...price.wish, code: typed.trim() });

            return;
        }

        if (props.isPaidByAnother) {
            setAsksInstead(true);
        } else {
            send(false);
        }
    };
    const label = props.isPaidByAnother
        ? t('payments.pay.another.button', { taka })
        : total === 0
          ? t('payments.pay.button_wallet')
          : t(isThisRunning ? 'payments.pay.go_on' : 'payments.pay.button', {
                taka,
            });
    const back = t(
        props.isDueAlone
            ? 'payments.pay.to_wallet'
            : props.isOrder
              ? 'payments.pay.to_order'
              : props.isChat
                ? 'payments.pay.to_chat'
                : 'payments.pay.to_booking',
    );
    const toBooking = (
        <Button asChild variant="secondary" className={wrapButton}>
            <Link href={props.bookingUrl}>{back}</Link>
        </Button>
    );
    const lookAgain = (
        <Button
            variant="secondary"
            loading={looking}
            className={wrapButton}
            onClick={() => look(() => {})}
        >
            {t('payments.pay.look_again')}
        </Button>
    );

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('payments.pay.title')}
            activeKey={
                props.isDueAlone
                    ? 'payments'
                    : props.isOrder
                      ? 'orders'
                      : 'bookings'
            }
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
            sessionWindow={<HelpInWindow />}
        >
            <Head title={t('payments.pay.document_title')} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {desk.doubt === 'left' ? (
                    <LeftWhilePaying desk={desk} parts={PARTS} />
                ) : null}
                {props.checkedUntil === null ? null : (
                    <BeingChecked
                        until={props.checkedUntil}
                        {...(props.isDueAlone
                            ? {
                                  title: t('payments.pay.checked_due.title'),
                                  body: (time: string) =>
                                      t('payments.pay.checked_due.body', {
                                          time,
                                      }),
                              }
                            : {})}
                    >
                        {toBooking}
                    </BeingChecked>
                )}
                {!isChecked && isThisRunning && props.runningUrl !== null ? (
                    <Alert
                        tone="warning"
                        title={t('payments.pay.running.title')}
                    >
                        <div className="flex flex-col items-start gap-3">
                            <p>{t('payments.pay.running.body')}</p>
                            <Button asChild className={wrapButton}>
                                <Link href={props.runningUrl}>
                                    {t('payments.pay.running.look')}
                                </Link>
                            </Button>
                        </div>
                    </Alert>
                ) : null}
                {isChecked ? null : (
                    <>
                        {props.isDueAlone ? null : (
                            <HoldClock
                                payBy={props.payBy}
                                serverNow={props.serverNow}
                            />
                        )}
                        <AccountCard title={t('payments.pay.what')}>
                            {props.firstGoesBack ? (
                                <Alert
                                    tone="info"
                                    title={t('payments.pay.first.title')}
                                >
                                    {t('payments.pay.first.body')}
                                </Alert>
                            ) : null}
                            <PriceLines
                                lines={quote.lines}
                                totalLabel={t('payments.pay.total')}
                                totalTaka={total}
                            />
                            <PriceChoices
                                price={price}
                                typed={typed}
                                onType={(next) => {
                                    desk.clear();
                                    setIsCodeFirst(false);
                                    price.forgetCodeError();
                                    setTyped(next);
                                }}
                                disabled={isBusy || isOver}
                            />
                            {price.withWallet === null ? null : (
                                <Switch
                                    label={t('payments.pay.wallet')}
                                    hint={t('payments.pay.wallet_has', {
                                        taka: formatMoney(props.walletTaka, {
                                            digits,
                                            grouping,
                                        }),
                                    })}
                                    checked={useWallet}
                                    onCheckedChange={(is) => {
                                        desk.clear();
                                        setWantsWallet(is);
                                    }}
                                    disabled={isBusy || isOver}
                                />
                            )}
                            {props.isPractice ? (
                                <Alert
                                    tone="info"
                                    title={t('payments.pay.practice')}
                                />
                            ) : null}
                            <LimitLine sending={isBusy} takesFocus />
                            {isOver && !isBusy && desk.doubt === null ? (
                                <Alert
                                    tone="warning"
                                    announce
                                    title={t(
                                        props.isDueAlone
                                            ? 'payments.pay.over_due'
                                            : 'payments.pay.over',
                                    )}
                                >
                                    <div className="flex flex-col items-start gap-3">
                                        <p>
                                            {t(
                                                props.isDueAlone
                                                    ? 'payments.pay.over_due_body'
                                                    : props.isOrder
                                                      ? 'payments.pay.over_order_body'
                                                      : props.isChat
                                                        ? 'payments.pay.over_chat_body'
                                                        : 'payments.pay.over_body',
                                            )}
                                        </p>
                                        {toBooking}
                                    </div>
                                </Alert>
                            ) : props.payUrl === null ? (
                                <Alert
                                    tone="warning"
                                    title={t('payments.pay.paused')}
                                >
                                    <div className="flex flex-col items-start gap-3">
                                        <p>{t('payments.pay.paused_body')}</p>
                                        {lookAgain}
                                    </div>
                                </Alert>
                            ) : props.running === 'due' ? (
                                <DueElsewhere
                                    url={props.runningUrl}
                                    stopUrl={props.stopUrl}
                                    lookAgain={lookAgain}
                                />
                            ) : (
                                <>
                                    {props.isPaidByAnother ? (
                                        <Alert
                                            tone="info"
                                            title={t(
                                                'payments.pay.another.title',
                                            )}
                                        >
                                            <div className="flex flex-col items-start gap-3">
                                                <p>
                                                    {t(
                                                        'payments.pay.another.body',
                                                    )}
                                                </p>
                                                {lookAgain}
                                            </div>
                                        </Alert>
                                    ) : null}
                                    <p className="text-body text-text-secondary">
                                        {t(
                                            total === 0
                                                ? 'payments.pay.how_wallet'
                                                : 'payments.pay.how',
                                        )}
                                    </p>
                                    <Button
                                        variant={
                                            isThisRunning ||
                                            props.isPaidByAnother
                                                ? 'secondary'
                                                : 'primary'
                                        }
                                        loading={isBusy}
                                        // As long as nobody knows what became of the last payment, the way on is to look.
                                        disabled={
                                            isOver ||
                                            !isSeen ||
                                            looking ||
                                            price.asking ||
                                            desk.doubt !== null
                                        }
                                        className={`${wrapButton} self-start`}
                                        onClick={press}
                                    >
                                        {label}
                                    </Button>
                                    <p
                                        role="status"
                                        className="text-body-strong text-text-primary empty:hidden"
                                    >
                                        {isCodeFirst &&
                                        !price.asking &&
                                        price.discount !== null &&
                                        price.discount.code !== null
                                            ? t('payments.pay.code.first')
                                            : null}
                                    </p>
                                </>
                            )}
                            <PayNews
                                desk={desk}
                                parts={PARTS}
                                canBePaid={
                                    props.running === null &&
                                    !props.isPaidByAnother
                                }
                            >
                                <NextStep
                                    problem={problem}
                                    now={taka}
                                    toBooking={toBooking}
                                />
                            </PayNews>
                        </AccountCard>
                    </>
                )}
                {isOver || isChecked ? null : (
                    <Button
                        asChild
                        variant="ghost"
                        className={`${wrapButton} self-start`}
                    >
                        <Link href={props.bookingUrl}>{back}</Link>
                    </Button>
                )}
            </div>
            <ConfirmDialog
                open={asksInstead && !isChecked}
                onOpenChange={setAsksInstead}
                title={t('payments.pay.another.ask')}
                description={t('payments.pay.another.ask_body')}
                confirmLabel={
                    total === 0
                        ? t('payments.pay.button_wallet')
                        : t('payments.pay.button', { taka })
                }
                cancelLabel={t('payments.pay.another.wait')}
                // The sum changed behind the open window: it stands there a moment before it can be pressed.
                busy={!isSeen || looking}
                onConfirm={() => {
                    // The window has to be gone: an open one ends every wish.
                    flushSync(() => setAsksInstead(false));
                    send(true);
                }}
            />
        </AuthWorkArea>
    );
}

/** One clear way on after a refusal. The words above it are the server's; most ways on stand on the page already, as it came anew. */
function NextStep({
    problem,
    now,
    toBooking,
}: {
    problem: string | undefined;
    now: string;
    toBooking: ReactNode;
}) {
    const { t } = useI18n();

    if (problem === 'price_changed') {
        return (
            <p className="text-body-strong text-text-primary">
                {t('payments.pay.now', { taka: now })}
            </p>
        );
    }

    // No code: the consent is due (Booking says it), and it is given on the page of the booking.
    return problem === undefined ||
        ['too_little_time', 'below_minimum', 'nothing_to_pay'].includes(problem)
        ? toBooking
        : null;
}

/** An open amount of before is in another payment that runs (N11). Whoever may not see that payment is told only that there is one. */
function DueElsewhere({
    url,
    stopUrl,
    lookAgain,
}: {
    url: string | null;
    stopUrl: string | null;
    lookAgain: ReactNode;
}) {
    const { t } = useI18n();
    const [asks, setAsks] = useState(false);
    const { busy, lost, errors, clear, send } = useSend();

    return (
        <Alert tone="warning" title={t('payments.pay.due.title')}>
            <div className="flex flex-col items-start gap-3">
                <p>
                    {t(
                        url === null
                            ? 'payments.pay.due.hidden'
                            : 'payments.pay.due.body',
                    )}
                </p>
                {url === null ? (
                    lookAgain
                ) : (
                    <Button asChild className={wrapButton}>
                        <Link href={url}>{t('payments.pay.due.open')}</Link>
                    </Button>
                )}
                {stopUrl === null ? null : (
                    <Button
                        variant="secondary"
                        className={wrapButton}
                        onClick={() => {
                            clear();
                            setAsks(true);
                        }}
                    >
                        {t('payments.pay.due.stop')}
                    </Button>
                )}
                {stopUrl === null ? null : (
                    <ConfirmDialog
                        tone="danger"
                        open={asks}
                        onOpenChange={setAsks}
                        title={t('payments.pay.due.stop_ask')}
                        description={t('payments.pay.due.stop_body')}
                        confirmLabel={t('payments.pay.due.stop')}
                        cancelLabel={t('payments.pay.due.keep')}
                        busy={busy}
                        onConfirm={() =>
                            send(
                                'post',
                                stopUrl,
                                {},
                                { onDone: () => setAsks(false) },
                            )
                        }
                    >
                        <OtherErrors errors={errors} fields={[]} />
                        <LostLine lost={lost} what="try_again" />
                        <LimitLine sending={busy} />
                    </ConfirmDialog>
                )}
            </div>
        </Alert>
    );
}
