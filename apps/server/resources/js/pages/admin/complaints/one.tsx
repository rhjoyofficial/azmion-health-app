// One complaint of the desk (AD-19) in this frame; the page itself is kit/complaints/desk-one.tsx.
import { AdminDesk } from '@/kit/complaints/desk-frame-admin';
import { DeskComplaint } from '@/kit/complaints/desk-one';
import type { ComplaintPage } from '@/types/complaint-pages';

export default function Complaint(props: ComplaintPage) {
    return <DeskComplaint Frame={AdminDesk} page={props} />;
}
