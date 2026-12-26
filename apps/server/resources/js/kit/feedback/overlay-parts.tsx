// Shared pieces of the kit's overlays (Dialog, ConfirmDialog, Sheet): the scrim, the round icon
// badge of Figma 52:1169, focus return to the opener, and a body that scrolls when long.
import type { LucideIcon } from 'lucide-react';
import { useCallback, useLayoutEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

/** Scrim behind every modal overlay (surface/overlay at 60%). */
export const scrimClass =
    'fixed inset-0 z-50 bg-surface-overlay/60 data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 motion-reduce:animate-none';

/** Centred modal card: 400 wide (358 on a 390 phone), radius 16, modal elevation. */
export const modalCardClass =
    'fixed top-1/2 left-1/2 z-50 flex max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-100 -translate-x-1/2 -translate-y-1/2 flex-col gap-4 rounded-lg bg-surface-raised p-6 shadow-modal outline-none data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 motion-reduce:animate-none';

export type OverlayTone = 'confirm' | 'danger' | 'info';

const badgeTones: Record<OverlayTone, string> = {
    confirm: 'bg-surface-primary-subtle text-icon-primary',
    danger: 'bg-surface-danger-subtle text-text-danger',
    info: 'bg-surface-sunken text-icon-default',
};

export function IconBadge({
    icon,
    tone,
}: {
    icon: LucideIcon;
    tone: OverlayTone;
}) {
    return (
        <span
            className={cn(
                'flex size-12 shrink-0 items-center justify-center rounded-full',
                badgeTones[tone],
            )}
        >
            <Icon icon={icon} />
        </span>
    );
}

/**
 * Radix returns focus only to its own Trigger. Kit overlays are usually opened from state, so the
 * element that had focus when the overlay opened is remembered and focused again on close.
 */
export function useReturnFocus() {
    const opener = useRef<HTMLElement | null>(null);

    const onOpenAutoFocus = useCallback(() => {
        const active = document.activeElement;
        opener.current =
            active instanceof HTMLElement && active !== document.body
                ? active
                : null;
    }, []);

    const onCloseAutoFocus = useCallback((event: Event) => {
        const target = opener.current;
        opener.current = null;

        // The window takes its time to go away. What the page has said meanwhile has the focus, and keeps it. A window
        // below this one takes the focus only to hold it: that is no news.
        const active = document.activeElement;

        if (
            active !== null &&
            active !== document.body &&
            !active.matches('[role="dialog"], [role="alertdialog"]')
        ) {
            event.preventDefault();

            return;
        }

        if (target && target.isConnected) {
            event.preventDefault();
            target.focus({ preventScroll: true });
        }
    }, []);

    return { onOpenAutoFocus, onCloseAutoFocus };
}

/** A body that becomes a keyboard-scrollable region only when its content overflows. */
export function OverlayBody({
    labelledBy,
    className,
    children,
}: {
    labelledBy?: string;
    className?: string;
    children: ReactNode;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [scrollable, setScrollable] = useState(false);

    useLayoutEffect(() => {
        const node = ref.current;

        if (!node) {
            return;
        }

        const measure = () =>
            setScrollable(node.scrollHeight > node.clientHeight + 1);
        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);
        observer.observe(node);

        return () => observer.disconnect();
    }, [children]);

    return (
        <div
            ref={ref}
            data-slot="overlay-body"
            role={scrollable ? 'region' : undefined}
            aria-labelledby={scrollable ? labelledBy : undefined}
            tabIndex={scrollable ? 0 : undefined}
            className={cn(
                'min-h-0 flex-1 overflow-y-auto text-body text-text-secondary',
                className,
            )}
        >
            {children}
        </div>
    );
}
