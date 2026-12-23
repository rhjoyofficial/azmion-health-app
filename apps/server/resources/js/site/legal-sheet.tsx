// The sheet of a legal text (plan-WP-10 decision 23, Figma WB-09): the line that says it is a draft, then
// the text. On paper the line stands at the top of EVERY page: app.css prints the sheet as a table and
// the line as its head, which a browser repeats.
import { TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export function LegalSheet({
    isDraft,
    draftLineClassName,
    className,
    children,
}: {
    isDraft: boolean;
    /** Where the line stands on the screen: edge to edge, or inside a card. */
    draftLineClassName?: string;
    className?: string;
    children: ReactNode;
}) {
    const { t } = useI18n();

    return (
        <div data-legal-sheet="" className={className}>
            {isDraft ? (
                <div
                    data-legal-draft=""
                    className="bg-surface-warning text-body-strong text-text-warning"
                >
                    <p
                        className={cn(
                            'flex items-start gap-3 py-3',
                            draftLineClassName,
                        )}
                    >
                        <Icon icon={TriangleAlert} />
                        <span className="min-w-0 break-words">
                            {t('site.legal.draft_line')}
                        </span>
                    </p>
                </div>
            ) : null}
            <div data-legal-text="">{children}</div>
        </div>
    );
}
