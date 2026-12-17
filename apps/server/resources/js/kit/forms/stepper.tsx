// Stepper 45:357: "Step 2 of 4 · Pick a time" over one bar per step (done and current filled).
// The bars are decoration; the text and a hidden ordered list carry the meaning, with
// aria-current="step" on the current step. A group, not a nav: the steps are not links.
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export function Stepper({
    steps,
    current,
    label,
    className,
}: {
    /** Step names, in order. */
    steps: string[];
    /** The current step, counted from 1. */
    current: number;
    /** The name of the whole process for screen readers, for example "Booking". */
    label: string;
    className?: string;
}) {
    const { t } = useI18n();
    const total = steps.length;
    const at = Math.min(Math.max(current, 1), total);

    return (
        <div
            role="group"
            aria-label={label}
            className={cn('flex flex-col gap-2', className)}
        >
            <div aria-hidden className="flex gap-1">
                {steps.map((step, index) => (
                    <span
                        key={step}
                        className={cn(
                            'h-1 flex-1 rounded-full',
                            index < at
                                ? 'bg-surface-primary'
                                : 'bg-border-default',
                        )}
                    />
                ))}
            </div>
            <p aria-hidden className="text-caption-regular text-text-primary">
                {t('forms.stepper.step', { current: at, total })} ·{' '}
                {steps[at - 1]}
            </p>
            <ol className="sr-only">
                {steps.map((step, index) => (
                    <li
                        key={step}
                        aria-current={index + 1 === at ? 'step' : undefined}
                    >
                        {t('forms.stepper.step', {
                            current: index + 1,
                            total,
                        })}
                        : {step}
                        {index + 1 < at ? ` (${t('forms.stepper.done')})` : ''}
                    </li>
                ))}
            </ol>
        </div>
    );
}
