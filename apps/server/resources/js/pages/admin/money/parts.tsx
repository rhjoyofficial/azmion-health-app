// What the finance pages share (plan-WP-13 decisions 15, 24 to 27 and 44): the tabs, one write
// with its refusals, the dialog that asks why, the cards of what waits for a second person, and the
// card of one refund. Every state is words with a badge, never a colour alone.
import { Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { useFocusOnNews } from '@/kit/booking/news-focus';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import type { ConfirmDialogProps } from '@/kit/feedback/confirm-dialog';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { useAdminRun } from '@/kit/layouts/admin-page';
import { cn } from '@/lib/utils';
import type {
    FinanceRefundRow,
    PaymentStatus,
    RefundStatus,
    WaitingList,
    WaitingRow,
} from '@/types/payment-pages';
import type { WholePayoutAccount } from '@/types/payout-pages';
import { AccountLines } from './account-lines';
import { useWholeAccount } from './payout-parts';

export const PAYMENTS = '/admin/money/payments';
export const REFUNDS = '/admin/money/refunds';
export const DIFFERENCES = '/admin/money/differences';
export const DUES = '/admin/money/dues';
export const PAYOUTS = '/admin/money/wallet-payouts';

export const cardClass =
    'flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4';

const tabs = [
    {
        key: 'home',
        href: '/admin/money',
        permissions: ['payments.ledger.read'],
    },
    { key: 'payments', href: PAYMENTS, permissions: ['payments.ledger.read'] },
    { key: 'refunds', href: REFUNDS, permissions: ['payments.refunds.issue'] },
    {
        key: 'withdrawals',
        href: '/admin/money/withdrawals',
        permissions: [
            'payments.withdrawals.decide',
            'payments.payout_holds.lift',
        ],
    },
    {
        key: 'batches',
        href: '/admin/money/batches',
        permissions: [
            'payments.payout_runs.create',
            'payments.payout_runs.approve',
        ],
    },
    { key: 'dues', href: DUES, permissions: ['payments.dues.read'] },
    {
        key: 'payouts',
        href: PAYOUTS,
        permissions: ['payments.balances.adjust'],
    },
    {
        key: 'bank_files',
        href: '/admin/money/bank-files',
        permissions: ['payments.reconciliation.run'],
    },
    {
        key: 'differences',
        href: DIFFERENCES,
        permissions: ['payments.reconciliation.run'],
    },
    {
        key: 'ledger',
        href: '/admin/money/ledger',
        permissions: ['payments.ledger.read'],
    },
] as const;

/** The pages about money, each only for whoever may open it. */
export function MoneyTabs({
    current,
}: {
    current: (typeof tabs)[number]['key'];
}) {
    const { t } = useI18n();
    const { props } = usePage();
    const permissions =
        (props as { auth?: { permissions?: string[] } }).auth?.permissions ??
        [];

    return (
        <nav
            aria-label={t('money_office.nav.label')}
            className="flex flex-wrap gap-2"
        >
            {tabs
                .filter(({ permissions: anyOf }) =>
                    anyOf.some((one) => permissions.includes(one)),
                )
                .map(({ key, href }) => (
                    <Link
                        key={key}
                        href={href}
                        aria-current={key === current ? 'page' : undefined}
                        className={cn(
                            'inline-flex min-h-touch items-center rounded-md border px-4 text-label',
                            key === current
                                ? 'border-border-focus bg-surface-primary-subtle text-text-link underline underline-offset-4'
                                : 'border-border-default bg-surface-card text-text-primary',
                        )}
                    >
                        {t(`money_office.nav.${key}`)}
                    </Link>
                ))}
        </nav>
    );
}

/** One fact with its name: a row of a definition list. */
export function Fact({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex min-w-0 flex-col">
            <dt className="text-caption-regular text-text-secondary">
                {label}
            </dt>
            <dd className="text-body wrap-anywhere text-text-primary">
                {children}
            </dd>
        </div>
    );
}

const paymentTones: Record<PaymentStatus, BadgeTone> = {
    initiated: 'neutral',
    pending: 'info',
    on_hold: 'warning',
    closed: 'neutral',
    paid: 'success',
    failed: 'neutral',
    cancelled: 'neutral',
    expired: 'neutral',
    refunded: 'info',
    partially_refunded: 'info',
};

export function PaymentBadge({ status }: { status: PaymentStatus }) {
    const { t } = useI18n();

    return (
        <Badge tone={paymentTones[status]}>
            {t(`money_office.state.${status}`)}
        </Badge>
    );
}

const refundTones: Record<RefundStatus, BadgeTone> = {
    requested: 'warning',
    approved: 'info',
    initiated: 'info',
    succeeded: 'success',
    failed: 'danger',
    rejected: 'neutral',
};

export type Failure = 'server_failed' | 'line_dead';

export type Decide = {
    /** Sends one decision. It asks for the PIN by itself, and two presses are one. */
    send: (
        url: string,
        data: Record<string, string | string[] | number | boolean | null>,
        onDone: () => void,
    ) => void;
    busy: boolean;
    failure: Failure | null;
    /** The refusal of the server, in words. */
    problem: string | undefined;
    /** Before a dialog opens: what the last one said is over. */
    reset: () => void;
    /** The PIN first, for a call that answers JSON; null where the page has no PIN box. */
    confirmFirst: ReturnType<typeof useAdminRun>['confirmFirst'];
    dialog: ReactNode;
    /** A dialog of a decision is open: it says what went wrong, and the page does not. */
    isAsking: boolean;
    setAsking: (isAsking: boolean) => void;
};

export function useDecide(): Decide {
    const { run, confirmFirst, dialog } = useAdminRun();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<Failure | null>(null);
    const [isAsking, setAsking] = useState(false);
    /** The refusals of before: the same words stay in the page until the next answer. */
    const [seen, setSeen] = useState<unknown>(null);
    const errors = usePage().props.errors ?? {};

    return {
        send: (url, data, onDone) => {
            if (busy) {
                return;
            }

            setBusy(true);
            setFailure(null);
            setSeen(errors);
            run(
                { method: 'post', url, data },
                {
                    onServerFailed: () => setFailure('server_failed'),
                    onLineDead: () => setFailure('line_dead'),
                    onSuccess: onDone,
                    onFinish: () => setBusy(false),
                },
            );
        },
        busy,
        failure,
        problem:
            seen === errors
                ? undefined
                : Object.values(errors as Record<string, string>).find(Boolean),
        reset: () => {
            setFailure(null);
            setSeen(errors);
        },
        confirmFirst,
        dialog,
        isAsking,
        setAsking,
    };
}

/** Why nothing happened, where the person pressed. */
export function DecideAlert({ decide }: { decide: Decide }) {
    const { t } = useI18n();
    const words =
        decide.failure === null
            ? decide.problem
            : t(`money_office.${decide.failure}`);
    const box = useFocusOnNews(words ?? null);

    return words === undefined ? null : (
        <div ref={box} tabIndex={-1} className="outline-none">
            <Alert tone="danger" title={words} announce />
        </div>
    );
}

/**
 * The same words on the page, when the dialog is gone: what was decided about has another sum now, or
 * somebody was quicker. Nothing is pressed again by itself.
 */
export function DecideNews({ decide }: { decide: Decide }) {
    return decide.isAsking ? null : <DecideAlert decide={decide} />;
}

/** A decision with the sentence that says why. `note: false`: only yes or no. */
export function DecisionDialog({
    decide,
    note = true,
    noteLabel,
    noteHint,
    children,
    ...props
}: Omit<ConfirmDialogProps, 'busy' | 'reasonRequired'> & {
    decide: Decide;
    note?: boolean;
    noteLabel?: string;
    noteHint?: string;
}) {
    const { t } = useI18n();
    const { setAsking } = decide;
    const { open } = props;

    useEffect(() => {
        if (open !== true) {
            return;
        }

        setAsking(true);

        return () => setAsking(false);
    }, [open, setAsking]);

    return (
        <ConfirmDialog
            {...props}
            busy={decide.busy}
            reasonRequired={
                note
                    ? {
                          minLength: 10,
                          maxLength: 500,
                          label: noteLabel ?? t('money_office.note.label'),
                          // The second person, and whoever approves, reads these words and sees no patient (RL-12).
                          hint: `${noteHint ?? t('money_office.note.hint')} ${t('money_office.note.nobody')}`,
                      }
                    : undefined
            }
        >
            <DecideAlert decide={decide} />
            {children}
        </ConfirmDialog>
    );
}

/** What waits for a second person, oldest first. */
export function Waiting({
    list,
    decide,
}: {
    list: WaitingList;
    decide: Decide;
}) {
    const { t } = useI18n();

    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-h2 text-text-primary">
                {t('money_office.waiting.title')}
            </h2>
            {list.rows.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('money_office.waiting.none')}
                </p>
            ) : (
                <>
                    <p className="text-body text-text-secondary">
                        {t('money_office.waiting.description')}
                    </p>
                    <WaitingCards rows={list.rows} decide={decide} />
                </>
            )}
            {list.hasMore ? (
                <p className="text-body-strong text-text-primary">
                    {t('money_office.waiting.more')}
                </p>
            ) : null}
        </section>
    );
}

