import type { InertiaLinkProps } from '@inertiajs/react';
import { clsx } from 'clsx';
import type { ClassValue } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

// The kit's own utilities (tokens.css): one text-<style> per Figma text style, three shadows,
// the radius steps. Without this, tailwind-merge reads `text-body` as a colour and drops it next
// to `text-text-primary` (plan-WP-06 step 4).
export const TYPE_STYLES = [
    'hero',
    'title',
    'display',
    'h1',
    'h2',
    'body-l',
    'body-l-strong',
    'body',
    'body-strong',
    'caption',
    'caption-regular',
    'small',
    'button',
    'label',
    'overline',
    'mono',
    'web-display',
] as const;

const twMerge = extendTailwindMerge({
    extend: {
        theme: {
            text: [...TYPE_STYLES],
            shadow: ['card', 'raised', 'modal'],
            radius: ['xs', 'sm', 'md', 'lg', 'xl'],
        },
    },
});

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function toUrl(url: NonNullable<InertiaLinkProps['href']>): string {
    return typeof url === 'string' ? url : url.url;
}
