// The compare page (plan-WP-09 decision 21): a version against the version in use, shown before
// submit and before publish. No version in use yet: every entry is new.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { BASE, diffProps } from '@/kit/rules/test-fixtures';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import RuleSetDiff from './diff';

beforeEach(() => {
    setAdminPage(`${BASE}/set-3/diff`);
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'rule data compare page, %s',
    (_name, look) => {
        it('names both versions and has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<RuleSetDiff {...diffProps()} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name:
                        look.locale === 'en'
                            ? 'Compare with the version in use'
                            : 'চালু সংস্করণের সাথে তুলনা করুন',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    look.locale === 'en'
                        ? 'Version 3 against version 1, the version in use.'
                        : 'সংস্করণ 3, চালু সংস্করণ 1-এর সাথে।',
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('rule data compare page', () => {
    it('Back goes to the version', () => {
        renderKit(<RuleSetDiff {...diffProps()} />);

        expect(screen.getByRole('link', { name: 'Back' })).toHaveAttribute(
            'href',
            `${BASE}/set-3`,
        );
    });

    it('no version in use: every entry is new', () => {
        renderKit(
            <RuleSetDiff
                {...diffProps({ against: null, removed: [], changed: [] })}
            />,
        );

        expect(
            screen.getByText(
                'There is no version in use yet, so every entry is new.',
            ),
        ).toBeInTheDocument();
        expect(screen.getByText('Baby is cold')).toBeInTheDocument();
    });
});
