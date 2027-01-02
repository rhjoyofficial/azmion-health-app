// "Something went wrong" (DC-20, plan-WP-19 decision 26): what kind, how bad, what happened. One form for the console and the admin panel.
// The words are HEALTH DATA: they are sent once, stand in no prop, and the form is empty after it was saved.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { DateText } from '@/kit/display/text';
import { useI18n } from '@/kit/i18n/i18n';
import type { IncidentFormPage } from '@/types/recording-pages';

/** What this login has reported, for a question later on: the number and the own words, nothing of the inquiry. */
export function OwnReports({ reports }: Pick<IncidentFormPage, 'reports'>) {
    const { t } = useI18n();

    return reports.length === 0 ? null : (
        <section aria-labelledby="own-reports" className="flex flex-col gap-4">
            <h2 id="own-reports" className="text-h2 text-text-primary">
                {t('incident.own')}
            </h2>
            <p className="text-body text-text-secondary">
                {t('incident.own_hint')}
            </p>
            <ul className="flex flex-col gap-4">
                {reports.map((one) => (
                    <li
                        key={one.number}
                        className="flex flex-col gap-1 rounded-lg border border-border-default bg-surface-card p-4"
                    >
                        <span className="text-body-strong text-text-primary">
                            {one.number}
                        </span>
                        <span className="text-small text-text-secondary">
                            {t(`incident.kind.${one.kind}`)},{' '}
                            {t(`incident.severity.${one.severity}`)},{' '}
                            <DateText value={one.createdAt} mode="datetime" />
                        </span>
                        <p className="text-body break-words whitespace-pre-wrap text-text-primary">
                            {one.words}
                        </p>
                    </li>
                ))}
            </ul>
        </section>
    );
}

export function IncidentForm({
    consultId,
    kinds,
    severities,
    wordsMin,
    wordsMax,
    saveUrl,
}: IncidentFormPage) {
    const { t } = useI18n();
    const [kind, setKind] = useState<string | undefined>();
    const [severity, setSeverity] = useState<string | undefined>();
    const [words, setWords] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [isBusy, setIsBusy] = useState(false);

    const save = () => {
        if (isBusy) {
            return;
        }
        const missing: Record<string, string> = {};
        if (kind === undefined) {
            missing.kind = t('incident.kind_missing');
        }
        if (severity === undefined) {
            missing.severity = t('incident.severity_missing');
        }
        if (Array.from(words.trim()).length < wordsMin) {
            missing.words = t('incident.words_short', { count: wordsMin });
        }
        setErrors(missing);
        if (Object.keys(missing).length > 0) {
            return;
        }
        setIsBusy(true);
        router.post(
            saveUrl,
            {
                kind: kind ?? '',
                severity: severity ?? '',
                words: words.trim(),
                consult_id: consultId,
            },
            {
                preserveScroll: true,
                preserveState: 'errors',
                onError: (failed) => setErrors(failed),
                onSuccess: () => {
                    setKind(undefined);
                    setSeverity(undefined);
                    setWords('');
                },
                onFinish: () => setIsBusy(false),
            },
        );
    };
    const failed = Object.entries(errors).find(
        ([field]) => !['kind', 'severity', 'words'].includes(field),
    )?.[1];

    return (
        <form
            noValidate
            className="flex min-w-0 flex-col gap-6 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <p className="text-body text-text-secondary">
                {t('incident.intro')}
            </p>
            {consultId === null ? null : (
                <Alert tone="info" title={t('incident.about_consult')} />
            )}
            {failed === undefined ? null : (
                <Alert tone="danger" title={failed} announce />
            )}
            <RadioGroup
                label={t('incident.kind_label')}
                value={kind}
                onChange={setKind}
                error={errors.kind}
                options={kinds.map((value) => ({
                    value,
                    label: t(`incident.kind.${value}`),
                }))}
            />
            <RadioGroup
                label={t('incident.severity_label')}
                value={severity}
                onChange={setSeverity}
                error={errors.severity}
                options={severities.map((value) => ({
                    value,
                    label: t(`incident.severity.${value}`),
                }))}
            />
            <FormField
                label={t('incident.words')}
                hint={t('incident.words_hint', { count: wordsMin })}
                error={errors.words}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={6}
                        maxLength={wordsMax}
                        value={words}
                        onChange={(event) => setWords(event.target.value)}
                    />
                )}
            </FormField>
            <Button type="submit" className="self-start" loading={isBusy}>
                {t('incident.save')}
            </Button>
        </form>
    );
}
