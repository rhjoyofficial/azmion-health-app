// Disclosure in a real browser: contrast in Light and Night, a long question at 360 px with 130 % text,
// and the keyboard way (what stands in a closed body cannot be reached).
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { Disclosure } from './disclosure';

const long = `${'Averyverylongquestionwithoutanyspace'.repeat(3)} ভিডিও কলে ডাক্তার দেখাতে কী কী লাগে?`;

function questions() {
    return (
        <main className="bg-surface-page p-4">
            <h1 className="text-h1 text-text-primary">FAQ</h1>
            <Disclosure title={long} headingLevel={2}>
                <a href="#closed">Link in the closed body</a>
            </Disclosure>
            <Disclosure title="Second" headingLevel={2} defaultOpen>
                {long}
            </Disclosure>
        </main>
    );
}

describe.each(combinations)('Disclosure: $theme, $locale', (combo) => {
    it('fits 360 px with large text and passes axe with contrast', async () => {
        await page.viewport(360, 900);
        await renderKitPage(questions(), { ...combo, largeText: true });

        expectFits(360);
        for (const button of screen.getAllByRole('button')) {
            expect(button.getBoundingClientRect().height).toBeGreaterThan(43.9);
        }
        await expectNoAxeViolationsAll();
    });
});

it('Tab goes from question to question and enters only an open body', async () => {
    await page.viewport(1280, 900);
    await renderKitPage(questions());
    const [first, second] = screen.getAllByRole('button');

    await userEvent.keyboard('{Tab}');
    expect(first).toHaveFocus();
    await userEvent.keyboard('{Tab}');
    expect(second).toHaveFocus();

    await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
    await userEvent.keyboard('{Enter}');
    expect(first).toHaveAttribute('aria-expanded', 'true');
    await userEvent.keyboard('{Tab}');
    expect(
        screen.getByRole('link', { name: 'Link in the closed body' }),
    ).toHaveFocus();
});
