// Fixture props of the website's doctor pages (doctors, doctor) and of the home strip, for the
// component tests and the screenshot rounds. Key = the page name under pages/website/. No doctor of a
// fixture ever comes from application code (plan-WP-10 decision 39): every one is a sample, and the
// photos are stock photos of models (design/assets/CREDITS.md), made small.
import type { DoctorCardData } from '@/kit/display/doctor-card';
import type {
    SiteDoctorItem,
    SiteDoctorPageProps,
    SiteDoctorsPageProps,
    SiteFrame,
    SiteSeo,
} from '@/types/site-pages';
import type { Locale } from '@/types/ui-kit';

type Both = Record<Locale, string>;

/** The address a real page gets starts with /doctor-media/; here it is the file beside this one. */
const photos = {
    farhana: new URL('./fixtures/doctors/farhana.webp', import.meta.url),
    farhanaSmall: new URL(
        './fixtures/doctors/farhana-small.webp',
        import.meta.url,
    ),
    tanvirSmall: new URL(
        './fixtures/doctors/tanvir-small.webp',
        import.meta.url,
    ),
    mahmudSmall: new URL(
        './fixtures/doctors/mahmud-small.webp',
        import.meta.url,
    ),
    sharminSmall: new URL(
        './fixtures/doctors/sharmin-small.webp',
        import.meta.url,
    ),
    kamrulSmall: new URL(
        './fixtures/doctors/kamrul-small.webp',
        import.meta.url,
    ),
};

const specialities: { slug: string; name: Both }[] = [
    { slug: 'medicine', name: { bn: 'মেডিসিন', en: 'Medicine' } },
    { slug: 'child-health', name: { bn: 'শিশু', en: 'Child health' } },
    {
        slug: 'women-and-pregnancy',
        name: { bn: 'স্ত্রীরোগ ও প্রসূতি', en: 'Women and pregnancy' },
    },
    { slug: 'skin', name: { bn: 'চর্ম', en: 'Skin' } },
    { slug: 'heart', name: { bn: 'হৃদরোগ', en: 'Heart' } },
    { slug: 'diabetes', name: { bn: 'ডায়াবেটিস', en: 'Diabetes' } },
    { slug: 'mental-health', name: { bn: 'মানসিক স্বাস্থ্য', en: 'Mental health' } },
    { slug: 'eye', name: { bn: 'চোখ', en: 'Eye' } },
];

const nameOf = (slug: string, locale: Locale) =>
    specialities.find((speciality) => speciality.slug === slug)!.name[locale];

type Sample = {
    name: Both;
    slugs: string[];
    qualificationLine: string | null;
    languages: string[];
    feeFromTaka: number | null;
    nextFreeAt: string | null;
    photo?: URL;
    photoSmall?: URL;
};

const samples: Sample[] = [
    {
        name: { bn: 'ফারহানা হক', en: 'Farhana Haque' },
        slugs: ['women-and-pregnancy'],
        qualificationLine: 'MBBS, DGO',
        languages: ['bn', 'en'],
        feeFromTaka: 600,
        nextFreeAt: '2026-12-24T10:30:00Z',
        photo: photos.farhana,
        photoSmall: photos.farhanaSmall,
    },
    {
        name: { bn: 'তানভীর আহমেদ', en: 'Tanvir Ahmed' },
        slugs: ['child-health'],
        qualificationLine: 'MBBS, MD (Paediatrics)',
        languages: ['bn', 'en'],
        feeFromTaka: 600,
        nextFreeAt: '2026-12-24T12:00:00Z',
        photoSmall: photos.tanvirSmall,
    },
    {
        name: { bn: 'সাদিয়া ইসলাম', en: 'Sadia Islam' },
        slugs: ['medicine', 'diabetes'],
        qualificationLine: 'MBBS, FCPS (Medicine)',
        languages: ['bn'],
        feeFromTaka: 500,
        nextFreeAt: '2026-12-24T14:15:00Z',
    },
    {
        name: { bn: 'মাহমুদ রহমান', en: 'Mahmud Rahman' },
        slugs: ['heart'],
        qualificationLine: 'MBBS, CCD',
        languages: ['bn', 'en'],
        feeFromTaka: 1200,
        nextFreeAt: '2026-12-25T04:00:00Z',
        photoSmall: photos.mahmudSmall,
    },
    {
        name: { bn: 'শারমিন সুলতানা', en: 'Sharmin Sultana' },
        slugs: ['skin'],
        qualificationLine: 'MBBS, DDV',
        languages: ['bn', 'en'],
        feeFromTaka: 700,
        nextFreeAt: '2026-12-25T11:00:00Z',
        photoSmall: photos.sharminSmall,
    },
    {
        // No free time and no fee: the card says the first and is silent on the second.
        name: { bn: 'কামরুল হাসান', en: 'Kamrul Hasan' },
        slugs: ['medicine'],
        qualificationLine: 'MBBS',
        languages: ['bn'],
        feeFromTaka: null,
        nextFreeAt: null,
        photoSmall: photos.kamrulSmall,
    },
];

const idOf = (index: number) =>
    `6f1c2a40-5b1e-4c3d-9a7e-00000000000${index + 1}`;

