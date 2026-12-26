// A setting value shown by its type (plan-WP-09 decision 9): bp as a percent with two decimals
// in the digits money uses (step 5, D4), money in whole taka, a number with the unit its key
// names, bool On / Off, lists as chips, and the json shapes the catalogue uses (bilingual text, a
// rate limit, named values). Text is text: nothing is printed as markup.
import { Badge } from '@/kit/display/badge';
import { formatPercent } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import { useFormat } from '@/kit/i18n/hooks';
import { cn } from '@/lib/utils';
import type { SettingType, SettingValue } from '@/types/admin-pages';

export type Unit = 'minutes' | 'hours' | 'days' | 'seconds' | 'mb' | 'kb';

/** A key that names its unit in its middle. */
const unitsByKey: Record<string, Unit> = { 'booking.max_days_ahead': 'days' };

/** The unit a number setting carries in its key (`noshow.patient_grace_minutes`). */
export function unitOf(settingKey: string): Unit | null {
    if (settingKey in unitsByKey) {
        return unitsByKey[settingKey];
    }

    const match = /_(minutes|hours|days|seconds|mb|kb)$/.exec(settingKey);

    return match ? (match[1] as Unit) : null;
}

/** Basis points as the percent a person types, Latin digits: 1850 -> "18.50" (the editor's box). */
export function bpToPercent(bp: number): string {
    return formatPercent(bp);
}

export function isRatePair(value: SettingValue | undefined): value is number[] {
    return (
        Array.isArray(value) &&
        value.length === 2 &&
        value.every((item) => typeof item === 'number')
    );
}

export function isBilingual(
    value: SettingValue | undefined,
): value is { bn: string; en: string } {
    return (
        typeof value === 'object' &&
        value !== null &&
        !Array.isArray(value) &&
        Object.keys(value).sort().join(',') === 'bn,en' &&
        typeof value.bn === 'string' &&
        typeof value.en === 'string'
    );
}

type Format = ReturnType<typeof useFormat>;

function plain(value: SettingValue): string {
    if (value === null) {
        return '';
    }

    if (typeof value === 'object') {
        return JSON.stringify(value);
    }

    return String(value);
}

/**
 * The value as lines of text: one line for most types, one line per item for a list or a map
 * (shown as chips or rows). Null or missing gives "Not set".
 */
export function valueLines(
    t: Translate,
    format: Format,
    locale: 'bn' | 'en',
    type: SettingType,
    value: SettingValue | undefined,
    settingKey: string,
): { lines: string[]; chips: boolean } {
    if (value === null || value === undefined) {
        return { lines: [t('admin_settings.value.not_set')], chips: false };
    }

    switch (type) {
        case 'bool':
            return {
                lines: [
                    t(
                        value
                            ? 'admin_settings.value.on'
                            : 'admin_settings.value.off',
                    ),
                ],
                chips: false,
            };
        case 'bp':
            return {
                lines: [
                    typeof value === 'number'
                        ? t('admin_settings.value.percent', {
                              n: format.percent(value),
                          })
                        : plain(value),
                ],
                chips: false,
            };
        case 'money_taka':
            return {
                lines: [
                    typeof value === 'number'
                        ? format.money(value)
                        : plain(value),
                ],
                chips: false,
            };
        case 'int':
        case 'duration': {
            const unit = unitOf(settingKey);
            const n =
                typeof value === 'number' ? format.number(value) : plain(value);

            return {
                lines: [unit ? t(`admin_settings.unit.${unit}`, { n }) : n],
                chips: false,
            };
        }
        case 'text_list':
        case 'int_list':
            return {
                lines: Array.isArray(value)
                    ? value.map((item) => plain(item as SettingValue))
                    : [plain(value)],
                chips: true,
            };
        case 'json': {
            if (isBilingual(value)) {
                return { lines: [value[locale]], chips: false };
            }

            if (isRatePair(value)) {
                return {
                    lines: [
                        t('admin_settings.value.rate', {
                            count: value[0]!,
                            minutes: value[1]!,
                        }),
                    ],
                    chips: false,
                };
            }

            if (typeof value === 'object' && !Array.isArray(value)) {
                return {
                    lines: Object.entries(value).map(([name, item]) =>
                        isRatePair(item)
                            ? `${name}: ${t('admin_settings.value.rate', {
                                  count: item[0]!,
                                  minutes: item[1]!,
                              })}`
                            : `${name}: ${plain(item)}`,
                    ),
                    chips: false,
                };
            }

            return { lines: [plain(value)], chips: false };
        }
        default:
            return { lines: [plain(value)], chips: false };
    }
}

export function ValueView({
    type,
    value,
    settingKey,
    className,
}: {
    type: SettingType;
    value: SettingValue | undefined;
    settingKey: string;
    className?: string;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const { lines, chips } = valueLines(
        t,
        format,
        locale,
        type,
        value,
        settingKey,
    );

    if (chips) {
        return (
            <span className={cn('flex flex-wrap gap-1', className)}>
                {lines.map((line, index) => (
                    <Badge key={`${line}-${index}`}>{line}</Badge>
                ))}
            </span>
        );
    }

    if (lines.length > 1) {
        return (
            <span className={cn('flex flex-col gap-0.5', className)}>
                {lines.map((line, index) => (
                    <span key={`${line}-${index}`} className="break-words">
                        {line}
                    </span>
                ))}
            </span>
        );
    }

    return (
        <span className={cn('text-body-strong break-words', className)}>
            {lines[0]}
        </span>
    );
}
