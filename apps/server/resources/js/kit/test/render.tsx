// Renders a kit component inside the real I18nProvider with the real translation files.
import { render } from '@testing-library/react';
import type { RenderOptions } from '@testing-library/react';
import type { ReactElement } from 'react';
import type { Digits, Grouping } from '@/kit/i18n/format';
import { TooltipProvider } from '@/components/ui/tooltip';
import { I18nProvider } from '@/kit/i18n/i18n';
import type { Locale, Messages } from '@/kit/i18n/i18n';
import { surfaceLoads } from '@/kit/i18n/surfaces';
import type { WordSurface } from '@/kit/i18n/surfaces';
import { areaOfThisTest } from './area-words';

const files = import.meta.glob<{ default: Messages }>(
    '../../../../lang/json/*/*.json',
    { eager: true },
);

export function messagesFor(
    locale: Locale,
    surface: WordSurface = 'all',
): Messages {
    return Object.entries(files)
        .filter(([path]) => {
            const [folder, file] = path.split('/').slice(-2);

            return file === `${locale}.json` && surfaceLoads(surface, folder!);
        })
        .reduce<Messages>(
            (all, [, module]) => Object.assign(all, module.default),
            {},
        );
}

export function renderKit(
    ui: ReactElement,
    {
        locale = 'en',
        digits = 'latin',
        grouping = 'lakh',
        ...options
    }: RenderOptions & {
        locale?: Locale;
        digits?: Digits;
        grouping?: Grouping;
    } = {},
) {
    // A wrapper, so `rerender()` keeps the provider.
    return render(ui, {
        // The app mounts one TooltipProvider (app.tsx withApp); pages rendered here get one too.
        wrapper: ({ children }) => (
            <TooltipProvider delayDuration={0}>
                <I18nProvider
                    locale={locale}
                    messages={messagesFor(locale, areaOfThisTest())}
                    digits={digits}
                    grouping={grouping}
                >
                    {children}
                </I18nProvider>
            </TooltipProvider>
        ),
        ...options,
    });
}
