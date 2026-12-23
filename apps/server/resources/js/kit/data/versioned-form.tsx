// The form of a record that is saved with its row version (plan-WP-09 decision 53, plan-WP-08
// decision 8). What is typed and the version it is sent with are ONE snapshot of the record.
//
// Why: a write that keeps the page (`preserveState: keepUnlessStale`, every `router.post`) brings
// fresh props to a form whose fields live in state. Reading the version from the CURRENT props
// would then send old values beside a new version: the server sees a current version, raises no
// stale save, and overwrites what someone else saved in between.
//
// The rule, when a newer version arrives under the form:
// - these fields are as they were (another part of the record moved): keep the typing, take the version;
// - nothing was typed, or what was typed is what the record now holds: go on from the fresh record;
// - else the form is `outdated`: it keeps its values AND its own version, so the server refuses
//   the save as stale; `ChangedElsewhere` says so and offers the fresh values.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

/** The fields of a form as the record holds them, with the version of that record. */
export type Versioned<V> = { version: string | number | null; values: V };

export type VersionedForm<V> = {
    /** What the form shows: the record's values with the typing on top. */
    typed: V;
    setTyped: (next: V | ((current: V) => V)) => void;
    /** The version to send: the one the typed values stand on, never a newer one. */
    version: Versioned<V>['version'];
    /** Something differs from the record the form stands on. */
    touched: boolean;
    /** The record changed under typed values: a save would be refused as stale. */
    outdated: boolean;
    /** Throw the typing away and go on from the fresh record. */
    refill: () => void;
    /**
     * After the form's own save went through: go on from what the server stored. `sent` is what
     * the form held when it was sent, so letters typed while the save was on its way are kept.
     */
    saved: (stored: Versioned<V>, sent: V) => void;
    /** The form is about another record from now on (another target): the typing goes along. */
    rebase: (record: Versioned<V>) => void;
};

export function useVersionedForm<V>(
    fresh: Versioned<V>,
    equal: (a: V, b: V) => boolean,
    /** Values to start with instead of the record's own (an earlier value offered again). */
    start: V = fresh.values,
): VersionedForm<V> {
    // One state for both, so the values and their version can never part.
    const [form, setForm] = useState({ base: fresh, typed: start });
    const { base, typed } = form;
    let outdated = false;

    if (fresh.version !== base.version) {
        if (equal(fresh.values, base.values)) {
            // Another part of the record moved: the typing still stands on current values.
            setForm({ base: fresh, typed });
        } else if (equal(typed, base.values) || equal(typed, fresh.values)) {
            // Nothing typed is lost.
            setForm({ base: fresh, typed: fresh.values });
        } else {
            outdated = true;
        }
    }

    return {
        typed,
        setTyped: (next) =>
            setForm((now) => ({
                base: now.base,
                typed:
                    typeof next === 'function'
                        ? (next as (current: V) => V)(now.typed)
                        : next,
            })),
        version: base.version,
        touched: !equal(typed, base.values),
        outdated,
        refill: () => setForm({ base: fresh, typed: fresh.values }),
        saved: (stored, sent) =>
            setForm((now) => {
                if (equal(now.typed, sent)) {
                    return { base: stored, typed: stored.values };
                }

                // Typed on while it was sent: that typing stands on the stored values only when
                // the server stored exactly what was sent.
                return equal(stored.values, sent)
                    ? { base: stored, typed: now.typed }
                    : now;
            }),
        rebase: (record) =>
            setForm((now) => ({ base: record, typed: now.typed })),
    };
}

/** The words for an outdated form, with the way out. */
export function ChangedElsewhere({
    title,
    onReload,
    className,
}: {
    /** The first line; the general sentence when none is given. */
    title?: string;
    onReload: () => void;
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <Alert
            tone="warning"
            title={title ?? t('admin_common.changed_elsewhere.title')}
            announce
            className={className}
        >
            <div className="flex flex-col items-start gap-2">
                {t('admin_common.changed_elsewhere.body')}
                <Button variant="secondary" size="sm" onClick={onReload}>
                    {t('admin_common.changed_elsewhere.reload')}
                </Button>
            </div>
        </Alert>
    );
}
