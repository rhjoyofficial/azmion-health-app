// One patient of the doctor, with what they wrote and said before the consult (plan-WP-12 decisions 6,
// 24 and 27). HEALTH DATA: nothing of it goes into the title, an address or a notice. The recording is
// fetched only when the doctor presses play, because every play is written down; it is not offered as a file.
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    ConsoleBookingPage,
    IntakeAnswer,
    IntakeQuestion,
    VoiceNote,
} from '@/types/booking-pages';
import { useVisitWords } from './parts';

export default function ConsoleBooking({
    booking,
    questions,
    answers,
    voice,
    listUrl,
}: ConsoleBookingPage) {
    const { t } = useI18n();
    const format = useFormat();
    const words = useVisitWords();
    const canStillWrite = booking.status === 'confirmed';

    return (
        <AuthWorkArea
            surface="console"
            title={t('booking_office.own.one')}
            activeKey="bookings"
        >
            <Head title={t('booking_office.own.one')} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                <Link
                    href={listUrl}
                    className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                >
                    <ArrowLeft aria-hidden className="size-4" />
                    {t('booking_office.own.back')}
                </Link>
                <AdminCard>
                    <div className="flex flex-col gap-1">
                        <h2 className="text-h2 wrap-anywhere text-text-primary">
                            {words.name(booking)}
                        </h2>
                        <p className="text-body-strong text-text-primary">
                            {words.person(booking)}
                        </p>
                        <p className="text-body text-text-primary">
                            {format.date(booking.startsAt)},{' '}
                            {words.time(booking)}
                        </p>
                        <p className="text-body text-text-secondary">
                            {words.kind(booking)}
                        </p>
                    </div>
                    <Badge tone="neutral" className="self-start">
                        {t(`booking.status.${booking.status}`)}
                    </Badge>
                </AdminCard>
                <AdminCard title={t('booking_office.own.form')}>
                    {questions.length === 0 ? (
                        <p className="text-body text-text-secondary">
                            {t(
                                canStillWrite
                                    ? 'booking_office.own.form_empty'
                                    : 'booking_office.own.form_none',
                            )}
                        </p>
                    ) : (
                        <Answers questions={questions} answers={answers} />
                    )}
                </AdminCard>
                <AdminCard title={t('booking_office.own.voice')}>
                    {voice === null ? (
                        <p className="text-body text-text-secondary">
                            {t('booking_office.own.voice_empty')}
                        </p>
                    ) : (
                        <Recording key={voice.url} voice={voice} />
                    )}
                </AdminCard>
            </div>
        </AuthWorkArea>
    );
}

function Answers({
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

function Recording({ voice }: { voice: VoiceNote }) {
    const { t, digits } = useI18n();
    const format = useFormat();
    const [failed, setFailed] = useState(false);
    const [loading, setLoading] = useState(false);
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
            {failed ? (
                <Alert
                    tone="danger"
                    title={t('booking_office.own.voice_failed')}
                    announce
                >
                    <Button
                        variant="secondary"
                        loading={loading}
                        onClick={() =>
                            router.reload({
                                only: ['voice'],
                                onStart: () => setLoading(true),
                                onFinish: () => setLoading(false),
                            })
                        }
                    >
                        {t('booking_office.own.voice_again')}
                    </Button>
                </Alert>
            ) : (
                // A voice note has no captions: nobody writes down what a patient said.
                // oxlint-disable-next-line jsx-a11y/media-has-caption
                <audio
                    controls
                    preload="none"
                    controlsList="nodownload"
                    src={voice.url}
                    aria-label={t('booking_office.own.voice_play')}
                    className="w-full"
                    onError={() => setFailed(true)}
                />
            )}
        </div>
    );
}
