// PermissionMatrix, the matrix letters (WP-09 step 4, brief-S4 F-A3; Figma AD-07): each key shows
// the permission matrix letter of the role as a chip with words (A allow, S scoped, R with a written
// reason, O own record only, N never), and one legend line explains them. A row with no letter
// (letter null) shows no chip. Colour is never the only signal. Both languages, Light and Night,
// axe clean.
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RolePermissionRow } from '@/types/admin-pages';
import { PermissionMatrix } from './permission-matrix';

function row(
    key: string,
    en: string,
    bn: string,
    letter: RolePermissionRow['letter'],
): RolePermissionRow {
    return {
        key,
        label: { en, bn },
        module: 'M01',
        granted: letter !== 'N' && letter !== null,
        touchesHealthData: false,
        protected: false,
        outsideCeiling: false,
        letter,
    };
}

const rows: RolePermissionRow[] = [
    row('k.allow', 'Work the fraud queue', 'প্রতারণার তালিকায় কাজ', 'A'),
    row('k.scoped', 'Manage the duty roster', 'ডিউটি রোস্টার পরিচালনা', 'S'),
    row('k.reason', 'Read the audit log', 'অডিট লগ পড়া', 'R'),
    row('k.own', 'See who opened my record', 'কে আমার রেকর্ড খুলেছে দেখা', 'O'),
    row('k.never', 'Manage roles', 'দায়িত্ব পরিচালনা', 'N'),
    row('k.none', 'A key with no column', 'কলাম ছাড়া একটি কী', null),
];

const words = {
    en: {
        A: 'Allow',
        S: 'Scoped: only records assigned to them',
        R: 'With a written reason',
        O: 'Own record only',
        N: 'Never',
        legend: 'Permission matrix letters: A allow, S scoped (only records assigned to them), R with a written reason, O own record only, N never.',
    },
    bn: {
        A: 'অনুমতি আছে',
        S: 'সীমিত: শুধু তাদের দায়িত্বের রেকর্ড',
        R: 'লিখিত কারণসহ',
        O: 'শুধু নিজের রেকর্ড',
        N: 'কখনো নয়',
        legend: 'অনুমতির ছকের অক্ষর: A অনুমতি আছে, S সীমিত (শুধু তাদের দায়িত্বের রেকর্ড), R লিখিত কারণসহ, O শুধু নিজের রেকর্ড, N কখনো নয়।',
    },
} as const;

const tone = {
    A: 'success',
    S: 'info',
    R: 'warning',
    O: 'primary',
    N: 'neutral',
} as const;

function itemOf(name: string): HTMLElement {
    const item = screen.getByRole('checkbox', { name }).closest('li');
    expect(item).not.toBeNull();

    return item as HTMLElement;
}

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'permission matrix letters, %s',
    (_name, look) => {
        it('shows the letter chip with its words on each key, the legend, and has no axe violation', async () => {
            setAdminPage('/admin/roles/r-ops');
            applyTheme(look.theme);
            const { container } = renderKit(
                <PermissionMatrix
                    label="Operations staff"
                    permissions={rows}
                    checked={new Set(['k.allow', 'k.scoped', 'k.reason'])}
                    onChange={() => undefined}
                />,
                { locale: look.locale },
            );
            const text = words[look.locale];

            expect(screen.getByText(text.legend)).toBeInTheDocument();
            for (const letter of ['A', 'S', 'R', 'O', 'N'] as const) {
                const source = rows.find((item) => item.letter === letter)!;
                const item = itemOf(
                    look.locale === 'bn' ? source.label.bn : source.label.en,
                );
                const label = within(item).getByText(text[letter]);
                const chip = label.closest('[data-tone]') as HTMLElement | null;
                expect(chip).not.toBeNull();
                expect(chip).toHaveAttribute('data-tone', tone[letter]);
                expect(within(chip!).getByText(letter)).toBeInTheDocument();
            }
            const none = itemOf(
                look.locale === 'bn'
                    ? 'কলাম ছাড়া একটি কী'
                    : 'A key with no column',
            );
            for (const letter of ['A', 'S', 'R', 'O', 'N'] as const) {
                expect(within(none).queryByText(text[letter])).toBeNull();
            }

            await expectNoAxeViolations(container);
        });
    },
);

describe('permission matrix letters', () => {
    it('keeps the tick names as the permission labels (the chip sits beside the tick)', () => {
        setAdminPage('/admin/roles/r-ops');
        renderKit(
            <PermissionMatrix
                label="Operations staff"
                permissions={rows}
                checked={new Set()}
                onChange={() => undefined}
            />,
        );

        expect(
            screen.getByRole('checkbox', { name: 'Work the fraud queue' }),
        ).toBeInTheDocument();
        expect(screen.getAllByRole('checkbox')).toHaveLength(rows.length);
    });

    it('shows no legend when no key has a letter', () => {
        setAdminPage('/admin/roles/r-custom');
        renderKit(
            <PermissionMatrix
                label="Custom role"
                permissions={[rows[5]!]}
                checked={new Set()}
                onChange={() => undefined}
            />,
        );

        expect(screen.queryByText(words.en.legend)).toBeNull();
    });
});
