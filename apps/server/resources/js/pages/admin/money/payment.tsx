// One payment for finance (plan-WP-13 decisions 15, 26 and 27): where the money is, the two ways out
// of a held payment, and a refund by hand.
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type {
    FinancePaymentPage,
    HandRefundForm,
    HeldPayment,
} from '@/types/payment-pages';
import {
    DecisionDialog,
    DecideNews,
    Fact,
    MoneyTabs,
    PaymentBadge,
    RefundCards,
    WaitingCards,
    useDecide,
} from './parts';
import type { Decide } from './parts';
import { OpenRequest } from './request';
import { AdjustWallet } from './wallet';

export default function FinancePayment({
    payment,
    bankNumber,
    payerName,
    lines,
    refunds,
    papers,
    waiting,
    request,
    held,
    handRefund,
    wallet,
    listUrl,
}: FinancePaymentPage) {
    const { t } = useI18n();
    const format = useFormat();
    const decide = useDecide();

    return (
        <AdminPage
            title={t('money_office.payment.title')}
            activeKey="money"
            back={{ href: listUrl, label: t('money_office.payment.back') }}
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="payments" />
            <AdminCard
                title={t('money_office.payment.facts')}
                actions={<PaymentBadge status={payment.status} />}
            >
                <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <Fact label={t('money_office.payment.amount')}>
                        {format.money(payment.amountTaka)}
                    </Fact>
                    <Fact label={t('money_office.payment.at')}>
                        {format.dateTime(payment.at)}
                    </Fact>
                    <Fact label={t('money_office.payment.payer')}>
                        {payerName ?? t('money_office.payment.nameless')}
                    </Fact>
                    <Fact label={t('money_office.payment.gateway')}>
                        {t(`money_office.gateway.${payment.gateway}`)}
                    </Fact>
                    <Fact label={t('money_office.payment.our_number')}>
                        {payment.tranId}
                    </Fact>
                    <Fact label={t('money_office.payment.bank_number')}>
                        {bankNumber ?? t('money_office.payment.no_bank_number')}
                    </Fact>
                </dl>
                {payment.unusedReason === null ? null : (
                    <Alert
                        tone="info"
                        title={t(`money_office.unused.${payment.unusedReason}`)}
                    />
                )}
            </AdminCard>
            {held === null ? null : (
                <Held
                    held={held}
                    holdReason={payment.holdReason ?? 'risk'}
                    askedTaka={payment.amountTaka}
                    decide={decide}
                />
            )}
            {waiting.length === 0 ? null : (
                <section className="flex flex-col gap-3">
                    <h2 className="text-h2 text-text-primary">
                        {t('money_office.waiting.title')}
                    </h2>
                    <WaitingCards rows={waiting} decide={decide} />
                </section>
            )}
            {request === null ? null : (
                <OpenRequest request={request} decide={decide} isOnPayment />
            )}
            <AdminCard title={t('money_office.payment.lines')}>
                <ul className="flex flex-col gap-2">
                    {lines.map((line, index) => (
                        <li
                            key={`${line.kind}-${index}`}
                            className="flex flex-wrap justify-between gap-3 text-body text-text-primary"
                        >
                            <span>{t(`money_office.line.${line.kind}`)}</span>
                            <span className="tabular-nums">
                                {format.money(line.taka)}
                            </span>
                        </li>
                    ))}
                </ul>
            </AdminCard>
            {papers.length === 0 ? null : (
                <AdminCard title={t('money_office.payment.papers')}>
                    <ul className="flex flex-col gap-1">
                        {papers.map((paper) => (
                            <li key={paper.number}>
                                <a
                                    href={paper.url}
                                    className="inline-flex min-h-touch items-center text-body text-text-link underline underline-offset-4"
                                >
                                    {t(`money_office.paper.${paper.kind}`)}{' '}
                                    {paper.number}
                                </a>
                            </li>
                        ))}
                    </ul>
                </AdminCard>
            )}
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.payment.refunds')}
                </h2>
                {refunds.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('money_office.payment.no_refunds')}
                    </p>
                ) : (
                    <RefundCards rows={refunds} decide={decide} />
                )}
            </section>
            {handRefund === null ? null : (
                // Another sum than before: the form starts again with it.
                <HandRefund
                    key={handRefund.leftTaka}
                    form={handRefund}
                    isSecond={payment.unusedReason === 'paid_twice'}
                    decide={decide}
                />
            )}
            {wallet.adjustUrl === null ? null : (
                <AdjustWallet
                    key={`wallet-${wallet.freeTaka}`}
                    url={wallet.adjustUrl}
                    wallet={wallet}
                    decide={decide}
                />
            )}
        </AdminPage>
    );
}

