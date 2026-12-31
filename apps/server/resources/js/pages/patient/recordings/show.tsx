// The recording of a consult for the patient's side (plan-WP-16 decisions 30 to 36).
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { RecordingPage } from '@/kit/call/recording-page';
import { useI18n } from '@/kit/i18n/i18n';
import type { RecordingPage as Page } from '@/types/recording-pages';

export default function PatientRecording(page: Page) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('recording.title')}
            activeKey="bookings"
            actingFor={null}
        >
            <RecordingPage page={page} />
        </AuthWorkArea>
    );
}
