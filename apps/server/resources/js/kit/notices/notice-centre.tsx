// The notice centre (plan-WP-15 decision 16): everything Dorodi told this login, newest first, for patients, doctors and staff. The
// frame around it is the one of the website. A title holds our name and no other value. A text may name a
// person, so it stands in the page only: the tab says one fixed word.
import { Link } from '@inertiajs/react';
import { Suspense, lazy, useRef } from 'react';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { NoticeRow, NoticesPage } from '@/types/notices-pages';
import { useNotices } from './use-notices';
import { WithoutIt } from './without';

const LiveNotices = lazy(() => import('./live'));

/** A long Bangla label must not push a 360 px screen wide. */
const WRAP = 'h-auto min-h-touch max-w-full py-2 text-center whitespace-normal';

export function NoticeCentre(props: NoticesPage) {
    const { t } = useI18n();
    const notices = useNotices(props);
    const count = useRef<HTMLParagraphElement>(null);
    const { rows, unread, arrived, userId } = notices;

    return (
        <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p
                    ref={count}
                    tabIndex={-1}
                    className="text-body text-text-secondary outline-none"
                >
                    {unread === 0
                        ? t('notices.none_unread')
                        : unread > 99
                          ? t('notices.unread_many', { count: 99 })
                          : t('notices.unread', { count: unread })}
                </p>
                {unread === 0 ? null : (
                    <Button
                        variant="secondary"
                        className={WRAP}
                        loading={notices.saving}
                        onClick={() => {
                            // The button goes away with the last unread one.
                            count.current?.focus();
                            notices.markAllRead();
                        }}
                    >
                        {t('notices.mark_all')}
                    </Button>
                )}
            </div>
            <p role="status" className="sr-only">
                {arrived > 0 ? (
                    <span key={rows[0]?.id}>
                        {t('notices.arrived', { count: arrived })}
                    </span>
                ) : null}
            </p>
            {notices.saveFailed ? (
                <Alert tone="danger" announce title={t('notices.not_saved')} />
            ) : null}
            {rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    title={t('notices.empty')}
                    message={t('notices.empty_hint')}
                />
            ) : (
                <ul
                    aria-label={t('notices.title')}
                    className="flex flex-col gap-3"
                >
                    {rows.map((row) => (
                        <li key={row.id}>
                            <NoticeCard row={row} markRead={notices.markRead} />
                        </li>
                    ))}
                </ul>
            )}
            {notices.hasMore ? (
                <LoadMore
                    onClick={notices.loadMore}
                    loading={notices.loadingMore}
                    failed={notices.moreFailed}
                />
            ) : null}
            {userId === null ? null : (
                <WithoutIt>
                    <Suspense fallback={null}>
                        <LiveNotices userId={userId} onNews={notices.news} />
                    </Suspense>
                </WithoutIt>
            )}
        </div>
    );
}

function NoticeCard({
    row,
    markRead,
}: {
    row: NoticeRow;
    markRead: (id: string) => void;
}) {
    const { t } = useI18n();
    const heading = useRef<HTMLHeadingElement>(null);
    const titleId = `notice-${row.id}`;

    return (
        <article
            aria-labelledby={titleId}
            className="flex min-w-0 flex-col gap-2 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                {row.isRead ? null : (
                    <Badge tone="primary">{t('notices.new')}</Badge>
                )}
                <DateText
                    value={row.at}
                    mode="datetime"
                    className="text-small text-text-secondary"
                />
            </div>
            <h2
                id={titleId}
                ref={heading}
                tabIndex={-1}
                className="text-body-strong break-words text-text-primary outline-none"
            >
                {row.title ?? t('notices.no_title')}
            </h2>
            <p
                className={
                    row.body === null
                        ? 'text-small text-text-secondary'
                        : 'text-body break-words whitespace-pre-line text-text-primary'
                }
            >
                {row.body ?? t('notices.no_details')}
            </p>
            {row.href === null && row.isRead ? null : (
                <div className="flex flex-wrap items-center gap-3">
                    {row.href === null ? null : (
                        <Button asChild className={WRAP}>
                            <Link
                                href={row.href}
                                aria-describedby={titleId}
                                onClick={() => {
                                    if (!row.isRead) {
                                        markRead(row.id);
                                    }
                                }}
                            >
                                {t('notices.open')}
                            </Link>
                        </Button>
                    )}
                    {row.isRead ? null : (
                        <Button
                            variant="secondary"
                            className={WRAP}
                            aria-describedby={titleId}
                            onClick={() => {
                                // This button goes away: whoever uses the keyboard stays at the notice.
                                heading.current?.focus();
                                markRead(row.id);
                            }}
                        >
                            {t('notices.mark')}
                        </Button>
                    )}
                </div>
            )}
        </article>
    );
}
