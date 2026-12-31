// The recording of an own consult for its doctor (plan-WP-16 decision 33).
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { RecordingPage } from '@/kit/call/recording-page';
import { useI18n } from '@/kit/i18n/i18n';
import type { RecordingPage as Page } from '@/types/recording-pages';

export default function DoctorRecording(page: Page) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('recording.title')}
            activeKey="schedule"
        >
            <RecordingPage page={page} />
        </AuthWorkArea>
    );
}
