// AD-32 setting editor and AD-33 confirm (plan-WP-09 decisions 3 to 11, 52). The value for
// everyone and every override (one doctor, speciality, area, role or partner), Remove override
// (a `clear`, decision 3), every scheduled change with its cancel (decision 5a), and the editor
// driven by the definition (decision 9). A change is checked first (the preview saves nothing:
// effect note, cross-check problems, warnings), then confirmed with old and new value and a
// reason (AD-33), then saved through the step-up aware sender. Problems block the save; warnings
// never do (decision 8). Every write sends the level's version (decision 4): the one the typed value
// stands on (kit/data/versioned-form), so a value another admin set meanwhile is never lost. Brand keys are
// changed on AD-38 only and cannot be scheduled, nor can `system.sample_mode` (decision 10).
import { Link, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { buttonVariants } from '@/kit/actions/button';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { TimeInput } from '@/kit/forms/time-input';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { ScheduledChanges } from '@/kit/settings/scheduled-changes';
import { ScopePicker } from '@/kit/settings/scope-picker';
import type { ScopeChoice } from '@/kit/settings/scope-picker';
import {
    REASON_RULE,
    SettingConfirmDialog,
} from '@/kit/settings/setting-confirm-dialog';
import { SettingEditor } from '@/kit/settings/setting-editor';
import type { SettingEditorHandle } from '@/kit/settings/setting-editor';
import { ValueView } from '@/kit/settings/value-view';
import type {
    ScheduledSettingChange,
    SettingLevel,
    SettingPreview,
    SettingShowPageProps,
    SettingValue,
} from '@/types/admin-pages';

const BRAND_PAGE = '/admin/brand';

const sameValue = (a: SettingValue, b: SettingValue) =>
    JSON.stringify(a) === JSON.stringify(b);

export default function SettingShow({
    definition,
    canEdit,
    global,
    overrides,
    scheduled,
    prefill,
    write,
    actions,
}: SettingShowPageProps) {
    const { t, locale } = useI18n();
    const { props: pageProps } = usePage();
    const stale = (pageProps as { errors?: Record<string, string> }).errors
        ?.stale_write;
    const { run, dialog } = useAdminRun();
    const isBrand = definition.stepUpClass === 'brand';
    const canSchedule =
        definition.stepUpClass !== 'brand' && definition.stepUpClass !== 'spec';
    const editable =
        canEdit &&
        !isBrand &&
        actions.save !== null &&
        actions.preview !== null;

    const [choice, setChoice] = useState<ScopeChoice>({
        scope: 'global',
        scopeId: null,
        label: null,
    });
    const [schedule, setSchedule] = useState(false);
    const [date, setDate] = useState<string | null>(null);
    const [time, setTime] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [checking, setChecking] = useState(false);
    const [preview, setPreview] = useState<SettingPreview | null>(null);
    const [problems, setProblems] = useState<string[]>([]);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [removing, setRemoving] = useState<SettingLevel | null>(null);
    const [cancelling, setCancelling] = useState<ScheduledSettingChange | null>(
        null,
    );

    const levelOf = (
        scope: ScopeChoice['scope'],
        scopeId: string | null,
    ): SettingLevel | undefined =>
        scope === 'global'
            ? global
            : overrides.find(
                  (level) => level.scope === scope && level.scopeId === scopeId,
              );

    const chosenLevel = levelOf(choice.scope, choice.scopeId);
    /** The value of a target and the version of its level; a level nobody set yet has version 0. */
    const recordOf = ({ scope, scopeId }: ScopeChoice) => {
        const level = levelOf(scope, scopeId);
        const own = level && !level.isCleared ? level.value : null;

        return {
            version: level?.expectedVersion ?? 0,
            values: own ?? global.value ?? definition.default,
        };
    };
    const form = useVersionedForm<SettingValue>(
        recordOf(choice),
        sameValue,
        prefill,
    );
    const value = form.typed;
    const editor = useRef<SettingEditorHandle>(null);
    const oldValue =
        chosenLevel && !chosenLevel.isCleared
            ? chosenLevel.value
            : global.value;
    const effectiveFrom = schedule && date && time ? `${date} ${time}` : null;

    const body = () => ({
        value,
        scope: choice.scope,
        scopeId: choice.scopeId,
        effectiveFrom,
        expectedVersion: form.version,
    });

    const check = async () => {
        setProblems([]);

        // What cannot be read would be left out: the window would name the value from before it as the new one.
        if (editor.current?.isReadable() === false) {
            return;
        }

        if (choice.scope !== 'global' && choice.scopeId === null) {
            setErrors({ scopeId: t('admin_settings.editor.pick_target') });

            return;
        }

        if (schedule && effectiveFrom === null) {
            setErrors({ effectiveFrom: t('admin_settings.schedule.missing') });

            return;
        }

        setErrors({});
        setChecking(true);
        const result = await requestJson<SettingPreview>(
            actions.preview ?? '',
            {
                body: body(),
            },
        );
        setChecking(false);

        if (!result.ok) {
            setErrors(
                Object.keys(result.errors).length > 0
                    ? result.errors
                    : {
                          form:
                              result.message ??
                              t('admin_settings.check_failed'),
                      },
            );

            return;
        }

        if (result.data.problems.length > 0) {
            setProblems(result.data.problems);

            return;
        }

        setPreview(result.data);
        setConfirmOpen(true);
    };

    const save = (reason: string) => {
        if (!actions.save || !preview) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'put',
                url: actions.save,
                data: {
                    ...body(),
                    reason,
                    confirmWarnings: preview.warnings.length > 0,
                },
            },
            {
                onSuccess: () => setConfirmOpen(false),
                onDeferred: () => setConfirmOpen(false),
                onError: (next) => {
                    setErrors(next as Record<string, string>);
                    setConfirmOpen(false);
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const removeOverride = (reason: string) => {
        if (!removing?.clearUrl) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'delete',
                url: removing.clearUrl,
                data: { expectedVersion: removing.expectedVersion, reason },
            },
            {
                onSuccess: () => setRemoving(null),
                onDeferred: () => setRemoving(null),
                onError: () => setRemoving(null),
                onFinish: () => setBusy(false),
            },
        );
    };

    const cancelScheduled = (reason: string) => {
        if (!cancelling?.cancelUrl) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url: cancelling.cancelUrl,
                data: {
                    reason,
                    expectedVersion:
                        levelOf(cancelling.scope, cancelling.scopeId)
                            ?.expectedVersion ?? 0,
                },
            },
            {
                onSuccess: () => setCancelling(null),
                onDeferred: () => setCancelling(null),
                onError: () => setCancelling(null),
                onFinish: () => setBusy(false),
            },
        );
    };

    const targetName = (level: { scope: string; scopeLabel: string | null }) =>
        level.scopeLabel ?? t(`admin_settings.scope.${level.scope}`);

    // Step 5, D5d (R1-17): a key edited as percent gets the page's own help line in percent
    // words. The catalogue line (read by the spec yardstick) says basis points and stays as it
    // is; a percent key without a line of its own gets the general percent line.
    const helpLine = (): string => {
        if (definition.type !== 'bp') {
            return definition.description[locale];
        }

        const own = `admin_settings.percent_help.${definition.key}`;
        const words = t(own);

        return words === own
            ? t('admin_settings.percent_help.any', {
                  name: definition.label[locale],
              })
            : words;
    };

    return (
        <AdminPage
            title={definition.label[locale]}
            description={helpLine()}
            back={{ href: actions.back, label: t('admin_common.back') }}
            actions={
                actions.history ? (
                    <Link
                        href={actions.history}
                        className={buttonVariants({ variant: 'secondary' })}
                    >
                        {t('admin_common.history')}
                    </Link>
                ) : null
            }
            dialog={dialog}
        >
            {stale ? <Alert tone="danger" title={stale} announce /> : null}
            <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="flex min-w-0 flex-col gap-6">
                    <AdminCard title={t('admin_settings.global.title')}>
                        <p className="font-mono text-small break-all text-text-secondary">
                            {definition.key}
                        </p>
                        {global.isCleared ? (
                            <p className="text-body text-text-secondary">
                                {t('admin_settings.level.cleared')}
                            </p>
                        ) : null}
                        <ValueView
                            type={definition.type}
                            value={
                                global.isCleared
                                    ? definition.default
                                    : global.value
                            }
                            settingKey={definition.key}
                        />
                    </AdminCard>

                    <AdminCard title={t('admin_settings.overrides.title')}>
                        {overrides.length === 0 ? (
                            <p className="text-body text-text-secondary">
                                {t('admin_settings.overrides.none')}
                            </p>
                        ) : (
                            <ul className="flex flex-col divide-y divide-border-default">
                                {overrides.map((level) => (
                                    <li
                                        key={`${level.scope}-${level.scopeId}`}
                                        className="flex flex-wrap items-start justify-between gap-3 py-3"
                                    >
                                        <div className="flex min-w-0 flex-col gap-1">
                                            <span className="text-small text-text-secondary">
                                                {t(
                                                    `admin_settings.override.${level.scope}`,
                                                )}
                                            </span>
                                            <span className="text-body-strong text-text-primary">
                                                {targetName(level)}
                                            </span>
                                            {level.isCleared ? (
                                                <span className="text-small text-text-secondary">
                                                    {t(
                                                        'admin_settings.level.cleared',
                                                    )}
                                                </span>
                                            ) : (
                                                <ValueView
                                                    type={definition.type}
                                                    value={level.value}
                                                    settingKey={definition.key}
                                                />
                                            )}
                                        </div>
                                        {level.clearUrl && !isBrand ? (
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                onClick={() =>
                                                    setRemoving(level)
                                                }
                                            >
                                                <span>
                                                    {t(
                                                        'admin_settings.remove_override',
                                                    )}
                                                </span>
                                                <span className="sr-only">
                                                    {' '}
                                                    {targetName(level)}
                                                </span>
                                            </Button>
                                        ) : null}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </AdminCard>

                    <AdminCard title={t('admin_settings.scheduled.title')}>
                        <ScheduledChanges
                            changes={scheduled}
                            type={definition.type}
                            settingKey={definition.key}
                            onCancel={setCancelling}
                        />
                    </AdminCard>
                </div>

                <AdminCard title={t('admin_settings.editor.title')}>
                    {isBrand ? (
                        <div className="flex flex-col gap-3">
                            <p className="text-body text-text-secondary">
                                {t('admin_settings.brand_note')}
                            </p>
                            <Link
                                href={BRAND_PAGE}
                                className={buttonVariants({
                                    variant: 'secondary',
                                    className: 'self-start',
                                })}
                            >
                                {t('admin_settings.open_brand')}
                            </Link>
                        </div>
                    ) : !editable ? (
                        <p className="text-body text-text-secondary">
                            {t('admin_common.not_allowed')}
                        </p>
                    ) : (
                        <form
                            noValidate
                            className="flex flex-col gap-5"
                            onSubmit={(event) => {
                                event.preventDefault();
                                void check();
                            }}
                        >
                            {definition.scopes.length > 1 ? (
                                <ScopePicker
                                    scopes={definition.scopes}
                                    urls={actions.scopeTargets}
                                    value={choice}
                                    onChange={(next) => {
                                        setChoice(next);
                                        form.rebase(recordOf(next));
                                        setErrors({});
                                    }}
                                    error={errors.scopeId ?? errors.scope}
                                />
                            ) : null}
                            {form.outdated ? (
                                <ChangedElsewhere onReload={form.refill} />
                            ) : null}
                            <SettingEditor
                                ref={editor}
                                definition={definition}
                                value={value}
                                onChange={(next) => {
                                    form.setTyped(next);
                                    setProblems([]);
                                }}
                                error={errors.value}
                            />
                            {canSchedule ? (
                                <div className="flex flex-col gap-3">
                                    <Checkbox
                                        label={t('admin_settings.schedule')}
                                        checked={schedule}
                                        onCheckedChange={(checked) =>
                                            setSchedule(checked === true)
                                        }
                                    />
                                    {schedule ? (
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <FormField
                                                label={t(
                                                    'admin_settings.schedule.date',
                                                )}
                                                error={errors.effectiveFrom}
                                            >
                                                {(control) => (
                                                    <DateInput
                                                        {...control}
                                                        value={date}
                                                        onValueChange={(
                                                            result,
                                                        ) =>
                                                            setDate(
                                                                result.value,
                                                            )
                                                        }
                                                    />
                                                )}
                                            </FormField>
                                            <FormField
                                                label={t(
                                                    'admin_settings.schedule.time',
                                                )}
                                            >
                                                {(control) => (
                                                    <TimeInput
                                                        {...control}
                                                        value={time}
                                                        onValueChange={(
                                                            result,
                                                        ) =>
                                                            setTime(
                                                                result.value,
                                                            )
                                                        }
                                                    />
                                                )}
                                            </FormField>
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}
                            {problems.length > 0 ? (
                                <Alert
                                    tone="danger"
                                    title={t('admin_settings.problems.title')}
                                    announce
                                >
                                    <ul className="flex list-disc flex-col gap-1 pl-5">
                                        {problems.map((problem) => (
                                            <li key={problem}>{problem}</li>
                                        ))}
                                    </ul>
                                </Alert>
                            ) : null}
                            {errors.form ? (
                                <Alert
                                    tone="danger"
                                    title={errors.form}
                                    announce
                                />
                            ) : null}
                            {write.stepUp ? (
                                <p className="text-small text-text-secondary">
                                    {t('admin_common.step_up.note')}
                                </p>
                            ) : null}
                            <Button
                                type="submit"
                                className="self-start"
                                disabled={form.outdated}
                                loading={checking}
                            >
                                {t('admin_settings.check')}
                            </Button>
                        </form>
                    )}
                </AdminCard>
            </div>

            {preview ? (
                <SettingConfirmDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    definition={definition}
                    oldValue={oldValue}
                    preview={preview}
                    scheduled={effectiveFrom !== null}
                    stepUp={write.stepUp}
                    busy={busy}
                    onConfirm={save}
                />
            ) : null}

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setRemoving(null);
                    }
                }}
                tone="danger"
                title={t('admin_settings.remove.title')}
                description={
                    removing
                        ? t('admin_settings.remove.body', {
                              target: targetName(removing),
                          })
                        : undefined
                }
                confirmLabel={t('admin_settings.remove_override')}
                busy={busy}
                reasonRequired={{
                    ...REASON_RULE,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) => removeOverride(reason ?? '')}
            />

            <ConfirmDialog
                open={cancelling !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setCancelling(null);
                    }
                }}
                tone="danger"
                title={t('admin_settings.cancel.title')}
                description={t('admin_settings.cancel.body')}
                confirmLabel={t('admin_settings.cancel_scheduled')}
                busy={busy}
                reasonRequired={{
                    ...REASON_RULE,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) => cancelScheduled(reason ?? '')}
            />
        </AdminPage>
    );
}
