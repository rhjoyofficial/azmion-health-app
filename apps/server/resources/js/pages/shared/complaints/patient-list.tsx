// The page of complaints in the frame of this website; the page itself is kit/complaints/own-list.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { OwnComplaintList } from '@/kit/complaints/own-list';
import { useI18n } from '@/kit/i18n/i18n';
import type { OwnComplaintsPage } from '@/types/complaint-pages';

export default function PatientComplaints(props: OwnComplaintsPage) {
    const { t } = useI18n();
    const title = t('complaints.title');

    return (
        // A complaint belongs to the login, not to the person picked on the home page: no bar with a name.
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="complaints"
            actingFor={null}
        >
            <Head title={title} />
            <OwnComplaintList page={props} />
        </AuthWorkArea>
    );
}
