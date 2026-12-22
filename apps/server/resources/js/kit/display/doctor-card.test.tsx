// The one kit doctor card (shared base of WP-10 and WP-11, plan-WP-10 "Shared base" item 3): name
// and title apart, photo or initials, specialities, qualifications, BMDC number, languages, "Fee
// from", the next free time or "No free time listed", and the "Sample" tag.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { DoctorCard } from './doctor-card';
import type { DoctorCardData } from './doctor-card';

const full: DoctorCardData = {
    id: '0195b3c6-7f00-7000-8000-000000000001',
    name: 'Rahima Akter',
    title: 'Dr.',
    photoUrl: '/media/doctors/1/photo.webp',
    photoSmallUrl: '/media/doctors/1/photo-160.webp',
    specialities: ['Medicine', 'Cardiology'],
    qualificationLine: 'MBBS, FCPS (Medicine)',
    bmdcNumber: 'SAMPLE-A-00001',
    languages: ['bn', 'en'],
    sex: 'female',
    feeFromTaka: 1200,
    nextFreeAt: '2027-01-15T09:30:00Z',
    isSample: true,
};

/** Everything the contract allows to be missing is missing. */
const bare: DoctorCardData = {
    ...full,
    title: null,
    photoUrl: null,
    photoSmallUrl: null,
    specialities: [],
    qualificationLine: null,
    languages: [],
    feeFromTaka: null,
    nextFreeAt: null,
    isSample: false,
};

function factOf(label: string): HTMLElement {
    return screen.getByText(label).nextElementSibling as HTMLElement;
}

afterEach(() => {
    document.documentElement.classList.remove('dark');
});

