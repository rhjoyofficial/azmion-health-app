// Keeps the home of a patient fresh while it matters (WP-26). Loaded after the page stands: a page on which nothing runs never asks for it.
// `now`: somebody waits for a doctor or may come into a call, so the question also keeps them signed in, as on the page that waits.
// `day`: a consult is today; the page asks only so that the way into the call appears in time.
import { Suspense, lazy } from 'react';
import { useFresh } from '@/kit/duty/use-fresh';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { WithoutIt } from '@/kit/notices/without';
import { useAskAgain } from '@/kit/queue/use-ask-again';

const LiveBooking = lazy(async () => ({
    default: (await import('@/kit/queue/live')).LiveBooking,
}));

/** What can change on its own. What waits for the person changes by what they do themselves. */
const PARTS = ['next', 'doctor'];

function Lost({ shown }: { shown: boolean }) {
    const { t } = useI18n();

    return shown ? (
        <Alert tone="warning" announce title={t('home.lost')} />
    ) : null;
}

function Now({ bookingId }: { bookingId: string | null }) {
    const { isLost, news } = useAskAgain(PARTS, true);

    return (
        <>
            <Lost shown={isLost} />
            {bookingId === null ? null : (
                <WithoutIt>
                    <Suspense fallback={null}>
                        <LiveBooking bookingId={bookingId} onNews={news} />
                    </Suspense>
                </WithoutIt>
            )}
        </>
    );
}

function Day() {
    return <Lost shown={useFresh(PARTS, false).isStale} />;
}

export function HomeLive({
    watch,
    bookingId,
}: {
    watch: 'now' | 'day';
    bookingId: string | null;
}) {
    return watch === 'now' ? <Now bookingId={bookingId} /> : <Day />;
}