function Held({
    held,
    holdReason,
    askedTaka,
    decide,
}: {
    held: HeldPayment;
    holdReason: 'risk' | 'amount' | 'currency';
    askedTaka: number;
    decide: Decide;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [way, setWay] = useState<'release' | 'refuse' | null>(null);
    const paisa = held.confirmedPaisa ?? 0;
    const whole = format.money(Math.floor(paisa / 100));
    const came =
        paisa % 100 === 0
            ? whole
            : t('money_office.held.with_paisa', {
                  taka: whole,
                  paisa: format.number(paisa % 100),
              });
    const url = way === 'release' ? held.releaseUrl : held.refuseUrl;
    const needsSecond =
        way === 'release' ? held.releaseNeedsSecond : held.refuseNeedsSecond;
    const open = (next: 'release' | 'refuse') => {
        decide.reset();
        setWay(next);
    };

    return (
        <AdminCard title={t('money_office.held.title')}>
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p>
                    {t(`money_office.held.${holdReason}`, {
                        taka: came,
                        asked: format.money(askedTaka),
                    })}
                </p>
                {holdReason === 'amount' && held.refuseNeedsSecond ? (
                    <p>{t('money_office.held.rest')}</p>
                ) : null}
                <p>
                    {held.goesBackAt === null
                        ? t('money_office.held.no_clock')
                        : t('money_office.held.goes_back', {
                              at: format.dateTime(held.goesBackAt),
                          })}
                </p>
                {held.whyNot === null ? null : (
                    <p>{t(`money_office.why_not.${held.whyNot}`)}</p>
                )}
            </div>
            <div className="flex flex-wrap gap-3">
                {held.releaseUrl === null ? null : (
                    <Button
                        className="max-sm:w-full"
                        onClick={() => open('release')}
                    >
                        {t('money_office.held.release')}
                    </Button>
                )}
                {held.refuseUrl === null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        onClick={() => open('refuse')}
                    >
                        {t('money_office.held.refuse')}
                    </Button>
                )}
            </div>
            {way === null ? null : (
                <DecisionDialog
                    decide={decide}
                    open
                    onOpenChange={() => setWay(null)}
                    tone={way === 'refuse' ? 'danger' : 'confirm'}
                    title={t(`money_office.held.${way}_title`)}
                    description={t(`money_office.held.${way}_body`)}
                    confirmLabel={t(`money_office.held.${way}`)}
                    onConfirm={(note) => {
                        if (url !== null) {
                            decide.send(url, { note: note ?? '' }, () =>
                                setWay(null),
                            );
                        }
                    }}
                >
                    {needsSecond ? (
                        <p className="text-body-strong text-text-primary">
                            {t('money_office.needs_second')}
                        </p>
                    ) : null}
                </DecisionDialog>
            )}
        </AdminCard>
    );
}

