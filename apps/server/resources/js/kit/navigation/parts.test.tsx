// Navigation parts: skip link, language toggle (POST /locale, hidden with one language), low-data
// switch, account switcher, acting-for bar, sample ribbon, top bars and the website footer.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { AccountSwitcher, UserMenu } from './account';
import { ActingForBar } from './acting-for-bar';
import { SampleDataRibbon, SkipLink } from './bars';
import { LanguageToggle, LowDataToggle } from './preferences';
import {
    NotificationsButton,
    StatusChip,
    TopBarSearch,
    WebsiteTopBar,
    WorkTopBar,
} from './top-bars';
import { WebsiteFooter } from './website-footer';
import { websiteFooterColumns, websiteLinks } from './website-links';

const mockedRouter = vi.mocked(router);
// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = mockedRouter.post;
// oxlint-disable-next-line typescript/unbound-method
const reload = mockedRouter.reload;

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

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ prefs: prefs() });
});

describe('SkipLink', () => {
    it('jumps to main', () => {
        renderKit(<SkipLink />);

        expect(
            screen.getByRole('link', { name: 'Skip to main content' }),
        ).toHaveAttribute('href', '#main');
    });
});

describe('LanguageToggle', () => {
    it('posts the chosen language to /locale (segmented, 6:152)', async () => {
        const user = userEvent.setup();
        renderKit(<LanguageToggle />);

        const group = screen.getByRole('radiogroup', { name: 'Language' });
        expect(
            within(group).getByRole('radio', { name: 'English' }),
        ).toBeChecked();

        await user.click(within(group).getByRole('radio', { name: 'বাংলা' }));

        expect(post).toHaveBeenCalledWith(
            '/locale',
            { locale: 'bn' },
            { preserveScroll: true },
        );
    });

    it('offers the other language as one button (link variant), in its own language', async () => {
        const user = userEvent.setup();
        setPageProps({ prefs: prefs({ locale: 'bn' }) });
        renderKit(<LanguageToggle variant="link" />, { locale: 'bn' });

        const button = screen.getByRole('button', { name: 'English' });
        expect(button).toHaveAttribute('lang', 'en');

        await user.click(button);
        expect(post).toHaveBeenCalledWith(
            '/locale',
            { locale: 'en' },
            { preserveScroll: true },
        );
    });

    it('marks the current language in the inline variant and never posts it again', async () => {
        const user = userEvent.setup();
        renderKit(<LanguageToggle variant="inline" />);

        const current = screen.getByRole('button', { name: 'English' });
        expect(current).toHaveAttribute('aria-pressed', 'true');

        await user.click(current);
        expect(post).not.toHaveBeenCalled();
    });

    it('is hidden when only one language is enabled (R14)', () => {
        setPageProps({ prefs: prefs({ locales: ['en'] }) });
        const { container } = renderKit(<LanguageToggle />);

        expect(container).toBeEmptyDOMElement();
    });
});

