// The three frames of the notice centre: axe clean in four looks, one h1, and no name in the title of the browser tab.
import { screen } from '@testing-library/react';
import type { ComponentType } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { centre, notice } from '@/kit/notices/samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import {
    currentTestPage,
    expectNoAxeViolations,
    setPageProps,
} from '@/kit/test/setup';
import type { NoticesPage } from '@/types/notices-pages';
import AdminNotices from './admin';
import ConsoleNotices from './console';
import PatientNotices from './patient';

const heads = vi.hoisted(() => [] as (string | undefined)[]);

vi.mock('@/lib/echo', () => ({ useEcho: () => undefined }));
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: ({ title }: { title?: string }) => {
        heads.push(title);

        return null;
    },
    usePage: () => currentTestPage(),
    router: { reload: vi.fn(), on: vi.fn(() => () => undefined) },
}));

const frames: [string, ComponentType<NoticesPage>][] = [
    ['app', PatientNotices],
    ['console', ConsoleNotices],
    ['admin', AdminNotices],
];

describe.each(frames)('the notice centre in %s', (surface, Page) => {
    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'is axe clean, %s',
        async (_name, { locale, theme }) => {
            applyTheme(theme);
            heads.length = 0;
            setPageProps(
                {
                    auth: {
                        user: { id: 'u1', name: 'Rahima Begum' },
                        permissions: ['support.notifications.read_own'],
                    },
                    unreadNotices: 1,
                },
                `/${surface}/notices`,
            );
            const { container } = renderKit(
                <Page
                    {...centre([
                        notice(9, { title: 'Dr Selina Parvin', href: '/x' }),
                        notice(8, { body: null, isRead: true }),
                    ])}
                />,
                { locale },
            );

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: w(locale, 'notices.title'),
                }),
            ).toBeInTheDocument();
            expect(heads).toContain(w(locale, 'notices.title'));
            expect(heads.join(' ')).not.toContain('Selina');
            expect(
                container.querySelectorAll(`a[href="/${surface}/notices"]`),
            ).toHaveLength(1);
            await expectNoAxeViolations(container);
        },
    );
});
