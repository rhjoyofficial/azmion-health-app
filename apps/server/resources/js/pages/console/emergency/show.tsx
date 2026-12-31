// The record behind an open emergency access (plan-WP-19 decision 22): only for reading, no download and no print. The clock is a
// deadline and no counter: a page that slept knows at once that the time is over, and the record leaves it.
import { Head, Link } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useHeldSeconds } from '@/kit/booking/held-seconds';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { HistoryPart } from '@/pages/console/work/parts/history';
import type { EmergencyShowPage } from '@/types/work-pages';

export default function EmergencyRecord({
    serverNow,
    expiresAt,
    historyUrl,
}: EmergencyShowPage) {
    const { t } = useI18n();
    const left = useHeldSeconds(expiresAt, serverNow);
    const title = t('work_emergency.record');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="duty">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
                {left <= 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('work_emergency.over')}
                        message={t('work_emergency.over_hint')}
                        action={
                            <Link
                                href="/console/duty"
                                className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                            >
                                {t('work_emergency.back')}
                            </Link>
                        }
                    />
                ) : (
                    <>
                        <Alert
                            tone="warning"
                            title={t('work_emergency.closes_in', {
                                minutes: Math.ceil(left / 60),
                            })}
                        >
                            {t('work_emergency.every_look')}
                        </Alert>
                        <HistoryPart url={historyUrl} />
                    </>
                )}
            </div>
        </AuthWorkArea>
    );
}
