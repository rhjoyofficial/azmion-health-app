// AD-34 Coverage areas, the "All divisions" link (WP-09 step 4, brief-S4 F-C3): the link to the
// top of the tree comes from the Wayfinder route of the list (`index` of @/routes/admin/areas),
// never a hard-coded path, so a moved route moves the link with it.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { AreasPageProps } from '@/types/admin-pages';
import AreasIndex from './index';

vi.mock('@/routes/admin/areas', async (importOriginal) => {
    const original =
        await importOriginal<typeof import('@/routes/admin/areas')>();
    const url = () => '/admin/areas?from=wayfinder';
    const index = Object.assign(
        () => ({ url: url(), method: 'get' as const }),
        { url, definition: original.index.definition },
    );

    return { ...original, index, default: { ...original.default, index } };
});

const props: AreasPageProps = {
    nodes: [],
    parent: { id: 'd1', nameBn: 'বরগুনা', nameEn: 'Barguna', level: 'district' },
    actions: {
        coverage: '/admin/areas/coverage',
        import: '/admin/areas/import',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/areas/d1/children', {
        permissions: ['admin.areas.manage'],
    });
});

describe('coverage areas, all divisions link', () => {
    it('takes the address of the top of the tree from the Wayfinder route', () => {
        renderKit(<AreasIndex {...props} />);

        expect(
            screen.getByRole('link', { name: 'All divisions' }),
        ).toHaveAttribute('href', '/admin/areas?from=wayfinder');
    });

    it('says it in Bangla too', () => {
        renderKit(<AreasIndex {...props} />, { locale: 'bn' });

        expect(screen.getByRole('link', { name: 'সব বিভাগ' })).toHaveAttribute(
            'href',
            '/admin/areas?from=wayfinder',
        );
    });
});
