// The account of a doctor on a finance page.
import { useI18n } from '@/kit/i18n/i18n';
import type { OfficePayoutAccount } from '@/types/payout-pages';

/** The name on it, where it is, and its number: whole when somebody asked for it, else the last four digits. */
export function AccountLines({
    account,
    number = null,
}: {
    account: OfficePayoutAccount | null;
    number?: string | null;
}) {
    const { t } = useI18n();

    if (account === null) {
        return <span>{t('money_office.account.none')}</span>;
    }

    return (
        <span className="flex flex-col wrap-anywhere">
            <span>{account.holder}</span>
            <span>
                {[
                    account.method === 'mfs'
                        ? t(`money_office.account.${account.provider}`)
                        : account.provider,
                    account.branch,
                ]
                    .filter(Boolean)
                    .join(', ')}
            </span>
            <span className="tabular-nums">
                {number ??
                    t('money_office.account.ends_with', {
                        last4: account.last4,
                    })}
            </span>
        </span>
    );
}
