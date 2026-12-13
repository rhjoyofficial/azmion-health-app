// Avatar 48:261: S (24), M (32), L (48) x photo or initials. Decorative by default (the name is
// written next to it); `decorative={false}` gives the photo its words.
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

const sizes = {
    s: 'size-6 text-small',
    m: 'size-8 text-caption',
    l: 'size-12 text-body-strong',
} as const;

/** First letter of the first two words ("Sadia Islam" -> "SI"); Bangla names keep their first letter. */
export function initials(name: string): string {
    return name
        .trim()
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((word) => Array.from(word)[0]?.toLocaleUpperCase() ?? '')
        .join('');
}

export function Avatar({
    name,
    src,
    size = 'm',
    decorative = true,
    className,
}: {
    name: string;
    src?: string | null;
    size?: keyof typeof sizes;
    decorative?: boolean;
    className?: string;
}) {
    const { t } = useI18n();
    const box = cn(
        'inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-surface-primary-subtle text-primary-700',
        sizes[size],
        className,
    );

    if (src) {
        return (
            <img
                src={src}
                alt={decorative ? '' : t('data.avatar.photo_of', { name })}
                className={cn(box, 'object-cover')}
            />
        );
    }

    return (
        <span className={box}>
            <span aria-hidden="true">{initials(name)}</span>
            {decorative ? null : <span className="sr-only">{name}</span>}
        </span>
    );
}
