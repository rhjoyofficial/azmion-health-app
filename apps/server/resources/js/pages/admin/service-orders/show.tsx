// AD-49: one order at a partner. Finance is sent the money and nothing about what was ordered. The phone of the patient comes only with a
// press, because each look at it is written down.
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    OfficeOrderPage,
    StopReason,
    WithdrawReason,
} from '@/types/service-pages';
import { Details } from './parts/details';
import { Fact, Facts } from './parts/facts';
import { ORDER_TONE } from './parts/tones';

export default function ServiceOrder(props: OfficeOrderPage) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const { run, dialog } = useAdminRun();
    const { order, partner, money, details, stop } = props;
    const [busy, setBusy] = useState(false);
    const [isStopping, setStopping] = useState(false);
    const [why, setWhy] = useState<StopReason | null>(null);
    /** The report that is being taken back, by its address. */
    const [withdraws, setWithdraws] = useState<string | null>(null);
    const [wrong, setWrong] = useState<WithdrawReason | null>(null);
    const chosen = stop?.reasons.find((one) => one.reason === why) ?? null;

    const send = (url: string | undefined, reason: string | null) => {
        if (url === undefined || reason === null || busy) {
            return;
        }

        const close = () => {
            setStopping(false);
            setWithdraws(null);
        };

        setBusy(true);
        run(
            { method: 'post', url, data: { reason } },
            {
                onSuccess: close,
                onError: close,
                onFinish: () => setBusy(false),
            },
        );
    };

    /** The call about a parcel is made. */
    const press = (url: string | null) => {
        if (url === null || busy) {
            return;
        }

        setBusy(true);
        run(
            { method: 'post', url, data: {} },
            { onFinish: () => setBusy(false) },
        );
    };

    return (
        <AdminPage
            title={t('office_orders.order', { number: order.number })}
            activeKey="service-orders"
            back={{ href: props.listUrl, label: t('office_orders.back') }}
            dialog={dialog}
        >
            {errors.form ? (
                <Alert tone="warning" title={errors.form} announce />
            ) : null}
            <AdminCard title={t('office_orders.status')}>
                <div className="flex flex-wrap items-center gap-2">
                    <Badge tone={ORDER_TONE[order.status]}>
                        {t(`office_orders.status.${order.status}`)}
                    </Badge>
                    {order.isLate ? (
                        <Badge tone="danger">{t('office_orders.late')}</Badge>
                    ) : null}
                </div>
                {order.isCallDue ? (
                    <Alert tone="danger" title={t('office_orders.call')}>
                        <p>{t('office_orders.call_text')}</p>
                    </Alert>
                ) : null}
                {details === null || details.handledUrl === null ? null : (
                    <Button
                        className="self-start max-sm:self-stretch"
                        loading={busy}
                        onClick={() => press(details.handledUrl)}
                    >
                        {t('office_orders.call_done')}
                    </Button>
                )}
                {order.answerBy === null ? null : (
                    <p className="text-body text-text-primary">
                        {t('office_orders.answer_by', {
                            time: format.dateTime(order.answerBy),
                        })}
                    </p>
                )}
                <Facts>
                    <Fact label={t('office_orders.ordered_at')}>
                        {format.dateTime(order.orderedAt)}
                    </Fact>
                    <Fact label={t('office_orders.partner')}>
                        {partner.name}
                    </Fact>
                    <Fact label={t('office_orders.partner_phone')}>
                        {partner.phone ?? t('office_orders.unknown')}
                    </Fact>
                </Facts>
                {partner.url === null ? null : (
                    <Button asChild variant="secondary" className="self-start">
                        <Link href={partner.url}>
                            {t('office_orders.to_partner')}
                        </Link>
                    </Button>
                )}
            </AdminCard>
            {details === null ? null : (
                <Details
                    details={details}
                    kind={order.kind}
                    onWithdraw={setWithdraws}
                />
            )}
            <AdminCard title={t('office_orders.money')}>
                {money === null ? (
                    <p className="text-body text-text-secondary">
                        {t('office_orders.money.none')}
                    </p>
                ) : (
                    <>
                        <Facts>
                            <Fact label={t('office_orders.money.total')}>
                                {format.money(money.totalTaka)}
                            </Fact>
                            <Fact label={t('office_orders.money.partner')}>
                                {format.money(money.partnerTaka)}
                            </Fact>
                            <Fact label={t('office_orders.money.ours')}>
                                {format.money(money.ourTaka)}
                            </Fact>
                            {money.partnerBackTaka === 0 ? null : (
                                <Fact
                                    label={t(
                                        'office_orders.money.partner_back',
                                    )}
                                >
                                    {format.money(money.partnerBackTaka)}
                                </Fact>
                            )}
                        </Facts>
                        {money.backBp === null ? null : (
                            <p className="text-body text-text-primary">
                                {order.moneyBack === null
                                    ? t('office_orders.money.back_none')
                                    : t(
                                          `office_orders.money.${order.moneyBack}`,
                                      )}
                            </p>
                        )}
                    </>
                )}
            </AdminCard>
            {stop === null ? null : (
                <Button
                    variant="danger"
                    className="self-start max-sm:self-stretch"
                    onClick={() => setStopping(true)}
                >
                    {t('office_orders.stop')}
                </Button>
            )}
            <ConfirmDialog
                open={isStopping}
                onOpenChange={setStopping}
                tone="danger"
                title={t('office_orders.stop_ask')}
                description={t('office_orders.stop_text')}
                confirmLabel={t('office_orders.stop')}
                cancelLabel={t('office_orders.keep')}
                busy={busy}
                onConfirm={() => send(stop?.url, why)}
            >
                <RadioGroup
                    label={t('office_orders.stop_why')}
                    value={why}
                    required
                    options={(stop?.reasons ?? []).map(({ reason }) => ({
                        value: reason,
                        label: t(`office_orders.reason.${reason}`),
                    }))}
                    onChange={setWhy}
                />
                {chosen === null || money === null ? null : (
                    <p role="status" className="text-body text-text-primary">
                        {t(
                            chosen.givesBack
                                ? 'office_orders.gives_back'
                                : 'office_orders.gives_nothing',
                        )}
                    </p>
                )}
            </ConfirmDialog>
            <ConfirmDialog
                open={withdraws !== null}
                onOpenChange={(open) => (open ? null : setWithdraws(null))}
                tone="danger"
                title={t('office_orders.withdraw_ask')}
                description={t('office_orders.withdraw_text')}
                confirmLabel={t('office_orders.withdraw')}
                cancelLabel={t('office_orders.keep')}
                busy={busy}
                onConfirm={() => send(withdraws ?? undefined, wrong)}
            >
                <RadioGroup
                    label={t('office_orders.stop_why')}
                    value={wrong}
                    required
                    options={(details?.withdrawReasons ?? []).map((one) => ({
                        value: one,
                        label: t(`office_orders.withdraw.${one}`),
                    }))}
                    onChange={setWrong}
                />
            </ConfirmDialog>
        </AdminPage>
    );
}
