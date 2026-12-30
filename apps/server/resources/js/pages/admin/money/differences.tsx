// The one list of what the bank, our rows and the books do not agree about (plan-WP-13 decision 41): what
// it is, what usually ends it, and a sentence of the person who ends it. No money moves here.
import { Link, router, usePage } from '@inertiajs/react';
import { Scale } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { parseListState, toQuery } from '@/kit/data/list-query';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';
import type {
    DifferenceKind,
    DifferenceRow,
    DifferencesPage,
} from '@/types/bank-pages';
import {
    DIFFERENCES,
    DecideNews,
    DecisionDialog,
    Fact,
    MoneyTabs,
    REFUNDS,
    cardClass,
    useDecide,
} from './parts';
import { usePaisa } from './paisa';

const ALLOWED = { filters: ['status', 'kind'], sorts: [] };

const KINDS: DifferenceKind[] = [
    'bank_only',
    'ours_only',
    'amount',
    'twice',
    'refund_unknown',
    'refund_amount',
    'unused_waits',
    'ledger',
    'paper',
];

export default function Differences({ differences, redDays }: DifferencesPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { url } = usePage();
    const nextPage = useNextPage();
    const decide = useDecide();
    const { filters } = parseListState(url);
    const { choice, isAsking, ask } = useChoice(filters);
    const [solving, setSolving] = useState<DifferenceRow | null>(null);
    const list = useCursorList<DifferenceRow>(
        'differences',
        { ...differences, links: {} },
        ALLOWED,
    );
    const change = (name: 'status' | 'kind', value: string) => {
        const next: Record<string, string> = { ...choice, [name]: value };
        const chosen = Object.fromEntries(
            Object.entries(next).filter(([, one]) => one !== ''),
        );
        router.get(
            DIFFERENCES,
            toQuery({ path: DIFFERENCES, filters: chosen, rest: {} }, ALLOWED),
            nextPage(ask(chosen, { preserveState: true })),
        );
    };

    return (
        <AdminPage
            title={t('money_office.differences.title')}
            description={t('money_office.differences.description', {
                days: format.number(redDays),
            })}
            activeKey="money"
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="differences" />
            <AdminCard>
                <div className="grid gap-3 sm:grid-cols-2">
                    <FormField label={t('money_office.differences.show')}>
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={choice.status ?? ''}
                                onChange={(event) =>
                                    change('status', event.target.value)
                                }
                                options={['', 'closed'].map((value) => ({
                                    value,
                                    label: t(
                                        `money_office.differences.${value === '' ? 'open' : 'closed'}`,
                                    ),
                                }))}
                            />
                        )}
                    </FormField>
                    <FormField label={t('money_office.differences.kind')}>
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={choice.kind ?? ''}
                                onChange={(event) =>
                                    change('kind', event.target.value)
                                }
                                options={[
                                    {
                                        value: '',
                                        label: t(
                                            'money_office.differences.all_kinds',
                                        ),
                                    },
                                    ...KINDS.map((kind) => ({
                                        value: kind,
                                        label: t(
                                            `money_office.difference.${kind}.title`,
                                        ),
                                    })),
                                ]}
                            />
                        )}
                    </FormField>
                </div>
            </AdminCard>
            {list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={Scale}
                    title={t('money_office.differences.none')}
                    message={t('money_office.differences.none_hint')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {list.rows.map((row) => (
                        <li key={row.id}>
                            <DifferenceCard
                                row={row}
                                onSolve={() => {
                                    decide.reset();
                                    setSolving(row);
                                }}
                            />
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
            {solving === null || solving.solveUrl === null ? null : (
                <DecisionDialog
                    decide={decide}
                    open
                    title={t('money_office.differences.solve_title')}
                    description={t('money_office.differences.solve_body')}
                    confirmLabel={t('money_office.differences.solve')}
                    noteHint={t('money_office.differences.solve_hint')}
                    onOpenChange={(open) => (open ? null : setSolving(null))}
                    onConfirm={(note) =>
                        decide.send(
                            solving.solveUrl ?? '',
                            { note: note ?? '' },
                            () => setSolving(null),
                        )
                    }
                />
            )}
        </AdminPage>
    );
}

function DifferenceCard({
    row,
    onSolve,
}: {
    row: DifferenceRow;
    onSolve: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const paisa = usePaisa();
    const title = t(`money_office.difference.${row.kind}.title`);
    const sum = (value: number | null) =>
        value === null ? t('money_office.differences.no_sum') : paisa(value);

    return (
        <article className={cardClass}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h2 className="text-h3 text-text-primary">{title}</h2>
                {row.status === 'open' ? (
                    row.isRed ? (
                        <Badge tone="danger">
                            {t('money_office.differences.is_red')}
                        </Badge>
                    ) : null
                ) : (
                    <Badge tone={row.status === 'gone' ? 'success' : 'neutral'}>
                        {t(`money_office.differences.state.${row.status}`)}
                    </Badge>
                )}
            </div>
            <p className="text-body text-text-primary">
                {t(`money_office.difference.${row.kind}.what`)}
            </p>
            <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Fact label={t('money_office.differences.expected')}>
                    {sum(row.expectedPaisa)}
                </Fact>
                <Fact label={t('money_office.differences.found')}>
                    {sum(row.foundPaisa)}
                </Fact>
                <Fact label={t('money_office.differences.since')}>
                    {format.dateTime(row.foundAt)}
                </Fact>
                {row.number === null ? null : (
                    <Fact label={t('money_office.differences.number')}>
                        {row.number}
                    </Fact>
                )}
                {row.account === null ? null : (
                    <Fact label={t('money_office.differences.account')}>
                        {row.account}
                    </Fact>
                )}
                {row.solvedAt === null ? null : (
                    <Fact label={t('money_office.differences.ended')}>
                        {row.solvedBy === null
                            ? format.dateTime(row.solvedAt)
                            : `${format.dateTime(row.solvedAt)}, ${row.solvedBy}`}
                    </Fact>
                )}
            </dl>
            {row.note === null ? null : (
                <p className="text-body wrap-anywhere text-text-primary">
                    {row.note}
                </p>
            )}
            {row.status === 'open' ? (
                <p className="text-body text-text-secondary">
                    {t(`money_office.difference.${row.kind}.next`)}
                </p>
            ) : null}
            {row.whyNot === 'own_side' ? (
                <p className="text-body text-text-primary">
                    {t('money_office.why_not.own_side')}
                </p>
            ) : null}
            <div className="flex flex-wrap items-center gap-3 empty:hidden">
                {row.solveUrl === null ? null : (
                    <Button
                        variant="secondary"
                        className="max-sm:w-full"
                        aria-label={t('money_office.differences.solve_of', {
                            what: title,
                            at: format.dateTime(row.foundAt),
                        })}
                        onClick={onSolve}
                    >
                        {t('money_office.differences.solve')}
                    </Button>
                )}
                {row.paymentUrl === null ? null : (
                    <PlainLink href={row.paymentUrl}>
                        {t('money_office.differences.payment')}
                    </PlainLink>
                )}
                {row.whyNot === 'on_refunds' ? (
                    <PlainLink href={REFUNDS}>
                        {t('money_office.differences.refunds')}
                    </PlainLink>
                ) : null}
            </div>
        </article>
    );
}

function PlainLink({ href, children }: { href: string; children: string }) {
    return (
        <Link
            href={href}
            className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
        >
            {children}
        </Link>
    );
}
