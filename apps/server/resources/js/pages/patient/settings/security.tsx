// Patient security page (plan-WP-07, spec/06 WB-27 security tab): two-step, PIN, phone, devices, step-up.
import { Head } from '@inertiajs/react';
import { NumberMoveCard } from '@/kit/accounts/number-move-card';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { SecuritySettings } from '@/kit/auth/two-step-panel';
import type { SecuritySettingsProps } from '@/kit/auth/two-step-panel';
import { useI18n } from '@/kit/i18n/i18n';

export default function PatientSecurity(props: SecuritySettingsProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface={props.surface}
            title={t('auth.security.title')}
            activeKey="security"
        >
            <Head title={t('auth.security.title')} />
            <div className="mx-auto mb-6 flex w-full max-w-3xl flex-col gap-6 empty:hidden">
                <NumberMoveCard move={props.numberMove ?? null} />
            </div>
            <SecuritySettings {...props} />
        </AuthWorkArea>
    );
}
