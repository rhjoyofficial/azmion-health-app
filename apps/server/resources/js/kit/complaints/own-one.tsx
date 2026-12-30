// One complaint for whoever wrote it, and for the person whom it names (PA-101, plan-WP-15 decisions 26 and 27): the state, the date of our
// answer, what was said, and "solved" or "not solved". Who of our people wrote is never here.
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { DateText } from '@/kit/display/text';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { NotEmergency } from '@/kit/support/not-emergency';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import type {
    OwnComplaintLine,
    OwnComplaintPage,
} from '@/types/complaint-pages';
import { OwnState } from './own-state';
import { BackLink } from './parts';

const MOST_LETTERS = 2000;
const CARD =
    'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-4';

export function OwnComplaint({ page }: { page: OwnComplaintPage }) {
    const { t } = useI18n();
    const format = useFormat();
    const { url } = usePage();
    const [path = ''] = url.split('?');
    const { complaint, urls } = page;

    return (
        <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
            <BackLink href={page.listUrl} label={t('complaints.back')} />
            {complaint.isDanger || complaint.canWrite ? (
                <NotEmergency {...page} isDanger={complaint.isDanger} />
            ) : null}
            <section aria-labelledby="complaint" className={CARD}>
                <div className="flex flex-wrap items-center gap-3">
                    <h2 id="complaint" className="text-h2 text-text-primary">
                        {t(`complaints.topic.${complaint.topic}`)}
                    </h2>
                    <OwnState state={complaint.state} />
                </div>
                {complaint.dueAt === null ? null : (
                    <p className="text-body text-text-primary">
                        {t('complaints.due', {
                            date: format.date(complaint.dueAt),
                        })}
                    </p>
                )}
                {complaint.words === null ? (
                    <p className="text-body text-text-secondary">
                        {t('complaints.others')}
                    </p>
                ) : (
                    <div className="flex flex-col gap-1">
                        <h3 className="text-body-strong text-text-primary">
                            {t('complaints.yours')}
                        </h3>
                        <p className="text-body break-words whitespace-pre-line text-text-primary">
                            {complaint.words}
                        </p>
                    </div>
                )}
                {complaint.readsAnswers ? null : (
                    <Alert tone="info" title={t('complaints.no_right')} />
                )}
            </section>
            {complaint.lines.length === 0 ? null : (
                <section aria-labelledby="history" className={CARD}>
                    <h2 id="history" className="text-h2 text-text-primary">
                        {t('complaints.history')}
                    </h2>
                    <ol className="flex flex-col gap-4">
                        {complaint.lines.map((line) => (
                            <Line key={line.id} line={line} />
                        ))}
                    </ol>
                </section>
            )}
            {complaint.canWrite ? (
                <section className={CARD}>
                    <Words
                        url={urls.write}
                        path={path}
                        label={t('complaints.add')}
                        button={t('complaints.add.send')}
                    />
                </section>
            ) : null}
            {complaint.canAccept ? <Solved page={page} path={path} /> : null}
            {/* After "solved", or after the quiet end, only this way is left. */}
            {!complaint.canAccept && complaint.reopenUntil !== null ? (
                <section className={CARD}>
                    <Words
                        url={urls.reopen}
                        path={path}
                        label={t('complaints.reopen.words')}
                        button={t('complaints.reopen.send')}
                    />
                </section>
            ) : null}
            {complaint.state === 'closed' &&
            complaint.readsAnswers &&
            complaint.reopenUntil === null ? (
                <p className="text-body text-text-secondary">
                    {t('complaints.reopen.late')}
                </p>
            ) : null}
        </div>
    );
}

function Line({ line }: { line: OwnComplaintLine }) {
    const { t } = useI18n();

    return (
        <li className="flex flex-col gap-1 border-t border-border-default pt-3">
            <p className="flex flex-wrap items-baseline gap-x-2 text-small text-text-secondary">
                <span className="text-body-strong text-text-primary">
                    {line.step === null
                        ? t(line.isOurs ? 'complaints.we' : 'complaints.you')
                        : t(`complaints.step.${line.step}`)}
                </span>
                <DateText value={line.at} mode="datetime" />
            </p>
            {line.body === null ? null : (
                <p className="text-body break-words whitespace-pre-line text-text-primary">
                    {line.body}
                </p>
            )}
        </li>
    );
}

function Solved({ page, path }: { page: OwnComplaintPage; path: string }) {
    const { t } = useI18n();
    const format = useFormat();
    const [isNo, setNo] = useState(false);
    const { send, busy, errors } = useKeyedSend();
    const { reopenUntil } = page.complaint;

    return (
        <section aria-labelledby="solved" className={CARD}>
            <h2 id="solved" className="text-h2 text-text-primary">
                {t('complaints.good.title')}
            </h2>
            <OtherErrors errors={errors} fields={[]} />
            <LimitLine sending={busy} />
            {reopenUntil === null ? null : (
                <p className="text-body text-text-primary">
                    {t('complaints.good.body', {
                        date: format.date(reopenUntil),
                    })}
                </p>
            )}
            <div className="flex flex-wrap gap-3">
                <Button
                    loading={busy}
                    className={wrapButton}
                    onClick={() =>
                        send({
                            url: page.urls.accept,
                            data: {},
                            doneAt: path,
                            onDone: () => undefined,
                        })
                    }
                >
                    {t('complaints.good.yes')}
                </Button>
                {reopenUntil === null ? null : (
                    <Button
                        variant="secondary"
                        aria-expanded={isNo}
                        className={wrapButton}
                        onClick={() => setNo(!isNo)}
                    >
                        {t('complaints.good.no')}
                    </Button>
                )}
            </div>
            {isNo && reopenUntil !== null ? (
                <Words
                    url={page.urls.reopen}
                    path={path}
                    label={t('complaints.reopen.words')}
                    button={t('complaints.reopen.send')}
                />
            ) : null}
        </section>
    );
}

function Words({
    url,
    path,
    label,
    button,
}: {
    url: string;
    path: string;
    label: string;
    button: string;
}) {
    const { t } = useI18n();
    const [body, setBody] = useState('');
    const [isMissing, setMissing] = useState(false);
    const { send, busy, errors } = useKeyedSend();

    return (
        <form
            noValidate
            className="flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                const typed = body.trim();
                setMissing(typed === '');

                if (typed !== '') {
                    send({
                        url,
                        data: { body: typed },
                        doneAt: path,
                        onDone: () => setBody(''),
                    });
                }
            }}
        >
            <OtherErrors errors={errors} fields={['body']} />
            <LimitLine sending={busy} />
            <FormField
                label={label}
                error={isMissing ? t('forms.required') : errors.body}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        value={body}
                        maxLength={MOST_LETTERS}
                        disabled={busy}
                        onChange={(event) => setBody(event.target.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                loading={busy}
                className={`${wrapButton} self-start`}
            >
                {button}
            </Button>
        </form>
    );
}
