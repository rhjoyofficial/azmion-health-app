// Fixture props of the website's content pages (home, services, faq, blog, post, legal, CMS page, error)
// for the component tests and the screenshot rounds, in both languages, typed by the page contract.
// Every text here is a sample: no promise of a time, a price or a refund (lead decision G9), and every doctor
// is marked as a sample. Key = the page name under pages/website/. A page of the website never gets
// `sidebar`, `sessionTimeout`, `notices`, `stepUp` or `problem` (plan-WP-10 decision 39).
import type {
    SiteBlogPageProps,
    SiteCmsPageProps,
    SiteContactPageProps,
    SiteDoctorItem,
    SiteEmergencyPageProps,
    SiteErrorPageProps,
    SiteFaqPageProps,
    SiteFrame,
    SiteHomePageProps,
    SiteImageBlock,
    SiteLegalConsentPageProps,
    SiteLegalIndexPageProps,
    SiteLegalPageProps,
    SitePicture,
    SitePostCard,
    SitePostPageProps,
    SiteSeo,
    SiteServicesPageProps,
    SiteTopic,
} from '@/types/site-pages';
import type { Locale } from '@/types/ui-kit';

export type SiteContentProps = {
    home: SiteHomePageProps;
    services: SiteServicesPageProps;
    faq: SiteFaqPageProps;
    blog: SiteBlogPageProps;
    post: SitePostPageProps;
    'legal-index': SiteLegalIndexPageProps;
    'legal-page': SiteLegalPageProps;
    'legal-consent': SiteLegalConsentPageProps;
    'cms-page': SiteCmsPageProps;
    contact: SiteContactPageProps;
    emergency: SiteEmergencyPageProps;
    error: SiteErrorPageProps;
};

/** The file id of sample picture number `n`. */
export const samplePictureId = (n: number) =>
    `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`;

export function samplePicture(n: number): SitePicture {
    const base = `/media/${samplePictureId(n)}`;

    return {
        url: `${base}/960`,
        copies: [
            { url: `${base}/480`, width: 480 },
            { url: `${base}/960`, width: 960 },
        ],
    };
}

const image = (
    n: number,
    alt: string,
    caption: string | null = null,
): SiteImageBlock => ({
    type: 'image',
    ...samplePicture(n),
    width: 1440,
    height: 960,
    alt,
    caption,
    missing: null,
});

const paragraph = (text: string) => ({
    type: 'paragraph' as const,
    spans: [{ text }],
});

const list = (items: string[], ordered = false) => ({
    type: 'list' as const,
    ordered,
    items: items.map((text) => [{ text }]),
});

const heading = (text: string, level: 2 | 3 = 2) => ({
    type: 'heading' as const,
    level,
    text,
});

