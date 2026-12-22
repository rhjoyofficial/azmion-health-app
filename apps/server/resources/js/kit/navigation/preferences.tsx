// LanguageToggle 6:152 and the low-data switch of the website (FR-ACC-09, FR-WEB-06).
// Language: POST /locale (CSRF, validated against the enabled languages, cookie for a year), then
// the server answers with the page in the new language; hidden when only one language is on (R14).
// Low data: the `dorodi_low_data` cookie (1 or 0, departure 11) and a reload of the props; saving
// both choices into the user's row with an audit line is WP-08.
// The public website has no session, so no POST (plan-WP-10 decision 6): given `hrefs`, the language
// switch is plain links to this page in each language, and a click writes the `locale` cookie in
// the browser, so the patient web opens in the same language later. LargeTextToggle (FR-WEB-07,
// decision 34) works like the low-data switch, with the `dorodi_large_text` cookie.
import { router } from '@inertiajs/react';
import { AArrowUp, Check, Gauge, Globe } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { LARGE_TEXT_COOKIE, LOW_DATA_COOKIE } from '@/kit/theme/switch-cookies';
import { cn } from '@/lib/utils';
import { update as updateLocale } from '@/routes/locale';
import type { Locale } from '@/types/ui-kit';

const LOCALE_COOKIE = 'locale';
const ONE_YEAR_SECONDS = 60 * 60 * 24 * 365;

/** Each language is named in its own words (বাংলা, English), whatever the page language. */
const ownName: Record<Locale, string> = { bn: 'বাংলা', en: 'English' };

/** The address of this page in each language: finished addresses, made by the server. */
export type LanguageHrefs = Partial<Record<Locale, string>>;

/** The names are on the server's list of plain preference cookies (UiPreferences); none is a secret. */
function rememberChoice(name: string, value: string) {
    document.cookie = `${name}=${value}; path=/; max-age=${ONE_YEAR_SECONDS}; SameSite=Lax`;
}

function changeLocale(locale: Locale) {
    router.post(updateLocale.url(), { locale }, { preserveScroll: true });
}

const toneText = {
    ink: 'text-text-primary',
    light: 'text-text-on-inverse-muted',
};

/** The link kinds of the switch: a full load of the same page in the other language, no POST. */
function LanguageLinks({
    hrefs,
    variant,
    tone,
    className,
}: {
    hrefs: LanguageHrefs;
    variant: 'link' | 'inline';
    tone: 'ink' | 'light';
    className?: string;
}) {
    const { t } = useI18n();
    const { locale, locales } = usePrefs();
    const offered = locales.filter((code) => hrefs[code] !== undefined);
    const other = offered.find((code) => code !== locale);

    if (other === undefined) {
        return null;
    }

    if (variant === 'link') {
        return (
            <a
                href={hrefs[other]}
                hrefLang={other}
                lang={other}
                onClick={() => rememberChoice(LOCALE_COOKIE, other)}
                className={cn(
                    'inline-flex min-h-touch items-center gap-1 rounded-sm px-2 text-body hover:bg-surface-sunken',
                    toneText[tone],
                    className,
                )}
            >
                <Icon icon={Globe} size="sm" />
                {ownName[other]}
            </a>
        );
    }

    return (
        <div
            role="group"
            aria-label={t('common.language.label')}
            className={cn(
                'inline-flex items-center gap-1 text-small',
                toneText[tone],
                className,
            )}
        >
            <Icon icon={Globe} size="sm" />
            {offered.map((code, index) => (
                <span key={code} className="inline-flex items-center gap-1">
                    {index > 0 ? <span aria-hidden="true">|</span> : null}
                    <a
                        href={hrefs[code]}
                        hrefLang={code}
                        lang={code}
                        aria-current={code === locale ? 'true' : undefined}
                        onClick={() => rememberChoice(LOCALE_COOKIE, code)}
                        className={cn(
                            'inline-flex min-h-touch min-w-touch items-center justify-center rounded-sm px-1 underline-offset-4 hover:underline',
                            code === locale && 'font-semibold',
                        )}
                    >
                        {ownName[code]}
                    </a>
                </span>
            ))}
        </div>
    );
}

export function LanguageToggle({
    variant = 'segmented',
    tone = 'ink',
    hrefs,
    className,
}: {
    tone?: 'ink' | 'light';
    className?: string;
} & (
    | {
          /** segmented = the 6:152 pill; link = globe + the other language (website top bar);
           *  inline = both names side by side (website footer). */
          variant?: 'segmented';
          hrefs?: undefined;
      }
    | {
          variant: 'link' | 'inline';
          /** Links instead of a POST, for pages without a session (the public website). */
          hrefs?: LanguageHrefs;
      }
)) {
    const { t } = useI18n();
    const { locale, locales } = usePrefs();

    if (locales.length < 2) {
        return null;
    }

    if (hrefs !== undefined && variant !== 'segmented') {
        return (
            <LanguageLinks
                hrefs={hrefs}
                variant={variant}
                tone={tone}
                className={className}
            />
        );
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

    if (variant === 'link') {
        const other = locales.find((code) => code !== locale) ?? locale;

        return (
            <button
                type="button"
                lang={other}
                onClick={() => changeLocale(other)}
                className={cn(
                    'inline-flex min-h-touch items-center gap-1 rounded-sm px-2 text-body hover:bg-surface-sunken',
                    toneText[tone],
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
                toneText[tone],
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

/** A switch kept in one cookie of the browser: the click writes it, then the page loads its props again. */
function CookieSwitch({
    cookie,
    on,
    icon,
    label,
    tone,
    className,
}: {
    cookie: string;
    on: boolean;
    icon: LucideIcon;
    label: string;
    tone: 'ink' | 'light';
    className?: string;
}) {
    const look =
        tone === 'ink'
            ? {
                  on: 'bg-surface-primary-subtle text-text-link',
                  off: 'text-text-secondary hover:bg-surface-sunken',
              }
            : {
                  on: 'bg-surface-inverse text-text-on-inverse',
                  off: 'text-text-on-inverse-muted hover:bg-surface-inverse',
              };

    return (
        <button
            type="button"
            aria-pressed={on}
            onClick={() => {
                rememberChoice(cookie, on ? '0' : '1');
                router.reload();
            }}
            className={cn(
                'inline-flex min-h-touch items-center gap-1.5 rounded-full px-3 text-caption transition-colors motion-reduce:transition-none',
                on ? look.on : look.off,
                className,
            )}
        >
            {/* The check mark says "on" without colour. */}
            <Icon icon={on ? Check : icon} size="sm" />
            {label}
        </button>
    );
}

type CookieSwitchLook = {
    /** light on dark ground (the website footer). */
    tone?: 'ink' | 'light';
    className?: string;
};

export function LowDataToggle({ tone = 'ink', className }: CookieSwitchLook) {
    const { t } = useI18n();
    const { low_data: on } = usePrefs();

    return (
        <CookieSwitch
            cookie={LOW_DATA_COOKIE}
            on={on}
            icon={Gauge}
            label={t('nav.low_data.label')}
            tone={tone}
            className={className}
        />
    );
}

export function LargeTextToggle({ tone = 'ink', className }: CookieSwitchLook) {
    const { t } = useI18n();
    const { large_text: on } = usePrefs();

    return (
        <CookieSwitch
            cookie={LARGE_TEXT_COOKIE}
            on={on}
            icon={AArrowUp}
            label={t('nav.large_text.label')}
            tone={tone}
            className={className}
        />
    );
}
