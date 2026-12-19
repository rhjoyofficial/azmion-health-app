// VersionDiff (plan-WP-09 decision 21): added, removed and changed entries against the version in
// use, column names from the kind's words; the same entries say "No differences".
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { diffProps } from './test-fixtures';
import { VersionDiff } from './version-diff';

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'version diff, %s',
    (_name, look) => {
        it('has the three parts and no axe violation', async () => {
            applyTheme(look.theme);
            const props = diffProps();
            const { container } = renderKit(
                <VersionDiff
                    kind={props.kind}
                    added={props.added}
                    removed={props.removed}
                    changed={props.changed}
                />,
                { locale: look.locale },
            );

            expect(screen.getAllByRole('heading', { level: 2 })).toHaveLength(
                3,
            );
            expect(
                screen.getByText(
                    look.locale === 'en' ? 'Old value' : 'আগের মান',
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByText(look.locale === 'en' ? 'New value' : 'নতুন মান'),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('version diff', () => {
    it('shows each entry and each changed field', () => {
        const props = diffProps();
        renderKit(
            <VersionDiff
                kind={props.kind}
                added={props.added}
                removed={props.removed}
                changed={props.changed}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Added (1)' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('heading', { name: 'Removed (1)' }),
        ).toBeInTheDocument();
        expect(screen.getByText('Baby is cold')).toBeInTheDocument();
        expect(screen.getByText('An old sign')).toBeInTheDocument();
        const changed = screen
            .getByRole('heading', { name: 'Changed (1)' })
            .closest('section') as HTMLElement;
        expect(within(changed).getByText('chest_pain')).toBeInTheDocument();
        expect(within(changed).getByText('Chest pain')).toBeInTheDocument();
        expect(
            within(changed).getByText('Chest pain with sweating'),
        ).toBeInTheDocument();
        // The column word of the kind (group C's admin_rules.column.*).
        expect(
            within(changed).getByText('Label (English)'),
        ).toBeInTheDocument();
    });

    it('no difference: says so', () => {
        renderKit(
            <VersionDiff
                kind="helplines"
                added={[]}
                removed={[]}
                changed={[]}
            />,
        );

        expect(screen.getByText('No differences')).toBeInTheDocument();
    });
});
