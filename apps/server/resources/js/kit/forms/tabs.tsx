// Tabs with count 45:298 / 45:299: Default, Selected (underline), Focus, Disabled; an optional count
// after the label ("Upcoming 3", digits follow the setting). Radix underneath: arrow keys move
// between tabs, Home / End jump, the panel follows the selected tab.
import * as TabsPrimitive from '@radix-ui/react-tabs';
import type { ReactNode } from 'react';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export type TabItem<T extends string> = {
    value: T;
    label: string;
    count?: number;
    disabled?: boolean;
    content: ReactNode;
};

export function Tabs<T extends string>({
    label,
    tabs,
    value,
    defaultValue,
    onChange,
    className,
}: {
    /** The tab list's name for screen readers. */
    label: string;
    tabs: TabItem<T>[];
    value?: T;
    defaultValue?: T;
    onChange?: (value: T) => void;
    className?: string;
}) {
    const { digits, grouping } = useI18n();

    return (
        <TabsPrimitive.Root
            value={value}
            defaultValue={defaultValue ?? tabs[0]?.value}
            onValueChange={(next) => {
                const tab = tabs.find((item) => item.value === next);

                if (tab) {
                    onChange?.(tab.value);
                }
            }}
            className={cn('flex flex-col gap-4', className)}
        >
            <TabsPrimitive.List
                aria-label={label}
                className="flex gap-1 overflow-x-auto border-b border-border-default"
            >
                {tabs.map((tab) => (
                    <TabsPrimitive.Trigger
                        key={tab.value}
                        value={tab.value}
                        disabled={tab.disabled}
                        // The row scrolls and cuts what lies outside of it: the focus ring is drawn inside the tab.
                        className="group -mb-px inline-flex min-h-touch shrink-0 items-center gap-2 border-b-2 border-transparent px-3 text-label text-text-primary transition-colors hover:text-text-link focus-visible:-outline-offset-4 disabled:cursor-not-allowed disabled:text-text-disabled data-[state=active]:border-surface-primary data-[state=active]:text-text-link motion-reduce:transition-none"
                    >
                        {tab.label}{' '}
                        {tab.count === undefined ? null : (
                            <span className="rounded-full bg-surface-sunken px-1.5 text-caption text-text-secondary group-data-[state=active]:bg-surface-primary-subtle-hover group-data-[state=active]:text-text-link">
                                {formatNumber(tab.count, { digits, grouping })}
                            </span>
                        )}
                    </TabsPrimitive.Trigger>
                ))}
            </TabsPrimitive.List>
            {tabs.map((tab) => (
                <TabsPrimitive.Content
                    key={tab.value}
                    value={tab.value}
                    className="outline-none"
                >
                    {tab.content}
                </TabsPrimitive.Content>
            ))}
        </TabsPrimitive.Root>
    );
}
