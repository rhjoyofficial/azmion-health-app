// The strip of doctors as the home page uses it (WB-01, lead decision G1).
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { siteDoctorItems } from '@/kit/test/site-fixtures-doctors';
import { DoctorStrip } from './doctor-strip';

it.each(['bn', 'en'] as const)(
    'is a named part of the page with a way to the whole list, %s',
    async (locale) => {
        const { container } = renderKit(
            <main>
                <h1>Home</h1>
                <DoctorStrip
                    doctors={siteDoctorItems(locale)}
                    allHref={`/${locale}/doctors`}
                />
            </main>,
            { locale },
        );

        expect(
            screen.getByRole('region', {
                name: locale === 'bn' ? 'আমাদের ডাক্তাররা' : 'Our doctors',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', {
                name: locale === 'bn' ? 'সব ডাক্তার দেখুন' : 'See all doctors',
            }),
        ).toHaveAttribute('href', `/${locale}/doctors`);
        await expectNoAxeViolations(container);
    },
);

it('without the address of the list it has no such link', () => {
    renderKit(<DoctorStrip doctors={siteDoctorItems('en', 1)} />);

    expect(screen.getAllByRole('link')).toHaveLength(1);
});
