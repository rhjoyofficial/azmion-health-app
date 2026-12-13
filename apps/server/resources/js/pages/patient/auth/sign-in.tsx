// Patient sign-in (plan-WP-07, spec/06 WB-14): the shared sign-in screen of kit/auth.
import { Head } from '@inertiajs/react';
import { SignInScreen } from '@/kit/auth/code-step';
import { useI18n } from '@/kit/i18n/i18n';
import type { SignInPageProps } from '@/types/auth-pages';

export default function PatientSignIn(props: SignInPageProps) {
    const { t } = useI18n();

    return (
        <>
            <Head title={t('auth.sign_in')} />
            <SignInScreen {...props} />
        </>
    );
}
