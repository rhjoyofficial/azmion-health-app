// The console menu before and after the approval (browser walk N13): no entry that ends on an error page.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { AuthWorkArea } from './session-timeout-dialog';

function menu(
    permissions: string[],
    surface: 'console' | 'patient_web' = 'console',
) {
    setPageProps(
        {
            auth: { user: { id: 'u1', name: '*******678' }, permissions },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/console/application',
    );
    renderKit(
        <AuthWorkArea
            surface={surface}
            title="x"
            activeKey={surface === 'console' ? 'application' : 'bookings'}
        >
            <p>page</p>
        </AuthWorkArea>,
    );

    return screen.getAllByRole('link').map((link) => link.textContent?.trim());
}

const shifts = w('en', 'roster.my.title');
const duty = w('en', 'duty_desk.menu');
const security = w('en', 'auth.security.title');
const consults = w('en', 'nav.console.consults');
const chats = w('en', 'nav.console.inbox');
const videos = w('en', 'nav.console.videos');

it('shows an applicant the security page, and no duty shifts', () => {
    const entries = menu([]);

    expect(entries).toContain(security);
    expect(entries).not.toContain(shifts);
    expect(entries).not.toContain(duty);
});

it('shows the shifts and the duty desk to a doctor with a duty role', () => {
    const entries = menu(['doctors.duty_status.set_own']);

    expect(entries).toContain(shifts);
    expect(entries).toContain(duty);
});

it('shows the booked consults to a doctor who may read them, and to nobody else', () => {
    expect(menu(['booking.intake.read'])).toContain(consults);
});

it('hides the booked consults from an applicant', () => {
    expect(menu([])).not.toContain(consults);
});

it.each([
    ['a doctor who may answer', ['doctor_portal.chats.answer'], true],
    ['who only leads a shift', ['doctor_portal.queue.assign'], true],
    ['an applicant', [], false],
])('has the chats in the menu for %s: %s', (_who, permissions, isThere) => {
    expect(menu(permissions).includes(chats)).toBe(isThere);
});

it('leads a patient to the doctors and to the own consults', () => {
    const entries = menu([], 'patient_web');

    expect(entries).toContain(w('en', 'nav.patient.book'));
    expect(entries).toContain(w('en', 'nav.patient.consults'));
});

it('shows "My videos" to a doctor who may make videos, and not to an applicant', () => {
    expect(menu(['education.videos.manage_own'])).toContain(videos);
});

it('shows an applicant no "My videos"', () => {
    expect(menu([])).not.toContain(videos);
});
