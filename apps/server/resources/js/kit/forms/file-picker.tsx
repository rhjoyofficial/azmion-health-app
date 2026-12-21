// FilePicker: a plain file field in the kit's own words (WP-09 step 5, the owner's decision D3 on
// R1-3). A native file input draws "Choose File / No file chosen" in the browser's language,
// English on a Bangla page. This one draws a kit button and the chosen file's name, or "No file
// chosen", from lang, and keeps the real input: it lies over the button, see-through, so a click
// lands on the input itself, Tab reaches it, and its label, accept list and disabled state are
// the page's own (passed straight through, never widened). The button words are for the eye
// only (aria-hidden); the input is the one control a keyboard or a screen reader meets.
//
// The page owns the file: `onChange` is the input's own change handler, so a page that uploads at
// once may empty the input after reading it (the same file can be picked again) and the name of
// the picked file stays shown. A remount (`key`) starts the field again. The photo flow with
// reduce, progress and retry is FileUpload; this is the plain field.
import { Upload } from 'lucide-react';
import { useState } from 'react';
import type { ComponentProps } from 'react';
import { buttonVariants } from '@/kit/actions/button';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export type FilePickerProps = Omit<
    ComponentProps<'input'>,
    'type' | 'className' | 'children' | 'value'
> & {
    /** The field around the button and the name (the input fills the button). */
    className?: string;
};

export function FilePicker({
    className,
    onChange,
    disabled,
    ...input
}: FilePickerProps) {
    const { t } = useI18n();
    const [chosen, setChosen] = useState<string | null>(null);

    return (
        <div className={cn('flex min-w-0 items-center gap-3', className)}>
            <span className="relative inline-flex shrink-0">
                <input
                    {...input}
                    type="file"
                    disabled={disabled}
                    onChange={(event) => {
                        setChosen(event.target.files?.[0]?.name ?? null);
                        onChange?.(event);
                    }}
                    className="peer absolute inset-0 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
                />
                <span
                    aria-hidden
                    className={cn(
                        buttonVariants({ variant: 'secondary' }),
                        'pointer-events-none peer-hover:bg-surface-primary-subtle peer-focus-visible:outline-3 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-border-focus peer-disabled:border-border-default peer-disabled:bg-surface-card peer-disabled:text-text-disabled',
                    )}
                >
                    <Icon icon={Upload} size="sm" />
                    {t('forms.file_picker.choose')}
                </span>
            </span>
            <span
                className={cn(
                    'min-w-0 text-body break-words',
                    chosen === null || disabled
                        ? 'text-text-secondary'
                        : 'text-text-primary',
                )}
            >
                {chosen ?? t('forms.file_picker.none')}
            </span>
        </div>
    );
}
