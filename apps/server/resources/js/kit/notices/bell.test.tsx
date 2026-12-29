// The bell of a signed-in page takes its number from the shared props and asks for nothing (plan-WP-15 decision 16).
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { NoticesBell } from './bell';

const OWN = 'support.notifications.read_own';
const bell = (unreadNotices?: number, permissions = [OWN]) =>
    setPageProps({
        auth: { user: { id: 'u1' }, permissions },
        ...(unreadNotices === undefined ? {} : { unreadNotices }),
    });

it.each([
    [undefined, 'Notifications'],
    [3, 'Notifications, 3 unread'],
    [100, 'Notifications, more than 99 unread'],
])('with %s in the shared props it says "%s"', (count, name) => {
    bell(count);
    renderKit(<NoticesBell href="/app/notices" />);

    expect(screen.getByRole('link', { name })).toHaveAttribute(
        'href',
        '/app/notices',
    );
});

it('is not there for a login without the right to notices', () => {
    bell(3, []);
    renderKit(<NoticesBell href="/admin/notices" />);

    expect(screen.queryByRole('link')).toBeNull();
});
