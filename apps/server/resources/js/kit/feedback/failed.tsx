// The words of a write without an answer (failed-writes.ts says when). One note stands in the frame of
// every signed-in page, one in every kit window (Dialog, ConfirmDialog, Sheet); a page puts its own
// only when it has more to say. Only the topmost one speaks.
import { Link, router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { Alert } from './alert';
import { useFailure } from './failed-writes';
import type { NotePlace } from './failed-writes';

/**
 * change: any write. create: this page is only the form, and what it makes stands on the page of
 * `look`. stop: a write that takes something away from somebody: until the person has looked, it counts
 * as not done. repeat: only for a write with an Idempotency-Key that goes out with the SAME key again:
 * pressing once more is safe.
 */
export type FailedWrite = 'change' | 'create' | 'stop' | 'repeat';

export function FailedNote({
    place = 'page',
    what = 'change',
    look,
    className,
}: {
    place?: NotePlace;
    what?: FailedWrite;
    /** Another page to look at, when this one is only the form. */
    look?: { href: string; label: string };
    className?: string;
}) {
    const { t } = useI18n();
    const isForm = what === 'create' && look !== undefined;
    const failure = useFailure(place, isForm ? look.href : undefined);
    const target = useRef<HTMLDivElement>(null);

    // The words can stand a screen or more above the button that was pressed.
    useEffect(() => {
        if (failure) {
            target.current?.scrollIntoView?.({ block: 'center' });
        }
    }, [failure]);

    if (failure === null) {
        return null;
    }

    const { why, of } = failure;
    const isLeft = why === 'left';
    // On another page than the one it was sent from, the general words are the right ones.
    const kind =
        of !== 'write' ? 'open' : isLeft || what === 'create' ? 'change' : what;
    const words = [
        why,
        kind === 'change' && place === 'window'
            ? 'window_hint'
            : `${kind}_hint`,
        // The look opens a page anew, and an unsaved form with it.
        ...(kind === 'change' && place !== 'window' && !isLeft
            ? ['typed']
            : []),
    ];
    const leads = kind === 'change' || kind === 'stop';
    const title = { write: 'change', page: 'open', part: 'part' }[of];

    return (
        <div ref={target} className={className}>
            <Alert tone="danger" announce title={t(`feedback.failed.${title}`)}>
                <p>
                    {words
                        .map((word) => t(`feedback.failed.${word}`))
                        .join(' ')}
                </p>
                {leads && place !== 'window' ? (
                    <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                        <Button
                            variant="secondary"
                            className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
                            onClick={() => router.visit(failure.look)}
                        >
                            {t(`feedback.failed.${isLeft ? 'back' : 'look'}`)}
                        </Button>
                        {look && !isForm && !isLeft ? (
                            <Link
                                href={look.href}
                                className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                            >
                                {look.label}
                            </Link>
                        ) : null}
                    </div>
                ) : null}
            </Alert>
        </div>
    );
}
