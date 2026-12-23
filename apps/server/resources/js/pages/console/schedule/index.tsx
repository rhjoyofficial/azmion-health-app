// DC-17, the doctor's weekly schedule and days off (plan-WP-11 decisions 32 and 35, FL-24 steps 1 and 2). Owner: group D.
import { Head, Link } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { ScheduleEditor } from '@/kit/schedule/schedule-editor';
import type { SchedulePageProps } from '@/types/doctors-pages';

export default function Schedule({
    consentDueUrl,
    plan,
    actions,
}: SchedulePageProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('schedule.title')}
            // The menu of the console and its item for this page are the lead's.
            activeKey="home"
        >
            <Head title={t('schedule.title')} />
            <div className="mx-auto flex w-full max-w-[1200px] flex-col gap-6">
                {consentDueUrl === null ? null : (
                    <Alert tone="warning" title={t('schedule.consent.title')}>
                        <Link
                            href={consentDueUrl}
                            className="text-text-link underline"
                        >
                            {t('schedule.consent.open')}
                        </Link>
                    </Alert>
                )}
                <ScheduleEditor plan={plan} actions={actions} />
            </div>
        </AuthWorkArea>
    );
}
