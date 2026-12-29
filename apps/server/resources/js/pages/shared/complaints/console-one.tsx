// The page of complaints in the frame of this website; the page itself is kit/complaints/own-one.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { OwnComplaint } from '@/kit/complaints/own-one';
import type { OwnComplaintPage } from '@/types/complaint-pages';

export default function ConsoleComplaint(props: OwnComplaintPage) {
    const title = props.complaint.number;

    return (
        <AuthWorkArea
            surface="console"
            title={title}
            activeKey="complaints"
        >
            <Head title={title} />
            <OwnComplaint page={props} />
        </AuthWorkArea>
    );
}
