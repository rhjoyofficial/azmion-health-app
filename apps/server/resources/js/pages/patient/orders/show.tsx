// PA-70, one order: what was ordered, what it costs, what has happened, and leaving it while that is still free.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { DateText, MoneyText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { formatDateTime, formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { RefundTrack } from '@/kit/money/refund-track';
import type { OrderEvent, OrderShowPage } from '@/types/service-pages';
import { OrderBadge, VisitText } from './parts';

export default function OrderShow(props: OrderShowPage) {
    const { t, digits, grouping } = useI18n();
    const { errors } = usePage().props;
    const { order } = props;
    const visit = useBookingVisit();
    const [asks, setAsks] = useState(false);
    const title = t('services.show.title', { number: order.number });
    const refused = (errors as Record<string, string> | undefined)?.form;
    const isPaid = props.payPageUrl === null;

    const cancel = () => {
        if (props.cancelUrl === null || visit.busy) {
            return;
        }

        router.post(
            props.cancelUrl,
            {},
            visit.options({
                preserveScroll: true,
                onSuccess: () => setAsks(false),
                onError: () => setAsks(false),
            }),
        );
    };

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="orders"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <div role="alert" className="empty:hidden">
                    {refused === undefined ? null : (
                        <Alert tone="warning" title={refused} />
                    )}
                    {visit.failure === null || asks ? null : (
                        <Alert tone="danger" title={t('services.lab.failed')} />
                    )}
                </div>
                <AccountCard>
                    <div className="flex flex-wrap items-center gap-2">
                        <OrderBadge order={order} />
                    </div>
                    <h2 className="text-h2 text-text-primary">
                        {t(`services.kind.${order.kind}`)}
                    </h2>
                    {order.partner === null ? null : (
                        <p className="text-body text-text-primary">
                            {order.partner}
                        </p>
                    )}
                    {order.answerBy === null ? null : (
                        <p className="text-body text-text-primary">
                            {t(
                                order.totalTaka === null
                                    ? 'services.show.answer_by_unpaid'
                                    : 'services.show.answer_by',
                                {
                                    time: formatDateTime(order.answerBy, {
                                        digits,
                                    }),
                                },
                            )}
                        </p>
                    )}
                    {order.moneyBack === null ? null : (
                        <Alert
                            tone="info"
                            title={t(`services.show.money.${order.moneyBack}`)}
                        >
                            {props.refunds.length === 0 ? null : (
                                <div className="flex flex-col gap-3">
                                    {props.refunds.map((one) => (
                                        <RefundTrack
                                            key={one.id}
                                            refund={one}
                                        />
                                    ))}
                                </div>
                            )}
                        </Alert>
                    )}
                    {props.checkedUntil === null ? null : (
                        <Alert
                            tone="info"
                            title={t('services.show.checked', {
                                time: formatDateTime(props.checkedUntil, {
                                    digits,
                                }),
                            })}
                        />
                    )}
                    {props.payPageUrl === null ||
                    props.checkedUntil !== null ||
                    order.totalTaka === null ? null : (
                        <div className="flex flex-col items-start gap-2">
                            {order.payBy === null ? null : (
                                <p className="text-body text-text-primary">
                                    {t('services.show.pay_by', {
                                        time: formatDateTime(order.payBy, {
                                            digits,
                                        }),
                                    })}
                                </p>
                            )}
                            <Button asChild className={wrapButton}>
                                <Link href={props.payPageUrl}>
                                    {t('services.show.pay', {
                                        taka: formatMoney(order.totalTaka, {
                                            digits,
                                            grouping,
                                        }),
                                    })}
                                </Link>
                            </Button>
                        </div>
                    )}
                </AccountCard>
                {order.visitFrom === null &&
                props.address === null &&
                props.visitor === null ? null : (
                    <AccountCard>
                        <dl className="flex flex-col gap-3 text-body text-text-primary">
                            {order.visitFrom === null ? null : (
                                <Fact word={t('services.show.visit')}>
                                    <VisitText
                                        from={order.visitFrom}
                                        to={order.visitTo}
                                    />
                                </Fact>
                            )}
                            {props.address === null ? null : (
                                <Fact word={t('services.show.address')}>
                                    {props.address}
                                </Fact>
                            )}
                            {props.visitor === null ? null : (
                                <Fact word={t('services.show.visitor')}>
                                    {props.visitor.name}
                                    {props.visitor.phone === null ? null : (
                                        <>
                                            {', '}
                                            <a
                                                href={`tel:${props.visitor.phone}`}
                                                className="underline"
                                            >
                                                {props.visitor.phone}
                                            </a>
                                        </>
                                    )}
                                </Fact>
                            )}
                        </dl>
                    </AccountCard>
                )}
                <AccountCard>
                    <h2 className="text-h2 text-text-primary">
                        {t('services.show.lines')}
                    </h2>
                    <ul className="flex flex-col gap-2 text-body text-text-primary">
                        {props.lines.map((line, index) => (
                            <li
                                key={index}
                                className="flex justify-between gap-4"
                            >
                                <span className="min-w-0 break-words">
                                    {line.name}
                                    {line.pieces === null ? null : (
                                        <span className="block text-text-secondary">
                                            {t('services.show.pieces', {
                                                count: line.pieces,
                                            })}
                                        </span>
                                    )}
                                    {line.isAvailable === false ? (
                                        <span className="block text-text-secondary">
                                            {t('services.show.missing')}
                                        </span>
                                    ) : null}
                                </span>
                                {line.taka === null ? null : (
                                    <MoneyText taka={line.taka} />
                                )}
                            </li>
                        ))}
                    </ul>
                    {order.totalTaka === null ? null : (
                        <p className="flex justify-between gap-4 text-body-strong text-text-primary">
                            <span>{t('services.lab.total')}</span>
                            <MoneyText taka={order.totalTaka} />
                        </p>
                    )}
                </AccountCard>
                {props.reports.length === 0 ? null : (
                    <AccountCard>
                        <h2 className="text-h2 text-text-primary">
                            {t('services.show.reports')}
                        </h2>
                        <ul className="flex flex-col gap-3">
                            {props.reports.map((report) => (
                                <li key={report.url}>
                                    <Button
                                        asChild
                                        variant="secondary"
                                        className={wrapButton}
                                    >
                                        <Link href={report.url}>
                                            {report.title}
                                        </Link>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                        <p className="text-body text-text-secondary">
                            {t('services.show.report_from', {
                                partner: order.partner ?? '',
                            })}
                        </p>
                    </AccountCard>
                )}
                <AccountCard>
                    <h2 className="text-h2 text-text-primary">
                        {t('services.show.history')}
                    </h2>
                    <ol className="flex flex-col gap-2 text-body text-text-primary">
                        {props.history.map((event, index) => (
                            <li key={index} className="flex flex-col">
                                <EventWord event={event} />
                                <span className="text-caption text-text-secondary">
                                    <DateText
                                        value={event.at}
                                        mode="datetime"
                                    />
                                </span>
                            </li>
                        ))}
                    </ol>
                </AccountCard>
                <div className="flex flex-wrap gap-3">
                    <Button asChild variant="secondary" className={wrapButton}>
                        <Link href={props.listUrl}>
                            {t('services.show.all')}
                        </Link>
                    </Button>
                    {props.cancelUrl === null ? null : (
                        <Button
                            variant="ghost"
                            className={wrapButton}
                            onClick={() => {
                                visit.forget();
                                setAsks(true);
                            }}
                        >
                            {t('services.show.cancel')}
                        </Button>
                    )}
                </div>
            </div>
            <ConfirmDialog
                open={asks}
                onOpenChange={setAsks}
                tone="danger"
                title={t('services.show.cancel_ask')}
                description={t(
                    isPaid
                        ? 'services.show.cancel_paid'
                        : 'services.show.cancel_unpaid',
                )}
                confirmLabel={t('services.show.cancel')}
                cancelLabel={t('services.show.cancel_keep')}
                busy={visit.busy}
                onConfirm={cancel}
            >
                {visit.failure === null ? null : (
                    <Alert tone="danger" title={t('services.lab.failed')} />
                )}
            </ConfirmDialog>
        </AuthWorkArea>
    );
}

/** What a line of the history says: its own word, else the small step, else the state. */
function EventWord({ event }: { event: OrderEvent }) {
    const { t } = useI18n();

    if (event.note !== null) {
        return <span>{t(`services.event.${event.note}`)}</span>;
    }

    return (
        <span>
            {event.step === null
                ? t(`services.status.${event.status}`)
                : t(`services.step.${event.step}`)}
        </span>
    );
}

function Fact({ word, children }: { word: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-caption text-text-secondary">{word}</dt>
            <dd className="break-words">{children}</dd>
        </div>
    );
}
