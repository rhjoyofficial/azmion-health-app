import { useAppearance } from '@/hooks/use-appearance';
import { useIsMobile } from '@/hooks/use-mobile';
import { useToastTop } from '@/hooks/use-toast-top';
import { Toaster as Sonner, type ToasterProps } from 'sonner';

// Toast 52:1247 (plan-WP-06 decision 26, R21): Neutral, Success, Error on the kit tokens; one
// polite live region; no Alt+T hotkey (hotkey={[]}). A toast is never the only place an error shows.
function Toaster({ ...props }: ToasterProps) {
    const { resolvedAppearance } = useAppearance();
    const isMobile = useIsMobile();
    const top = useToastTop(isMobile);

    return (
        <Sonner
            theme={resolvedAppearance}
            className="toaster group"
            // On a phone the main button of a form stands at the bottom: the toast goes under the bar of the page.
            position={isMobile ? 'top-center' : 'bottom-center'}
            offset={isMobile ? { top } : undefined}
            mobileOffset={{ top }}
            hotkey={[]}
            toastOptions={{
                classNames: {
                    toast: 'rounded-md shadow-raised text-body',
                    title: 'text-body-strong',
                    description: 'text-caption-regular',
                },
            }}
            style={
                {
                    '--normal-bg': 'var(--surface-raised)',
                    '--normal-text': 'var(--text-primary)',
                    '--normal-border': 'var(--border-default)',
                    '--success-bg': 'var(--surface-success-subtle)',
                    '--success-text': 'var(--text-success)',
                    '--success-border': 'var(--border-success)',
                    '--error-bg': 'var(--surface-danger-subtle)',
                    '--error-text': 'var(--text-danger)',
                    '--error-border': 'var(--border-danger)',
                    '--border-radius': 'var(--radius-md)',
                } as React.CSSProperties
            }
            {...props}
        />
    );
}

export { Toaster };
