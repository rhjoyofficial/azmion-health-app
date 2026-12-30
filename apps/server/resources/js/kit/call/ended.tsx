// The line broke and the time is held, or the call is over: one sentence each, for everybody who was in it (plan-WP-16 "Every end").
import { CheckCircle2, Clock, Lock, PhoneOff } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { formatClock } from '@/kit/booking/clock';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { CallState } from '@/types/calls-pages';
import { secondsBetween, useServerNow } from './clock';

/** "We hold your time": who is missing, and how long. */
export function Held({
    state,
    isDoctor,
}: {
    state: CallState;
    isDoctor: boolean;
}) {
    const { t, digits } = useI18n();
    const now = useServerNow(state.now);

    if (state.held === null) {
        return null;
    }
    const { lost, until } = state.held;
    const left = until === null ? null : secondsBetween(now, until);

    return (
        <div
            role="status"
            className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md bg-surface-warning-subtle px-4 py-3 text-text-warning"
        >
            <Icon icon={Clock} />
            <p className="min-w-0 flex-1 text-body">
                {t(
                    isDoctor
                        ? `call.held.doctor.${lost ?? 'both'}`
                        : `call.held.side.${lost ?? 'both'}`,
                )}
            </p>
            {left === null ? null : (
                <p className="text-body">
                    {t('call.held.for')}{' '}
                    <strong
                        role="timer"
                        className="text-body-strong tabular-nums"
                    >
                        {formatClock(left, digits)}
                    </strong>
                </p>
            )}
        </div>
    );
}

/** `prescription`: the way on for the doctor. Nobody else has one. */
export function Ended({
    state,
    prescription = null,
}: {
    state: CallState;
    prescription?: string | null;
}) {
    const { t } = useI18n();
    const isCancelled = state.status === 'cancelled';
    const kind = isCancelled ? 'cancelled' : 'over';

    return (
        <section className="flex min-w-0 flex-col items-center gap-3 rounded-lg border border-border-default bg-surface-card p-8 text-center">
            <Icon
                icon={isCancelled ? PhoneOff : CheckCircle2}
                className={
                    isCancelled ? 'text-text-warning' : 'text-text-success'
                }
            />
            <h2 className="text-h2 text-text-primary">
                {t(`call.end.${kind}.title`)}
            </h2>
            <p className="max-w-prose text-body text-text-secondary">
                {t(`call.end.${kind}.text`)}
            </p>
            {prescription === null || isCancelled ? null : (
                <Button asChild>
                    {/* A load of its own, never a visit: see CallHead. */}
                    <a href={prescription}>{t('call.end.over.write')}</a>
                </Button>
            )}
        </section>
    );
}

/** Instead of the whole page: this login has no right to the consult any more, so no name, line or paper of the patient stays. */
export function Shut({ back }: { back: string }) {
    const { t } = useI18n();

    return (
        <section
            role="status"
            className="mx-auto flex w-full max-w-3xl min-w-0 flex-col items-center gap-3 rounded-lg border border-border-default bg-surface-card p-8 text-center"
        >
            <Icon icon={Lock} className="text-text-secondary" />
            <h2 className="text-h2 text-text-primary">
                {t('call.shut.title')}
            </h2>
            <p className="max-w-prose text-body text-text-secondary">
                {t('call.shut.text')}
            </p>
            {/* A load of its own, never a visit: see CallHead. */}
            <a
                href={back}
                className="inline-flex min-h-touch items-center text-label text-text-link underline-offset-4 hover:underline"
            >
                {t('call.back')}
            </a>
        </section>
    );
}