export function WaitingCards({
    rows,
    decide,
}: {
    rows: WaitingRow[];
    decide: Decide;
}) {
    const { t } = useI18n();
    const [pressed, setOpen] = useState<{
        row: WaitingRow;
        agrees: boolean;
    } | null>(null);
    // A row that is gone, or that has another sum by now, is not answered: the new sum needs a press of its own.
    const isThere = rows.some(
        ({ id, amountTaka }) =>
            id === pressed?.row.id && amountTaka === pressed.row.amountTaka,
    );
    const open = isThere ? pressed : null;
    const url = open?.agrees ? open.row.approveUrl : open?.row.refuseUrl;

    return (
        <>
            <ul className="flex flex-col gap-3">
                {rows.map((row) => (
                    <li key={row.id}>
                        <WaitingCard
                            row={row}
                            decide={decide}
                            onAnswer={(agrees) => {
                                decide.reset();
                                setOpen({ row, agrees });
                            }}
                        />
                    </li>
                ))}
            </ul>
            <DecisionDialog
                decide={decide}
                note={false}
                open={open !== null}
                onOpenChange={() => setOpen(null)}
                tone={open?.agrees === false ? 'danger' : 'confirm'}
                title={t(
                    open?.agrees === false
                        ? 'money_office.waiting.refuse_title'
                        : 'money_office.waiting.agree_title',
                )}
                description={t(
                    open?.agrees !== false
                        ? 'money_office.waiting.agree_body'
                        : open.row.asks === 'office_cancel'
                          ? 'money_office.waiting.refuse_cancel_body'
                          : open.row.asks === 'no_show'
                            ? 'money_office.waiting.refuse_no_show_body'
                            : 'money_office.waiting.refuse_body',
                )}
                confirmLabel={t(
                    open?.agrees === false
                        ? 'money_office.waiting.refuse'
                        : 'money_office.waiting.agree',
                )}
                onConfirm={() => {
                    if (typeof url === 'string') {
                        decide.send(url, {}, () => setOpen(null));
                    }
                }}
            >
                {open === null ? null : <WhatWaits row={open.row} />}
            </DecisionDialog>
        </>
    );
}

