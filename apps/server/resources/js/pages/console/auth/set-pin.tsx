// Console set-PIN gate (plan-WP-07 decisions 10, 23, R7): a staff or doctor account without a PIN.
import { Head } from '@inertiajs/react';
import { SetPinScreen } from '@/kit/auth/code-step';
import { useI18n } from '@/kit/i18n/i18n';
import type { SetPinPageProps } from '@/types/auth-pages';

export default function ConsoleSetPin(props: SetPinPageProps) {
    const { t } = useI18n();

    return (
        <>
            <Head title={t('auth.set_pin')} />
            <SetPinScreen {...props} />
        </>
    );
}
