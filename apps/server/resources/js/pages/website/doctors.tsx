// WB-04: the doctor list of the public website (plan-WP-10 decisions 8, 27, 28; lead decisions T2, G9).
// The server decides the order and the page; the address holds the search, the filters and the
// cursor. While another state of the list is on its way the cards give way to grey ones; when it
// cannot be fetched the page says so and offers the same visit again.
import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, SearchX, Stethoscope } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DoctorCard } from '@/kit/display/doctor-card';
import { Skeleton } from '@/kit/feedback/skeleton';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { SampleDataRibbon } from '@/kit/navigation/bars';
import { DoctorFilters, doctorQuery } from '@/site/doctor-filters';
import type { DoctorQuery, ListVisit } from '@/site/doctor-filters';
import { doctorCardLink } from '@/site/doctor-strip';
import { useListFocus } from '@/site/list-focus';
import { SiteShell } from '@/site/site-shell';
import type { SiteDoctorsPageProps } from '@/types/site-pages';

/** As many columns as fit; the width of a card grows with the text. */
const grid =
    'grid gap-4 grid-cols-[repeat(auto-fill,minmax(min(100%,17rem),1fr))]';

export default function Doctors({
    site,
    seo,
    doctors,
    listHref,
    filters,
    options,
    availableDays,
    previousCursor,
    nextCursor,
}: SiteDoctorsPageProps) {
    const { t } = useI18n();
    const {
        target,
        asked: listAsked,
        cancelled,
        failed,
    } = useListFocus<HTMLHeadingElement>();
    const [state, setState] = useState<{
        phase: 'ready' | 'loading' | 'failed';
        query: DoctorQuery;
    }>({ phase: 'ready', query: {} });
    const visit = (query: DoctorQuery): ListVisit => {
        const fail = (): false => {
            setState({ phase: 'failed', query });
            failed();

            // The page has its own words; the box of Inertia stays closed.
            return false;
        };

        return {
            onStart: () => {
                listAsked();
                setState({ phase: 'loading', query });
            },
            onCancel: cancelled,
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () =>
                setState((now) =>
                    now.phase === 'loading' ? { ...now, phase: 'ready' } : now,
                ),
        };
    };
    const search = (query: DoctorQuery) =>
        router.get(listHref, query, visit(query));
    const asked = Object.keys(doctorQuery(filters)).length > 0;
    // Nothing to search in yet: the page says so, without a form that can find nobody.
    const beingPrepared = doctors.length === 0 && !asked;
    const pages = [
        { cursor: previousCursor, rel: 'prev', word: 'site.doctors.previous' },
        { cursor: nextCursor, rel: 'next', word: 'site.doctors.next' },
    ] as const;

    const list = (
        <section
            aria-labelledby="doctor-list-heading"
            className="flex min-w-0 flex-col gap-4"
        >
            <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <h2
                    ref={target}
                    id="doctor-list-heading"
                    tabIndex={-1}
                    className="text-h2 text-text-primary outline-none"
                >
                    {t('site.doctors.list_heading')}
                </h2>
                {doctors.length > 0 ? (
                    <p className="text-caption-regular text-text-secondary">
                        {t('site.doctors.order')}
                    </p>
                ) : null}
            </div>
            {state.phase === 'loading' ? (
                <div role="status" aria-busy="true">
                    <span className="sr-only">{t('site.doctors.loading')}</span>
                    <div className={grid}>
                        {Array.from({ length: 6 }, (_, index) => (
                            <Skeleton
                                key={index}
                                variant="card"
                                className="h-56"
                            />
                        ))}
                    </div>
                </div>
            ) : state.phase === 'failed' ? (
                <StateBlock
                    kind="error"
                    title={t('site.doctors.failed')}
                    message={t('site.doctors.failed_hint')}
                    onRetry={() => search(state.query)}
                    className="rounded-lg border border-border-default bg-surface-card"
                />
            ) : doctors.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={SearchX}
                    title={t('site.doctors.no_match')}
                    message={t('site.doctors.no_match_hint')}
                    action={
                        <Button asChild>
                            <Link href={listHref} {...visit({})}>
                                {t('site.doctors.clear_filters')}
                            </Link>
                        </Button>
                    }
                    className="rounded-lg border border-border-default bg-surface-card"
                />
            ) : (
                <>
                    <ul className={grid}>
                        {doctors.map(({ doctor, href }) => (
                            <li key={doctor.id} className="min-w-0">
                                <DoctorCard
                                    doctor={doctor}
                                    href={href}
                                    className={doctorCardLink}
                                />
                            </li>
                        ))}
                    </ul>
                    {previousCursor === null && nextCursor === null ? null : (
                        <nav
                            aria-label={t('site.doctors.pages')}
                            className="flex flex-wrap justify-between gap-3 pt-2 max-md:flex-col"
                        >
                            {pages.map(({ cursor, rel, word }) => {
                                if (cursor === null) {
                                    return null;
                                }
                                const query = doctorQuery(filters, { cursor });

                                return (
                                    <Button
                                        key={rel}
                                        asChild
                                        variant="secondary"
                                        className={
                                            rel === 'next' ? 'md:ml-auto' : ''
                                        }
                                    >
                                        <Link
                                            href={listHref}
                                            data={query}
                                            rel={rel}
                                            {...visit(query)}
                                        >
                                            {rel === 'prev' ? (
                                                <Icon icon={ChevronLeft} />
                                            ) : null}
                                            {t(word)}
                                            {rel === 'next' ? (
                                                <Icon icon={ChevronRight} />
                                            ) : null}
                                        </Link>
                                    </Button>
                                );
                            })}
                        </nav>
                    )}
                </>
            )}
        </section>
    );

    return (
        <SiteShell frame={site} banner={<SampleDataRibbon />}>
            <Head title={seo.title} />
            <div className="mx-auto flex w-full max-w-[90rem] flex-col gap-8 px-30 pt-12 pb-18 max-xl:px-6 max-md:gap-6 max-md:px-4 max-md:pt-6 max-md:pb-10">
                <div className="flex flex-col gap-2">
                    <h1 className="text-h1 break-words text-text-primary">
                        {t('site.doctors.heading')}
                    </h1>
                    <p className="max-w-prose text-body text-text-secondary">
                        {t('site.doctors.intro')}
                    </p>
                </div>
                {beingPrepared ? (
                    <StateBlock
                        kind="empty"
                        icon={Stethoscope}
                        title={t('site.doctors.being_prepared')}
                        message={t('site.doctors.being_prepared_hint')}
                        className="rounded-lg border border-border-default bg-surface-card"
                    />
                ) : (
                    <DoctorFilters
                        listHref={listHref}
                        filters={filters}
                        options={options}
                        availableDays={availableDays}
                        visit={visit}
                        onSearch={search}
                    >
                        {list}
                    </DoctorFilters>
                )}
            </div>
        </SiteShell>
    );
}
