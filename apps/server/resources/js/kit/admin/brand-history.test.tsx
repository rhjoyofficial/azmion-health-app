// BrandHistory (plan-WP-09 decision 56): who, when, which key, old and new value (a logo as its
// picture), reason and the brand version each row made. Both languages, Light and Night, axe.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { BrandHistory } from '@/kit/admin/brand-history';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { BrandHistoryRow } from '@/types/admin-pages';

const rows: BrandHistoryRow[] = [
    {
        id: 'h1',
        key: 'brand.name_en',
        oldValue: 'BioHealth',
        newValue: 'Dorodi',
        oldLogoUrl: null,
        newLogoUrl: null,
        reason: 'Rename agreed with the owner',
        changedBy: 'Rafiq Hasan',
        changedAt: '2026-12-13T10:00:00+06:00',
        brandVersion: 7,
    },
    {
        id: 'h2',
        key: 'brand.logo_file',
        oldValue: null,
        newValue: 'f2',
        oldLogoUrl: null,
        newLogoUrl: '/brand/logo/f2',
        reason: 'New logo',
        changedBy: 'Rafiq Hasan',
        changedAt: '2026-12-12T09:00:00+06:00',
        brandVersion: 6,
    },
];

beforeEach(() => {
    setAdminPage('/admin/brand/history');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'brand history, %s',
    (_name, look) => {
        it('lists the rows with no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <BrandHistory history={pageOf(rows)} />,
                { locale: look.locale },
            );

            expect(screen.getAllByText('Dorodi').length).toBeGreaterThan(0);
            expect(
                screen.getAllByText('Rename agreed with the owner').length,
            ).toBeGreaterThan(0);
            await expectNoAxeViolations(container);
        });
    },
);

describe('brand history', () => {
    it('shows a logo row as its picture and the brand version', () => {
        renderKit(<BrandHistory history={pageOf(rows)} />);

        expect(
            screen.getAllByRole('img', { name: 'New logo picture' })[0],
        ).toHaveAttribute('src', '/brand/logo/f2');
        expect(screen.getAllByText('Brand version 7').length).toBeGreaterThan(
            0,
        );
        expect(screen.getAllByText('13/12/2026').length).toBeGreaterThan(0);
    });

    it('says when nothing changed yet', () => {
        renderKit(<BrandHistory history={pageOf([])} />);

        expect(
            screen.getByText('The brand has not been changed yet.'),
        ).toBeInTheDocument();
    });
});
