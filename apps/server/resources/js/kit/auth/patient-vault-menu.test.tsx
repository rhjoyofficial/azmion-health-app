// The menu entry "Health records" of the patient website (plan-WP-18). It follows the person picked on the
// home page: under a bar that says "acting for Tuni" it must never open the records of somebody else, and
// it is gone where the records of that person would be a 404. VaultMenuTest asks the server the same.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import type { SharedPickedPerson } from '@/types/auth';
import { AuthWorkArea } from './session-timeout-dialog';

const READ = 'vault.records.read';
const tuni = { personId: 'p2', name: 'Tuni', backUrl: '/app/people/p1/pick' };

function openMenu({
    permissions = [READ],
    pickedPerson = null,
    surface = 'patient_web',
    locale = 'en',
}: {
    permissions?: string[];
    pickedPerson?: SharedPickedPerson;
    surface?: 'console' | 'admin' | 'patient_web';
    locale?: 'bn' | 'en';
} = {}) {
    setPageProps(
        {
            auth: { user: { id: 'u1', name: 'Rahima Begum' }, permissions },
            pickedPerson,
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/app/vault',
    );
    renderKit(
        <AuthWorkArea surface={surface} title="x" activeKey="vault">
            <p>page</p>
        </AuthWorkArea>,
        { locale },
    );
}

const entry = (locale: 'bn' | 'en' = 'en') =>
    screen.queryByRole('link', { name: w(locale, 'vault_pages.title') });

describe('"Health records" in the menu', () => {
    it.each(['bn', 'en'] as const)(
        'leads to the own records and is marked there (%s)',
        (locale) => {
            openMenu({ locale });

            expect(entry(locale)).toHaveAttribute('href', '/app/vault');
            expect(entry(locale)).toHaveAttribute('aria-current', 'page');
        },
    );

    it('leads to the records of the picked person', () => {
        openMenu({ pickedPerson: { ...tuni, mayReadVault: true } });

        expect(entry()).toHaveAttribute('href', '/app/people/p2/vault');
    });

    it('is not there when the records of the picked person are closed', () => {
        openMenu({ pickedPerson: { ...tuni, mayReadVault: false } });

        expect(entry()).toBeNull();
        expect(screen.getByRole('link', { name: 'Account' })).toBeVisible();
    });

    it('is not shown without the key of the page', () => {
        openMenu({ permissions: [] });

        expect(entry()).toBeNull();
    });

    it.each(['admin', 'console'] as const)(
        'is not in the menu of %s, whoever holds the key',
        (surface) => {
            openMenu({ surface });

            expect(entry()).toBeNull();
        },
    );
});
