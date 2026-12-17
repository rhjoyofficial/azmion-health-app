import type { Auth, User } from './auth';
// Shared Inertia props of the UI kit (allow-list of App\Core\Ui\SharedUiProps, plan-WP-06 decision 33).
import type { Digits, Grouping } from '@/kit/i18n/format';

export type Locale = 'bn' | 'en';

export type UiPrefs = {
    locale: Locale;
    locales: Locale[];
    digits: Digits;
    number_grouping: Grouping;
    large_text: boolean;
    low_data: boolean;
    theme: 'light' | 'dark' | 'system';
};

export type BrandProp = {
    name_en: string;
    name_bn: string;
    name: string;
    logo_url: string;
    css_vars: Record<string, string>;
    version: string;
};

/** Same types as types/auth.ts (one definition of the shared user). */
export type SharedUser = User;
export type SharedAuth = Auth;

export type SidebarState = 'expanded' | 'rail';
