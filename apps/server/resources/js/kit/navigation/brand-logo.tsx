// The logo of the top bars and the sidebar, from the `brand` shared prop (CR-12), so an admin's name and
// logo show on the next page load. Our own logo is a drawing of the brand kit (design/brand/README.md); a
// changed name or an uploaded logo is shown as picture + typed name.
import { usePage } from '@inertiajs/react';
import { initials as initialsOf } from '@/kit/display/avatar';
import { cn } from '@/lib/utils';
import type { BrandProp } from '@/types/ui-kit';

/** The heart of the brand kit: what `brand.logo_url` names while no logo is uploaded. */
export const BUNDLED_MARK_URL = '/brand/dorodi-mark-full-colour.svg';

const fallback = { name: 'Dorodi', logo_url: BUNDLED_MARK_URL };

export function useBrand(): Pick<BrandProp, 'name' | 'logo_url'> {
    const { props } = usePage();
    const brand = props.brand as BrandProp | undefined;

    return brand ? { name: brand.name, logo_url: brand.logo_url } : fallback;
}

/** The heart alone: 1/6 of the drawing on each side is the empty space the brand kit asks for. */
const MARK = {
    color: BUNDLED_MARK_URL,
    white: '/brand/dorodi-symbol-white.svg',
};

/** The full logo of the brand kit: the name is part of the drawing and is never typed beside the heart. */
const LOGOS: Record<string, { file: string; width: number; height: number }> = {
    দরদী: { file: 'dorodi-logo-horizontal', width: 1190, height: 504 },
    Dorodi: {
        file: 'dorodi-logo-english-horizontal',
        width: 1438,
        height: 462,
    },
};

// The kit asks for 100 px of logo and 24 px of heart at least, without the empty space around them.
const sizes = {
    sm: {
        logo: 'h-[3.125rem]',
        mark: 'size-9',
        uploaded: 'size-6',
        name: 'text-h2 font-bold tracking-tight',
    },
    md: {
        logo: 'h-[3.125rem] md:h-14',
        mark: 'size-12',
        uploaded: 'size-8',
        name: 'text-[1.625rem] leading-8 font-bold tracking-tight',
    },
};

/** A drawing of the kit for the ground it stands on: white on dark ground, in colour on light ground. */
function KitDrawing({
    color,
    white,
    tone,
    width = 1,
    height = 1,
    className,
    lazy = false,
}: {
    color: string;
    white: string;
    tone: 'ink' | 'light';
    width?: number;
    height?: number;
    className: string;
    lazy?: boolean;
}) {
    const same = { width, height };
    const look = cn('w-auto max-w-none shrink-0', className);

    if (tone === 'light') {
        return <img {...same} alt="" src={white} className={look} />;
    }

    return (
        <>
            <img
                {...same}
                alt=""
                src={color}
                loading={lazy ? 'lazy' : undefined}
                className={cn(look, 'dark:hidden')}
            />
            {/* Not seen by day, so not fetched by day. */}
            <img
                {...same}
                alt=""
                src={white}
                loading="lazy"
                className={cn(look, 'hidden dark:block')}
            />
        </>
    );
}

type Look = {
    size?: keyof typeof sizes;
    /** Only the mark (the rail, a phone top bar); the brand name becomes its text alternative. */
    markOnly?: boolean;
    /** Only the mark where the bar around it (a `@container`) is very narrow. */
    markWhenNarrow?: boolean;
    /** `light` on dark ground (the website footer). */
    tone?: 'ink' | 'light';
    className?: string;
};

/** The logo for a given name and picture: the page's own brand (BrandLogo) or the one an admin tries out. */
export function BrandSign({
    name,
    logoUrl,
    size = 'sm',
    markOnly = false,
    markWhenNarrow = false,
    tone = 'ink',
    className,
}: Look & { name: string; logoUrl: string }) {
    const isKit = logoUrl === BUNDLED_MARK_URL;
    const logo = isKit && Object.hasOwn(LOGOS, name) ? LOGOS[name] : null;
    const box = cn('inline-flex items-center gap-2', className);

    if (logo && !markOnly) {
        const full = (
            <KitDrawing
                color={`/brand/${logo.file}-color.svg`}
                white={`/brand/${logo.file}-white.svg`}
                tone={tone}
                width={logo.width}
                height={logo.height}
                // The empty space of the drawing may lie in the padding of the bar.
                className={cn('-ms-2', sizes[size].logo)}
            />
        );

        return (
            <span role="img" aria-label={name} className={box}>
                {markWhenNarrow ? (
                    <>
                        <span className="contents @max-[22rem]:hidden">
                            {full}
                        </span>
                        <span className="hidden @max-[22rem]:contents">
                            <KitDrawing
                                {...MARK}
                                tone={tone}
                                className={sizes[size].mark}
                                lazy
                            />
                        </span>
                    </>
                ) : (
                    full
                )}
            </span>
        );
    }

    return (
        <span
            // One name for the box, so that it is read once whichever picture is seen.
            {...(markOnly ? { role: 'img', 'aria-label': name } : {})}
            className={box}
        >
            {isKit ? (
                <KitDrawing
                    {...MARK}
                    tone={tone}
                    className={sizes[size].mark}
                />
            ) : (
                <img
                    src={logoUrl}
                    alt=""
                    className={cn(
                        'shrink-0 object-contain',
                        sizes[size].uploaded,
                    )}
                />
            )}
            {markOnly ? null : (
                <span
                    className={cn(
                        sizes[size].name,
                        tone === 'ink'
                            ? 'text-text-primary'
                            : 'text-text-on-inverse',
                        markWhenNarrow && '@max-[22rem]:sr-only',
                    )}
                >
                    {name}
                </span>
            )}
        </span>
    );
}

export function BrandLogo(look: Look) {
    const brand = useBrand();

    return <BrandSign {...look} name={brand.name} logoUrl={brand.logo_url} />;
}

/** Two-letter initials in a round chip (Avatar 48:261, Initials kind) for menus and the sidebar. */
export function PersonInitials({
    name,
    initials,
    size = 'sm',
    className,
}: {
    name: string;
    initials?: string;
    size?: 'sm' | 'md';
    className?: string;
}) {
    // The one initials rule of the kit (Avatar): Bangla names keep their first letter.
    const letters = initials ?? initialsOf(name);

    return (
        // The letters are painted by CSS (::before), not written as text: they picture the person,
        // and the button's words (its aria-label) then hold all the label text (WCAG 2.5.3).
        <span
            aria-hidden="true"
            data-initials={letters}
            className={cn(
                'inline-flex shrink-0 items-center justify-center rounded-full bg-surface-primary-subtle text-text-link before:content-[attr(data-initials)]',
                size === 'sm' ? 'size-8 text-small' : 'size-10 text-caption',
                className,
            )}
        />
    );
}
