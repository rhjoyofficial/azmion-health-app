// The hardest look a page has to stand (plan-WP-11, Proof "Screens"): a phone of 360 with the large text of the reader's own
// choice (130 %). Nothing past the right edge, nothing cut without a way to read it, every rule of axe.
import type { ReactElement } from 'react';
import { expect } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from './browser-pages';
import { expectNoAxeViolationsAll } from './browser-setup';
import { expectFits } from './browser-shots';

export const NARROW = 360;

export async function expectFitsNarrow(): Promise<void> {
    // Without this the case would be the one of normal text.
    expect(getComputedStyle(document.documentElement).fontSize).toBe('20.8px');
    // The large text comes one step after the first paint; a box that measures itself (ScrollBox) answers a frame later.
    await new Promise((done) =>
        requestAnimationFrame(() => requestAnimationFrame(done)),
    );
    expectFits(NARROW);
    await expectNoAxeViolationsAll();
}

export async function renderNarrow(
    element: ReactElement,
    options: Omit<
        NonNullable<Parameters<typeof renderKitPage>[1]>,
        'largeText'
    >,
) {
    await page.viewport(NARROW, 780);

    return renderKitPage(element, { ...options, largeText: true });
}
