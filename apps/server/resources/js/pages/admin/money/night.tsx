// Our payments compared with the bank, every night (plan-WP-13 decision 42). "Nothing to do here" never
// stands beside something red, and red is said in words first.
import { useId } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { NightCheck } from '@/types/payment-pages';

export function Night({ night }: { night: NightCheck }) {
    const { t } = useI18n();
    const title = useId();
    const lines = useLines(night);
    const alarms = [
        night.bankShut,
        night.isRed ? t('money_office.night.red') : null,
    ].filter((words) => words !== null);

    return (
        <section
            aria-labelledby={title}
            className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <h2 id={title} className="text-h3 text-text-primary">
                {t('money_office.night.title')}
            </h2>
            {alarms.map((words) => (
                <Alert key={words} tone="danger" title={words} />
            ))}
            {lines.map((words) => (
                <p key={words} className="text-body text-text-primary">
                    {words}
                </p>
            ))}
        </section>
    );
}

function useLines(night: NightCheck): string[] {
    const { t } = useI18n();
    const format = useFormat();
    const { lastNight, endedAt, tookSeconds, notAsked } = night;
    const isCalm = !night.isRed && night.bankShut === null;
    const lines: string[] = [];

    if (lastNight === null) {
        // Red already says that it did not get done.
        return night.isRed ? [] : [t('money_office.night.never')];
    }

    if (isCalm) {
        lines.push(
            endedAt === null
                ? t('money_office.night.running')
                : t('money_office.night.done', {
                      night: format.date(lastNight),
                  }),
        );
    }

    if (notAsked > 0) {
        const left = night.isLimitReached
            ? 'limit'
            : isCalm
              ? 'left'
              : 'red_left';

        lines.push(
            t(`money_office.night.${left}`, { count: format.number(notAsked) }),
        );
    }

    if (tookSeconds !== null) {
        lines.push(
            tookSeconds < 60
                ? t('money_office.night.took_short')
                : t('money_office.night.took', {
                      minutes: format.number(Math.round(tookSeconds / 60)),
                  }),
        );
    }

    return lines;
}
