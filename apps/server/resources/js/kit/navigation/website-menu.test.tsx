// The menu of the website behind its button (plan-WP-10, lead decisions K1 to K3 after the review of the
// kit): the order of the links is their rank, the first five may stand in the bar, every link stands
// in the menu; the button carries the word, says whether the menu is open and gets the focus back.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it } from 'vite-plus/test';
import { WebsiteLayout } from '@/kit/layouts/website-layout';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { siteProps } from '@/kit/test/site-props';

/** The full menu of the server, in its rank. */
const RANK = [
    ['find_doctor', 'nav.website.find_doctor'],
    ['services', 'nav.website.services'],
    ['how_it_works', 'nav.website.how_it_works'],
    ['faq', 'nav.website.faq'],
    ['for_doctors', 'nav.website.for_doctors'],
    ['perks', 'nav.website.perks'],
    ['blog', 'nav.website.blog'],
    ['videos', 'nav.patient.videos'],
] as const;
const links = RANK.map(([path, labelKey]) => ({
    href: `/en/${path}`,
    labelKey,
}));
const all = links.map((link) => link.href);

const hrefsOf = (region: HTMLElement) =>
    within(region)
        .getAllByRole('link')
        .map((link) => link.getAttribute('href'));

/** jsdom cannot follow a link: the click is seen, the visit is not made. */
const stay = (event: Event) => event.preventDefault();

const button = () => screen.getByRole('button', { name: 'Open the menu' });

async function openMenu() {
    const user = userEvent.setup();
    await user.click(button());

    return {
        user,
        sheet: await screen.findByRole('dialog', { name: 'Menu' }),
    };
}

beforeEach(() => {
    setPageProps(siteProps('en'), '/en/faq');
    document.addEventListener('click', stay);
    renderKit(
        <WebsiteLayout
            links={links}
            signInHref="/app/sign-in"
            bookHref="/app/book"
            languageHrefs={{ bn: '/bn/faq', en: '/en/faq' }}
        >
            <p>Page</p>
        </WebsiteLayout>,
    );
});

afterEach(() => {
    document.removeEventListener('click', stay);
});

describe('the links', () => {
    it('the bar holds the first five in the order it gets, the menu all eight', async () => {
        const bar = within(screen.getByRole('banner')).getByRole('navigation');
        expect(hrefsOf(bar)).toEqual(all.slice(0, 5));

        const { sheet } = await openMenu();
        expect(hrefsOf(within(sheet).getByRole('navigation'))).toEqual(all);
    });

    it('Book a doctor and Sign in stand between the links and the switches', async () => {
        const { sheet } = await openMenu();
        const names = [...sheet.querySelectorAll('a, button')].map(
            (element) => element.textContent,
        );

        expect(names.slice(8)).toEqual([
            'Book a doctor',
            'Sign in',
            'বাংলা',
            'Low data',
            'Large text',
            'Close the menu',
        ]);
    });
});

describe('the bar', () => {
    it('has no switch for low data or large text; the footer has both', () => {
        const bar = within(screen.getByRole('banner'));
        const footer = within(screen.getByRole('contentinfo'));

        for (const name of ['Low data', 'Large text']) {
            expect(bar.queryByRole('button', { name })).toBeNull();
            expect(footer.getByRole('button', { name })).toBeInTheDocument();
        }
    });
});

describe('the menu button', () => {
    it('carries the word and says whether the menu is open', async () => {
        expect(button()).toHaveTextContent('Menu');
        expect(button()).toHaveAttribute('aria-expanded', 'false');
        const closed = button();

        await openMenu();

        // The page behind an open menu is hidden from the roles, so the same element is asked.
        expect(closed).toHaveAttribute('aria-expanded', 'true');
    });

    it.each(['Escape', 'the close button'])(
        'gets the focus back: %s',
        async (way) => {
            const { user, sheet } = await openMenu();
            if (way === 'Escape') {
                await user.keyboard('{Escape}');
            } else {
                await user.click(
                    within(sheet).getByRole('button', {
                        name: 'Close the menu',
                    }),
                );
            }

            expect(screen.queryByRole('dialog')).toBeNull();
            expect(button()).toHaveFocus();
        },
    );

    it('opens the menu with the focus on its first link', async () => {
        const { sheet } = await openMenu();

        expect(within(sheet).getAllByRole('link')[0]).toHaveFocus();
    });
});

it.each(['Services', 'Book a doctor', 'Sign in'])(
    'the menu closes when "%s" is pressed',
    async (name) => {
        const { user, sheet } = await openMenu();
        // No app runs here to visit the page: Inertia leaves a click alone that is prevented.
        window.addEventListener('click', (event) => event.preventDefault(), {
            capture: true,
            once: true,
        });

        await user.click(within(sheet).getByRole('link', { name }));

        expect(screen.queryByRole('dialog')).toBeNull();
    },
);
