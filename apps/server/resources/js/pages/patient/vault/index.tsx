// WB-25 and PA-53, the papers of one person (plan-WP-18 decisions 4, 20, 21 and 41). The filters
// stand in the address; the search word never does, because it can name an illness: the list hook
// sends it as a header and keeps it in memory. What only the own side may know (the shares) comes
// in `own`, which is absent for a caregiver and a family adult.
import { Link } from '@inertiajs/react';
import {
    Activity,
    FilePlus2,
    FolderHeart,
    History,
    SearchX,
    Share2,
} from 'lucide-react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { FilterBar } from '@/kit/data/filter-bar';
import type { FilterDef } from '@/kit/data/filter-bar';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList, useListVisit } from '@/kit/data/use-list';
import { StateBlock } from '@/kit/feedback/state-block';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { VaultFrame } from '@/kit/vault/vault-frame';
import { WithdrawnPapers } from '@/kit/vault/withdrawn';
import type {
    VaultIndexOwnSide,
    VaultIndexPageProps,
    VaultItemRow,
} from '@/types/vault-pages';
import { AlertBanner } from './parts/alert-banner';
import { PaperIcon, uploadKinds, usePaperLine } from './parts/paper';

const ALLOWED = { filters: ['kind', 'from', 'to'], sorts: [] };
const NO_FILTERS = { kind: null, from: null, to: null };

/** A share asks for no PIN, so the list itself says that a doctor can read something (CR-29). */
function ShareLine({ shareLine, sharesUrl }: VaultIndexOwnSide) {
    const { t, digits } = useI18n();

    if (shareLine === null) {
        return null;
    }

    return (
        <section
            aria-label={t('vault_pages.list.shares')}
            className="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg bg-surface-info-subtle p-4"
        >
            <Icon icon={Share2} className="text-text-info" />
            <div className="min-w-0 flex-1 basis-52">
                {shareLine.doctorsNow > 0 ? (
                    <p className="text-body-strong text-text-info">
                        {t('vault_pages.share_line.now', {
                            count: shareLine.doctorsNow,
                        })}
                    </p>
                ) : null}
                {shareLine.lastSharedAt ? (
                    <p className="text-body text-text-info">
                        {t('vault_pages.share_line.last', {
                            date: formatDate(shareLine.lastSharedAt, {
                                digits,
                            }),
                        })}
                    </p>
                ) : null}
            </div>
            <Link
                href={sharesUrl}
                className="inline-flex min-h-touch items-center text-label text-text-info underline underline-offset-4"
            >
                {t('vault_pages.share_line.open')}
            </Link>
        </section>
    );
}

