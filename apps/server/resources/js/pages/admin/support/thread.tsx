// One conversation for the office (plan-WP-15 decision 21): the name, the lines, the masked number with "show". There is no way from here
// into the health records. What is written here is read by a person outside.
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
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
import type { SupportThreadPage } from '@/types/support-pages';
import { ActButton, CallLink, ThreadState } from './parts';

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
    const isOpen = thread.state !== 'closed';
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
                    <div className="mt-3">
                        <ActButton
                            url={urls.seen}
                            label={t('support_office.seen')}
                            run={run}
                            onRefused={setErrors}
                            variant="primary"
                        />
                    </div>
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
                    {isOpen ? (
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
                    {isOpen ? (
                        <Answer url={urls.write} path={path} />
                    ) : (
                        <p className="text-body text-text-secondary">
                            {t('support_office.ended')}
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

function Answer({ url, path }: { url: string; path: string }) {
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

/** The whole number comes only when it is asked for, and stays on this page alone. */
function WholeNumber({ masked, url }: { masked: string | null; url: string }) {
    const { t } = useI18n();
    const [phone, setPhone] = useState<string | null>(null);
    const [state, setState] = useState<'idle' | 'busy' | 'failed'>('idle');

    if (masked === null) {
        return (
            <p className="text-body text-text-secondary">
                {t('support_office.no_phone')}
            </p>
        );
    }

    if (phone !== null) {
        return <CallLink phone={phone} />;
    }

    return (
        <div className="flex flex-col items-start gap-1">
            <p
                dir="ltr"
                className="text-body whitespace-nowrap text-text-primary"
            >
                {masked}
            </p>
            <Button
                variant="secondary"
                className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
                loading={state === 'busy'}
                onClick={() => {
                    setState('busy');
                    void requestJson<{ phone: string | null }>(
                        'POST',
                        url,
                    ).then((answer) => {
                        setPhone(answer.ok ? answer.data.phone : null);
                        setState(answer.ok ? 'idle' : 'failed');
                    });
                }}
            >
                {t('support_office.show_phone')}
            </Button>
            <p
                role={state === 'failed' ? 'alert' : undefined}
                className="text-small text-text-secondary"
            >
                {t(
                    state === 'failed'
                        ? 'support_office.show_phone_failed'
                        : 'support_office.show_phone_hint',
                )}
            </p>
        </div>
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
