// A version against the version in use (plan-WP-09 decision 21): added, removed and changed
// entries by natural key, each changed field with its old and new value. Shown before submit and
// before publish. Column names are the kind's words.
import { GitCompareArrows } from 'lucide-react';
import type { ReactNode } from 'react';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { RuleEntryChange, RuleSetKindProp } from '@/types/admin-pages';
import { cellText, columnWord } from './rule-words';

type Cells = Record<string, string | number | boolean | null>;

function Part({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <h2 className="text-title text-text-primary">{title}</h2>
            {children}
        </section>
    );
}

const cellClass =
    'border-b border-border-default px-3 py-2 text-left align-top';

function EntryList({ kind, rows }: { kind: RuleSetKindProp; rows: Cells[] }) {
    const { t } = useI18n();
    const keys = [...new Set(rows.flatMap((row) => Object.keys(row)))];

    if (rows.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('admin_common.none')}
            </p>
        );
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full border-collapse text-body text-text-primary">
                <thead>
                    <tr>
                        {keys.map((key) => (
                            <th
                                key={key}
                                scope="col"
                                className={`${cellClass} text-label text-text-secondary`}
                            >
                                {columnWord(t, kind, key)}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, index) => (
                        <tr key={index}>
                            {keys.map((key) => (
                                <td key={key} className={cellClass}>
                                    {cellText(t, row[key])}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function ChangeList({
    kind,
    changed,
}: {
    kind: RuleSetKindProp;
    changed: RuleEntryChange[];
}) {
    const { t } = useI18n();

    if (changed.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('admin_common.none')}
            </p>
        );
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full border-collapse text-body text-text-primary">
                <thead>
                    <tr>
                        <th
                            scope="col"
                            className={`${cellClass} text-label text-text-secondary`}
                        >
                            {t('admin_rules.diff.entry')}
                        </th>
                        <th
                            scope="col"
                            className={`${cellClass} text-label text-text-secondary`}
                        >
                            {t('admin_rules.diff.field')}
                        </th>
                        <th
                            scope="col"
                            className={`${cellClass} text-label text-text-secondary`}
                        >
                            {t('admin_rules.diff.old')}
                        </th>
                        <th
                            scope="col"
                            className={`${cellClass} text-label text-text-secondary`}
                        >
                            {t('admin_rules.diff.new')}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {changed.flatMap((change) =>
                        change.fields.map((field, index) => (
                            <tr key={`${change.naturalKey}-${field.field}`}>
                                <td className={`${cellClass} font-mono`}>
                                    {index === 0 ? change.naturalKey : ''}
                                </td>
                                <td className={cellClass}>
                                    {columnWord(t, kind, field.field)}
                                </td>
                                <td className={`${cellClass} text-text-danger`}>
                                    {cellText(t, field.old)}
                                </td>
                                <td
                                    className={`${cellClass} text-text-success`}
                                >
                                    {cellText(t, field.new)}
                                </td>
                            </tr>
                        )),
                    )}
                </tbody>
            </table>
        </div>
    );
}

export function VersionDiff({
    kind,
    added,
    removed,
    changed,
}: {
    kind: RuleSetKindProp;
    added: Cells[];
    removed: Cells[];
    changed: RuleEntryChange[];
}) {
    const { t } = useI18n();

    if (added.length === 0 && removed.length === 0 && changed.length === 0) {
        return (
            <StateBlock
                kind="empty"
                icon={GitCompareArrows}
                title={t('admin_rules.diff.same_title')}
                message={t('admin_rules.diff.same_message')}
            />
        );
    }

    return (
        <div className="flex flex-col gap-6">
            <Part title={t('admin_rules.diff.added', { count: added.length })}>
                <EntryList kind={kind} rows={added} />
            </Part>
            <Part
                title={t('admin_rules.diff.removed', { count: removed.length })}
            >
                <EntryList kind={kind} rows={removed} />
            </Part>
            <Part
                title={t('admin_rules.diff.changed', { count: changed.length })}
            >
                <ChangeList kind={kind} changed={changed} />
            </Part>
        </div>
    );
}
