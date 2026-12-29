// The search and the topics of the health videos (plan-WP-10 decision 24): a plain GET form with the query names of the
// server, and the topics as buttons in one row that scrolls sideways, "All" first. A new search or topic
// always starts at the first page.
import { Search } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { Button } from '@/kit/actions/button';
import { FilterChip } from '@/kit/forms/filter-chip';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { SiteVideosPageProps } from '@/types/site-videos';

/** What the address of the list carries; what is not asked for is left out. */
export type VideoQuery = { topic?: string; q?: string; cursor?: string };

/** The limits of VideoListRequest. */
const SEARCH_MIN = 2;
const SEARCH_MAX = 60;

export function videoQuery(
    { q, topic }: SiteVideosPageProps['filters'],
    cursor: string | null = null,
): VideoQuery {
    return {
        ...(topic === null ? {} : { topic }),
        ...(q === null ? {} : { q }),
        ...(cursor === null ? {} : { cursor }),
    };
}

export function VideoSearch({
    listHref,
    filters,
    onSearch,
}: Pick<SiteVideosPageProps, 'listHref' | 'filters'> & {
    onSearch: (query: VideoQuery) => void;
}) {
    const { t } = useI18n();

    return (
        <form
            role="search"
            method="get"
            action={listHref}
            className="flex w-full max-w-md items-center gap-2"
            onSubmit={(event) => {
                event.preventDefault();
                const typed = new FormData(event.currentTarget).get('q');
                const q = typeof typed === 'string' ? typed.trim() : '';
                onSearch(videoQuery({ ...filters, q: q === '' ? null : q }));
            }}
        >
            {filters.topic === null ? null : (
                <input type="hidden" name="topic" value={filters.topic} />
            )}
            <div className="min-w-0 flex-1">
                <TextInput
                    // A new search fills the field again, also after "back".
                    key={filters.q}
                    type="search"
                    name="q"
                    aria-label={t('site_videos.search')}
                    placeholder={t('site_videos.search')}
                    defaultValue={filters.q ?? ''}
                    minLength={SEARCH_MIN}
                    maxLength={SEARCH_MAX}
                    enterKeyHint="search"
                    autoComplete="off"
                />
            </div>
            <Button type="submit" variant="secondary" className="px-3">
                <Search aria-hidden className="size-5" />
                <span className="sr-only">{t('common.field.search')}</span>
            </Button>
        </form>
    );
}

export function VideoTopics({
    topics,
    filters,
    onChoose,
}: Pick<SiteVideosPageProps, 'topics' | 'filters'> & {
    onChoose: (query: VideoQuery) => void;
}) {
    const { t } = useI18n();
    const row = useRef<HTMLDivElement>(null);

    // The chosen topic may stand past the edge of a phone.
    useEffect(() => {
        const chosen = row.current?.querySelector<HTMLElement>(
            '[aria-pressed="true"]',
        );
        if (row.current && chosen) {
            row.current.scrollLeft =
                chosen.offsetLeft - row.current.offsetLeft - 48;
        }
    }, [filters.topic]);

    if (topics.length === 0) {
        return null;
    }

    return (
        <div
            ref={row}
            role="group"
            aria-label={t('site_videos.topics_label')}
            className="-mx-1 flex gap-2 overflow-x-auto px-1 py-1"
        >
            {[{ key: null, name: t('site_videos.all_topics') }, ...topics].map(
                ({ key, name }) => (
                    <FilterChip
                        key={key ?? ''}
                        selected={filters.topic === key}
                        onSelectedChange={() =>
                            onChoose(videoQuery({ ...filters, topic: key }))
                        }
                        className="min-h-touch shrink-0 whitespace-nowrap"
                    >
                        {name}
                    </FilterChip>
                ),
            )}
        </div>
    );
}
