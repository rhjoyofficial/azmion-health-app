// The books, one account of the company at a time, the newest line first (plan-WP-13 "Routes"). Read only: a
// mistake is put right by a new entry. The accounts of patients and doctors are not here.
import { router, usePage } from '@inertiajs/react';
import { useMemo } from 'react';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { parseListState, toQuery } from '@/kit/data/list-query';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';
import type { LedgerLine, LedgerPage } from '@/types/bank-pages';
import { MoneyTabs } from './parts';

const LEDGER = '/admin/money/ledger';

const ALLOWED = { filters: ['account', 'from', 'to'], sorts: [] };

/** `1000-bank` is a name for the books; the key of its words has no dash. */
const accountWord = (code: string) =>
    `money_office.account_name.${code.replaceAll('-', '_')}`;

export default function Ledger({
    accounts,
    account,
    balanceTaka,
    lines,
}: LedgerPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { url } = usePage();
    const nextPage = useNextPage();
    const { filters } = parseListState(url);
    const { choice, ask } = useChoice(filters);
    // The table tells a new page of rows by the object it is given.
    const rows = useMemo(() => ({ ...lines, links: {} }), [lines]);
    const change = (name: 'account' | 'from' | 'to', value: string) => {
        const next: Record<string, string> = { ...choice, [name]: value };
        const chosen = Object.fromEntries(
            Object.entries(next).filter(([, one]) => one !== ''),
        );
        router.get(
            LEDGER,
            toQuery({ path: LEDGER, filters: chosen, rest: {} }, ALLOWED),
            nextPage(ask(chosen, { preserveState: true })),
        );
    };
    const columns: Column<LedgerLine>[] = [
        {
            key: 'at',
            header: t('money_office.ledger.at'),
            priority: 1,
            cell: (row) => format.dateTime(row.at),
        },
        {
            key: 'kind',
            header: t('money_office.ledger.kind'),
            priority: 2,
            cell: (row) => t(`money_office.entry.${row.kind}`),
        },
        {
            key: 'debit',
            header: t('money_office.ledger.debit'),
            align: 'end',
            priority: 3,
            cell: (row) =>
                row.debitTaka === 0 ? '' : format.money(row.debitTaka),
        },
        {
            key: 'credit',
            header: t('money_office.ledger.credit'),
            align: 'end',
            priority: 4,
            cell: (row) =>
                row.creditTaka === 0 ? '' : format.money(row.creditTaka),
        },
        {
            key: 'number',
            header: t('money_office.ledger.number'),
            align: 'end',
            priority: 5,
            cell: (row) => format.number(row.number),
        },
    ];

    return (
        <AdminPage
            title={t('money_office.ledger.title')}
            description={t('money_office.ledger.description')}
            activeKey="money"
        >
            <MoneyTabs current="ledger" />
            <AdminCard>
                <div className="grid gap-3 sm:grid-cols-3">
                    <FormField label={t('money_office.ledger.account')}>
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={choice.account ?? account}
                                onChange={(event) =>
                                    change('account', event.target.value)
                                }
                                options={accounts.map((code) => ({
                                    value: code,
                                    label: `${t(accountWord(code))} (${code.split('-')[0]})`,
                                }))}
                            />
                        )}
                    </FormField>
                    {(['from', 'to'] as const).map((name) => (
                        <FormField
                            key={name}
                            label={t(`money_office.ledger.${name}`)}
                        >
                            {(control) => (
                                <DateInput
                                    {...control}
                                    defaultValue={choice[name] ?? null}
                                    // Half a date is not a question yet.
                                    onValueChange={({ value, text }) =>
                                        value !== null || text === ''
                                            ? change(name, value ?? '')
                                            : undefined
                                    }
                                />
                            )}
                        </FormField>
                    ))}
                </div>
                <p className="text-body text-text-secondary">
                    {t('money_office.ledger.balance')}
                </p>
                <p className="text-h1 text-text-primary tabular-nums">
                    {balanceTaka < 0 ? '-' : ''}
                    {format.money(Math.abs(balanceTaka))}
                </p>
                {account === '1000-bank' ? (
                    <p className="text-body text-text-secondary">
                        {t('money_office.ledger.bank_hint')}
                    </p>
                ) : null}
            </AdminCard>
            <DataTable
                prop="lines"
                data={rows}
                columns={columns}
                caption={t(accountWord(account))}
                getRowId={(row) => row.id}
                rowLabel={(row) => format.number(row.number)}
                empty={{
                    title: t('money_office.ledger.none'),
                    message: t('money_office.ledger.none_hint'),
                }}
            />
        </AdminPage>
    );
}
