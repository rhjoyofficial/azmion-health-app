// The own money of a doctor (plan-WP-13 decisions 37 and 38, FR-DPT-05): what can be withdrawn, what still
// waits, the withdrawals with their papers, and the duty hours. It never says which consult waits, nor
// why: the money would tell who complained.
import { Link } from '@inertiajs/react';
import { Wallet } from 'lucide-react';
import { useState } from 'react';
import { useAccountRun, useBusy } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    DutyPayRow,
    EarningsPageProps,
    WithdrawalRow,
    WithdrawalState,
} from '@/types/earnings-pages';
import { EarningsFrame, useProviderName } from './parts';

const ALLOWED = { filters: [], sorts: [] } as const;

const linkClass =
    'inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4';

const tones: Record<WithdrawalState, BadgeTone> = {
    requested: 'info',
    approved: 'info',
    in_payout: 'info',
    paid: 'success',
    failed: 'danger',
    rejected: 'warning',
    cancelled: 'neutral',
};

export default function Earnings(props: EarningsPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const [isAsking, setAsking] = useState(false);
    const [toCancel, setToCancel] = useState<WithdrawalRow | null>(null);
    const list = useCursorList<WithdrawalRow>(
        'withdrawals',
        { ...props.withdrawals, links: {} },
        ALLOWED,
    );

    return (
        <EarningsFrame
            title={t('earnings.title')}
            problem={props.problem}
            dialog={dialog}
        >
            <Sums {...props} onWithdraw={() => setAsking(true)} />
            <Account account={props.account} url={props.accountUrl} />
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('earnings.list.title')}
                </h2>
                {list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={Wallet}
                        title={t('earnings.list.empty')}
                        message={t('earnings.list.empty_hint')}
                    />
                ) : (
                    <ul className="flex flex-col gap-3">
                        {list.rows.map((row) => (
                            <li key={row.id}>
                                <Withdrawal
                                    row={row}
                                    onCancel={() => setToCancel(row)}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        loading={list.loadingMore}
                        failed={list.moreFailed}
                    />
                ) : null}
            </section>
            <DutyHours rows={props.shifts} />
            {isAsking && props.withdrawUrl !== null ? (
                <WithdrawDialog
                    readyTaka={props.readyTaka}
                    busy={busy}
                    onClose={() => setAsking(false)}
                    onSend={(taka) =>
                        send(
                            {
                                method: 'post',
                                url: props.withdrawUrl ?? '',
                                data: { amount_taka: taka },
                            },
                            {
                                onSuccess: () => setAsking(false),
                                onDeferred: () => setAsking(false),
                            },
                        )
                    }
                />
            ) : null}
            <ConfirmDialog
                open={toCancel !== null}
                onOpenChange={() => setToCancel(null)}
                tone="danger"
                title={t('earnings.cancel.title')}
                description={t('earnings.cancel.body', {
                    taka: format.money(toCancel?.amountTaka ?? 0),
                })}
                confirmLabel={t('earnings.cancel.button')}
                busy={busy}
                onConfirm={() => {
                    if (toCancel?.cancelUrl) {
                        send(
                            { method: 'post', url: toCancel.cancelUrl },
                            { onFinish: () => setToCancel(null) },
                        );
                    }
                }}
            />
        </EarningsFrame>
    );
}

function Sums({
    readyTaka,
    waitingTaka,
    inPayoutTaka,
    paidTaka,
    minimumTaka,
    missingTaka,
    holdDays,
    account,
    accountUrl,
    hasOpenRequest,
    withdrawUrl,
    onWithdraw,
}: EarningsPageProps & { onWithdraw: () => void }) {
    const { t } = useI18n();
    const format = useFormat();
    const others = [
        {
            key: 'waiting',
            taka: waitingTaka,
            hint: t('earnings.sum.waiting_hint', {
                days: format.number(holdDays),
            }),
        },
        {
            key: 'on_its_way',
            taka: inPayoutTaka,
            hint: t('earnings.sum.on_its_way_hint'),
        },
        { key: 'paid', taka: paidTaka, hint: t('earnings.sum.paid_hint') },
    ];

    return (
        <>
            <section className="flex flex-col gap-2 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
                <h2 className="text-h3 text-text-primary">
                    {t('earnings.sum.ready')}
                </h2>
                <p className="text-h1 text-text-primary tabular-nums">
                    {format.money(Math.max(readyTaka, 0))}
                </p>
                {readyTaka < 0 ? (
                    <p className="text-body text-text-primary">
                        {t('earnings.sum.below_zero', {
                            taka: format.money(-readyTaka),
                        })}
                    </p>
                ) : null}
                {withdrawUrl === null ? (
                    <div className="flex flex-col text-body text-text-secondary">
                        {hasOpenRequest ? (
                            <p>{t('earnings.withdraw.open_already')}</p>
                        ) : missingTaka > 0 ? (
                            <p>
                                {t('earnings.withdraw.missing', {
                                    missing: format.money(missingTaka),
                                    minimum: format.money(minimumTaka),
                                })}
                            </p>
                        ) : account === null ? (
                            <>
                                <p>{t('earnings.withdraw.no_account')}</p>
                                <Link href={accountUrl} className={linkClass}>
                                    {t('earnings.account.enter')}
                                </Link>
                            </>
                        ) : null}
                    </div>
                ) : (
                    <Button
                        className="self-start max-sm:w-full"
                        onClick={onWithdraw}
                    >
                        {t('earnings.withdraw.button')}
                    </Button>
                )}
            </section>
            <dl className="grid gap-3 sm:grid-cols-3">
                {others.map(({ key, taka, hint }) => (
                    <div
                        key={key}
                        className="flex flex-col gap-1 rounded-lg border border-border-default bg-surface-card p-4"
                    >
                        <dt className="text-body text-text-primary">
                            {t(`earnings.sum.${key}`)}
                        </dt>
                        <dd className="text-h2 text-text-primary tabular-nums">
                            {format.money(taka)}
                        </dd>
                        <dd className="text-body text-text-secondary">
                            {hint}
                        </dd>
                    </div>
                ))}
            </dl>
        </>
    );
}

function Account({
    account,
    url,
}: {
    account: EarningsPageProps['account'];
    url: string;
}) {
    const { t } = useI18n();
    const provider = useProviderName();

    return (
        <AdminCard title={t('earnings.account.title')}>
            <p className="text-body wrap-anywhere text-text-primary">
                {account === null
                    ? t('earnings.account.none')
                    : t('earnings.account.ends_with', {
                          provider: provider(account.method, account.provider),
                          last4: account.last4,
                      })}
            </p>
            <Link href={url} className={linkClass}>
                {t(
                    account === null
                        ? 'earnings.account.enter'
                        : 'earnings.account.change',
                )}
            </Link>
        </AdminCard>
    );
}

function Withdrawal({
    row,
    onCancel,
}: {
    row: WithdrawalRow;
    onCancel: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const taka = format.money(row.amountTaka);

    return (
        <article className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h3 className="text-h3 text-text-primary">{taka}</h3>
                <Badge tone={tones[row.state]}>
                    {t(`earnings.state.${row.state}`)}
                </Badge>
            </div>
            <div className="flex flex-col text-body text-text-secondary">
                <p>
                    {t('earnings.list.asked', {
                        date: format.date(row.askedAt),
                    })}
                </p>
                {row.paidAt === null ? null : (
                    <p>
                        {t('earnings.list.paid', {
                            date: format.date(row.paidAt),
                            last4: row.accountLast4 ?? '',
                        })}
                    </p>
                )}
                {row.reference === null ? null : (
                    <p className="wrap-anywhere">
                        {t('earnings.list.reference', {
                            reference: row.reference,
                        })}
                    </p>
                )}
                {row.state === 'failed' ? (
                    <p>{t('earnings.list.failed_hint')}</p>
                ) : null}
            </div>
            {row.reason === null ? null : (
                <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                    {row.isOurReason
                        ? t(`earnings.reason.${row.reason}`)
                        : row.reason}
                </p>
            )}
            <div className="flex flex-wrap items-center gap-3 empty:hidden">
                {row.statementUrl === null ? null : (
                    <a
                        href={row.statementUrl}
                        aria-label={t('earnings.list.statement_of', { taka })}
                        className={linkClass}
                    >
                        {t('earnings.list.statement')}
                    </a>
                )}
                {row.cancelUrl === null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        aria-label={t('earnings.cancel.button_of', { taka })}
                        onClick={onCancel}
                    >
                        {t('earnings.cancel.button')}
                    </Button>
                )}
            </div>
        </article>
    );
}

function DutyHours({ rows }: { rows: DutyPayRow[] }) {
    const { t } = useI18n();
    const format = useFormat();

    return rows.length === 0 ? null : (
        <AdminCard
            title={t('earnings.shifts.title')}
            description={t('earnings.shifts.description')}
        >
            <ul className="flex flex-col divide-y divide-border-default">
                {rows.map((row) => (
                    <li
                        key={row.id}
                        className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3"
                    >
                        <span className="text-body text-text-primary">
                            {t('earnings.shifts.ended', {
                                at: format.dateTime(row.endedAt),
                            })}
                        </span>
                        <span className="text-body-strong text-text-primary tabular-nums">
                            {format.money(row.taka)}
                        </span>
                        <span className="basis-full text-body text-text-secondary">
                            {row.isReady
                                ? t('earnings.shifts.ready')
                                : row.readyAt === null
                                  ? t('earnings.sum.waiting')
                                  : t('earnings.shifts.ready_from', {
                                        date: format.date(row.readyAt),
                                    })}
                        </span>
                    </li>
                ))}
            </ul>
        </AdminCard>
    );
}

function WithdrawDialog({
    readyTaka,
    busy,
    onClose,
    onSend,
}: {
    readyTaka: number;
    busy: boolean;
    onClose: () => void;
    onSend: (taka: number) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = usePageErrors();
    const [taka, setTaka] = useState<number | null>(readyTaka);
    const [refused, setRefused] = useState<string | undefined>();

    return (
        <ConfirmDialog
            open
            onOpenChange={onClose}
            title={t('earnings.withdraw.title')}
            description={t('earnings.withdraw.body')}
            confirmLabel={t('earnings.withdraw.send')}
            busy={busy}
            onConfirm={() => {
                if (taka === null) {
                    setRefused(refused ?? t('forms.required'));
                } else {
                    onSend(taka);
                }
            }}
        >
            <FormField
                label={t('earnings.withdraw.amount')}
                hint={t('earnings.withdraw.at_most', {
                    taka: format.money(readyTaka),
                })}
                error={refused ?? errors.amount_taka}
                required
            >
                {(control) => (
                    <MoneyInput
                        {...control}
                        defaultValue={readyTaka}
                        min={1}
                        max={readyTaka}
                        onValueChange={({ value, error }) => {
                            setTaka(value);
                            setRefused(error);
                        }}
                    />
                )}
            </FormField>
        </ConfirmDialog>
    );
}
