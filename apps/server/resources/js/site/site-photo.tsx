// A picture in a frame of a fixed shape (plan-WP-10 decisions 31 and 32): the small copies to choose from, and
// room kept for it, so that the page does not jump when it comes.
import { srcSetOf } from '@/kit/content/content-blocks';
import { cn } from '@/lib/utils';
import type { SitePicture } from '@/types/site-pages';

export function SitePhoto({
    picture,
    alt = '',
    sizes,
    first = false,
    className,
}: {
    picture: SitePicture;
    /** Empty: decoration, the words beside the picture say it. */
    alt?: string;
    /** How wide it is drawn, for the choice of a copy. */
    sizes: string;
    /** The picture a visitor sees first: asked for at once, not when it comes near. */
    first?: boolean;
    /** The shape and the corners of the frame. */
    className?: string;
}) {
    const srcSet = srcSetOf(picture.copies);

    return (
        <div className={cn('overflow-hidden bg-surface-sunken', className)}>
            <img
                src={picture.url}
                srcSet={srcSet}
                sizes={srcSet ? sizes : undefined}
                alt={alt}
                loading={first ? 'eager' : 'lazy'}
                fetchPriority={first ? 'high' : undefined}
                decoding="async"
                className="size-full object-cover transition-transform duration-500 group-hover:scale-[1.03] motion-reduce:transition-none motion-reduce:group-hover:scale-100"
            />
        </div>
    );
}
