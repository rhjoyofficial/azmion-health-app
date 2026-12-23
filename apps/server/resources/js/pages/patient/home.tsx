// Patient home placeholder until WP-08 / WP-10 (plan-WP-07): the signed-in frame and a state block that says
// what comes in a later release.
// WP-08 adds the person picker (PA-17, WB-17, plan-WP-08 decisions 2 and 50): whose records the
// pages show, with "Consent needed for {name}" for a dependant whose consent is due. It comes
// from the `picker` prop; without it the page is as it was.
import { Head } from '@inertiajs/react';
import { Construction } from 'lucide-react';
import { PersonPicker } from '@/kit/accounts/person-picker';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { PatientHomePageProps } from '@/types/auth-pages';

export default function PatientHome({
    comingIn,
    picker,
}: PatientHomePageProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('auth.home.title')}
            activeKey="home"
        >
            <Head title={t('auth.home.title')} />
            {picker && picker.people.length > 0 ? (
                <div className="mb-6 flex min-w-0 flex-col gap-2">
                    <p className="text-label text-text-secondary">
                        {t('accounts.home.picker_label')}
                    </p>
                    <PersonPicker
                        people={picker.people}
                        currentId={picker.currentId}
                        addHref={picker.addUrl}
                    />
                </div>
            ) : null}
            <StateBlock
                kind="empty"
                icon={Construction}
                title={t('auth.home.signed_in')}
                message={comingIn}
            />
        </AuthWorkArea>
    );
}
