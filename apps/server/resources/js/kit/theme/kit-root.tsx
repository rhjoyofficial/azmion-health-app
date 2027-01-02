// The outermost persistent layout of every page: brand, language, digits, large text, low data and
// theme from the shared props, so every component below can use t(), the formatters and the tokens.
import { usePage } from '@inertiajs/react';
import { useEffect, useSyncExternalStore } from 'react';
import type { ReactNode } from 'react';
import { syncAppearance } from '@/hooks/use-appearance';
import { I18nProvider } from '@/kit/i18n/i18n';
import type { Messages } from '@/kit/i18n/i18n';
import { loadMessages } from '@/kit/i18n/messages';
import { wordSurfaceOf } from '@/kit/i18n/area-of-page';
import type { WordSurface } from '@/kit/i18n/surfaces';
import type { Locale } from '@/types/ui-kit';
import { ToastRegion } from '@/kit/feedback/toast-region';
// Listens to "Back" before Inertia does, so it has to be here before the app starts.
import '@/lib/back-button';
import { forgetHistoryWhenTheSessionIsOver } from '@/lib/forget-history';
import { noteWhoAsked } from '@/lib/who-asked';
import { BrandThemeProvider } from './brand-theme';
import { PageGuard } from './page-guard';

// Once, with the module: app.tsx loads it before the first page, and no page is shown without it.
forgetHistoryWhenTheSessionIsOver();
noteWhoAsked();

type Words = {
    byLocale: Partial<Record<Locale, Messages>>;
    /** `bn site`, `en admin`: the languages and areas that are here, and those that could not load. */
    ready: ReadonlySet<string>;
    failed: ReadonlySet<string>;
};

// Outside React: app.tsx loads the words of a page before Inertia shows it. KitRoot subscribes, so
// words that come later show too (round 1 bug 1).
let words: Words = { byLocale: {}, ready: new Set(), failed: new Set() };
const listeners = new Set<() => void>();
const currentWords = () => words;

function subscribe(listener: () => void) {
    listeners.add(listener);

    return () => {
        listeners.delete(listener);
    };
}

function changeWords(change: Partial<Words>) {
    words = { ...words, ...change };
    listeners.forEach((listener) => listener());
}

const slot = (locale: Locale, surface: WordSurface) => `${locale} ${surface}`;

const isReady = (
    { ready }: Words,
    locale: Locale,
    surface: WordSurface,
): boolean =>
    ready.has(slot(locale, 'all')) || ready.has(slot(locale, surface));

const otherLocale = (locale: Locale): Locale => (locale === 'bn' ? 'en' : 'bn');

/**
 * Built in, not in the translation files: it shows exactly when those files could not load
 * (verifier round 2, LOW 5).
 */
const WORDS_FAILED: Record<Locale, string> = {
    bn: 'এই পাতার লেখা আনা যায়নি। ইন্টারনেট সংযোগ দেখে পাতাটি আবার লোড করুন।',
    en: 'The words of this page could not load. Check the connection and reload the page.',
};

/**
 * While the words of the page load, or when they failed: the other language when it has the words of this
 * area, and each language fills the gaps of the other. The words of the area before stand in `byLocale`
 * too, so a language that is there may still lack the words of this page.
 */
function wordsMeanwhile(
    state: Words,
    locale: Locale,
    surface: WordSurface,
): Messages {
    const own = state.byLocale[locale];
    const other = state.byLocale[otherLocale(locale)];

    return isReady(state, otherLocale(locale), surface)
        ? { ...own, ...other }
        : { ...other, ...own };
}

/** Loads the words of one language; false when they could not load (after one retry). */
async function loadInto(
    locale: Locale,
    surface: WordSurface,
): Promise<boolean> {
    if (isReady(words, locale, surface)) {
        return true;
    }

    try {
        const messages = await loadMessages(locale, surface);
        const failed = new Set(words.failed);
        failed.delete(slot(locale, surface));
        changeWords({
            byLocale: {
                ...words.byLocale,
                [locale]: { ...words.byLocale[locale], ...messages },
            },
            ready: new Set(words.ready).add(slot(locale, surface)),
            failed,
        });

        return true;
    } catch (error) {
        changeWords({
            failed: new Set(words.failed).add(slot(locale, surface)),
        });
        console.error(`kit: the ${locale} words could not load`, error);

        return false;
    }
}

/**
 * app.tsx awaits this before a page shows, so the first paint already has its words. It never throws:
 * when the language fails, the other one is loaded instead, and KitRoot shows a notice. A page
 * never stays blank.
 */
export async function preloadMessages(
    locale: Locale,
    surface: WordSurface = 'all',
): Promise<void> {
    if (!(await loadInto(locale, surface))) {
        await loadInto(otherLocale(locale), surface);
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
    const { component, props } = usePage();
    const { brand, prefs } = props;
    const state = useSyncExternalStore(subscribe, currentWords, currentWords);
    const surface = wordSurfaceOf(component);
    const here = isReady(state, prefs.locale, surface);
    const wordsFailed = !here && state.failed.has(slot(prefs.locale, surface));
    const messages = here
        ? state.byLocale[prefs.locale]!
        : wordsMeanwhile(state, prefs.locale, surface);

    useEffect(() => {
        // A language that failed is not fetched again on every render (no request loop).
        if (!here && !wordsFailed) {
            void preloadMessages(prefs.locale, surface);
        }
    }, [prefs.locale, surface, here, wordsFailed]);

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
                <PageGuard>{children}</PageGuard>
                <ToastRegion atOnce={surface !== 'site'} />
            </I18nProvider>
        </BrandThemeProvider>
    );
}
