// The page of complaints in the frame of this website; the page itself is kit/complaints/own-one.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { OwnComplaint } from '@/kit/complaints/own-one';
import type { OwnComplaintPage } from '@/types/complaint-pages';

export default function PatientComplaint(props: OwnComplaintPage) {
    const title = props.complaint.number;

    return (
        // A complaint belongs to the login, not to the person picked on the home page: no bar with a name.
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="complaints"
            actingFor={null}
        >
            <Head title={title} />
            <OwnComplaint page={props} />
        </AuthWorkArea>
    );
}
