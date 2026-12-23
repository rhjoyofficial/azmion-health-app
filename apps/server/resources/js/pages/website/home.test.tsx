// WB-01, the home page (plan-WP-10 decision 18, lead decisions G1 to G4 and K6).
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import Home from './home';

describeSitePage(Home, 'home');

const props = siteContentProps('en').home;
const headings = () =>
    main()
        .getAllByRole('heading', { level: 2 })
        .map((heading) => heading.textContent);

const ALL = [
    'How it works',
    'Services',
    'Our doctors',
    props.perks!.title,
    'Get the app',
    'Questions and answers',
    'Health videos',
    'Health blog',
];

describe('the sections', () => {
    it('stand in the order of the lead decision G2', () => {
        showSitePage(Home, 'home');

        expect(headings()).toEqual(ALL);
    });

    it.each([
        ['howItWorks', null, 'How it works'],
        ['services', null, 'Services'],
        ['doctors', [], 'Our doctors'],
        ['perks', null, props.perks!.title],
        ['questions', null, 'Questions and answers'],
        ['videosHref', null, 'Health videos'],
        ['posts', null, 'Health blog'],
    ] as const)('%s: without data the section is away', (key, value, title) => {
        showSitePage(Home, 'home', { props: { [key]: value } });

        expect(headings()).toEqual(ALL.filter((heading) => heading !== title));
    });

    it('each opens the whole of it with a real link', () => {
        showSitePage(Home, 'home');

        for (const [name, href] of [
            ['See every step', '/en/how-it-works'],
            ['See all services', '/en/services'],
            ['See all doctors', '/en/doctors'],
            ['See the perks', '/en/perks'],
            ['See all questions', '/en/faq'],
            ['Health videos', '/en/videos'],
            ['See all posts', '/en/blog'],
        ]) {
            expect(main().getByRole('link', { name })).toHaveAttribute(
                'href',
                href,
            );
        }
        expect(
            main().getByRole('link', { name: props.services!.items[1]!.title }),
        ).toHaveAttribute('href', '/en/services#audio-call');
    });

    it('the steps are an ordered list', () => {
        showSitePage(Home, 'home');
        const list = screen
            .getByText(props.howItWorks!.steps[0]!)
            .closest('ol')!;

        expect(within(list).getAllByRole('listitem')).toHaveLength(3);
    });

    it('the first question is open, the others are closed', () => {
        showSitePage(Home, 'home');
        const [first, second] = props.questions!.items;

        expect(
            screen.getByRole('button', { name: first!.question }),
        ).toHaveAttribute('aria-expanded', 'true');
        expect(
            screen.getByRole('button', { name: second!.question }),
        ).toHaveAttribute('aria-expanded', 'false');
    });
});

describe('the hero', () => {
    it('two buttons; its photo comes first, with words for who cannot see it', () => {
        showSitePage(Home, 'home');
        const photo = screen.getByRole('img', {
            name: props.hero!.picture!.alt,
        });

        expect(
            main().getByRole('link', { name: 'Find a doctor' }),
        ).toHaveAttribute('href', '/en/doctors');
        expect(
            main().getByRole('link', { name: 'How it works' }),
        ).toHaveAttribute('href', '/en/how-it-works');
        expect(photo).toHaveAttribute('loading', 'eager');
        expect(photo.getAttribute('srcset')).toContain(' 480w, ');
    });

    it('"See a doctor now" only while there is a queue to go to (K6)', () => {
        const { unmount } = showSitePage(Home, 'home');
        expect(screen.queryByText('See a doctor now')).toBeNull();
        unmount();

        showSitePage(Home, 'home', {
            props: {
                actions: {
                    findDoctor: '/en/doctors',
                    seeDoctorNow: '/app/now',
                },
            },
        });
        expect(
            screen.getByRole('link', { name: 'See a doctor now' }),
        ).toHaveAttribute('href', '/app/now');
    });

    it('while no home page is live: the brand and its line', () => {
        const { container } = showSitePage(Home, 'home', {
            props: { hero: null },
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Dorodi',
        );
        expect(
            main().getByText(/^Telemedicine for families in Bangladesh/),
        ).toBeVisible();
        expect(container.querySelector('main img[loading="eager"]')).toBeNull();
    });
});

it('the call to 999 stands in the page, right under the hero (G3)', () => {
    showSitePage(Home, 'home');
    const call = main().getByRole('link', { name: 'Call 999' });

    expect(call).toHaveAttribute('href', 'tel:999');
    expect(
        call.compareDocumentPosition(
            main().getByRole('heading', { name: 'How it works' }),
        ) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
});

describe('get the app', () => {
    it('without an address: "Coming soon" twice, and no link', () => {
        showSitePage(Home, 'home');

        expect(screen.getAllByText('Coming soon')).toHaveLength(2);
        expect(screen.queryByRole('link', { name: /Android app/ })).toBeNull();
        expect(screen.queryByRole('link', { name: /iPhone app/ })).toBeNull();
    });

    it('with an address: a link to the store', () => {
        showSitePage(Home, 'home', {
            props: {
                apps: {
                    android: 'https://play.google.com/store/apps/details?id=x',
                    ios: null,
                },
            },
        });

        expect(
            screen.getByRole('link', { name: 'Android app' }),
        ).toHaveAttribute(
            'href',
            'https://play.google.com/store/apps/details?id=x',
        );
        expect(screen.getAllByText('Coming soon')).toHaveLength(1);
    });
});

it('low data: a post without a small copy has no picture', () => {
    showSitePage(Home, 'home', {
        props: {
            hero: { ...props.hero!, picture: null },
            posts: {
                ...props.posts!,
                items: props.posts!.items.map((post) => ({
                    ...post,
                    picture: null,
                })),
            },
        },
    });

    expect(main().queryAllByRole('img')).toEqual([]);
    expect(document.querySelectorAll('main img')).toHaveLength(0);
});
