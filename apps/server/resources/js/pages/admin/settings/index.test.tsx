// AD-32 settings list (plan-WP-09 decisions 7, 9, 10): the groups on the left, search and scope
// filter, each listed row with its value (or none for a user who may only open the history), the
// override count, the next scheduled change and its link; brand rows read-only with a link to the
// Brand page. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    SettingListRow,
    SettingsIndexPageProps,
} from '@/types/admin-pages';
import SettingsIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

function row(over: Partial<SettingListRow>): SettingListRow {
    return {
        key: 'payments.platform_fee_bp',
        group: 'money',
        label: { en: 'Platform fee', bn: 'প্ল্যাটফর্ম ফি' },
        type: 'bp',
        value: 2000,
        canSeeValue: true,
        canEdit: true,
        canSeeHistory: true,
        sensitive: true,
        stepUpClass: 'money',
        overrideCount: 2,
        nextScheduledAt: '2027-01-01T00:00:00+06:00',
        showUrl: '/admin/settings/payments.platform_fee_bp',
        ...over,
    };
}

const props: SettingsIndexPageProps = {
    settings: pageOf([
        row({}),
        row({
            key: 'noshow.patient_grace_minutes',
            label: { en: 'Patient no-show grace', bn: 'রোগীর অনুপস্থিতির সময়' },
            type: 'int',
            value: 10,
            overrideCount: 0,
            nextScheduledAt: null,
            stepUpClass: 'none',
            showUrl: '/admin/settings/noshow.patient_grace_minutes',
        }),
        row({
            key: 'brand.name_en',
            group: 'brand',
            label: { en: 'Product name', bn: 'পণ্যের নাম' },
            type: 'text',
            value: 'Dorodi',
            overrideCount: 0,
            nextScheduledAt: null,
            stepUpClass: 'brand',
            showUrl: '/admin/brand',
        }),
    ]),
    groups: [
        { key: 'money', label: { en: 'Money', bn: 'টাকা' } },
        { key: 'brand', label: { en: 'Brand', bn: 'ব্র্যান্ড' } },
    ],
    filters: { group: null, q: null, scope: null },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/settings', { permissions: ['settings.edit'] });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'settings list, %s',
    (_name, look) => {
        it('has the title, the groups, the rows and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<SettingsIndex {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: look.locale === 'bn' ? 'সেটিংস' : 'Settings',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('button', {
                    name: look.locale === 'bn' ? 'টাকা' : 'Money',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getAllByText('payments.platform_fee_bp').length,
            ).toBeGreaterThan(0);
            await expectNoAxeViolations(container);
        });
    },
);

describe('settings list', () => {
    it('shows each value by its type, the override count and the next change', () => {
        renderKit(<SettingsIndex {...props} />);

        expect(screen.getByText('20.00 %')).toBeInTheDocument();
        expect(screen.getByText('10 minutes')).toBeInTheDocument();
        expect(screen.getByText('2 overrides')).toBeInTheDocument();
        expect(screen.getByText(/01\/01\/2027/)).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: /Change.*Platform fee/ }),
        ).toHaveAttribute('href', '/admin/settings/payments.platform_fee_bp');
    });

    it('a brand row leads whoever may not edit it to its history', () => {
        const brand = props.settings.data.find(
            (one) => one.stepUpClass === 'brand',
        )!;
        renderKit(
            <SettingsIndex
                {...props}
                settings={pageOf([
                    {
                        ...brand,
                        canSeeValue: false,
                        canEdit: false,
                        value: null,
                        showUrl: '/admin/settings/brand.name_en/history',
                    },
                ])}
            />,
        );

        expect(
            screen.getByRole('link', { name: /History.*Product name/ }),
        ).toHaveAttribute('href', '/admin/settings/brand.name_en/history');
        expect(screen.queryByText(/Edit on the Brand page/)).toBeNull();
    });

    it('a brand row is read-only and links to the Brand page', () => {
        renderKit(<SettingsIndex {...props} />);

        const link = screen.getByRole('link', {
            name: /Edit on the Brand page.*Product name/,
        });
        expect(link).toHaveAttribute('href', '/admin/brand');
        expect(
            screen.queryByRole('link', { name: /Change.*Product name/ }),
        ).toBeNull();
    });

    it('a row the user may not see shows no value, only the history', () => {
        renderKit(
            <SettingsIndex
                {...props}
                settings={pageOf([
                    row({
                        value: undefined,
                        canSeeValue: false,
                        canEdit: false,
                        overrideCount: 0,
                        nextScheduledAt: null,
                    }),
                ])}
            />,
        );

        expect(screen.queryByText('20.00 %')).toBeNull();
        expect(screen.getByText('Not shown to your role')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: /History.*Platform fee/ }),
        ).toHaveAttribute('href', '/admin/settings/payments.platform_fee_bp');
    });

    it('a group asks the server for that group', async () => {
        const user = userEvent.setup();
        renderKit(<SettingsIndex {...props} />);

        await user.click(screen.getByRole('button', { name: 'Money' }));

        expect(get).toHaveBeenCalledWith(
            '/admin/settings',
            { filter: { group: 'money' } },
            expect.objectContaining({ only: ['settings'] }),
        );
    });

    it('the chosen group is marked', () => {
        setAdminPage('/admin/settings?filter[group]=money', {
            permissions: ['settings.edit'],
        });
        renderKit(
            <SettingsIndex
                {...props}
                filters={{ group: 'money', q: null, scope: null }}
            />,
        );

        const groups = screen.getByRole('navigation', { name: 'Groups' });
        expect(
            within(groups).getByRole('button', { name: 'Money' }),
        ).toHaveAttribute('aria-current', 'true');
    });

    it('nothing listed: the empty state', () => {
        renderKit(<SettingsIndex {...props} settings={pageOf([])} />);

        expect(screen.getByText('No setting to show')).toBeInTheDocument();
    });
});
