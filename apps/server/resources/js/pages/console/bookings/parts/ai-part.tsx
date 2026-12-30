// What the AI made of the form and the recording (plan-WP-20 decision 12). It stands above them and never in
// their place: every line names its source, and without the AI the page is the same page. HEALTH DATA.
import { router } from '@inertiajs/react';
import { AiMark } from '@/kit/ai/ai-mark';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    IntakeQuestion,
    VisitAi,
    VisitAiLine,
    VisitAiSource,
} from '@/types/booking-pages';

const SURE: Record<VisitAiLine['sure'], BadgeTone> = {
    high: 'neutral',
    medium: 'neutral',
    low: 'warning',
};

export function AiPart({
    ai,
    questions,
}: {
    ai: VisitAi;
    questions: IntakeQuestion[];
}) {
    const { t } = useI18n();
    const isWaiting =
        ai.state === 'making' || (ai.changed && ai.lines.length > 0);
    const hasLines = ai.lines.length > 0 || ai.voice.length > 0;

    return (
        <AdminCard title={t('ai.brief.title')}>
            {hasLines ? (
                <>
                    <AiMark isPractice={ai.practice} />
                    <p className="text-body text-text-secondary">
                        {t('ai.brief.help')}
                    </p>
                </>
            ) : null}
            <State ai={ai} />
            <Lines lines={ai.lines} questions={questions} />
            {ai.voice.length > 0 ? (
                <div className="flex flex-col gap-3">
                    <h3 className="text-h3 text-text-primary">
                        {t('ai.voice.title')}
                    </h3>
                    <Lines lines={ai.voice} questions={questions} />
                </div>
            ) : null}
            {isWaiting ? (
                <Button
                    variant="secondary"
                    className="self-start"
                    onClick={() => router.reload({ only: ['ai'] })}
                >
                    {t('ai.brief.look_again')}
                </Button>
            ) : null}
        </AdminCard>
    );
}

/** The one sentence that says how it stands. */
function State({ ai }: { ai: VisitAi }) {
    const { t } = useI18n();
    const format = useFormat();
    const words = {
        ready: ai.changed
            ? t('ai.brief.changed')
            : ai.lines.length === 0
              ? t('ai.brief.empty')
              : null,
        making: t('ai.brief.making'),
        later:
            ai.minutesBefore === null
                ? t('ai.brief.later_plain')
                : t('ai.brief.later', {
                      minutes: format.number(ai.minutesBefore),
                  }),
        off: t('ai.brief.off'),
        unavailable: t('ai.brief.unavailable'),
        nothing: t('ai.brief.nothing'),
    }[ai.state];

    return words === null ? null : (
        <p role="status" className="text-body text-text-primary">
            {words}
        </p>
    );
}

function Lines({
    lines,
    questions,
}: {
    lines: VisitAiLine[];
    questions: IntakeQuestion[];
}) {
    const { t, locale } = useI18n();
    const nameOf = (source: VisitAiSource): string => {
        if (source.type === 'voice_note') {
            return t('ai.source.recording');
        }

        const question = questions.find((one) => one.id === source.question);

        return question === undefined
            ? t('ai.source.form')
            : locale === 'bn'
              ? question.labelBn
              : question.labelEn;
    };

    return lines.length === 0 ? null : (
        <ul className="flex flex-col gap-4">
            {lines.map((line, place) => (
                <li
                    key={`${line.section}-${place}`}
                    className="flex flex-col gap-1"
                >
                    <span className="flex flex-wrap items-center gap-2 text-label text-text-secondary">
                        {t(`ai.section.${line.section}`)}
                        <Badge tone={SURE[line.sure]}>
                            {t(`ai.sure.${line.sure}`)}
                        </Badge>
                    </span>
                    <span className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                        {line.text}
                    </span>
                    <span className="text-caption wrap-anywhere text-text-secondary">
                        {line.sources.length === 0
                            ? t('ai.source.none')
                            : t('ai.source.from', {
                                  source: line.sources.map(nameOf).join(', '),
                              })}
                    </span>
                </li>
            ))}
        </ul>
    );
}
