// "Payments" in the menu of the patient (WP-13): it stands after the consults, and only for a login that may read its own payments.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { AuthWorkArea } from './session-timeout-dialog';

const links = () =>
    [...document.querySelectorAll<HTMLAnchorElement>('nav a[href]')].map(
        (link) => link.getAttribute('href'),
    );

function show(permissions: string[]) {
    signedIn(
        { auth: { user: { id: 'u1', name: 'Rahima' }, permissions } },
        '/app/payments',
    );
    renderKit(
        <AuthWorkArea surface="patient_web" title="Page" activeKey="payments">
            <p>Words</p>
        </AuthWorkArea>,
    );
}

describe('the menu item "Payments"', () => {
    it('stands after the consults and is the open page', () => {
        show(['payments.payments.read_own']);

        const all = links();
        expect(all[all.indexOf('/app/bookings') + 1]).toBe('/app/payments');
        expect(
            screen.getAllByRole('link', {
                name: w('en', 'nav.patient.payments'),
            })[0],
        ).toHaveAttribute('aria-current', 'page');
    });

    it('is not there without the right', () => {
        show([]);

        expect(links()).not.toContain('/app/payments');
    });
});
