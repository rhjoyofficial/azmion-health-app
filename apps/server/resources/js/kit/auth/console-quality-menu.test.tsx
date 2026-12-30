// The menu entry "The quality of my calls" of the doctor console (plan-WP-16 decision 38): it hangs on the key the page itself asks for.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { AuthWorkArea } from './session-timeout-dialog';

const WATCH = 'calls.recordings.watch';

function openMenu(
    surface: 'console' | 'admin' | 'patient_web',
    permissions: string[],
    locale: 'bn' | 'en' = 'en',
) {
    setPageProps(
        {
            auth: { user: { id: 'u1', name: 'Sadia Islam' }, permissions },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/console/quality',
    );
    renderKit(
        <AuthWorkArea surface={surface} title="x" activeKey="quality">
            <p>page</p>
        </AuthWorkArea>,
        { locale },
    );
}

const entry = (locale: 'bn' | 'en' = 'en') =>
    screen.queryByRole('link', { name: w(locale, 'recording.quality.title') });

describe('"The quality of my calls" in the menu', () => {
    it.each(['bn', 'en'] as const)(
        'leads a doctor to the page and is marked there (%s)',
        (locale) => {
            openMenu('console', [WATCH], locale);

            expect(entry(locale)).toHaveAttribute('href', '/console/quality');
            expect(entry(locale)).toHaveAttribute('aria-current', 'page');
        },
    );

    it('is not shown without the key', () => {
        openMenu('console', []);

        expect(entry()).toBeNull();
    });

    it.each(['admin', 'patient_web'] as const)(
        'is not in the menu of %s, whoever holds the key',
        (surface) => {
            openMenu(surface, [WATCH]);

            expect(entry()).toBeNull();
        },
    );
});
