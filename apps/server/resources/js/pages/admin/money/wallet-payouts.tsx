// Wallet money on its way out (plan-WP-13 decision 29): what a colleague has to do first, then all of it. The whole number of an account
// is asked for one payout at a time, and only while it has to be paid.
import { Link } from '@inertiajs/react';
import { Wallet } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type {
    FinanceWalletPayoutRow,
    FinanceWalletPayoutsPage,
    PayoutAccountFacts,
} from '@/types/payment-pages';
import {
    DecideNews,
    DecisionDialog,
    Fact,
    MoneyTabs,
    PAYOUTS,
    cardClass,
    useDecide,
} from './parts';
import type { Decide } from './parts';
import { BY_STATE, StateFilter, useStateFilter } from './state-filter';

const STATES = [
    'requested',
    'approved',
    'initiated',
    'paid',
    'failed',
    'refused',
] as const;

const tones: Record<FinanceWalletPayoutRow['status'], BadgeTone> = {
    requested: 'warning',
    approved: 'info',
    initiated: 'info',
    paid: 'success',
    failed: 'warning',
    refused: 'neutral',
};

/** `pay`, `failed` and `returned` are asked of a second person; `panel` too. */
type Way = 'pay' | 'failed' | 'returned' | 'paid' | 'refuse' | 'panel';

export default function FinanceWalletPayouts({
    open,
    payouts,
}: FinanceWalletPayoutsPage) {
    const { t } = useI18n();
    const decide = useDecide();
    const filter = useStateFilter(PAYOUTS);
    const list = useCursorList<FinanceWalletPayoutRow>(
        'payouts',
        { ...payouts, links: {} },
        BY_STATE,
    );
    const [asked, setAsked] = useState<{
        row: FinanceWalletPayoutRow;
        way: Way;
    } | null>(null);
    const onWay = (row: FinanceWalletPayoutRow, way: Way) => {
        decide.reset();
        setAsked({ row, way });
    };

    return (
        <AdminPage
            title={t('money_office.payouts.title')}
            description={t('money_office.payouts.description')}
            activeKey="money"
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="payouts" />
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.payouts.open')}
                </h2>
                {open.rows.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('money_office.payouts.open_none')}
                    </p>
                ) : (
                    <Cards rows={open.rows} decide={decide} onWay={onWay} />
                )}
                {open.hasMore ? (
                    <p className="text-body-strong text-text-primary">
                        {t('money_office.payouts.open_more')}
                    </p>
                ) : null}
            </section>
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.payouts.all')}
                </h2>
                <StateFilter
                    value={filter.state}
                    onChange={filter.change}
                    options={[
                        {
                            value: '',
                            label: t('money_office.payments.status_all'),
                        },
                        ...STATES.map((state) => ({
                            value: state,
                            label: t(`money_office.payouts.state.${state}`),
                        })),
                    ]}
                />
                {list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={Wallet}
                        title={t('money_office.payouts.none_title')}
                        message={t('money_office.payouts.none')}
                    />
                ) : (
                    <Cards rows={list.rows} decide={decide} onWay={onWay} />
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        loading={list.loadingMore || filter.isAsking}
                        failed={list.moreFailed}
                    />
                ) : null}
            </section>
            {asked === null ? null : (
                <WayOn
                    key={`${asked.row.id}-${asked.way}`}
                    row={asked.row}
                    way={asked.way}
                    decide={decide}
                    onClose={() => setAsked(null)}
                />
            )}
        </AdminPage>
    );
}

function Cards({
    rows,
    decide,
    onWay,
}: {
    rows: FinanceWalletPayoutRow[];
    decide: Decide;
    onWay: (row: FinanceWalletPayoutRow, way: Way) => void;
}) {
    return (
        <ul className="flex flex-col gap-3">
            {rows.map((row) => (
                <li key={row.id}>
                    <PayoutCard
                        row={row}
                        decide={decide}
                        onWay={(way) => onWay(row, way)}
                    />
                </li>
            ))}
        </ul>
    );
}

/** The whole number, when somebody asks for it. It lives in this card alone and is gone with it; the server writes down who read it. */
function useAccount(url: string | null, { confirmFirst }: Decide) {
    const { t } = useI18n();
    const [facts, setFacts] = useState<PayoutAccountFacts | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [isAsking, setIsAsking] = useState(false);
    const ask = async () => {
        if (url === null) {
            return;
        }

        setIsAsking(true);
        setProblem(null);
        const answer = await requestJson<PayoutAccountFacts>(url);
        setIsAsking(false);

        if (answer.ok) {
            setFacts(answer.data);
        } else if (answer.code === 'step_up_required' && confirmFirst) {
            confirmFirst(() => void ask());
        } else {
            setProblem(
                answer.message ?? t('money_office.payouts.number_failed'),
            );
        }
    };

    // Paid by now, or no longer to be paid: the number goes from the screen too.
    return {
        facts: url === null ? null : facts,
        problem,
        isAsking,
        ask: () => void ask(),
    };
}

