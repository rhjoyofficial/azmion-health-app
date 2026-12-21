// WP-09 step 5 follow-up D5a (screens.md R1-16; the owner's round of 21 Dec): after a stale save
// the AD-38 brand page shows the stale Alert the way the AD-32 settings editor does: danger tone,
// announced as an alert, with the same words.
import { screen } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { FEE_URL, brandProps, settingShow } from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import SettingShow from '../settings/show';
import BrandIndex from './index';

/** The Alert box that holds the stale words (Alert carries its tone in data-tone). */
function staleBox(words: string): HTMLElement {
    const box = screen.getByText(words).closest<HTMLElement>('[data-tone]');

    if (box === null) {
        throw new Error(`No Alert around "${words}"`);
    }

    return box;
}

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal(
        'fetch',
        vi.fn(
            async () =>
                new Response(
                    JSON.stringify({
                        cssVars: {},
                        contrast: brandProps().contrast,
                    }),
                    { status: 200 },
                ),
        ),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(['en', 'bn'] as const)('AD-38 stale Alert, %s', (locale) => {
    it('has the tone and the live role of the settings stale Alert, with the same words', () => {
        const stale = w(locale, 'common.errors.stale_write');

        setAdminPage(FEE_URL, {
            permissions: ['settings.edit'],
            errors: { stale_write: stale },
        });
        const settings = renderKit(<SettingShow {...settingShow()} />, {
            locale,
        });
        const settingsBox = staleBox(stale);
        const tone = settingsBox.getAttribute('data-tone');
        const role = settingsBox.getAttribute('role');
        settings.unmount();

        setAdminPage('/admin/brand', {
            permissions: ['admin.brand.set'],
            errors: { stale_write: stale },
        });
        renderKit(<BrandIndex {...brandProps()} />, { locale });
        const brandBox = staleBox(stale);

        expect(tone).toBe('danger');
        expect(role).toBe('alert');
        expect(brandBox).toHaveAttribute('data-tone', 'danger');
        expect(brandBox).toHaveAttribute('role', 'alert');
    });
});
