// AD-34 Coverage areas (plan-WP-09 decisions 22, 23): one level of the tree under its parent,
// switches collected into one coverage save with a reason, names and order edited with the row
// version, delete with a reason, the CSV import. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AreaNodeProp, AreasPageProps } from '@/types/admin-pages';
import AreasIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

function node(over: Partial<AreaNodeProp>): AreaNodeProp {
    return {
        id: 'u1',
        code: '100401',
        level: 'upazila',
        nameBn: 'বরগুনা সদর',
        nameEn: 'Barguna Sadar',
        sort: 1,
        inCoverage: true,
        childCount: 0,
        coveredChildCount: 0,
        version: 'W/"u1"',
        childrenUrl: null,
        updateUrl: '/admin/areas/u1',
        deleteUrl: '/admin/areas/u1',
        historyUrl: '/admin/areas/u1/history',
        ...over,
    };
}

const props: AreasPageProps = {
    nodes: [
        node({}),
        node({
            id: 'u2',
            code: '100402',
            nameBn: 'আমতলী',
            nameEn: 'Amtali',
            inCoverage: false,
            version: 'W/"u2"',
            updateUrl: '/admin/areas/u2',
            deleteUrl: '/admin/areas/u2',
            historyUrl: '/admin/areas/u2/history',
        }),
    ],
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

const words = {
    en: ['Covered', 'Not covered', 'Barguna Sadar', 'Barguna'],
    bn: ['সেবা আছে', 'সেবা নেই', 'বরগুনা সদর', 'বরগুনা'],
} as const;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'coverage areas, %s',
    (_name, look) => {
        it('has the title, the states and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<AreasIndex {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: look.locale === 'en' ? 'Coverage areas' : 'সেবার এলাকা',
                }),
            ).toBeInTheDocument();

            for (const word of words[look.locale]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }

            await expectNoAxeViolations(container);
        });
    },
);

describe('coverage areas', () => {
    it('saves the collected switches in one coverage save with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<AreasIndex {...props} />);

        expect(
            screen.getByRole('button', { name: 'Save coverage' }),
        ).toBeDisabled();
        await user.click(screen.getByRole('switch', { name: 'Amtali' }));
        await user.click(screen.getByRole('switch', { name: 'Barguna Sadar' }));
        await user.click(screen.getByRole('button', { name: 'Save coverage' }));
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox'),
            'Partner lab opened',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Save coverage' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/areas/coverage',
            expect.objectContaining({
                method: 'put',
                data: {
                    changes: [
                        { area_id: 'u2', in_coverage: true, version: 'W/"u2"' },
                        {
                            area_id: 'u1',
                            in_coverage: false,
                            version: 'W/"u1"',
                        },
                    ],
                    reason: 'Partner lab opened',
                },
            }),
        );
    });

    it('edits names and order with the row version and a reason', async () => {
        const user = userEvent.setup();
        renderKit(<AreasIndex {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Edit Barguna Sadar' }),
        );
        const name = screen.getByLabelText(/^Name in English/);
        await user.clear(name);
        await user.type(name, 'Barguna Town');
        await user.type(
            screen.getByLabelText(/^Reason for the change/),
            'Spelling',
        );
        await user.click(screen.getByRole('button', { name: 'Save area' }));

        expect(visit).toHaveBeenCalledWith(
            '/admin/areas/u1',
            expect.objectContaining({
                method: 'patch',
                data: {
                    nameBn: 'বরগুনা সদর',
                    nameEn: 'Barguna Town',
                    sort: 1,
                    version: 'W/"u1"',
                    reason: 'Spelling',
                },
            }),
        );
    });

    it('deletes an area with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<AreasIndex {...props} />);

        await user.click(screen.getByRole('button', { name: 'Delete Amtali' }));
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox'),
            'Added by mistake',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Delete area' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/areas/u2',
            expect.objectContaining({
                method: 'delete',
                data: { reason: 'Added by mistake' },
            }),
        );
    });

    it('checks an import file first, then adds the areas', async () => {
        const user = userEvent.setup();
        renderKit(<AreasIndex {...props} />);
        const file = new File(['code,parent_code'], 'bbs.csv', {
            type: 'text/csv',
        });

        await user.upload(screen.getByLabelText(/^Geocode file/), file);
        await user.click(
            screen.getByRole('button', { name: 'Check the file' }),
        );
        expect(post).toHaveBeenCalledWith(
            '/admin/areas/import',
            { file, apply: false },
            expect.objectContaining({ forceFormData: true }),
        );

        await user.click(
            screen.getByRole('button', { name: 'Add the new areas' }),
        );
        expect(post).toHaveBeenLastCalledWith(
            '/admin/areas/import',
            { file, apply: true },
            expect.objectContaining({ forceFormData: true }),
        );
    });

    it('links back up the tree and to the history', () => {
        renderKit(<AreasIndex {...props} />);

        expect(
            screen.getByRole('link', { name: 'All divisions' }),
        ).toHaveAttribute('href', '/admin/areas');
        expect(
            screen.getAllByRole('link', { name: /History/ })[0],
        ).toHaveAttribute('href', '/admin/areas/u1/history');
    });

    it('shows the empty state', () => {
        renderKit(<AreasIndex {...props} nodes={[]} />);

        expect(screen.getByText('No areas here yet')).toBeInTheDocument();
    });
});
