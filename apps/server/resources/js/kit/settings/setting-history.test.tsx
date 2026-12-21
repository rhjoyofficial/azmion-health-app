// SettingHistory (plan-WP-09 decision 11): who, when (Dhaka), scope, action, old and new value,
// reason, effective time; a cancelled change stays, marked "Cancelled" with who and when; "Use this
// value again" only where the server gives the link. Paginated, newest first (the server's order).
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
import type { SettingHistoryRow } from '@/types/admin-pages';
import { SettingHistory } from './setting-history';

const rows: SettingHistoryRow[] = [
    {
        id: 'h2',
        action: 'set',
        scope: 'global',
        scopeLabel: null,
        oldValue: 2000,
        newValue: 2500,
        reason: 'New year price',
        changedBy: 'Rafiq Hasan',
        changedAt: '2026-12-10T09:00:00+06:00',
        effectiveFrom: '2027-01-01T00:00:00+06:00',
        cancelled: { by: 'Shahana Begum', at: '2026-12-12T10:00:00+06:00' },
        useAgainUrl: '/admin/settings/payments.platform_fee_bp?use=h2',
    },
    {
        id: 'h1',
        action: 'clear',
        scope: 'speciality',
        scopeLabel: 'Paediatrics',
        oldValue: 1500,
        newValue: null,
        reason: 'Offer ended',
        changedBy: 'Rafiq Hasan',
        changedAt: '2026-12-01T09:00:00+06:00',
        effectiveFrom: '2026-12-01T09:00:00+06:00',
        cancelled: null,
        useAgainUrl: null,
    },
];

beforeEach(() => {
    setAdminPage('/admin/settings/payments.platform_fee_bp/history');
});

describe('SettingHistory', () => {
    it('shows each change, the cancelled marker and the use-again link', () => {
        renderKit(
            <SettingHistory
                data={pageOf(rows)}
                type="bp"
                settingKey="payments.platform_fee_bp"
            />,
        );

        expect(screen.getByText('New year price')).toBeInTheDocument();
        expect(screen.getByText('25.00 %')).toBeInTheDocument();
        expect(screen.getAllByText(/Cancelled/).length).toBeGreaterThan(0);
        expect(screen.getByText(/Shahana Begum/)).toBeInTheDocument();
        expect(screen.getByText(/Paediatrics/)).toBeInTheDocument();
        const links = screen.getAllByRole('link', {
            name: 'Use this value again',
        });
        expect(links).toHaveLength(1);
        expect(links[0]).toHaveAttribute(
            'href',
            '/admin/settings/payments.platform_fee_bp?use=h2',
        );
    });

    it('says when there is no history', () => {
        renderKit(
            <SettingHistory
                data={pageOf([])}
                type="bp"
                settingKey="payments.platform_fee_bp"
            />,
        );

        expect(
            screen.getByText('No changes are recorded yet.'),
        ).toBeInTheDocument();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'glossary words and no axe violation, %s',
        async (_name, look) => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <SettingHistory
                    data={pageOf(rows)}
                    type="bp"
                    settingKey="payments.platform_fee_bp"
                />,
                { locale: look.locale },
            );

            if (look.locale === 'bn') {
                expect(
                    screen.getAllByText(/বাতিল হয়েছে/).length,
                ).toBeGreaterThan(0);
                expect(
                    screen.getByRole('link', {
                        name: 'এই মানটি আবার ব্যবহার করুন',
                    }),
                ).toBeInTheDocument();
            }
            await expectNoAxeViolations(container);
        },
    );
});
