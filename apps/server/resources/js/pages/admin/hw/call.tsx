// The patient's own page, for a health worker beside them: every address in it is of the open session (plan-WP-24, HelpPages).
import { BesidePatient } from '@/kit/auth/beside-patient';
import PatientCall from '@/pages/patient/calls/call';
import type { CallPage } from '@/types/calls-pages';

export default function BesideCall(page: CallPage) {
    return (
        <BesidePatient>
            <PatientCall {...page} />
        </BesidePatient>
    );
}
