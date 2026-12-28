// Dialog 52:1169 Kind=Info: icon, title, words, one "Got it" button. Radix Dialog underneath:
// focus is trapped, starts on Got it, Escape and the scrim close it, focus returns to the opener.
// Long content scrolls inside the card (the buttons stay in view).
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { Info } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useId, useRef } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { FailedNote } from './failed';
import { useNothingBehind } from './nothing-behind';
import {
    IconBadge,
    OverlayBody,
    modalCardClass,
    scrimClass,
    useReturnFocus,
} from './overlay-parts';

export type DialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: ReactNode;
    icon?: LucideIcon;
    /** Words on the one button; default "Got it". */
    closeLabel?: string;
    className?: string;
    children?: ReactNode;
};

export function Dialog({
    open,
    onOpenChange,
    title,
    description,
    icon = Info,
    closeLabel,
    className,
    children,
}: DialogProps) {
    const { t } = useI18n();
    const titleId = useId();
    const closeRef = useRef<HTMLButtonElement>(null);
    const focus = useReturnFocus();
    useNothingBehind(open);

    return (
        <DialogPrimitive.Root open={open} onOpenChange={onOpenChange}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay
                    data-fades=""
                    className={scrimClass}
                />
                <DialogPrimitive.Content
                    data-fades=""
                    className={cn(modalCardClass, className)}
                    onOpenAutoFocus={(event) => {
                        focus.onOpenAutoFocus();
                        event.preventDefault();
                        closeRef.current?.focus({ preventScroll: true });
                    }}
                    onCloseAutoFocus={focus.onCloseAutoFocus}
                    // No description: tell Radix there is none on purpose.
                    {...(description ? {} : { 'aria-describedby': undefined })}
                >
                    <IconBadge icon={icon} tone="info" />
                    <DialogPrimitive.Title
                        id={titleId}
                        className="text-h2 text-text-primary"
                    >
                        {title}
                    </DialogPrimitive.Title>
                    {description || children ? (
                        <OverlayBody labelledBy={titleId}>
                            {description ? (
                                <DialogPrimitive.Description>
                                    {description}
                                </DialogPrimitive.Description>
                            ) : null}
                            {children ? (
                                <div className={cn(description && 'mt-3')}>
                                    {children}
                                </div>
                            ) : null}
                        </OverlayBody>
                    ) : null}
                    <FailedNote place="window" />
                    <DialogPrimitive.Close asChild>
                        <Button ref={closeRef} block>
                            {closeLabel ?? t('feedback.dialog.got_it')}
                        </Button>
                    </DialogPrimitive.Close>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
