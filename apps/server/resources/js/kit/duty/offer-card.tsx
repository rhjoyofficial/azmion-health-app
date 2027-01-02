// The one open offer of a duty doctor (plan-WP-12 decisions 38 and 39): a big clock and two answers. The focus moves here when it
// comes, and a screen reader hears how many seconds are left. No name, no age and no sign: those come with the yes.
import { useEffect, useEffectEvent, useRef } from 'react';
import { Button } from '@/kit/actions/button';
import { useHeldSeconds } from '@/kit/booking/held-seconds';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { DutyOffer } from '@/types/queue-pages';

const SPOKEN_SECONDS = [5, 10, 20];

export function OfferCard({
    offer,
    serverNow,
    answering,
    onAnswer,
    onOver,
}: {
    offer: DutyOffer;
    serverNow: string;
    answering: 'accept' | 'decline' | null;
    onAnswer: (answer: 'accept' | 'decline', url: string) => void;
    onOver: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const heading = useRef<HTMLHeadingElement>(null);
    const left = useHeldSeconds(offer.expiresAt, serverNow);
    const isOver = left === 0;
    const spoken = SPOKEN_SECONDS.find((seconds) => left <= seconds);
    const over = useEffectEvent(onOver);

    useEffect(() => {
        heading.current?.focus();
    }, []);

    useEffect(() => {
        if (isOver) {
            over();
        }
    }, [isOver]);

    return (
        <section
            aria-labelledby="duty-offer"
            className="flex flex-col gap-5 rounded-lg border-2 border-border-strong bg-surface-card p-6 max-sm:p-4"
        >
            <div className="flex flex-col gap-1">
                <h2
                    id="duty-offer"
                    ref={heading}
                    tabIndex={-1}
                    className="text-h1 text-text-primary"
                >
                    {t('duty_desk.offer.title')}
                </h2>
                <p className="text-body text-text-primary">
                    {t(`duty_desk.offer.mode.${offer.mode}`)}
                </p>
                <p className="text-body text-text-secondary">
                    {t('duty_desk.offer.since', {
                        time: format.moment(offer.enteredAt),
                    })}
                </p>
            </div>
            {isOver ? (
                <p className="text-body-strong text-text-warning">
                    {t('duty_desk.offer.over')}
                </p>
            ) : (
                <p className="flex flex-wrap items-baseline gap-3 text-body text-text-secondary">
                    {t('duty_desk.offer.left')}
                    <strong
                        role="timer"
                        className="text-display text-text-primary tabular-nums"
                    >
                        {format.number(left)}
                    </strong>
                </p>
            )}
            <span role="status" className="sr-only">
                {isOver
                    ? t('duty_desk.offer.over')
                    : spoken === undefined
                      ? null
                      : t('duty_desk.offer.spoken', {
                            seconds: format.number(spoken),
                        })}
            </span>
            <div className="flex flex-wrap gap-3">
                <Button
                    className="h-auto min-h-touch py-2 whitespace-normal max-sm:w-full"
                    disabled={isOver || answering === 'decline'}
                    loading={answering === 'accept'}
                    onClick={() => onAnswer('accept', offer.acceptUrl)}
                >
                    {t('duty_desk.offer.accept')}
                </Button>
                <Button
                    variant="secondary"
                    className="h-auto min-h-touch py-2 whitespace-normal max-sm:w-full"
                    disabled={isOver || answering === 'accept'}
                    loading={answering === 'decline'}
                    onClick={() => onAnswer('decline', offer.declineUrl)}
                >
                    {t('duty_desk.offer.decline')}
                </Button>
            </div>
            <p className="text-caption-regular text-text-secondary">
                {t('duty_desk.offer.hint')}
            </p>
        </section>
    );
}
