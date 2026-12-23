// The profile completeness bar (FR-ACC-17, PA-84, plan-WP-08 decision 5): the server counts the
// filled required fields; this shows the percent in words and as a progress bar, and under 100%
// asks to complete the profile and names the fields still missing.
import { useId } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { RequiredProfileField } from '@/types/accounts-pages';

export function CompletenessBar({
    pct,
    missing,
    className,
}: {
    /** 0 to 100, as the server computed it. */
    pct: number;
    missing: RequiredProfileField[];
    className?: string;
}) {
    const { t } = useI18n();
    const labelId = useId();
    const value = Math.min(100, Math.max(0, Math.round(pct)));

    return (
        <div className={cn('flex flex-col gap-2', className)}>
            <p id={labelId} className="text-body-strong text-text-primary">
                {t('accounts.completeness.label', { n: value })}
            </p>
            <div
                role="progressbar"
                aria-labelledby={labelId}
                aria-valuenow={value}
                aria-valuemin={0}
                aria-valuemax={100}
                className="h-2 overflow-hidden rounded-full bg-surface-sunken"
            >
                <div
                    className="h-full rounded-full bg-surface-primary"
                    style={{ width: `${value}%` }}
                />
            </div>
            {value < 100 ? (
                <div className="flex flex-col gap-1">
                    <p className="text-label text-text-primary">
                        {t('accounts.completeness.prompt')}
                    </p>
                    {missing.length > 0 ? (
                        <>
                            <p className="text-small text-text-secondary">
                                {t('accounts.completeness.missing')}
                            </p>
                            <ul className="flex list-disc flex-col gap-0.5 pl-6 text-body text-text-primary">
                                {missing.map((field) => (
                                    <li key={field}>
                                        {t(
                                            `accounts.completeness.field.${field}`,
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}
