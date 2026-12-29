// One conversation for the office (plan-WP-15 decision 21): the name, the lines, the masked number with "show". There is no way from here
// into the health records. What is written here is read by a person outside.
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { ChatLines } from '@/kit/support/lines';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import { ActButton, WholeNumber } from '@/kit/support/office-parts';
import type { SupportThreadPage } from '@/types/support-pages';
import { ThreadState } from './parts';

const MOST_LETTERS = 2000;

export default function SupportThread({
    thread,
    urls,
    listUrl,
}: SupportThreadPage) {
    const { t } = useI18n();
    const { url } = usePage();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [isClosing, setClosing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [path = ''] = url.split('?');
    const isEnded = thread.state === 'closed';
    const mayWork = !isEnded && !thread.isOwnSide;
    const title = thread.name ?? t('support_office.nameless');

    return (
        <AdminPage
            title={t('support_office.one')}
            activeKey="support"
            back={{ href: listUrl, label: t('support_office.back') }}
            dialog={dialog}
        >
            <OtherErrors errors={errors} fields={[]} />
            {thread.isUrgent ? (
                <Alert
                    tone="danger"
                    title={t('support_office.danger.title')}
                >
                    <p>{t('support_office.danger.body')}</p>
                    {thread.isOwnSide ? (
                        <p>{t('support_office.danger.own_side')}</p>
                    ) : null}
                    {/* Only the page where it stands may say that it was read. */}
                    {thread.urgentAt === null ? (
                        <p>
                            {t('support_office.danger.elsewhere')}{' '}
                            <Link
                                href={
                                    thread.urgentBefore === null
                                        ? path
                                        : `${path}?before=${thread.urgentBefore}`
                                }
                                className="inline-flex min-h-touch items-center text-label underline underline-offset-4"
                            >
                                {t('support_office.danger.show')}
                            </Link>
                        </p>
                    ) : (
                        <div className="mt-3">
                            <ActButton
                                url={urls.seen}
                                data={{ urgent_at: thread.urgentAt }}
                                label={t('support_office.seen')}
                                run={run}
                                onRefused={setErrors}
                                variant="primary"
                            />
                        </div>
                    )}
                </Alert>
            ) : null}
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <AdminCard title={title} className="lg:order-2">
                    <div className="flex flex-wrap gap-2">
                        <ThreadState state={thread.state} />
                    </div>
                    <dl className="flex flex-col gap-3 text-body text-text-primary">
                        <Fact label={t('support_office.column.name')}>
                            {t(`support_office.who.${thread.who}`)}
                        </Fact>
                        <Fact label={t('support_office.began')}>
                            {format.dateTime(thread.createdAt)}
                        </Fact>
                        {thread.callAt === null ? null : (
                            <Fact label={t('support_office.call_at')}>
                                {format.dateTime(thread.callAt)}
                            </Fact>
                        )}
                        <Fact label={t('support_office.column.handled_by')}>
                            {thread.handledBy ?? t('support_office.nobody')}
                        </Fact>
                    </dl>
                    {thread.seenBy === null ? null : (
                        <p className="text-body text-text-secondary">
                            {t('support_office.seen_by', {
                                name: thread.seenBy,
                            })}
                        </p>
                    )}
                    <WholeNumber masked={thread.phone} url={urls.number} />
                    {mayWork ? (
                        <div className="flex flex-col items-start gap-2">
                            <ActButton
                                url={urls.take}
                                label={t('support_office.take')}
                                run={run}
                                onRefused={setErrors}
                            />
                            {thread.kind === 'call_back' ? (
                                <Link
                                    href={`${listUrl}/tasks`}
                                    className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                                >
                                    {t('support_office.to_tasks')}
                                </Link>
                            ) : (
                                <Button
                                    variant="secondary"
                                    className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
                                    onClick={() => setClosing(true)}
                                >
                                    {t('support_office.close')}
                                </Button>
                            )}
                        </div>
                    ) : null}
                </AdminCard>
                <AdminCard>
                    <ChatLines
                        lines={thread.lines}
                        label={t('support_office.lines')}
                        nameOf={(line) =>
                            line.isOurs
                                ? (line.by ?? t('support_office.who.staff'))
                                : title
                        }
                        isOwn={(line) => line.isOurs}
                        older={
                            thread.before === null
                                ? null
                                : {
                                      href: `${path}?before=${thread.before}`,
                                      label: t('support_office.older'),
                                  }
                        }
                        newest={
                            url.includes('before=')
                                ? {
                                      href: path,
                                      label: t('support_office.newest'),
                                  }
                                : null
                        }
                    />
                    {mayWork ? (
                        <Answer
                            url={urls.write}
                            path={path}
                            urgentAt={thread.urgentAt}
                        />
                    ) : (
                        <p className="text-body text-text-secondary">
                            {t(
                                isEnded
                                    ? 'support_office.ended'
                                    : 'support_office.colleague_does',
                            )}
                        </p>
                    )}
                </AdminCard>
            </div>
            <ConfirmDialog
                open={isClosing}
                onOpenChange={setClosing}
                title={t('support_office.close.title')}
                description={t('support_office.close.body')}
                confirmLabel={t('support_office.close')}
                busy={busy}
                onConfirm={() => {
                    setBusy(true);
                    setErrors({});
                    run(
                        { method: 'post', url: urls.close, data: {} },
                        {
                            onSuccess: () => setClosing(false),
                            onError: (found) => {
                                setClosing(false);
                                setErrors(found as Record<string, string>);
                            },
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            />
        </AdminPage>
    );
}

function Answer({
    url,
    path,
    urgentAt,
}: {
    url: string;
    path: string;
    /** The danger word this page shows: with the answer it counts as read, a newer one does not. */
    urgentAt: string | null;
}) {
    const { t } = useI18n();
    const [body, setBody] = useState('');
    const [isMissing, setMissing] = useState(false);
    const { send, busy, errors } = useKeyedSend();

    return (
        <form
            noValidate
            className="flex flex-col gap-3 border-t border-border-default pt-4"
            onSubmit={(event) => {
                event.preventDefault();
                const typed = body.trim();
                setMissing(typed === '');

                if (typed !== '') {
                    send({
                        url,
                        data: { body: typed, urgent_at: urgentAt },
                        doneAt: path,
                        onDone: () => setBody(''),
                    });
                }
            }}
        >
            <OtherErrors errors={errors} fields={['body']} />
            <LimitLine sending={busy} />
            <FormField
                label={t('support_office.answer')}
                hint={t('support_office.answer_hint')}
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
            <Button type="submit" loading={busy} className="self-start">
                {t('support_office.send')}
            </Button>
        </form>
    );
}

function Fact({ label, children }: { label: string; children: string }) {
    return (
        <div className="flex flex-col">
            <dt className="text-caption-regular text-text-secondary">
                {label}
            </dt>
            <dd className="break-words">{children}</dd>
        </div>
    );
}
