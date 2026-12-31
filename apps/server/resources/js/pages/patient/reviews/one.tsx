// PA-66: how one consult was (plan-WP-15 decisions 35 and 39). Stars and, for whoever likes, words; afterwards what became of them. With few
// stars the way to a complaint stands beside it, because nobody answers a review.
import { Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { sendAction } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Stars } from '@/kit/reviews/stars';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import type {
    OwnReview as OwnReviewFacts,
    OwnReviewPage,
    OwnReviewState,
} from '@/types/review-pages';

const CARD =
    'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-4';
const STARS = ['5', '4', '3', '2', '1'] as const;
const UNHAPPY = 2;
const TONES: Record<OwnReviewState, 'success' | 'neutral' | 'info'> = {
    waiting: 'info',
    published: 'success',
    stars_only: 'neutral',
    not_shown: 'neutral',
    taken_back: 'neutral',
};

export default function OwnReview(page: OwnReviewPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { consult } = page;
    const title = t('reviews.title');
    const doctor = consult.doctor ?? t('reviews.doctor_gone');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="bookings"
            actingFor={null}
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
                <p className="text-body-strong break-words text-text-primary">
                    {consult.heldAt === null
                        ? doctor
                        : t('reviews.about', {
                              doctor,
                              date: format.date(consult.heldAt),
                          })}
                </p>
                {consult.review === null ? null : (
                    <Given review={consult.review} page={page} />
                )}
                {consult.why === null ? null : (
                    <Alert
                        tone="info"
                        title={t(`reviews.why.${consult.why}`)}
                    />
                )}
                {consult.canGive ? <Give page={page} /> : null}
            </div>
        </AuthWorkArea>
    );
}

function Give({ page }: { page: OwnReviewPage }) {
    const { t } = useI18n();
    const format = useFormat();
    const { url } = usePage();
    const [path = ''] = url.split('?');
    const [stars, setStars] = useState<(typeof STARS)[number] | null>(null);
    const [words, setWords] = useState('');
    const [isMissing, setMissing] = useState(false);
    const { send, busy, errors } = useKeyedSend();

    return (
        <form
            noValidate
            className={CARD}
            onSubmit={(event) => {
                event.preventDefault();
                setMissing(stars === null);

                if (stars !== null) {
                    send({
                        url: page.reviewUrl,
                        data: { stars, words: words.trim() || null },
                        doneAt: path,
                        onDone: () => undefined,
                    });
                }
            }}
        >
            <OtherErrors errors={errors} fields={['stars', 'words']} />
            <LimitLine sending={busy} />
            <RadioGroup
                label={t('reviews.stars')}
                required
                disabled={busy}
                value={stars}
                error={isMissing ? t('forms.required') : errors.stars}
                options={STARS.map((value) => ({
                    value,
                    label: (
                        <span className="flex flex-wrap items-center gap-x-3">
                            <Stars count={Number(value)} />
                            {t(`reviews.star.${value}`)}
                        </span>
                    ),
                }))}
                onChange={(next) => {
                    setStars(next);
                    setMissing(false);
                }}
            />
            {stars !== null && Number(stars) <= UNHAPPY ? (
                <Unhappy url={page.complaintUrl} />
            ) : null}
            <FormField
                label={t('reviews.words')}
                hint={t('reviews.words_hint')}
                error={errors.words}
            >
                {(control) => (
                    <Textarea
                        {...control}
                        value={words}
                        maxLength={page.mostLetters}
                        disabled={busy}
                        onChange={(event) => setWords(event.target.value)}
                    />
                )}
            </FormField>
            <p className="text-body text-text-secondary">{t('reviews.how')}</p>
            {page.consult.until === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('reviews.until', {
                        date: format.date(page.consult.until),
                    })}
                </p>
            )}
            <Button
                type="submit"
                loading={busy}
                className={`${wrapButton} self-start`}
            >
                {t('reviews.send')}
            </Button>
        </form>
    );
}

function Given({
    review,
    page,
}: {
    review: OwnReviewFacts;
    page: OwnReviewPage;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { state, reason } = review;

    return (
        <section aria-labelledby="review" className={CARD}>
            <div className="flex flex-wrap items-center gap-3">
                <h2 id="review" className="text-h2 text-text-primary">
                    {t(review.isOwn ? 'reviews.yours' : 'reviews.theirs')}
                </h2>
                <Badge tone={TONES[state]}>{t(`reviews.state.${state}`)}</Badge>
            </div>
            {review.isOwn ? null : (
                <p className="text-body text-text-secondary">
                    {t('reviews.theirs_hint')}
                </p>
            )}
            <p className="flex flex-wrap items-center gap-x-3 text-body text-text-primary">
                <Stars count={review.stars} />
                {t(`reviews.star.${review.stars}`)}
            </p>
            {review.words === null ? null : (
                <p className="text-body break-words whitespace-pre-line text-text-primary">
                    {review.words}
                </p>
            )}
            <p className="text-body text-text-secondary">
                {t(`reviews.state_hint.${state}`, {
                    reason:
                        reason === null ? '' : t(`reviews.reason.${reason}`),
                })}
            </p>
            <p className="text-small text-text-secondary">
                {t('reviews.given', { date: format.date(review.givenAt) })}
            </p>
            {review.offersComplaint ? (
                <Unhappy url={page.complaintUrl} />
            ) : null}
            {review.isOwn && state !== 'taken_back' ? (
                <TakeBack url={page.reviewUrl} />
            ) : null}
        </section>
    );
}

function Unhappy({ url }: { url: string }) {
    const { t } = useI18n();

    return (
        <Alert tone="info" title={t('reviews.unhappy.title')}>
            <div className="flex flex-col items-start gap-3">
                <p>{t('reviews.unhappy.body')}</p>
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={url}>{t('reviews.unhappy.open')}</Link>
                </Button>
            </div>
        </Alert>
    );
}

function TakeBack({ url }: { url: string }) {
    const { t } = useI18n();
    const [isOpen, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);

    return (
        <>
            <Button
                variant="secondary"
                className={`${wrapButton} self-start`}
                onClick={() => setOpen(true)}
            >
                {t('reviews.take_back')}
            </Button>
            <ConfirmDialog
                open={isOpen}
                onOpenChange={setOpen}
                tone="danger"
                title={t('reviews.take_back.title')}
                description={t('reviews.take_back.body')}
                confirmLabel={t('reviews.take_back.yes')}
                busy={busy}
                onConfirm={() => {
                    setBusy(true);
                    sendAction(
                        { method: 'delete', url },
                        {
                            onFinish: () => {
                                setBusy(false);
                                setOpen(false);
                            },
                        },
                    );
                }}
            />
        </>
    );
}
