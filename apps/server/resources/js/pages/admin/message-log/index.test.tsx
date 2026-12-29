// The message log (plan-WP-15 decision 18): masked numbers, states and reasons in plain words, and a search that sends the number only in
// the body of a POST and leaves nothing of it on the page. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import MessageLog from './index';
import { logPage } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const phone = () => screen.getByRole('textbox', { name: /^Phone number/ });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/message-log');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'message log, %s',
    (_name, look) => {
        it.each([
            ['the list', logPage()],
            ['a search', logPage({ searchedFor: '01XXXXXX123' })],
            [
                'a search that is over',
                logPage({ rows: null, isSearchOver: true }),
            ],
        ])(
            'has no axe violation, %s',
            async (_what, page) => {
                applyTheme(look.theme);
                const { container } = renderKit(<MessageLog {...page} />, {
                    locale: look.locale,
                });

                await expectNoAxeViolations(container);
            },
            30_000,
        );
    },
);

it('says in plain words what became of each message', () => {
    renderKit(<MessageLog {...logPage()} />);
    const table = within(screen.getByRole('table'));

    expect(table.getByText('Delivered')).toBeVisible();
    expect(table.getByText('Too many codes for one number')).toBeVisible();
    expect(
        table.getByText('Too late. It was tried before, and no answer came'),
    ).toBeVisible();
    // A service has words of its own.
    expect(
        table.getByText('Answer of the service: smtp_said_no'),
    ).toBeVisible();
    expect(table.getByText('Not read yet')).toBeVisible();
});

it.each([
    ['en', 'Account deleted', 'Not read yet'],
    ['bn', 'অ্যাকাউন্ট মুছে ফেলা হয়েছে', 'এখনো ঠিক হয়নি'],
] as const)(
    'says that the account is gone in place of a number, %s',
    (locale, gone, notYet) => {
        renderKit(<MessageLog {...logPage()} />, { locale });
        const table = within(screen.getByRole('table'));

        // One row each: the number of the other one is only not read yet.
        expect(table.getAllByText(gone)).toHaveLength(1);
        expect(table.getAllByText(notYet)).toHaveLength(1);
    },
);

it('sends the number only in the body of a POST', async () => {
    const user = userEvent.setup();
    renderKit(<MessageLog {...logPage()} />);
    await user.type(phone(), '01711000123');
    await user.click(screen.getByRole('button', { name: 'Search' }));

    expect(post).toHaveBeenCalledWith(
        '/admin/message-log/search',
        { phone: '+8801711000123' },
        expect.any(Object),
    );
    expect(get).not.toHaveBeenCalled();
});

it('asks nothing for half a number', async () => {
    const user = userEvent.setup();
    renderKit(<MessageLog {...logPage()} />);
    await user.type(phone(), '01711');
    await user.click(screen.getByRole('button', { name: 'Search' }));

    expect(post).not.toHaveBeenCalled();
    expect(phone()).toBeInvalid();
});

it('leaves nothing of a typed number when its answer comes', async () => {
    const user = userEvent.setup();
    const { rerender } = renderKit(<MessageLog {...logPage()} />);
    await user.type(phone(), '01711000123');
    setAdminPage('/admin/message-log?search=0193-a');
    rerender(<MessageLog {...logPage({ searchedFor: '01XXXXXX123' })} />);

    expect(phone()).toHaveValue('');
    expect(
        screen.getByRole('heading', { name: 'Messages to 01XXXXXX123' }),
    ).toBeVisible();
});

it('shows no list when a search is over', () => {
    renderKit(<MessageLog {...logPage({ rows: null, isSearchOver: true })} />);

    expect(screen.queryByRole('table')).toBeNull();
    expect(screen.getByText('This search is over')).toBeVisible();
    expect(
        screen.getByRole('link', { name: 'Show all messages' }),
    ).toHaveAttribute('href', '/admin/message-log');
});
