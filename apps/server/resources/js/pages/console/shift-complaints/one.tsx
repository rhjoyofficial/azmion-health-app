// One complaint of the desk (AD-19) in this frame; the page itself is kit/complaints/desk-one.tsx.
import { DeskComplaint } from '@/kit/complaints/desk-one';
import type { ComplaintPage } from '@/types/complaint-pages';

export default function ShiftComplaint(props: ComplaintPage) {
    return <DeskComplaint frame="console" page={props} />;
}
