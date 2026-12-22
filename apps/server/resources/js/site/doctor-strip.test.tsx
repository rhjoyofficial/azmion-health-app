// The home strip (plan-WP-10 decision 18): nothing while there is no doctor to show.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import type { DoctorCardData } from '@/kit/display/doctor-card';
import { renderKit } from '@/kit/test/render';
import { DoctorStrip } from './doctor-strip';

const doctor: DoctorCardData = {
    id: '0195b3c6-7f00-7000-8000-000000000001',
    name: 'Rahima Akter',
    title: 'Dr.',
    photoUrl: null,
    photoSmallUrl: null,
    specialities: ['Medicine'],
    qualificationLine: null,
    bmdcNumber: 'SAMPLE-0001',
    languages: ['bn'],
    feeFromTaka: 500,
    nextFreeAt: null,
    isSample: true,
};

it('is empty without doctors', () => {
    const { container } = renderKit(<DoctorStrip doctors={[]} />);

    expect(container).toBeEmptyDOMElement();
});

it('shows each doctor with a link to the address of the server', () => {
    renderKit(
        <DoctorStrip doctors={[{ doctor, href: '/en/doctors/0195b3c6' }]} />,
    );

    expect(
        screen.getByRole('link', { name: 'Dr. Rahima Akter' }),
    ).toHaveAttribute('href', '/en/doctors/0195b3c6');
    expect(
        screen.getByRole('heading', { level: 2, name: 'Our doctors' }),
    ).toBeInTheDocument();
});
