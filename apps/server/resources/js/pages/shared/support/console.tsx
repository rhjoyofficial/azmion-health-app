// The support page in the frame of this website; the page itself is kit/support/support-page.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { SupportDesk } from '@/kit/support/support-page';
import type { SupportPage } from '@/types/support-pages';

export default function ConsoleSupport(props: SupportPage) {
    const { t } = useI18n();
    const title = t('support.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="support">
            <Head title={title} />
            <SupportDesk page={props} vaultHref={null} />
        </AuthWorkArea>
    );
}
