// One post in a list (Figma WB-07): the picture, the title, the summary and the day. `lead` is the large
// first one. The whole card opens the post, through the one link in its title.
import { Link } from '@inertiajs/react';
import { useFormat } from '@/kit/i18n/hooks';
import { cn } from '@/lib/utils';
import type { SitePostCard } from '@/types/site-pages';
import { SitePhoto } from './site-photo';

function Words({
    post,
    lead = false,
    headingLevel,
}: {
    post: SitePostCard;
    lead?: boolean;
    headingLevel: 2 | 3;
}) {
    const format = useFormat();
    const Heading = `h${headingLevel}` as const;

    return (
        <>
            <Heading
                className={cn(
                    'break-words text-text-primary',
                    lead ? 'text-h1' : 'text-h2',
                )}
            >
                <Link
                    href={post.href}
                    className="underline-offset-4 group-hover:underline after:absolute after:inset-0"
                >
                    {post.title}
                </Link>
            </Heading>
            {post.summary ? (
                <p
                    className={cn(
                        'break-words text-text-secondary',
                        lead ? 'text-body-l' : 'text-body',
                    )}
                >
                    {post.summary}
                </p>
            ) : null}
            <time
                dateTime={post.publishedOn}
                className="text-caption-regular text-text-secondary"
            >
                {format.date(post.publishedOn)}
            </time>
        </>
    );
}

export function LeadPost({ post }: { post: SitePostCard }) {
    return (
        <article className="group relative flex items-center gap-8 max-lg:flex-col max-lg:items-stretch max-lg:gap-4">
            {post.picture ? (
                <SitePhoto
                    first
                    picture={post.picture}
                    sizes="(min-width: 80rem) 40rem, (min-width: 64rem) 50vw, 100vw"
                    className="aspect-video w-[53%] shrink-0 rounded-xl max-lg:w-full"
                />
            ) : null}
            <div
                className={cn(
                    'flex min-w-0 flex-1 flex-col gap-3',
                    post.picture === null &&
                        'rounded-xl border border-border-default bg-surface-card p-8 max-md:p-5',
                )}
            >
                <Words post={post} lead headingLevel={2} />
            </div>
        </article>
    );
}

export function PostCards({
    posts,
    headingLevel,
}: {
    posts: readonly SitePostCard[];
    /** 2 on the page of the blog, 3 under a heading of the home page. */
    headingLevel: 2 | 3;
}) {
    return (
        <ul className="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
            {posts.map((post) => (
                <li key={post.href} className="flex min-w-0">
                    <article className="group relative flex w-full min-w-0 flex-col overflow-hidden rounded-lg border border-border-default bg-surface-card transition-shadow hover:shadow-raised motion-reduce:transition-none">
                        {post.picture ? (
                            <SitePhoto
                                picture={post.picture}
                                sizes="(min-width: 80rem) 24rem, (min-width: 64rem) 33vw, (min-width: 48rem) 50vw, 100vw"
                                className="aspect-[1.91]"
                            />
                        ) : null}
                        <div className="flex min-w-0 flex-1 flex-col gap-2 p-5">
                            <Words post={post} headingLevel={headingLevel} />
                        </div>
                    </article>
                </li>
            ))}
        </ul>
    );
}
