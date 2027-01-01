// The patient's own page, for a health worker beside them: every address in it is of the open session (plan-WP-24, HelpPages).
import { BesidePatient } from '@/kit/auth/beside-patient';
import BookingEmergency from '@/pages/patient/booking/emergency';
import type { BookingEmergencyPage } from '@/types/booking-pages';

export default function BesideBookingEmergency(page: BookingEmergencyPage) {
    return (
        <BesidePatient>
            <BookingEmergency {...page} />
        </BesidePatient>
    );
}
