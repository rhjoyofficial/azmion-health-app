// The complaints desk (AD-19) in this frame; the page itself is kit/complaints/desk-list.tsx.
import { ConsoleDesk } from '@/kit/complaints/desk-frame-console';
import { DeskComplaints } from '@/kit/complaints/desk-list';
import type { ComplaintsPage } from '@/types/complaint-pages';

export default function ShiftComplaints(props: ComplaintsPage) {
    return <DeskComplaints Frame={ConsoleDesk} page={props} />;
}
