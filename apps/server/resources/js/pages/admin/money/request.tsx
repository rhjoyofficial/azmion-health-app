// One request of a patient for money back, opened (plan-WP-13 decision 26). What the patient wrote
// may speak of an illness: it stands here, in front of one reader, and in no list.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { RefundRequestOpen } from '@/types/payment-pages';
import { DecisionDialog } from './parts';
import type { Decide } from './parts';

export function OpenRequest({
    request,
    decide,
    isOnPayment = false,
}: {
    request: RefundRequestOpen;
    decide: Decide;
    /** The page of its payment: the form of a refund stands there already. */
    isOnPayment?: boolean;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [answering, setAnswering] = useState(false);
    const { answerUrl, paymentUrl } = request;

    return (
        <AdminCard title={t('money_office.request.title')}>
            <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                {request.reason}
            </p>
            <p className="text-body text-text-secondary">
                {t('money_office.requests.asked', {
                    at: format.dateTime(request.askedAt),
                })}
                {'. '}
                {t('money_office.requests.paid', {
                    taka: format.money(request.paidTaka),
                })}
                {request.byOffice
                    ? `. ${t('money_office.requests.by_office')}`
                    : ''}
            </p>
            {answerUrl === null ? (
                <p className="text-body text-text-primary">
                    {t('money_office.why_not.own_side')}
                </p>
            ) : (
                <>
                    {isOnPayment ? null : (
                        <p className="text-body text-text-primary">
                            {t('money_office.request.give')}
                        </p>
                    )}
                    <div className="flex flex-wrap items-center gap-3">
                        {isOnPayment || paymentUrl === null ? null : (
                            <Button asChild className="max-sm:w-full">
                                <Link href={paymentUrl}>
                                    {t('money_office.refunds.payment')}
                                </Link>
                            </Button>
                        )}
                        <Button
                            variant="secondary"
                            className="max-sm:w-full"
                            onClick={() => {
                                decide.reset();
                                setAnswering(true);
                            }}
                        >
                            {t('money_office.request.answer')}
                        </Button>
                    </div>
                    <DecisionDialog
                        decide={decide}
                        open={answering}
                        onOpenChange={setAnswering}
                        title={t('money_office.request.answer_title')}
                        description={t('money_office.request.answer_body')}
                        confirmLabel={t('money_office.request.send')}
                        noteLabel={t('money_office.request.answer_label')}
                        onConfirm={(note) =>
                            decide.send(answerUrl, { note: note ?? '' }, () =>
                                setAnswering(false),
                            )
                        }
                    />
                </>
            )}
        </AdminCard>
    );
}
