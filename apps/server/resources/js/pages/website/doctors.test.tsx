// WB-04, the doctor list (plan-WP-10 decisions 8, 28, 30, 32; lead decisions T2, G9): what the page shows for
// each state of its props, and what the search, the chips and the paging ask the server for.
import { router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import {
    noDoctorFilters,
    siteDoctorsProps,
} from '@/kit/test/site-fixtures-doctors';
import { siteProps } from '@/kit/test/site-props';
import type { SiteDoctorsPageProps } from '@/types/site-pages';
import Doctors from './doctors';

type Locale = 'bn' | 'en';

function show(
    changes: Partial<SiteDoctorsPageProps> = {},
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
        `/${locale}/doctors`,
    );

    return renderKit(<Doctors {...siteDoctorsProps(locale, changes)} />, {
        locale,
    });
}

const asked: SiteDoctorsPageProps['filters'] = {
    q: 'Rahima',
    speciality: 'skin',
    language: 'en',
    sex: 'female',
    feeMinTaka: 300,
    feeMaxTaka: 1200,
    availableFrom: '2026-12-26',
};

const main = () => within(screen.getByRole('main'));
const form = () => screen.getByRole<HTMLFormElement>('search');
const cards = () => main().queryAllByRole('article');

/** The query a link opens, name by name. */
function queryOf(link: HTMLElement): Record<string, string> {
    const url = new URL(link.getAttribute('href')!, 'https://dorodi.test');
    expect(url.pathname).toBe('/en/doctors');

    return Object.fromEntries(url.searchParams);
}

/** What the browser would send with the form, without the empty fields. */
const sent = () =>
    Object.fromEntries(
        [...new FormData(form())].filter(([, value]) => value !== ''),
    );

const press = (name: string) =>
    fireEvent.click(main().getByRole('button', { name }));
const type = (label: string, value: string) =>
    fireEvent.change(main().getByLabelText(label), { target: { value } });
const lastVisit = () => {
    const call = vi.mocked(router).get.mock.calls.at(-1)!;

    return { href: call[0], query: call[1], options: call[2]! };
};

beforeEach(() => {
    vi.mocked(router).get.mockClear();
});

afterEach(() => {
    document.documentElement.classList.remove('dark');
});

describe.each([
    ['bn', 'light'],
    ['en', 'light'],
    ['bn', 'dark'],
    ['en', 'dark'],
] as const)('the doctor list, %s, %s', (locale, theme) => {
    beforeEach(() => {
        document.documentElement.classList.toggle('dark', theme === 'dark');
    });

    it('full: one h1, each doctor under it with a link to the profile', async () => {
        const { container } = show({}, { locale, prefs: { theme } });
        const words = messagesFor(locale);

        expect(
            screen
                .getAllByRole('heading', { level: 1 })
                .map((h) => h.textContent),
        ).toEqual([words['site.doctors.heading']]);
        const { doctors } = siteDoctorsProps(locale);
        expect(cards()).toHaveLength(doctors.length);
        for (const { doctor, href } of doctors) {
            const heading = main().getByRole('heading', {
                level: 3,
                name: `${doctor.title} ${doctor.name}`,
            });
            expect(within(heading).getByRole('link')).toHaveAttribute(
                'href',
                href,
            );
        }
        // Every sample doctor says so (decision 30).
        expect(main().getAllByText(words['data.doctor.sample']!)).toHaveLength(
            doctors.length,
        );
        await expectNoAxeViolations(container);
    });

    it.each([
        ['no match', { doctors: [], filters: asked, nextCursor: null }],
        ['being prepared', { doctors: [], nextCursor: null }],
        ['filtered', { filters: asked, previousCursor: 'cHJldg' }],
    ])('%s passes axe', async (_, changes) => {
        const { container } = show(changes, { locale, prefs: { theme } });

        await expectNoAxeViolations(container);
    });
});

