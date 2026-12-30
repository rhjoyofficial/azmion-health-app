// Is anything sold, is the area served, are the terms accepted: said on the first page of a booking and of "a doctor now".
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { BookingStartPage } from '@/types/booking-pages';

/** What stands in the way of a booking, said before anything is picked. */
export function BeforeBooking({
    page,
}: {
    page: Pick<
        BookingStartPage,
        | 'bookingOpen'
        | 'coverage'
        | 'outsideText'
        | 'profileUrl'
        | 'consentUrl'
        | 'consentWaits'
    >;
}) {
    const { t } = useI18n();
    const button = (href: string | null, words: string): ReactNode =>
        href === null ? null : (
            <Button asChild variant="secondary" className={wrapButton}>
                <Link href={href}>{words}</Link>
            </Button>
        );

    return (
        <>
            {page.bookingOpen ? null : (
                <Alert
                    tone="info"
                    title={t('booking_find.start.not_open_title')}
                >
                    {t('booking_find.start.not_open_body')}
                </Alert>
            )}
            {page.coverage === 'covered' ? null : (
                <Alert
                    tone="warning"
                    title={t(
                        page.coverage === 'not_covered'
                            ? 'booking_find.start.outside_title'
                            : 'booking_find.start.no_area_title',
                    )}
                >
                    <div className="flex flex-col items-start gap-3">
                        <p className="whitespace-pre-line">
                            {page.coverage === 'not_covered'
                                ? page.outsideText
                                : t('booking_find.start.no_area_body')}
                        </p>
                        {button(
                            page.profileUrl,
                            t('booking_find.start.to_profile'),
                        )}
                    </div>
                </Alert>
            )}
            {page.consentWaits === null ? null : (
                <Alert tone="warning" title={page.consentWaits} />
            )}
            {page.consentUrl === null ? null : (
                <Alert
                    tone="warning"
                    title={t('booking_find.start.terms_title')}
                >
                    <div className="flex flex-col items-start gap-3">
                        <p>{t('booking_find.start.terms_body')}</p>
                        {button(
                            page.consentUrl,
                            t('booking_find.start.to_terms'),
                        )}
                    </div>
                </Alert>
            )}
        </>
    );
}
