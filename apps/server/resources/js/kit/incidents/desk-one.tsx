// AD-29, one incident (plan-WP-24 decisions 16 and 17): what was reported, what was found, every step with its line, and the steps that are
// open to this reader now. There is no way from here to the record of the patient; the recording stands here for whoever looks into it.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { CaseRecording } from '@/kit/complaints/desk-recording';
import { Fact } from '@/kit/complaints/parts';
import type { DeskFrame } from '@/kit/complaints/parts';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { IncidentPage } from '@/types/recording-pages';
import { HowBad, StateOfIncident } from './desk-list';

type Step = keyof IncidentPage['urls'];
type Line = IncidentPage['events'][number];

function nameOf(line: Line): string {
    if (line.from === null) {
        return 'reported';
    }
    if (line.worse !== null) {
        return 'raised';
    }
    if (line.from === 'closed') {
        return 'again';
    }
    if (line.to !== line.from) {
        return line.to === 'investigating' ? 'taken' : line.to;
    }

    return line.note === null ? 'taken' : 'note';
}

export function DeskIncident({
    Frame,
    page,
}: {
    Frame: DeskFrame;
    page: IncidentPage;
}) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [busy, setBusy] = useState<Step | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const { urls } = page;

    const go = (
        step: Step,
        data: Record<string, string> = {},
        onDone?: () => void,
    ) => {
        const url = urls[step];
        if (url === null || busy !== null) {
            return;
        }
        setErrors({});
        setBusy(step);
        run(
            { method: 'post', url, data: { version: page.version, ...data } },
            {
                onSuccess: () => onDone?.(),
                onError: (failed) => setErrors(failed),
                onFinish: () => setBusy(null),
            },
        );
    };
    const other = Object.entries(errors).find(
        ([field]) => !['note', 'cause', 'actions', 'severity'].includes(field),
    )?.[1];

    return (
        <Frame
            title={t('incident_desk.one', { number: page.number })}
            back={{ href: page.listUrl, label: t('incident_desk.title') }}
            dialog={dialog}
        >
            {other === undefined ? null : (
                <Alert tone="danger" title={other} announce />
            )}
            <AdminCard title={t('incident_desk.reported')}>
                <div className="flex flex-wrap gap-2">
                    <StateOfIncident state={page.state} />
                    <HowBad severity={page.severity} />
                </div>
                {page.isSelfClosed ? (
                    <p className="text-body text-text-secondary">
                        {t('incident_desk.self_closed')}
                    </p>
                ) : null}
                <p className="text-body break-words whitespace-pre-wrap text-text-primary">
                    {page.words}
                </p>
                <dl className="grid gap-4 text-body sm:grid-cols-2">
                    <Fact label={t('incident_desk.column.kind')}>
                        {t(`incident.kind.${page.kind}`)}
                    </Fact>
                    <Fact label={t('incident_desk.fact.reporter')}>
                        {page.reporter ?? t('incident_desk.unknown')}
                    </Fact>
                    <Fact label={t('incident_desk.column.created')}>
                        <DateText value={page.createdAt} mode="datetime" />
                    </Fact>
                    <Fact label={t('incident_desk.column.investigator')}>
                        {page.investigator ?? t('incident_desk.nobody')}
                    </Fact>
                    {page.patient === null ? null : (
                        <Fact label={t('incident_desk.fact.patient')}>
                            {page.patient}
                        </Fact>
                    )}
                    {page.doctor === null ? null : (
                        <Fact label={t('incident_desk.fact.doctor')}>
                            {page.doctor}
                        </Fact>
                    )}
                    {page.startedAt === null ? null : (
                        <Fact label={t('incident_desk.fact.started')}>
                            <DateText value={page.startedAt} mode="datetime" />
                        </Fact>
                    )}
                    {page.complaintNumber === null ? null : (
                        <Fact label={t('incident_desk.fact.complaint')}>
                            {page.complaintNumber}
                        </Fact>
                    )}
                    {page.closedAt === null ? null : (
                        <Fact label={t('incident_desk.fact.closed')}>
                            <DateText value={page.closedAt} mode="datetime" />
                        </Fact>
                    )}
                </dl>
            </AdminCard>
            {page.cause === null ? null : (
                <AdminCard title={t('incident_desk.finding')}>
                    <dl className="flex flex-col gap-4 text-body whitespace-pre-wrap">
                        <Fact label={t('incident_desk.cause')}>
                            {page.cause}
                        </Fact>
                        <Fact label={t('incident_desk.actions')}>
                            {page.actions}
                        </Fact>
                    </dl>
                </AdminCard>
            )}
            {page.recording === null ? null : (
                <CaseRecording
                    kind="incident"
                    caseId={page.caseId}
                    recording={page.recording}
                />
            )}
            {page.aidsUrl === null ? null : (
                <Button
                    asChild
                    variant="secondary"
                    className="h-auto max-w-full self-start py-2 whitespace-normal"
                >
                    <Link href={page.aidsUrl}>{t('incident_desk.aids')}</Link>
                </Button>
            )}
            <AdminCard title={t('incident_desk.steps')}>
                {urls.take === null ? null : (
                    <div className="flex flex-col gap-2">
                        <p className="text-body text-text-secondary">
                            {t('incident_desk.take_hint')}
                        </p>
                        <Button
                            className="self-start"
                            loading={busy === 'take'}
                            onClick={() => go('take')}
                        >
                            {t(
                                page.investigator === null
                                    ? 'incident_desk.take'
                                    : 'incident_desk.take_over',
                            )}
                        </Button>
                    </div>
                )}
                {urls.action === null ? null : (
                    <Words
                        fields={['cause', 'actions']}
                        labels={[
                            t('incident_desk.cause'),
                            t('incident_desk.actions'),
                        ]}
                        save={t('incident_desk.action_save')}
                        max={page.wordsMax}
                        errors={errors}
                        isBusy={busy === 'action'}
                        onSave={(data, done) => go('action', data, done)}
                    />
                )}
                {urls.close === null ? null : (
                    <Button
                        className="self-start"
                        loading={busy === 'close'}
                        onClick={() => go('close')}
                    >
                        {t('incident_desk.close')}
                    </Button>
                )}
                {urls.note === null ? null : (
                    <Words
                        fields={['note']}
                        labels={[t('incident_desk.note')]}
                        save={t('incident_desk.note_save')}
                        max={page.wordsMax}
                        errors={errors}
                        isBusy={busy === 'note'}
                        onSave={(data, done) => go('note', data, done)}
                        isSecond
                    />
                )}
                {urls.raise === null ? null : (
                    <Words
                        fields={['note']}
                        labels={[t('incident_desk.raise_why')]}
                        severities={page.worse}
                        save={t('incident_desk.raise')}
                        max={page.wordsMax}
                        errors={errors}
                        isBusy={busy === 'raise'}
                        onSave={(data, done) => go('raise', data, done)}
                        isSecond
                    />
                )}
                {page.state === 'closed' ? (
                    <p className="text-body text-text-primary">
                        {t('incident_desk.is_closed')}
                    </p>
                ) : null}
                {urls.again === null ? null : (
                    <Words
                        fields={['note']}
                        labels={[t('incident_desk.again_why')]}
                        save={t('incident_desk.again')}
                        max={page.wordsMax}
                        errors={errors}
                        isBusy={busy === 'again'}
                        onSave={(data, done) => go('again', data, done)}
                        isSecond
                    />
                )}
            </AdminCard>
            <AdminCard title={t('incident_desk.history')}>
                <ol className="flex flex-col gap-4">
                    {page.events.map((line) => (
                        <li key={line.id} className="flex flex-col gap-1">
                            <span className="text-body-strong text-text-primary">
                                {t(`incident_desk.event.${nameOf(line)}`)}
                            </span>
                            <span className="text-small text-text-secondary">
                                {line.by ?? t('incident_desk.unknown')},{' '}
                                <DateText value={line.at} mode="datetime" />
                            </span>
                            {line.worse === null ? null : (
                                <p className="text-body text-text-primary">
                                    {t('incident_desk.worse_from_to', {
                                        from: t(
                                            `incident.severity.${line.worse.from}`,
                                        ),
                                        to: t(
                                            `incident.severity.${line.worse.to}`,
                                        ),
                                    })}
                                </p>
                            )}
                            {line.note === null ? null : (
                                <p className="text-body break-words whitespace-pre-wrap text-text-primary">
                                    {line.note}
                                </p>
                            )}
                        </li>
                    ))}
                </ol>
            </AdminCard>
        </Frame>
    );
}

