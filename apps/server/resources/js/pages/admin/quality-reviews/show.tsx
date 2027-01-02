// One quality review (plan-WP-16 decision 38): the recording, with the name of the viewer across the picture, and the questions beside
// it. Saved once; the doctor then sees the points and the remark, not who gave them.
import { Link, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { RecordedCall } from '@/kit/call/two-films';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { FormWithReason } from '@/kit/duty/form-with-reason';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    QualityReviewPage,
    RecordingStepUp,
    ReviewAnswer,
} from '@/types/recording-pages';

const ANSWERS: ReviewAnswer[] = ['yes', 'partly', 'no'];

type Shared = {
    auth?: { user?: { name?: string | null } | null } | null;
    stepUp?: RecordingStepUp | null;
};

export default function QualityReview(page: QualityReviewPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { props } = usePage<Shared>();
    const { run, dialog } = useAdminRun();
    const [openedAt] = useState(() => new Date().toISOString());
    const [answers, setAnswers] = useState<Record<string, ReviewAnswer>>(
        page.answers ?? {},
    );
    const [remark, setRemark] = useState(page.remark ?? '');
    const [error, setError] = useState<string | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const [isFormOpen, setFormOpen] = useState(false);
    // The same object every time: the player asks again whenever it changes.
    const body = useMemo(
        () => ({
            case: 'quality_sample',
            case_id: page.reviewId,
            reason: t('recording_office.reviews.reason'),
        }),
        [page.reviewId, t],
    );

    const save = () => {
        if (page.urls.save === null || isBusy) {
            return;
        }
        if (page.questions.some((question) => !(question in answers))) {
            setError(t('recording_office.error.questions_missing'));

            return;
        }
        setError(null);
        setIsBusy(true);
        run(
            {
                method: 'post',
                url: page.urls.save,
                data: { answers, remark: remark.trim() || null },
            },
            {
                onError: (failed) =>
                    setError(
                        String(
                            Object.values(failed)[0] ??
                                t('recording_office.not_saved'),
                        ),
                    ),
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <AdminPage
            title={t('recording_office.reviews.one', { doctor: page.doctor })}
            description={
                page.startedAt === null ? undefined : (
                    <DateText value={page.startedAt} mode="datetime" />
                )
            }
            back={{
                href: page.urls.list,
                label: t('recording_office.reviews.title'),
            }}
            dialog={dialog}
        >
            {page.urls.open === null ||
            page.urls.close === null ||
            props.stepUp == null ? null : (
                <RecordedCall
                    play={page.urls.open}
                    close={page.urls.close}
                    copy="none"
                    stepUp={props.stepUp}
                    body={body}
                    viewer={`${props.auth?.user?.name ?? ''} ${format.dateTime(openedAt)}`}
                />
            )}
            {page.urls.aids === null ? null : (
                <Button
                    asChild
                    variant="secondary"
                    className="h-auto max-w-full self-start py-2 whitespace-normal"
                >
                    <Link href={page.urls.aids}>
                        {t('recording_office.reviews.aids')}
                    </Link>
                </Button>
            )}
            {page.form === null ? null : isFormOpen ? (
                <FormWithReason
                    {...page.form}
                    heading="h2"
                    name={t('recording_office.reviews.form_whose')}
                    onClose={() => setFormOpen(false)}
                />
            ) : (
                <Button
                    variant="secondary"
                    className="h-auto max-w-full self-start py-2 whitespace-normal"
                    onClick={() => setFormOpen(true)}
                >
                    {t('recording_office.reviews.form')}
                </Button>
            )}
            {page.points === null ? null : (
                <p className="text-body-strong text-text-primary">
                    {t('recording_office.reviews.of_100', {
                        points: page.points,
                    })}
                </p>
            )}
            <form
                noValidate
                className="flex min-w-0 flex-col gap-6"
                onSubmit={(event) => {
                    event.preventDefault();
                    save();
                }}
            >
                {error === null ? null : (
                    <Alert tone="danger" title={error} announce />
                )}
                {page.questions.map((question) => (
                    <RadioGroup
                        key={question}
                        label={question}
                        value={answers[question] ?? null}
                        onChange={(answer) =>
                            setAnswers((old) => ({
                                ...old,
                                [question]: answer,
                            }))
                        }
                        options={ANSWERS.map((answer) => ({
                            value: answer,
                            label: t(`recording_office.reviews.is.${answer}`),
                            disabled: page.isDone,
                        }))}
                    />
                ))}
                <FormField
                    label={t('recording_office.reviews.remark')}
                    hint={t('recording_office.reviews.remark_hint')}
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={4}
                            maxLength={2000}
                            readOnly={page.isDone}
                            value={remark}
                            onChange={(event) => setRemark(event.target.value)}
                        />
                    )}
                </FormField>
                {page.urls.save === null ? null : (
                    <Button
                        type="submit"
                        loading={isBusy}
                        className="self-start"
                    >
                        {t('recording_office.reviews.save')}
                    </Button>
                )}
            </form>
        </AdminPage>
    );
}
