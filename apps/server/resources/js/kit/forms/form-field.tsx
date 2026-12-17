// FormField (44:360 helper text, 57:2168): label, hint, error, required mark, wired to the
// control through ids: aria-invalid, aria-describedby (hint + error), aria-required.
// FieldError shows server or client messages; with digits = bangla its digits follow (decision 19).
import { CircleAlert } from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export type FieldControlProps = {
    id: string;
    'aria-describedby'?: string;
    'aria-invalid'?: true;
    'aria-required'?: true;
    required?: boolean;
    disabled?: boolean;
};

export function FieldError({
    id,
    children,
    className,
}: {
    id?: string;
    children?: ReactNode;
    className?: string;
}) {
    const { t, digits } = useI18n();

    if (children === undefined || children === null || children === '') {
        return null;
    }

    const text =
        typeof children === 'string' && digits === 'bangla'
            ? applyDigits(children, 'bangla')
            : children;

    return (
        <p
            id={id}
            className={cn(
                'flex items-start gap-1.5 text-caption-regular text-text-danger',
                className,
            )}
        >
            <Icon icon={CircleAlert} size="sm" className="mt-0.5" />
            <span>
                <span className="sr-only">
                    {t('common.errors.error_prefix')}
                </span>{' '}
                {text}
            </span>
        </p>
    );
}

export function FormField({
    label,
    hint,
    error,
    required = false,
    optional = false,
    disabled = false,
    id: givenId,
    className,
    children,
}: {
    label: ReactNode;
    hint?: ReactNode;
    error?: string;
    required?: boolean;
    optional?: boolean;
    disabled?: boolean;
    id?: string;
    className?: string;
    children: (control: FieldControlProps) => ReactNode;
}) {
    const { t } = useI18n();
    const autoId = useId();
    const id = givenId ?? `field-${autoId}`;
    const hintId = hint ? `${id}-hint` : undefined;
    const errorId = error ? `${id}-error` : undefined;
    const describedBy =
        [hintId, errorId].filter(Boolean).join(' ') || undefined;

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <label
                htmlFor={id}
                className={cn(
                    'text-label text-text-primary',
                    disabled && 'text-text-disabled',
                )}
            >
                {label}
                {required ? (
                    <span className="ml-1 text-text-danger">
                        <span aria-hidden>*</span>
                        <span className="sr-only">
                            ({t('common.field.required')})
                        </span>
                    </span>
                ) : null}
                {optional && !required ? (
                    <span className="ml-1 text-text-muted">
                        ({t('common.field.optional')})
                    </span>
                ) : null}
            </label>
            {children({
                id,
                'aria-describedby': describedBy,
                'aria-invalid': error ? true : undefined,
                'aria-required': required ? true : undefined,
                required,
                disabled,
            })}
            {hint ? (
                <p
                    id={hintId}
                    className="text-caption-regular text-text-secondary"
                >
                    {hint}
                </p>
            ) : null}
            <FieldError id={errorId}>{error}</FieldError>
        </div>
    );
}