describe('LowDataToggle', () => {
    it('turns low data on with the cookie and reloads the props', async () => {
        const user = userEvent.setup();
        renderKit(<LowDataToggle />);
        const button = screen.getByRole('button', { name: 'Low data' });

        expect(button).toHaveAttribute('aria-pressed', 'false');
        await user.click(button);

        expect(document.cookie).toContain('dorodi_low_data=1');
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('turns it off again', async () => {
        const user = userEvent.setup();
        setPageProps({ prefs: prefs({ low_data: true }) });
        renderKit(<LowDataToggle />);

        await user.click(screen.getByRole('button', { name: 'Low data' }));
        expect(document.cookie).toContain('dorodi_low_data=0');
    });
});

describe('AccountSwitcher (50:1254)', () => {
    const people = [
        { id: 'me', name: 'Rahima', detail: 'Account holder', self: true },
        { id: 'father', name: 'Farid Ahmed', detail: 'Father · own login' },
        { id: 'daughter', name: 'Ayesha', detail: 'Daughter · dependant' },
    ];

    it('opens with the keyboard, shows who is chosen and picks another person', async () => {
        const user = userEvent.setup();
        const onSelect = vi.fn();
        const onAdd = vi.fn();
        renderKit(
            <AccountSwitcher
                people={people}
                currentId="me"
                onSelect={onSelect}
                onAdd={onAdd}
            />,
        );

        const trigger = screen.getByRole('button', {
            name: 'Showing Rahima (you). Switch person',
        });
        trigger.focus();
        await user.keyboard('{Enter}');

        const menu = await screen.findByRole('menu');
        const items = within(menu).getAllByRole('menuitemradio');
        expect(items).toHaveLength(3);
        expect(items[0]).toHaveAttribute('aria-checked', 'true');
        expect(items[0]).toHaveTextContent('Rahima (you)');
        expect(items[1]).toHaveTextContent('Father · own login');

        await user.click(items[1] as HTMLElement);
        expect(onSelect).toHaveBeenCalledWith('father');
    });

    it('offers "Add family member" and passes axe while open', async () => {
        const user = userEvent.setup();
        const onAdd = vi.fn();
        renderKit(
            <AccountSwitcher
                people={people}
                currentId="daughter"
                onSelect={() => undefined}
                onAdd={onAdd}
            />,
        );

        await user.click(
            screen.getByRole('button', {
                name: 'Showing Ayesha. Switch person',
            }),
        );
        // The menu lives in a portal at the end of <body>: check it on its own.
        await expectNoAxeViolations(await screen.findByRole('menu'));
        await user.click(
            await screen.findByRole('menuitem', { name: 'Add family member' }),
        );
        expect(onAdd).toHaveBeenCalledTimes(1);
    });
});

describe('UserMenu', () => {
    it('opens with the very first press, also when the menu is still on its way', async () => {
        const view = renderKit(
            <UserMenu name="Rafiq Hasan" signOutHref="/logout" />,
        );
        const closed = screen.getByRole('button', {
            name: 'Account menu for Rafiq Hasan',
        });
        expect(closed).toHaveAttribute('aria-haspopup', 'menu');
        expect(closed).toHaveAttribute('aria-expanded', 'false');

        act(() => closed.click());
        expect(
            await screen.findByRole('menuitem', { name: 'Sign out' }),
        ).toBeInTheDocument();

        // Closed with the keyboard, the focus is back on the button.
        await userEvent.setup().keyboard('{Escape}');
        expect(screen.queryByRole('menu')).toBeNull();
        expect(
            view.getByRole('button', { name: 'Account menu for Rafiq Hasan' }),
        ).toHaveFocus();
    });

    it('names the person and offers sign out', async () => {
        const user = userEvent.setup();
        renderKit(
            <UserMenu
                name="Rafiq Hasan"
                roleName="Admin"
                signOutHref="/logout"
            />,
        );

        await user.click(
            screen.getByRole('button', {
                name: 'Account menu for Rafiq Hasan',
            }),
        );
        expect(
            await screen.findByRole('menuitem', { name: 'Sign out' }),
        ).toBeInTheDocument();
    });
});

describe('ActingForBar', () => {
    it.each([
        [
            'caregiver',
            'You are helping Ayesha as their caregiver',
            'Back to my account',
        ],
        [
            'guardian',
            'You are acting for Ayesha as their guardian',
            'Back to my account',
        ],
        [
            'health_worker',
            'You are assisting Ayesha as a health worker',
            'End session',
        ],
    ] as const)(
        '%s: says whose record and how to stop',
        async (kind, text, action) => {
            const user = userEvent.setup();
            const onEnd = vi.fn();
            const { container } = renderKit(
                <ActingForBar kind={kind} name="Ayesha" onEnd={onEnd} />,
            );

            expect(screen.getByText(text)).toBeInTheDocument();
            await user.click(screen.getByRole('button', { name: action }));
            expect(onEnd).toHaveBeenCalledTimes(1);
            await expectNoAxeViolations(container);
        },
    );
});

describe('SampleDataRibbon', () => {
    it('shows only while sample mode is on', () => {
        setPageProps({ prefs: prefs(), sampleMode: false });
        const { container, unmount } = renderKit(<SampleDataRibbon />);
        expect(container).toBeEmptyDOMElement();
        unmount();

        setPageProps({ prefs: prefs(), sampleMode: true });
        renderKit(<SampleDataRibbon />);
        expect(screen.getByText('Sample data')).toBeInTheDocument();
    });
});

describe('WorkTopBar (Console, Admin)', () => {
    it('holds the title as h1, the search, the status and the actions', async () => {
        const { container } = renderKit(
            <WorkTopBar
                title="Queue"
                withMenuButton={false}
                search={
                    <TopBarSearch placeholder="Search patients or consults" />
                }
                status={
                    <StatusChip tone="success">Online for calls</StatusChip>
                }
                actions={
                    <NotificationsButton href="/notifications" count={2} />
                }
            />,
        );

        expect(screen.getByRole('banner')).toBeInTheDocument();
        expect(
            screen.getByRole('heading', { level: 1, name: 'Queue' }),
        ).toBeInTheDocument();
        expect(
            within(screen.getByRole('search')).getByRole('searchbox', {
                name: 'Search',
            }),
        ).toHaveAttribute('placeholder', 'Search patients or consults');
        expect(screen.getByText('Online for calls')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Notifications, 2 unread' }),
        ).toHaveAttribute('href', '/notifications');
        await expectNoAxeViolations(container);
    });
});

describe('WebsiteTopBar (Website)', () => {
    it('shows the four links, language, sign in and book', async () => {
        setPageProps({ prefs: prefs() }, '/en/services');
        const { container } = renderKit(
            <WebsiteTopBar
                links={websiteLinks('en')}
                signInHref="/login"
                bookHref="/doctors"
            />,
        );
        const nav = screen.getByRole('navigation', { name: 'Website menu' });

        expect(within(nav).getAllByRole('link')).toHaveLength(4);
        expect(
            within(nav).getByRole('link', { name: 'Services' }),
        ).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('button', { name: 'বাংলা' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute(
            'href',
            '/login',
        );
        expect(
            screen.getByRole('link', { name: 'Book a doctor' }),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('opens the phone menu as a sheet that Escape closes', async () => {
        const user = userEvent.setup();
        renderKit(<WebsiteTopBar links={websiteLinks('en')} />);

        await user.click(screen.getByRole('button', { name: 'Open the menu' }));
        const sheet = await screen.findByRole('dialog', { name: 'Menu' });
        expect(within(sheet).getAllByRole('link')).toHaveLength(4);

        await user.keyboard('{Escape}');
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
});

describe('WebsiteFooter (55:1594)', () => {
    it.each([
        [true, 1],
        [false, 0],
    ])(
        'sample data %s: the line about the photos stands %i time (lead decision G10)',
        (sampleMode, times) => {
            setPageProps({ prefs: prefs(), sampleMode });
            renderKit(<WebsiteFooter columns={websiteFooterColumns('en')} />);

            expect(screen.queryAllByText(/^Photos: Unsplash/)).toHaveLength(
                times,
            );
        },
    );

    it('shows the emergency call first, three columns and the language', async () => {
        const { container } = renderKit(
            <WebsiteFooter columns={websiteFooterColumns('en')} year={2026} />,
        );

        expect(
            screen.getByRole('link', { name: 'Emergency? Call 999' }),
        ).toHaveAttribute('href', 'tel:999');
        const nav = screen.getByRole('navigation', { name: 'More links' });
        expect(within(nav).getAllByRole('heading', { level: 2 })).toHaveLength(
            3,
        );
        expect(screen.getByText('© 2026 Azmion.')).toBeInTheDocument();
        expect(
            screen.getByRole('group', { name: 'Language' }),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('keeps 999 and the year in Latin digits on a Bangla page with Bangla digits', () => {
        setPageProps({ prefs: prefs({ locale: 'bn', digits: 'bangla' }) });
        renderKit(
            <WebsiteFooter columns={websiteFooterColumns('bn')} year={2026} />,
            {
                locale: 'bn',
                digits: 'bangla',
            },
        );

        expect(
            screen.getByRole('link', { name: 'জরুরি? 999 নম্বরে কল করুন' }),
        ).toBeInTheDocument();
        expect(screen.getByText('© 2026 Azmion।')).toBeInTheDocument();
    });
});
