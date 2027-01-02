// DC-18, the doctor's duty switch (plan-WP-11 decision 43): on duty, short break, off. It can be
// used while the doctor is on a running shift; otherwise it says why not. "With a patient" is no
// choice: the consultation sets it, and the switch waits until it ends. The switch shows what the
// server says, never what was pressed: an emergency call goes to whoever the server has on duty.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ShiftsPageProps } from '@/types/doctors-pages';

type DutyWord = 'available' | 'break' | 'off';

const WORDS: Record<
    NonNullable<ShiftsPageProps['duty']['availability']>,
    DutyWord
> = { available: 'available', busy: 'available', away: 'break', off: 'off' };

export function DutyStatusSwitch({ duty }: { duty: ShiftsPageProps['duty'] }) {
    const { t } = useI18n();
    const format = useFormat();
    const [saving, setSaving] = useState(false);
    const { availability, blockedBy, setUrl, shiftEndsAt } = duty;
    const value = availability === null ? 'off' : WORDS[availability];
    const hint =
        blockedBy !== null
            ? t(`roster.duty.blocked.${blockedBy}`)
            : t(`roster.duty.hint.${availability ?? 'off'}`);

    const set = (status: DutyWord) => {
        if (setUrl === null || status === value) {
            return;
        }

        setSaving(true);
        router.post(
            setUrl,
            { status },
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <div className="flex flex-col gap-3" aria-busy={saving}>
            <SegmentedControl<DutyWord>
                label={t('roster.duty.title')}
                value={value}
                onChange={set}
                disabled={setUrl === null || saving}
                options={(['available', 'break', 'off'] as const).map(
                    (word) => ({
                        value: word,
                        label: t(`roster.duty.${word}`),
                    }),
                )}
                className="w-full sm:max-w-md"
            />
            <p aria-live="polite" className="text-body text-text-secondary">
                {hint}
                {shiftEndsAt === null
                    ? null
                    : ` ${t('roster.duty.until', { time: format.moment(shiftEndsAt) })}`}
            </p>
        </div>
    );
}