function useWhat(): (row: WaitingRow) => string {
    const { t } = useI18n();
    const format = useFormat();

    return (row) =>
        [
            t(`money_office.asks.${row.asks}`),
            row.amountTaka === null
                ? row.setting
                : format.money(row.amountTaka),
            row.whose,
        ]
            .filter(Boolean)
            .join(', ');
}

function WhatWaits({ row, number }: { row: WaitingRow; number?: string }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <div className="flex flex-col gap-1 text-body text-text-primary">
            <p className="text-body-strong wrap-anywhere">
                {t(`money_office.asks.${row.asks}`)}
            </p>
            {row.amountTaka === null ? null : (
                <p className="text-h3">{format.money(row.amountTaka)}</p>
            )}
            {row.setting === null ? null : (
                <p className="wrap-anywhere">{row.setting}</p>
            )}
            {row.whose === null ? null : (
                <p className="wrap-anywhere">{row.whose}</p>
            )}
            {row.account === null ? null : (
                <AccountLines account={row.account} number={number} />
            )}
            {row.weAlone === null ? null : (
                <p>
                    {t(
                        `money_office.waiting.${row.weAlone ? 'we_alone' : 'shared'}`,
                    )}
                </p>
            )}
            {row.note === null ? null : (
                <p className="wrap-anywhere whitespace-pre-line">{row.note}</p>
            )}
        </div>
    );
}

