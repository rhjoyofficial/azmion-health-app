// The talk about a doctor's fee, the same steps for both sides (plan-WP-11 decision 30): the newest
// talk first, its steps oldest first. The reader's own side is "you" for the doctor and "the office"
// for staff. The server sends no name of a staff member and no reason typed for the audit log.
import type { ReactNode } from 'react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { FeeOfferStep, FeeOfferThread } from '@/types/doctors-pages';
import { useFeeWords } from './fee-words';

const TONES: Record<FeeOfferStep['status'], BadgeTone> = {
    open: 'warning',
    accepted: 'success',
    countered: 'neutral',
    declined: 'danger',
    withdrawn: 'neutral',
};

/** The words CloseOpenOffer writes when an application is rejected: fixed, so the page translates them. */
const REJECTED = 'application rejected';

export function OfferThreads({
    threads,
    reader,
    children,
}: {
    threads: FeeOfferThread[];
    reader: 'doctor' | 'admin';
    /** The buttons for the open offer: they stand below its own talk, not below fifty old ones. */
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { nameOf, modeOf } = useFeeWords();

    if (threads.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('fees.offers.none')}
            </p>
        );
    }

    return (
        <ul className="flex flex-col gap-6">
            {threads.map((thread) => {
                const about = t('fees.offers.about', {
                    speciality: nameOf(thread.speciality),
                    mode: modeOf(thread.mode),
                });

                return (
                    <li key={thread.id} className="flex flex-col gap-3">
                        <h3 className="text-body-strong text-text-primary">
                            {about}
                        </h3>
                        <Timeline label={about}>
                            {thread.steps.map((step, index) => (
                                <TimelineItem
                                    key={step.id}
                                    state={
                                        step.status === 'open'
                                            ? 'current'
                                            : 'done'
                                    }
                                    last={index === thread.steps.length - 1}
                                    title={t(
                                        `fees.offers.by.${reader}.${step.madeBy}`,
                                        { amount: format.money(step.feeTaka) },
                                    )}
                                    meta={format.dateTime(step.madeAt)}
                                >
                                    <div className="mt-1 flex flex-col items-start gap-1 text-body text-text-secondary">
                                        {step.appliesFrom ? (
                                            <p>
                                                {t('fees.offers.from', {
                                                    date: format.date(
                                                        step.appliesFrom,
                                                    ),
                                                })}
                                            </p>
                                        ) : null}
                                        {step.note ? (
                                            <p className="break-words whitespace-pre-line">
                                                {t('fees.offers.note', {
                                                    text: step.note,
                                                })}
                                            </p>
                                        ) : null}
                                        <Badge tone={TONES[step.status]}>
                                            {t(
                                                `fees.offers.status.${step.status}`,
                                            )}
                                        </Badge>
                                        {step.answerReason ? (
                                            <p className="break-words whitespace-pre-line">
                                                {step.answerReason === REJECTED
                                                    ? t('fees.offers.rejected')
                                                    : t('fees.offers.reason', {
                                                          text: step.answerReason,
                                                      })}
                                            </p>
                                        ) : null}
                                        {step.feeWithdrawnAt ? (
                                            <p>
                                                {t('fees.offers.fee_gone', {
                                                    date: format.date(
                                                        step.feeWithdrawnAt,
                                                    ),
                                                })}
                                            </p>
                                        ) : null}
                                    </div>
                                </TimelineItem>
                            ))}
                        </Timeline>
                        {thread.steps.some((step) => step.status === 'open')
                            ? children
                            : null}
                    </li>
                );
            })}
        </ul>
    );
}
