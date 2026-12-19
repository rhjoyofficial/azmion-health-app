// ScheduledChanges (plan-WP-09 decision 5a): every scheduled change of a key, all scopes, with its
// time in Dhaka, who set it, and "Cancel the scheduled change" when the user may edit.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ScheduledSettingChange } from '@/types/admin-pages';
import { ScheduledChanges } from './scheduled-changes';

const changes: ScheduledSettingChange[] = [
    {
        changeId: 'c1',
        scope: 'global',
        scopeId: null,
        scopeLabel: null,
        action: 'set',
        value: 2500,
        effectiveFrom: '2027-01-01T00:00:00+06:00',
        changedBy: 'Rafiq Hasan',
        cancelUrl:
            '/admin/settings/payments.platform_fee_bp/scheduled/c1/cancel',
    },
    {
        changeId: 'c2',
        scope: 'speciality',
        scopeId: 'sp-1',
        scopeLabel: 'Paediatrics',
        action: 'clear',
        value: null,
        effectiveFrom: '2027-02-01T00:00:00+06:00',
        changedBy: 'Rafiq Hasan',
        cancelUrl: null,
    },
];

describe('ScheduledChanges', () => {
    it('lists each change with its time and offers a cancel where allowed', async () => {
        const user = userEvent.setup();
        const onCancel = vi.fn();
        renderKit(
            <ScheduledChanges
                changes={changes}
                type="bp"
                settingKey="payments.platform_fee_bp"
                onCancel={onCancel}
            />,
        );

        expect(
            screen.getByText(/Scheduled for 01\/01\/2027/),
        ).toBeInTheDocument();
        expect(screen.getByText('25.00 %')).toBeInTheDocument();
        expect(screen.getByText(/Paediatrics/)).toBeInTheDocument();
        const cancels = screen.getAllByRole('button', {
            name: 'Cancel the scheduled change',
        });
        expect(cancels).toHaveLength(1);

        await user.click(cancels[0]!);

        expect(onCancel).toHaveBeenCalledWith(changes[0]);
    });

    it('shows nothing to do when there is no scheduled change', () => {
        renderKit(
            <ScheduledChanges
                changes={[]}
                type="bp"
                settingKey="payments.platform_fee_bp"
                onCancel={vi.fn()}
            />,
        );

        expect(screen.getByText('No change is scheduled.')).toBeInTheDocument();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'glossary words and no axe violation, %s',
        async (_name, look) => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <ScheduledChanges
                    changes={changes}
                    type="bp"
                    settingKey="payments.platform_fee_bp"
                    onCancel={vi.fn()}
                />,
                { locale: look.locale },
            );

            expect(
                screen.getByText(
                    look.locale === 'bn'
                        ? 'নির্ধারিত পরিবর্তন বাতিল করুন'
                        : 'Cancel the scheduled change',
                ),
            ).toBeInTheDocument();
            if (look.locale === 'bn') {
                expect(
                    screen.getByText(/01\/01\/2027 তারিখে কার্যকর হবে/),
                ).toBeInTheDocument();
            }
            await expectNoAxeViolations(container);
        },
    );
});
