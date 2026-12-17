// Light, Night, System (Night sample 57:2418). Writes the allow-listed `appearance` cookie.
import { Monitor, Moon, Sun } from 'lucide-react';
import { useAppearance } from '@/hooks/use-appearance';
import type { Appearance } from '@/hooks/use-appearance';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { useI18n } from '@/kit/i18n/i18n';

export function ThemeToggle({ className }: { className?: string }) {
    const { appearance, updateAppearance } = useAppearance();
    const { t } = useI18n();

    return (
        <SegmentedControl<Appearance>
            className={className}
            label={t('common.theme.label')}
            value={appearance}
            onChange={updateAppearance}
            options={[
                { value: 'light', label: t('common.theme.light'), icon: Sun },
                { value: 'dark', label: t('common.theme.night'), icon: Moon },
                {
                    value: 'system',
                    label: t('common.theme.system'),
                    icon: Monitor,
                },
            ]}
        />
    );
}
