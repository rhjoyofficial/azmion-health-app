// Toast 52:1247 over Sonner (decision 26, R21): Neutral, Success, Error on the dark surface of
// Figma (night/800, white words, primary/300 action) in both themes, at most one action.
// 4 seconds, 6 when it carries an action or is an error. Sonner's region is the one polite live
// region; its Alt+T hotkey is off (ui/sonner.tsx). A toast is never the only place an error
// shows: put the error inline too (field error, Alert or StateBlock).
import { Check, Info, TriangleAlert } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect } from 'react';
import { toast as sonner } from 'sonner';
import { Toaster } from '@/components/ui/sonner';
import { EARLY_TOAST } from '@/hooks/server-words';
import type { ServerWords } from '@/hooks/server-words';
import { useFlashToast } from '@/hooks/use-flash-toast';
import { useFailedAnswerToast } from '@/hooks/use-failed-answer-toast';
import { useLimitToast } from '@/hooks/use-limit-toast';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { ToastRegionProps } from './toast-region';

export type ToastTone = 'neutral' | 'success' | 'error';

export type ToastAction = { label: string; onClick: () => void };

export type ToastOptions = {
    action?: ToastAction;
    /** Milliseconds; default 4000, or 6000 with an action or for an error. */
    duration?: number;
    /** Same id = the toast is replaced, not stacked. */
    id?: string | number;
};

const tones: Record<ToastTone, { icon: LucideIcon; iconClass: string }> = {
    neutral: { icon: Info, iconClass: 'text-text-on-inverse' },
    success: { icon: Check, iconClass: 'text-icon-success-on-inverse' },
    error: { icon: TriangleAlert, iconClass: 'text-icon-danger-on-inverse' },
};

function ToastCard({
    id,
    tone,
    message,
    action,
}: {
    id: string | number;
    tone: ToastTone;
    message: string;
    action?: ToastAction;
}) {
    const { icon, iconClass } = tones[tone];

    return (
        <div
            data-testid="kit-toast"
            data-tone={tone}
            className="flex w-full items-center gap-3 rounded-md bg-surface-inverse px-4 py-3 shadow-raised"
        >
            <Icon icon={icon} size="sm" className={cn('size-5', iconClass)} />
            <p className="min-w-0 flex-1 text-body text-text-on-inverse">
                {message}
            </p>
            {action ? (
                <button
                    type="button"
                    className="-my-2 min-h-touch shrink-0 rounded-sm px-1 text-body-strong text-text-link-on-inverse hover:underline"
                    onClick={() => {
                        action.onClick();
                        sonner.dismiss(id);
                    }}
                >
                    {action.label}
                </button>
            ) : null}
        </div>
    );
}

// Sonner drops what is said while no region stands. The region is loaded after the page (toast-region.tsx), so
// what a page says before that waits here, and the region says it when it comes.
let regions = 0;
let lastEarly = 0;
const early = new Map<string | number, () => void>();

function open(
    tone: ToastTone,
    message: string,
    options: ToastOptions = {},
): string | number {
    const { action, duration, id } = options;

    if (regions === 0) {
        const key = id ?? `early-${++lastEarly}`;
        early.set(key, () => open(tone, message, { ...options, id: key }));
        window.dispatchEvent(new Event(EARLY_TOAST));

        return key;
    }

    return sonner.custom(
        (toastId) => (
            <ToastCard
                id={toastId}
                tone={tone}
                message={message}
                action={action}
            />
        ),
        {
            id,
            duration: duration ?? (action || tone === 'error' ? 6000 : 4000),
        },
    );
}

/** The kit's toast API. Words come from the caller, already translated with t(). */
export const toast = {
    show: (message: string, options?: ToastOptions) =>
        open('neutral', message, options),
    success: (message: string, options?: ToastOptions) =>
        open('success', message, options),
    error: (message: string, options?: ToastOptions) =>
        open('error', message, options),
    has: (id: string | number) =>
        early.has(id) || sonner.getToasts().some((one) => one.id === id),
    dismiss: (id?: string | number) => {
        if (id === undefined) {
            early.clear();
        } else {
            early.delete(id);
        }

        return sonner.dismiss(id);
    },
};

export function sayAsToast({ tone, message, id, duration }: ServerWords): void {
    open(tone, message, { id, duration });
}

/**
 * The toast region with its name in the page language. KitRoot mounts it once (it needs the
 * I18nProvider), through toast-region.tsx, which loads this file; server flashes
 * (`Inertia::flash('toast', ...)`), used-up limits and failed answers show through it.
 */
export function KitToaster() {
    const { t } = useI18n();

    useFlashToast();
    useLimitToast();
    useFailedAnswerToast();
    useEffect(() => {
        // After the effects of Toaster, a child, so Sonner already listens.
        regions += 1;
        const said = [...early.values()];
        early.clear();
        said.forEach((say) => say());

        return () => {
            regions -= 1;
        };
    }, []);

    return <Toaster containerAriaLabel={t('feedback.toast.region')} />;
}

/** The region as toast-region.tsx loads it: first it says what waited for it. */
export function WaitingToaster({ takeOver }: ToastRegionProps) {
    useEffect(() => {
        // After the effects of KitToaster, a child, so Sonner already listens.
        takeOver().forEach(sayAsToast);
    }, [takeOver]);

    return <KitToaster />;
}
