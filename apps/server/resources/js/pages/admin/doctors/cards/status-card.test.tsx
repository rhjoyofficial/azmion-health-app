// AD-12, the card "status" (plan-WP-11): before a doctor is marked as left the dialog says what becomes of the consults that are paid,
// as it does for a doctor who is suspended. TellPatientsDoctorIsOutJob treats both the same.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { DoctorShowPageProps } from '@/types/doctors-pages';
import StatusCard from './status-card';

const data: NonNullable<DoctorShowPageProps['status']> = {
    save: { url: '/admin/doctors/d-1/status', stepUp: true },
    allowed: ['suspend', 'mark_left'],
    supervisedShifts: [],
};
const page = {
    version: 'W/"1"',
    doctor: { name: 'Karim Uddin (Sample)' },
} as DoctorShowPageProps;

const booked = {
    en: 'Patients who have paid for a consult are told that the doctor cannot come. They stand under Bookings, "To call". A consult that nobody moves or cancels ends by itself when it should begin, and the whole fee goes back.',
    bn: 'যাঁদের টাকা দেওয়া পরামর্শ আছে, তাঁদের জানানো হবে যে ডাক্তার আসতে পারবেন না। তাঁরা বুকিংয়ের "ফোন করতে হবে" তালিকায় থাকবেন। কেউ সময় না বদলালে বা বাতিল না করলে শুরুর সময়ে পরামর্শটি নিজে থেকে বাতিল হবে, পুরো ফি ফেরত যাবে।',
};

beforeEach(() => {
    setAdminPage('/admin/doctors/d-1');
});

describe.each(['en', 'bn'] as const)('the question, %s', (locale) => {
    it.each(['suspend', 'mark_left'] as const)(
        '"%s" says what becomes of the booked consults',
        async (step) => {
            renderKit(<StatusCard data={data} page={page} />, { locale });
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, `doctors_admin.status.${step}`),
                }),
            );

            expect(screen.getByRole('alertdialog')).toHaveTextContent(
                booked[locale],
            );
        },
    );
});
