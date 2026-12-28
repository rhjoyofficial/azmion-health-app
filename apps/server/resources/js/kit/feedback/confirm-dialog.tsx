// ConfirmDialog 52:1169 Kind=Confirm and Kind=Danger, on Radix AlertDialog (decision 26):
// focus starts on the safe button (Cancel), Escape cancels, the scrim does not close it (a typed
// reason is never lost to a stray tap), focus returns to the opener.
// `reasonRequired` adds a "type a reason" field (emergency access, amend, cancel, waive; spec/01
// 6.2): Confirm stays disabled until the trimmed reason reaches the minimum length, and Confirm's
// description says how many characters are still missing.
// `busy` = the action is running: Confirm shows a spinner, Cancel and Escape do nothing.
// The dialog never closes itself on Confirm: the caller closes it when the action succeeded.
import * as AlertDialogPrimitive from '@radix-ui/react-alert-dialog';
import { CircleHelp, TriangleAlert } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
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

export type ReasonRule = {
    minLength: number;
    maxLength?: number;
    /** Field label; default "Reason". */
    label?: string;
    /** Hint under the field; default: how long the reason must be. */
    hint?: string;
};

export type ConfirmDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: ReactNode;
    /** confirm = primary main action; danger = red main action that says what cannot be undone. */
    tone?: 'confirm' | 'danger';
    icon?: LucideIcon;
    confirmLabel: string;
    cancelLabel?: string;
    /** A second way on, when there are two and neither is a danger. Then Confirm stands first and has the focus. */
    other?: { label: string; onPress: () => void };
    /** Called with the trimmed reason when `reasonRequired` is set, else with undefined. */
    onConfirm: (reason?: string) => void;
    busy?: boolean;
    reasonRequired?: ReasonRule;
    className?: string;
    children?: ReactNode;
};

