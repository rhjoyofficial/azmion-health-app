// The patient's own page, for a health worker beside them: every address in it is of the open session (plan-WP-24, HelpPages).
import { BesidePatient } from '@/kit/auth/beside-patient';
import Wait from '@/pages/patient/payments/wait';
import type { WaitPage } from '@/types/payment-pages';

export default function BesideWait(page: WaitPage) {
    return (
        <BesidePatient>
            <Wait {...page} />
        </BesidePatient>
    );
}
