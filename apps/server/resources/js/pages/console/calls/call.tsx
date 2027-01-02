// The call of the doctor on a page of its own (plan-WP-16). The workspace of the consult has the same call beside the notes and the
// prescription (pages/console/work); this page stays for whoever has only the call open.
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DoctorCallPart } from '@/kit/call/doctor-part';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallPage } from '@/types/calls-pages';

export default function DoctorCall(page: CallPage) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('call.title')}
            activeKey="schedule"
        >
            <DoctorCallPart page={page} />
        </AuthWorkArea>
    );
}
