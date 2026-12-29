// The three points of the doctor at the beginning of a call (plan-WP-16 decision 18). A tick is kept at once, with who and when.
import { useI18n } from '@/kit/i18n/i18n';
import { Checkbox } from '@/kit/forms/checkbox';
import type { CallForDoctor, CallPoint } from '@/types/calls-pages';

export function Checklist({
    points,
    isBusy,
    onTick,
}: {
    points: CallForDoctor['checklist'];
    isBusy: boolean;
    onTick: (key: CallPoint['key'], state: CallPoint['state']) => void;
}) {
    const { t } = useI18n();

    if (points.length === 0) {
        return null;
    }

    return (
        <section
            aria-label={t('call.checklist.title')}
            className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <h2 className="text-h3 text-text-primary">
                {t('call.checklist.title')}
            </h2>
            {points.map(({ key, state }) => (
                <Checkbox
                    key={key}
                    label={t(`call.checklist.${key}`)}
                    checked={state === 'done'}
                    disabled={isBusy || state === 'not_applicable'}
                    onCheckedChange={(isTicked) =>
                        onTick(key, isTicked === true ? 'done' : 'open')
                    }
                />
            ))}
        </section>
    );
}
