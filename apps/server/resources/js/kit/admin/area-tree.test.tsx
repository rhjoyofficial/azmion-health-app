// AreaTree (plan-WP-09 decisions 22, 23): the nodes of one level with Covered / Partly covered /
// Not covered worked out from the children, a switch per node that the page collects, and a
// link down to the children. Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { AreaTree, coverageOf } from '@/kit/admin/area-tree';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AreaNodeProp } from '@/types/admin-pages';

function node(over: Partial<AreaNodeProp>): AreaNodeProp {
    return {
        id: 'a1',
        code: '10',
        level: 'district',
        nameBn: 'বরগুনা',
        nameEn: 'Barguna',
        sort: 1,
        inCoverage: true,
        childCount: 6,
        coveredChildCount: 6,
        version: 'W/"a1"',
        childrenUrl: '/admin/areas/a1/children',
        updateUrl: '/admin/areas/a1',
        deleteUrl: '/admin/areas/a1',
        historyUrl: '/admin/areas/a1/history',
        ...over,
    };
}

const nodes = [
    node({}),
    node({
        id: 'a2',
        code: '11',
        nameBn: 'পটুয়াখালী',
        nameEn: 'Patuakhali',
        coveredChildCount: 2,
        childrenUrl: '/admin/areas/a2/children',
    }),
    node({
        id: 'a3',
        code: '12',
        nameBn: 'ভোলা',
        nameEn: 'Bhola',
        inCoverage: false,
        coveredChildCount: 0,
        childrenUrl: '/admin/areas/a3/children',
    }),
];

describe('coverageOf', () => {
    it('works the state out from the children, and from the flag on an upazila', () => {
        expect(coverageOf(nodes[0]!)).toBe('covered');
        expect(coverageOf(nodes[1]!)).toBe('partly');
        expect(coverageOf(nodes[2]!)).toBe('none');
        expect(
            coverageOf(
                node({ level: 'upazila', childCount: 0, coveredChildCount: 0 }),
            ),
        ).toBe('covered');
        expect(
            coverageOf(
                node({
                    level: 'upazila',
                    inCoverage: false,
                    childCount: 0,
                    coveredChildCount: 0,
                }),
            ),
        ).toBe('none');
    });
});

const words = {
    en: ['Covered', 'Partly covered', 'Not covered', 'Barguna'],
    bn: ['সেবা আছে', 'আংশিক সেবা', 'সেবা নেই', 'বরগুনা'],
} as const;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'area tree, %s',
    (_name, look) => {
        it('shows the states in the language and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <AreaTree
                    nodes={nodes}
                    pending={{}}
                    onToggle={() => undefined}
                />,
                { locale: look.locale },
            );

            for (const word of words[look.locale]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }

            await expectNoAxeViolations(container);
        });
    },
);

describe('area tree', () => {
    it('links down to the children and reports a switch', async () => {
        const onToggle = vi.fn();
        const user = userEvent.setup();
        renderKit(<AreaTree nodes={nodes} pending={{}} onToggle={onToggle} />);

        expect(
            screen.getByRole('link', { name: 'Open Barguna' }),
        ).toHaveAttribute('href', '/admin/areas/a1/children');

        await user.click(screen.getByRole('switch', { name: 'Bhola' }));

        expect(onToggle).toHaveBeenCalledWith(nodes[2], true);
    });

    it('shows a pending change on the switch', () => {
        renderKit(
            <AreaTree
                nodes={nodes}
                pending={{ a1: false }}
                onToggle={() => undefined}
            />,
        );

        expect(
            screen.getByRole('switch', { name: 'Barguna' }),
        ).not.toBeChecked();
        expect(screen.getByText('Not saved yet')).toBeInTheDocument();
    });
});
