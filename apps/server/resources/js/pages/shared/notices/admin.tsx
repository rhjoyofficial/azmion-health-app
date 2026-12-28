// The notice centre in the frame of the admin panel; the page itself is kit/notices/notice-centre.tsx.
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { NoticeCentre } from '@/kit/notices/notice-centre';
import type { NoticesPage } from '@/types/notices-pages';

export default function AdminNotices(props: NoticesPage) {
    const { t } = useI18n();

    return (
        <AdminPage title={t('notices.title')} activeKey={null}>
            <NoticeCentre {...props} />
        </AdminPage>
    );
}
