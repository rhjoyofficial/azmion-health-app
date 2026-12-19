// ImportErrors (plan-WP-09 decision 20, AD-25 "import errors per line"): the file summary, then
// "Line {n}: {problem}" in line order (group C sends them as errors line.<n>, departure C-11).
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ImportErrors } from './import-errors';

const errors = {
    file: '3 lines were refused.',
    'line.902': 'Interaction level is not allowed.',
    'line.214': 'Dose unit is not known.',
    'line.37': 'Drug is not on the list.',
    title: 'Not an import error',
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'import errors, %s',
    (_name, look) => {
        it('lists each line in order, no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<ImportErrors errors={errors} />, {
                locale: look.locale,
            });
            const prefix = look.locale === 'en' ? 'Line' : 'লাইন';
            const items = screen
                .getAllByRole('listitem')
                .map((item) => item.textContent);

            expect(items).toEqual([
                `${prefix} 37: Drug is not on the list.`,
                `${prefix} 214: Dose unit is not known.`,
                `${prefix} 902: Interaction level is not allowed.`,
            ]);
            expect(
                screen.getByText('3 lines were refused.'),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('import errors', () => {
    it('shows nothing without an import error', () => {
        const { container } = renderKit(
            <ImportErrors errors={{ title: 'x' }} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('the title says the file was not loaded', () => {
        renderKit(<ImportErrors errors={errors} />);

        expect(screen.getByText('The file was not loaded')).toBeInTheDocument();
    });
});
