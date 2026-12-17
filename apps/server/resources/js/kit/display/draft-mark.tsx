// DraftMark (spec/06 section 0): a dashed "Draft" tag on anything not yet final (a prescription,
// a summary). Words and an icon, never colour alone.
import { Pencil } from 'lucide-react';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export function DraftMark({ className }: { className?: string }) {
    const { t } = useI18n();

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 rounded-full border border-dashed border-border-strong px-2.5 py-0.5 text-caption text-text-secondary',
                className,
            )}
        >
            <Icon icon={Pencil} size="sm" />
            {t('data.draft')}
        </span>
    );
}
