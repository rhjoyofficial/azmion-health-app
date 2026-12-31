// WB-05, the public profile (plan-WP-10 decisions 29, 30, 32; lead decisions G8, G9): what the contract sends is
// shown, field by field, and nothing else.
import { screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { siteDoctorProps } from '@/kit/test/site-fixtures-doctors';
import { siteProps } from '@/kit/test/site-props';
import type { SiteDoctorPageProps } from '@/types/site-pages';
import Doctor from './doctor';

type Locale = 'bn' | 'en';

function show(
    changes: Partial<SiteDoctorPageProps['doctor']> = {},
    {
        locale = 'en',
        prefs = {},
        sampleMode = false,
    }: {
        locale?: Locale;
        prefs?: Record<string, unknown>;
        sampleMode?: boolean;
    } = {},
) {
    const shared = siteProps(locale);
    setPageProps(
        { ...shared, prefs: { ...shared.prefs, ...prefs }, sampleMode },
        `/${locale}/doctors/x`,
    );

    return renderKit(<Doctor {...siteDoctorProps(locale, changes)} />, {
        locale,
    });
}

const main = () => within(screen.getByRole('main'));
const text = () => screen.getByRole('main').textContent;

afterEach(() => {
    document.documentElement.classList.remove('dark');
});

describe.each([
    ['bn', 'light'],
    ['en', 'light'],
    ['bn', 'dark'],
    ['en', 'dark'],
] as const)('the profile, %s, %s', (locale, theme) => {
    beforeEach(() => {
        document.documentElement.classList.toggle('dark', theme === 'dark');
    });

    it('full: the facts of the contract, headings in order, axe', async () => {
        const { container } = show({}, { locale, prefs: { theme } });
        const words = messagesFor(locale);
        const { doctor } = siteDoctorProps(locale);

        expect(
            main()
                .getAllByRole('heading')
                .map((heading) => [heading.tagName, heading.textContent]),
        ).toEqual([
            ['H1', `${doctor.title} ${doctor.name}`],
            ['H2', words['site.doctor.time_and_fee']],
            ['H3', words['site.doctor.fees']],
            ['H2', words['site.doctor.about']],
            ['H2', words['site.doctor.qualifications']],
        ]);
        for (const fact of [
            doctor.bmdcNumber,
            doctor.qualificationLine!,
            doctor.specialities[0]!,
            words['data.doctor.sample']!,
            words['data.doctor.language_bn']!,
            '24/12/2026 4:30 pm',
        ]) {
            expect(text()).toContain(fact);
        }
        await expectNoAxeViolations(container);
    });

    it('with every optional field empty: still a whole page, no empty block', async () => {
        const { container } = show(
            {
                title: null,
                photoUrl: null,
                photoSmallUrl: null,
                specialities: [],
                qualificationLine: null,
                languages: [],
                feeFromTaka: null,
                nextFreeAt: null,
                isSample: false,
                bio: null,
                qualifications: [],
                fees: [],
            },
            { locale, prefs: { theme } },
        );
        const words = messagesFor(locale);

        expect(
            main()
                .getAllByRole('heading')
                .map((heading) => heading.textContent),
        ).toEqual([
            siteDoctorProps(locale).doctor.name,
            words['site.doctor.time_and_fee'],
        ]);
        expect(text()).toContain(words['data.doctor.no_free_time']);
        expect(text()).not.toContain(words['data.doctor.next_free']);
        expect(text()).not.toContain('৳');
        expect(text()).not.toContain(words['data.doctor.sample']);
        await expectNoAxeViolations(container);
    });
});

describe('the fees', () => {
    const rows = () =>
        main()
            .getAllByText(/^[\d,]+৳$/)
            .map((amount) => amount.closest('div')!.textContent);

    it('each row as the server gives it, in whole taka', () => {
        show();

        expect(rows()).toEqual([
            'At a booked timeVideo call600৳',
            'At a booked timeAudio call600৳',
            'Follow-upVideo call300৳',
            'To show test reportsAudio call1,250৳',
        ]);
    });

    it('two specialities: each has its own rows under its name', () => {
        show({
            fees: [
                {
                    speciality: 'Medicine',
                    kind: 'scheduled',
                    mode: 'video',
                    taka: 500,
                },
                {
                    speciality: 'Heart',
                    kind: 'instant',
                    mode: 'audio',
                    taka: 900,
                },
            ],
        });

        expect(
            main()
                .getAllByRole('heading', { level: 4 })
                .map((heading) => heading.textContent),
        ).toEqual(['Medicine', 'Heart']);
        expect(rows()).toEqual([
            'At a booked timeVideo call500৳',
            'Without a booked timeAudio call900৳',
        ]);
    });

    it('no rows: the lowest fee of the card stands in their place', () => {
        show({ fees: [] });

        expect(main().getAllByText('Fee from 600৳').length).toBeGreaterThan(0);
    });
});

// The same words for everybody: a page of the website never asks who is reading.
it('books at the address of the server, and leads back to the list', () => {
    show();

    const book = main().getAllByRole('link', { name: 'Book a consult' });
    expect(book.length).toBeGreaterThan(0);
    for (const link of book) {
        expect(link).toHaveAttribute('href', '/app');
    }
    expect(
        main().getByRole('link', { name: 'See all doctors' }),
    ).toHaveAttribute('href', '/en/doctors');
});

it.each(['bn', 'en'] as const)(
    'shows what patients say when the server sends it, %s',
    async (locale) => {
        const shared = siteProps(locale);
        setPageProps(shared, `/${locale}/doctors/x`);
        const { container } = renderKit(
            <Doctor
                {...siteDoctorProps(locale)}
                reviews={{
                    average: '4.2',
                    reviews: 12,
                    words: ['Clear advice.', 'সময়মতো কল করেছেন।'],
                }}
            />,
            { locale },
        );
        const section = main().getByRole('region', {
            name: messagesFor(locale)['site.doctor.reviews'],
        });

        expect(section).toHaveTextContent('4.2');
        expect(
            within(section)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['Clear advice.', 'সময়মতো কল করেছেন।']);
        await expectNoAxeViolations(container);
    },
);

it('has no review, no rating and no slot picker (G8), and no promise (G9)', () => {
    show();

    expect(main().queryAllByRole('button')).toEqual([]);
    expect(text()).not.toMatch(
        /review|rating|experience|minute|refund|verified|consults/i,
    );
});

it('the photo: its words, a small copy for a phone; in low data none at all', () => {
    const { unmount } = show();
    const { doctor } = siteDoctorProps('en');
    const photo = main().getByRole('img', { name: /Farhana Haque/ });
    expect(photo).toHaveAttribute('src', doctor.photoUrl!);
    expect(photo.parentElement!.querySelector('source')).toHaveAttribute(
        'srcset',
        doctor.photoSmallUrl!,
    );
    unmount();

    show({}, { prefs: { low_data: true } });
    const page = screen.getByRole('main');
    expect(page.querySelector('img, source')).toBeNull();
    expect(page).toHaveTextContent('FH');
});

it('prints the text of a doctor as text', () => {
    show({ bio: '<b>Bold</b> & <script>alert(1)</script>' });

    expect(text()).toContain('<b>Bold</b> & <script>alert(1)</script>');
    expect(screen.getByRole('main').querySelector('b, script')).toBeNull();
});

it('the sample ribbon stands only while sample data is in', () => {
    const { unmount } = show();
    expect(document.querySelector('[data-sample-ribbon]')).toBeNull();
    unmount();

    show({}, { sampleMode: true });
    expect(document.querySelector('[data-sample-ribbon]')).not.toBeNull();
});