describe('the form', () => {
    it('is a plain GET form of the list with the names the server reads', () => {
        show({ filters: asked });

        expect(form()).toHaveAttribute('method', 'get');
        expect(form()).toHaveAttribute('action', '/en/doctors');
        expect(sent()).toEqual({
            q: 'Rahima',
            'filter[speciality]': 'skin',
            'filter[language]': 'en',
            'filter[sex]': 'female',
            'filter[fee_min]': '300',
            'filter[fee_max]': '1200',
            'filter[available_from]': '2026-12-26',
        });
    });

    it('is empty when nothing is asked for', () => {
        show();

        expect(sent()).toEqual({});
        expect(
            main().queryByRole('link', { name: 'Clear filters' }),
        ).not.toBeInTheDocument();
    });

    it('offers only what the server says is in use', () => {
        show({
            options: {
                specialities: [{ slug: 'eye', name: 'Eye' }],
                languages: ['bn'],
                sexes: ['female'],
            },
        });
        const choices = (label: string) =>
            within(main().getByLabelText(label))
                .getAllByRole('option')
                .map((option) => option.textContent);

        expect(choices('Speciality')).toEqual(['Any speciality', 'Eye']);
        expect(choices('Language')).toEqual(['Any language', 'Bangla']);
        expect(
            main()
                .getAllByRole('radio')
                .map((radio) => radio.getAttribute('value')),
        ).toEqual(['', 'female']);
    });

    it('a filter in force that is not on offer any more still stands in the form', () => {
        show({ filters: { ...noDoctorFilters, speciality: 'old-one' } });

        expect(main().getByLabelText('Speciality')).toHaveValue('old-one');
    });

    it('opens the list in the page, with what was filled in and nothing else', () => {
        show();
        type('Search by name', '  Rahima ');
        type('Lowest fee', '1,200');
        type('Available from (date)', '26/12/2026');
        press('Search');

        expect(lastVisit()).toMatchObject({
            href: '/en/doctors',
            query: {
                q: 'Rahima',
                filter: { fee_min: '1200', available_from: '2026-12-26' },
            },
        });
        expect(Object.keys(lastVisit().query as object).sort()).toEqual([
            'filter',
            'q',
        ]);
    });

    it.each([
        ['Search by name', 'R', 'Type at least 2 letters of the name.'],
        ['Lowest fee', '12.5', messagesFor('en')['forms.money.not_whole']!],
        ['Highest fee', 'abc', messagesFor('en')['forms.money.invalid']!],
        [
            'Available from (date)',
            '31/02/2027',
            messagesFor('en')['forms.date.not_real']!,
        ],
    ])('does not send "%s" = "%s"', async (label, value, message) => {
        show();
        type(label, value);
        // Not at the first letter: only when the form is sent.
        expect(main().queryByText(message)).not.toBeInTheDocument();
        press('Show doctors');

        expect(vi.mocked(router).get).not.toHaveBeenCalled();
        const field = main().getByLabelText(label);
        expect(field).toHaveAttribute('aria-invalid', 'true');
        expect(field).toHaveAccessibleDescription(
            expect.stringContaining(message),
        );
        await waitFor(() => expect(field).toHaveFocus());

        type(label, '');
        expect(field).not.toHaveAttribute('aria-invalid');
        press('Show doctors');
        expect(vi.mocked(router).get).toHaveBeenCalledTimes(1);
    });

    it('does not send a highest fee below the lowest', () => {
        show();
        type('Lowest fee', '800');
        type('Highest fee', '500');
        press('Show doctors');

        expect(vi.mocked(router).get).not.toHaveBeenCalled();
        expect(
            main().getByText('The highest fee is below the lowest fee.'),
        ).toBeInTheDocument();
    });

    it('a day outside the days the server takes is refused in the page', () => {
        show();
        type('Available from (date)', '23/01/2027');
        press('Show doctors');

        expect(vi.mocked(router).get).not.toHaveBeenCalled();
        expect(main().getByLabelText('Available from (date)')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
    });

    it('the button of the filters says how many are on, and opens them', () => {
        show({ filters: { ...asked, q: null, sex: null } });
        const button = main().getByRole('button', { name: 'Filters (5 on)' });

        expect(button).toHaveAttribute('aria-expanded', 'false');
        fireEvent.click(button);
        expect(button).toHaveAttribute('aria-expanded', 'true');
        expect(
            document.getElementById(button.getAttribute('aria-controls')!),
        ).toContainElement(main().getByLabelText('Speciality'));
    });
});

describe('the links of the page', () => {
    const chips = () =>
        within(screen.getByRole('navigation', { name: 'Choose a speciality' }));

    it('a speciality is one tap away and keeps the other filters', () => {
        show({ filters: asked, nextCursor: 'bmV4dA' });

        expect(
            queryOf(chips().getByRole('link', { name: 'Medicine' })),
        ).toEqual({
            q: 'Rahima',
            'filter[speciality]': 'medicine',
            'filter[language]': 'en',
            'filter[sex]': 'female',
            'filter[fee_min]': '300',
            'filter[fee_max]': '1200',
            'filter[available_from]': '2026-12-26',
        });
        expect(
            queryOf(chips().getByRole('link', { name: 'All' })),
        ).not.toHaveProperty('filter[speciality]');
        expect(
            chips()
                .getAllByRole('link')
                .filter((link) => link.getAttribute('aria-current') === 'true')
                .map((link) => link.textContent),
        ).toEqual(['Skin']);
    });

    it('six specialities, and the chosen one wherever it stands', () => {
        show();
        expect(chips().getAllByRole('link')).toHaveLength(7);
        expect(chips().getByRole('link', { name: 'All' })).toHaveAttribute(
            'aria-current',
            'true',
        );
    });

    it('the chosen speciality has its chip also when it is the last of the list', () => {
        show({ filters: { ...noDoctorFilters, speciality: 'eye' } });

        expect(chips().getByRole('link', { name: 'Eye' })).toHaveAttribute(
            'aria-current',
            'true',
        );
    });

    it('previous and next carry the filters and the cursor of the server', () => {
        show({
            filters: { ...noDoctorFilters, sex: 'male' },
            previousCursor: 'cHJldg',
            nextCursor: 'bmV4dA',
        });

        expect(queryOf(main().getByRole('link', { name: 'Previous' }))).toEqual(
            { 'filter[sex]': 'male', cursor: 'cHJldg' },
        );
        expect(queryOf(main().getByRole('link', { name: 'Next' }))).toEqual({
            'filter[sex]': 'male',
            cursor: 'bmV4dA',
        });
    });

    it('has no paging when the list fits one page', () => {
        show({ nextCursor: null });

        expect(
            screen.queryByRole('navigation', {
                name: 'Pages of the doctor list',
            }),
        ).not.toBeInTheDocument();
    });

    it('what the visitor typed is in no link of the frame', () => {
        show({ filters: asked });
        const frame = [
            screen.getByRole('banner'),
            screen.getByRole('contentinfo'),
        ].flatMap((region) => within(region).getAllByRole('link'));

        expect(
            frame.filter((link) =>
                link.getAttribute('href')!.includes('Rahima'),
            ),
        ).toEqual([]);
    });
});

describe('the states', () => {
    it('no doctor matches: the words, and a way to the whole list', () => {
        show({ doctors: [], filters: asked, nextCursor: null });

        expect(
            main().getByText('No doctor matches your search'),
        ).toBeInTheDocument();
        for (const link of main().getAllByRole('link', {
            name: 'Clear filters',
        })) {
            expect(link).toHaveAttribute('href', '/en/doctors');
        }
        expect(form()).toBeInTheDocument();
    });

    it('no doctor yet: being prepared, and no form that finds nobody', () => {
        show({
            doctors: [],
            nextCursor: null,
            options: { specialities: [], languages: [], sexes: [] },
        });

        expect(
            main().getByText('The doctor list is being prepared'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('search')).not.toBeInTheDocument();
        expect(main().queryByText('No doctor matches your search')).toBeNull();
    });

    it('on the way: grey cards in place of the old ones, said aloud', () => {
        show();
        press('Search');
        act(() => void lastVisit().options.onStart!({} as never));

        expect(cards()).toHaveLength(0);
        expect(main().getByRole('status')).toHaveTextContent(
            'The doctor list is loading',
        );

        act(() => void lastVisit().options.onFinish!({} as never));
        expect(cards()).not.toHaveLength(0);
    });

    it.each(['onNetworkError', 'onHttpException'] as const)(
        'not fetched (%s): the page says so and asks the same again',
        (failure) => {
            show();
            type('Search by name', 'Rahima');
            press('Search');
            const { options, query } = lastVisit();
            let answer: unknown;
            act(() => {
                void options.onStart!({} as never);
                answer = options[failure]!({} as never);
                void options.onFinish!({} as never);
            });

            // Inertia's own box stays closed.
            expect(answer).toBe(false);
            const alert = main().getByRole('alert');
            expect(alert).toHaveTextContent(
                'The doctor list could not be loaded',
            );
            expect(alert).toHaveTextContent('999');

            fireEvent.click(within(alert).getByRole('button'));
            expect(vi.mocked(router).get).toHaveBeenCalledTimes(2);
            expect(lastVisit().query).toEqual(query);
        },
    );

    it('low data asks for no photo', () => {
        const { unmount } = show();
        expect(screen.getByRole('main').querySelector('img')).not.toBeNull();
        unmount();

        show({}, { prefs: { low_data: true } });
        expect(screen.getByRole('main').querySelector('img')).toBeNull();
    });

    it('the sample ribbon stands only while sample data is in', () => {
        const { unmount } = show();
        expect(document.querySelector('[data-sample-ribbon]')).toBeNull();
        unmount();

        show({}, { sampleMode: true });
        expect(document.querySelector('[data-sample-ribbon]')).not.toBeNull();
    });
});

it.each(['bn', 'en'] as const)(
    'promises nothing the product cannot keep (G9), %s',
    (locale) => {
        show({}, { locale });

        expect(screen.getByRole('main').textContent).not.toMatch(
            /মিনিট|ফেরত|যাচাই|লুকানো|জ্বর|minute|refund|verified|checked by|hidden|fever/i,
        );
    },
);
