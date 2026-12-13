// BulkActionBar 51:1033: "3 selected", the caller's actions, and clear. The count sits in a live
// region that is always in the page, so a screen reader hears each change.
import { X } from 'lucide-react';
import type { ReactNode } from 'react';
import { IconButton } from '@/kit/actions/icon-button';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export function BulkActionBar({
    count,
    onClear,
    children,
    className,
}: {
    count: number;
    onClear: () => void;
    children?: ReactNode;
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <div className={className}>
            <p role="status" className="sr-only">
                {count > 0 ? t('data.bulk.selected', { count }) : ''}
            </p>
            {count > 0 ? (
                <div
                    role="group"
                    aria-label={t('data.bulk.label')}
                    className={cn(
                        'flex flex-wrap items-center gap-3 rounded-md bg-surface-primary-subtle px-4 py-2',
                    )}
                >
                    <p
                        aria-hidden
                        className="text-body-strong text-primary-700"
                    >
                        {t('data.bulk.selected', { count })}
                    </p>
                    <div className="ml-auto flex flex-wrap items-center gap-2">
                        {children}
                        <IconButton
                            icon={X}
                            label={t('data.bulk.clear')}
                            tooltip={false}
                            onClick={onClear}
                        />
                    </div>
                </div>
            ) : null}
        </div>
    );
}
