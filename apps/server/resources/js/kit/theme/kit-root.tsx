// The outermost persistent layout of every page: brand, language, digits, large text, low data and
// theme from the shared props, so every component below can use t(), the formatters and the tokens.
import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { syncAppearance } from '@/hooks/use-appearance';
import { I18nProvider } from '@/kit/i18n/i18n';
import type { Messages } from '@/kit/i18n/i18n';
import { loadMessages } from '@/kit/i18n/messages';
import type { Locale } from '@/types/ui-kit';
import { KitToaster } from '@/kit/feedback/toast';
import { BrandThemeProvider } from './brand-theme';

const loaded = new Map<Locale, Messages>();
const failed = new Set<Locale>();

const otherLocale = (locale: Locale): Locale => (locale === 'bn' ? 'en' : 'bn');

/**
 * Built in, not in the translation files: it shows exactly when those files could not load
 * (verifier round 2, LOW 5).
 */
const WORDS_FAILED: Record<Locale, string> = {
    bn: 'এই পাতার লেখা আনা যায়নি। ইন্টারনেট সংযোগ দেখে পাতাটি আবার লোড করুন।',
    en: 'The words of this page could not load. Check the connection and reload the page.',
};

/** Loads one language into the module map; false when it could not load (after one retry). */
async function loadInto(locale: Locale): Promise<boolean> {
    try {
        loaded.set(locale, await loadMessages(locale));
        failed.delete(locale);

        return true;
    } catch (error) {
        failed.add(locale);
        console.error(`kit: the ${locale} words could not load`, error);

        return false;
    }
}

/**
 * app.tsx awaits this before mounting, so the first paint already has its words. It never throws:
 * when the language fails, the other one is loaded instead, and KitRoot shows a notice. A page
 * never stays blank.
 */
export async function preloadMessages(locale: Locale): Promise<void> {
    if (!(await loadInto(locale)) && !loaded.has(otherLocale(locale))) {
        await loadInto(otherLocale(locale));
    }
}

/**
 * The notice above the page when its words could not load. Theme tokens only, so it reads in
 * Light and Night (verifier round 3: a raw warning/50 surface under white Night text was 1.09:1).
 */
export function WordsFailedNotice({ locale }: { locale: Locale }) {
    return (
        <p
            role="alert"
            className="border-b border-border-warning bg-surface-warning-subtle px-4 py-2 text-small text-text-primary"
        >
            {WORDS_FAILED[locale]}
        </p>
    );
}

export function KitRoot({ children }: { children: ReactNode }) {
    const { props } = usePage();
    const { brand, prefs } = props;
    // The words live in React state, not only in the module map: the React Compiler memoises a
    // read of a module-level Map, so a language loaded after a visit would never show (round 1
    // bug 1). The map keeps them for the next mount.
    const [byLocale, setByLocale] = useState<Partial<Record<Locale, Messages>>>(
        () => Object.fromEntries(loaded),
    );
    const [missing, setMissing] = useState<Partial<Record<Locale, true>>>(() =>
        Object.fromEntries([...failed].map((locale) => [locale, true])),
    );
    // While another language loads (or when it failed), keep showing the one already here.
    const messages =
        byLocale[prefs.locale] ?? byLocale[otherLocale(prefs.locale)] ?? {};
    const wordsFailed = !byLocale[prefs.locale] && missing[prefs.locale];

    useEffect(() => {
        const locale = prefs.locale;

        // A language that failed is not fetched again on every render (no request loop).
        if (byLocale[locale] || missing[locale]) {
            return;
        }

        // A state update after a later visit is harmless: words are kept per language.
        void loadInto(locale).then(async (ok) => {
            if (ok) {
                setByLocale((before) => ({
                    ...before,
                    [locale]: loaded.get(locale),
                }));

                return;
            }

            setMissing((before) => ({ ...before, [locale]: true }));
            const other = otherLocale(locale);

            if (!loaded.has(other) && (await loadInto(other))) {
                setByLocale((before) => ({
                    ...before,
                    [other]: loaded.get(other),
                }));
            }
        });
    }, [prefs.locale, byLocale, missing]);

    useEffect(() => {
        const root = document.documentElement;
        root.lang = prefs.locale;
        root.classList.toggle('large-text', prefs.large_text);
        // The server prints it on the first load; the low-data switch reloads props only, so
        // without this line the font would stay as it was (app.css, plan-WP-10 decision 32).
        root.toggleAttribute('data-low-data', prefs.low_data);
        syncAppearance(prefs.theme);
    }, [prefs.locale, prefs.large_text, prefs.low_data, prefs.theme]);

    return (
        <BrandThemeProvider brand={brand}>
            <I18nProvider
                locale={prefs.locale}
                messages={messages}
                digits={prefs.digits}
                grouping={prefs.number_grouping}
            >
                {wordsFailed ? (
                    <WordsFailedNotice locale={prefs.locale} />
                ) : null}
                {children}
                <KitToaster />
            </I18nProvider>
        </BrandThemeProvider>
    );
}
