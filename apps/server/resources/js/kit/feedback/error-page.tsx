// ErrorPage (R15, pattern 57:2168): 403 no permission, 404 not found, 419 page expired, 422 a list
// link the list cannot follow (verifier round 2), 429 too many pages in a short while (plan-WP-10, lead
// decision K7), 500 server error, 503 planned work, in both languages, on StateBlock. The page form has an h1 with the code;
// `compact` is the in-place block (a 403 inside a partial reload) without a page heading.
// The lead renders it for Inertia error responses (bootstrap/app.php); nothing here fetches.
import {
    CircleAlert,
    Clock,
    FileQuestion,
    Hourglass,
    ListX,
    Lock,
    RefreshCw,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { StateBlock } from './state-block';

export type ErrorStatus = 403 | 404 | 419 | 422 | 429 | 500 | 503;

const icons: Record<ErrorStatus, LucideIcon> = {
    403: Lock,
    404: FileQuestion,
    419: Clock,
    422: ListX,
    429: Hourglass,
    500: CircleAlert,
    503: RefreshCw,
};

export function ErrorPage({
    status,
    compact = false,
    homeHref = '/',
    words,
    onReload,
    className,
}: {
    status: ErrorStatus;
    compact?: boolean;
    homeHref?: string;
    /** Instead of the words of the status, when the server knows more. */
    words?: { title: string; message: string };
    /** Default: reload the browser page. */
    onReload?: () => void;
    className?: string;
}) {
    const { t } = useI18n();
    const reload = onReload ?? (() => window.location.reload());
    const canReload = [419, 429, 500, 503].includes(status);

    const actions = (
        <div className="flex flex-wrap justify-center gap-3">
            {canReload ? (
                <Button onClick={reload}>
                    {t('feedback.error_page.reload')}
                </Button>
            ) : null}
            {status === 403 ? (
                <Button
                    variant="secondary"
                    onClick={() => window.history.back()}
                >
                    {t('feedback.error_page.back')}
                </Button>
            ) : null}
            {!compact && status !== 419 ? (
                <Button asChild variant={canReload ? 'secondary' : 'primary'}>
                    <a href={homeHref}>{t('feedback.error_page.home')}</a>
                </Button>
            ) : null}
        </div>
    );

    const block = (
        <StateBlock
            kind="empty"
            icon={icons[status]}
            title={words?.title ?? t(`feedback.error_page.${status}.title`)}
            message={
                words?.message ?? t(`feedback.error_page.${status}.message`)
            }
            action={actions}
            className={compact ? className : undefined}
        />
    );

    if (compact) {
        return block;
    }

    return (
        <div
            className={cn(
                'mx-auto flex max-w-xl flex-col items-center pt-10',
                className,
            )}
        >
            <h1 className="text-overline text-text-secondary">
                {t('feedback.error_page.code', { code: String(status) })}
            </h1>
            {block}
        </div>
    );
}
