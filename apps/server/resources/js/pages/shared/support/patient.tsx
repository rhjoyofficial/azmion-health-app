// The support page in the frame of this website; the page itself is kit/support/support-page.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { SupportDesk } from '@/kit/support/support-page';
import type { SupportPage } from '@/types/support-pages';

export default function PatientSupport(props: SupportPage) {
    const { t } = useI18n();
    const title = t('support.title');

    return (
        // A conversation belongs to the login, not to the person picked on the home page: no bar with a name.
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="support"
            actingFor={null}
        >
            <Head title={title} />
            <SupportDesk page={props} vaultHref="/app/vault" />
        </AuthWorkArea>
    );
}
