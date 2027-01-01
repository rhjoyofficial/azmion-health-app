// The patient's own page, for a health worker beside them: every address in it is of the open session (plan-WP-24, HelpPages).
import { BesidePatient } from '@/kit/auth/beside-patient';
import BookingTimes from '@/pages/patient/booking/times';
import type { BookingTimesPage } from '@/types/booking-pages';

export default function BesideBookingTimes(page: BookingTimesPage) {
    return (
        <BesidePatient>
            <BookingTimes {...page} />
        </BesidePatient>
    );
}
