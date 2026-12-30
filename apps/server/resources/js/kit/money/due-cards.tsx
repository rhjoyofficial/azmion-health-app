// What is still to pay, one card for each amount: on the wallet page of whoever owes it, and on the list of one person.
import { Link } from '@inertiajs/react';
import { useId } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { MoneyText } from '@/kit/display/text';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { DueRow } from '@/types/payment-pages';

export function DueCards({ rows, label }: { rows: DueRow[]; label?: string }) {
    return (
        <ul aria-label={label} className="flex flex-col gap-3">
            {rows.map((row) => (
                <li key={row.id}>
                    <DueCard row={row} />
                </li>
            ))}
        </ul>
    );
}

function DueCard({ row }: { row: DueRow }) {
    const { t } = useI18n();
    const format = useFormat();
    const aboutId = useId();

    return (
        <AccountCard>
            <div id={aboutId} className="flex min-w-0 flex-col gap-1">
                <MoneyText taka={row.taka} className="text-h3" />
                <p className="text-body text-text-secondary">
                    {t('payments.dues.since', { date: format.date(row.at) })}
                </p>
                {row.isAtBank ? (
                    <p className="text-body text-text-primary">
                        {t('payments.dues.at_bank')}
                    </p>
                ) : null}
            </div>
            {row.payUrl === null ? null : (
                <Button asChild className={`${wrapButton} self-start`}>
                    <Link href={row.payUrl} aria-describedby={aboutId}>
                        {t('payments.dues.pay', {
                            taka: format.money(row.taka),
                        })}
                    </Link>
                </Button>
            )}
        </AccountCard>
    );
}
