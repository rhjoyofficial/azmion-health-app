// The nightly check with the bank (plan-WP-13 decision 42). A word says how it stands, the colour only
// repeats it, and "in order" is said only when every question was asked.
import { useId } from 'react';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { NightCheck } from '@/types/payment-pages';
import { Fact } from './parts';

const TONES = {
    red: 'danger',
    never: 'neutral',
    unfinished: 'warning',
    in_order: 'success',
} as const;

function stateOf(night: NightCheck): keyof typeof TONES {
    if (night.isRed || night.bankShut !== null) {
        return 'red';
    }

    if (night.lastNight === null) {
        return 'never';
    }

    return night.endedAt === null || night.notAsked > 0
        ? 'unfinished'
        : 'in_order';
}

export function Night({ night }: { night: NightCheck }) {
    const { t } = useI18n();
    const format = useFormat();
    const title = useId();
    const state = stateOf(night);
    const { lastNight, endedAt, tookSeconds, notAsked, bankShut } = night;

    return (
        <section
            aria-labelledby={title}
            className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <div className="flex flex-wrap items-center gap-3">
                <h2 id={title} className="text-h3 text-text-primary">
                    {t('money_office.night.title')}
                </h2>
                <Badge tone={TONES[state]}>
                    {t(`money_office.night.${state}`)}
                </Badge>
            </div>
            {bankShut === null ? null : (
                <Alert tone="danger" title={t('money_office.night.shut')}>
                    {bankShut}
                </Alert>
            )}
            {lastNight === null ? null : (
                <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Fact label={t('money_office.night.of')}>
                        {format.date(lastNight)}
                    </Fact>
                    <Fact label={t('money_office.night.ended')}>
                        {endedAt === null
                            ? t('money_office.night.no_end')
                            : format.dateTime(endedAt)}
                    </Fact>
                    {tookSeconds === null ? null : (
                        <Fact label={t('money_office.night.took')}>
                            {tookSeconds < 60
                                ? t('money_office.night.seconds', {
                                      n: format.number(tookSeconds),
                                  })
                                : t('money_office.night.minutes', {
                                      n: format.number(
                                          Math.round(tookSeconds / 60),
                                      ),
                                  })}
                        </Fact>
                    )}
                    {notAsked === 0 ? null : (
                        <Fact label={t('money_office.night.not_asked')}>
                            {format.number(notAsked)}
                        </Fact>
                    )}
                </dl>
            )}
            {night.isLimitReached ? (
                <p className="text-body text-text-primary">
                    {t('money_office.night.limit')}
                </p>
            ) : null}
        </section>
    );
}
