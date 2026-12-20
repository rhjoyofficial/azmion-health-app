// The entries of the open version (plan-WP-09 decisions 12, 19): one column per field of the
// kind's handler (RuleEntries::columns()), in the page's language, with search and pages from the
// server. While the version is an editable draft each row has Edit and Remove; where the kind
// keeps an order (danger signs, helplines, hospitals) and every entry is on the page, Move up and
// Move down. Bool cells read Yes or No, empty cells "None".
import { ArrowDown, ArrowUp, Pencil, Trash2 } from 'lucide-react';
import { IconButton } from '@/kit/actions/icon-button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import type { Paginated } from '@/kit/data/list-query';
import { useI18n } from '@/kit/i18n/i18n';
import type { RuleEntryColumn, RuleEntryRow } from '@/types/admin-pages';
import { bilingual, cellText } from './rule-words';

export type MoveDirection = 'up' | 'down';

/** The words that name an entry: its first column's value. */
export function entryName(
    columns: RuleEntryColumn[],
    row: RuleEntryRow,
): string {
    const first = columns[0];
    const value = first ? row.values[first.key] : null;

    return value === null || value === undefined ? row.id : String(value);
}

export function EntryTable({
    columns,
    entries,
    reorderable,
    onEdit,
    onDelete,
    onMove,
    prop = 'entries',
}: {
    columns: RuleEntryColumn[];
    entries: Paginated<RuleEntryRow> | undefined;
    /** Move buttons are shown (the kind keeps an order and every entry is on the page). */
    reorderable: boolean;
    onEdit: (row: RuleEntryRow) => void;
    onDelete: (row: RuleEntryRow) => void;
    onMove: (row: RuleEntryRow, direction: MoveDirection) => void;
    prop?: string;
}) {
    const { t, locale } = useI18n();
    const rows = entries?.data ?? [];
    const editable = rows.some((row) => row.updateUrl || row.deleteUrl);

    const fields: Column<RuleEntryRow>[] = columns.map((column, index) => ({
        key: column.key,
        header: bilingual(column.label, locale),
        priority: index < 3 ? index + 1 : undefined,
        align: column.type === 'number' ? 'end' : 'start',
        cell: (row) => (
            <span className={index === 0 ? 'font-mono' : undefined}>
                {cellText(t, row.values[column.key])}
            </span>
        ),
    }));

    const actions: Column<RuleEntryRow> = {
        key: 'actions',
        header: t('admin_rules.entries.actions'),
        align: 'end',
        cell: (row) => {
            const name = entryName(columns, row);
            const position = rows.findIndex((item) => item.id === row.id);

            return (
                // Two by two: four buttons in one narrow column made every row four buttons tall.
                <span className="ml-auto grid w-max grid-cols-2 gap-1">
                    {reorderable ? (
                        <>
                            <IconButton
                                icon={ArrowUp}
                                variant="ghost"
                                label={t('admin_rules.entry.move_up', { name })}
                                disabled={position <= 0}
                                onClick={() => onMove(row, 'up')}
                            />
                            <IconButton
                                icon={ArrowDown}
                                variant="ghost"
                                label={t('admin_rules.entry.move_down', {
                                    name,
                                })}
                                disabled={position === rows.length - 1}
                                onClick={() => onMove(row, 'down')}
                            />
                        </>
                    ) : null}
                    {row.updateUrl ? (
                        <IconButton
                            icon={Pencil}
                            variant="ghost"
                            label={t('admin_rules.entry.edit', { name })}
                            onClick={() => onEdit(row)}
                        />
                    ) : null}
                    {row.deleteUrl ? (
                        <IconButton
                            icon={Trash2}
                            variant="ghost"
                            label={t('admin_rules.entry.remove', { name })}
                            onClick={() => onDelete(row)}
                        />
                    ) : null}
                </span>
            );
        },
    };

    return (
        <DataTable
            prop={prop}
            data={entries}
            columns={editable || reorderable ? [...fields, actions] : fields}
            caption={t('admin_rules.entries.caption')}
            captionHidden
            getRowId={(row) => row.id}
            filters={[
                {
                    kind: 'search',
                    name: 'q',
                    label: t('admin_rules.entries.search'),
                },
            ]}
            empty={{
                title: t('admin_rules.entries.empty.title'),
                message: t('admin_rules.entries.empty.message'),
            }}
        />
    );
}
