// What the three "Shared with me" pages have in common: the way back, the column, and the block that
// stands there once a share is over. Each page mounts AuthWorkArea itself (with CONSOLE): the server's
// list of pages with the recovery-code notice is checked against the pages that mount it
// (RecoveryCodeNoticeKeptTest), and a frame hidden in here would not be seen. The tab of the browser
// gets ONE fixed word for each page (`tab`): it stays in the history of a clinic computer, so it
// never holds a name or the title of a paper.
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, CalendarX2, Lock } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import type { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { Refusal } from './share-check';

// The menu item comes with the menu file of the console (its own owner, plan-WP-18 "Shared files").
// Until then the key marks nothing, and "Today" is not shown as the open page.
export const CONSOLE = {
    surface: 'console',
    activeKey: 'shared-records' as ComponentProps<
        typeof AuthWorkArea
    >['activeKey'],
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

/** The whole page once the server has said no: nothing of the patient is left on it. */
export function SharingOver({
    refusal,
    what,
    tab,
    back,
}: {
    refusal: Refusal;
    what: 'paper' | 'person';
    tab: string;
    /** Left out where nothing is left behind it. */
    back?: Way;
}) {
    const { t } = useI18n();
    const ended = refusal === 'ended';

    return (
        <SharedColumn tab={tab}>
            <div
                role="alert"
                className="rounded-md border border-border-default bg-surface-card"
            >
                <StateBlock
                    kind="empty"
                    icon={ended ? CalendarX2 : Lock}
                    title={t(
                        ended
                            ? `console_vault.ended.${what}`
                            : 'feedback.error_page.403.title',
                    )}
                    message={t(
                        ended
                            ? `console_vault.ended.${what}_hint`
                            : 'feedback.error_page.403.message',
                    )}
                    action={
                        ended && back ? (
                            <Button
                                asChild
                                variant="secondary"
                                // Large text on a small phone: the words wrap inside the card.
                                className="max-w-full py-2 text-balance whitespace-normal"
                            >
                                <Link href={back.href}>{back.label}</Link>
                            </Button>
                        ) : null
                    }
                />
            </div>
        </SharedColumn>
    );
}
