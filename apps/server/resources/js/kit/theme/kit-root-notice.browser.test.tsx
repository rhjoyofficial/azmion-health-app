// Verifier round 3, MEDIUM: the notice KitRoot shows when the words of the page language could not
// load must read in Light and Night, Bangla and English: axe with the contrast rule on.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { WordsFailedNotice } from './kit-root';

describe.each(combinations)('$theme, $locale', (combo) => {
    it('the words-failed notice passes axe with contrast on', async () => {
        await renderKitPage(<WordsFailedNotice locale={combo.locale} />, {
            ...combo,
        });

        const notice = screen.getByRole('alert');
        expect(notice.textContent?.trim()).not.toBe('');
        await expectNoAxeViolationsAll();
    });
});
