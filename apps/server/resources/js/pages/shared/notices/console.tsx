// The notice centre in the frame of this website; the page itself is kit/notices/notice-centre.tsx.
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { NoticeCentre } from '@/kit/notices/notice-centre';
import type { NoticesPage } from '@/types/notices-pages';

export default function ConsoleNotices(props: NoticesPage) {
    const { t } = useI18n();
    const title = t('notices.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="notices">
            <Head title={title} />
            <NoticeCentre {...props} />
        </AuthWorkArea>
    );
}
