// One message of the contact page (plan-WP-15 decision 32). The name and the number were typed there and prove nothing. Operations hand a
// complaint over; an admin or the medical lead makes a real one of it, with "about whom" as a question of its own.
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Fact } from '@/kit/complaints/parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Badge } from '@/kit/display/badge';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { ActButton, WholeNumber } from '@/kit/support/office-parts';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import { useNextPage } from '@/lib/next-page';
import type { ContactMessagePage } from '@/types/support-pages';
import { ContactStateBadge } from './parts';

const MOST_LETTERS = 2000;
const WHOM = ['doctor', 'colleague', 'nobody'] as const;

type Whom = (typeof WHOM)[number];

export default function ContactMessage(page: ContactMessagePage) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const { message, urls, listUrl } = page;
    const isInWork =
        message.state === 'open' || message.state === 'in_progress';

    return (
        <AdminPage
            title={message.number}
            activeKey="contact"
            back={{ href: listUrl, label: t('contact_desk.back') }}
            dialog={dialog}
        >
            <OtherErrors errors={errors} fields={[]} />
            {message.urgentAt === null ? null : (
                <Alert tone="danger" title={t('contact_desk.danger.title')}>
                    <p>{t('contact_desk.danger.body')}</p>
                    <div className="mt-3">
                        <ActButton
                            url={urls.seen}
                            data={{ urgent_at: message.urgentAt }}
                            label={t('contact_desk.seen')}
                            run={run}
                            onRefused={setErrors}
                            variant="primary"
                        />
                    </div>
                </Alert>
            )}
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <div className="flex min-w-0 flex-col gap-6 lg:order-2">
                    <Facts page={page} />
                    {message.may.take ? (
                        <AdminCard>
                            <ActButton
                                url={urls.take}
                                label={t('contact_desk.take')}
                                run={run}
                                onRefused={setErrors}
                                variant="primary"
                            />
                        </AdminCard>
                    ) : null}
                    {message.may.handOver ? (
                        <HandOver
                            url={urls.handOver}
                            run={run}
                            onRefused={setErrors}
                        />
                    ) : null}
                </div>
                <div className="flex min-w-0 flex-col gap-6">
                    <AdminCard title={t('contact_desk.words')}>
                        <p className="text-body break-words whitespace-pre-line text-text-primary">
                            {message.words}
                        </p>
                    </AdminCard>
                    {message.outcome === null ? null : <Outcome page={page} />}
                    {message.may.complaint ? (
                        <MakeComplaint page={page} />
                    ) : null}
                    {message.may.done || message.may.spam ? (
                        <EndIt page={page} />
                    ) : isInWork && !message.isMine ? (
                        <p className="text-body text-text-secondary">
                            {t(
                                message.may.take
                                    ? 'contact_desk.take_hint'
                                    : 'contact_desk.other_handles',
                            )}
                        </p>
                    ) : null}
                </div>
            </div>
        </AdminPage>
    );
}

function Facts({ page: { message, urls } }: { page: ContactMessagePage }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard title={t('contact_desk.from')}>
            <div className="flex flex-wrap gap-2">
                <ContactStateBadge state={message.state} />
                {message.isLate ? (
                    <Badge tone="danger">{t('contact_desk.late')}</Badge>
                ) : null}
            </div>
            <p className="text-body-strong break-words text-text-primary">
                {message.name}
            </p>
            <p className="text-small text-text-secondary">
                {t('contact_desk.from_hint')}
            </p>
            <WholeNumber masked={message.phone} url={urls.number} />
            <dl className="flex flex-col gap-3 text-body text-text-primary">
                {message.email === null ? null : (
                    <Fact label={t('contact_desk.email')}>
                        <a
                            href={`mailto:${message.email}`}
                            className="inline-flex min-h-touch items-center break-all text-text-link underline underline-offset-4"
                        >
                            {message.email}
                        </a>
                    </Fact>
                )}
                <Fact label={t('contact_desk.column.topic')}>
                    {t(`contact_desk.topic.${message.topic}`)}
                </Fact>
                {message.video === null ? null : (
                    <Fact label={t('contact_desk.video')}>
                        {message.video.url === null ? (
                            message.video.title
                        ) : (
                            <Link
                                href={message.video.url}
                                className="inline-flex min-h-touch items-center text-text-link underline underline-offset-4"
                            >
                                {message.video.title}
                            </Link>
                        )}
                    </Fact>
                )}
                <Fact label={t('contact_desk.language')}>
                    {t(`contact_desk.language.${message.language}`)}
                </Fact>
                <Fact label={t('contact_desk.received')}>
                    {format.dateTime(message.createdAt)}
                </Fact>
                <Fact label={t('contact_desk.column.due')}>
                    {format.dateTime(message.dueAt)}
                </Fact>
                <Fact label={t('contact_desk.column.handled_by')}>
                    {message.handledBy ?? t('contact_desk.nobody')}
                </Fact>
            </dl>
            {message.topic === 'my_data' ? (
                <p className="text-body-strong text-text-primary">
                    {t('contact_desk.my_data_hint')}
                </p>
            ) : null}
            {message.seenBy === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('contact_desk.seen_by', { name: message.seenBy })}
                </p>
            )}
        </AdminCard>
    );
}

