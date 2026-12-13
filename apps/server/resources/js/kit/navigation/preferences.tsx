// LanguageToggle 6:152 and the low-data switch of the website (FR-ACC-09, FR-WEB-06).
// Language: POST /locale (CSRF, validated against the enabled languages, cookie for a year), then
// the server answers with the page in the new language; hidden when only one language is on (R14).
// Low data: the `dorodi_low_data` cookie (1 or 0, departure 11) and a reload of the props; saving
// both choices into the user's row with an audit line is WP-08.
import { router } from '@inertiajs/react';
import { Globe, SignalLow } from 'lucide-react';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { update as updateLocale } from '@/routes/locale';
import type { Locale } from '@/types/ui-kit';

const LOW_DATA_COOKIE = 'dorodi_low_data';
const ONE_YEAR_SECONDS = 60 * 60 * 24 * 365;

/** Each language is named in its own words (বাংলা, English), whatever the page language. */
const ownName: Record<Locale, string> = { bn: 'বাংলা', en: 'English' };

function changeLocale(locale: Locale) {
    router.post(updateLocale.url(), { locale }, { preserveScroll: true });
}

export function LanguageToggle({
    variant = 'segmented',
    tone = 'ink',
    className,
}: {
    /** segmented = the 6:152 pill; link = globe + the other language (website top bar);
     *  inline = both names side by side (website footer). */
    variant?: 'segmented' | 'link' | 'inline';
    tone?: 'ink' | 'light';
    className?: string;
}) {
    const { t } = useI18n();
    const { locale, locales } = usePrefs();

    if (locales.length < 2) {
        return null;
    }

    if (variant === 'segmented') {
        return (
            <SegmentedControl<Locale>
                className={className}
                label={t('common.language.label')}
                value={locale}
                onChange={(next) => {
                    if (next !== locale) {
                        changeLocale(next);
                    }
                }}
                options={locales.map((code) => ({
                    value: code,
                    label: ownName[code],
                }))}
            />
        );
    }

    const textTone =
        tone === 'ink' ? 'text-text-primary' : 'text-text-on-inverse-muted';

    if (variant === 'link') {
        const other = locales.find((code) => code !== locale) ?? locale;

        return (
            <button
                type="button"
                lang={other}
                onClick={() => changeLocale(other)}
                className={cn(
                    'inline-flex min-h-touch items-center gap-1 rounded-sm px-2 text-body hover:bg-surface-sunken',
                    textTone,
                    className,
                )}
            >
                <Icon icon={Globe} size="sm" />
                {ownName[other]}
            </button>
        );
    }

    return (
        <div
            role="group"
            aria-label={t('common.language.label')}
            className={cn(
                'inline-flex items-center gap-1 text-small',
                textTone,
                className,
            )}
        >
            <Icon icon={Globe} size="sm" />
            {locales.map((code, index) => (
                <span key={code} className="inline-flex items-center gap-1">
                    {index > 0 ? <span aria-hidden="true">|</span> : null}
                    <button
                        type="button"
                        lang={code}
                        aria-pressed={code === locale}
                        onClick={() => {
                            if (code !== locale) {
                                changeLocale(code);
                            }
                        }}
                        className={cn(
                            'min-h-touch rounded-sm px-1 underline-offset-4 hover:underline',
                            code === locale && 'font-semibold',
                        )}
                    >
                        {ownName[code]}
                    </button>
                </span>
            ))}
        </div>
    );
}

export function LowDataToggle({ className }: { className?: string }) {
    const { t } = useI18n();
    const { low_data: on } = usePrefs();

    return (
        <button
            type="button"
            aria-pressed={on}
            onClick={() => {
                document.cookie = `${LOW_DATA_COOKIE}=${on ? '0' : '1'}; path=/; max-age=${ONE_YEAR_SECONDS}; SameSite=Lax`;
                router.reload();
            }}
            className={cn(
                'inline-flex min-h-touch items-center gap-1.5 rounded-full px-3 text-caption transition-colors motion-reduce:transition-none',
                on
                    ? 'bg-surface-primary-subtle text-text-link'
                    : 'text-text-secondary hover:bg-surface-sunken',
                className,
            )}
        >
            <Icon icon={SignalLow} size="sm" />
            {t('nav.low_data.label')}
        </button>
    );
}