function WaitingCard({
    row,
    decide,
    onAnswer,
}: {
    row: WaitingRow;
    decide: Decide;
    onAnswer: (agrees: boolean) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const what = useWhat()(row);
    const at = format.dateTime(row.askedAt);
    const whole = useWholeAccount<WholePayoutAccount>(row.accountUrl, decide);

    return (
        <article className={cardClass}>
            <WhatWaits row={row} number={whole.facts?.number} />
            {whole.problem === null ? null : (
                <Alert tone="danger" title={whole.problem} />
            )}
            <div className="text-body text-text-secondary">
                <p>
                    {row.askedBy === null
                        ? t('money_office.waiting.asked_nobody', { at })
                        : t('money_office.waiting.asked', {
                              at,
                              name: row.askedBy,
                          })}
                </p>
                <p>
                    {row.endsAt === null
                        ? t('money_office.waiting.never_ends')
                        : t('money_office.waiting.ends', {
                              at: format.dateTime(row.endsAt),
                          })}
                </p>
            </div>
            {row.whyNot === null ? null : (
                <p className="text-body text-text-primary">
                    {t(`money_office.why_not.${row.whyNot}`)}
                </p>
            )}
            <div className="flex flex-wrap items-center gap-3">
                {row.accountUrl === null || whole.facts !== null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        loading={whole.isAsking}
                        aria-label={t('money_office.batch.show_number_of', {
                            name: row.whose ?? '',
                        })}
                        onClick={whole.ask}
                    >
                        {t('money_office.account.show_number')}
                    </Button>
                )}
                {row.approveUrl === null ? null : (
                    <Button
                        className="max-sm:w-full"
                        aria-label={t('money_office.waiting.agree_to', {
                            what,
                        })}
                        onClick={() => onAnswer(true)}
                    >
                        {t('money_office.waiting.agree')}
                    </Button>
                )}
                {row.refuseUrl === null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        aria-label={t('money_office.waiting.refuse_to', {
                            what,
                        })}
                        onClick={() => onAnswer(false)}
                    >
                        {t('money_office.waiting.refuse')}
                    </Button>
                )}
                {row.paymentUrl === null ? null : (
                    <PaymentLink
                        url={row.paymentUrl}
                        taka={row.amountTaka ?? 0}
                        at={row.askedAt}
                    />
                )}
            </div>
        </article>
    );
}

