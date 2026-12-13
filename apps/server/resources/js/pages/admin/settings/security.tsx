// Admin security page (plan-WP-07, spec/06 the staff security page): two-step, PIN, phone, devices, step-up.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { SecuritySettings } from '@/kit/auth/two-step-panel';
import type { SecuritySettingsProps } from '@/kit/auth/two-step-panel';
import { useI18n } from '@/kit/i18n/i18n';

export default function AdminSecurity(props: SecuritySettingsProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface={props.surface}
            title={t('auth.security.title')}
            activeKey="security"
        >
            <Head title={t('auth.security.title')} />
            <SecuritySettings {...props} />
        </AuthWorkArea>
    );
}
