// The patient's own page, for a health worker beside them: every address in it is of the open session (plan-WP-24, HelpPages).
import { BesidePatient } from '@/kit/auth/beside-patient';
import BookingDoctors from '@/pages/patient/booking/doctors';
import type { BookingDoctorsPage } from '@/types/booking-pages';

export default function BesideBookingDoctors(page: BookingDoctorsPage) {
    return (
        <BesidePatient>
            <BookingDoctors {...page} />
        </BesidePatient>
    );
}
