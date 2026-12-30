// What stands on the page of a recording for the patient's side and for the doctor: when, how whole it is, until when, the films, and
// after the time the question to the office (plan-WP-16 decisions 30 to 36).
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    RecordingPage as Page,
    RequestStatus,
} from '@/types/recording-pages';
import { RecordedCall } from './two-films';

const REASON = { min: 10, max: 500 };

/** After one of these the same person may ask again. */
const IS_ANSWERED: RequestStatus[] = ['rejected', 'closed'];

export function RecordingPage({ page }: { page: Page }) {
    const { t } = useI18n();
    const minutes = Math.ceil(page.gapSeconds / 60);

    return (
        <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
            <header className="flex min-w-0 flex-col gap-2">
                <h1 className="text-h1 text-text-primary">
                    {t('recording.title')}
                </h1>
                {page.startedAt === null ? null : (
                    <p className="text-body text-text-secondary">
                        <DateText value={page.startedAt} mode="datetime" />
                    </p>
                )}
                {page.watchUntil !== null && page.urls.play !== null ? (
                    <p className="text-body text-text-secondary">
                        {t('recording.until')}{' '}
                        <DateText value={page.watchUntil} mode="datetime" />
                    </p>
                ) : null}
            </header>
            {page.isWhole ? null : (
                <Alert
                    tone="info"
                    title={
                        minutes > 0
                            ? t('recording.gap', { minutes })
                            : t('recording.not_whole')
                    }
                />
            )}
            {page.hasPicture ? null : (
                <p className="text-body text-text-secondary">
                    {t('recording.sound_only')}
                </p>
            )}
            {page.urls.play === null ? null : (
                <RecordedCall
                    play={page.urls.play}
                    close={page.urls.close}
                    copy={page.copy}
                    stepUp={page.stepUp}
                />
            )}
            {page.urls.request === null ? null : (
                <AskTheOffice url={page.urls.request} last={page.request} />
            )}
        </div>
    );
}

function AskTheOffice({ url, last }: { url: string; last: Page['request'] }) {
    const { t } = useI18n();
    const [request, setRequest] = useState(last);
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string>();
    const [isBusy, setIsBusy] = useState(false);
    const mayAsk = request === null || IS_ANSWERED.includes(request.status);

    const send = async () => {
        if (isBusy) {
            return;
        }
        if (reason.trim().length < REASON.min) {
            setError(t('recording.ask.short', { min: REASON.min }));

            return;
        }
        setIsBusy(true);
        setError(undefined);
        const answer = await requestJson<NonNullable<Page['request']>>(url, {
            body: { reason: reason.trim() },
        });
        setIsBusy(false);

        if (answer.ok) {
            setRequest(answer.data);
            setReason('');

            return;
        }
        setError(
            Object.values(answer.errors)[0] ??
                answer.message ??
                t('recording.ask.not_sent'),
        );
    };

    return (
        <section
            aria-label={t('recording.ask.title')}
            className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <h2 className="text-h3 text-text-primary">
                {t('recording.ask.title')}
            </h2>
            <p className="text-body text-text-secondary">
                {t('recording.over')}
            </p>
            {request === null ? null : (
                <p role="status" className="text-body text-text-primary">
                    {t(`recording.ask.is.${request.status}`)}{' '}
                    <DateText value={request.askedAt} mode="date" />
                </p>
            )}
            {mayAsk ? (
                <form
                    noValidate
                    className="flex min-w-0 flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void send();
                    }}
                >
                    <FormField
                        label={t('recording.ask.reason')}
                        hint={t('recording.ask.hint')}
                        error={error}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={REASON.max}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        type="submit"
                        loading={isBusy}
                        className="self-start"
                    >
                        {t('recording.ask.send')}
                    </Button>
                </form>
            ) : null}
        </section>
    );
}
