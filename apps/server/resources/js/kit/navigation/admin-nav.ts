// The ONE menu tree of the admin panel (shared base of WP-08 and WP-09; plan-WP-09 decision 46,
// CR-15: group > item > sub-item). Every item names its words (`admin_nav.*`), its page and the
// permission key(s) that show it: the sidebar shows an item when `auth.permissions` holds ANY ONE
// of its keys, and a group when one of its items shows. Hiding is display only; the server
// authorises every route.
//
// How to add a page (each work package adds its own, in its own block, under the right group):
// 1. the item here: `key` (unique in the tree), `labelKey`, `href` (the literal path of a GET route
//    on the admin surface), `permissions` (the key its route asks for with `can:`; an item with
//    more than one key only on a route with `can_any:` of exactly those keys);
// 2. its words in lang/json/admin_nav/bn.json and en.json;
// 3. its line in ADMIN_NAV_LEAVES of tests/Feature/Admin/AdminNavTest.php.
// That test reads this file as text, so the tree below must stay plain data: strings in single
// quotes, numbers, icon names, lists and objects. No calls, no spreads, no conditions. The list
// is the last statement of the file (only white space and line comments after it), and its name
// appears once, in its own line: nothing in this file changes the list after it is written.
import {
    ChartColumn,
    FileText,
    Gift,
    House,
    Settings,
    ShieldCheck,
    Stethoscope,
    Users,
    Wallet,
} from 'lucide-react';
import type { NavNode } from './nav-tree';

export const adminNav: NavNode[] = [
    {
        key: 'home',
        labelKey: 'admin_nav.home',
        icon: House,
        href: '/admin',
        permissions: ['foundation.menus.read_own'],
    },
    {
        key: 'operations',
        labelKey: 'admin_nav.operations',
        icon: Users,
        children: [],
    },
    {
        key: 'clinical',
        labelKey: 'admin_nav.clinical',
        icon: Stethoscope,
        children: [],
    },
    {
        key: 'finance',
        labelKey: 'admin_nav.finance',
        icon: Wallet,
        children: [],
    },
    {
        key: 'services',
        labelKey: 'admin_nav.services',
        icon: Gift,
        children: [],
    },
    {
        key: 'content',
        labelKey: 'admin_nav.content',
        icon: FileText,
        children: [],
    },
    {
        key: 'settings',
        labelKey: 'admin_nav.settings',
        icon: Settings,
        children: [],
    },
    {
        key: 'reports',
        labelKey: 'admin_nav.reports',
        icon: ChartColumn,
        children: [],
    },
    {
        key: 'security',
        labelKey: 'admin_nav.security',
        icon: ShieldCheck,
        href: '/admin/settings/security',
        permissions: ['accounts.security.manage_own'],
    },
];
