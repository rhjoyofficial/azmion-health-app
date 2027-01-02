// The question about a blood pressure typed the wrong way round (walk, finding 47) in a real browser: on a phone of 360 px with large
// text, in both languages and themes, it fits, both answers can be pressed, and the number stays as it was typed.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { w } from '@/kit/test/lang-words';
import { values } from '@/kit/test/vault-value-pages';
import Values from './values';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

it.each(combinations)(
    'asks and fits on a small phone: $locale $theme',
    async ({ locale, theme }) => {
        post.mockClear();
        await page.viewport(360, 740);
        await renderKitPage(<Values {...values} />, {
            locale,
            theme,
            largeText: true,
        });
        const box = screen.getAllByRole('textbox').at(-1)!;
        await page.elementLocator(box).fill('120');
        await page
            .elementLocator(
                screen.getByRole('button', {
                    name: w(locale, 'vault_pages.values.save'),
                }),
            )
            .click();
        act(() =>
            post.mock.calls[0]![2]!.onError!({
                pressure: w(locale, 'vault_errors.pressure_mixed_up'),
            }),
        );

        const dialog = await screen.findByRole('alertdialog', {
            name: w(locale, 'vault_values.form.mixed_up'),
        });
        expect(dialog.scrollWidth).toBeLessThanOrEqual(dialog.clientWidth);
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(360);

        for (const word of ['look_again', 'is_right']) {
            const answer = screen.getByRole('button', {
                name: w(locale, `vault_values.form.${word}`),
            });
            answer.scrollIntoView({ block: 'nearest' });
            expect(answer).toBeVisible();
            expect(answer.getBoundingClientRect().height).toBeGreaterThan(43.5);
        }

        await expectNoAxeViolationsAll(document.body);
        expect(box).toHaveValue('120');
    },
);
