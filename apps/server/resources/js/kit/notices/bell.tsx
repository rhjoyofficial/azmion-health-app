// The bell of every signed-in page (plan-WP-15 decision 16). Its number comes with each page (shared prop `unreadNotices`); no page
// asks for it by itself, and no page but the notice centre listens.
import { usePage } from '@inertiajs/react';
import { NotificationsButton } from '@/kit/navigation/top-bars';

export type NoticesHref =
    | '/app/notices'
    | '/console/notices'
    | '/admin/notices';

const NOTICES = { permission: 'support.notifications.read_own' };

export function NoticesBell({ href }: { href: NoticesHref }) {
    const { auth, unreadNotices } = usePage().props;

    return auth?.permissions?.includes(NOTICES.permission) ? (
        <NotificationsButton href={href} count={unreadNotices} />
    ) : null;
}
