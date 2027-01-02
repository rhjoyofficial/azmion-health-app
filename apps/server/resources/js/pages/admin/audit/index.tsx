// The audit log of the office (AD-56, plan-WP-24 decision 18). A time comes first, at most a month. There is no way to ask for a patient:
// a thing of a patient shows its kind and its id alone. A search goes by POST, so its reason and the ids in it stand in no address.
import { usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode, RefObject, SubmitEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { AuditChanges } from '@/kit/data/audit-trail';
import type { Paginated } from '@/kit/data/list-query';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { AuditPage, AuditRow } from './types';

const REASON_AT_LEAST = 10;

const NO_CHOICES = { filters: [], sorts: [] } as const;

const FIELDS = ['from', 'to', 'actor', 'action', 'kind', 'id', 'reason'];

/** What stands in the form. */
type Asked = {
    from: string | null;
    to: string | null;
    actor: string;
    actorName: string;
    action: string;
    kind: string;
    id: string;
};

type Narrow = (change: Partial<Asked>) => void;

/** The id of the search in the address; empty: nobody has searched. */
const searchIn = (url: string) =>
    new URLSearchParams(url.split('?')[1]).get('search') ?? '';

export default function AuditLog(page: AuditPage) {
    const { url } = usePage();

    // Mounted anew for every answer: a typed reason never stays on the page.
    return <Log key={searchIn(url)} {...page} />;
}

function Log({ rows, asked, isOver, ...rest }: AuditPage) {
    const { t } = useI18n();
    const go = useRef<HTMLButtonElement>(null);
    const [form, setForm] = useState<Asked>({
        from: asked?.from ?? null,
        to: asked?.to ?? null,
        actor: asked?.actor ?? '',
        actorName: asked?.actorName ?? asked?.actor ?? '',
        action: asked?.action ?? '',
        kind: asked?.kind ?? '',
        id: asked?.id ?? '',
    });
    /** Something of a row stands in the form, and the list below is still the old one. Each search is written down, so none starts by itself. */
    const [isFilled, setFilled] = useState(false);
    const narrow: Narrow = (change) => {
        setForm((now) => ({ ...now, ...change }));
        setFilled(true);
        go.current?.focus();
    };

    return (
        <AdminPage
            title={t('admin_audit.title')}
            description={t('admin_audit.description')}
            activeKey="audit-log"
        >
            <SearchForm
                {...rest}
                form={form}
                setForm={setForm}
                go={go}
                isFilled={isFilled}
                onSent={() => setFilled(false)}
            />
            {isOver ? (
                <Alert
                    tone="warning"
                    title={t('admin_audit.over.title')}
                    announce
                >
                    {t('admin_audit.over.body')}
                </Alert>
            ) : null}
            {rows === null ? (
                isOver ? null : (
                    <StateBlock
                        kind="empty"
                        icon={Search}
                        title={t('admin_audit.start.title')}
                        message={t('admin_audit.start.message')}
                    />
                )
            ) : (
                <AdminCard>
                    <Rows rows={rows} kinds={rest.kinds} narrow={narrow} />
                </AdminCard>
            )}
        </AdminPage>
    );
}

function SearchForm({
    form,
    setForm,
    go,
    isFilled,
    onSent,
    needsReason,
    mostDays,
    kinds,
    staff,
    searchUrl,
}: Omit<AuditPage, 'rows' | 'asked' | 'isOver'> & {
    form: Asked;
    setForm: (form: Asked) => void;
    go: RefObject<HTMLButtonElement | null>;
    isFilled: boolean;
    onSent: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    /** A second press can come before the page is drawn with `busy`. */
    const isAsking = useRef(false);
    const set = (change: Partial<Asked>) => setForm({ ...form, ...change });
    // Somebody from a row, or whoever was asked for before, may not be on the list of the staff.
    const isListed =
        form.actor === '' || staff.some(({ id }) => id === form.actor);

    const submit = (event: SubmitEvent) => {
        event.preventDefault();

        if (isAsking.current) {
            return;
        }

        const missing = {
            ...(form.from ? {} : { from: t('admin_audit.form.day_missing') }),
            ...(form.to ? {} : { to: t('admin_audit.form.day_missing') }),
            ...(needsReason && reason.trim().length < REASON_AT_LEAST
                ? { reason: t('admin_audit.form.reason_hint') }
                : {}),
        };

        setErrors(missing);

        if (Object.keys(missing).length > 0) {
            return;
        }

        isAsking.current = true;
        setBusy(true);
        run(
            {
                method: 'post',
                url: searchUrl,
                data: {
                    from: form.from,
                    to: form.to,
                    actor: form.actor || null,
                    action: form.action.trim() || null,
                    kind: form.kind || null,
                    id: form.id.trim() || null,
                    ...(needsReason ? { reason: reason.trim() } : {}),
                },
            },
            {
                onSuccess: onSent,
                onError: (failed) => setErrors(errorWords(failed)),
                onFinish: () => {
                    isAsking.current = false;
                    setBusy(false);
                },
            },
        );
    };

    return (
        <AdminCard title={t('admin_audit.form.title')}>
            <form
                noValidate
                role="search"
                autoComplete="off"
                className="flex flex-col gap-4"
                onSubmit={submit}
            >
                <p className="text-body text-text-secondary">
                    {t('admin_audit.no_people')}
                </p>
                <div className="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <FormField
                        label={t('admin_audit.form.from')}
                        error={errors.from}
                        required
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                value={form.from}
                                onValueChange={({ value }) =>
                                    set({ from: value })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_audit.form.to')}
                        hint={t('admin_audit.form.to_hint', {
                            days: format.number(mostDays),
                        })}
                        error={errors.to}
                        required
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                value={form.to}
                                onValueChange={({ value }) =>
                                    set({ to: value })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_audit.form.actor')}
                        hint={t('admin_audit.form.actor_hint')}
                        error={errors.actor}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={form.actor}
                                options={[
                                    {
                                        value: '',
                                        label: t('admin_audit.form.everybody'),
                                    },
                                    ...(isListed
                                        ? []
                                        : [
                                              {
                                                  value: form.actor,
                                                  label: form.actorName,
                                              },
                                          ]),
                                    ...staff.map(({ id, name }) => ({
                                        value: id,
                                        label: name,
                                    })),
                                ]}
                                onChange={({ target }) =>
                                    set({
                                        actor: target.value,
                                        actorName:
                                            target.selectedOptions[0]?.text ??
                                            '',
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_audit.form.action')}
                        hint={t('admin_audit.form.action_hint')}
                        error={errors.action}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                autoCapitalize="none"
                                spellCheck={false}
                                maxLength={100}
                                value={form.action}
                                onChange={({ target }) =>
                                    set({ action: target.value })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_audit.form.kind')}
                        error={errors.kind}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={form.kind}
                                options={[
                                    {
                                        value: '',
                                        label: t('admin_audit.form.any_kind'),
                                    },
                                    ...kinds.map((kind) => ({
                                        value: kind,
                                        label: t(`admin_audit.kind.${kind}`),
                                    })),
                                ]}
                                onChange={({ target }) =>
                                    set({ kind: target.value })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_audit.form.id')}
                        error={errors.id}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                autoCapitalize="none"
                                spellCheck={false}
                                maxLength={36}
                                value={form.id}
                                onChange={({ target }) =>
                                    set({ id: target.value })
                                }
                            />
                        )}
                    </FormField>
                </div>
                {needsReason ? (
                    <FormField
                        label={t('admin_audit.form.reason')}
                        hint={t('admin_audit.form.reason_hint')}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={500}
                                value={reason}
                                onChange={({ target }) =>
                                    setReason(target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
                <p role="status" className="text-body text-text-primary">
                    {isFilled ? t('admin_audit.form.filled') : null}
                </p>
                <Button
                    ref={go}
                    type="submit"
                    icon={Search}
                    loading={busy}
                    className="self-start max-sm:w-full"
                >
                    {t('admin_audit.form.go')}
                </Button>
            </form>
            <OtherErrors errors={errors} fields={FIELDS} />
            {dialog}
        </AdminCard>
    );
}

function Rows({
    rows,
    kinds,
    narrow,
}: {
    rows: Paginated<AuditRow>;
    kinds: string[];
    narrow: Narrow;
}) {
    const { t } = useI18n();
    const list = useCursorList('rows', rows, NO_CHOICES);

    if (list.rows.length === 0) {
        return (
            <StateBlock
                kind="empty"
                icon={Search}
                title={t('admin_audit.list.empty.title')}
                message={t('admin_audit.list.empty.message')}
            />
        );
    }

    return (
        <>
            <ol
                aria-label={t('admin_audit.list.title')}
                className="flex flex-col divide-y divide-border-default"
            >
                {list.rows.map((row) => (
                    <Row
                        key={row.id}
                        row={row}
                        isKnown={kinds.includes(row.thing.kind)}
                        narrow={narrow}
                    />
                ))}
            </ol>
            {list.hasMore ? (
                <LoadMore
                    onClick={list.loadMore}
                    loading={list.loadingMore}
                    failed={list.moreFailed}
                />
            ) : null}
        </>
    );
}

function Row({
    row: { action, actor, thing, occurredAt, reason, hasReason, changes },
    isKnown,
    narrow,
}: {
    row: AuditRow;
    /** Can this kind be asked for? */
    isKnown: boolean;
    narrow: Narrow;
}) {
    const { t } = useI18n();
    const kind = t(
        `admin_audit.kind.${isKnown || thing.kind === 'persons' ? thing.kind : 'other'}`,
    );

    return (
        <li className="flex flex-col gap-1 py-3">
            <p className="flex flex-wrap items-center gap-x-3 text-caption-regular text-text-secondary">
                <DateText value={occurredAt} mode="datetime" />
                {actor.kind === 'user' && actor.id !== null ? (
                    <Pick
                        label={t('admin_audit.list.actor_filter', {
                            name: actor.label ?? '',
                        })}
                        onClick={() =>
                            narrow({
                                actor: actor.id ?? '',
                                actorName: actor.label ?? '',
                            })
                        }
                    >
                        {actor.label}
                    </Pick>
                ) : (
                    <span>
                        {t(
                            actor.kind === 'system'
                                ? 'data.audit.system'
                                : 'admin_audit.list.patient',
                        )}
                    </span>
                )}
                {actor.role === null ? null : (
                    <span className="rounded-full bg-surface-sunken px-2 text-caption">
                        {actor.role}
                    </span>
                )}
            </p>
            <Pick
                label={t('admin_audit.list.action_filter', { action })}
                onClick={() => narrow({ action })}
            >
                <span lang="en" className="font-mono break-all">
                    {action}
                </span>
            </Pick>
            {thing.id === null || !isKnown ? (
                <p className="text-body text-text-primary">
                    {kind}
                    {thing.id === null ? null : (
                        <span className="ml-2 font-mono text-small break-all">
                            {thing.id}
                        </span>
                    )}
                </p>
            ) : (
                <Pick
                    label={t('admin_audit.list.thing_filter', {
                        kind,
                        id: thing.id,
                    })}
                    onClick={() =>
                        narrow({ kind: thing.kind, id: thing.id ?? '' })
                    }
                >
                    {kind}
                    <span className="ml-2 font-mono text-small break-all">
                        {thing.id}
                    </span>
                </Pick>
            )}
            <AuditChanges changes={changes} />
            {hasReason ? (
                <p className="text-body break-words text-text-primary">
                    <span className="text-text-secondary">
                        {t('data.audit.reason')}:{' '}
                    </span>
                    {reason ?? t('admin_audit.list.reason_kept')}
                </p>
            ) : null}
        </li>
    );
}

/** A word of a row that can be taken into the search. */
function Pick({
    label,
    onClick,
    children,
}: {
    label: string;
    onClick: () => void;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            aria-label={label}
            onClick={onClick}
            className="min-h-touch self-start text-left text-label text-text-link underline underline-offset-4"
        >
            {children}
        </button>
    );
}
