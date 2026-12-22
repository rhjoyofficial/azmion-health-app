// ErrorSummary (57:2168): after a failed submit, a box at the top of the form lists every error
// as a link to its field and takes focus, so keyboard and screen reader users hear it first.
import { CircleAlert } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { Icon } from '@/kit/icons/icon';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export function ErrorSummary({
    errors,
    fieldIds = {},
    focusKey,
    className,
}: {
    /** field name => message, as Inertia's `errors` gives them. */
    errors: Record<string, string | undefined>;
    /** field name => input id, when the id is not the field name; null = not on the page, so no link. */
    fieldIds?: Record<string, string | null>;
    /** Changes on every submit (for example a submit counter), so focus returns each time. */
    focusKey?: unknown;
    className?: string;
}) {
    const { t, digits } = useI18n();
    const box = useRef<HTMLDivElement>(null);
    const entries = Object.entries(errors).filter(
        (entry): entry is [string, string] => Boolean(entry[1]),
    );
    const count = entries.length;

    // Focus only when a submit brings errors (none before, or a new focusKey), never on the first
    // render: a page that opens with errors must not jump to them. The ref keeps the values of the
    // last run, so React's development double effect does not count as a change.
    const seen = useRef({ count, focusKey });

    useEffect(() => {
        const before = seen.current;
        seen.current = { count, focusKey };

        const submitted =
            (before.count === 0 && count > 0) ||
            !Object.is(before.focusKey, focusKey);

        if (count > 0 && submitted) {
            box.current?.focus();
        }
    }, [count, focusKey]);

    if (count === 0) {
        return null;
    }

    return (
        <div
            ref={box}
            tabIndex={-1}
            role="alert"
            aria-labelledby="error-summary-title"
            className={cn(
                'rounded-md border border-border-danger bg-surface-danger-subtle p-4 outline-none focus-visible:outline-solid',
                className,
            )}
        >
            <p
                id="error-summary-title"
                className="flex items-center gap-2 text-body-strong text-text-danger"
            >
                <Icon icon={CircleAlert} />
                {t('common.errors.summary_title', { count })}
            </p>
            <ul className="mt-2 flex list-disc flex-col gap-1 pl-8">
                {entries.map(([field, message]) => {
                    const id = field in fieldIds ? fieldIds[field] : field;
                    const words =
                        digits === 'bangla'
                            ? applyDigits(message, 'bangla')
                            : message;

                    return (
                        <li key={field}>
                            {id === null ? (
                                <span className="text-body text-text-danger">
                                    {words}
                                </span>
                            ) : (
                                <a
                                    href={`#${id}`}
                                    className="text-body text-text-danger underline"
                                >
                                    {words}
                                </a>
                            )}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
