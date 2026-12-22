// The frame of every Account page (plan-WP-08, WB-27 as tabs): the signed-in patient frame with
// "Account" as the current menu item, the tabs the server sent as links with the open one marked,
// the back link of a page under a tab, the page problem (never the step-up request, which is the
// dialog's), a refusal of the whole form (`errors.form`) and the stale-save words.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { AccountCard, AccountPage } from './account-page';
import { looks, signedIn, tabs, useLooks, wear } from '@/kit/test/accounts';

useLooks();

beforeEach(() => {
    signedIn();
});

describe.each(looks)('AccountPage, %s, %s', (locale, theme) => {
    it('has no axe violation with tabs, a card and a problem', async () => {
        wear(theme);
        signedIn({ errors: { form: 'This family is full.' } });

        const { container } = renderKit(
            <AccountPage
                title="Family"
                tabs={tabs}
                activeTab="family"
                problem={{ code: 'cooloff_active', minutes: 90 }}
            >
                <AccountCard title="Members" description="Who is in it">
                    <p>Body</p>
                </AccountCard>
            </AccountPage>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('AccountPage', () => {
    it('shows the title once as the h1 and marks Account in the menu', () => {
        renderKit(
            <AccountPage title="Family" tabs={tabs} activeTab="family">
                <p>Body</p>
            </AccountPage>,
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Family',
        );
        expect(
            screen.getByRole('link', { name: 'Account', current: 'page' }),
        ).toHaveAttribute('href', '/app/account');
    });

    it('lists the tabs the server sent as links and marks the open one', () => {
        renderKit(
            <AccountPage title="Family" tabs={tabs} activeTab="family">
                <p>Body</p>
            </AccountPage>,
        );

        const nav = screen.getByRole('navigation', { name: 'Account pages' });
        const links = within(nav).getAllByRole('link');

        expect(links.map((link) => link.getAttribute('href'))).toEqual(
            tabs.map((tab) => tab.href),
        );
        expect(
            within(nav).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Family');
        expect(
            within(nav).getByRole('link', { name: 'Security' }),
        ).toBeVisible();
    });

    it('has a word for every tab key in both languages', () => {
        for (const locale of ['en', 'bn'] as const) {
            const words = messagesFor(locale);

            for (const tab of tabs) {
                expect(words[`accounts.tabs.${tab.key}`], tab.key).toBeTruthy();
            }
        }
    });

    it('shows no tab list without tabs, and a back link when given', () => {
        renderKit(
            <AccountPage
                title="Add a dependant"
                back={{ href: '/app/family', label: 'Back to family' }}
            >
                <p>Body</p>
            </AccountPage>,
        );

        expect(
            screen.queryByRole('navigation', { name: 'Account pages' }),
        ).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Back to family' }),
        ).toHaveAttribute('href', '/app/family');
    });

    it('shows the page problem with its minutes, read out', () => {
        renderKit(
            <AccountPage
                title="Family"
                problem={{ code: 'cooloff_active', minutes: 90 }}
            >
                <p>Body</p>
            </AccountPage>,
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
    });

    it('leaves the step-up request to the dialog', () => {
        renderKit(
            <AccountPage title="Family" problem={{ code: 'step_up_required' }}>
                <p>Body</p>
            </AccountPage>,
        );

        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('shows a refusal of the whole form and the stale-save words', () => {
        signedIn({
            errors: {
                form: 'This family is full.',
                stale_write: 'Someone else saved this first.',
            },
        });
        renderKit(
            <AccountPage title="Family">
                <p>Body</p>
            </AccountPage>,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent);

        expect(alerts.join(' ')).toContain('This family is full.');
        expect(alerts.join(' ')).toContain('Someone else saved this first.');
    });

    it('renders the dialog slot once', () => {
        renderKit(
            <AccountPage title="Family" dialog={<p>dialog here</p>}>
                <p>Body</p>
            </AccountPage>,
        );

        expect(screen.getAllByText('dialog here')).toHaveLength(1);
    });
});

describe('AccountCard', () => {
    it('is a region named by its title, with its actions', () => {
        renderKit(
            <AccountCard title="Members" actions={<button>Add</button>}>
                <p>Body</p>
            </AccountCard>,
        );

        const card = screen.getByRole('region', { name: 'Members' });

        expect(
            within(card).getByRole('heading', { level: 2 }),
        ).toHaveTextContent('Members');
        expect(within(card).getByRole('button', { name: 'Add' })).toBeVisible();
    });
});
