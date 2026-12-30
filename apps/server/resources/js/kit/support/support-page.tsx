// The support page of a login (plan-WP-15 decisions 21 to 23), for patients and doctors: what we are not, the conversation, and the wish
// for a call. The frame around it is the one of the website. New answers come while the page is open.
import { Link, usePage } from '@inertiajs/react';
import { Suspense, lazy, useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { WithoutIt } from '@/kit/notices/without';
import type { SupportPage } from '@/types/support-pages';
import { callDays } from './call-times';
import { ChatLines } from './lines';
import { NotEmergency } from './not-emergency';
import { useFresh } from './use-fresh';
import { useKeyedSend } from './use-keyed-send';

const LiveNotices = lazy(() => import('@/kit/notices/live'));

const EVERY_MS = 60_000;
const MOST_LETTERS = 2000;
const MOST_NOTE = 500;
const CARD =
    'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-4';

export function SupportDesk({
    page,
    vaultHref,
}: {
    page: SupportPage;
    /** Where photos and papers belong. Null: this login has no such place. */
    vaultHref: string | null;
}) {
    const { url, props } = usePage();
    const refresh = useFresh(['chat', 'callBack', 'isDanger'], EVERY_MS);
    const userId = props.auth?.user?.id ?? null;
    const [path = ''] = url.split('?');

    return (
        <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
            <NotEmergency {...page} />
            <Chat page={page} path={path} vaultHref={vaultHref} />
            <CallBack page={page} path={path} />
            {userId === null ? null : (
                <WithoutIt>
                    <Suspense fallback={null}>
                        <LiveNotices userId={String(userId)} onNews={refresh} />
                    </Suspense>
                </WithoutIt>
            )}
        </div>
    );
}

function Chat({
    page,
    path,
    vaultHref,
}: {
    page: SupportPage;
    path: string;
    vaultHref: string | null;
}) {
    const { t } = useI18n();
    const { url } = usePage();
    const { chat, writeUrl } = page;
    const [body, setBody] = useState('');
    const { send, busy, errors } = useKeyedSend();
    const [isMissing, setMissing] = useState(false);

    return (
        <section aria-labelledby="support-chat" className={CARD}>
            <h2 id="support-chat" className="text-h2 text-text-primary">
                {t('support.chat.title')}
            </h2>
            {chat === null ? (
                <p className="text-body text-text-secondary">
                    {t('support.chat.empty')}
                </p>
            ) : (
                <ChatLines
                    lines={chat.lines}
                    label={t('support.chat.lines')}
                    nameOf={(line) =>
                        t(line.isOurs ? 'support.chat.we' : 'support.chat.you')
                    }
                    isOwn={(line) => !line.isOurs}
                    older={
                        chat.before === null
                            ? null
                            : {
                                  href: `${path}?before=${chat.before}`,
                                  label: t('support.chat.older'),
                              }
                    }
                    newest={
                        url.includes('before=')
                            ? { href: path, label: t('support.chat.newest') }
                            : null
                    }
                />
            )}
            {chat?.isClosed ? (
                <p className="text-body text-text-secondary">
                    {t('support.chat.ended')}
                </p>
            ) : null}
            <form
                noValidate
                className="flex flex-col gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    const typed = body.trim();
                    setMissing(typed === '');

                    if (typed !== '') {
                        send({
                            url: writeUrl,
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
                    label={t('support.chat.field')}
                    hint={t('support.chat.no_files')}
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
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <Button type="submit" loading={busy} className={wrapButton}>
                        {t('support.chat.send')}
                    </Button>
                    {vaultHref === null ? null : (
                        <Link
                            href={vaultHref}
                            className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                        >
                            {t('support.chat.to_vault')}
                        </Link>
                    )}
                </div>
            </form>
        </section>
    );
}

function CallBack({ page, path }: { page: SupportPage; path: string }) {
    const { t } = useI18n();
    const format = useFormat();
    const { callBack, callTimes, callUrl } = page;
    const days = callDays(callTimes);
    const [chosen, setChosen] = useState<string | null>(null);
    const [at, setAt] = useState('');
    const [note, setNote] = useState('');
    const [isMissing, setMissing] = useState(false);
    const { send, busy, errors } = useKeyedSend();
    const day = days.find(({ key }) => key === chosen) ?? days[0];

    return (
        <section aria-labelledby="support-call" className={CARD}>
            <h2 id="support-call" className="text-h2 text-text-primary">
                {t('support.call.title')}
            </h2>
            {callBack?.isOpen ? (
                <Alert
                    tone="info"
                    title={t('support.call.waits', {
                        time: format.dateTime(callBack.at),
                    })}
                />
            ) : day === undefined ? (
                <p className="text-body text-text-secondary">
                    {t('support.call.none')}
                </p>
            ) : (
                <form
                    noValidate
                    className="flex flex-col gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setMissing(at === '');

                        if (at !== '') {
                            send({
                                url: callUrl,
                                data: { at, note: note.trim() || null },
                                doneAt: path,
                                onDone: () => {
                                    setAt('');
                                    setNote('');
                                },
                            });
                        }
                    }}
                >
                    {callBack === null ? null : (
                        <p className="text-body text-text-secondary">
                            {t('support.call.ended', {
                                time: format.dateTime(callBack.at),
                            })}
                        </p>
                    )}
                    <OtherErrors errors={errors} fields={['at', 'note']} />
                    <LimitLine sending={busy} />
                    <RadioGroup
                        label={t('support.call.day')}
                        value={day.key}
                        disabled={busy}
                        options={days.map(({ key, times }) => ({
                            value: key,
                            label: format.date(times[0] ?? key),
                        }))}
                        onChange={(key) => {
                            setChosen(key);
                            setAt('');
                        }}
                    />
                    <FormField
                        label={t('support.call.time')}
                        error={isMissing ? t('forms.required') : errors.at}
                        required
                        className="max-w-72"
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={at}
                                disabled={busy}
                                placeholder={t('support.call.choose')}
                                options={day.times.map((time) => ({
                                    value: time,
                                    label: format.time(time),
                                }))}
                                onChange={(event) => {
                                    setAt(event.target.value);
                                    setMissing(false);
                                }}
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('support.call.note')}
                        error={errors.note}
                        optional
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                value={note}
                                maxLength={MOST_NOTE}
                                disabled={busy}
                                onChange={(event) =>
                                    setNote(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        type="submit"
                        variant="secondary"
                        loading={busy}
                        className={`${wrapButton} self-start`}
                    >
                        {t('support.call.send')}
                    </Button>
                </form>
            )}
        </section>
    );
}
