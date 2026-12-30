// Money for a consult that is still looked at (plan-WP-13 decision 15), in place of every way to pay: it may buy the consult yet, so nobody
// is asked for it twice. It says until when that is decided.
import type { ReactNode } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';

export function BeingChecked({
    until,
    children,
}: {
    until: string;
    children?: ReactNode;
}) {
    const { t, digits } = useI18n();

    return (
        <Alert tone="warning" announce title={t('booking_steps.checked.title')}>
            <div className="flex flex-col items-start gap-3">
                <p>
                    {t('booking_steps.checked.body', {
                        time: formatDateTime(until, { digits }),
                    })}
                </p>
                {children}
            </div>
        </Alert>
    );
}
