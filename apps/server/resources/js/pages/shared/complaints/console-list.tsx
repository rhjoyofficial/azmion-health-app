// The page of complaints in the frame of this website; the page itself is kit/complaints/own-list.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { OwnComplaintList } from '@/kit/complaints/own-list';
import { useI18n } from '@/kit/i18n/i18n';
import type { OwnComplaintsPage } from '@/types/complaint-pages';

export default function ConsoleComplaints(props: OwnComplaintsPage) {
    const { t } = useI18n();
    const title = t('complaints.title');

    return (
        <AuthWorkArea
            surface="console"
            title={title}
            activeKey="complaints"
        >
            <Head title={title} />
            <OwnComplaintList page={props} />
        </AuthWorkArea>
    );
}