function PaymentLink({
    url,
    taka,
    at,
}: {
    url: string;
    taka: number;
    at: string;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { url: here } = usePage();

    // The page of that payment shows this card too: no link to itself.
    return here.split('?')[0] === url ? null : (
        <Link
            href={url}
            aria-label={t('money_office.refunds.payment_of', {
                taka: format.money(taka),
                at: format.dateTime(at),
            })}
            className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
        >
            {t('money_office.refunds.payment')}
        </Link>
    );
}

type Way = 'again' | 'to_wallet' | 'panel';

/** Refunds as cards, with the ways on for one that stands still. */
export function RefundCards({
    rows,
    decide,
}: {
    rows: FinanceRefundRow[];
    decide: Decide;
}) {
    const [open, setOpen] = useState<{
        row: FinanceRefundRow;
        way: Way;
    } | null>(null);

    return (
        <>
            <ul className="flex flex-col gap-3">
                {rows.map((row) => (
                    <li key={row.id}>
                        <RefundCard
                            row={row}
                            onWay={(way) => {
                                decide.reset();
                                setOpen({ row, way });
                            }}
                        />
                    </li>
                ))}
            </ul>
            {open === null ? null : (
                <WayOn
                    key={`${open.row.id}-${open.way}`}
                    row={open.row}
                    way={open.way}
                    decide={decide}
                    onClose={() => setOpen(null)}
                />
            )}
        </>
    );
}

function RefundCard({
    row,
    onWay,
}: {
    row: FinanceRefundRow;
    onWay: (way: Way) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const ways: [Way, string | null][] = [
        ['again', row.againUrl],
        ['to_wallet', row.toWalletUrl],
        ['panel', row.panelUrl],
    ];

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col">
                    <p className="text-h3 text-text-primary">
                        {format.money(row.amountTaka)}
                    </p>
                    <p className="text-body text-text-primary">
                        {t(`money_office.reason.${row.reason}`)}
                    </p>
                </div>
                <Badge tone={refundTones[row.status]}>
                    {t(`money_office.refund_state.${row.status}`)}
                </Badge>
            </div>
            <div className="flex flex-col text-body text-text-secondary">
                <p>{format.dateTime(row.createdAt)}</p>
                {row.askedBy === null ? null : (
                    <p>
                        {t('money_office.refunds.asked_by', {
                            name: row.askedBy,
                        })}
                    </p>
                )}
                {row.walletTaka === 0 ? null : (
                    <p>
                        {t('money_office.refunds.wallet_part', {
                            taka: format.money(row.walletTaka),
                        })}
                    </p>
                )}
                {row.toSendTaka === 0 ? null : (
                    <p>
                        {t('money_office.refunds.to_send', {
                            taka: format.money(row.toSendTaka),
                        })}
                    </p>
                )}
                {row.bankNumber === null ? null : (
                    <p className="wrap-anywhere">
                        {t('money_office.refunds.bank_number', {
                            number: row.bankNumber,
                        })}
                    </p>
                )}
            </div>
            {row.stuck === null ? null : (
                <Alert
                    tone="warning"
                    title={t(`money_office.stuck.${row.stuck}`)}
                />
            )}
            <div className="flex flex-wrap items-center gap-3">
                {ways.map(([way, url]) =>
                    url === null ? null : (
                        <Button
                            key={way}
                            variant="secondary"
                            className="max-sm:w-full"
                            aria-label={`${t(`money_office.stuck.${way}`)}: ${format.money(row.toSendTaka)}, ${format.dateTime(row.createdAt)}`}
                            onClick={() => onWay(way)}
                        >
                            {t(`money_office.stuck.${way}`)}
                        </Button>
                    ),
                )}
                {row.paymentUrl === null ? null : (
                    <PaymentLink
                        url={row.paymentUrl}
                        taka={row.amountTaka}
                        at={row.createdAt}
                    />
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
    row: FinanceRefundRow;
    way: Way;
    decide: Decide;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [arrived, setArrived] = useState<'arrived' | 'not_arrived' | null>(
        null,
    );
    const [missing, setMissing] = useState(false);
    const taka = format.money(row.toSendTaka);
    const common = {
        decide,
        open: true,
        onOpenChange: onClose,
    };

    if (way === 'again') {
        return (
            <DecisionDialog
                {...common}
                note={false}
                title={t('money_office.stuck.again_title', { taka })}
                description={t('money_office.stuck.again_body')}
                confirmLabel={t('money_office.stuck.again')}
                onConfirm={() => decide.send(row.againUrl ?? '', {}, onClose)}
            />
        );
    }

    if (way === 'to_wallet') {
        return (
            <DecisionDialog
                {...common}
                title={t('money_office.stuck.to_wallet_title', { taka })}
                description={t('money_office.stuck.to_wallet_body')}
                confirmLabel={t('money_office.stuck.to_wallet')}
                noteLabel={t('money_office.stuck.to_wallet_note')}
                onConfirm={(note) =>
                    decide.send(
                        row.toWalletUrl ?? '',
                        { note: note ?? '' },
                        onClose,
                    )
                }
            />
        );
    }

    return (
        <DecisionDialog
            {...common}
            title={t('money_office.stuck.panel_title')}
            description={t('money_office.stuck.panel_body', {
                number: row.bankNumber ?? '',
            })}
            confirmLabel={t('money_office.stuck.send_answer')}
            onConfirm={(note) => {
                setMissing(arrived === null);

                if (arrived !== null) {
                    decide.send(
                        row.panelUrl ?? '',
                        { arrived: arrived === 'arrived', note: note ?? '' },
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
                error={missing ? t('forms.required') : undefined}
                value={arrived}
                onChange={setArrived}
                options={[
                    {
                        value: 'arrived',
                        label: t('money_office.stuck.arrived'),
                    },
                    {
                        value: 'not_arrived',
                        label: t('money_office.stuck.not_arrived'),
                    },
                ]}
            />
            <p className="text-body text-text-primary">
                {t('money_office.needs_second')}
            </p>
        </DecisionDialog>
    );
}
