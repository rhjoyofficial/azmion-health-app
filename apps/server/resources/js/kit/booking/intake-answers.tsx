// What a patient wrote and said before the consult, as their doctor reads it (plan-WP-12 decisions 6, 24 and 27): on the page of the
// booking and in the workspace of the consult.
import { useState } from 'react';
import { FileCheckNote } from '@/kit/feedback/file-check-note';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { VoicePlayer } from '@/kit/media/voice-player';
import type {
    IntakeAnswer,
    IntakeQuestion,
    VoiceNote,
} from '@/types/booking-pages';

export function Answers({
    questions,
    answers,
}: {
    questions: IntakeQuestion[];
    answers: IntakeAnswer[];
}) {
    const { t, locale } = useI18n();
    const isBangla = locale === 'bn';
    const given = new Map(answers.map((one) => [one.question, one.answer]));
    const answerOf = (question: IntakeQuestion): string => {
        const answer = given.get(question.id) ?? '';
        const option = question.options.find((one) => one.id === answer);

        if (option !== undefined) {
            return isBangla ? option.labelBn : option.labelEn;
        }

        return answer === '' ? t('booking_office.own.not_answered') : answer;
    };

    return (
        <dl className="flex flex-col gap-4">
            {questions.map((question) => (
                <div key={question.id} className="flex flex-col gap-1">
                    <dt className="text-label text-text-secondary">
                        {isBangla ? question.labelBn : question.labelEn}
                    </dt>
                    <dd className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                        {answerOf(question)}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

export function Recording({
    voice,
    renew,
}: {
    voice: VoiceNote;
    /** A fresh address of the same recording; null when it is no longer theirs. */
    renew: () => Promise<string | null>;
}) {
    const { t, digits } = useI18n();
    const format = useFormat();
    // Not every page that shows a recording can change its own props: the address that came after the scan is kept here.
    const [found, setFound] = useState<string | null>(null);
    const url = voice.url ?? found;
    const length = applyDigits(
        `${Math.floor(voice.seconds / 60)}:${String(voice.seconds % 60).padStart(2, '0')}`,
        digits,
    );

    return (
        <div className="flex flex-col gap-3">
            <p className="text-body text-text-primary">
                {t('booking_office.own.voice_length', {
                    length,
                    at: format.dateTime(voice.recordedAt),
                })}
            </p>
            {url === null ? (
                <FileCheckNote
                    reader
                    recording
                    check={voice.check ?? 'waiting'}
                    onAgain={async () => setFound(await renew())}
                />
            ) : (
                <VoicePlayer
                    url={url}
                    recordedAt={voice.recordedAt}
                    label={t('booking_office.own.voice_play')}
                    renew={renew}
                />
            )}
        </div>
    );
}
