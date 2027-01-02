// What patients still owe (plan-WP-13 decisions 31 and 33), and letting go of one of these amounts.
import { HandCoins } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { FinanceDueRow, FinanceDuesPage } from '@/types/payment-pages';
import {
    DUES,
    DecideNews,
    DecisionDialog,
    MoneyTabs,
    cardClass,
    useDecide,
} from './parts';
import { BY_STATE, StateFilter, useStateFilter } from './state-filter';

const STATES = ['open', 'paid', 'waived'] as const;

const tones: Record<FinanceDueRow['status'], BadgeTone> = {
    open: 'warning',
    paid: 'success',
    waived: 'neutral',
};

export default function FinanceDues({ dues, aloneUpToTaka }: FinanceDuesPage) {
    const { t } = useI18n();
    const format = useFormat();
    const decide = useDecide();
    const filter = useStateFilter(DUES);
    const list = useCursorList<FinanceDueRow>(
        'dues',
        { ...dues, links: {} },
        BY_STATE,
    );
    const [open, setOpen] = useState<FinanceDueRow | null>(null);

    return (
        <AdminPage
            title={t('money_office.dues.title')}
            description={t('money_office.dues.description')}
            activeKey="money"
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="dues" />
            <StateFilter
                value={filter.state === '' ? 'open' : filter.state}
                onChange={filter.change}
                options={STATES.map((state) => ({
                    value: state,
                    label: t(`money_office.dues.state.${state}`),
                }))}
            />
            {list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={HandCoins}
                    title={t('money_office.dues.none_title')}
                    message={t('money_office.dues.none')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {list.rows.map((row) => (
                        <li key={row.id}>
                            <DueCard
                                row={row}
                                onWaive={() => {
                                    decide.reset();
                                    setOpen(row);
                                }}
                            />
                        </li>
                    ))}
                </ul>
            )}
            {list.hasMore ? (
                <LoadMore
                    onClick={list.loadMore}
                    loading={list.loadingMore || filter.isAsking}
                    failed={list.moreFailed}
                />
            ) : null}
            {open === null ? null : (
                <DecisionDialog
                    decide={decide}
                    open
                    onOpenChange={() => setOpen(null)}
                    tone="danger"
                    title={t('money_office.dues.waive_title', {
                        taka: format.money(open.taka),
                    })}
                    description={t('money_office.dues.waive_body', {
                        taka: format.money(aloneUpToTaka),
                    })}
                    confirmLabel={t('money_office.dues.waive')}
                    onConfirm={(note) =>
                        decide.send(
                            open.waiveUrl ?? '',
                            { note: note ?? '' },
                            () => setOpen(null),
                        )
                    }
                />
            )}
        </AdminPage>
    );
}

function DueCard({
    row,
    onWaive,
}: {
    row: FinanceDueRow;
    onWaive: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const taka = format.money(row.taka);
    const name = row.payerName ?? t('money_office.payment.nameless');

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <p className="text-h3 text-text-primary">{taka}</p>
                <Badge tone={tones[row.status]}>
                    {t(`money_office.dues.state.${row.status}`)}
                </Badge>
            </div>
            <div className="flex flex-col text-body text-text-secondary">
                {row.payerName === undefined ? null : (
                    <p className="wrap-anywhere">
                        {t('money_office.dues.payer', { name })}
                    </p>
                )}
                <p>{format.dateTime(row.at)}</p>
                {row.nettedTaka === 0 ? null : (
                    <p>
                        {t('money_office.dues.netted', {
                            taka: format.money(row.nettedTaka),
                        })}
                    </p>
                )}
            </div>
            {row.isAtBank ? (
                <p className="text-body text-text-primary">
                    {t('money_office.dues.at_bank')}
                </p>
            ) : null}
            {row.isAsked ? (
                <p className="text-body text-text-primary">
                    {t('money_office.dues.asked')}
                </p>
            ) : null}
            {row.whyNot === null ? null : (
                <p className="text-body text-text-primary">
                    {t(`money_office.why_not.${row.whyNot}`)}
                </p>
            )}
            {row.waiveUrl === null ? null : (
                <Button
                    variant="secondary"
                    className="self-start max-sm:w-full"
                    aria-label={t('money_office.dues.waive_of', { taka, name })}
                    onClick={onWaive}
                >
                    {t('money_office.dues.waive')}
                </Button>
            )}
        </article>
    );
}
