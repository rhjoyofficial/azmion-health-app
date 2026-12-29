// Money for a consult that is still looked at (plan-WP-13 decision 15), in place of every way to pay: it may buy the consult yet, so nobody
// is asked for it twice. It says until when that is decided. An open amount that is paid alone (`isDue`) has no consult and no time.
import type { ReactNode } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';

export function BeingChecked({
    until,
    isDue = false,
    children,
}: {
    until: string;
    isDue?: boolean;
    children?: ReactNode;
}) {
    const { t, digits } = useI18n();
    const words = isDue ? 'payments.pay.checked_due' : 'booking_steps.checked';

    return (
        <Alert tone="warning" announce title={t(`${words}.title`)}>
            <div className="flex flex-col items-start gap-3">
                <p>
                    {t(`${words}.body`, {
                        time: formatDateTime(until, { digits }),
                    })}
                </p>
                {children}
            </div>
        </Alert>
    );
}