function PayoutCard({
    row,
    decide,
    onWay,
}: {
    row: FinanceWalletPayoutRow;
    decide: Decide;
    onWay: (way: Way) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const taka = format.money(row.taka);
    const name = row.payerName ?? t('money_office.payment.nameless');
    const ways: { way: Way; isThere: boolean; isMain?: boolean }[] = [
        { way: 'paid', isThere: row.paidUrl !== null, isMain: true },
        {
            way: row.asks ?? 'pay',
            isThere: row.askUrl !== null && row.asks !== null,
            isMain: row.asks === 'pay',
        },
        { way: 'refuse', isThere: row.refuseUrl !== null },
        { way: 'panel', isThere: row.panelUrl !== null },
    ];
    const account = useAccount(row.accountUrl, decide);
    const label = (way: Way) =>
        t(
            way === 'panel'
                ? 'money_office.stuck.panel'
                : `money_office.payouts.${way}`,
        );

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col">
                    <p className="text-h3 text-text-primary">{taka}</p>
                    <p className="text-body text-text-primary">
                        {t(
                            row.isToCard
                                ? 'money_office.payouts.to_card'
                                : 'money_office.payouts.to_account',
                        )}
                    </p>
                </div>
                <Badge tone={row.isReturned ? 'warning' : tones[row.status]}>
                    {t(
                        `money_office.payouts.state.${row.isReturned ? 'returned' : row.status}`,
                    )}
                </Badge>
            </div>
            <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <Fact label={t('money_office.payouts.owner')}>{name}</Fact>
                {row.accountName === null ? null : (
                    <Fact label={t('money_office.payouts.account_name')}>
                        {row.accountName}
                    </Fact>
                )}
                {account.facts === null ? null : (
                    <Fact label={t('money_office.payouts.bank')}>
                        {account.facts.bank}, {account.facts.branch}
                    </Fact>
                )}
                {row.lastFour === null ? null : (
                    <Fact label={t('money_office.payouts.number')}>
                        {account.facts === null
                            ? t('money_office.payouts.ends_in', {
                                  digits: row.lastFour,
                              })
                            : account.facts.number}
                    </Fact>
                )}
                <Fact label={t('money_office.payouts.at')}>
                    {format.dateTime(row.at)}
                </Fact>
                {row.payAfter === null ? null : (
                    <Fact label={t('money_office.payouts.pay_after')}>
                        {format.dateTime(row.payAfter)}
                    </Fact>
                )}
                {row.endedAt === null ? null : (
                    <Fact label={t('money_office.payouts.ended')}>
                        {format.dateTime(row.endedAt)}
                    </Fact>
                )}
                {row.reference === null ? null : (
                    <Fact label={t('money_office.payouts.reference')}>
                        {row.reference}
                    </Fact>
                )}
                {row.bankNumber === null ? null : (
                    <Fact label={t('money_office.payouts.bank_number')}>
                        {row.bankNumber}
                    </Fact>
                )}
            </dl>
            {row.isUnclear ? (
                <Alert
                    tone="warning"
                    title={t('money_office.payouts.unclear')}
                />
            ) : null}
            {row.isAsked ? (
                <p className="text-body text-text-primary">
                    {t('money_office.payouts.asked')}
                </p>
            ) : null}
            {row.whyNot === null ? null : (
                <p className="text-body text-text-primary">
                    {t(`money_office.why_not.${row.whyNot}`)}
                </p>
            )}
            {account.problem === null ? null : (
                <Alert tone="danger" title={account.problem} />
            )}
            <div className="flex flex-wrap items-center gap-3">
                {row.accountUrl === null || account.facts !== null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        loading={account.isAsking}
                        aria-label={t('money_office.payouts.button_of', {
                            what: t('money_office.payouts.show_number'),
                            taka,
                            name,
                        })}
                        onClick={account.ask}
                    >
                        {t('money_office.payouts.show_number')}
                    </Button>
                )}
                {ways.map(({ way, isThere, isMain }) =>
                    isThere ? (
                        <Button
                            key={way}
                            variant={isMain ? 'primary' : 'secondary'}
                            className="max-sm:w-full"
                            aria-label={t('money_office.payouts.button_of', {
                                what: label(way),
                                taka,
                                name,
                            })}
                            onClick={() => onWay(way)}
                        >
                            {label(way)}
                        </Button>
                    ) : null,
                )}
                {row.paymentUrl === null ? null : (
                    <Link
                        href={row.paymentUrl}
                        aria-label={t('money_office.refunds.payment_of', {
                            taka,
                            at: format.dateTime(row.at),
                        })}
                        className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                    >
                        {t('money_office.refunds.payment')}
                    </Link>
                )}
            </div>
        </article>
    );
}

