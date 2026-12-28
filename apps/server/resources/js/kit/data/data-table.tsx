// DataTable 51:871 / 51:1008 (plan-WP-06 decision 24, R6): server-driven only. It shows the
// ListQuery envelope it is given and changes the list only through the URL (sort, filter[...],
// page, limit) with one router.get per change and `only: [prop]`. It never sorts, filters or
// pages rows in the browser and never asks for more than 100 rows.
// States: filled, empty, no match (with "Clear filters"), loading (prop not there yet),
// busy (old rows stay, aria-busy, progress line), error with Retry, the server's list error.
// Below 768 px rows become stacked cards showing the `priority` columns.
import { Link } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Download,
    SearchX,
} from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { ErrorPage } from '@/kit/feedback/error-page';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import type { CheckedState } from '@/kit/forms/checkbox';
import { Select } from '@/kit/forms/select';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { BulkActionBar } from './bulk-action-bar';
import { FilterBar } from './filter-bar';
import type { FilterDef } from './filter-bar';
import { isPageMeta } from './list-query';
import type { Paginated } from './list-query';
import { LoadMore, Pagination } from './pagination';
import { useCursorList, useListVisit, useNarrow } from './use-list';

export type { FilterDef } from './filter-bar';

export type Column<T> = {
    key: string;
    /** Already translated header text. */
    header: string;
    /** The cell content. Text is escaped by React; never pass markup strings. */
    cell: (row: T) => ReactNode;
    /** The ListQuery sort column; only these headers sort. */
    sortKey?: string;
    align?: 'start' | 'center' | 'end';
    /** Shown on narrow-screen cards, lowest first (1 = the card title). */
    priority?: number;
    /** On a card the line of a row that has nothing here is left out. In the table the cell says it itself. */
    isEmpty?: (row: T) => boolean;
    /** On a card the value stands under its header, over the whole width: for words that may not break, as a phone number. */
    ownLine?: boolean;
};

export type DataTableSelection = {
    selected: string[];
    onChange: (ids: string[]) => void;
    /** Buttons of the bulk action bar (they act on `selected`). */
    actions?: ReactNode;
};

export type DataTableProps<T> = {
    /** The Inertia prop that holds `data`; only this prop is reloaded. */
    prop: string;
    /** The ListQuery envelope; undefined while a deferred prop loads. */
    data: Paginated<T> | undefined;
    columns: Column<T>[];
    caption: string;
    captionHidden?: boolean;
    getRowId: (row: T) => string;
    /** Words that name a row for its checkbox ("Select Farid Ahmed"). */
    rowLabel?: (row: T) => string;
    filters?: FilterDef[];
    /** Extra filter controls (date range, "More filters"). */
    filterExtras?: ReactNode;
    selection?: DataTableSelection;
    isRowDisabled?: (row: T) => boolean;
    /** Makes the first cell a link to the row's page. */
    rowHref?: (row: T) => string;
    /** A module's export route (export jobs are WP-24). */
    exportHref?: string;
    empty?: { title?: string; message?: string; action?: ReactNode };
    className?: string;
};

const alignClass = {
    start: 'text-left',
    center: 'text-center',
    end: 'text-right',
} as const;

function sortOf(
    sort: string | undefined,
    key: string,
): 'ascending' | 'descending' | 'none' {
    if (sort === key) {
        return 'ascending';
    }

    return sort === `-${key}` ? 'descending' : 'none';
}

/**
 * The box around the table. While the table is wider than its place the box scrolls, and then it
 * can take the keyboard focus (a region with the name of the table); a table that fits is no stop.
 */
