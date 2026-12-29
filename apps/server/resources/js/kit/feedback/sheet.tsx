// Sheet 52:1170: a bottom sheet under 768 px (drag handle look, radius 24 on top) and a side sheet
// from the right on wider screens. Radix Dialog underneath: focus trapped, Escape, the scrim and
// Cancel close it, focus returns to the opener. Short choice lists and quick forms only.
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { iconButtonVariants } from '@/kit/actions/icon-button';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { FailedNote } from './failed';
import { useNothingBehind } from './nothing-behind';
import { OverlayBody, scrimClass, useReturnFocus } from './overlay-parts';

export type SheetProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: ReactNode;
    /** Replaces the default Cancel button at the bottom. */
    footer?: ReactNode;
    cancelLabel?: string;
    className?: string;
    children?: ReactNode;
};

export function Sheet({
    open,
    onOpenChange,
    title,
    description,
    footer,
    cancelLabel,
    className,
    children,
}: SheetProps) {
    const { t } = useI18n();
    const titleId = useId();
    const focus = useReturnFocus();
    useNothingBehind(open);

    return (
        <DialogPrimitive.Root open={open} onOpenChange={onOpenChange}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay
                    data-sheet-scrim=""
                    className={scrimClass}
                />
                <DialogPrimitive.Content
                    className={cn(
                        'fixed z-50 flex flex-col gap-2 bg-surface-raised pb-6 shadow-modal outline-none motion-reduce:animate-none',
                        'data-[state=closed]:animate-out data-[state=open]:animate-in',
                        // Under 768 px: bottom sheet.
                        'max-md:inset-x-0 max-md:bottom-0 max-md:max-h-[85dvh] max-md:rounded-t-xl max-md:pt-2 max-md:data-[state=closed]:slide-out-to-bottom max-md:data-[state=open]:slide-in-from-bottom',
                        // From 768 px: side sheet from the right.
                        'md:inset-y-0 md:right-0 md:w-100 md:pt-4 md:data-[state=closed]:slide-out-to-right md:data-[state=open]:slide-in-from-right',
                        className,
                    )}
                    onOpenAutoFocus={focus.onOpenAutoFocus}
                    onCloseAutoFocus={focus.onCloseAutoFocus}
                    {...(description ? {} : { 'aria-describedby': undefined })}
                >
                    <span
                        aria-hidden
                        className="mx-auto h-1 w-9 shrink-0 rounded-xs bg-border-strong md:hidden"
                    />
                    <div className="flex items-center gap-2 px-4 py-2">
                        <DialogPrimitive.Title
                            id={titleId}
                            className="flex-1 text-h2 text-text-primary"
                        >
                            {title}
                        </DialogPrimitive.Title>
                        <DialogPrimitive.Close
                            aria-label={t('common.actions.close')}
                            className={cn(
                                iconButtonVariants({ variant: 'ghost' }),
                                'max-md:hidden',
                            )}
                        >
                            <Icon icon={X} />
                        </DialogPrimitive.Close>
                    </div>
                    {description ? (
                        <DialogPrimitive.Description className="px-4 text-body text-text-secondary">
                            {description}
                        </DialogPrimitive.Description>
                    ) : null}
                    <OverlayBody
                        labelledBy={titleId}
                        className="text-text-primary"
                    >
                        {children}
                    </OverlayBody>
                    <FailedNote place="window" className="px-4 pt-2" />
                    <div className="px-4 pt-2">
                        {footer ?? (
                            <DialogPrimitive.Close asChild>
                                <Button variant="ghost" block>
                                    {cancelLabel ?? t('common.actions.cancel')}
                                </Button>
                            </DialogPrimitive.Close>
                        )}
                    </div>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