export function ConfirmDialog({
    open,
    onOpenChange,
    title,
    description,
    tone = 'confirm',
    icon,
    confirmLabel,
    cancelLabel,
    other,
    onConfirm,
    busy = false,
    reasonRequired,
    className,
    children,
}: ConfirmDialogProps) {
    const { t } = useI18n();
    const titleId = useId();
    const remainingId = useId();
    const focus = useReturnFocus();
    const confirmButton = useRef<HTMLButtonElement>(null);
    const card = useRef<HTMLDivElement>(null);
    const [reason, setReason] = useState('');
    const [wasOpen, setWasOpen] = useState(open);

    useNothingBehind(open, card);

    // A closed dialog forgets its reason (adjusting state on a prop change, during render).
    if (open !== wasOpen) {
        setWasOpen(open);

        if (!open) {
            setReason('');
        }
    }

    const trimmed = reason.trim();
    const remaining = reasonRequired
        ? Math.max(0, reasonRequired.minLength - trimmed.length)
        : 0;
    const blocked = remaining > 0;
    // A minimum of one character means "any reason": counting words ("at least 1 characters")
    // would read wrong, so the dialog asks for a reason in plain words (Figma AD-33).
    const anyReason = (reasonRequired?.minLength ?? 0) <= 1;

    const changeOpen = (next: boolean) => {
        if (busy && !next) {
            return;
        }

        onOpenChange(next);
    };

    const confirm = () => {
        if (busy || blocked) {
            return;
        }

        onConfirm(reasonRequired ? trimmed : undefined);
    };

    // Words that may wrap: with two ways on they are whole sentences.
    const wide = other
        ? 'h-auto min-h-touch py-2 whitespace-normal'
        : 'sm:flex-1';
    const cancellation = (
        <AlertDialogPrimitive.Cancel asChild>
            <Button
                variant={other ? 'ghost' : 'secondary'}
                className={wide}
                disabled={busy}
            >
                {cancelLabel ?? t('common.actions.cancel')}
            </Button>
        </AlertDialogPrimitive.Cancel>
    );
    const confirmation = (
        <Button
            ref={confirmButton}
            variant={tone === 'danger' ? 'danger' : 'primary'}
            className={wide}
            onClick={confirm}
            loading={busy}
            disabled={blocked}
            aria-describedby={blocked ? remainingId : undefined}
        >
            {confirmLabel}
        </Button>
    );

    return (
        <AlertDialogPrimitive.Root open={open} onOpenChange={changeOpen}>
            <AlertDialogPrimitive.Portal>
                <AlertDialogPrimitive.Overlay
                    data-fades=""
                    className={scrimClass}
                />
                <AlertDialogPrimitive.Content
                    ref={card}
                    data-fades=""
                    className={cn(modalCardClass, className)}
                    onOpenAutoFocus={(event) => {
                        focus.onOpenAutoFocus();

                        if (other) {
                            // Radix gives the focus to Cancel otherwise.
                            event.preventDefault();
                            confirmButton.current?.focus({
                                preventScroll: true,
                            });
                        }
                    }}
                    onCloseAutoFocus={focus.onCloseAutoFocus}
                    onEscapeKeyDown={(event) => {
                        if (busy) {
                            event.preventDefault();
                        }
                    }}
                    {...(description ? {} : { 'aria-describedby': undefined })}
                >
                    <IconBadge
                        icon={
                            icon ??
                            (tone === 'danger' ? TriangleAlert : CircleHelp)
                        }
                        tone={tone}
                    />
                    <AlertDialogPrimitive.Title
                        id={titleId}
                        className="text-h2 text-text-primary"
                    >
                        {title}
                    </AlertDialogPrimitive.Title>
                    {description || children || reasonRequired ? (
                        <OverlayBody
                            labelledBy={titleId}
                            className="flex flex-col gap-4"
                        >
                            {description ? (
                                <AlertDialogPrimitive.Description>
                                    {description}
                                </AlertDialogPrimitive.Description>
                            ) : null}
                            {children}
                            {reasonRequired ? (
                                <FormField
                                    label={
                                        reasonRequired.label ??
                                        t('feedback.confirm.reason_label')
                                    }
                                    hint={
                                        reasonRequired.hint ??
                                        (anyReason
                                            ? t(
                                                  'feedback.confirm.reason_hint_any',
                                              )
                                            : t(
                                                  'feedback.confirm.reason_hint',
                                                  {
                                                      min: reasonRequired.minLength,
                                                  },
                                              ))
                                    }
                                    required
                                    disabled={busy}
                                >
                                    {(control) => (
                                        <Textarea
                                            {...control}
                                            rows={3}
                                            value={reason}
                                            maxLength={reasonRequired.maxLength}
                                            onChange={(event) =>
                                                setReason(event.target.value)
                                            }
                                        />
                                    )}
                                </FormField>
                            ) : null}
                        </OverlayBody>
                    ) : null}
                    {blocked ? (
                        <p
                            id={remainingId}
                            className="text-caption-regular text-text-secondary"
                        >
                            {anyReason
                                ? t('feedback.confirm.reason_missing')
                                : t('feedback.confirm.reason_remaining', {
                                      count: remaining,
                                  })}
                        </p>
                    ) : null}
                    <FailedNote place="window" />
                    {other ? (
                        <div className="flex flex-col gap-3">
                            {confirmation}
                            <Button
                                variant="secondary"
                                className={wide}
                                onClick={other.onPress}
                                disabled={busy}
                            >
                                {other.label}
                            </Button>
                            {cancellation}
                        </div>
                    ) : (
                        <div
                            className={cn(
                                'flex gap-3 sm:flex-row',
                                // On a phone too the way back stands before what cannot be undone.
                                tone === 'danger'
                                    ? 'flex-col'
                                    : 'flex-col-reverse',
                            )}
                        >
                            {cancellation}
                            {confirmation}
                        </div>
                    )}
                </AlertDialogPrimitive.Content>
            </AlertDialogPrimitive.Portal>
        </AlertDialogPrimitive.Root>
    );
}
