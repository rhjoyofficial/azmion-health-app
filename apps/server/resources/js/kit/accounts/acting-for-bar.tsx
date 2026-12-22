// The acting-for bar of the patient web (spec/06 section 0 and PA-17, plan-WP-08 decision 2): it
// stays under the top bar of every page while the picked person is not the viewer's own, so nobody
// forgets whose record they are in. The picked person comes from ONE shared prop, `pickedPerson`
// (`{ personId, name }`, or null), which the server checks again on every request; this bar gives
// no access and reads nothing else. Same fixed ink on a light tint as the kit's other bars. It is
// a region of its own, because it stands outside the header and the main part of the page.
import { Link, usePage } from '@inertiajs/react';
import { UserRoundCheck } from 'lucide-react';
import { useId } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

/**
 * The shared prop of the patient surface (decision 2). `backUrl` is not in the contract yet: the
 * plan names no route that clears the pick, so the bar shows "Back to me" only when it arrives.
 */
export type PickedPerson = {
    personId: string;
    name: string;
    /** POST: clears the picked person (back to the viewer's own account). */
    backUrl?: string | null;
};

/** The picked person of the shared props; null for the own account, a guest and other surfaces. */
export function usePickedPerson(): PickedPerson | null {
    const { props } = usePage();

    return (
        (props as unknown as { pickedPerson?: PickedPerson | null })
            .pickedPerson ?? null
    );
}

export function ActingForPersonBar({
    name,
    backHref,
    className,
}: {
    name: string;
    /** POST target of "Back to me"; no button without it. */
    backHref?: string | null;
    className?: string;
}) {
    const { t } = useI18n();
    const wordsId = useId();

    return (
        <section
            aria-labelledby={wordsId}
            data-acting-for="person"
            className={cn(
                'flex flex-wrap items-center gap-x-3 gap-y-1 bg-surface-info-subtle px-6 py-1.5 text-body text-text-primary max-md:px-4',
                className,
            )}
        >
            <Icon icon={UserRoundCheck} className="text-text-info" />
            <p
                id={wordsId}
                className="min-w-0 flex-1 text-body-strong break-words"
            >
                {t('accounts.acting_for.bar', { name })}
            </p>
            {backHref ? (
                <Link
                    href={backHref}
                    method="post"
                    as="button"
                    className="inline-flex min-h-touch shrink-0 items-center rounded-sm px-3 text-label text-text-primary underline underline-offset-4 hover:bg-surface-info-hover"
                >
                    {t('accounts.acting_for.back')}
                </Link>
            ) : null}
        </section>
    );
}

/** The bar for the picked person of the shared props; nothing while the viewer is in their own account. */
export function PickedPersonBar({ className }: { className?: string }) {
    const picked = usePickedPerson();

    if (!picked) {
        return null;
    }

    return (
        <ActingForPersonBar
            name={picked.name}
            backHref={picked.backUrl}
            className={className}
        />
    );
}
