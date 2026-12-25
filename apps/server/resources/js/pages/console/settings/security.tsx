// Console security page (plan-WP-07, spec/06 DC-30): two-step, PIN, phone, devices, step-up,
// and the person's own display choices (plan-WP-08 decision 10, the preferences part of DC-30).
import { Head } from '@inertiajs/react';
import { StaffPreferences } from '@/kit/accounts/staff-preferences';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { SecuritySettings } from '@/kit/auth/two-step-panel';
import type { SecuritySettingsProps } from '@/kit/auth/two-step-panel';
import { useI18n } from '@/kit/i18n/i18n';
import { save as savePreferences } from '@/routes/console/account/preferences';

export default function ConsoleSecurity(props: SecuritySettingsProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface={props.surface}
            title={t('auth.security.title')}
            activeKey="security"
        >
            <Head title={t('auth.security.title')} />
            <SecuritySettings {...props} />
            {/* An applicant has the devices and the PIN here; the route of these choices refuses them. */}
            {props.actions.disableTwoStep === null ? null : (
                <StaffPreferences
                    saveUrl={savePreferences.url()}
                    className="mt-6"
                />
            )}
        </AuthWorkArea>
    );
}