function Outcome({ page: { message } }: { page: ContactMessagePage }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard title={t('contact_desk.outcome')}>
            {message.complaint === null ? (
                <p className="text-body break-words whitespace-pre-line text-text-primary">
                    {message.outcome}
                </p>
            ) : message.complaint.url === null ? (
                <p className="text-body text-text-primary">
                    {t('contact_desk.became', {
                        number: message.complaint.number,
                    })}
                </p>
            ) : (
                <Link
                    href={message.complaint.url}
                    className="inline-flex min-h-touch items-center self-start text-body-strong text-text-link underline underline-offset-4"
                >
                    {t('contact_desk.became', {
                        number: message.complaint.number,
                    })}
                </Link>
            )}
            <p className="text-small text-text-secondary">
                {message.endedBy === null
                    ? null
                    : `${t('contact_desk.ended_by', { name: message.endedBy })} `}
                {message.endedAt === null
                    ? null
                    : format.dateTime(message.endedAt)}
            </p>
        </AdminCard>
    );
}

/** For good: after it whoever pressed reads the message no more, so it is asked for first. */
function HandOver({
    url,
    run,
    onRefused,
}: {
    url: string;
    run: RunAction;
    onRefused: (errors: Record<string, string>) => void;
}) {
    const { t } = useI18n();
    const [isOpen, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);

    return (
        <AdminCard>
            <Button
                variant="secondary"
                className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
                onClick={() => setOpen(true)}
            >
                {t('contact_desk.hand_over')}
            </Button>
            <ConfirmDialog
                open={isOpen}
                onOpenChange={setOpen}
                title={t('contact_desk.hand_over')}
                description={t('contact_desk.hand_over_hint')}
                confirmLabel={t('contact_desk.hand_over_yes')}
                busy={busy}
                onConfirm={() => {
                    setBusy(true);
                    onRefused({});
                    run(
                        { method: 'post', url, data: {} },
                        {
                            onSuccess: () => setOpen(false),
                            onError: (errors) => {
                                setOpen(false);
                                onRefused(errors as Record<string, string>);
                            },
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            />
        </AdminCard>
    );
}

function EndIt({
    page: { message, urls, listUrl },
}: {
    page: ContactMessagePage;
}) {
    const { t } = useI18n();
    const { send, busy, errors } = useKeyedSend();
    const [note, setNote] = useState('');
    const [isMissing, setMissing] = useState(false);

    const end = (url: string) => {
        setMissing(note.trim() === '');

        if (note.trim() !== '') {
            send({
                url,
                data: { note: note.trim() },
                doneAt: `${listUrl}/${message.id}`,
                onDone: () => setNote(''),
            });
        }
    };

    return (
        <AdminCard title={t('contact_desk.end')}>
            <OtherErrors errors={errors} fields={['note']} />
            <FormField
                label={t('contact_desk.note')}
                error={isMissing ? t('forms.required') : errors.note}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        value={note}
                        maxLength={MOST_LETTERS}
                        disabled={busy}
                        onChange={(event) => setNote(event.target.value)}
                    />
                )}
            </FormField>
            <div className="flex flex-wrap gap-3">
                {message.may.done ? (
                    <Button loading={busy} onClick={() => end(urls.done)}>
                        {t('contact_desk.done')}
                    </Button>
                ) : null}
                {message.may.spam ? (
                    <Button
                        variant="secondary"
                        loading={busy}
                        onClick={() => end(urls.spam)}
                    >
                        {t('contact_desk.spam')}
                    </Button>
                ) : null}
            </div>
            <p className="text-small text-text-secondary">
                {t('contact_desk.spam_hint')}
            </p>
        </AdminCard>
    );
}

function MakeComplaint({ page }: { page: ContactMessagePage }) {
    const { t } = useI18n();
    const nextPage = useNextPage();
    const { message, topics, colleagues, doctors, urls, listUrl } = page;
    const { send, busy, errors } = useKeyedSend();
    const [topic, setTopic] = useState('');
    const [isClinical, setClinical] = useState(false);
    const [whom, setWhom] = useState<Whom | null>(null);
    const [doctor, setDoctor] = useState('');
    const [about, setAbout] = useState('');
    const [search, setSearch] = useState('');
    const here = `${listUrl}/${message.id}`;

    return (
        <AdminCard title={t('contact_desk.make')}>
            <p className="text-body text-text-secondary">
                {t('contact_desk.make_hint')}
            </p>
            <OtherErrors
                errors={errors}
                fields={['topic', 'whom', 'doctor', 'about']}
            />
            <FormField
                label={t('contact_desk.make.topic')}
                error={errors.topic}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        value={topic}
                        disabled={busy}
                        options={topics.map((value) => ({
                            value,
                            label: t(`complaints_desk.topic.${value}`),
                        }))}
                        onChange={(event) => setTopic(event.target.value)}
                    />
                )}
            </FormField>
            <Checkbox
                label={t('contact_desk.make.clinical')}
                checked={isClinical}
                disabled={busy}
                onCheckedChange={(checked) => setClinical(checked === true)}
            />
            <RadioGroup
                label={t('contact_desk.make.whom')}
                error={errors.whom}
                value={whom}
                disabled={busy}
                required
                options={WHOM.map((value) => ({
                    value,
                    label: t(`contact_desk.make.whom.${value}`),
                }))}
                onChange={setWhom}
            />
            {whom === 'doctor' ? (
                <div className="flex flex-col gap-3">
                    <form
                        noValidate
                        className="flex flex-wrap items-end gap-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            setDoctor('');
                            router.get(
                                here,
                                { doctor: search.trim() },
                                nextPage({
                                    only: ['doctors'],
                                    preserveState: true,
                                    preserveScroll: true,
                                    replace: true,
                                }),
                            );
                        }}
                    >
                        <FormField
                            label={t('contact_desk.make.search')}
                            className="min-w-0 grow"
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    value={search}
                                    maxLength={60}
                                    autoComplete="off"
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <Button type="submit" variant="secondary">
                            {t('contact_desk.make.find')}
                        </Button>
                    </form>
                    {doctors === null ? (
                        errors.doctor === undefined ? null : (
                            <p role="alert" className="text-text-danger">
                                {errors.doctor}
                            </p>
                        )
                    ) : doctors.length === 0 ? (
                        <p role="status" className="text-body">
                            {t('contact_desk.make.none')}
                        </p>
                    ) : (
                        <RadioGroup
                            label={t('contact_desk.make.doctor')}
                            error={errors.doctor}
                            value={doctor === '' ? null : doctor}
                            options={doctors.map(({ id, name, register }) => ({
                                value: id,
                                label: `${name} (${register})`,
                            }))}
                            onChange={setDoctor}
                        />
                    )}
                </div>
            ) : null}
            {whom === 'colleague' ? (
                <FormField
                    label={t('contact_desk.make.colleague')}
                    error={errors.about}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={about}
                            disabled={busy}
                            options={colleagues.map(({ id, name }) => ({
                                value: id,
                                label: name,
                            }))}
                            onChange={(event) => setAbout(event.target.value)}
                        />
                    )}
                </FormField>
            ) : null}
            <Button
                className="self-start"
                loading={busy}
                onClick={() =>
                    send({
                        url: urls.complaint,
                        data: {
                            topic,
                            clinical: isClinical,
                            whom,
                            doctor: whom === 'doctor' ? doctor : null,
                            about: whom === 'colleague' ? about : null,
                        },
                        doneAt: here,
                        onDone: () => undefined,
                    })
                }
            >
                {t('contact_desk.make')}
            </Button>
        </AdminCard>
    );
}
