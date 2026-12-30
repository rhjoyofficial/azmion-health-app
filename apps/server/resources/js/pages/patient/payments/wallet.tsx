// "My wallet" (plan-WP-13 decisions 28 to 31): what is in it, what is still to pay, the way out for the money, and every movement. No name of
// a person, no doctor and nothing about health stands here: a family shares the phone.
import { Head, Link } from '@inertiajs/react';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import {
    AccountCard,
    useAccountRun,
    useBusy,
    wrapButton,
} from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import {
    ProblemAlert,
    problemOfPage,
    usePageErrors,
} from '@/kit/auth/code-step';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { DateText, MoneyText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { OtherErrors } from '@/kit/forms/other-errors';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { DueCards } from '@/kit/money/due-cards';
import type {
    WalletMove,
    WalletOutFacts,
    WalletPage,
    WalletPayoutRow,
    WalletPayoutState,
} from '@/types/payment-pages';

const FIELDS = ['name', 'bank', 'branch', 'number'] as const;

/** What the form says itself, where it was typed. */
const OF_THE_FORM = [
    'taka',
    'account',
    ...FIELDS.map((field) => `account.${field}`),
];

export default function Wallet(props: WalletPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const errors = usePageErrors() as Record<string, string>;
    const problem = problemOfPage(props.problem);
    const title = t('payments.wallet.title');
    // A request that went in empties the form.
    const [formKey, setFormKey] = useState(0);

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="payments"
            actingFor={null}
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <div className="flex flex-col gap-4 empty:hidden">
                    <ProblemAlert problem={problem} surface="patient_web" />
                    <OtherErrors errors={errors} fields={OF_THE_FORM} />
                </div>
                <AccountCard title={t('payments.wallet.balance')}>
                    <MoneyText taka={props.freeTaka} className="text-h1" />
                    {props.heldTaka === 0 ? null : (
                        <p className="text-body text-text-primary">
                            {t('payments.wallet.held', {
                                taka: format.money(props.heldTaka),
                            })}
                        </p>
                    )}
                    <p className="text-body text-text-secondary">
                        {t('payments.wallet.use')}
                    </p>
                    <Link
                        href="/app/payments"
                        className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                    >
                        {t('payments.wallet.to_payments')}
                    </Link>
                </AccountCard>
                {props.dues.length === 0 ? null : (
                    <section className="flex flex-col gap-3">
                        <h2 className="text-h2 text-text-primary">
                            {t('payments.dues.title')}
                        </h2>
                        <p className="text-body text-text-secondary">
                            {t('payments.dues.body')}
                        </p>
                        <DueCards rows={props.dues} />
                    </section>
                )}
                {props.payouts.length === 0 ? null : (
                    <section className="flex flex-col gap-3">
                        <h2 className="text-h2 text-text-primary">
                            {t('payments.wallet.out.asked')}
                        </h2>
                        <ul className="flex flex-col gap-3">
                            {props.payouts.map((row) => (
                                <li key={row.id}>
                                    <Payout row={row} busy={busy} send={send} />
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                <TakeOut
                    key={`${formKey}-${props.out.mostTaka}`}
                    out={props.out}
                    busy={busy}
                    send={send}
                    onSent={() => setFormKey(formKey + 1)}
                />
                <Moves moves={props.moves} />
            </div>
            {dialog}
        </AuthWorkArea>
    );
}

const tones: Record<WalletPayoutState, BadgeTone> = {
    requested: 'info',
    approved: 'info',
    initiated: 'info',
    paid: 'success',
    failed: 'warning',
    refused: 'neutral',
    returned: 'warning',
};

function Payout({
    row,
    busy,
    send,
}: {
    row: WalletPayoutRow;
    busy: boolean;
    send: RunAction;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const aboutId = useId();
    const [asks, setAsks] = useState(false);
    const { stopUrl } = row;

    return (
        <AccountCard>
            <div id={aboutId} className="flex min-w-0 flex-col gap-1">
                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                    <MoneyText taka={row.taka} className="text-h3" />
                    <Badge tone={tones[row.state]}>
                        {t(`payments.wallet.out_state.${row.state}`)}
                    </Badge>
                </div>
                <p className="text-body text-text-primary">
                    {row.lastFour === null
                        ? t('payments.wallet.out.to_card')
                        : t('payments.wallet.out.to_account', {
                              digits: row.lastFour,
                          })}
                </p>
                <p className="text-body text-text-secondary">
                    <DateText value={row.at} mode="datetime" />
                </p>
                {row.paidAfter === null ? null : (
                    <p className="text-body text-text-primary">
                        {t('payments.wallet.out.paid_after', {
                            at: format.dateTime(row.paidAfter),
                        })}
                    </p>
                )}
            </div>
            {stopUrl === null ? null : (
                <>
                    <Button
                        variant="secondary"
                        className={`${wrapButton} self-start`}
                        aria-describedby={aboutId}
                        onClick={() => setAsks(true)}
                    >
                        {t('payments.wallet.out.stop')}
                    </Button>
                    <ConfirmDialog
                        tone="danger"
                        open={asks}
                        onOpenChange={setAsks}
                        title={t('payments.wallet.out.stop_ask')}
                        description={t('payments.wallet.out.stop_body', {
                            taka: format.money(row.taka),
                        })}
                        confirmLabel={t('payments.wallet.out.stop')}
                        cancelLabel={t('payments.wallet.out.keep')}
                        busy={busy}
                        onConfirm={() =>
                            send(
                                { method: 'post', url: stopUrl },
                                {
                                    onSuccess: () => setAsks(false),
                                    onError: () => setAsks(false),
                                },
                            )
                        }
                    />
                </>
            )}
        </AccountCard>
    );
}

type Account = Record<(typeof FIELDS)[number], string>;

/** The server takes this much. A number is typed in groups too, so it has room for the spaces. */
const LONGEST: Record<keyof Account, number> = {
    name: 100,
    bank: 100,
    branch: 100,
    number: 30,
};

const NO_ACCOUNT: Account = { name: '', bank: '', branch: '', number: '' };

/** How many digits somebody typed, in either script and in groups. */
const countDigits = (text: string) =>
    /^[\d০-৯\s-]*$/.test(text) ? text.replace(/[\s-]/g, '').length : 0;

function TakeOut({
    out,
    busy,
    send,
    onSent,
}: {
    out: WalletOutFacts;
    busy: boolean;
    send: RunAction;
    onSent: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = usePageErrors() as Record<string, string>;
    const [taka, setTaka] = useState<number | null>(null);
    const [account, setAccount] = useState<Account>(NO_ACCOUNT);
    const [checked, setChecked] = useState(false);
    const [asks, setAsks] = useState(false);
    const { askUrl } = out;
    const isTakaRight = taka !== null && taka >= 1 && taka <= out.mostTaka;
    // The server may know better than this page: then the words say so, and the fields open.
    const isRefused = 'account' in errors;
    const byAccount = Math.max(0, (taka ?? 0) - out.cardTaka);
    const needsAccount = isTakaRight && (byAccount > 0 || isRefused);
    const wrong = (field: keyof Account): string | undefined => {
        if (!checked) {
            return errors[`account.${field}`];
        }

        if (field === 'number') {
            const digits = countDigits(account.number);

            return digits < 8 || digits > 20
                ? t('payments.wallet.out.number_wrong')
                : errors['account.number'];
        }

        return account[field].trim() === ''
            ? t('forms.required')
            : errors[`account.${field}`];
    };
    const goOn = (event: FormEvent) => {
        event.preventDefault();
        setChecked(true);
        const digits = countDigits(account.number);
        const isComplete =
            !needsAccount ||
            (FIELDS.every((field) => account[field].trim() !== '') &&
                digits >= 8 &&
                digits <= 20);

        if (isTakaRight && isComplete) {
            setAsks(true);
        }
    };
    const close = () => setAsks(false);

    return (
        <AccountCard title={t('payments.wallet.out.title')}>
            {askUrl === null ? (
                <p className="text-body text-text-primary">
                    {t(`payments.wallet.why_not.${out.whyNot ?? 'empty'}`)}
                </p>
            ) : (
                <>
                    <div className="flex flex-col gap-2 text-body text-text-primary">
                        <p className="text-body-strong">
                            {t('payments.wallet.out.most', {
                                taka: format.money(out.mostTaka),
                            })}
                        </p>
                        {out.dueTaka === 0 ? null : (
                            <p>
                                {t('payments.wallet.out.dues', {
                                    taka: format.money(out.dueTaka),
                                })}
                            </p>
                        )}
                        {out.cardTaka === 0 ? null : (
                            <p>
                                {t('payments.wallet.out.card', {
                                    taka: format.money(out.cardTaka),
                                })}
                            </p>
                        )}
                        {out.cardTaka >= out.mostTaka ? null : (
                            <p>
                                {t(
                                    out.cardTaka === 0
                                        ? 'payments.wallet.out.account_only'
                                        : 'payments.wallet.out.account',
                                    { hours: format.number(out.waitHours) },
                                )}
                            </p>
                        )}
                    </div>
                    <form
                        noValidate
                        onSubmit={goOn}
                        className="flex flex-col items-start gap-4"
                    >
                        <FormField
                            label={t('payments.wallet.out.taka')}
                            required
                            error={
                                checked && !isTakaRight
                                    ? t('payments.wallet.out.taka_wrong', {
                                          most: format.number(out.mostTaka),
                                      })
                                    : errors.taka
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
                        {errors.account ? (
                            <Alert
                                tone="danger"
                                announce
                                title={errors.account}
                            />
                        ) : null}
                        {needsAccount ? (
                            <fieldset className="flex w-full flex-col gap-4">
                                <legend className="mb-4 text-body-strong text-text-primary">
                                    {t('payments.wallet.out.need_account', {
                                        taka: format.money(
                                            byAccount > 0
                                                ? byAccount
                                                : (taka ?? 0),
                                        ),
                                    })}
                                </legend>
                                {FIELDS.map((field) => (
                                    <FormField
                                        key={field}
                                        label={t(
                                            `payments.wallet.out.${field}`,
                                        )}
                                        hint={
                                            field === 'name'
                                                ? t(
                                                      'payments.wallet.out.name_hint',
                                                  )
                                                : undefined
                                        }
                                        required
                                        error={wrong(field)}
                                    >
                                        {(control) => (
                                            <TextInput
                                                {...control}
                                                autoComplete="off"
                                                inputMode={
                                                    field === 'number'
                                                        ? 'numeric'
                                                        : undefined
                                                }
                                                maxLength={LONGEST[field]}
                                                value={account[field]}
                                                onChange={(event) =>
                                                    setAccount({
                                                        ...account,
                                                        [field]:
                                                            event.target.value,
                                                    })
                                                }
                                            />
                                        )}
                                    </FormField>
                                ))}
                            </fieldset>
                        ) : null}
                        <LimitLine sending={busy} />
                        <Button
                            type="submit"
                            loading={busy}
                            className={wrapButton}
                        >
                            {t('payments.wallet.out.go')}
                        </Button>
                    </form>
                    <ConfirmDialog
                        open={asks}
                        onOpenChange={setAsks}
                        title={t('payments.wallet.out.ask', {
                            taka: format.money(taka ?? 0),
                        })}
                        description={
                            needsAccount
                                ? t('payments.wallet.out.ask_account', {
                                      taka: format.money(
                                          byAccount > 0
                                              ? byAccount
                                              : (taka ?? 0),
                                      ),
                                      digits: account.number
                                          .replace(/[\s-]/g, '')
                                          .slice(-4),
                                  })
                                : t('payments.wallet.out.ask_card')
                        }
                        confirmLabel={t('payments.wallet.out.go')}
                        busy={busy}
                        onConfirm={() =>
                            send(
                                {
                                    method: 'post',
                                    url: askUrl,
                                    data: {
                                        taka,
                                        account: needsAccount ? account : null,
                                    },
                                },
                                {
                                    onSuccess: () => {
                                        close();
                                        onSent();
                                    },
                                    onError: close,
                                    onDeferred: close,
                                },
                            )
                        }
                    />
                </>
            )}
        </AccountCard>
    );
}

function Moves({ moves }: { moves: WalletPage['moves'] }) {
    const { t } = useI18n();
    const headingId = useId();
    const list = useAccountList<WalletMove>('moves', { ...moves, links: {} });

    return (
        <section className="flex flex-col gap-3">
            <h2 id={headingId} className="text-h2 text-text-primary">
                {t('payments.wallet.moves')}
            </h2>
            {list.failed ? (
                <StateBlock kind="error" onRetry={list.retry} />
            ) : list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    title={t('payments.wallet.moves_empty')}
                    message={t('payments.wallet.moves_empty_hint')}
                />
            ) : (
                <ul
                    aria-labelledby={headingId}
                    aria-busy={list.busy || undefined}
                    className="flex flex-col divide-y divide-border-default rounded-lg border border-border-default bg-surface-card px-4"
                >
                    {list.rows.map((row) => (
                        <li
                            key={row.id}
                            className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3"
                        >
                            <div className="flex min-w-0 flex-col">
                                <p className="text-body text-text-primary">
                                    {t(`payments.wallet.move.${row.what}`)}
                                </p>
                                <p className="text-caption-regular text-text-secondary">
                                    <DateText value={row.at} mode="datetime" />
                                </p>
                            </div>
                            <p className="text-body-strong text-text-primary">
                                {row.taka > 0 ? '+' : '-'}
                                <MoneyText taka={Math.abs(row.taka)} />
                            </p>
                        </li>
                    ))}
                </ul>
            )}
            {list.footer}
        </section>
    );
}
