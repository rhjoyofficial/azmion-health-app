// The rule data version page (plan-WP-09 decision 12): the editor in the admin frame, with the
// version in the title, a Back link to the kind's list and the step-up dialog of useAdminRun.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { BASE, draftProps, reviewProps } from '@/kit/rules/test-fixtures';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import RuleSetShow from './show';

beforeEach(() => {
    setAdminPage(`${BASE}/set-3`, { sampleMode: true });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'rule data version page, %s',
    (_name, look) => {
        it('has the version title, Back and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<RuleSetShow {...draftProps()} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name:
                        look.locale === 'en'
                            ? 'Danger signs: version 3'
                            : 'বিপদের লক্ষণ: সংস্করণ 3',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', {
                    name: look.locale === 'en' ? 'Back' : 'ফিরে যান',
                }),
            ).toHaveAttribute('href', BASE);
            expect(
                screen.getAllByText(look.locale === 'en' ? 'Draft' : 'খসড়া')
                    .length,
            ).toBeGreaterThan(0);
            await expectNoAxeViolations(container);
        });
    },
);

describe('rule data version page', () => {
    it('a version in review says so', () => {
        renderKit(<RuleSetShow {...reviewProps()} />);

        expect(screen.getAllByText('In review').length).toBeGreaterThan(0);
        expect(screen.getByText('Second list')).toBeInTheDocument();
    });
});
