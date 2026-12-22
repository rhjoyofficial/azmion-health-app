// The list plumbing of an Account page with a `Paginated<T>` prop (plan-WP-06 decision 24, R6).
// The server filters, orders and pages; this only asks for the next page through the kit's list
// hooks (one router.get with the ListQuery names and `only: [prop]`). Page mode shows the kit
// Pagination when there is more than one page; cursor mode shows "Load more".
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { isPageMeta } from '@/kit/data/list-query';
import type { ListChange, ListState, Paginated } from '@/kit/data/list-query';
import { Pagination } from '@/kit/data/pagination';
import { useCursorList, useListVisit } from '@/kit/data/use-list';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

const NONE: readonly string[] = [];

export function useAccountList<T>(
    /** The name of the page prop that holds the list (`only: [prop]`). */
    prop: string,
    data: Paginated<T>,
    /** The filters and sorts this list declares; anything else is never sent. */
    allowed: { filters?: readonly string[]; sorts?: readonly string[] } = {},
): {
    rows: T[];
    /**
     * What the rows show, from the page URL. Not the page's own `filters` prop: a list visit asks
     * for `only: [prop]`, so that prop keeps its old value.
     */
    state: ListState;
    /** Changes a filter, the page or the size: one visit, the URL keeps the state. */
    visit: (change: ListChange) => void;
    busy: boolean;
    /** The last visit failed on the rows shown: say so and offer `retry`. */
    failed: boolean;
    retry: () => void;
    /** The pager under the rows: null when there is nothing more to ask for. */
    footer: ReactNode;
} {
    const { t } = useI18n();
    const rules = {
        filters: allowed.filters ?? NONE,
        sorts: allowed.sorts ?? NONE,
    };
    const list = useListVisit(prop, rules, data);
    const more = useCursorList(prop, data, rules);
    const meta = data.meta;
    let footer: ReactNode = null;

    if (isPageMeta(meta)) {
        if (meta.last_page > 1) {
            footer = (
                <Pagination
                    meta={meta}
                    onPage={(page) => list.visit({ page })}
                    onLimit={(limit) => list.visit({ limit })}
                    className="px-0"
                />
            );
        }
    } else if (more.hasMore || more.moreFailed) {
        footer = (
            <div className="flex flex-col items-start gap-3">
                {more.moreFailed ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('data.pagination.load_more_failed')}
                    />
                ) : null}
                {more.hasMore ? (
                    <Button
                        variant="secondary"
                        loading={more.loadingMore}
                        onClick={more.loadMore}
                    >
                        {t('data.pagination.load_more')}
                    </Button>
                ) : null}
            </div>
        );
    }

    return {
        rows: isPageMeta(meta) ? data.data : more.rows,
        state: list.state,
        visit: list.visit,
        busy: list.busy,
        failed: list.failed,
        retry: list.retry,
        footer,
    };
}