describe('DoctorCard', () => {
    it('shows every field of a full doctor in English', () => {
        renderKit(<DoctorCard doctor={full} />);

        const card = screen.getByRole('article', { name: 'Dr. Rahima Akter' });
        expect(
            within(card).getByRole('heading', {
                level: 3,
                name: 'Dr. Rahima Akter',
            }),
        ).toBeInTheDocument();
        // Title and name stand apart, so a screen can style or read either alone.
        expect(within(card).getByText('Rahima Akter')).toBeInTheDocument();
        expect(within(card).getByText('Dr.')).toBeInTheDocument();
        expect(
            within(card).getByText('Medicine, Cardiology'),
        ).toBeInTheDocument();
        expect(
            within(card).getByText('MBBS, FCPS (Medicine)'),
        ).toBeInTheDocument();
        expect(factOf('BMDC registration no.')).toHaveTextContent(
            /^SAMPLE-A-00001$/,
        );
        expect(factOf('Languages')).toHaveTextContent(/^Bangla, English$/);
        expect(within(card).getByText('Fee from 1,200৳')).toBeInTheDocument();
        // 09:30 UTC is 3:30 pm in Dhaka.
        const time = within(factOf('Next free time')).getByText(
            '15/01/2027 3:30 pm',
        );
        expect(time).toHaveAttribute('dateTime', '2027-01-15T09:30:00Z');
        expect(within(card).getByText('Sample')).toBeInTheDocument();
        expect(screen.queryByText('No free time listed')).toBeNull();
    });

    it('says the same in Bangla, with the digits the reader chose', () => {
        renderKit(<DoctorCard doctor={full} />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(factOf('বিএমডিসি নিবন্ধন নম্বর')).toHaveTextContent(
            /^SAMPLE-A-00001$/,
        );
        expect(factOf('ভাষা')).toHaveTextContent(/^বাংলা, ইংরেজি$/);
        expect(screen.getByText('ফি ১,২০০৳ থেকে')).toBeInTheDocument();
        expect(factOf('পরবর্তী ফাঁকা সময়')).toHaveTextContent('১৫/০১/২০২৭ ৩:৩০ pm');
        expect(screen.getByText('নমুনা')).toBeInTheDocument();
    });

    it('invents nothing: no free time says so, and a missing field leaves no empty line', () => {
        renderKit(<DoctorCard doctor={bare} />);

        expect(
            screen.getByRole('article', { name: 'Rahima Akter' }),
        ).toBeInTheDocument();
        expect(screen.getByText('No free time listed')).toBeInTheDocument();
        expect(screen.queryByText('Next free time')).toBeNull();
        expect(document.querySelector('time')).toBeNull();
        expect(screen.queryByText(/Fee from/)).toBeNull();
        expect(screen.queryByText('Languages')).toBeNull();
        expect(screen.queryByText(/Speciality/)).toBeNull();
        expect(screen.queryByText('Sample')).toBeNull();
    });

    it('says "No free time listed" in Bangla too', () => {
        renderKit(<DoctorCard doctor={bare} />, { locale: 'bn' });

        expect(screen.getByText('এখন কোনো ফাঁকা সময় নেই')).toBeInTheDocument();
    });

    it('shows a fee of 0 as a fee, not as a missing one', () => {
        renderKit(<DoctorCard doctor={{ ...full, feeFromTaka: 0 }} />);

        expect(screen.getByText('Fee from 0৳')).toBeInTheDocument();
    });

    it('asks for the small photo first, the large one when there is no small copy, else shows initials', () => {
        const { container, rerender } = renderKit(<DoctorCard doctor={full} />);
        const photo = () => container.querySelector('img');
        expect(photo()).toHaveAttribute('src', full.photoSmallUrl);
        // The name is written beside it: the photo adds no words of its own.
        expect(photo()).toHaveAttribute('alt', '');

        rerender(<DoctorCard doctor={{ ...full, photoSmallUrl: null }} />);
        expect(photo()).toHaveAttribute('src', full.photoUrl);

        rerender(
            <DoctorCard
                doctor={{ ...full, photoSmallUrl: null, photoUrl: null }}
            />,
        );
        expect(photo()).toBeNull();
        // Initials of the name alone, never of the title.
        expect(screen.getByText('RA')).toHaveAttribute('aria-hidden', 'true');
    });

    it('asks for no photo in low data: the initials stand in', () => {
        setPageProps({
            prefs: {
                locale: 'en',
                locales: ['bn', 'en'],
                digits: 'latin',
                number_grouping: 'lakh',
                large_text: false,
                low_data: true,
                theme: 'light',
            },
        });
        const { container } = renderKit(<DoctorCard doctor={full} />);

        expect(container.querySelector('img')).toBeNull();
        expect(screen.getByText('RA')).toBeInTheDocument();
    });

    it('names another language by its own word, and shows a code nobody knows as it is', () => {
        renderKit(
            <DoctorCard
                doctor={{ ...full, languages: ['bn', 'hi', 'not a code'] }}
            />,
        );

        expect(factOf('Languages')).toHaveTextContent(
            /^Bangla, Hindi, not a code$/,
        );
    });

    it('links the name to the profile when the page gives an address, at the asked heading level, with its buttons', () => {
        const { rerender } = renderKit(
            <DoctorCard
                doctor={full}
                href="/en/doctors/1"
                headingLevel={2}
                actions={<button type="button">Book</button>}
            />,
        );
        const heading = screen.getByRole('heading', { level: 2 });

        expect(
            within(heading).getByRole('link', { name: 'Dr. Rahima Akter' }),
        ).toHaveAttribute('href', '/en/doctors/1');
        expect(screen.getByRole('button', { name: 'Book' })).toBeVisible();

        rerender(<DoctorCard doctor={full} />);
        expect(screen.queryByRole('link')).toBeNull();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('prints what an adapter sends as text, never as markup', () => {
        const { container } = renderKit(
            <DoctorCard
                doctor={{ ...full, qualificationLine: '<b>MBBS</b>' }}
            />,
        );

        expect(screen.getByText('<b>MBBS</b>')).toBeInTheDocument();
        expect(container.querySelector('b')).toBeNull();
    });

    it('has the fields of the server contract, in its order (App/Core/Directory/DoctorCard::toArray)', () => {
        // The Record makes the type check fail when DoctorCardData gains or loses a field.
        const fields: Record<keyof DoctorCardData, true> = {
            id: true,
            name: true,
            title: true,
            photoUrl: true,
            photoSmallUrl: true,
            specialities: true,
            qualificationLine: true,
            bmdcNumber: true,
            languages: true,
            sex: true,
            feeFromTaka: true,
            nextFreeAt: true,
            isSample: true,
        };
        const php = readFileSync(
            join(process.cwd(), 'app/Core/Directory/DoctorCard.php'),
            'utf8',
        );
        const sent = [...php.matchAll(/^\s*'(\w+)' => \$this->/gm)].map(
            (match) => match[1],
        );

        expect(sent).toEqual(Object.keys(fields));
    });
});

describe.each([
    { theme: 'light', locale: 'en' },
    { theme: 'light', locale: 'bn' },
    { theme: 'dark', locale: 'en' },
    { theme: 'dark', locale: 'bn' },
] as const)('DoctorCard, axe: $theme, $locale', ({ theme, locale }) => {
    // Colour contrast needs a real browser: the gallery's browser test covers this card there.
    it.each([
        { state: 'full', doctor: full },
        { state: 'bare', doctor: bare },
    ])('$state', async ({ doctor }) => {
        document.documentElement.classList.toggle('dark', theme === 'dark');
        const { container } = renderKit(
            <DoctorCard
                doctor={doctor}
                href="/en/doctors/1"
                actions={<button type="button">Book</button>}
            />,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});
