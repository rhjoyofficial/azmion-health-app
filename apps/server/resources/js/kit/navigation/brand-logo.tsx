// The brand lockup of the top bars and the sidebar (logo/lockup 35:394): mark + name, both from
// the `brand` shared prop (CR-12), so an admin's name and logo show on the next page load.
import { usePage } from '@inertiajs/react';
import { initials as initialsOf } from '@/kit/display/avatar';
import { cn } from '@/lib/utils';
import type { BrandProp } from '@/types/ui-kit';

const fallback = {
    name: 'Dorodi',
    logo_url: '/brand/dorodi-mark-full-colour.svg',
};

export function useBrand(): Pick<BrandProp, 'name' | 'logo_url'> {
    const { props } = usePage();
    const brand = props.brand as BrandProp | undefined;

    return brand ? { name: brand.name, logo_url: brand.logo_url } : fallback;
}

const sizes = {
    sm: { mark: 'size-6', name: 'text-h2 font-bold tracking-tight' },
    md: {
        mark: 'size-8',
        name: 'text-[1.625rem] leading-8 font-bold tracking-tight',
    },
};

export function BrandLogo({
    size = 'sm',
    markOnly = false,
    tone = 'ink',
    className,
    nameClassName,
}: {
    size?: keyof typeof sizes;
    /** Only the mark (the rail, a phone top bar); the brand name becomes its text alternative. */
    markOnly?: boolean;
    /** `light` on dark ground (the website footer). */
    tone?: 'ink' | 'light';
    className?: string;
    /** For the written name alone, for example where a narrow bar shows only the mark. */
    nameClassName?: string;
}) {
    const brand = useBrand();

    return (
        <span className={cn('inline-flex items-center gap-2', className)}>
            <img
                src={brand.logo_url}
                alt={markOnly ? brand.name : ''}
                className={cn('shrink-0', sizes[size].mark)}
            />
            {markOnly ? null : (
                <span
                    className={cn(
                        sizes[size].name,
                        tone === 'ink'
                            ? 'text-text-primary'
                            : 'text-text-on-inverse',
                        nameClassName,
                    )}
                >
                    {brand.name}
                </span>
            )}
        </span>
    );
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
