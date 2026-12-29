// Whose health records is this page about? The bar "acting for" and the words of the page name ONE
// person, the one of the page, whoever is picked on the home page: under a bar that names somebody
// else a paper is saved for the wrong person, and that can never be changed (plan-WP-18 decision 18).
import { screen } from '@testing-library/react';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { setPageProps } from '@/kit/test/browser-setup';
import { renderKit } from '@/kit/test/render';
import { vaultPageStates } from '@/kit/test/vault-pages';
import VaultAdd from './add';
import VaultIndex from './index';
import VaultItem from './item';
import VaultShareNew from './share-new';
import VaultShares from './shares';
import VaultTimeline from './timeline';

const child = { personName: 'Tuni', barName: 'Tuni' };
const own = { personName: 'Rahima Begum', barName: null };

const pages: Record<
    string,
    (whose: typeof child | typeof own) => ReactElement
> = {
    list: (whose) => (
        <VaultIndex
            {...vaultPageStates['patient/vault/index'].full.props}
            {...whose}
        />
    ),
    'one paper': (whose) => (
        <VaultItem
            {...vaultPageStates['patient/vault/item'].full.props}
            {...whose}
        />
    ),
    add: (whose) => (
        <VaultAdd
            {...vaultPageStates['patient/vault/add'].full.props}
            {...whose}
        />
    ),
    timeline: (whose) => (
        <VaultTimeline
            {...vaultPageStates['patient/vault/timeline'].full.props}
            {...whose}
        />
    ),
    shares: (whose) => (
        <VaultShares
            {...vaultPageStates['patient/vault/shares'].full.props}
            {...whose}
        />
    ),
    share: (whose) => (
        <VaultShareNew
            {...vaultPageStates['patient/vault/share-new'].full.props}
            {...whose}
        />
    ),
    'share, no paper yet': (whose) => (
        <VaultShareNew
            {...vaultPageStates['patient/vault/share-new'].empty.props}
            {...whose}
        />
    ),
};

const bars = () => [
    ...document.querySelectorAll<HTMLElement>('[data-acting-for]'),
];

beforeEach(() => {
    // On the home page the parent picked the other child.
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Rahima Begum' },
                permissions: ['vault.records.read'],
            },
            sidebar: 'expanded',
            sampleMode: false,
            pickedPerson: {
                personId: 'p3',
                name: 'Rafi',
                backUrl: '/app/people/p1/pick',
                mayReadVault: true,
            },
        },
        '/app/people/p2/vault',
    );
});

describe.each(Object.keys(pages))('the page "%s"', (name) => {
    it('names the child of the page in the bar and in its words, not the picked one', () => {
        renderKit(pages[name](child));

        // The pick is there: the menu entry goes on following it.
        expect(
            document.querySelector('a[href="/app/people/p3/vault"]'),
        ).not.toBeNull();
        expect(bars()).toHaveLength(1);
        expect(bars()[0]).toBeVisible();
        expect(bars()[0]).toHaveTextContent('Tuni');
        expect(bars()[0]).not.toHaveTextContent('Rafi');
        // The bar is about the page: it cannot end the pick, so it has no button.
        expect(bars()[0].querySelector('a, button')).toBeNull();
        // The page without a paper has one sentence and no name.
        if (name !== 'share, no paper yet') {
            expect(
                `${screen.getByRole('heading', { level: 1 }).textContent} ${document.querySelector('main')?.textContent}`,
            ).toContain('Tuni');
        }
    });

    it('has no bar on the own records', () => {
        renderKit(pages[name](own));

        expect(bars()).toHaveLength(0);
    });
});
