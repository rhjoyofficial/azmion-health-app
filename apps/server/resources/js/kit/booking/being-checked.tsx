// Money for a consult that is still looked at (plan-WP-13 decision 15), in place of every way to pay: it may buy the consult yet, so nobody
// is asked for it twice. It says until when that is decided. An open amount that is paid alone has no consult and
// no time, so its page brings `title` and `body` of its own.
import type { ReactNode } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';

export function BeingChecked({
    until,
    title,
    body,
    children,
}: {
    until: string;
    title?: string;
    body?: (time: string) => string;
    children?: ReactNode;
}) {
    const { t, digits } = useI18n();
    const time = formatDateTime(until, { digits });

    return (
        <Alert
            tone="warning"
            announce
            title={title ?? t('booking_steps.checked.title')}
        >
            <div className="flex flex-col items-start gap-3">
                <p>
                    {body?.(time) ?? t('booking_steps.checked.body', { time })}
                </p>
                {children}
            </div>
        </Alert>
    );
}
