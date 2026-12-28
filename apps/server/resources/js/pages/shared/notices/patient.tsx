// The notice centre in the frame of this website; the page itself is kit/notices/notice-centre.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { NoticeCentre } from '@/kit/notices/notice-centre';
import type { NoticesPage } from '@/types/notices-pages';

export default function PatientNotices(props: NoticesPage) {
    const { t } = useI18n();
    const title = t('notices.title');

    return (
        // The notices are of the login, not of the person picked on the home page: no bar with a name.
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="notices"
            actingFor={null}
        >
            <Head title={title} />
            <NoticeCentre {...props} />
        </AuthWorkArea>
    );
}
