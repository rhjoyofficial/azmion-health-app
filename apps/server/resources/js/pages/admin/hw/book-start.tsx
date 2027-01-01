// The patient's own page, for a health worker beside them: every address in it is of the open session (plan-WP-24, HelpPages).
import { BesidePatient } from '@/kit/auth/beside-patient';
import BookingStart from '@/pages/patient/booking/start';
import type { BookingStartPage } from '@/types/booking-pages';

export default function BesideBookingStart(page: BookingStartPage) {
    return (
        <BesidePatient>
            <BookingStart {...page} />
        </BesidePatient>
    );
}
