// Top bar / Web 50:1211, Kind=Website (plan-WP-10, lead decisions K1 to K3): logo, the first links of the
// menu from 1280 px, the language, Sign in and Book a doctor from 768 px, and at every width the menu
// button with every link and the two switches behind it. In its own file: a page of the website does
// not carry the sidebar of the work areas (top-bars.tsx).
import { Link, usePage } from '@inertiajs/react';
import { Menu } from 'lucide-react';
import { useState } from 'react';
import {
    Sheet,
    SheetContent,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { buttonVariants } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { BrandLogo } from './brand-logo';
import {
    LanguageSwitch,
    LargeTextToggle,
    LowDataToggle,
} from './site-switches';
import type { LanguageHrefs } from './site-switches';

export type TopLink = { href: string; labelKey: string };

/**
 * The links the bar can hold on one line in Bangla and in English: five from 88rem of its own width,
 * four from 78rem (the fifth hides itself below). The order of the links is their rank.
 */
const BAR_LINKS = 5;

function TopLinks({
    links,
    className,
    onNavigate,
}: {
    links: readonly TopLink[];
    className?: string;
    onNavigate?: () => void;
}) {
    const { t } = useI18n();
    const { url } = usePage();
    const path = new URL(url, 'http://dorodi.local').pathname;

    return (
        <ul className={className}>
            {links.map((link) => (
                <li key={link.href}>
                    <Link
                        href={link.href}
                        onClick={onNavigate}
                        aria-current={path === link.href ? 'page' : undefined}
                        className="inline-flex min-h-touch items-center rounded-sm px-1 text-body-strong text-text-primary underline-offset-8 hover:underline aria-[current=page]:text-text-link aria-[current=page]:underline"
                    >
                        {t(link.labelKey)}
                    </Link>
                </li>
            ))}
        </ul>
    );
}

export function WebsiteTopBar({
    links,
    homeHref = '/',
    signInHref,
    bookHref,
    languageHrefs,
}: {
    /** The whole menu, the most important link first. */
    links: readonly TopLink[];
    homeHref?: string;
    signInHref?: string;
    bookHref?: string;
    /** Set on the public website: the language switch is links, not a POST. */
    languageHrefs?: LanguageHrefs;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const close = () => setOpen(false);
    const signIn = (size: 'sm' | 'md') =>
        signInHref ? (
            <Link
                href={signInHref}
                onClick={close}
                className={cn(
                    buttonVariants({ variant: 'ghost', size }),
                    'min-h-touch',
                )}
            >
                {t('nav.website.sign_in')}
            </Link>
        ) : null;
    const book = (size: 'sm' | 'md') =>
        bookHref ? (
            <Link
                href={bookHref}
                onClick={close}
                className={cn(
                    buttonVariants({ variant: 'primary', size }),
                    'min-h-touch',
                )}
            >
                {t('nav.website.book')}
            </Link>
        ) : null;

    return (
        // The words of the bar grow with large text, so the bar asks for its own width in rem: 78rem is
        // a 1280 px window with its scroll bar, and 1623 px with 130 % text.
        <header className="@container sticky top-0 z-10 border-b border-border-default bg-surface-card">
            <div className="mx-auto flex h-16 max-w-[90rem] items-center gap-4 px-20 max-xl:px-6 max-md:gap-2 max-md:px-4">
                <Link
                    href={homeHref}
                    className="inline-flex min-h-touch shrink-0 items-center rounded-sm"
                >
                    {/* On a narrow phone with large text only the mark is seen; the name stays for a
                        screen reader. */}
                    <BrandLogo size="md" nameClassName="@max-[22rem]:sr-only" />
                </Link>
                <nav
                    aria-label={t('nav.website.label')}
                    className="hidden flex-1 justify-center xl:@min-[78rem]:flex"
                >
                    <TopLinks
                        links={links.slice(0, BAR_LINKS)}
                        className="flex items-center gap-3 whitespace-nowrap @min-[88rem]:gap-4 @max-[88rem]:[&>li:nth-child(5)]:hidden"
                    />
                </nav>
                <div className="ml-auto flex shrink-0 items-center gap-2">
                    <LanguageSwitch variant="link" hrefs={languageHrefs} />
                    <div className="hidden items-center gap-2 md:flex">
                        {signIn('sm')}
                        {book('sm')}
                    </div>
                    <Sheet open={open} onOpenChange={setOpen}>
                        <SheetTrigger
                            aria-label={t('nav.menu.open')}
                            className="inline-flex min-h-touch items-center gap-2 rounded-sm bg-surface-primary-subtle px-3 text-label text-text-link"
                        >
                            <Icon icon={Menu} />
                            {t('nav.menu.label')}
                        </SheetTrigger>
                        <SheetContent
                            side="top"
                            data-website=""
                            aria-describedby={undefined}
                            closeLabel={t('nav.menu.close')}
                            closeClassName="top-2 right-2 inline-flex size-touch items-center justify-center rounded-sm"
                            onOpenAutoFocus={(event) => {
                                // Not on the first button, which stands under all the links.
                                const first = (
                                    event.currentTarget as HTMLElement
                                ).querySelector('a');

                                if (first) {
                                    event.preventDefault();
                                    first.focus({ preventScroll: true });
                                }
                            }}
                            className="max-h-dvh gap-0 bg-surface-card"
                        >
                            <SheetTitle className="sr-only">
                                {t('nav.menu.label')}
                            </SheetTitle>
                            {/* The lines scroll, the close button stays. */}
                            <div className="flex min-h-0 flex-col gap-3 overflow-y-auto overscroll-contain p-4 pt-14 md:px-6 xl:px-20">
                                <nav aria-label={t('nav.website.label')}>
                                    <TopLinks
                                        links={links}
                                        onNavigate={close}
                                        className="flex flex-col"
                                    />
                                </nav>
                                {signInHref || bookHref ? (
                                    <div className="flex flex-wrap items-center gap-2 border-t border-border-default pt-3">
                                        {book('md')}
                                        {signIn('md')}
                                    </div>
                                ) : null}
                                <div className="flex flex-wrap items-center gap-2 border-t border-border-default pt-3">
                                    <LanguageSwitch
                                        variant="link"
                                        hrefs={languageHrefs}
                                    />
                                    <LowDataToggle />
                                    <LargeTextToggle />
                                </div>
                            </div>
                        </SheetContent>
                    </Sheet>
                </div>
            </div>
        </header>
    );
}
