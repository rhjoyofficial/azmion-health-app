// The switches of the public website (plan-WP-10 decisions 6 and 34). The website has no session, so
// the language switch is plain links and the choice is one cookie written in the browser; the
// large-text switch works like the low-data one.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Check } from 'lucide-react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { LanguageToggle, LargeTextToggle, LowDataToggle } from './preferences';

const mocked = vi.mocked(router);
const hrefs = { bn: '/bn/faq', en: '/en/faq' };

function prefs(change: Record<string, unknown> = {}) {
    return {
        locale: 'en',
        locales: ['bn', 'en'],
        digits: 'latin',
        number_grouping: 'lakh',
        large_text: false,
        low_data: false,
        theme: 'light',
        ...change,
    };
}

/** jsdom cannot follow a link: the click is seen, the visit is not made. */
const stay = (event: Event) => event.preventDefault();

/** Every text written to document.cookie from here on. */
function cookieWrites(): string[] {
    const writes: string[] = [];
    vi.spyOn(Document.prototype, 'cookie', 'set').mockImplementation((text) => {
        writes.push(text);
    });

    return writes;
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ prefs: prefs() });
    document.addEventListener('click', stay);
});

afterEach(() => {
    document.removeEventListener('click', stay);
    vi.restoreAllMocks();
});

describe('LanguageToggle with links', () => {
    it('link: the other language, in its own words, as a link to this page in it', () => {
        renderKit(<LanguageToggle variant="link" hrefs={hrefs} />);

        const link = screen.getByRole('link', { name: 'বাংলা' });
        expect(link).toHaveAttribute('href', '/bn/faq');
        expect(link).toHaveAttribute('lang', 'bn');
        expect(link).toHaveAttribute('hreflang', 'bn');
        expect(screen.getAllByRole('link')).toHaveLength(1);
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('inline: both languages as links, the current one marked', () => {
        setPageProps({ prefs: prefs({ locale: 'bn' }) });
        renderKit(<LanguageToggle variant="inline" hrefs={hrefs} />, {
            locale: 'bn',
        });

        const group = screen.getByRole('group', { name: 'ভাষা' });
        const bangla = within(group).getByRole('link', { name: 'বাংলা' });
        const english = within(group).getByRole('link', { name: 'English' });
        expect(bangla).toHaveAttribute('aria-current', 'true');
        expect(english).not.toHaveAttribute('aria-current');
        expect(english).toHaveAttribute('href', '/en/faq');
        expect(english).toHaveAttribute('hreflang', 'en');
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('inline: each name is marked with its own language, for a screen reader', () => {
        renderKit(<LanguageToggle variant="inline" hrefs={hrefs} />);

        expect(screen.getByRole('link', { name: 'বাংলা' })).toHaveAttribute(
            'lang',
            'bn',
        );
        expect(screen.getByRole('link', { name: 'English' })).toHaveAttribute(
            'lang',
            'en',
        );
    });

    it.each(['link', 'inline'] as const)(
        '%s: a click writes the locale cookie and nothing else',
        async (variant) => {
            const user = userEvent.setup();
            renderKit(<LanguageToggle variant={variant} hrefs={hrefs} />);
            const writes = cookieWrites();

            await user.click(screen.getByRole('link', { name: 'বাংলা' }));

            expect(writes).toEqual([
                'locale=bn; path=/; max-age=31536000; SameSite=Lax',
            ]);
            expect(window.localStorage).toHaveLength(0);
            expect(window.sessionStorage).toHaveLength(0);
            expect(mocked.post.mock.calls).toEqual([]);
            expect(mocked.visit.mock.calls).toEqual([]);
            expect(mocked.reload.mock.calls).toEqual([]);
        },
    );

    it('works from the keyboard', async () => {
        const user = userEvent.setup();
        renderKit(<LanguageToggle variant="link" hrefs={hrefs} />);
        const writes = cookieWrites();

        await user.tab();
        expect(screen.getByRole('link', { name: 'বাংলা' })).toHaveFocus();
        expect(writes).toEqual([]);
        await user.keyboard('{Enter}');

        expect(writes).toEqual([
            'locale=bn; path=/; max-age=31536000; SameSite=Lax',
        ]);
    });

    it.each(['link', 'inline'] as const)(
        '%s: hidden when the page has no address in another language',
        (variant) => {
            const { container } = renderKit(
                <LanguageToggle variant={variant} hrefs={{ en: '/en/faq' }} />,
            );

            expect(container).toBeEmptyDOMElement();
        },
    );

    it('never offers a language that is switched off', () => {
        setPageProps({ prefs: prefs({ locales: ['en'] }) });
        const { container } = renderKit(
            <LanguageToggle variant="inline" hrefs={hrefs} />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});

describe('LargeTextToggle', () => {
    it('turns large text on: one cookie, then the props again', async () => {
        const user = userEvent.setup();
        renderKit(<LargeTextToggle />);
        const writes = cookieWrites();

        const button = screen.getByRole('button', { name: 'Large text' });
        expect(button).toHaveAttribute('aria-pressed', 'false');
        await user.click(button);

        expect(writes).toEqual([
            'dorodi_large_text=1; path=/; max-age=31536000; SameSite=Lax',
        ]);
        expect(mocked.reload.mock.calls).toHaveLength(1);
    });

    it('turns it off again, from the keyboard', async () => {
        const user = userEvent.setup();
        setPageProps({ prefs: prefs({ large_text: true }) });
        renderKit(<LargeTextToggle tone="light" />);
        const writes = cookieWrites();

        await user.tab();
        const button = screen.getByRole('button', { name: 'Large text' });
        expect(button).toHaveFocus();
        expect(button).toHaveAttribute('aria-pressed', 'true');
        await user.keyboard(' ');

        expect(writes).toEqual([
            'dorodi_large_text=0; path=/; max-age=31536000; SameSite=Lax',
        ]);
    });
});

it.each([
    ['Low data', LowDataToggle, 'low_data'],
    ['Large text', LargeTextToggle, 'large_text'],
] as const)(
    '%s says "on" with a check mark, not by colour alone',
    (_name, Toggle, pref) => {
        const icon = (on: boolean) => {
            setPageProps({ prefs: prefs({ [pref]: on }) });
            const { container, unmount } = renderKit(<Toggle />);
            const drawn = container.querySelector('svg')!.innerHTML;
            unmount();

            return drawn;
        };
        const { container } = renderKit(<Check />);
        const check = container.querySelector('svg')!.innerHTML;

        expect(icon(true)).toBe(check);
        expect(icon(false)).not.toBe(check);
    },
);

describe.each(['en', 'bn'] as const)('axe, %s', (locale) => {
    it('the switches', async () => {
        setPageProps({ prefs: prefs({ locale }) });
        const { container } = renderKit(
            <main>
                <LanguageToggle variant="link" hrefs={hrefs} />
                <LanguageToggle variant="inline" hrefs={hrefs} />
                <LargeTextToggle />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});