/** One or two texts with one button, and how bad it is where that is asked. What was typed stays there until it was saved. */
function Words({
    fields,
    labels,
    severities = [],
    save,
    max,
    errors,
    isBusy,
    isSecond = false,
    onSave,
}: {
    fields: string[];
    labels: string[];
    severities?: string[];
    save: string;
    max: number;
    errors: Record<string, string>;
    isBusy: boolean;
    isSecond?: boolean;
    onSave: (data: Record<string, string>, done: () => void) => void;
}) {
    const { t } = useI18n();
    const [typed, setTyped] = useState<Record<string, string>>({});
    const [isMissing, setMissing] = useState(false);
    const wordsOf = (field: string) => (typed[field] ?? '').trim();

    return (
        <form
            noValidate
            className="flex min-w-0 flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                const asked =
                    severities.length === 0 ? fields : [...fields, 'severity'];
                const missing = asked.some((field) => wordsOf(field) === '');
                setMissing(missing);
                if (!missing) {
                    onSave(
                        Object.fromEntries(
                            asked.map((field) => [field, wordsOf(field)]),
                        ),
                        () => setTyped({}),
                    );
                }
            }}
        >
            {severities.length === 0 ? null : (
                <RadioGroup
                    label={t('incident_desk.raise_to')}
                    value={typed.severity ?? null}
                    error={
                        isMissing && wordsOf('severity') === ''
                            ? t('incident.severity_missing')
                            : errors.severity
                    }
                    options={severities.map((value) => ({
                        value,
                        label: t(`incident.severity.${value}`),
                    }))}
                    onChange={(severity) =>
                        setTyped((old) => ({ ...old, severity }))
                    }
                />
            )}
            {fields.map((field, index) => (
                <FormField
                    key={field}
                    label={labels[index] ?? ''}
                    error={
                        isMissing && wordsOf(field) === ''
                            ? t('forms.required')
                            : errors[field]
                    }
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={max}
                            value={typed[field] ?? ''}
                            onChange={(event) =>
                                setTyped((old) => ({
                                    ...old,
                                    [field]: event.target.value,
                                }))
                            }
                        />
                    )}
                </FormField>
            ))}
            <Button
                type="submit"
                variant={isSecond ? 'secondary' : 'primary'}
                className="self-start"
                loading={isBusy}
            >
                {save}
            </Button>
        </form>
    );
}
