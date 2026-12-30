// Website / Footer 55:1594: dark in both themes (night/900), brand and tagline, the emergency call
// (BR-10: help first, "999" in Latin digits; the Figma pill here, the number from the one
// EMERGENCY_TEL of kit/feedback/emergency-number), up to four link columns, copyright, photo note, language,
// low data and large text (plan-WP-10 decision 34, lead decision K2). The brand has a row of its own up to
// the desktop width; on a phone each column folds (G5), the call to 999 never does. The photo note stands
// only while sample data is in (G10).
import { Link, usePage } from '@inertiajs/react';
import { ChevronDown, Phone, Siren } from 'lucide-react';
import { useState } from 'react';
import { useIsMobile } from '@/hooks/use-mobile';
import { useI18n } from '@/kit/i18n/i18n';
import { EMERGENCY_TEL } from '@/kit/feedback/emergency-number';
import { Icon } from '@/kit/icons/icon';
import { BrandLogo } from './brand-logo';
import {
    LanguageSwitch,
    LargeTextToggle,
    LowDataToggle,
} from './site-switches';
import type { LanguageHrefs } from './site-switches';
import type { TopLink } from './website-top-bar';

export type FooterColumn = { titleKey: string; links: readonly TopLink[] };

/**
 * One column. On a phone a native <details>, which the browser opens by itself; from 768 px a heading over
 * its links. Only one of the two is in the page, so that no link is there twice.
 */
function FooterLinks({ column }: { column: FooterColumn }) {
    const { t } = useI18n();
    const folds = useIsMobile();
    const heading = (
        <h2 className="min-w-0 text-label break-words text-text-on-inverse-muted">
            {t(column.titleKey)}
        </h2>
    );
    const links = (
        <ul className="flex flex-col">
            {column.links.map((link) => (
                <li key={link.href}>
                    <Link
                        href={link.href}
                        className="inline-flex min-h-touch max-w-full min-w-touch items-center text-body break-words text-text-on-inverse underline-offset-4 hover:underline"
                    >
                        {t(link.labelKey)}
                    </Link>
                </li>
            ))}
        </ul>
    );

    return folds ? (
        <details className="group border-b border-border-inverse">
            <summary className="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 [&::-webkit-details-marker]:hidden">
                {heading}
                <Icon
                    icon={ChevronDown}
                    className="transition-transform group-open:rotate-180 motion-reduce:transition-none"
                />
            </summary>
            <div className="pb-3">{links}</div>
        </details>
    ) : (
        <div className="flex min-w-0 flex-col gap-3">
            {heading}
            {links}
        </div>
    );
}

export function WebsiteFooter({
    columns,
    year,
    languageHrefs,
    supportPhone,
}: {
    columns: readonly FooterColumn[];
    year?: number;
    /** Set on the public website: the language switch is links, not a POST. */
    languageHrefs?: LanguageHrefs;
    /** The telephone of our support (plan-WP-15 decision 32); shown as it was typed. */
    supportPhone?: string | null;
}) {
    const { t } = useI18n();
    const { sampleMode } = usePage().props;
    // Read once per mount: the year cannot change during a page view that matters.
    const [thisYear] = useState(() => new Date().getFullYear());

    return (
        <footer className="bg-surface-inverse-deep text-text-on-inverse">
            <div className="mx-auto flex max-w-[90rem] flex-col gap-10 px-30 pt-14 pb-8 max-xl:px-6 max-md:px-4">
                <div className="flex gap-x-16 gap-y-8 max-lg:flex-col">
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
                        {supportPhone ? (
                            <a
                                href={`tel:${supportPhone.replace(/[^\d+]/g, '')}`}
                                className="inline-flex min-h-touch w-fit items-center gap-2 text-body text-text-on-inverse underline-offset-4 hover:underline"
                            >
                                <Icon icon={Phone} size="sm" />
                                {t('nav.footer.support', {
                                    phone: supportPhone,
                                })}
                            </a>
                        ) : null}
                    </div>
                    <nav
                        aria-label={t('nav.footer.label')}
                        className="grid flex-1 gap-x-8 md:grid-cols-4"
                    >
                        {columns.map((column) => (
                            <FooterLinks
                                key={column.titleKey}
                                column={column}
                            />
                        ))}
                    </nav>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-4 border-t border-border-inverse pt-6 text-small text-text-on-inverse-muted">
                    <p>
                        {t('nav.footer.copyright', {
                            year: String(year ?? thisYear),
                        })}
                    </p>
                    {sampleMode === true ? (
                        <p>{t('nav.footer.photos')}</p>
                    ) : null}
                    <div className="flex flex-wrap items-center gap-2">
                        <LanguageSwitch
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
