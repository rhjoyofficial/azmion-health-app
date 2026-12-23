// DC-18, the part below one own shift: ask a colleague to take the seat, or give it up.
// Owner: group E2 (plan-WP-11 decision 45). Rendered by console/shifts/index (E1) for each own shift.
import type { OwnShift, ShiftsPageProps } from '@/types/doctors-pages';

export default function SwapRequest(_props: {
    shift: OwnShift;
    colleagues: ShiftsPageProps['colleagues'];
}) {
    return null;
}
