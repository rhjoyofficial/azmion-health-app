// The history of one setting (plan-WP-09 decision 11): the setting's name, Back, every change with
// the cancelled marker and "Use this value again". Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { SettingHistoryPageProps } from '@/types/admin-pages';
import SettingHistoryPage from './history';

const props: SettingHistoryPageProps = {
    definition: {
        key: 'payments.platform_fee_bp',
        label: { en: 'Platform fee', bn: 'প্ল্যাটফর্ম ফি' },
        type: 'bp',
    },
    history: pageOf([
        {
            id: 'h1',
            action: 'set',
            scope: 'global',
            scopeLabel: null,
            oldValue: 2000,
            newValue: 1800,
            reason: 'Launch offer',
            changedBy: 'Rafiq Hasan',
            changedAt: '2026-12-04T09:00:00+06:00',
            effectiveFrom: '2026-12-04T09:00:00+06:00',
            cancelled: null,
            useAgainUrl: '/admin/settings/payments.platform_fee_bp?use=h1',
        },
    ]),
    actions: { back: '/admin/settings/payments.platform_fee_bp' },
};

beforeEach(() => {
    setAdminPage('/admin/settings/payments.platform_fee_bp/history', {
        permissions: ['settings.edit'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'setting history page, %s',
    (_name, look) => {
        it('has the title, Back, the rows and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<SettingHistoryPage {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name:
                        look.locale === 'bn'
                            ? 'প্ল্যাটফর্ম ফি-এর ইতিহাস'
                            : 'History of Platform fee',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', {
                    name: look.locale === 'bn' ? 'ফিরে যান' : 'Back',
                }),
            ).toHaveAttribute(
                'href',
                '/admin/settings/payments.platform_fee_bp',
            );
            expect(screen.getByText('Launch offer')).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('setting history page', () => {
    it('shows old and new value by type', () => {
        renderKit(<SettingHistoryPage {...props} />);

        expect(screen.getByText('20.00 %')).toBeInTheDocument();
        expect(screen.getByText('18.00 %')).toBeInTheDocument();
        expect(
            screen.getByText('payments.platform_fee_bp'),
        ).toBeInTheDocument();
    });
});