function WayOn({
    row,
    way,
    decide,
    onClose,
}: {
    row: FinanceWalletPayoutRow;
    way: Way;
    decide: Decide;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [reference, setReference] = useState('');
    const [arrived, setArrived] = useState<'arrived' | 'not_arrived' | null>(
        null,
    );
    const [checked, setChecked] = useState(false);
    const taka = format.money(row.taka);
    const typed = reference.trim();
    const isReferenceRight = typed.length >= 3 && typed.length <= 100;
    const common = { decide, open: true, onOpenChange: onClose };

    if (way === 'panel') {
        return (
            <DecisionDialog
                {...common}
                title={t('money_office.stuck.panel_title')}
                description={t('money_office.stuck.panel_body', {
                    number: row.bankNumber ?? '',
                })}
                confirmLabel={t('money_office.stuck.send_answer')}
                onConfirm={(note) => {
                    setChecked(true);

                    if (arrived !== null) {
                        decide.send(
                            row.panelUrl ?? '',
                            {
                                arrived: arrived === 'arrived',
                                note: note ?? '',
                            },
                            onClose,
                        );
                    }
                }}
            >
                <RadioGroup
                    label={t('money_office.stuck.panel')}
                    name="arrived"
                    required
                    disabled={decide.busy}
                    error={
                        checked && arrived === null
                            ? t('forms.required')
                            : undefined
                    }
                    value={arrived}
                    onChange={setArrived}
                    options={(['arrived', 'not_arrived'] as const).map(
                        (one) => ({
                            value: one,
                            label: t(`money_office.stuck.${one}`),
                        }),
                    )}
                />
                <p className="text-body text-text-primary">
                    {t('money_office.needs_second')}
                </p>
            </DecisionDialog>
        );
    }

    if (way === 'paid') {
        return (
            <DecisionDialog
                {...common}
                note={false}
                title={t('money_office.payouts.paid_title', { taka })}
                description={t('money_office.payouts.paid_body')}
                confirmLabel={t('money_office.payouts.paid')}
                onConfirm={() => {
                    setChecked(true);

                    if (isReferenceRight) {
                        decide.send(
                            row.paidUrl ?? '',
                            { reference: typed },
                            onClose,
                        );
                    }
                }}
            >
                <FormField
                    label={t('money_office.payouts.reference')}
                    required
                    error={
                        checked && !isReferenceRight
                            ? t('money_office.payouts.reference_wrong')
                            : undefined
                    }
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            autoComplete="off"
                            maxLength={100}
                            disabled={decide.busy}
                            value={reference}
                            onChange={(event) =>
                                setReference(event.target.value)
                            }
                        />
                    )}
                </FormField>
            </DecisionDialog>
        );
    }

    return (
        <DecisionDialog
            {...common}
            note={way !== 'refuse'}
            tone={way === 'pay' ? 'confirm' : 'danger'}
            title={t(`money_office.payouts.${way}_title`, { taka })}
            description={t(`money_office.payouts.${way}_body`)}
            confirmLabel={t(`money_office.payouts.${way}`)}
            onConfirm={(note) =>
                way === 'refuse'
                    ? decide.send(row.refuseUrl ?? '', {}, onClose)
                    : decide.send(
                          row.askUrl ?? '',
                          { what: way, note: note ?? '' },
                          onClose,
                      )
            }
        >
            {way === 'pay' ? (
                <div className="flex flex-col gap-1 text-body text-text-primary">
                    <p>{t('money_office.payouts.names')}</p>
                    <p className="text-body-strong wrap-anywhere">
                        {row.payerName ?? t('money_office.payment.nameless')}
                    </p>
                    <p className="text-body-strong wrap-anywhere">
                        {row.accountName}
                    </p>
                </div>
            ) : null}
        </DecisionDialog>
    );
}
