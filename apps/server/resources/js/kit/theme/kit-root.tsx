// The outermost persistent layout of every page: brand, language, digits, large text and theme
// from the shared props, so every component below can use t(), the formatters and the tokens.
import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { syncAppearance } from '@/hooks/use-appearance';
import { I18nProvider } from '@/kit/i18n/i18n';
import type { Messages } from '@/kit/i18n/i18n';
import { loadMessages } from '@/kit/i18n/messages';
import type { BrandProp, Locale, UiPrefs } from '@/types/ui-kit';
import { KitToaster } from '@/kit/feedback/toast';
import { BrandThemeProvider } from './brand-theme';

const loaded = new Map<Locale, Messages>();

/** app.tsx awaits this before mounting, so the first paint already has its words. */
export async function preloadMessages(locale: Locale): Promise<void> {
    loaded.set(locale, await loadMessages(locale));
}

export function KitRoot({ children }: { children: ReactNode }) {
    const { props } = usePage<{ brand: BrandProp; prefs: UiPrefs }>();
    const { brand, prefs } = props;
    // The words live in React state, not only in the module map: the React Compiler memoises a
    // read of a module-level Map, so a language loaded after a visit would never show (round 1
    // bug 1). The map keeps them for the next mount.
    const [byLocale, setByLocale] = useState<Partial<Record<Locale, Messages>>>(
        () => Object.fromEntries(loaded),
    );
    // While another language loads, keep showing the one already here (no blank words).
    const messages =
        byLocale[prefs.locale] ??
        byLocale[prefs.locale === 'bn' ? 'en' : 'bn'] ??
        {};

    useEffect(() => {
        const locale = prefs.locale;

        if (byLocale[locale]) {
            return;
        }

        let current = true;
        void loadMessages(locale).then((next) => {
            loaded.set(locale, next);

            if (current) {
                setByLocale((before) => ({ ...before, [locale]: next }));
            }
        });

        return () => {
            current = false;
        };
    }, [prefs.locale, byLocale]);

    useEffect(() => {
        const root = document.documentElement;
        root.lang = prefs.locale;
        root.classList.toggle('large-text', prefs.large_text);
        syncAppearance(prefs.theme);
    }, [prefs.locale, prefs.large_text, prefs.theme]);

    return (
        <BrandThemeProvider brand={brand}>
            <I18nProvider
                locale={prefs.locale}
                messages={messages}
                digits={prefs.digits}
                grouping={prefs.number_grouping}
            >
                {children}
                <KitToaster />
            </I18nProvider>
        </BrandThemeProvider>
    );
}
