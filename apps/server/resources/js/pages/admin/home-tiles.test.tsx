// AD-03 role home, the WP-09 part (plan-WP-09 decision 46, Figma AD-03 role variants): a welcome
// with the person's name and the role they work as, and the "Your menu" card that lists the pages
// of the admin menu this person may open (the same filter as the sidebar: any one key is enough),
// in both languages, Light and Night, axe clean. The role picker of WP-07 stays (home.test.tsx).
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AdminHomePageProps } from '@/types/auth-pages';
import AdminHome from './home';

const props: AdminHomePageProps = {
    roles: [
        { code: 'ADM', name: 'Admin' },
        { code: 'ML', name: 'Medical lead' },
    ],
    activeRole: 'ADM',
    actions: { setActiveRole: '/admin/active-role' },
    lateEmergencies: null,
    work: null,
};

const words = {
    en: {
        welcome: 'Welcome, Rafiq Hasan',
        signedIn:
            'Signed in as Admin. Your menu shows only what this role may do.',
        yourMenu: 'Your menu',
        count: '1 item for this role',
        security: 'Security',
        empty: 'No pages are open to this role yet. Ask an admin if you need one.',
    },
    bn: {
        welcome: 'স্বাগতম, Rafiq Hasan',
        signedIn:
            'Admin হিসেবে সাইন ইন করেছেন। আপনার মেনুতে শুধু এই দায়িত্বে যা করা যায় তা-ই দেখা যায়।',
        yourMenu: 'আপনার মেনু',
        count: 'এই দায়িত্বের জন্য 1টি পাতা',
        security: 'নিরাপত্তা',
        empty: 'এই দায়িত্বের জন্য এখনো কোনো পাতা খোলা নেই। দরকার হলে অ্যাডমিনকে বলুন।',
    },
} as const;

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin', {
        permissions: [
            'foundation.menus.read_own',
            'accounts.security.manage_own',
        ],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'admin home tiles, %s',
    (_name, look) => {
        it('welcomes by name, lists the menu pages and has no axe violation', async () => {
            applyTheme(look.theme);
            const w = words[look.locale];
            const { container } = renderKit(<AdminHome {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', { level: 2, name: w.welcome }),
            ).toBeInTheDocument();
            expect(screen.getByText(w.signedIn)).toBeInTheDocument();

            const menu = screen.getByRole('region', { name: w.yourMenu });
            expect(within(menu).getByText(w.count)).toBeInTheDocument();
            // Home itself is not listed; Security is (accounts.security.manage_own).
            expect(
                within(menu).getByRole('link', { name: w.security }),
            ).toHaveAttribute('href', '/admin/settings/security');
            expect(within(menu).getAllByRole('link')).toHaveLength(1);

            await expectNoAxeViolations(container);
        });
    },
);

describe('admin home tiles', () => {
    it('a role with no page of its own says so', () => {
        setAdminPage('/admin', { permissions: ['foundation.menus.read_own'] });
        renderKit(<AdminHome {...props} />);

        const menu = screen.getByRole('region', { name: words.en.yourMenu });
        expect(within(menu).getByText(words.en.empty)).toBeInTheDocument();
        expect(within(menu).queryAllByRole('link')).toHaveLength(0);
    });

    it('names the first role when none is active yet', () => {
        renderKit(<AdminHome {...props} activeRole={null} />);

        expect(
            screen.getByText(
                'Signed in as Admin. Your menu shows only what this role may do.',
            ),
        ).toBeInTheDocument();
    });
});
