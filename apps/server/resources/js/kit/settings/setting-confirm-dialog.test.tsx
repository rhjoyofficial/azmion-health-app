// SettingConfirmDialog (AD-33, plan-WP-09 decisions 8 and 9): old and new value side by side,
// the effect note, the scheduled time, the warnings (shown, never blocking), the reason (required),
// the step-up note; Save gives the reason back. Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    SettingDefinitionProp,
    SettingPreview,
} from '@/types/admin-pages';
import { SettingConfirmDialog } from './setting-confirm-dialog';

const definition: SettingDefinitionProp = {
    key: 'payments.platform_fee_bp',
    label: { en: 'Platform fee', bn: 'প্ল্যাটফর্ম ফি' },
    description: { en: 'Our share.', bn: 'আমাদের অংশ।' },
    type: 'bp',
    min: 0,
    max: 10000,
    allowed: null,
    scopes: ['global', 'speciality'],
    effect: 'new_records',
    sensitive: true,
    needsStepUp: true,
    stepUpClass: 'money',
    default: 2000,
};

const preview: SettingPreview = {
    value: 1800,
    effect: 'new_records',
    effectiveFrom: '2026-12-19T10:00:00+06:00',
    problems: [],
    warnings: [
        'Stricter than the default: people may be locked out of sign-in',
    ],
};

function open(
    over: Partial<Parameters<typeof SettingConfirmDialog>[0]> = {},
    locale: 'en' | 'bn' = 'en',
) {
    const onConfirm = vi.fn();
    const view = renderKit(
        <SettingConfirmDialog
            open
            onOpenChange={vi.fn()}
            definition={definition}
            oldValue={2000}
            preview={preview}
            scheduled={false}
            stepUp
            onConfirm={onConfirm}
            {...over}
        />,
        { locale },
    );

    return { ...view, onConfirm };
}

describe('SettingConfirmDialog', () => {
    it('shows old and new value, the effect note and the warning', () => {
        open();

        expect(
            screen.getByRole('alertdialog', { name: 'Change Platform fee?' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText('payments.platform_fee_bp'),
        ).toBeInTheDocument();
        expect(screen.getByText('Old value')).toBeInTheDocument();
        expect(screen.getByText('20.00 %')).toBeInTheDocument();
        expect(screen.getByText('New value')).toBeInTheDocument();
        expect(screen.getByText('18.00 %')).toBeInTheDocument();
        expect(
            screen.getByText('Applies to new records only'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'Stricter than the default: people may be locked out of sign-in',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'This change asks for your PIN or authenticator code again.',
            ),
        ).toBeInTheDocument();
    });

    it('needs a reason, then gives it back', async () => {
        const user = userEvent.setup();
        const { onConfirm } = open();

        const save = screen.getByRole('button', { name: 'Save change' });
        expect(save).toBeDisabled();
        await user.type(
            screen.getByRole('textbox', { name: /Reason for the change/ }),
            'Launch offer',
        );
        await user.click(save);

        expect(onConfirm).toHaveBeenCalledWith('Launch offer');
    });

    it('says the time of a scheduled change', () => {
        open({
            scheduled: true,
            preview: {
                ...preview,
                effect: 'now',
                effectiveFrom: '2027-01-01T09:00:00+06:00',
            },
        });

        expect(
            screen.getByText(/Scheduled for 01\/01\/2027/),
        ).toBeInTheDocument();
    });

    it('says a change takes effect now', () => {
        open({ preview: { ...preview, effect: 'now' } });

        expect(screen.getByText('Takes effect now')).toBeInTheDocument();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'glossary words and no axe violation, %s',
        async (_name, look) => {
            applyTheme(look.theme);
            open({}, look.locale);

            if (look.locale === 'bn') {
                expect(screen.getByText('আগের মান')).toBeInTheDocument();
                expect(screen.getByText('নতুন মান')).toBeInTheDocument();
                expect(
                    screen.getByText('শুধু নতুন রেকর্ডে প্রযোজ্য'),
                ).toBeInTheDocument();
                expect(screen.getByText(/পরিবর্তনের কারণ/)).toBeInTheDocument();
            } else {
                expect(
                    screen.getByText(/Reason for the change/),
                ).toBeInTheDocument();
            }

            await expectNoAxeViolations(document.body);
        },
    );
});