function HandRefund({
    form,
    isSecond,
    decide,
}: {
    form: HandRefundForm;
    /** The page is about the second of two payments; what goes back by hand is from the other one. */
    isSecond: boolean;
    decide: Decide;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [how, setHow] = useState<'all' | 'part'>('all');
    const [taka, setTaka] = useState<number | null>(null);
    const [reason, setReason] = useState<'complaint' | 'admin'>('complaint');
    const [bears, setBears] = useState<'we_alone' | 'shared'>('we_alone');
    const [wrong, setWrong] = useState(false);
    const [asking, setAsking] = useState(false);
    const left = format.money(form.leftTaka);
    const back = how === 'all' ? form.leftTaka : (taka ?? 0);
    const goOn = (event: FormEvent) => {
        event.preventDefault();
        const isWrong = back < 1 || back > form.leftTaka;
        setWrong(isWrong);

        if (!isWrong) {
            decide.reset();
            setAsking(true);
        }
    };

    return (
        <AdminCard title={t('money_office.hand.title')}>
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p>{t('money_office.hand.left', { taka: left })}</p>
                {isSecond ? <p>{t('money_office.hand.of_the_first')}</p> : null}
                {form.dueTaka === 0 ? null : (
                    <p>
                        {t('money_office.hand.due', {
                            taka: format.money(form.dueTaka),
                        })}
                    </p>
                )}
                <p className="text-text-secondary">
                    {t('money_office.hand.alone_up_to', {
                        taka: format.money(form.aloneUpToTaka),
                    })}
                </p>
            </div>
            <form
                noValidate
                onSubmit={goOn}
                className="flex flex-col items-start gap-4"
            >
                <RadioGroup
                    label={t('money_office.hand.how_much')}
                    name="how_much"
                    value={how}
                    onChange={(next) => {
                        setHow(next);
                        setWrong(false);
                    }}
                    options={[
                        {
                            value: 'all',
                            label: t('money_office.hand.all', { taka: left }),
                        },
                        { value: 'part', label: t('money_office.hand.part') },
                    ]}
                />
                {how === 'part' ? (
                    <FormField
                        label={t('money_office.hand.taka')}
                        required
                        error={
                            wrong
                                ? t('money_office.hand.taka_wrong', {
                                      left: format.number(form.leftTaka),
                                  })
                                : undefined
                        }
                        className="w-full sm:max-w-72"
                    >
                        {(control) => (
                            <MoneyInput
                                {...control}
                                value={taka}
                                onValueChange={(result) =>
                                    setTaka(result.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
                <RadioGroup
                    label={t('money_office.hand.reason')}
                    name="reason"
                    value={reason}
                    onChange={setReason}
                    options={(['complaint', 'admin'] as const).map((one) => ({
                        value: one,
                        label: t(`money_office.hand.reason_${one}`),
                    }))}
                />
                {form.canBeShared ? (
                    <RadioGroup
                        label={t('money_office.hand.who_bears')}
                        name="who_bears"
                        value={bears}
                        onChange={setBears}
                        options={(['we_alone', 'shared'] as const).map(
                            (one) => ({
                                value: one,
                                label: t(`money_office.hand.${one}`),
                            }),
                        )}
                    />
                ) : (
                    <p className="text-body text-text-primary">
                        {t('money_office.hand.only_we')}
                    </p>
                )}
                <Button type="submit" className="max-sm:w-full">
                    {t('money_office.hand.go')}
                </Button>
            </form>
            <DecisionDialog
                decide={decide}
                open={asking}
                onOpenChange={setAsking}
                title={t('money_office.hand.confirm_title', {
                    taka: format.money(back),
                })}
                description={t('money_office.hand.confirm_body')}
                confirmLabel={t('money_office.hand.confirm')}
                onConfirm={(note) =>
                    decide.send(
                        form.url,
                        {
                            checkout: form.checkoutId,
                            reason,
                            note: note ?? '',
                            taka: how === 'all' ? null : back,
                            we_alone: !form.canBeShared || bears === 'we_alone',
                            left: form.leftTaka,
                        },
                        () => setAsking(false),
                    )
                }
            >
                <p className="text-body text-text-primary">
                    {t(
                        `money_office.hand.${!form.canBeShared || bears === 'we_alone' ? 'we_alone' : 'shared'}`,
                    )}
                </p>
                {back - form.dueTaka > form.aloneUpToTaka ? (
                    <p className="text-body-strong text-text-primary">
                        {t('money_office.needs_second')}
                    </p>
                ) : null}
            </DecisionDialog>
        </AdminCard>
    );
}
