// WP-09 step 5 follow-up D5c (screens.md R1-19; the owner's round of 21 Dec): the record history
// page never marks Home in the menu. It marks the subject's own menu item when the subject has one
// (roles, staff, a rule data kind, areas), and none for a CMS entry (a page or a post, with no item
// of its own at that address).
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { recordHistory } from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { RecordHistoryPageProps } from '@/types/admin-pages';
import RecordHistory from './history';

/** Every key a menu item of these subjects asks, and Home's. */
const permissions = [
    'foundation.menus.read_own',
    'foundation.roles.manage',
    'foundation.users.lock',
    'admin.clinical_rules.read',
    'admin.areas.manage',
    'admin.web_pages.edit',
    'accounts.data_rights.process',
    'accounts.patient_lookup',
];

type Subject = RecordHistoryPageProps['subject']['type'];

const cases: [Subject, string, string | null][] = [
    ['role', '/admin/roles/r-ops/history', 'admin_nav.roles'],
    ['staff', '/admin/staff/u7/history', 'admin_nav.staff'],
    [
        'rule_set',
        '/admin/rule-data/medicine-rules/set-3/history',
        'admin_nav.medicine_rules',
    ],
    [
        'rule_set',
        '/admin/rule-data/helplines/set-1/history',
        'admin_nav.helplines',
    ],
    ['area', '/admin/areas/u1/history', 'admin_nav.areas'],
    ['cms_entry', '/admin/cms/entries/p3/history', null],
    [
        'data_request',
        '/admin/data-requests/r1/history',
        'admin_nav.data_requests',
    ],
    [
        'account',
        '/admin/accounts/lookups/l1/history',
        'admin_nav.patient_lookup',
    ],
];

describe('record history page, the menu (D5c)', () => {
    it.each(cases)(
        'a %s history at %s marks its own item, never Home',
        (type, url, item) => {
            setAdminPage(url, { permissions });
            renderKit(
                <RecordHistory
                    {...recordHistory()}
                    subject={{ type, label: 'Sample record' }}
                />,
            );

            expect(
                screen.getByRole('link', { name: w('en', 'admin_nav.home') }),
            ).not.toHaveAttribute('aria-current');

            const marked = screen
                .queryAllByRole('link', { current: 'page' })
                .map((link) => link.textContent?.trim());

            expect(marked).toEqual(item === null ? [] : [w('en', item)]);
        },
    );
});
