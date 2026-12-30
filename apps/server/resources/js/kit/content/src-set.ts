// A file of its own: every picture of the website asks for it, and most pages show no blocks (content-blocks.tsx).
import type { SitePictureCopy } from '@/types/site-pages';

/** The value of `srcset`, or undefined when there are no copies to choose from. */
export function srcSetOf(
    copies: readonly SitePictureCopy[],
): string | undefined {
    return copies.length === 0
        ? undefined
        : copies.map((copy) => `${copy.url} ${copy.width}w`).join(', ');
}
