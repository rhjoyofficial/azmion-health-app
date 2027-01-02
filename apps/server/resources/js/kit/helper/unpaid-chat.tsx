// What was sent to a doctor on duty and is not paid yet: no doctor sees it. The helper and the page of the case show the same words, the same
// sum and the same way to pay (finding 67).
import { Link } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { wrapButton } from '@/kit/actions/wrap-button';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { OpenFee } from '@/types/helper-pages';

export function UnpaidChat({ fee }: { fee: NonNullable<OpenFee> }) {
    const { t, digits, grouping } = useI18n();
    const taka = formatMoney(fee.taka, { digits, grouping });

    return (
        <Alert tone="warning" title={t('helper_page.answer.unpaid', { taka })}>
            <div className="flex flex-col items-start gap-3">
                <p>{t('helper_page.answer.unpaid_text')}</p>
                {fee.payBy === null ? null : (
                    <p>
                        {t('helper_page.answer.pay_by')}{' '}
                        <DateText value={fee.payBy} mode="datetime" />
                    </p>
                )}
                <Button asChild className={wrapButton}>
                    <Link href={fee.payUrl}>
                        {t('helper_page.answer.pay', { taka })}
                    </Link>
                </Button>
            </div>
        </Alert>
    );
}
