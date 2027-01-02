// The page of our services (AD-59, plan-WP-26 part 26g): what is red since when, who was told and whether it went, and one button that
// ends the messages. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import System from './index';
import { openAlarm, systemPage } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/system', {
        permissions: ['foundation.service_status.read'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the services, %s',
    (_name, look) => {
        it('has no axe violation and no word without a translation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<System {...systemPage()} />, {
                locale: look.locale,
            });

            expect(container.textContent).not.toContain('admin_system.');
            await expectNoAxeViolations(container);
        }, 30_000);
    },
);

/** The line of a service in the card "Services now". */
const line = (name: string) => {
    const card = screen
        .getByRole('heading', { name: w('en', 'admin_system.services.title') })
        .closest('section') as HTMLElement;

    return within(card).getByText(name).closest('li') as HTMLElement;
};

it('says of each service how it is, in words and not by a colour alone', () => {
    renderKit(<System {...systemPage()} />);

    expect(
        within(line('The call server')).getByText('Does not work'),
    ).toBeVisible();
    expect(within(line('The call server')).getByText(/^Since /)).toBeVisible();
    expect(
        within(line('The mail service')).getByText('One bad answer'),
    ).toBeVisible();
    expect(
        within(line('The file store')).getByText('Nobody has looked'),
    ).toBeVisible();
    expect(within(line('The database')).getByText('Works')).toBeVisible();
});

it('warns when nobody looks any more, because then green means nothing', () => {
    const { unmount } = renderKit(<System {...systemPage()} />);
    expect(screen.queryByText(w('en', 'admin_system.asleep.title'))).toBeNull();
    unmount();
    renderKit(<System {...systemPage({ isWatching: false })} />);

    expect(
        screen.getByText(w('en', 'admin_system.asleep.title')),
    ).toBeVisible();
});

it('says who was told, and that an SMS did not go', () => {
    renderKit(<System {...systemPage()} />);

    expect(screen.getByText(/\+88019\*{5}01, SMS, did not go/)).toBeVisible();
    expect(screen.getByText(/Admin One, in the app/)).toBeVisible();
    expect(screen.getByText(/Seen by Admin Two/)).toBeVisible();
});

it('ends the messages with one press', async () => {
    renderKit(<System {...systemPage()} />);
    await userEvent.setup().click(
        screen.getByRole('button', {
            name: 'I have seen it: The call server',
        }),
    );

    expect(post).toHaveBeenCalledWith(
        '/admin/system/alarms/a-1/seen',
        {},
        expect.anything(),
    );
});

it('has no button once it was seen, and none for who may not', () => {
    renderKit(
        <System
            {...systemPage({
                open: [openAlarm({ seenUrl: null })],
            })}
        />,
    );

    expect(
        screen.queryByRole('button', { name: /^I have seen it/ }),
    ).toBeNull();
});

it('leaves the backups out for who may not see them', () => {
    renderKit(<System {...systemPage({ backups: null })} />);

    expect(
        screen.queryByText(w('en', 'admin_system.backups.title')),
    ).toBeNull();
});

it('says what to do about the months of the large tables, and only while they are short', () => {
    const service = (state: 'red' | 'well') => ({
        service: 'table_parts',
        state,
        since: null,
        detail: null,
    });
    const todo = /owner php artisan core:partitions --months=24/;
    const { unmount } = renderKit(
        <System {...systemPage({ services: [service('red')] })} />,
    );
    expect(
        within(line(w('en', 'admin_system.service.table_parts'))).getByText(
            todo,
        ),
    ).toBeVisible();
    unmount();

    renderKit(<System {...systemPage({ services: [service('well')] })} />);
    expect(screen.queryByText(todo)).toBeNull();
});
