// "We are asking the bank" (plan-WP-13 decision 10). Coming back from the bank proves nothing, so this page says only what the server knows:
// never "paid" before the server says it, and when the bank stays silent it says that too.
import { Head, Link, router } from '@inertiajs/react';
import { CircleCheck, Clock, Hourglass, TriangleAlert } from 'lucide-react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useCameBack } from '@/kit/booking/came-back';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { usePaymentState } from '@/kit/money/use-payment-state';
import { useOtherPageAtTop } from '@/lib/open-at-top';
import type { PaymentStateAnswer, WaitPage } from '@/types/payment-pages';

const icons: Record<PaymentStateAnswer['ends'], typeof Clock> = {
    asking: Hourglass,
    paid: CircleCheck,
    failed: TriangleAlert,
    held: Clock,
    wrong_sum: TriangleAlert,
    unused: Clock,
    over: TriangleAlert,
};

export default function Wait(props: WaitPage) {
    const { t } = useI18n();
    const openAtTop = useOtherPageAtTop();
    const askAnew = () =>
        router.reload({
            onSuccess: openAtTop,
            // Nobody pressed anything, and the question goes on: the page keeps what it said.
            onHttpException: () => false,
            onNetworkError: () => false,
        });
    const { state, isLate, isLost } = usePaymentState(
        props.state,
        props.stateUrl,
        askAnew,
    );
    const { ends } = state;
    const says = ends === 'asking' && isLate ? 'late' : ends;
    // The addresses belong to the state the page was made for. A moment later the page comes anew with the right ones.
    const isFresh = props.state.ends === ends;

    useCameBack(askAnew);

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('payments.wait.title')}
            activeKey="payments"
            actingFor={null}
        >
            <Head title={t('payments.wait.title')} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <AccountCard>
                    <div role="status" className="flex min-w-0 flex-col gap-2">
                        <h2 className="flex min-w-0 items-start gap-2 text-h2 text-text-primary">
                            <Icon icon={icons[ends]} className="mt-1" />
                            <span className="min-w-0 break-words">
                                {t(`payments.wait.${says}`)}
                            </span>
                        </h2>
                        <p className="text-body text-text-primary">
                            {t(
                                says === 'paid' && props.isOrder
                                    ? 'payments.wait.paid_order_body'
                                    : says === 'paid' && props.isChat
                                      ? 'payments.wait.paid_chat_body'
                                      : `payments.wait.${says}_body`,
                            )}
                        </p>
                    </div>
                    {isLost ? (
                        <Alert
                            tone="info"
                            title={t('payments.wait.no_answer')}
                        />
                    ) : null}
                    <div className="flex flex-wrap gap-3">
                        {isFresh && props.payAgainUrl !== null ? (
                            <Button asChild className={wrapButton}>
                                <Link href={props.payAgainUrl}>
                                    {t('payments.wait.again')}
                                </Link>
                            </Button>
                        ) : null}
                        {props.bookingUrl === null ? null : (
                            <Button
                                asChild
                                variant={
                                    ends === 'paid' ? 'primary' : 'secondary'
                                }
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
                        {props.paymentUrl === null ? null : (
                            <Button
                                asChild
                                variant="secondary"
                                className={wrapButton}
                            >
                                <Link href={props.paymentUrl}>
                                    {t('payments.wait.money')}
                                </Link>
                            </Button>
                        )}
                    </div>
                </AccountCard>
            </div>
        </AuthWorkArea>
    );
}
