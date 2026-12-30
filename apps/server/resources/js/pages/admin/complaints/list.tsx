// The complaints desk (AD-19) in this frame; the page itself is kit/complaints/desk-list.tsx.
import { AdminDesk } from '@/kit/complaints/desk-frame-admin';
import { DeskComplaints } from '@/kit/complaints/desk-list';
import type { ComplaintsPage } from '@/types/complaint-pages';

export default function Complaints(props: ComplaintsPage) {
    return <DeskComplaints Frame={AdminDesk} page={props} />;
}
