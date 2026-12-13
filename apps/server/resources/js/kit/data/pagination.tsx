// Pagination 51:1009: "Showing 1 to 20 of 248", rows per page, page buttons with gaps. And the
// cursor-mode "Load more" button. Sizes never go above the server ceiling of 100.
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import { Select } from '@/kit/forms/select';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { MAX_LIMIT, PAGE_SIZES } from './list-query';
import type { PageMeta } from './list-query';

/** 1 ... p-1 p p+1 ... last; "gap" marks a jump. */
export function pageWindow(page: number, last: number): (number | 'gap')[] {
    const wanted = new Set([1, last, page - 1, page, page + 1]);
    const pages = [...wanted]
        .filter((p) => p >= 1 && p <= last)
        .sort((a, b) => a - b);
    const out: (number | 'gap')[] = [];

    pages.forEach((p, index) => {
        if (index > 0 && p - pages[index - 1] > 1) {
            out.push(p - pages[index - 1] === 2 ? p - 1 : 'gap');
        }
        out.push(p);
    });

    return out;
}

export function Pagination({
    meta,
    onPage,
    onLimit,
    label,
    className,
}: {
    meta: PageMeta;
    onPage: (page: number) => void;
    onLimit: (limit: number) => void;
    /** The page-links landmark's name; a page with two tables names each after its table. */
    label?: string;
    className?: string;
}) {
    const { t } = useI18n();
    const { page, limit, total, last_page: last } = meta;
    const from = total === 0 ? 0 : (page - 1) * limit + 1;
    const to = Math.min(page * limit, total);
    const sizes = [...new Set<number>([...PAGE_SIZES, limit])]
        .filter((size) => size <= MAX_LIMIT)
        .sort((a, b) => a - b);

    return (
        <div
            className={cn(
                'flex flex-wrap items-center justify-between gap-3 px-4 py-3',
                className,
            )}
        >
            <p className="text-body text-text-secondary">
                {total === 0
                    ? null
                    : t('data.pagination.summary', { from, to, total })}
            </p>
            <div className="flex flex-wrap items-center gap-3">
                <Select
                    aria-label={t('data.pagination.per_page')}
                    className="w-auto"
                    placeholder={false}
                    value={String(limit)}
                    onChange={(event) => onLimit(Number(event.target.value))}
                    options={sizes.map((size) => ({
                        value: String(size),
                        label: t('data.pagination.per_page_option', {
                            count: size,
                        }),
                    }))}
                />
                <nav aria-label={label ?? t('data.pagination.label')}>
                    <ul className="flex items-center gap-1">
                        <li>
                            <IconButton
                                icon={ChevronLeft}
                                label={t('data.pagination.previous')}
                                variant="ghost"
                                tooltip={false}
                                disabled={page <= 1}
                                onClick={() => onPage(page - 1)}
                            />
                        </li>
                        {pageWindow(page, last).map((item, index) =>
                            item === 'gap' ? (
                                <li
                                    key={`gap-${index}`}
                                    aria-hidden
                                    className="px-1 text-body text-text-secondary"
                                >
                                    ...
                                </li>
                            ) : (
                                <li key={item}>
                                    <PageButton
                                        page={item}
                                        current={item === page}
                                        onPage={onPage}
                                    />
                                </li>
                            ),
                        )}
                        <li>
                            <IconButton
                                icon={ChevronRight}
                                label={t('data.pagination.next')}
                                variant="ghost"
                                tooltip={false}
                                disabled={page >= last}
                                onClick={() => onPage(page + 1)}
                            />
                        </li>
                    </ul>
                </nav>
            </div>
        </div>
    );
}

function PageButton({
    page,
    current,
    onPage,
}: {
    page: number;
    current: boolean;
    onPage: (page: number) => void;
}) {
    const { t, digits, grouping } = useI18n();

    return (
        <button
            type="button"
            aria-label={t('data.pagination.page', { page })}
            aria-current={current ? 'page' : undefined}
            onClick={() => (current ? undefined : onPage(page))}
            className={cn(
                'inline-flex min-h-9 min-w-9 items-center justify-center rounded-sm px-2 text-label transition-colors motion-reduce:transition-none',
                current
                    ? 'bg-surface-primary text-text-on-primary'
                    : 'text-text-primary hover:bg-surface-sunken',
            )}
        >
            {formatNumber(page, { digits, grouping })}
        </button>
    );
}

/** Cursor mode (51:1009 variant): one button that asks for the next page. */
export function LoadMore({
    onClick,
    loading,
    failed,
    className,
}: {
    onClick: () => void;
    loading: boolean;
    failed: boolean;
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <div
            className={cn(
                'flex flex-col items-center gap-2 px-4 py-3',
                className,
            )}
        >
            {failed ? (
                <p
                    role="alert"
                    className="text-caption-regular text-text-danger"
                >
                    {t('data.pagination.load_more_failed')}
                </p>
            ) : null}
            <Button variant="secondary" loading={loading} onClick={onClick}>
                {t('data.pagination.load_more')}
            </Button>
        </div>
    );
}
