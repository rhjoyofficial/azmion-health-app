// The menu entry "A doctor now" of the patient website (plan-WP-12): there only while it is sold, which the server says with every
// page (DoctorNowOfferTest). No console and no admin page has it.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { AuthWorkArea } from './session-timeout-dialog';

function openMenu(
    shared: { doctorNow?: true },
    locale: 'bn' | 'en' = 'en',
    surface: 'console' | 'patient_web' = 'patient_web',
) {
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Rahima Begum' },
                permissions: ['booking.queue.join'],
            },
            pickedPerson: null,
            sidebar: 'expanded',
            sampleMode: false,
            ...shared,
        },
        '/app',
    );
    renderKit(
        <AuthWorkArea surface={surface} title="x" activeKey="home">
            <p>page</p>
        </AuthWorkArea>,
        { locale },
    );

    return screen.queryByRole('link', { name: w(locale, 'nav.patient.now') });
}

describe('"A doctor now" in the menu', () => {
    it.each(['bn', 'en'] as const)(
        'leads to the page that names no person (%s)',
        (locale) => {
            expect(openMenu({ doctorNow: true }, locale)).toHaveAttribute(
                'href',
                '/app/instant',
            );
        },
    );

    it('is not there while it is not sold', () => {
        expect(openMenu({})).toBeNull();
        expect(
            screen.getByRole('link', { name: w('en', 'nav.patient.book') }),
        ).toBeVisible();
    });

    it('is no entry of the console', () => {
        expect(openMenu({ doctorNow: true }, 'en', 'console')).toBeNull();
    });
});
