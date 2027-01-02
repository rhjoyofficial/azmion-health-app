// One payment of this login: what it was for, what became of the money, what comes back and where that is, the receipts, and asking for
// money back. Every sum comes from the server: a refund is read from its own row and never worked out here.
import { Head, Link } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import { useState } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useCameBack } from '@/kit/booking/came-back';
import { LostLine } from '@/kit/booking/lost-line';
import { useLook } from '@/kit/booking/use-look';
import { useSend } from '@/kit/booking/use-send';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { OtherErrors } from '@/kit/forms/other-errors';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { BasketBadge } from '@/kit/money/basket-badge';
import { PriceLines } from '@/kit/money/price-lines';
import { RefundTrack } from '@/kit/money/refund-track';
import type {
    MyPaymentPage,
    PaperLink,
    RefundTrack as Track,
} from '@/types/payment-pages';

const PARTS = [
    'payment',
    'refunds',
    'papers',
    'isPaperBeingMade',
    'askRefundUrl',
    'isRefundAsked',
    'refundAnswer',
];

/** As ReasonRequest of the server: 1 to 500 characters. Three are the shortest reason that says something. */
const REASON = { minLength: 3, maxLength: 500 };

export default function MyPayment(props: MyPaymentPage) {
    const { t, digits, grouping } = useI18n();
    const { payment } = props;
    const { look } = useLook(PARTS);

    useCameBack(() => look(() => {}));

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('payments.show.title')}
            activeKey="payments"
            actingFor={null}
        >
            <Head title={t('payments.show.title')} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <AccountCard title={t('payments.show.what')}>
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-body text-text-primary">
                        <BasketBadge state={payment.state} />
                        <DateText value={payment.at} mode="datetime" />
                    </div>
                    <PriceLines
                        lines={props.lines}
                        totalLabel={t('payments.show.total')}
                        totalTaka={payment.totalTaka}
                    />
                    {payment.backTaka > 0 ? (
                        <p className="text-body-strong text-text-primary">
                            {t('payments.back', {
                                taka: formatMoney(payment.backTaka, {
                                    digits,
                                    grouping,
                                }),
                            })}
                        </p>
                    ) : null}
                </AccountCard>
                {props.refunds.length === 0 ? null : (
                    <AccountCard title={t('payments.show.refunds')}>
                        <ul className="flex flex-col gap-4">
                            {props.refunds.map((refund) => (
                                <li
                                    key={refund.id}
                                    className="border-b border-border-default pb-4 last:border-b-0 last:pb-0"
                                >
                                    <RefundTrack refund={refund}>
                                        <ToWallet refund={refund} />
                                    </RefundTrack>
                                </li>
                            ))}
                        </ul>
                    </AccountCard>
                )}
                <Papers
                    papers={props.papers}
                    isBeingMade={props.isPaperBeingMade}
                />
                <AskBack
                    url={props.askRefundUrl}
                    isAsked={props.isRefundAsked}
                    answer={props.refundAnswer}
                />
                <div className="flex flex-wrap gap-3">
                    {props.bookingUrl === null ? null : (
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={props.bookingUrl}>
                                {t(
                                    props.isOrder
                                        ? 'payments.open_order'
                                        : props.isChat
                                          ? 'payments.open_chat'
                                          : 'payments.open_booking',
                                )}
                            </Link>
                        </Button>
                    )}
                    <Button asChild variant="ghost" className={wrapButton}>
                        <Link href={props.listUrl}>
                            {t('payments.show.all')}
                        </Link>
                    </Button>
                </div>
            </div>
        </AuthWorkArea>
    );
}

function Papers({
    papers,
    isBeingMade,
}: {
    papers: PaperLink[];
    isBeingMade: boolean;
}) {
    const { t } = useI18n();

    return papers.length === 0 && !isBeingMade ? null : (
        <AccountCard title={t('payments.show.papers')}>
            {papers.length === 0 ? null : (
                <ul className="flex flex-col gap-1">
                    {papers.map(({ kind, number, url }) => (
                        <li key={number}>
                            {/* A signed address of a file, no page of ours. */}
                            <a
                                href={url}
                                className="inline-flex min-h-touch max-w-full items-center gap-2 text-label break-words text-text-link underline underline-offset-4"
                            >
                                <Icon icon={FileText} size="sm" />
                                {t(`payments.paper.${kind}`, { number })}
                            </a>
                        </li>
                    ))}
                </ul>
            )}
            {isBeingMade ? (
                <p className="text-body text-text-primary">
                    {t('payments.paper.being_made')}
                </p>
            ) : null}
        </AccountCard>
    );
}

