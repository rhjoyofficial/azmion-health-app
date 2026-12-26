// The write did not end as it should: the line died, or the server failed. It may or may not have arrived, and everything typed is
// still here.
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
    /** What was sent: which words stand here (`booking_steps.lost.*`, `booking_steps.failed.*`). */
    what: 'typed_words' | 'recording' | 'payment' | 'let_go' | 'try_again';
    /** A way to find out, when there is one. */
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const news = useFocusOnNews(lost);

    if (lost === null) {
        return null;
    }

    const isLine = lost === 'line';

    return (
        <div
            ref={news}
            tabIndex={-1}
            className="scroll-mt-24 scroll-mb-6 outline-none"
        >
            <Alert
                tone="danger"
                announce
                title={t(
                    isLine
                        ? 'booking_steps.lost.title'
                        : 'booking_steps.failed.title',
                )}
            >
                <div className="flex flex-col items-start gap-3">
                    <p>
                        {t(
                            isLine
                                ? `booking_steps.lost.${what}`
                                : `booking_steps.failed.${what}`,
                        )}
                    </p>
                    {children}
                </div>
            </Alert>
        </div>
    );
}
