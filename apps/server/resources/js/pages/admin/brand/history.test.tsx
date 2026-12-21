// AD-38 brand version history (plan-WP-09 decision 56): the page part with its rows, a Back link
// and "Use these values again". Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { BrandHistoryPageProps } from '@/types/admin-pages';
import BrandHistoryPage from './history';

const props: BrandHistoryPageProps = {
    history: pageOf([
        {
            id: 'h1',
            key: 'brand.support_phone',
            oldValue: '01334000000',
            newValue: '01334000001',
            oldLogoUrl: null,
            newLogoUrl: null,
            reason: 'New support line',
            changedBy: 'Rafiq Hasan',
            changedAt: '2026-12-13T10:00:00+06:00',
            brandVersion: 8,
        },
    ]),
    actions: { back: '/admin/brand', useAgain: '/admin/brand?use=8' },
};

beforeEach(() => {
    setAdminPage('/admin/brand/history', { permissions: ['admin.brand.set'] });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'brand history page, %s',
    (_name, look) => {
        it('has the title and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<BrandHistoryPage {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name:
                        look.locale === 'en'
                            ? 'Brand history'
                            : 'ব্র্যান্ডের ইতিহাস',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('brand history page', () => {
    it('links back and to use the values again', () => {
        renderKit(<BrandHistoryPage {...props} />);

        expect(screen.getByRole('link', { name: 'Back' })).toHaveAttribute(
            'href',
            '/admin/brand',
        );
        expect(
            screen.getByRole('link', { name: 'Use these values again' }),
        ).toHaveAttribute('href', '/admin/brand?use=8');
        expect(screen.getAllByText('New support line').length).toBeGreaterThan(
            0,
        );
    });
});