export default function VaultIndex(props: VaultIndexPageProps) {
    const { t, digits } = useI18n();
    const paperLine = usePaperLine();
    const list = useListVisit('items', ALLOWED, props.items, { search: true });
    const papers = useCursorList<VaultItemRow>('items', props.items, ALLOWED, {
        search: list.shownWord,
    });
    const { filters } = list.state;
    const narrowed =
        list.word !== '' || ALLOWED.filters.some((name) => filters[name]);
    const clear = () => list.search('', { filters: NO_FILTERS });
    const clearButton = (
        <Button variant="secondary" onClick={clear}>
            {t('data.table.clear_filters')}
        </Button>
    );
    const bar: FilterDef[] = [
        {
            kind: 'search',
            name: 'search',
            label: t('vault_pages.list.search'),
        },
        {
            kind: 'chips',
            name: 'kind',
            label: t('vault_pages.list.kind'),
            options: [
                { value: '', label: t('vault_pages.list.all') },
                ...uploadKinds.map((kind) => ({
                    value: kind,
                    label: t(`vault_pages.kind.${kind}`),
                })),
            ],
        },
        { kind: 'date', name: 'from', label: t('vault_pages.list.from') },
        { kind: 'date', name: 'to', label: t('vault_pages.list.to') },
    ];

    const body = () => {
        if (list.searchError) {
            return (
                <StateBlock kind="error" title={list.searchError} message="" />
            );
        }

        if (list.listError) {
            return (
                <div className="flex flex-col items-center pb-8">
                    <StateBlock kind="error" message={list.listError} />
                    {clearButton}
                </div>
            );
        }

        if (list.failed) {
            return (
                <StateBlock
                    kind="error"
                    onRetry={list.retry}
                    retrying={list.busy}
                />
            );
        }

        // `YYYY-MM-DD`: the order of the letters is the order of the days.
        if (filters.from && filters.to && filters.from > filters.to) {
            return (
                <StateBlock
                    kind="empty"
                    icon={SearchX}
                    title={t('vault_pages.list.wrong_days')}
                    message={t('vault_pages.list.wrong_days_hint')}
                    action={clearButton}
                />
            );
        }

        if (papers.rows.length === 0) {
            return narrowed ? (
                <StateBlock
                    kind="empty"
                    icon={SearchX}
                    title={t('data.table.no_match.title')}
                    message={t('data.table.no_match.message')}
                    action={clearButton}
                />
            ) : (
                <StateBlock
                    kind="empty"
                    icon={FolderHeart}
                    title={t('vault_pages.list.empty')}
                    message={t(
                        props.addUrl
                            ? 'vault_pages.list.empty_add'
                            : 'vault_pages.list.empty_read',
                    )}
                />
            );
        }

        return (
            <>
                <ul
                    aria-label={t('vault_pages.list.label')}
                    aria-busy={list.busy || undefined}
                    className="grid gap-3 md:grid-cols-2"
                >
                    {papers.rows.map((paper) => (
                        <li key={paper.url} className="min-w-0">
                            <Link
                                href={paper.url}
                                className="flex h-full min-h-touch items-center gap-3 rounded-lg border border-border-default bg-surface-card p-4 transition-colors hover:bg-surface-sunken motion-reduce:transition-none"
                            >
                                <PaperIcon kind={paper.kind} />
                                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span className="text-body-strong break-words text-text-primary">
                                        {paper.title}
                                    </span>
                                    <span className="text-caption-regular text-text-secondary">
                                        {paperLine(paper)}
                                    </span>
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
                {papers.hasMore ? (
                    <LoadMore
                        onClick={papers.loadMore}
                        loading={papers.loadingMore}
                        failed={papers.moreFailed}
                    />
                ) : null}
            </>
        );
    };

    return (
        <VaultFrame
            title={t('vault_pages.title_of', { name: props.personName })}
            documentTitle={t('vault_pages.title')}
            barName={props.barName}
            backUrl={props.familyUrl ?? undefined}
            backLabel={t('vault_pages.back_family')}
            intro={t(
                props.own
                    ? 'vault_pages.list.intro_own'
                    : 'vault_pages.list.intro',
            )}
        >
            <AlertBanner alertUrl={props.alertUrl} />
            <div className="flex flex-wrap items-center gap-3">
                {props.addUrl ? (
                    <Button asChild className={wrapButton}>
                        <Link href={props.addUrl}>
                            <Icon icon={FilePlus2} />
                            {t('vault_pages.list.add')}
                        </Link>
                    </Button>
                ) : null}
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={props.timelineUrl}>
                        <Icon icon={History} />
                        {t('vault_pages.list.timeline')}
                    </Link>
                </Button>
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={props.valuesUrl}>
                        <Icon icon={Activity} />
                        {t('vault_pages.values.title')}
                    </Link>
                </Button>
                {props.own ? (
                    <Button asChild variant="secondary" className={wrapButton}>
                        <Link href={props.own.sharesUrl}>
                            <Icon icon={Share2} />
                            {t('vault_pages.list.shares')}
                        </Link>
                    </Button>
                ) : null}
            </div>
            {props.own ? <ShareLine {...props.own} /> : null}
            <WithdrawnPapers
                title={t('vault_pages.withdrawn.title')}
                why={t('vault_pages.withdrawn.why')}
                lines={(props.own?.withdrawn ?? []).map((paper) =>
                    t('vault_pages.withdrawn.line', {
                        title: paper.title,
                        lab: paper.lab ?? t('vault_pages.withdrawn.lab'),
                        date: formatDate(paper.withdrawnAt, { digits }),
                    }),
                )}
            >
                <p className="text-body">
                    {t('vault_pages.withdrawn.values')}{' '}
                    <Link href={props.valuesUrl} className="underline">
                        {t('vault_pages.withdrawn.open_values')}
                    </Link>
                </p>
            </WithdrawnPapers>
            <FilterBar
                filters={bar}
                values={{ ...filters, search: list.word }}
                onChange={(name, value) =>
                    name === 'search'
                        ? list.search(value ?? '')
                        : list.visit({ filters: { [name]: value } })
                }
                onClear={clear}
            />
            <div className="flex flex-col gap-3">
                <p role="status" className="sr-only">
                    {list.busy ? t('data.table.updating') : ''}
                </p>
                {body()}
            </div>
        </VaultFrame>
    );
}
