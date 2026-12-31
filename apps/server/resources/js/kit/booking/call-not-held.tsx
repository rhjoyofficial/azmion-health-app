// A call that did not take place (plan-WP-24 decision D24). The server says what the viewer may know: one sentence, or that the doctor tried to
// reach them, with the two ways that are there already when somebody still feels unwell. No advice of our own.
import { Link } from '@inertiajs/react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { DangerLine } from '@/kit/booking/help-now';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallNotHeld } from '@/types/booking-pages';

export function NotHeld({
    call,
    doctorUrl,
}: {
    call: CallNotHeld;
    doctorUrl: string | null;
}) {
    const { t } = useI18n();

    return (
        <>
            <Alert tone="info" title={call.title}>
                {call.body === null ? null : (
                    <div className="flex flex-col items-start gap-3">
                        <p>{call.body}</p>
                        {doctorUrl === null ? null : (
                            <Button asChild className={wrapButton}>
                                <Link href={doctorUrl}>
                                    {t('booking_mine.list.book')}
                                </Link>
                            </Button>
                        )}
                    </div>
                )}
            </Alert>
            {call.emergencyUrl === null ? null : (
                <DangerLine emergencyUrl={call.emergencyUrl} />
            )}
        </>
    );
}
