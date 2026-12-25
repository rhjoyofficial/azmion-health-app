// AuditTrail (plan-WP-06 decision 27, R22; Timeline item 48:398): the history of one record from
// App\Core\Audit\AuditTrailReader, in the server's order (newest first, never re-sorted here).
// Each entry: when (Dhaka time), who (label and role, or System), what, which fields changed
// (values only for non-personal fields the server sent in clear; others say "changed"), the
// reason and "acting for". Cursor "Load more"; loading (undefined), empty, error (null) states.
import { router } from '@inertiajs/react';
import { History } from 'lucide-react';
import { useId } from 'react';
import { StateBlock } from '@/kit/feedback/state-block';
import { DateText } from '@/kit/display/text';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { Paginated } from './list-query';
import { LoadMore } from './pagination';
import { useCursorList } from './use-list';

export type AuditChange = {
    field: string;
    /** clear: the server sent the values (non-personal); hidden: only "changed". */
    kind: 'clear' | 'hidden';
    before: unknown;
    after: unknown;
};

export type AuditEntry = {
    id: string;
    occurred_at: string;
    action: string;
    actor: {
        kind: 'user' | 'system';
        label: string | null;
        role: string | null;
    };
    acting_for: string | null;
    reason: string | null;
    changes: AuditChange[];
};

const NO_FILTERS = { filters: [], sorts: [] } as const;

export function AuditTrail({
    prop,
    data,
    title,
    actionLabel,
    fieldLabel,
    className,
}: {
    /** The Inertia prop holding the trail; only it is reloaded. */
    prop: string;
    /** The reader's envelope; undefined while loading, null when it could not be loaded. */
    data: Paginated<AuditEntry> | undefined | null;
    title?: string;
    /** Words for an action code ("booking.cancelled" -> "Booking cancelled"); the code otherwise. */
    actionLabel?: (action: string) => string;
    /** Words for a field name; the name otherwise. */
    fieldLabel?: (field: string) => string;
    className?: string;
}) {
    const { t, digits, grouping } = useI18n();
    const list = useCursorList(prop, data ?? undefined, NO_FILTERS);
    const heading = title ?? t('data.audit.title');
    const headingId = useId();

    const valueText = (value: unknown): string => {
        if (value === null || value === undefined || value === '') {
            return t('data.audit.empty_value');
        }
        if (typeof value === 'boolean') {
            return t(value ? 'data.audit.yes' : 'data.audit.no');
        }
        if (typeof value === 'number' && Number.isSafeInteger(value)) {
            return formatNumber(value, { digits, grouping });
        }
        if (typeof value === 'string') {
            return value;
        }

        return JSON.stringify(value);
    };

    // An audit row may hold a value that stayed as it was; the list says what changed.
    const rows = list.rows.map((entry) => ({
        ...entry,
        changes: entry.changes.filter(
            ({ kind, before, after }) =>
                kind === 'hidden' || valueText(before) !== valueText(after),
        ),
    }));

    let body;

    if (data === null) {
        body = (
            <StateBlock
                kind="error"
                title={t('data.audit.error.title')}
                onRetry={() => router.reload({ only: [prop] })}
            />
        );
    } else if (data === undefined) {
        body = <StateBlock kind="loading" rows={3} />;
    } else if (list.rows.length === 0) {
        body = (
            <StateBlock
                kind="empty"
                icon={History}
                title={t('data.audit.empty.title')}
                message={t('data.audit.empty.message')}
            />
        );
    } else {
        body = (
            <>
                <ol aria-label={heading} className="flex flex-col">
                    {rows.map((entry, index) => (
                        <li
                            key={entry.id}
                            data-action={entry.action}
                            className="relative flex gap-3 pb-5"
                        >
                            <span
                                aria-hidden
                                className="relative flex w-3 shrink-0 justify-center"
                            >
                                <span
                                    className={cn(
                                        'mt-1.5 size-2.5 rounded-full',
                                        index === 0
                                            ? 'bg-surface-primary'
                                            : 'bg-border-strong',
                                    )}
                                />
                                {index === rows.length - 1 ? null : (
                                    <span className="absolute top-5 bottom-0 w-px bg-border-default" />
                                )}
                            </span>
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                <p className="text-body-strong text-text-primary">
                                    {actionLabel?.(entry.action) ??
                                        entry.action}
                                </p>
                                <p className="flex flex-wrap items-center gap-x-2 text-caption-regular text-text-secondary">
                                    <DateText
                                        value={entry.occurred_at}
                                        mode="datetime"
                                    />
                                    <span aria-hidden>·</span>
                                    {entry.actor.kind === 'system' ? (
                                        <span>{t('data.audit.system')}</span>
                                    ) : (
                                        <>
                                            <span
                                                lang="en"
                                                className="font-mono"
                                            >
                                                {entry.actor.label}
                                            </span>
                                            {entry.actor.role ? (
                                                <span className="rounded-full bg-surface-sunken px-2 text-caption text-text-secondary">
                                                    {entry.actor.role}
                                                </span>
                                            ) : null}
                                        </>
                                    )}
                                    {entry.acting_for ? (
                                        <span>
                                            {t('data.audit.acting_for', {
                                                person: entry.acting_for.slice(
                                                    -8,
                                                ),
                                            })}
                                        </span>
                                    ) : null}
                                </p>
                                {entry.changes.length > 0 ? (
                                    <div className="text-body">
                                        <p className="text-caption text-text-secondary">
                                            {t('data.audit.changed_fields')}
                                        </p>
                                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                                            {entry.changes.map((change) => (
                                                <div
                                                    key={change.field}
                                                    className="contents"
                                                >
                                                    <dt className="text-text-secondary">
                                                        {fieldLabel?.(
                                                            change.field,
                                                        ) ?? change.field}
                                                    </dt>
                                                    <dd className="text-text-primary">
                                                        {change.kind ===
                                                        'hidden'
                                                            ? t(
                                                                  'data.audit.changed',
                                                              )
                                                            : t(
                                                                  'data.audit.from_to',
                                                                  {
                                                                      before: valueText(
                                                                          change.before,
                                                                      ),
                                                                      after: valueText(
                                                                          change.after,
                                                                      ),
                                                                  },
                                                              )}
                                                    </dd>
                                                </div>
                                            ))}
                                        </dl>
                                    </div>
                                ) : null}
                                {entry.reason ? (
                                    <p className="text-body text-text-primary">
                                        <span className="text-text-secondary">
                                            {t('data.audit.reason')}:{' '}
                                        </span>
                                        <span>{entry.reason}</span>
                                    </p>
                                ) : null}
                            </div>
                        </li>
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

    return (
        <section
            aria-labelledby={headingId}
            className={cn('flex flex-col gap-3', className)}
        >
            <h2 id={headingId} className="text-h2 text-text-primary">
                {heading}
            </h2>
            {body}
        </section>
    );
}
