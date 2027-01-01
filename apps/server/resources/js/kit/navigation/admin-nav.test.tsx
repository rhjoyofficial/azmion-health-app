// The admin menu registry (shared base of WP-08 and WP-09, piece 4; plan-WP-09 decision 46, CR-15):
// ONE tree for the admin panel, each item with its words, its route and the permission key(s) that
// show it. The routes and permission keys are checked on the server side by
// tests/Feature/Admin/AdminNavTest.php; here: the shape, the words, the any-of filter, and that the
// admin work area really shows this tree.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { adminNav } from './admin-nav';
import { visibleNodes } from './nav-tree';
import type { NavNode } from './nav-tree';

function words(locale: 'bn' | 'en'): Record<string, string> {
    return JSON.parse(
        readFileSync(
            join(process.cwd(), 'lang/json/admin_nav', `${locale}.json`),
            'utf8',
        ),
    ) as Record<string, string>;
}

function walk(nodes: readonly NavNode[], depth = 1): [NavNode, number][] {
    return nodes.flatMap((node): [NavNode, number][] => [
        [node, depth],
        ...walk(node.children ?? [], depth + 1),
    ]);
}

function keysOf(nodes: readonly NavNode[]): string[] {
    return walk(nodes).map(([node]) => node.key);
}

const HOME = 'foundation.menus.read_own';
const SECURITY = 'accounts.security.manage_own';

describe('the admin menu registry', () => {
    it('has unique keys, at most three levels, and a word in both languages for every node', () => {
        const all = walk(adminNav);
        const keys = all.map(([node]) => node.key);
        const en = words('en');
        const bn = words('bn');

        expect(new Set(keys).size).toBe(keys.length);

        for (const [node, depth] of all) {
            expect(depth, node.key).toBeLessThanOrEqual(3);
            expect(node.labelKey, node.key).toMatch(/^admin_nav\./);
            expect(en[node.labelKey], node.key).toBeTruthy();
            expect(bn[node.labelKey], node.key).toBeTruthy();
        }
    });

    it('makes every item a page with keys, every group a list with an icon on the first level', () => {
        for (const [node, depth] of walk(adminNav)) {
            if (node.children) {
                expect(node.href, node.key).toBeUndefined();
                expect(node.permissions, node.key).toBeUndefined();
            } else {
                // The page of a health worker has an address of its own (plan-WP-24 decision 20).
                expect(node.href, node.key).toMatch(
                    /^\/(admin(\/[a-z0-9-]+)*|hw)$/,
                );
                expect(node.permissions?.length, node.key).toBeGreaterThan(0);
            }

            // The registry names its keys as a list; the single-key field is for the other menus.
            expect(node.permission, node.key).toBeUndefined();

            if (depth === 1) {
                expect(node.icon, node.key).toBeDefined();
            }
        }
    });

    it('ports the two items of the WP-07 menu, around the CR-15 groups', () => {
        expect(adminNav.map((node) => node.key)).toEqual([
            'home',
            'operations',
            'clinical',
            'finance',
            'services',
            'content',
            'settings',
            'reports',
            'security',
        ]);
        expect(adminNav[0]).toMatchObject({
            href: '/admin',
            permissions: [HOME],
        });
        expect(adminNav.at(-1)).toMatchObject({
            href: '/admin/settings/security',
            permissions: [SECURITY],
        });
    });

    it('has the blog topics under the blog, for the people who write it (plan-WP-10 decision 22a)', () => {
        expect(
            keysOf(visibleNodes(adminNav, ['admin.web_pages.edit'])),
        ).toEqual(['content', 'pages', 'blog', 'blog-topics']);
        expect(
            walk(adminNav).find(([node]) => node.key === 'blog-topics')?.[0],
        ).toMatchObject({
            href: '/admin/cms/topics',
            permissions: ['admin.web_pages.edit'],
        });
    });

    it('shows nothing to a person with no permission, and no empty group to anyone', () => {
        expect(visibleNodes(adminNav, [])).toEqual([]);
        expect(keysOf(visibleNodes(adminNav, [HOME, SECURITY]))).toEqual([
            'home',
            'security',
        ]);
        expect(keysOf(visibleNodes(adminNav, [SECURITY]))).toEqual([
            'security',
        ]);
    });
});

describe('a menu item with several permission keys', () => {
    const tree: NavNode[] = [
        {
            key: 'group',
            labelKey: 'admin_nav.settings',
            children: [
                {
                    key: 'either',
                    labelKey: 'admin_nav.roles',
                    href: '/admin/roles',
                    permissions: ['a.read', 'a.manage'],
                },
                {
                    key: 'other',
                    labelKey: 'admin_nav.brand',
                    href: '/admin/brand',
                    permissions: ['b.manage'],
                },
            ],
        },
    ];

    it('shows with any one of them', () => {
        expect(keysOf(visibleNodes(tree, ['a.read']))).toEqual([
            'group',
            'either',
        ]);
        expect(keysOf(visibleNodes(tree, ['a.manage', 'b.manage']))).toEqual([
            'group',
            'either',
            'other',
        ]);
    });

    it('is hidden with none of them, and its group with it', () => {
        expect(visibleNodes(tree, ['c.read'])).toEqual([]);
        expect(visibleNodes(tree, [])).toEqual([]);
    });

    it('is hidden when its list of keys is empty: no key never means everyone', () => {
        expect(
            visibleNodes(
                [
                    {
                        key: 'nobody',
                        labelKey: 'admin_nav.home',
                        href: '/admin',
                        permissions: [],
                    },
                ],
                ['a.read'],
            ),
        ).toEqual([]);
    });
});

describe('the admin work area', () => {
    function signedIn(permissions: string[]) {
        setPageProps(
            {
                auth: { user: { id: 'u1', name: 'Karim Uddin' }, permissions },
                sidebar: 'expanded',
                sampleMode: false,
            },
            '/admin',
        );
    }

    function menuLinks(name = 'Main menu'): string[] {
        const menu = screen.getByRole('navigation', { name });

        return within(menu)
            .queryAllByRole('link')
            .map((link) => `${link.textContent} ${link.getAttribute('href')}`);
    }

    it('shows the registry, in its own words', () => {
        signedIn([HOME, SECURITY]);
        renderKit(
            <AuthWorkArea surface="admin" title="Home" activeKey="home">
                <p>Body</p>
            </AuthWorkArea>,
        );

        expect(menuLinks()).toEqual([
            'Home /admin',
            'Security /admin/settings/security',
        ]);
        expect(screen.getByRole('link', { name: 'Home' })).toHaveAttribute(
            'aria-current',
            'page',
        );
    });

    it('says the words in Bangla', () => {
        signedIn([HOME, SECURITY]);
        renderKit(
            <AuthWorkArea surface="admin" title="Home" activeKey="home">
                <p>Body</p>
            </AuthWorkArea>,
            { locale: 'bn' },
        );

        expect(menuLinks('প্রধান মেনু')).toEqual([
            'হোম /admin',
            'নিরাপত্তা /admin/settings/security',
        ]);
    });

    it('hides an item the person has no key for', () => {
        signedIn([HOME]);
        renderKit(
            <AuthWorkArea surface="admin" title="Home" activeKey="home">
                <p>Body</p>
            </AuthWorkArea>,
        );

        expect(menuLinks()).toEqual(['Home /admin']);
    });
});
