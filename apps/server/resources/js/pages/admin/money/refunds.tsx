// The refunds for finance (plan-WP-13 decisions 24 to 27 and 44): what waits for a second person,
// what does not go on by itself, the patients who ask for money back, and then every refund.
import { Link, router, usePage } from '@inertiajs/react';
import { Undo2 } from 'lucide-react';
import { parseListState, toQuery } from '@/kit/data/list-query';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';
import type {
    FinanceRefundRow,
    FinanceRefundsPage,
    RefundRequestRow,
    RefundStatus,
} from '@/types/payment-pages';
import {
    DecideNews,
    MoneyTabs,
    REFUNDS,
    RefundCards,
    Waiting,
    useDecide,
} from './parts';
import { LeftShares } from './left-shares';
import { OpenRequest } from './request';

const ALLOWED = { filters: ['status'], sorts: [] };

const STATES: RefundStatus[] = [
    'requested',
    'approved',
    'initiated',
    'succeeded',
    'failed',
    'rejected',
];

export default function FinanceRefunds({
    waiting,
    stuck,
    requests,
    leftShares,
    request,
    refunds,
}: FinanceRefundsPage) {
    const { t } = useI18n();
    const { url } = usePage();
    const nextPage = useNextPage();
    const decide = useDecide();
    const { filters } = parseListState(url);
    const { choice, isAsking, ask } = useChoice(filters);
    const list = useCursorList<FinanceRefundRow>(
        'refunds',
        { ...refunds, links: {} },
        ALLOWED,
    );
    const change = (next: Record<string, string>) =>
        router.get(
            REFUNDS,
            toQuery({ path: REFUNDS, filters: next, rest: {} }, ALLOWED),
            nextPage(ask(next, { preserveState: true })),
        );
    const more = (
        <p className="text-body-strong text-text-primary">
            {t('money_office.waiting.more')}
        </p>
    );

    return (
        <AdminPage
            title={t('money_office.refunds.title')}
            description={t('money_office.refunds.description')}
            activeKey="money"
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="refunds" />
            {request === null ? null : (
                <OpenRequest request={request} decide={decide} />
            )}
            <Waiting list={waiting} decide={decide} />
            <LeftShares list={leftShares} decide={decide} />
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.stuck.title')}
                </h2>
                {stuck.rows.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('money_office.stuck.none')}
                    </p>
                ) : (
                    <RefundCards rows={stuck.rows} decide={decide} />
                )}
                {stuck.hasMore ? more : null}
            </section>
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.requests.title')}
                </h2>
                {requests.rows.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('money_office.requests.none')}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {requests.rows.map((row) => (
                            <li key={row.id}>
                                <RequestCard row={row} />
                            </li>
                        ))}
                    </ul>
                )}
                {requests.hasMore ? more : null}
            </section>
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('money_office.refunds.all')}
                </h2>
                <FormField
                    label={t('money_office.payments.status')}
                    className="min-w-0 sm:max-w-72"
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={choice.status ?? ''}
                            onChange={(event) =>
                                change(
                                    event.target.value === ''
                                        ? {}
                                        : { status: event.target.value },
                                )
                            }
                            options={[
                                {
                                    value: '',
                                    label: t(
                                        'money_office.payments.status_all',
                                    ),
                                },
                                ...STATES.map((state) => ({
                                    value: state,
                                    label: t(
                                        `money_office.refund_state.${state}`,
                                    ),
                                })),
                            ]}
                        />
                    )}
                </FormField>
                {list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={Undo2}
                        title={t('money_office.refunds.none_title')}
                        message={t('money_office.refunds.none')}
                    />
                ) : (
                    <RefundCards rows={list.rows} decide={decide} />
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        loading={list.loadingMore || isAsking}
                        failed={list.moreFailed}
                    />
                ) : null}
            </section>
        </AdminPage>
    );
}

function RequestCard({ row }: { row: RefundRequestRow }) {
    const { t } = useI18n();
    const format = useFormat();
    const at = format.dateTime(row.askedAt);

    return (
        <article className="flex flex-col gap-1 rounded-lg border border-border-default bg-surface-card p-4">
            <p className="text-body-strong text-text-primary">
                {t('money_office.requests.asked', { at })}
            </p>
            <p className="text-body text-text-secondary">
                {t('money_office.requests.paid', {
                    taka: format.money(row.paidTaka),
                })}
            </p>
            {row.byOffice ? (
                <p className="text-body text-text-secondary">
                    {t('money_office.requests.by_office')}
                </p>
            ) : null}
            <Link
                href={row.openUrl}
                aria-label={t('money_office.requests.open_of', { at })}
                className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
            >
                {t('money_office.requests.open')}
            </Link>
        </article>
    );
}
