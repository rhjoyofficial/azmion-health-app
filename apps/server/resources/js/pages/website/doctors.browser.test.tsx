// The doctor pages and the home strip in a real browser (WB-04, WB-05, WB-01; plan-WP-10 decisions 34, 38, lead
// decision G1): contrast in Light and Night, every width with nothing past the edge, large text, the
// size of what a finger touches, and where the filters, the cards and the book button stand.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import {
    noDoctorFilters,
    siteDoctorItems,
    siteDoctorProps,
    siteDoctorsProps,
} from '@/kit/test/site-fixtures-doctors';
import { DoctorStrip } from '@/site/doctor-strip';
import type { Locale } from '@/types/ui-kit';
import Doctor from './doctor';
import Doctors from './doctors';

// A site page never gets the work-area props.
const props = { sidebar: undefined };

const list = (locale: Locale) => (
    <Doctors
        {...siteDoctorsProps(locale, {
            filters: {
                ...noDoctorFilters,
                speciality: 'mental-health',
                feeMinTaka: 300,
            },
            previousCursor: 'cHJldg',
        })}
    />
);
const profile = (locale: Locale) => <Doctor {...siteDoctorProps(locale)} />;
const strip = (locale: Locale) => (
    <main className="mx-auto max-w-[90rem] bg-surface-page px-30 py-10 max-xl:px-6 max-md:px-4">
        <h1 className="text-title text-text-primary">Home</h1>
        <DoctorStrip
            doctors={siteDoctorItems(locale)}
            allHref={`/${locale}/doctors`}
        />
    </main>
);
const pages = [
    ['the list', list],
    ['the profile', profile],
    ['the strip', strip],
] as const;

const box = (element: Element) => element.getBoundingClientRect();
const seen = (elements: Iterable<HTMLElement>) =>
    [...elements].filter((element) => box(element).height > 1);
const cards = () => seen(screen.getAllByRole('article'));

/** Every control of the page's own part that is seen and smaller than a finger, 44 px. */
const smallControls = () =>
    seen(
        screen
            .getByRole('main')
            .querySelectorAll<HTMLElement>(
                'a, button:not([role="radio"]), select, input:not([type="hidden"], [type="radio"])',
            ),
    )
        // The calendar button stands inside its 44 px field.
        .filter(
            (element) =>
                element.closest('span')?.querySelector('input') == null ||
                element.tagName === 'INPUT',
        )
        .filter((element) => box(element).height < 43.9)
        .map((element) => `${element.tagName} ${element.textContent}`);

beforeEach(() => {
    window.scrollTo(0, 0);
});

describe.each(pages)('%s', (_, show) => {
    it.each(combinations)(
        'passes axe with contrast: $theme, $locale',
        async (combo) => {
            await page.viewport(1440, 900);
            await renderKitPage(show(combo.locale), { ...combo, props });
            await expectNoAxeViolationsAll();

            await page.viewport(390, 844);
            await expectNoAxeViolationsAll();
        },
    );

    it.each([
        [360, false],
        [360, true],
        [390, false],
        [768, false],
        [768, true],
        [1024, false],
        [1024, true],
        [1280, false],
        [1440, false],
    ])(
        'fits %i px, large text %s, every control for a finger',
        async (width, largeText) => {
            for (const locale of ['bn', 'en'] as const) {
                await page.viewport(width, 900);
                const view = await renderKitPage(show(locale), {
                    locale,
                    largeText,
                    props,
                });

                expectFits(width);
                expect(smallControls()).toEqual([]);
                view.unmount();
            }
        },
    );
});

describe('the list', () => {
    it('at 1440 px: the filters left, three cards in a row beside them', async () => {
        await page.viewport(1440, 900);
        await renderKitPage(list('bn'), { locale: 'bn', props });

        const filters = box(screen.getByRole('search'));
        const tops = cards().map((card) => Math.round(box(card).top));
        expect(tops.filter((top) => top === tops[0])).toHaveLength(3);
        for (const card of cards()) {
            expect(box(card).left).toBeGreaterThan(filters.right);
        }
        // The cards of a row are one height.
        expect(
            new Set(
                cards()
                    .slice(0, 3)
                    .map((card) => Math.round(box(card).height)),
            ).size,
        ).toBe(1);
    });

    it('on a phone: the filters wait behind one button', async () => {
        await page.viewport(390, 844);
        await renderKitPage(list('en'), { props });
        const button = screen.getByRole('button', { name: 'Filters (2 on)' });

        expect(
            screen.queryByRole('combobox', { name: 'Speciality' }),
        ).not.toBeInTheDocument();
        await userEvent.click(button);
        expect(
            screen.getByRole('combobox', { name: 'Speciality' }),
        ).toBeVisible();
        expectFits(390);
        await expectNoAxeViolationsAll();
    });

    it('a tap anywhere on a card meets the link to the profile', async () => {
        await page.viewport(390, 844);
        await renderKitPage(list('en'), { props });
        const card = cards()[0]!;
        card.scrollIntoView({ block: 'center' });
        const area = box(card);

        expect(
            document
                .elementFromPoint(area.right - 12, area.bottom - 12)!
                .closest('a'),
        ).toBe(within(card).getByRole('link'));
    });
});

describe('the strip (G1)', () => {
    it.each([
        [390, 2, 1],
        [1024, 4, 2],
        [1440, 4, 4],
    ])('at %i px: %i doctors, %i in a row', async (width, count, inARow) => {
        await page.viewport(width, 900);
        await renderKitPage(strip('bn'), { locale: 'bn', props });
        const tops = cards().map((card) => Math.round(box(card).top));

        expect(tops).toHaveLength(count);
        expect(tops.filter((top) => top === tops[0])).toHaveLength(inARow);
    });
});

describe('the profile', () => {
    const book = () =>
        seen(screen.getAllByRole('link', { name: 'Sign in to book' }));

    it('at 1440 px: one book button, in the card right of the doctor', async () => {
        await page.viewport(1440, 900);
        await renderKitPage(profile('en'), { props });

        expect(book()).toHaveLength(1);
        expect(box(book()[0]!).left).toBeGreaterThan(
            box(screen.getByRole('heading', { level: 1 })).right,
        );
    });

    it('on a phone: one book button at the lower edge, and never over the footer', async () => {
        await page.viewport(390, 844);
        await renderKitPage(profile('en'), { props });

        expect(book()).toHaveLength(1);
        const edge = () => box(book()[0]!).bottom;
        expect(edge()).toBeLessThanOrEqual(844);
        expect(edge()).toBeGreaterThan(844 - 40);

        window.scrollTo(0, document.documentElement.scrollHeight);
        await expect
            .poll(() => edge() <= box(screen.getByRole('contentinfo')).top)
            .toBe(true);
    });

    it('on a phone the time and the fee stand before the text about the doctor', async () => {
        await page.viewport(390, 844);
        await renderKitPage(profile('en'), { props });
        const top = (name: string) =>
            box(screen.getByRole('heading', { name })).top;

        expect(top('Time and fee')).toBeLessThan(top('About the doctor'));
    });
});
