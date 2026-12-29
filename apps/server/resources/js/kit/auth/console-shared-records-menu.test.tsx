// The menu entry "Shared with me" of the doctor console (plan-WP-18 decision 42). An entry that ends
// on an error page is a fault (walk of WP-11, N13), so it hangs on the key the page itself asks for.
// SharedWithMeMenuTest checks on the server who holds that key and that the address opens.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { AuthWorkArea } from './session-timeout-dialog';

const READ = 'vault.records.read';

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
        '/console/shared-records',
    );
    renderKit(
        <AuthWorkArea surface={surface} title="x" activeKey="shared-records">
            <p>page</p>
        </AuthWorkArea>,
        { locale },
    );
}

const entry = (locale: 'bn' | 'en' = 'en') =>
    screen.queryByRole('link', {
        name: w(locale, 'console_vault.people.title'),
    });

describe('"Shared with me" in the menu', () => {
    it.each(['bn', 'en'] as const)(
        'leads a doctor to the list and is marked there (%s)',
        (locale) => {
            openMenu('console', [READ], locale);

            expect(entry(locale)).toHaveAttribute(
                'href',
                '/console/shared-records',
            );
            expect(entry(locale)).toHaveAttribute('aria-current', 'page');
        },
    );

    it('is not shown to an applicant, who has no key yet', () => {
        openMenu('console', []);

        expect(entry()).toBeNull();
    });

    it.each(['admin', 'patient_web'] as const)(
        'is not in the menu of %s, whoever holds the key',
        (surface) => {
            openMenu(surface, [READ]);

            expect(entry()).toBeNull();
        },
    );
});
