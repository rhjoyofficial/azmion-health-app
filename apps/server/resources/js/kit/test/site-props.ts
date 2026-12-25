// The shared props of a page of the public website, exactly the keys `SharedUiProps::forSite()` sends
// (plan-WP-10 decision 5): no sidebar, no session timeout, no notices, no step-up, no problem. A kit
// part that reads a dropped key fails in the test, not in front of a visitor.
import type { Locale } from '@/types/ui-kit';

export function siteProps(locale: Locale) {
    return {
        errors: {},
        brand: {
            name_en: 'Dorodi',
            name_bn: 'দরদী',
            name: locale === 'bn' ? 'দরদী' : 'Dorodi',
            logo_url: '/brand/dorodi-mark-full-colour.svg',
            css_vars: {},
            version: 'design',
        },
        prefs: {
            locale,
            locales: ['bn', 'en'],
            digits: 'latin',
            number_grouping: 'lakh',
            large_text: false,
            low_data: false,
            theme: 'light',
        },
        auth: { user: null, permissions: [] },
        sampleMode: false,
    };
}