function card(index: number, locale: Locale): DoctorCardData {
    const sample = samples[index]!;

    return {
        id: idOf(index),
        name: sample.name[locale],
        title: locale === 'bn' ? 'ডা.' : 'Dr.',
        photoUrl: sample.photo?.pathname ?? sample.photoSmall?.pathname ?? null,
        photoSmallUrl: sample.photoSmall?.pathname ?? null,
        specialities: sample.slugs.map((slug) => nameOf(slug, locale)),
        qualificationLine: sample.qualificationLine,
        bmdcNumber: `SAMPLE-000${index + 1}`,
        languages: sample.languages,
        feeFromTaka: sample.feeFromTaka,
        nextFreeAt: sample.nextFreeAt,
        isSample: true,
    };
}

/** The first `count` sample doctors as a list sends them; also the strip of the home page. */
export function siteDoctorItems(locale: Locale, count = 4): SiteDoctorItem[] {
    return samples.slice(0, count).map((_, index) => ({
        doctor: card(index, locale),
        href: `/${locale}/doctors/${idOf(index)}`,
    }));
}

function doctorFrame(locale: Locale, path: string): SiteFrame {
    const link = (page: string, labelKey: string) => ({
        href: `/${locale}/${page}`,
        labelKey,
    });

    return {
        homeHref: `/${locale}`,
        menu: [
            link('doctors', 'nav.website.find_doctor'),
            link('services', 'nav.website.services'),
            link('how-it-works', 'nav.website.how_it_works'),
            link('faq', 'nav.website.faq'),
            link('for-doctors', 'nav.website.for_doctors'),
            link('perks', 'nav.website.perks'),
            link('blog', 'nav.website.blog'),
        ],
        footer: [
            {
                titleKey: 'nav.footer.legal',
                links: [link('legal/consent', 'nav.footer.consent')],
            },
        ],
        languageHrefs: { bn: `/bn${path}`, en: `/en${path}` },
        signInHref: '/app/sign-in',
        bookHref: `/${locale}/doctors`,
        supportPhone: null,
    };
}

function doctorSeo(locale: Locale, path: string, title: string): SiteSeo {
    return {
        title,
        description: title,
        canonical: `https://dorodi.test/${locale}${path}`,
        robots: 'noindex, nofollow',
        alternates: [],
        ogType: 'website',
        ogImage: 'https://dorodi.test/brand/og-default.png',
        structuredData: null,
    };
}

/** No filter is asked for. */
export const noDoctorFilters: SiteDoctorsPageProps['filters'] = {
    q: null,
    speciality: null,
    language: null,
    sex: null,
    feeMinTaka: null,
    feeMaxTaka: null,
    availableFrom: null,
};

/** The doctor list, full: six doctors and a next page. */
export function siteDoctorsProps(
    locale: Locale,
    changes: Partial<SiteDoctorsPageProps> = {},
): SiteDoctorsPageProps {
    return {
        site: doctorFrame(locale, '/doctors'),
        seo: doctorSeo(
            locale,
            '/doctors',
            locale === 'bn' ? 'ডাক্তার খুঁজুন' : 'Find a doctor',
        ),
        doctors: siteDoctorItems(locale, samples.length),
        listHref: `/${locale}/doctors`,
        filters: noDoctorFilters,
        options: {
            specialities: specialities.map(({ slug, name }) => ({
                slug,
                name: name[locale],
            })),
            languages: ['bn', 'en'],
            sexes: ['female', 'male'],
        },
        availableDays: { first: '2026-12-23', last: '2027-01-22' },
        previousCursor: null,
        nextCursor: 'bmV4dA',
        ...changes,
    };
}

/** One profile with everything the contract can send. */
export function siteDoctorProps(
    locale: Locale,
    changes: Partial<SiteDoctorPageProps['doctor']> = {},
): SiteDoctorPageProps {
    const doctor = card(0, locale);
    const speciality = doctor.specialities[0]!;

    return {
        site: doctorFrame(locale, `/doctors/${doctor.id}`),
        seo: doctorSeo(
            locale,
            `/doctors/${doctor.id}`,
            `${doctor.title} ${doctor.name}`,
        ),
        doctor: {
            ...doctor,
            bio:
                locale === 'bn'
                    ? 'গর্ভকালীন নিয়মিত পরামর্শ আর মেয়েদের সাধারণ সমস্যা নিয়ে কাজ করি।\nআগে রোগীর কথা শুনি, তারপর সহজ বাংলায় বুঝিয়ে বলি।'
                    : 'I work with regular care in pregnancy and the common health problems of women.\nI listen first, then explain in plain words.',
            qualifications: [
                {
                    degree: 'DGO',
                    institute:
                        locale === 'bn'
                            ? 'নমুনা মেডিকেল বিশ্ববিদ্যালয়'
                            : 'Sample Medical University',
                    year: 2018,
                },
                {
                    degree: 'MBBS',
                    institute:
                        locale === 'bn'
                            ? 'নমুনা মেডিকেল কলেজ'
                            : 'Sample Medical College',
                    year: null,
                },
            ],
            fees: [
                { speciality, kind: 'scheduled', mode: 'video', taka: 600 },
                { speciality, kind: 'scheduled', mode: 'audio', taka: 600 },
                { speciality, kind: 'follow_up', mode: 'video', taka: 300 },
                {
                    speciality,
                    kind: 'report_followup',
                    mode: 'audio',
                    taka: 1250,
                },
            ],
            ...changes,
        },
        reviews: null,
        bookHref: '/app',
    };
}

export const siteDoctorFixtures: Record<string, Record<string, unknown>> = {
    doctors: siteDoctorsProps('bn'),
    doctor: siteDoctorProps('bn'),
};
