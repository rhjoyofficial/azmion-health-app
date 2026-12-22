// Website / Footer 55:1594: dark in both themes (night/900), brand and tagline, the emergency call
// (BR-10: help first, "999" in Latin digits; the Figma pill here, the number from the one
// EMERGENCY_TEL of kit/feedback/emergency), up to four link columns, copyright, photo note, language,
// low data and large text (plan-WP-10 decision 34, lead decision K2).
import { Link } from '@inertiajs/react';
import { Siren } from 'lucide-react';
import { useState } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { EMERGENCY_TEL } from '@/kit/feedback/emergency';
import { Icon } from '@/kit/icons/icon';
import { BrandLogo } from './brand-logo';
import { LanguageToggle, LargeTextToggle, LowDataToggle } from './preferences';
import type { LanguageHrefs } from './preferences';
import type { TopLink } from './website-top-bar';

export type FooterColumn = { titleKey: string; links: readonly TopLink[] };

export function WebsiteFooter({
    columns,
    year,
    languageHrefs,
}: {
    columns: readonly FooterColumn[];
    year?: number;
    /** Set on the public website: the language switch is links, not a POST. */
    languageHrefs?: LanguageHrefs;
}) {
    const { t } = useI18n();
    // Read once per mount: the year cannot change during a page view that matters.
    const [thisYear] = useState(() => new Date().getFullYear());

    return (
        <footer className="bg-surface-inverse-deep text-text-on-inverse">
            <div className="mx-auto flex max-w-[90rem] flex-col gap-10 px-30 pt-14 pb-8 max-xl:px-6 max-md:px-4">
                <div className="flex flex-wrap gap-x-16 gap-y-10">
                    <div className="flex max-w-64 flex-col gap-4">
                        <BrandLogo tone="light" />
                        <p className="text-caption-regular text-text-on-inverse-muted">
                            {t('nav.footer.tagline')}
                        </p>
                        <a
                            href={EMERGENCY_TEL}
                            className="inline-flex min-h-touch w-fit items-center gap-2 rounded-full bg-surface-danger px-4 text-label text-text-on-danger hover:bg-surface-danger-hover"
                        >
                            <Icon icon={Siren} size="sm" />
                            {t('nav.footer.emergency')}
                        </a>
                    </div>
                    <nav
                        aria-label={t('nav.footer.label')}
                        className="grid flex-1 grid-cols-4 gap-8 max-lg:grid-cols-2"
                    >
                        {columns.map((column) => (
                            <div
                                key={column.titleKey}
                                className="flex flex-col gap-3"
                            >
                                <h2 className="text-label text-text-on-inverse-muted">
                                    {t(column.titleKey)}
                                </h2>
                                <ul className="flex flex-col">
                                    {column.links.map((link) => (
                                        <li key={link.href}>
                                            {/* Dense rows for a mouse only: a tablet is touched. */}
                                            <Link
                                                href={link.href}
                                                className="inline-flex min-h-touch items-center text-body text-text-on-inverse underline-offset-4 hover:underline pointer-fine:md:min-h-8"
                                            >
                                                {t(link.labelKey)}
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ))}
                    </nav>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-4 border-t border-border-inverse pt-6 text-small text-text-on-inverse-muted">
                    <p>
                        {t('nav.footer.copyright', {
                            year: String(year ?? thisYear),
                        })}
                    </p>
                    <p>{t('nav.footer.photos')}</p>
                    <div className="flex flex-wrap items-center gap-2">
                        <LanguageToggle
                            variant="inline"
                            tone="light"
                            hrefs={languageHrefs}
                        />
                        <LowDataToggle tone="light" />
                        <LargeTextToggle tone="light" />
                    </div>
                </div>
            </div>
        </footer>
    );
}
