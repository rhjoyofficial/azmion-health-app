// The number on the bell (plan-WP-15 decision 16): the server counts to a hundred, so past 99 the bell says "99+", and a screen
// reader hears it in words.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { NotificationsButton } from './top-bars';

it.each([
    [0, 'Notifications', '', 'নোটিফিকেশন', ''],
    [1, 'Notifications, 1 unread', '1', 'নোটিফিকেশন, পড়া হয়নি: ১', '১'],
    [99, 'Notifications, 99 unread', '99', 'নোটিফিকেশন, পড়া হয়নি: ৯৯', '৯৯'],
    [
        100,
        'Notifications, more than 99 unread',
        '99+',
        'নোটিফিকেশন, পড়া হয়নি: ৯৯ এর বেশি',
        '৯৯+',
    ],
])(
    'with %i unread, in English and Bangla',
    (count, says, shows, bn, digits) => {
        const english = renderKit(
            <NotificationsButton href="/app/notices" count={count} />,
        );
        expect(screen.getByRole('link', { name: says }).textContent).toBe(
            shows,
        );
        english.unmount();

        // The digits of a number that stands alone come with the preferences of the page.
        setPageProps({
            prefs: {
                locale: 'bn',
                locales: ['bn', 'en'],
                digits: 'bangla',
                number_grouping: 'lakh',
                large_text: false,
                low_data: false,
                theme: 'light',
            },
        });
        renderKit(<NotificationsButton href="/app/notices" count={count} />, {
            locale: 'bn',
            digits: 'bangla',
        });
        const link = screen.getByRole('link');
        // The number is a word of its own, as it stands on the bell (WCAG 2.5.3, label in name).
        expect(link.getAttribute('aria-label')).toBe(bn.normalize('NFC'));
        expect(link.textContent).toBe(digits);
    },
);
