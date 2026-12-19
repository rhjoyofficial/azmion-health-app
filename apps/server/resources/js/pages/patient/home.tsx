// Patient home placeholder until WP-08 / WP-10 (plan-WP-07): the signed-in frame and a state block that says
// what comes in a later release.
import { Head } from '@inertiajs/react';
import { Construction } from 'lucide-react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { PatientHomePageProps } from '@/types/auth-pages';

export default function PatientHome({ comingIn }: PatientHomePageProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('auth.home.title')}
            activeKey="home"
        >
            <Head title={t('auth.home.title')} />
            <StateBlock
                kind="empty"
                icon={Construction}
                title={t('auth.home.signed_in')}
                message={comingIn}
            />
        </AuthWorkArea>
    );
}
