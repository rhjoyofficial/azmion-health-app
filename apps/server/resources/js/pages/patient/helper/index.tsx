// The helper (plan-WP-21, PA-75): a person writes or presses a button, a program answers with approved texts. The way to 999 and to a
// doctor stands on the page before, during and after everything, whatever the server does.
import { Head, Link } from '@inertiajs/react';
import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DangerLine, Helplines, Hospitals } from '@/kit/booking/help-now';
import { Alert } from '@/kit/feedback/alert';
import { EmergencyBlock } from '@/kit/feedback/emergency';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { HelperLines } from '@/kit/helper/lines';
import { ToDoctor } from '@/kit/helper/to-doctor';
import { useTalk } from '@/kit/helper/use-talk';
import { useI18n } from '@/kit/i18n/i18n';
import { WithoutIt } from '@/kit/notices/without';
import type { HelperPage } from '@/types/helper-pages';

const LiveTalk = lazy(() => import('@/kit/helper/live'));

/** So long somebody waits before the page says that a doctor can help now. */
const LONG_MS = 8_000;
const CARD =
    'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-4';

export default function Helper(page: HelperPage) {
    const { barName, person, isOpen, rule, topics, medicines, values } = page;
    const { talksUrl, doctorsUrl, emergencyUrl, longest } = page;
    const { t, locale } = useI18n();
    const [draft, setDraft] = useState('');
    const {
        talk,
        lines,
        hasOlder,
        isDanger,
        isBusy,
        isWaiting,
        failed,
        send,
        end,
        refresh,
        readOlder,
    } = useTalk({ first: page.talk, personId: person.id, talksUrl });
    const isLong = useIsLong(isWaiting);
    const title = t('helper_page.title', { name: person.name });

    const write = async (event: FormEvent) => {
        event.preventDefault();
        const typed = draft.trim();

        if (typed !== '' && (await send({ text: typed }))) {
            // Only what went: somebody may have typed on meanwhile.
            setDraft((now) => (now.trim() === typed ? '' : now));
        }
    };

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="helper"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
        >
            <Head title={t('helper_page.head')} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
                {isDanger ? (
                    <Danger
                        help={talk?.help ?? null}
                        emergencyUrl={emergencyUrl}
                        isBusy={isBusy}
                        onEnd={end}
                    />
                ) : (
                    <DangerLine emergencyUrl={emergencyUrl} />
                )}
                <Alert tone="ai" title={t('helper_page.what')}>
                    {locale === 'bn' ? rule.bn : rule.en}
                </Alert>
                {isOpen ? null : (
                    <Alert tone="warning" title={t('helper_page.closed')} />
                )}
                <section aria-labelledby="helper-talk" className={CARD}>
                    <h2 id="helper-talk" className="text-h2 text-text-primary">
                        {t('helper_page.talk', { name: person.name })}
                    </h2>
                    {hasOlder ? (
                        <Button
                            variant="secondary"
                            className={`self-start ${wrapButton}`}
                            onClick={() => void readOlder()}
                        >
                            {t('helper_page.older')}
                        </Button>
                    ) : null}
                    {lines.length === 0 ? (
                        <div className="flex flex-col gap-2 text-body text-text-secondary">
                            <p>{t('helper_page.examples')}</p>
                            <ul className="list-disc ps-5">
                                <li>{t('helper_page.example.topic')}</li>
                                <li>{t('helper_page.example.doctor')}</li>
                                <li>{t('helper_page.example.medicine')}</li>
                            </ul>
                        </div>
                    ) : (
                        <HelperLines lines={lines} doctorsUrl={doctorsUrl} />
                    )}
                    <div role="status">
                        {isWaiting ? (
                            <p className="text-body text-text-secondary">
                                {t('helper_page.waiting')}
                            </p>
                        ) : null}
                        {isWaiting && isLong ? (
                            <p className="text-body-strong text-text-primary">
                                {t('helper_page.long')}
                            </p>
                        ) : null}
                    </div>
                    {failed === null ? null : (
                        <Alert
                            tone="warning"
                            title={failed.message ?? t('helper_page.not_sent')}
                            announce
                        >
                            <Button
                                variant="secondary"
                                loading={isBusy}
                                className={wrapButton}
                                onClick={() =>
                                    void send(failed.press, failed.key).then(
                                        (isSent) => {
                                            if (
                                                isSent &&
                                                'text' in failed.press
                                            ) {
                                                setDraft('');
                                            }
                                        },
                                    )
                                }
                            >
                                {t('helper_page.again')}
                            </Button>
                        </Alert>
                    )}
                    {isDanger || !isOpen ? null : (
                        <form
                            noValidate
                            className="flex min-w-0 flex-col gap-2"
                            onSubmit={(event) => void write(event)}
                        >
                            <FormField
                                label={t('helper_page.field')}
                                hint={t('helper_page.field_hint')}
                            >
                                {(control) => (
                                    <Textarea
                                        {...control}
                                        rows={3}
                                        value={draft}
                                        maxLength={longest}
                                        onChange={({ target }) =>
                                            setDraft(target.value)
                                        }
                                    />
                                )}
                            </FormField>
                            <Button
                                type="submit"
                                loading={isBusy}
                                className={`self-end ${wrapButton}`}
                            >
                                {t('helper_page.write')}
                            </Button>
                        </form>
                    )}
                </section>
                {talk === null ? null : (
                    <ToDoctor
                        key={talk.id}
                        talk={talk}
                        lines={lines}
                        sendUrl={`${talksUrl}/${talk.id}/send`}
                        doctorsUrl={doctorsUrl}
                    />
                )}
                {isDanger || !isOpen ? null : (
                    <>
                        <Choices
                            title={t('helper_page.topics')}
                            isBusy={isBusy}
                            choices={topics.map(
                                ({ code, titleBn, titleEn }) => ({
                                    id: code,
                                    label: locale === 'bn' ? titleBn : titleEn,
                                }),
                            )}
                            onPress={(topic) => void send({ topic })}
                        />
                        <Choices
                            title={t('helper_page.medicines')}
                            isBusy={isBusy}
                            choices={medicines.map(({ id, name }) => ({
                                id,
                                label: name,
                            }))}
                            onPress={(medicine) => void send({ medicine })}
                        />
                        <Choices
                            title={t('helper_page.values')}
                            isBusy={isBusy}
                            choices={values.map(({ id, nameBn, nameEn }) => ({
                                id,
                                label: locale === 'bn' ? nameBn : nameEn,
                            }))}
                            onPress={(value) => void send({ value })}
                        />
                    </>
                )}
                <div className="flex flex-wrap gap-2">
                    <Button asChild className={wrapButton}>
                        <Link href={doctorsUrl}>
                            {t('helper_page.doctors')}
                        </Link>
                    </Button>
                    {talk === null || isDanger ? null : (
                        <Button
                            variant="secondary"
                            disabled={isBusy}
                            className={wrapButton}
                            onClick={() => void end(false)}
                        >
                            {t('helper_page.end')}
                        </Button>
                    )}
                </div>
            </div>
            {talk === null ? null : (
                <WithoutIt>
                    <Suspense fallback={null}>
                        <LiveTalk talkId={talk.id} onNews={refresh} />
                    </Suspense>
                </WithoutIt>
            )}
        </AuthWorkArea>
    );
}

