// The question about papers that this doctor can read for longer already (third walk, own find), on a phone of 360 px: two lists and
// two ends stand in one dialog, and nothing of it may stand out or be out of reach.
import { screen, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { setPageProps } from '@/kit/test/browser-setup';
import { w } from '@/kit/test/lang-words';
import { doctorsFound, vaultPageStates } from '@/kit/test/vault-pages';
import VaultShareNew from './share-new';
import VaultShares from './shares';

const form = vaultPageStates['patient/vault/share-new'].full.props;
const shares = vaultPageStates['patient/vault/shares'].full.props;
const longer = [
    { itemId: 'i1', endsAt: '2027-01-02T04:00:00Z' },
    { itemId: 'i3', endsAt: '2027-01-05T04:00:00Z' },
];

beforeEach(async () => {
    await page.viewport(360, 740);
    setPageProps({});
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.documentElement.style.fontSize = '';
});

const tooWide = (root: ParentNode) =>
    [...root.querySelectorAll('*')]
        .filter(
            (one) =>
                one.getBoundingClientRect().right > window.innerWidth + 1 &&
                one.closest('.sr-only') === null,
        )
        .map((one) => one.textContent || one.tagName);

/** Two papers, a doctor who can read `reads` already, 24 hours, and the press that opens the question. */
async function chooseAndPress(locale: 'en' | 'bn', reads: object[]) {
    const real = window.fetch.bind(window);
    vi.stubGlobal('fetch', ((url: string, init) =>
        url.includes('/shares/doctors')
            ? Promise.resolve(
                  Response.json(
                      url.endsWith('/shares/doctors')
                          ? doctorsFound
                          : { data: reads },
                  ),
              )
            : real(url, init)) as typeof fetch);
    await userEvent.click(
        screen.getByRole('checkbox', { name: 'Hospital paper' }),
    );
    await userEvent.type(screen.getByRole('searchbox'), 'Anwar');
    await userEvent.click(
        await screen.findByRole('button', { name: /SAMPLE-1002/ }),
    );
    await userEvent.click(screen.getAllByRole('radio')[0]);
    await userEvent.click(
        screen.getByRole('button', {
            name: w(locale, 'vault_pages.share.next'),
        }),
    );
}

it.each([
    ['en', 'some', '100%'],
    ['bn', 'some', '100%'],
    ['en', 'all', '100%'],
    ['bn', 'all', '100%'],
    ['bn', 'some', '200%'],
] as const)(
    'fits and can be answered: %s, %s of the papers, text at %s',
    async (locale, which, size) => {
        document.documentElement.style.fontSize = size;
        await renderKitPage(<VaultShareNew {...form} />, {
            locale,
            theme: 'light',
        });
        await chooseAndPress(
            locale,
            which === 'all' ? longer : longer.slice(0, 1),
        );
        const question = await screen.findByRole('alertdialog');

        expect(tooWide(question)).toEqual([]);
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(360);

        for (const key of [
            'vault_pages.share.cancel',
            which === 'all'
                ? 'vault_pages.share.open_shares'
                : 'vault_pages.share.confirm',
        ]) {
            const button = within(question).getByRole('button', {
                name: w(locale, key),
            });
            button.scrollIntoView();
            const { top, bottom } = button.getBoundingClientRect();
            expect(top).toBeGreaterThanOrEqual(0);
            expect(bottom).toBeLessThanOrEqual(window.innerHeight);
        }
    },
);

it('gives the focus back to the button when the person goes back', async () => {
    await renderKitPage(<VaultShareNew {...form} />, {
        locale: 'en',
        theme: 'light',
    });
    await chooseAndPress('en', []);
    await userEvent.click(
        within(await screen.findByRole('alertdialog')).getByRole('button', {
            name: w('en', 'vault_pages.share.cancel'),
        }),
    );

    await expect
        .poll(() => document.activeElement?.textContent)
        .toContain(w('en', 'vault_pages.share.next'));
});

it.each(['en', 'bn'] as const)(
    'says on My shares what stayed as it was, within 360 px: %s',
    async (locale) => {
        const { leaveSharedWord } = await import('./parts/shared-word');
        leaveSharedWord();
        await renderKitPage(
            <VaultShares
                {...shares}
                justShared={{
                    given: 1,
                    kept: longer.map(({ endsAt }) => ({ count: 1, endsAt })),
                }}
            />,
            { locale, theme: 'light' },
        );

        expect(
            screen.getByText(w(locale, 'vault_pages.shares.shared')),
        ).toBeVisible();
        expect(
            screen.getByText(w(locale, 'vault_pages.shares.kept_stays')),
        ).toBeVisible();
        expect(tooWide(document.querySelector('main')!)).toEqual([]);
    },
);