/** The props of every content page in one language. */
export function siteContentProps(locale: Locale): SiteContentProps {
    const say = (bn: string, en: string) => (locale === 'bn' ? bn : en);
    const at = (path: string) => `/${locale}${path}`;
    const origin = 'https://dorodi.example';

    const frame = (path: string): SiteFrame => ({
        homeHref: at(''),
        menu: [
            { href: at('/doctors'), labelKey: 'nav.website.find_doctor' },
            { href: at('/services'), labelKey: 'nav.website.services' },
            { href: at('/how-it-works'), labelKey: 'nav.website.how_it_works' },
            { href: at('/faq'), labelKey: 'nav.website.faq' },
            { href: at('/for-doctors'), labelKey: 'nav.website.for_doctors' },
            { href: at('/perks'), labelKey: 'nav.website.perks' },
            { href: at('/blog'), labelKey: 'nav.website.blog' },
        ],
        footer: [
            {
                titleKey: 'nav.footer.col.service',
                links: [
                    {
                        href: at('/doctors'),
                        labelKey: 'nav.website.find_doctor',
                    },
                    { href: at('/services'), labelKey: 'nav.website.services' },
                    {
                        href: at('/how-it-works'),
                        labelKey: 'nav.website.how_it_works',
                    },
                ],
            },
            {
                titleKey: 'nav.footer.col.help',
                links: [
                    { href: at('/faq'), labelKey: 'nav.website.faq' },
                    { href: at('/blog'), labelKey: 'nav.website.blog' },
                ],
            },
            {
                titleKey: 'nav.footer.col.legal',
                links: [
                    { href: at('/legal'), labelKey: 'nav.footer.legal' },
                    {
                        href: at('/legal/consent'),
                        labelKey: 'nav.footer.consent',
                    },
                ],
            },
        ],
        languageHrefs: { bn: `/bn${path}`, en: `/en${path}` },
        signInHref: '/app/sign-in',
        bookHref: at('/doctors'),
        supportPhone: null,
    });

    const seo = (
        path: string,
        title: string,
        more: Partial<SiteSeo> = {},
    ): SiteSeo => ({
        title,
        description: say(
            'বাংলাদেশের পরিবারের জন্য টেলিমেডিসিন।',
            'Telemedicine for families in Bangladesh.',
        ),
        canonical: `${origin}${at(path)}`,
        robots: 'noindex, nofollow',
        alternates: [
            { locale: 'bn', href: `${origin}/bn${path}` },
            { locale: 'en', href: `${origin}/en${path}` },
        ],
        ogType: 'website',
        ogImage: `${origin}/brand/og-default.png`,
        structuredData: null,
        ...more,
    });

    const services = [
        {
            slug: 'video-visit',
            title: say('ভিডিওতে ডাক্তার দেখানো', 'See a doctor on video'),
            summary: say(
                'ঘরে বসে ডাক্তারের সাথে মুখোমুখি কথা বলুন।',
                'Talk with a doctor face to face from home.',
            ),
            picture: image(
                2,
                say(
                    'ডেস্কে বসে ভিডিও কলে কথা বলছেন একজন ডাক্তার',
                    'A doctor at a desk on a video call',
                ),
            ),
            points: [
                say(
                    'সুবিধামতো দিন ও সময় বেছে নিন',
                    'Choose a day and time that suits you',
                ),
                say(
                    'আগের রিপোর্ট বা ওষুধের ছবি দেখাতে পারেন',
                    'You can show old reports or a photo of your medicines',
                ),
                say(
                    'পরামর্শের পরে প্রেসক্রিপশন অ্যাপে থাকে',
                    'Your prescription stays in the app after the visit',
                ),
            ],
        },
        {
            slug: 'audio-call',
            title: say('অডিও কলে পরামর্শ', 'Advice on an audio call'),
            summary: say(
                'নেট দুর্বল হলে শুধু কথা বলেও ডাক্তার দেখাতে পারেন।',
                'When the network is weak, you can speak with a doctor by voice alone.',
            ),
            picture: image(
                3,
                say(
                    'ট্রেনে বসে ফোনে কথা বলছেন একজন বয়স্ক মানুষ',
                    'An older man on the phone in a train',
                ),
            ),
            points: [
                say(
                    'সাধারণ ফোনেও কথা শোনা যায় পরিষ্কার',
                    'Clear sound on a simple phone too',
                ),
                say('কম ডেটা খরচ হয়', 'Uses less data'),
            ],
        },
        {
            slug: 'family',
            title: say('পরিবারের জন্য', 'For your family'),
            summary: say(
                'সন্তান বা বাবা-মায়ের জন্য আপনার অ্যাকাউন্ট থেকেই বুক করুন।',
                'Book for a child or a parent from your own account.',
            ),
            picture: image(
                4,
                say(
                    'গ্রামের বাড়ির উঠানে শিশু কোলে একটি পরিবার',
                    'A family with a baby in a village yard',
                ),
            ),
            points: [
                say(
                    'প্রত্যেকের তথ্য আলাদা থাকে',
                    'Each person has a separate record',
                ),
                say(
                    'কে কোন তথ্য দেখবেন, আপনি ঠিক করেন',
                    'You decide who may see which record',
                ),
            ],
        },
    ];

    const questionTopics = [
        {
            title: say('ডাক্তার দেখানো', 'Seeing a doctor'),
            questions: [
                {
                    question: say(
                        'নেট দুর্বল হলে কী হবে?',
                        'What if my network is weak?',
                    ),
                    answer: say(
                        'কলটি অডিওতে চলতে পারে। চাইলে শুরু থেকেই অডিও কল বেছে নিতে পারেন।',
                        'The call can go on as audio. You can also choose an audio call from the start.',
                    ),
                },
                {
                    question: say(
                        'বাবা-মায়ের জন্য কি আমি বুক করতে পারব?',
                        'Can I book for my parents?',
                    ),
                    answer: say(
                        'হ্যাঁ। আপনার অ্যাকাউন্টে পরিবারের সদস্য যোগ করে তাঁদের জন্য বুক করুন।',
                        'Yes. Add your family members to your account and book for them.',
                    ),
                },
                {
                    question: say(
                        'জরুরি অবস্থায় কী করব?',
                        'What do I do in an emergency?',
                    ),
                    answer: say(
                        'অপেক্ষা করবেন না। 999 নম্বরে কল করুন বা কাছের হাসপাতালে যান।',
                        'Do not wait. Call 999 or go to the nearest hospital.',
                    ),
                },
            ],
        },
        {
            title: say('প্রেসক্রিপশন', 'Prescriptions'),
            questions: [
                {
                    question: say(
                        'প্রেসক্রিপশন কোথায় পাব?',
                        'Where do I find my prescription?',
                    ),
                    answer: say(
                        'পরামর্শের পরে অ্যাপে আপনার রেকর্ডের মধ্যে প্রেসক্রিপশন থাকবে।',
                        'After the visit it is in the app, among your records.',
                    ),
                },
            ],
        },
        {
            title: say('তথ্যের নিরাপত্তা', 'Your information'),
            questions: [
                {
                    question: say(
                        'আমার রিপোর্ট কে দেখতে পাবেন?',
                        'Who can see my reports?',
                    ),
                    answer: say(
                        'আপনি এবং আপনি যাঁকে অনুমতি দেবেন, শুধু তাঁরা।',
                        'You, and only the people you allow.',
                    ),
                },
                {
                    question: say(
                        'আমি কি নিজের তথ্য মুছতে পারি?',
                        'Can I delete my information?',
                    ),
                    answer: say(
                        'অ্যাপের সেটিংস থেকে অ্যাকাউন্ট মুছে ফেলার অনুরোধ করতে পারেন।',
                        'You can ask for your account to be deleted in the settings of the app.',
                    ),
                },
            ],
        },
    ].map((topic) => ({
        title: topic.title,
        questions: topic.questions.map(({ question, answer }) => ({
            question,
            answer: [{ text: answer }],
        })),
    }));

    const topics: SiteTopic[] = (
        [
            ['child', 'শিশু', 'Children'],
            ['diabetes', 'ডায়াবেটিস', 'Diabetes'],
            ['mother', 'মায়ের স্বাস্থ্য', 'Health of mothers'],
            ['older-people', 'বয়স্কদের যত্ন', 'Care of older people'],
        ] as const
    ).map(([slug, bn, en]) => ({
        slug,
        name: say(bn, en),
        href: at(`/blog?topic=${slug}`),
    }));

    const posts: SitePostCard[] = (
        [
            [
                'child-fever',
                'শিশুর জ্বর: ঘরে কী করবেন',
                'Fever in a child: what to do at home',
                'কখন ঘরে যত্ন নেবেন, আর কখন ডাক্তার দেখাবেন।',
                'When to care at home, and when to see a doctor.',
                '2026-12-20',
            ],
            [
                'diabetes-food',
                'ডায়াবেটিসে প্রতিদিনের খাবার',
                'Everyday food with diabetes',
                'ভাত, রুটি ও ফল: কোনটা কতটুকু, তা নিয়ে সহজ কথা।',
                'Rice, bread and fruit: simple words on how much.',
                '2026-12-18',
            ],
            [
                'medicine-time',
                'ওষুধ সময়মতো খাওয়ার সহজ উপায়',
                'Easy ways to take medicine on time',
                'একটি তালিকা আর একটি বাক্স থাকলেই কাজ সহজ হয়।',
                'A list and a box make it easier.',
                '2026-12-15',
            ],
            [
                'older-walk',
                'বয়স্কদের জন্য হাঁটা',
                'Walking for older people',
                'প্রতিদিন অল্প হাঁটা দিয়ে শুরু করুন।',
                'Start with a short walk each day.',
                '2026-12-12',
            ],
            [
                'clean-water',
                'পরিষ্কার পানি, কম পেটের অসুখ',
                'Clean water, fewer stomach problems',
                null,
                null,
                '2026-12-09',
            ],
            [
                'mother-rest',
                'মায়ের বিশ্রাম কেন দরকার',
                'Why a mother needs rest',
                'সন্তান জন্মের পরে নিজের যত্নও জরুরি।',
                'After a birth, care for yourself matters too.',
                '2026-12-06',
            ],
            [
                'ask-pharmacist',
                'ওষুধ কেনার সময় যা জিজ্ঞেস করবেন',
                'What to ask when you buy medicine',
                'চারটি প্রশ্ন লিখে নিয়ে যান।',
                'Take four questions with you on paper.',
                '2026-12-03',
            ],
            [
                'winter-cough',
                'শীতে কাশি',
                'Coughs in winter',
                'ধুলা থেকে দূরে থাকুন, গরম পানি খান।',
                'Keep away from dust and drink warm water.',
                '2026-11-29',
            ],
            [
                'reports-ready',
                'ডাক্তার দেখানোর আগে রিপোর্ট গুছিয়ে নিন',
                'Get your reports ready before a visit',
                'তারিখ অনুযায়ী সাজিয়ে রাখলে কথা বলা সহজ হয়।',
                'Sorted by date, they make the talk easier.',
                '2026-11-26',
            ],
            [
                'sleep-well',
                'ভালো ঘুমের জন্য',
                'For a good sleep',
                'ঘুমের আগে ফোন দূরে রাখুন।',
                'Keep the phone away before you sleep.',
                '2026-11-22',
            ],
        ] as const
    ).map(([slug, bn, en, bnLine, enLine, publishedOn], index) => ({
        title: say(bn, en),
        summary: bnLine === null ? null : say(bnLine, enLine),
        href: at(`/blog/${slug}`),
        publishedOn,
        // The last ones have none: a card without a picture stands beside cards with one.
        picture: index < 7 ? samplePicture(11 + index) : null,
    }));

    const doctors: SiteDoctorItem[] = (
        [
            [
                'তানভীর আহমেদ',
                'Tanvir Ahmed',
                'মেডিসিন',
                'Medicine',
                'MBBS, FCPS',
                500,
            ],
            [
                'নুসরাত জাহান',
                'Nusrat Jahan',
                'শিশু',
                'Child health',
                'MBBS, DCH',
                600,
            ],
            [
                'ফারহানা ইসলাম',
                'Farhana Islam',
                'স্ত্রীরোগ',
                'Gynaecology',
                'MBBS, MS',
                700,
            ],
            ['কামরুল হাসান', 'Kamrul Hasan', 'চর্ম', 'Skin', 'MBBS, DDV', 550],
        ] as const
    ).map(([bn, en, bnField, enField, qualificationLine, fee], index) => {
        const id = samplePictureId(101 + index);

        return {
            doctor: {
                id,
                name: say(bn, en),
                title: say('ডা.', 'Dr.'),
                photoUrl: null,
                photoSmallUrl: null,
                specialities: [say(bnField, enField)],
                qualificationLine,
                bmdcNumber: `SAMPLE-${index + 1}`,
                languages: ['bn', 'en'],
                feeFromTaka: fee,
                nextFreeAt:
                    index === 3 ? null : `2026-12-2${4 + index}T11:00:00Z`,
                isSample: true,
            },
            href: at(`/doctors/${id}`),
        };
    });

    const homeTitle = say(
        'ঘরে বসেই ডাক্তারের সাথে কথা বলুন',
        'Talk with a doctor from your home',
    );
    const steps = [
        say('ফোন নম্বর দিয়ে সাইন ইন করুন', 'Sign in with your phone number'),
        say('ডাক্তার ও সময় বেছে নিন', 'Choose a doctor and a time'),
        say('ভিডিও বা অডিও কলে কথা বলুন', 'Talk on a video or audio call'),
    ];
    const postTitle = posts[0]!.title;
    const privacy = say('গোপনীয়তা নীতি', 'Privacy policy');

    return {
        home: {
            site: frame(''),
            seo: seo('', homeTitle),
            hero: {
                headline: homeTitle,
                subline: say(
                    'আপনার ও পরিবারের জন্য ভিডিও বা অডিও কলে ডাক্তারের পরামর্শ, বাংলায়।',
                    'Advice from a doctor by video or audio call, for you and your family.',
                ),
                picture: {
                    ...samplePicture(1),
                    alt: say(
                        'বাড়িতে বসে ট্যাবলেটে ডাক্তারের সাথে ভিডিও কল',
                        'A video call with a doctor on a tablet at home',
                    ),
                },
            },
            actions: { findDoctor: at('/doctors'), seeDoctorNow: '/app' },
            howItWorks: { steps, href: at('/how-it-works') },
            services: {
                items: services.map(({ slug, title, summary }) => ({
                    title,
                    summary,
                    href: at(`/services#${slug}`),
                })),
                href: at('/services'),
            },
            doctors,
            perks: {
                title: say('আমাদের সাথে থাকার সুবিধা', 'The good of staying with us'),
                summary: say(
                    'নিয়মিত ব্যবহারে যেসব সুবিধা পাবেন, এক পাতায় দেখুন।',
                    'What you get as a regular user, on one page.',
                ),
                href: at('/perks'),
            },
            questions: {
                items: questionTopics[0]!.questions,
                href: at('/faq'),
            },
            videosHref: at('/videos'),
            apps: { android: null, ios: null },
            posts: { items: posts.slice(0, 3), href: at('/blog') },
        },
        services: {
            site: frame('/services'),
            seo: seo('/services', say('আমাদের সেবা', 'Services')),
            intro: {
                title: say('আমাদের সেবা', 'Services'),
                summary: say(
                    'ভিডিও বা অডিওতে ডাক্তার দেখান, নিজের ও পরিবারের জন্য।',
                    'See a doctor by video or audio, for you and your family.',
                ),
                blocks: [],
            },
            services: services.map(
                ({ slug, title, summary, picture, points }) => ({
                    slug,
                    title,
                    summary,
                    blocks: [picture, list(points)],
                }),
            ),
        },
        faq: {
            site: frame('/faq'),
            seo: seo('/faq', say('প্রশ্ন ও উত্তর', 'Questions and answers')),
            topics: questionTopics,
        },
        blog: {
            site: frame('/blog'),
            seo: seo('/blog', say('স্বাস্থ্য পরামর্শ', 'Health blog')),
            posts,
            topics,
            currentTopic: null,
            allHref: at('/blog'),
            olderHref: at('/blog?cursor=sleep-well'),
            newestHref: null,
        },
        post: {
            site: frame('/blog/child-fever'),
            seo: seo('/blog/child-fever', postTitle, { ogType: 'article' }),
            title: postTitle,
            publishedOn: '2026-12-20',
            topics: topics.slice(0, 1),
            blocks: [
                image(
                    11,
                    say(
                        'শিশুকে কোলে নিয়ে একজন মা',
                        'A mother with her child in her arms',
                    ),
                ),
                paragraph(
                    say(
                        'শিশুর জ্বর হলে মা-বাবা ভয় পান। বেশির ভাগ সময় বিশ্রাম আর যত্নেই শিশু ভালো হয়ে ওঠে।',
                        'A fever in a child frightens parents. Most of the time rest and care are enough.',
                    ),
                ),
                heading(say('ঘরে যা করবেন', 'What to do at home')),
                list([
                    say(
                        'শিশুকে বারবার পানি বা বুকের দুধ দিন',
                        'Give water or breast milk often',
                    ),
                    say(
                        'হালকা কাপড় পরিয়ে রাখুন',
                        'Dress the child in light clothes',
                    ),
                    say(
                        'জ্বর মেপে সময়সহ লিখে রাখুন',
                        'Measure the fever and write down the time',
                    ),
                ]),
                heading(say('যখন দেরি করবেন না', 'When not to wait')),
                paragraph(
                    say(
                        'শিশু নিস্তেজ হয়ে গেলে, খেতে না পারলে বা শ্বাস নিতে কষ্ট হলে সাথে সাথে হাসপাতালে নিন।',
                        'Go to a hospital at once when the child is limp, cannot drink or has trouble breathing.',
                    ),
                ),
                {
                    type: 'callout',
                    tone: 'info',
                    spans: [
                        {
                            text: say(
                                'ওষুধের মাত্রা নিজে ঠিক করবেন না, ডাক্তারের কাছে জেনে নিন।',
                                'Do not decide a dose yourself, ask a doctor.',
                            ),
                        },
                    ],
                },
            ],
            healthNote: say(
                'এই লেখা সাধারণ তথ্যের জন্য, চিকিৎসার বদলে নয়।',
                'This text is general information. It does not replace treatment.',
            ),
        },
        'legal-index': {
            site: frame('/legal'),
            seo: seo('/legal', say('আইনি তথ্য', 'Legal information')),
            pages: [
                { title: privacy, href: at('/legal/privacy') },
                {
                    title: say('ব্যবহারের শর্ত', 'Terms of use'),
                    href: at('/legal/terms'),
                },
            ],
            consent: {
                titles: [
                    say('ব্যবহারের শর্ত', 'Terms of use'),
                    say(
                        'স্বাস্থ্য তথ্য রাখার সম্মতি',
                        'Consent to keep health records',
                    ),
                ],
                href: at('/legal/consent'),
            },
        },
        'legal-page': {
            site: frame('/legal/privacy'),
            seo: seo('/legal/privacy', privacy),
            title: privacy,
            isDraft: true,
            blocks: [
                heading(say('1. আমরা কোন তথ্য রাখি', '1. What we keep')),
                paragraph(
                    say(
                        'আপনার নাম, ফোন নম্বর এবং আপনি নিজে যে স্বাস্থ্য তথ্য দেন।',
                        'Your name, your phone number and the health information you give us.',
                    ),
                ),
                heading(say('2. কেন রাখি', '2. Why we keep it')),
                paragraph(
                    say(
                        'ডাক্তার যাতে আপনার আগের কথা জেনে পরামর্শ দিতে পারেন।',
                        'So that a doctor knows what came before and can advise you.',
                    ),
                ),
                heading(say('3. কে দেখতে পারেন', '3. Who can see it')),
                list([
                    say('আপনি নিজে', 'You'),
                    say('যে ডাক্তারকে আপনি দেখাচ্ছেন', 'The doctor you are seeing'),
                    say('যাঁকে আপনি অনুমতি দেন', 'Anyone you allow'),
                ]),
                heading(say('4. আপনার অধিকার', '4. Your rights')),
                paragraph(
                    say(
                        'আপনি নিজের তথ্য দেখতে, ঠিক করতে এবং মুছে ফেলার অনুরোধ করতে পারেন।',
                        'You may see and correct your information, and ask for it to be deleted.',
                    ),
                ),
            ],
        },
        'legal-consent': {
            site: frame('/legal/consent'),
            seo: seo('/legal/consent', say('সম্মতিপত্র', 'Consent texts')),
            texts: [
                {
                    title: say('ব্যবহারের শর্ত', 'Terms of use'),
                    version: 2,
                    paragraphs: [
                        say(
                            'অ্যাকাউন্ট খোলার আগে এই শর্তগুলো পড়ে নিন।',
                            'Please read these terms before you open an account.',
                        ),
                        say(
                            'জরুরি অবস্থার জন্য এই সেবা নয়। তখন 999 নম্বরে কল করুন।',
                            'This service is not for emergencies. Call 999 then.',
                        ),
                    ],
                    isDraft: true,
                },
                {
                    title: say(
                        'স্বাস্থ্য তথ্য রাখার সম্মতি',
                        'Consent to keep health records',
                    ),
                    version: 1,
                    paragraphs: [
                        say(
                            'আমার দেওয়া স্বাস্থ্য তথ্য আমার চিকিৎসার জন্য রাখা যাবে।',
                            'The health information I give may be kept for my treatment.',
                        ),
                    ],
                    isDraft: false,
                },
            ],
        },
        'cms-page': {
            site: frame('/how-it-works'),
            seo: seo('/how-it-works', say('কীভাবে কাজ করে', 'How it works')),
            title: say('কীভাবে কাজ করে', 'How it works'),
            summary: say(
                'ফোন নম্বর থাকলেই চলবে। পাসওয়ার্ড লাগবে না।',
                'A phone number is enough. You need no password.',
            ),
            blocks: [
                list(steps, true),
                heading(say('কথা বলার আগে', 'Before you talk')),
                image(
                    5,
                    say(
                        'হাতে ফোন নিয়ে বসে আছেন একজন নারী',
                        'A woman sitting with a phone in her hand',
                    ),
                    say('শান্ত একটি জায়গা বেছে নিন।', 'Choose a quiet place.'),
                ),
                paragraph(
                    say(
                        'আগের প্রেসক্রিপশন, রিপোর্ট আর এখন যে ওষুধ খান সেগুলো কাছে রাখুন।',
                        'Keep old prescriptions, reports and the medicines you take now near you.',
                    ),
                ),
                {
                    type: 'callout',
                    tone: 'info',
                    spans: [
                        {
                            text: say(
                                'নেট দুর্বল হলে অডিও কলে কথা বলতে পারেন।',
                                'When the network is weak you can talk by audio.',
                            ),
                        },
                    ],
                },
                {
                    type: 'button',
                    label: say('ডাক্তার খুঁজুন', 'Find a doctor'),
                    href: at('/doctors'),
                },
            ],
            doctorSignUpHref: null,
        },
        contact: {
            site: frame('/contact'),
            seo: seo('/contact', say('যোগাযোগ', 'Contact')),
            token: 'token-1',
            topics: [
                'question',
                'complaint',
                'shown_in_video',
                'my_data',
                'other',
            ],
            topic: null,
            video: null,
            company: {
                name: say('নমুনা কোম্পানি', 'Sample company'),
                address: say('রোড ১, ঢাকা', 'Road 1, Dhaka'),
                email: 'help@dorodi.example',
            },
            phone: '09612-345678',
            sendUrl: at('/contact'),
            emergencyUrl: at('/emergency'),
            complaintsUrl: '/app/complaints',
        },
        emergency: {
            site: frame('/emergency'),
            seo: seo('/emergency', say('জরুরি সাহায্য', 'Emergency help')),
            helplines: [
                {
                    name: say('স্বাস্থ্য বাতায়ন', 'Health line'),
                    number: '16263',
                    available: say('দিনরাত', 'Day and night'),
                },
            ],
            hospitals: [
                {
                    name: say('নমুনা জেলা হাসপাতাল', 'Sample district hospital'),
                    kind: 'government',
                    phone: '+8801711000095',
                    address: say('হাসপাতাল রোড', 'Hospital Road'),
                    hasEmergency: true,
                    lat: '23.70',
                    lng: '90.40',
                },
                {
                    name: say('নমুনা ক্লিনিক', 'Sample clinic'),
                    kind: 'private',
                    phone: null,
                    address: null,
                    hasEmergency: false,
                    lat: null,
                    lng: null,
                },
            ],
            districts: [{ id: 'd-1', name: say('ঢাকা', 'Dhaka') }],
            upazilas: [{ id: 'u-1', name: say('সাভার', 'Savar') }],
            district: 'd-1',
            upazila: 'u-1',
        },
        error: {
            site: { ...frame(''), languageHrefs: { bn: '/bn', en: '/en' } },
            seo: seo('', say('পাতাটি খুঁজে পাওয়া যায়নি', 'Page not found'), {
                canonical: null,
                alternates: [],
            }),
            status: 404,
        },
    };
}

/** The Bangla props by page name, for the tests that walk through every page of the website. */
export const siteContentFixtures: Record<
    string,
    Record<string, unknown>
> = siteContentProps('bn');