/** "Into my wallet instead": only while the server offers it, and it asks once, because nobody can take it back. */
function ToWallet({ refund }: { refund: Track }) {
    const { t, digits, grouping } = useI18n();
    const [asks, setAsks] = useState(false);
    const { busy, lost, errors, clear, send } = useSend();
    const { toWalletUrl } = refund;

    // It left for the bank meanwhile: the button has gone, and the words of the server still say why.
    if (toWalletUrl === null) {
        return <OtherErrors errors={errors} fields={[]} />;
    }

    return (
        <>
            <Button
                variant="secondary"
                className={`${wrapButton} mt-2`}
                onClick={() => {
                    clear();
                    setAsks(true);
                }}
            >
                {t('payments.refund.into_wallet')}
            </Button>
            {refund.leavesAt === null ? null : (
                <p className="text-small text-text-secondary">
                    {t('payments.refund.leaves_at')}{' '}
                    <DateText value={refund.leavesAt} mode="datetime" />
                </p>
            )}
            <ConfirmDialog
                open={asks}
                onOpenChange={setAsks}
                title={t('payments.refund.into_wallet_title')}
                description={t('payments.refund.into_wallet_body', {
                    taka: formatMoney(refund.backTaka - refund.walletTaka, {
                        digits,
                        grouping,
                    }),
                })}
                confirmLabel={t('payments.refund.into_wallet_yes')}
                busy={busy}
                onConfirm={() =>
                    send(
                        'post',
                        toWalletUrl,
                        {},
                        { onDone: () => setAsks(false) },
                    )
                }
            >
                <OtherErrors errors={errors} fields={[]} />
                <LostLine lost={lost} what="try_again" />
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </>
    );
}

function AskBack({
    url,
    isAsked,
    answer,
}: {
    url: string | null;
    isAsked: boolean;
    answer: string | null;
}) {
    const { t } = useI18n();
    const [asks, setAsks] = useState(false);
    const { busy, lost, errors, clear, send } = useSend();

    if (url === null && !isAsked && answer === null) {
        return null;
    }

    return (
        <AccountCard title={t('payments.ask.title')}>
            {isAsked ? (
                <Alert tone="info" announce title={t('payments.ask.asked')}>
                    {t('payments.ask.asked_body')}
                </Alert>
            ) : answer === null ? null : (
                <div className="flex min-w-0 flex-col gap-1 text-body text-text-primary">
                    <h3 className="text-body-strong">
                        {t('payments.ask.answer')}
                    </h3>
                    <p className="break-words whitespace-pre-line">{answer}</p>
                </div>
            )}
            {url === null ? null : (
                <>
                    <Button
                        variant="secondary"
                        className={`${wrapButton} self-start`}
                        onClick={() => {
                            clear();
                            setAsks(true);
                        }}
                    >
                        {t('payments.ask.button')}
                    </Button>
                    <ConfirmDialog
                        open={asks}
                        onOpenChange={setAsks}
                        title={t('payments.ask.button')}
                        description={t('payments.ask.body')}
                        confirmLabel={t('payments.ask.send')}
                        reasonRequired={{
                            ...REASON,
                            label: t('payments.ask.why'),
                            hint: t('payments.ask.hint'),
                        }}
                        busy={busy}
                        onConfirm={(reason) =>
                            send(
                                'post',
                                url,
                                { reason: reason ?? '' },
                                { onDone: () => setAsks(false) },
                            )
                        }
                    >
                        <OtherErrors errors={errors} fields={[]} />
                        <LostLine lost={lost} what="try_again" />
                        <LimitLine sending={busy} />
                    </ConfirmDialog>
                </>
            )}
        </AccountCard>
    );
}
