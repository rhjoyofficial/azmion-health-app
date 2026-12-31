// Disclosure: one open-and-close row (the questions of the FAQ, plan-WP-10 decision 21). The title is a
// real button inside a heading, so it is in the page outline, works with Enter and Space, and says
// whether it is open. A closed body stays in the page but is hidden from everyone.
import { ChevronDown } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export function Disclosure({
    title,
    headingLevel = 3,
    defaultOpen = false,
    onOpenChange,
    children,
    className,
}: {
    title: string;
    /** The level of the title in the page's outline. */
    headingLevel?: 2 | 3 | 4;
    defaultOpen?: boolean;
    /** For a body that is fetched when it is opened. */
    onOpenChange?: (open: boolean) => void;
    children: ReactNode;
    className?: string;
}) {
    const [open, setOpen] = useState(defaultOpen);
    const panelId = useId();
    const Heading = `h${headingLevel}` as const;

    return (
        <div className={cn('border-b border-border-default', className)}>
            <Heading>
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={panelId}
                    onClick={() => {
                        setOpen(!open);
                        onOpenChange?.(!open);
                    }}
                    className="flex min-h-touch w-full items-center gap-3 rounded-sm px-1 py-3 text-left text-body-strong text-text-primary hover:bg-surface-sunken"
                >
                    <span className="min-w-0 flex-1 break-words">{title}</span>
                    <Icon
                        icon={ChevronDown}
                        tone="default"
                        className={cn(
                            'transition-transform motion-reduce:transition-none',
                            open && 'rotate-180',
                        )}
                    />
                </button>
            </Heading>
            <div
                id={panelId}
                hidden={!open}
                className="px-1 pb-4 text-body break-words text-text-secondary"
            >
                {children}
            </div>
        </div>
    );
}
