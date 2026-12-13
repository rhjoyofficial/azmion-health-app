// Console home placeholder until WP-19 (plan-WP-07): the signed-in frame and a state block that says
// what comes in a later release.
import { Head } from '@inertiajs/react';
import { Construction } from 'lucide-react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { ConsoleHomePageProps } from '@/types/auth-pages';

export default function ConsoleHome({ comingIn }: ConsoleHomePageProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('auth.home.title')}
            activeKey="home"
        >
            <Head title={t('auth.home.title')} />
            <StateBlock
                kind="empty"
                icon={Construction}
                title={t('auth.home.signed_in')}
                message={comingIn}
            />
        </AuthWorkArea>
    );
}
