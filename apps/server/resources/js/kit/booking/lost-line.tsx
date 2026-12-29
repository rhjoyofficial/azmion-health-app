// The write did not end as it should: the line died, or the server failed. It may or may not have arrived, and everything typed is
// still here. So the title says that nobody knows, as a doubt: "It did not work" would be a guess, and invites a second payment.
import type { ReactNode } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { useFocusOnNews } from './news-focus';
import type { Lost } from './use-send';

export function LostLine({
    lost,
    what,
    children,
}: {
    lost: Lost | null;
    /**
     * What was sent: which words stand here (`booking_steps.doubt.*`, `lost.*`, `failed.*`). `next_page`: nothing was sent, a page was
     * only to be opened, and everybody sees that it was not.
     */
    what:
        | 'typed_words'
        | 'recording'
        | 'payment'
        | 'let_go'
        | 'try_again'
        | 'next_page';
    /** A way to find out, when there is one. */
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const news = useFocusOnNews(lost);

    if (lost === null) {
        return null;
    }

    const why = lost === 'line' ? 'lost' : 'failed';
    const isKnown = what === 'next_page';

    return (
        <div
            ref={news}
            tabIndex={-1}
            className="scroll-mt-24 scroll-mb-6 outline-none"
        >
            <Alert
                tone={isKnown ? 'danger' : 'warning'}
                announce
                title={t(
                    isKnown
                        ? `booking_steps.${why}.title`
                        : `booking_steps.doubt.${what}`,
                )}
            >
                <div className="flex flex-col items-start gap-3">
                    <p>
                        {t(
                            `booking_steps.${why}.${isKnown ? 'try_again' : what}`,
                        )}
                    </p>
                    {children}
                </div>
            </Alert>
        </div>
    );
}