export function ScrollBox({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [scrolls, setScrolls] = useState(false);

    useLayoutEffect(() => {
        const box = ref.current;

        if (!box) {
            return;
        }

        const measure = () => setScrolls(box.scrollWidth > box.clientWidth + 1);
        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        // The place gets narrower (the box), or new rows make the table wider (its child).
        const observer = new ResizeObserver(measure);
        observer.observe(box);

        if (box.firstElementChild) {
            observer.observe(box.firstElementChild);
        }

        return () => observer.disconnect();
    }, []);

    return (
        <div
            ref={ref}
            role={scrolls ? 'region' : undefined}
            aria-label={scrolls ? label : undefined}
            tabIndex={scrolls ? 0 : undefined}
            className="overflow-x-auto"
        >
            {children}
        </div>
    );
}

export function DataTable<T>({
    prop,
    data,
    columns,
    caption,
    captionHidden = false,
    getRowId,
    rowLabel,
    filters = [],
    filterExtras,
    selection,
    isRowDisabled,
    rowHref,
    exportHref,
    empty,
    className,
}: DataTableProps<T>) {
    const { t } = useI18n();
    const narrow = useNarrow();
    const allowed = {
        filters: filters.map((def) => def.name),
        sorts: columns.flatMap((column) =>
            column.sortKey ? [column.sortKey] : [],
        ),
    };
    const list = useListVisit(prop, allowed, data);
    const cursor = useCursorList(prop, data, allowed);
    const { state } = list;

    const pageMeta =
        data !== undefined && isPageMeta(data.meta) ? data.meta : null;
    const pageMode = pageMeta !== null;
    const rows = pageMode && data ? data.data : cursor.rows;
    const filtersOn = Object.keys(state.filters).some((name) =>
        allowed.filters.includes(name),
    );
    const clearFilters = () =>
        list.visit({
            filters: Object.fromEntries(
                allowed.filters.map((name) => [name, null]),
            ),
        });
    const currentSort =
        state.sort && allowed.sorts.includes(state.sort.replace(/^-/, ''))
            ? state.sort
            : undefined;

    const toggleSort = (key: string) => {
        const now = sortOf(currentSort, key);
        list.visit({
            sort: now === 'none' ? key : now === 'ascending' ? `-${key}` : null,
        });
    };

    const selectable = selection !== undefined;
    const selectableIds = rows
        .filter((row) => !isRowDisabled?.(row))
        .map(getRowId);
    const selectedOnPage = selectableIds.filter((id) =>
        selection?.selected.includes(id),
    );
    const headerChecked: CheckedState =
        selectedOnPage.length === 0
            ? false
            : selectedOnPage.length === selectableIds.length
              ? true
              : 'indeterminate';
    const toggleAll = (checked: CheckedState) => {
        if (!selection) {
            return;
        }
        const others = selection.selected.filter(
            (id) => !selectableIds.includes(id),
        );
        selection.onChange(
            checked === true ? [...others, ...selectableIds] : others,
        );
    };
    const toggleRow = (id: string, checked: CheckedState) => {
        if (!selection) {
            return;
        }
        selection.onChange(
            checked === true
                ? [...selection.selected.filter((s) => s !== id), id]
                : selection.selected.filter((s) => s !== id),
        );
    };

    const firstCell = (row: T, column: Column<T>) => {
        const content = column.cell(row);
        const href = rowHref?.(row);

        return href ? (
            <Link
                href={href}
                className="text-text-link underline-offset-2 hover:underline"
            >
                {content}
            </Link>
        ) : (
            content
        );
    };

    const rowCheckbox = (row: T) => {
        const id = getRowId(row);
        const label = rowLabel?.(row) ?? id;

        return (
            <Checkbox
                label={
                    <span className="sr-only">
                        {t('data.table.select_row', { label })}
                    </span>
                }
                checked={selection?.selected.includes(id) ?? false}
                disabled={isRowDisabled?.(row) ?? false}
                onCheckedChange={(checked) => toggleRow(id, checked)}
            />
        );
    };

    let body: ReactNode;

    if (list.listError) {
        body = (
            <div className="flex flex-col items-center pb-8">
                <StateBlock kind="error" message={list.listError} />
                <Button
                    variant="secondary"
                    onClick={() =>
                        list.visit({
                            sort: null,
                            filters: Object.fromEntries(
                                allowed.filters.map((name) => [name, null]),
                            ),
                        })
                    }
                >
                    {t('data.table.clear_filters')}
                </Button>
            </div>
        );
    } else if (list.forbidden) {
        body = <ErrorPage status={403} compact />;
    } else if (list.failed) {
        body = (
            <StateBlock
                kind="error"
                onRetry={list.retry}
                retrying={list.busy}
            />
        );
    } else if (data === undefined) {
        body = <StateBlock kind="loading" rows={5} />;
    } else if (rows.length === 0) {
        body = filtersOn ? (
            <StateBlock
                kind="empty"
                icon={SearchX}
                title={t('data.table.no_match.title')}
                message={t('data.table.no_match.message')}
                action={
                    <Button variant="secondary" onClick={clearFilters}>
                        {t('data.table.clear_filters')}
                    </Button>
                }
            />
        ) : (
            <StateBlock
                kind="empty"
                title={empty?.title}
                message={empty?.message}
                action={empty?.action}
            />
        );
    } else if (narrow) {
        const shown = [...columns]
            .filter((column) => column.priority !== undefined)
            .sort((a, b) => (a.priority ?? 0) - (b.priority ?? 0));
        const cardColumns = shown.length > 0 ? shown : columns.slice(0, 3);
        const sortable = columns.filter((column) => column.sortKey);

        body = (
            <div className="flex flex-col gap-3 p-3">
                {sortable.length > 0 ? (
                    <Select
                        aria-label={t('data.table.sort_by')}
                        placeholder={false}
                        value={currentSort ?? ''}
                        onChange={(event) =>
                            list.visit({ sort: event.target.value || null })
                        }
                        options={[
                            { value: '', label: t('data.table.sort_default') },
                            ...sortable.flatMap((column) => [
                                {
                                    value: column.sortKey as string,
                                    label: t('data.table.sort_asc', {
                                        column: column.header,
                                    }),
                                },
                                {
                                    value: `-${column.sortKey}`,
                                    label: t('data.table.sort_desc', {
                                        column: column.header,
                                    }),
                                },
                            ]),
                        ]}
                    />
                ) : null}
                <ul
                    aria-label={caption}
                    aria-busy={list.busy}
                    className="flex flex-col gap-2"
                >
                    {rows.map((row) => {
                        const [title, ...rest] = cardColumns;
                        const disabled = isRowDisabled?.(row) ?? false;

                        return (
                            <li
                                key={getRowId(row)}
                                className={cn(
                                    'flex gap-3 rounded-md border border-border-default bg-surface-card p-3 shadow-card',
                                    disabled && 'text-text-disabled',
                                )}
                            >
                                {selectable ? rowCheckbox(row) : null}
                                <div className="flex min-w-0 flex-1 flex-col gap-1">
                                    <div className="text-body-strong text-text-primary">
                                        {firstCell(row, title)}
                                    </div>
                                    {rest.length > 0 ? (
                                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body">
                                            {rest
                                                .filter(
                                                    (column) =>
                                                        !column.isEmpty?.(row),
                                                )
                                                .map((column) => (
                                                    <div
                                                        key={column.key}
                                                        className="contents"
                                                    >
                                                        <dt
                                                            className={cn(
                                                                'text-text-secondary',
                                                                column.ownLine &&
                                                                    'col-span-2',
                                                            )}
                                                        >
                                                            {column.header}
                                                        </dt>
                                                        <dd
                                                            className={cn(
                                                                'text-text-primary',
                                                                column.ownLine &&
                                                                    'col-span-2',
                                                            )}
                                                        >
                                                            {column.cell(row)}
                                                        </dd>
                                                    </div>
                                                ))}
                                        </dl>
                                    ) : null}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            </div>
        );
    } else {
        body = (
            <ScrollBox label={caption}>
                <table
                    aria-busy={list.busy}
                    className="w-full border-collapse text-body"
                >
                    <caption
                        className={cn(
                            'px-4 py-3 text-left text-h2 text-text-primary',
                            captionHidden && 'sr-only',
                        )}
                    >
                        {caption}
                    </caption>
                    <thead className="bg-surface-sunken">
                        <tr>
                            {selectable ? (
                                <th scope="col" className="w-12 px-3">
                                    <Checkbox
                                        label={
                                            <span className="sr-only">
                                                {t('data.table.select_all')}
                                            </span>
                                        }
                                        checked={headerChecked}
                                        disabled={selectableIds.length === 0}
                                        onCheckedChange={toggleAll}
                                    />
                                </th>
                            ) : null}
                            {columns.map((column) => {
                                const align =
                                    alignClass[column.align ?? 'start'];

                                if (!column.sortKey) {
                                    return (
                                        <th
                                            key={column.key}
                                            scope="col"
                                            className={cn(
                                                'h-11 px-4 text-label text-text-secondary',
                                                align,
                                            )}
                                        >
                                            {column.header}
                                        </th>
                                    );
                                }

                                const sort = sortOf(
                                    currentSort,
                                    column.sortKey,
                                );
                                const key = column.sortKey;

                                return (
                                    <th
                                        key={column.key}
                                        scope="col"
                                        aria-sort={sort}
                                        className={cn(
                                            'h-11 px-2 text-label text-text-secondary',
                                            align,
                                        )}
                                    >
                                        <button
                                            type="button"
                                            onClick={() => toggleSort(key)}
                                            className={cn(
                                                'inline-flex min-h-9 items-center gap-1 rounded-sm px-2 hover:bg-surface-card hover:text-text-primary',
                                                sort !== 'none' &&
                                                    'text-text-primary',
                                            )}
                                        >
                                            {column.header}
                                            <Icon
                                                icon={
                                                    sort === 'ascending'
                                                        ? ArrowUp
                                                        : sort === 'descending'
                                                          ? ArrowDown
                                                          : ArrowUpDown
                                                }
                                                size="sm"
                                            />
                                        </button>
                                    </th>
                                );
                            })}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => {
                            const id = getRowId(row);
                            const disabled = isRowDisabled?.(row) ?? false;
                            const selected =
                                selection?.selected.includes(id) ?? false;

                            return (
                                <tr
                                    key={id}
                                    aria-selected={
                                        selectable ? selected : undefined
                                    }
                                    aria-disabled={disabled || undefined}
                                    className={cn(
                                        'h-14 border-t border-border-default transition-colors motion-reduce:transition-none',
                                        selected
                                            ? 'bg-surface-primary-subtle'
                                            : 'hover:bg-surface-sunken',
                                        disabled && 'text-text-disabled',
                                    )}
                                >
                                    {selectable ? (
                                        <td className="px-3">
                                            {rowCheckbox(row)}
                                        </td>
                                    ) : null}
                                    {columns.map((column, index) => (
                                        <td
                                            key={column.key}
                                            className={cn(
                                                'px-4 py-2',
                                                alignClass[
                                                    column.align ?? 'start'
                                                ],
                                            )}
                                        >
                                            {index === 0
                                                ? firstCell(row, column)
                                                : column.cell(row)}
                                        </td>
                                    ))}
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </ScrollBox>
        );
    }

    const showFooter =
        data !== undefined &&
        rows.length > 0 &&
        !list.failed &&
        !list.listError;

    return (
        <div className={cn('flex flex-col gap-3', className)}>
            {filters.length > 0 || exportHref ? (
                <div className="flex flex-wrap items-center gap-2">
                    {filters.length > 0 ? (
                        <FilterBar
                            className="flex-1"
                            filters={filters}
                            values={state.filters}
                            onChange={(name, value) =>
                                list.visit({ filters: { [name]: value } })
                            }
                            onClear={clearFilters}
                        >
                            {filterExtras}
                        </FilterBar>
                    ) : null}
                    {exportHref ? (
                        <Button variant="secondary" size="sm" asChild>
                            <a href={exportHref} className="ml-auto">
                                <Icon icon={Download} size="sm" />
                                {t('data.table.export')}
                            </a>
                        </Button>
                    ) : null}
                </div>
            ) : null}
            {selectable ? (
                <BulkActionBar
                    count={selection.selected.length}
                    onClear={() => selection.onChange([])}
                >
                    {selection.actions}
                </BulkActionBar>
            ) : null}
            <div className="relative overflow-hidden rounded-md border border-border-default bg-surface-card">
                {list.busy ? (
                    <>
                        <span
                            aria-hidden
                            className="absolute inset-x-0 top-0 h-0.5 animate-pulse bg-surface-primary motion-reduce:animate-none"
                        />
                        <p className="sr-only">{t('data.table.updating')}</p>
                    </>
                ) : null}
                {body}
                {showFooter && pageMeta ? (
                    <Pagination
                        className="border-t border-border-default"
                        meta={pageMeta}
                        label={t('data.pagination.label_for', { caption })}
                        onPage={(page) => list.visit({ page })}
                        onLimit={(limit) => list.visit({ limit })}
                    />
                ) : null}
                {showFooter && !pageMode && cursor.hasMore ? (
                    <LoadMore
                        className="border-t border-border-default"
                        onClick={cursor.loadMore}
                        loading={cursor.loadingMore}
                        failed={cursor.moreFailed}
                    />
                ) : null}
            </div>
        </div>
    );
}
