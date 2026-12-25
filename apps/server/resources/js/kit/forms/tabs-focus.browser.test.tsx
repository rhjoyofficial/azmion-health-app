// The focus ring of a tab (browser walk N12): the row scrolls sideways, so it cuts what is drawn outside of it.
import { expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { Tabs } from './tabs';

it('is drawn whole, inside the row', async () => {
    await page.viewport(390, 600);
    await renderKitPage(
        <Tabs
            label="Parts"
            tabs={[
                { value: 'a', label: 'First', content: 'one' },
                { value: 'b', label: 'Second', content: 'two' },
            ]}
        />,
    );
    await userEvent.tab();
    const tab = page.getByRole('tab', { name: 'First' }).element();
    expect(document.activeElement).toBe(tab);

    const style = getComputedStyle(tab);
    expect(style.outlineStyle).toBe('solid');
    const reach =
        parseFloat(style.outlineOffset) + parseFloat(style.outlineWidth);
    const row = page.getByRole('tablist').element().getBoundingClientRect();
    const box = tab.getBoundingClientRect();
    expect(box.top - reach).toBeGreaterThanOrEqual(row.top);
    expect(box.bottom + reach).toBeLessThanOrEqual(row.bottom);
    expect(box.left - reach).toBeGreaterThanOrEqual(row.left);
});
