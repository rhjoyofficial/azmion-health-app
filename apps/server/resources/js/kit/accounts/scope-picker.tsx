// The ticks of a caregiver link and of a family share (plan-WP-08 decisions 17 and 21, PA-90, PA-91):
// one tick per thing the other person may see or do, in the glossary words. Nothing is given that
// was not ticked. One rule lives here too, because the server refuses the pair otherwise (RT-03):
// "Give the consult consent for me" can be ticked only together with "Join calls".
import { useId } from 'react';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError } from '@/kit/forms/form-field';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

/**
 * The ticks as the server takes them: only scopes that are offered, in the order offered, and the
 * consult consent only together with the calls.
 */
export function withScopeRules<T extends string>(
    value: T[],
    offered: T[],
): T[] {
    const kept = offered.filter((scope) => value.includes(scope));

    return kept.includes('consults' as T)
        ? kept
        : kept.filter((scope) => scope !== 'consult_on_behalf');
}

/**
 * The words of one scope. The same `bookings` is more for a caregiver, who books and reads the form, than
 * for an adult of the family it is only shared with, who sees the consults (plan-WP-12, privacy reading M1).
 */
export function scopeKey(scope: string, shared = false): string {
    return shared && scope === 'bookings'
        ? 'accounts.scopes.bookings_shared'
        : `accounts.scopes.${scope}`;
}

export function ScopePicker<T extends string>({
    legend,
    hint,
    offered,
    value,
    onChange,
    disabled = false,
    shared = false,
    error,
    className,
}: {
    /** What the ticks are about ("What they may see and do"). */
    legend: string;
    hint?: string;
    /** The scopes the server offers, in the order shown. */
    offered: T[];
    value: T[];
    onChange: (next: T[]) => void;
    /** Read-only: the ticks show what is given and cannot be changed here. */
    disabled?: boolean;
    /** The ticks of a family share, not of a caregiver. */
    shared?: boolean;
    error?: string;
    className?: string;
}) {
    const { t } = useI18n();
    const id = useId();
    const hintId = hint ? `${id}-hint` : undefined;
    const errorId = error ? `${id}-error` : undefined;
    const hasCalls = value.includes('consults' as T);

    return (
        <fieldset
            aria-describedby={
                [hintId, errorId].filter(Boolean).join(' ') || undefined
            }
            className={cn('flex min-w-0 flex-col gap-1', className)}
        >
            <legend className="text-label text-text-primary">{legend}</legend>
            {hint ? (
                <p
                    id={hintId}
                    className="text-caption-regular text-text-secondary"
                >
                    {hint}
                </p>
            ) : null}
            {offered.map((scope) => {
                const needsCalls = scope === 'consult_on_behalf' && !hasCalls;

                return (
                    <Checkbox
                        key={scope}
                        label={t(scopeKey(scope, shared))}
                        hint={
                            needsCalls && !disabled
                                ? t('accounts.scopes.needs_consults')
                                : undefined
                        }
                        checked={value.includes(scope)}
                        disabled={disabled || needsCalls}
                        onCheckedChange={(checked) =>
                            onChange(
                                withScopeRules(
                                    checked === true
                                        ? [...value, scope]
                                        : value.filter(
                                              (item) => item !== scope,
                                          ),
                                    offered,
                                ),
                            )
                        }
                    />
                );
            })}
            <FieldError id={errorId}>{error}</FieldError>
        </fieldset>
    );
}
