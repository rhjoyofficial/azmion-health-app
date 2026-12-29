// Every payment for finance, newest first (plan-WP-13 "Routes"): by state, or by the number that a
// patient reads out or that stands in the panel of the bank.
import { Link, router, usePage } from '@inertiajs/react';
import { CreditCard, Search } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { parseListState, toQuery } from '@/kit/data/list-query';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';
import type {
    FinancePaymentRow,
    FinancePaymentsPage,
    PaymentStatus,
} from '@/types/payment-pages';
import { MoneyTabs, PAYMENTS, PaymentBadge } from './parts';

const ALLOWED = { filters: ['status', 'number'], sorts: [] };

const STATES: PaymentStatus[] = [
    'on_hold',
    'paid',
    'partially_refunded',
    'refunded',
    'pending',
    'failed',
    'cancelled',
    'expired',
    'closed',
];

export default function FinancePayments({ payments }: FinancePaymentsPage) {
    const { t } = useI18n();
    const { url } = usePage();
    const nextPage = useNextPage();
    const { filters } = parseListState(url);
    const { choice, isAsking, ask } = useChoice(filters);
    const list = useCursorList<FinancePaymentRow>(
        'payments',
        { ...payments, links: {} },
        ALLOWED,
    );
    const [number, setNumber] = useState(filters.number ?? '');
    const change = (next: Record<string, string>) =>
        router.get(
            PAYMENTS,
            toQuery({ path: PAYMENTS, filters: next, rest: {} }, ALLOWED),
            nextPage(ask(next, { preserveState: true })),
        );
    const find = (event: FormEvent) => {
        event.preventDefault();
        const typed = number.trim();
        change(typed === '' ? {} : { number: typed });
    };

    return (
        <AdminPage
            title={t('money_office.payments.title')}
            description={t('money_office.payments.description')}
            activeKey="money"
        >
            <MoneyTabs current="payments" />
            <AdminCard>
                <form
                    role="search"
                    noValidate
                    onSubmit={find}
                    className="flex flex-wrap items-start gap-3"
                >
                    <FormField
                        label={t('money_office.payments.number')}
                        hint={t('money_office.payments.number_hint')}
                        className="min-w-0 flex-1 basis-72"
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                type="search"
                                autoComplete="off"
                                maxLength={80}
                                value={number}
                                onChange={(event) =>
                                    setNumber(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        type="submit"
                        variant="secondary"
                        className="max-sm:w-full sm:mt-7"
                    >
                        <Search aria-hidden className="size-4" />
                        {t('money_office.payments.find')}
                    </Button>
                    {filters.number === undefined ? null : (
                        <Button
                            variant="ghost"
                            className="max-sm:w-full sm:mt-7"
                            onClick={() => {
                                setNumber('');
                                change({});
                            }}
                        >
                            {t('money_office.payments.clear')}
                        </Button>
                    )}
                </form>
                <FormField
                    label={t('money_office.payments.status')}
                    className="min-w-0 sm:max-w-72"
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={choice.status ?? ''}
                            onChange={(event) => {
                                setNumber('');
                                change(
                                    event.target.value === ''
                                        ? {}
                                        : { status: event.target.value },
                                );
                            }}
                            options={[
                                {
                                    value: '',
                                    label: t(
                                        'money_office.payments.status_all',
                                    ),
                                },
                                ...STATES.map((state) => ({
                                    value: state,
                                    label: t(`money_office.state.${state}`),
                                })),
                            ]}
                        />
                    )}
                </FormField>
            </AdminCard>
            {list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={CreditCard}
                    title={t('money_office.payments.none_title')}
                    message={t('money_office.payments.none')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {list.rows.map((row) => (
                        <li key={row.id}>
                            <PaymentCard row={row} />
                        </li>
                    ))}
                </ul>
            )}
            {list.hasMore ? (
                <LoadMore
                    onClick={list.loadMore}
                    loading={list.loadingMore || isAsking}
                    failed={list.moreFailed}
                />
            ) : null}
        </AdminPage>
    );
}

function PaymentCard({ row }: { row: FinancePaymentRow }) {
    const { t } = useI18n();
    const format = useFormat();
    const taka = format.money(row.amountTaka);
    const at = format.dateTime(row.at);

    return (
        <article className="flex flex-col gap-2 rounded-lg border border-border-default bg-surface-card p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h2 className="text-h3">
                    <Link
                        href={row.url}
                        aria-label={t('money_office.payments.open', {
                            taka,
                            at,
                        })}
                        className="inline-flex min-h-touch items-center text-text-link underline underline-offset-4"
                    >
                        {taka}
                    </Link>
                </h2>
                <PaymentBadge status={row.status} />
            </div>
            <p className="text-body text-text-primary">{at}</p>
            <p className="text-body wrap-anywhere text-text-secondary">
                {t(`money_office.gateway.${row.gateway}`)}, {row.tranId}
            </p>
            {row.unusedReason === null ? null : (
                <p className="text-body text-text-primary">
                    {t(`money_office.unused.${row.unusedReason}`)}
                </p>
            )}
        </article>
    );
}