/** True after a while of waiting. Every new wait begins again. */
function useIsLong(isWaiting: boolean): boolean {
    const [isLong, setIsLong] = useState(false);

    useEffect(() => {
        if (!isWaiting) {
            return;
        }
        const clock = window.setTimeout(() => setIsLong(true), LONG_MS);

        return () => {
            window.clearTimeout(clock);
            setIsLong(false);
        };
    }, [isWaiting]);

    return isLong;
}

/** It takes the focus when it comes, so a screen reader reads it at once. */
function Danger({
    help,
    emergencyUrl,
    isBusy,
    onEnd,
}: {
    help: NonNullable<HelperPage['talk']>['help'];
    emergencyUrl: string;
    isBusy: boolean;
    onEnd: (isNotMeant: boolean) => Promise<boolean>;
}) {
    const { t } = useI18n();
    const box = useRef<HTMLDivElement>(null);
    const [isFailed, setIsFailed] = useState(false);

    useEffect(() => box.current?.focus(), []);

    return (
        <div
            ref={box}
            role="alert"
            tabIndex={-1}
            className="flex min-w-0 flex-col gap-4 rounded-md"
        >
            <EmergencyBlock hospitalsHref={emergencyUrl} />
            {help === null ? null : (
                <>
                    <Helplines lines={help.helplines} />
                    {help.hospitals.length === 0 ? null : (
                        <Hospitals hospitals={help.hospitals} place={null} />
                    )}
                </>
            )}
            <p className="text-body text-text-primary">
                {t('helper_page.danger.stops')}
            </p>
            {isFailed ? (
                <Alert tone="warning" title={t('helper_page.not_sent')} />
            ) : null}
            <Button
                variant="secondary"
                loading={isBusy}
                className={`self-start ${wrapButton}`}
                onClick={() =>
                    void onEnd(true).then((isDone) => setIsFailed(!isDone))
                }
            >
                {t('helper_page.danger.not_meant')}
            </Button>
        </div>
    );
}

function Choices({
    title,
    choices,
    isBusy,
    onPress,
}: {
    title: string;
    choices: { id: string; label: string }[];
    isBusy: boolean;
    onPress: (id: string) => void;
}) {
    return choices.length === 0 ? null : (
        <section aria-label={title} className={CARD}>
            <h2 className="text-h3 text-text-primary">{title}</h2>
            <div className="flex flex-wrap gap-2">
                {choices.map(({ id, label }) => (
                    <Button
                        key={id}
                        variant="secondary"
                        disabled={isBusy}
                        className={wrapButton}
                        onClick={() => onPress(id)}
                    >
                        {label}
                    </Button>
                ))}
            </div>
        </section>
    );
}
