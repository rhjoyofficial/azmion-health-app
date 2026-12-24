// LanguageToggle 6:152 and, given on from site-switches.tsx, the switches of the website.
import type { ComponentProps } from 'react';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { Locale } from '@/types/ui-kit';
import { LanguageSwitch, changeLocale, ownName } from './site-switches';

export {
    LanguageSwitch,
    LargeTextToggle,
    LowDataToggle,
} from './site-switches';
export type { LanguageHrefs } from './site-switches';

function LanguagePill({ className }: { className?: string }) {
    const { t } = useI18n();
    const { locale, locales } = usePrefs();

    if (locales.length < 2) {
        return null;
    }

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

type PillProps = {
    /** The 6:152 pill, unless a kind of LanguageSwitch is asked for. */
    variant?: 'segmented';
    tone?: 'ink' | 'light';
    hrefs?: undefined;
    className?: string;
};

export function LanguageToggle(
    props: PillProps | ComponentProps<typeof LanguageSwitch>,
) {
    if (props.variant === 'link' || props.variant === 'inline') {
        return <LanguageSwitch {...props} />;
    }

    return <LanguagePill className={props.className} />;
}
