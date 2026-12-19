// Patient second step (plan-WP-07 decisions 10, 21, R1, R6; spec/06 WB-16).
import { Head } from '@inertiajs/react';
import { SecondStepScreen } from '@/kit/auth/code-step';
import { useI18n } from '@/kit/i18n/i18n';
import type { SecondStepPageProps } from '@/types/auth-pages';

export default function PatientSecondStep(props: SecondStepPageProps) {
    const { t } = useI18n();

    return (
        <>
            <Head title={t('auth.second_step.page_title')} />
            <SecondStepScreen {...props} />
        </>
    );
}
