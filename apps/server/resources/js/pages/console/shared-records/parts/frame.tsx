// What the three "Shared with me" pages have in common: the way back, the column, and the block that
// stands there once a share is over. Each page mounts AuthWorkArea itself (with CONSOLE): the server's
// list of pages with the recovery-code notice is checked against the pages that mount it
// (RecoveryCodeNoticeKeptTest), and a frame hidden in here would not be seen. The tab of the browser
// gets ONE fixed word for each page (`tab`): it stays in the history of a clinic computer, so it
// never holds a name or the title of a paper.
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Lock } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { index } from '@/routes/console/shared-records';
import type { Refusal } from './share-check';

/** The frame of the three pages: the console, with "Shared with me" marked in its menu. */
export const CONSOLE = {
    surface: 'console',
    activeKey: 'shared-records',
} as const;

export type Way = { href: string; label: string };

export function SharedColumn({
    tab,
    back,
    intro,
    children,
}: {
    tab: string;
    back?: Way;
    intro?: string;
    children: ReactNode;
}) {
    return (
        <>
            <Head title={tab} />
            <div className="mx-auto flex w-full max-w-[1200px] min-w-0 flex-col gap-4">
                {back ? (
                    <Link
                        href={back.href}
                        className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <Icon icon={ArrowLeft} size="sm" />
                        {back.label}
                    </Link>
                ) : null}
                {intro ? (
                    <p className="text-body text-text-secondary">{intro}</p>
                ) : null}
                {children}
            </div>
        </>
    );
}

/** One block in place of the whole page: what the doctor cannot see now. */
export function InPlace({
    tab,
    icon,
    title,
    message,
    action,
}: {
    tab: string;
    icon: LucideIcon;
    title: string;
    message: string;
    action?: ReactNode;
}) {
    return (
        <SharedColumn tab={tab}>
            <div
                role="alert"
                className="rounded-md border border-border-default bg-surface-card"
            >
                <StateBlock
                    kind="empty"
                    icon={icon}
                    title={title}
                    message={message}
                    action={action}
                />
            </div>
        </SharedColumn>
    );
}

/**
 * The whole page once the server has said no: nothing of the patient is left on it. A 404 has many
 * causes and the server does not tell which, so the words name none, and the way leads to the list
 * and not to the patient, whose page may be closed too.
 */
export function SharingOver({
    refusal,
    tab,
}: {
    refusal: Refusal;
    tab: string;
}) {
    const { t } = useI18n();
    const ended = refusal === 'ended';

    return (
        <InPlace
            tab={tab}
            icon={Lock}
            title={t(
                ended
                    ? 'console_vault.ended.title'
                    : 'feedback.error_page.403.title',
            )}
            message={t(
                ended
                    ? 'console_vault.ended.hint'
                    : 'feedback.error_page.403.message',
            )}
            action={
                ended ? (
                    <Button
                        asChild
                        variant="secondary"
                        // Large text on a small phone: the words wrap inside the card.
                        className="max-w-full py-2 text-balance whitespace-normal"
                    >
                        <Link href={index.url()}>
                            {t('console_vault.papers.back')}
                        </Link>
                    </Button>
                ) : null
            }
        />
    );
}
