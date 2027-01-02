// Fixture props of the two public video pages (plan-WP-10 decision 24) for the component tests and the screenshot
// rounds, in both languages, typed by the contract: a full list, no video at all, none in this language only, nothing
// found, one video without a cover, one with a doctor as publisher. Every title says it is a sample.
import type {
    SiteVideoCard,
    SiteVideoPageProps,
    SiteVideosPageProps,
} from '@/types/site-videos';
import type { Locale } from '@/types/ui-kit';
import { siteContentProps } from './site-fixtures-content';

/** The address a real page gets starts with /media/video-covers/; here it is the sample cover of the database. */
const covers = Object.values(
    import.meta.glob<string>(
        '../../../../database/sample/data/videos/cover-*.png',
        { eager: true, query: '?url', import: 'default' },
    ),
);

export const sampleVideoId = (n: number) =>
    `00000000-0000-4000-9000-${String(n).padStart(12, '0')}`;

const picture = (n: number) => {
    const url = covers[n % covers.length] ?? '/cover.png';

    return { url, copies: [{ url, width: 960 }] };
};

/** `count` cards; the third has no cover, the second a doctor as publisher and the fourth no topic. */
export function siteVideoCards(locale: Locale, count = 12): SiteVideoCard[] {
    const say = (bn: string, en: string) => (locale === 'bn' ? bn : en);
    const titles = [
        say('নমুনা: ডায়াবেটিস কী', 'Sample: what diabetes is'),
        say(
            'নমুনা: রক্তচাপ কীভাবে মাপা হয়, যন্ত্রটি কীভাবে ধরতে হয় আর সংখ্যাগুলো কীভাবে পড়তে হয়',
            'Sample: how blood pressure is measured, how to hold the device and how to read the numbers it shows',
        ),
        say('নমুনা: শিশুর টিকার কার্ড চেনা', 'Sample: the vaccine card of a child'),
        say('নমুনা: ঋতুর শাকসবজি', 'Sample: vegetables of the season'),
    ];

    return Array.from({ length: count }, (_, index) => ({
        title: titles[index % titles.length]! + (index < 4 ? '' : ` ${index}`),
        href: `/${locale}/videos/${sampleVideoId(index + 1)}`,
        seconds: [245, 65, 3725, 20][index % 4]!,
        publishedOn: `2026-12-${String(22 - index).padStart(2, '0')}`,
        publisher:
            index === 1
                ? {
                      name: say(
                          'ডা. ফারহানা হক (নমুনা)',
                          'Dr. Farhana Haque (Sample)',
                      ),
                      bmdcNumber: 'SAMPLE-A-00001',
                  }
                : { name: say('দরদী', 'Dorodi'), bmdcNumber: null },
        topic: index === 3 ? null : say('ডায়াবেটিস', 'Diabetes'),
        picture: index === 2 ? null : picture(index),
    }));
}

const frameOf = (locale: Locale, path: string) => ({
    ...siteContentProps(locale).blog.site,
    languageHrefs: { bn: `/bn${path}`, en: `/en${path}` },
});

export function siteVideosProps(
    locale: Locale,
    changes: Partial<SiteVideosPageProps> = {},
): SiteVideosPageProps {
    const say = (bn: string, en: string) => (locale === 'bn' ? bn : en);

    return {
        site: frameOf(locale, '/videos'),
        seo: {
            ...siteContentProps(locale).blog.seo,
            title: say('স্বাস্থ্য ভিডিও', 'Health videos'),
            canonical: `https://dorodi.example/${locale}/videos`,
        },
        videos: siteVideoCards(locale),
        topics: [
            { key: 'diabetes', name: say('ডায়াবেটিস', 'Diabetes') },
            { key: 'blood_pressure', name: say('রক্তচাপ', 'Blood pressure') },
            { key: 'child_health', name: say('শিশুর স্বাস্থ্য', 'Child health') },
            { key: 'nutrition', name: say('পুষ্টি', 'Nutrition') },
        ],
        filters: { q: null, topic: null },
        listHref: `/${locale}/videos`,
        olderCursor: sampleVideoId(12),
        laterPage: false,
        otherLanguageHref: `/${locale === 'bn' ? 'en' : 'bn'}/videos`,
        blogHref: `/${locale}/blog`,
        signedInHref: null,
        healthNote: say(
            'এটি সাধারণ তথ্য, ব্যক্তিগত চিকিৎসা পরামর্শ নয়।',
            'General information, not personal medical advice.',
        ),
        empty: false,
        ...changes,
    };
}

/** No public video in this language: nothing to search, and the way to what there is. */
export const noVideos = {
    videos: [],
    topics: [],
    olderCursor: null,
    empty: true,
} satisfies Partial<SiteVideosPageProps>;

export function siteVideoProps(
    locale: Locale,
    changes: Partial<SiteVideoPageProps> = {},
): SiteVideoPageProps {
    const say = (bn: string, en: string) => (locale === 'bn' ? bn : en);
    const [video, ...more] = siteVideoCards(locale, 9);
    const { title, seconds, publishedOn, publisher, picture: cover } = video!;

    return {
        site: { ...frameOf(locale, '/videos') },
        seo: {
            ...siteContentProps(locale).blog.seo,
            title,
            canonical: `https://dorodi.example${video!.href}`,
            alternates: [],
            ogType: 'video.other',
        },
        title,
        publisher,
        topic: {
            name: say('ডায়াবেটিস', 'Diabetes'),
            href: `/${locale}/videos?topic=diabetes`,
        },
        publishedOn,
        captionsUrl: null,
        seconds,
        healthNote: siteVideosProps(locale).healthNote,
        description: say(
            'নমুনা ভিডিও, শুধু পরীক্ষার জন্য।\nছবিতে একটি কার্ড আর একটি চলন্ত দাগ দেখা যায়।',
            'A sample video, for testing only.\nIt shows a card and a moving bar.',
        ),
        picture: cover,
        bytes: { standard: 56_250_000, lowData: 6_750_000 },
        more,
        listHref: `/${locale}/videos`,
        ...changes,
    };
}
