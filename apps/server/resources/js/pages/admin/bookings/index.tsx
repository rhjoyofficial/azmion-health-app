// AD-15, the office list (plan-WP-12 decisions 31 and 46): the bookings of a day, the call list of
// patients whose doctor cannot come, and a search by booking number or phone. No frame of it is drawn,
// so it is built from the kit. What is searched for stands in no address: it travels in a header, and
// this page keeps it in the encrypted history of the browser so that "Back" shows the same list.
import { Link, router, usePage, useRemember } from '@inertiajs/react';
import { CalendarDays, PhoneCall, Search } from 'lucide-react';
import { useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { parseListState, toQuery } from '@/kit/data/list-query';
import { LoadMore } from '@/kit/data/pagination';
import { addDays, dhakaDay } from '@/kit/doctors/shift-parts';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';
import { cn } from '@/lib/utils';
import type {
    OfficeBookingRow,
    OfficeBookingsPage,
} from '@/types/booking-pages';
import {
    BookingMarks,
    CallNote,
    Fact,
    WhoToCall,
    useActedByWords,
    useDeadLineToast,
} from './parts';
import { searchHeaders, useOfficeList } from './use-office-list';

const LIST = '/admin/bookings';
const CALLS = `${LIST}?filter[doctor_out]=1`;
const ALLOWED = { filters: ['day', 'status', 'kind', 'doctor_out'], sorts: [] };

const STATES = [
    'pending_payment',
    'confirmed',
    'in_queue',
    'assigned',
    'in_call',
    'completed',
    'cancelled',
    'no_show_patient',
    'no_show_doctor',
    'expired',
] as const;

// Not `report_followup`: a report after a consult is no booking any more (plan-WP-17 decision 39).
const KINDS = [
    'scheduled',
    'instant',
    'follow_up',
    'referral',
    'alert_followup',
] as const;

export default function OfficeBookings({ bookings }: OfficeBookingsPage) {
    const { t } = useI18n();
    const { url, props } = usePage();
    const nextPage = useNextPage();
    const [searched, setSearched] = useRemember<string | null>(
        null,
        'office-bookings-search',
    );
    const heading = useRef<HTMLHeadingElement>(null);
    useDeadLineToast();
    const { filters } = parseListState(url);
    const { choice, isAsking, ask } = useChoice(filters);
    const isCalls = searched === null && filters.doctor_out === '1';
    const headers = searchHeaders(searched);
    const list = useOfficeList(bookings, headers);
    const problem = Object.values(props.errors ?? {})[0];

    const change = (next: Record<string, string>) =>
        router.get(
            LIST,
            toQuery({ path: LIST, filters: next, rest: {} }, ALLOWED),
            nextPage(
                ask(next, {
                    preserveState: true,
                    onSuccess: () => setSearched(null),
                }),
            ),
        );
    const search = (word: string) =>
        router.get(
            LIST,
            {},
            nextPage({
                headers: searchHeaders(word),
                preserveState: true,
                onSuccess: () => {
                    setSearched(word);
                    heading.current?.focus();
                },
            }),
        );

    return (
        <AdminPage
            title={t('booking_office.title')}
            description={t('booking_office.description')}
            activeKey="bookings"
        >
            <Views isCalls={isCalls} />
            {problem === undefined ? null : (
                <Alert tone="danger" title={problem} announce />
            )}
            {isCalls ? (
                <Alert tone="warning" title={t('booking_office.calls.title')}>
                    <p>{t('booking_office.calls.body')}</p>
                    <p>{t('booking_office.calls.logged')}</p>
                </Alert>
            ) : (
                <AdminCard>
                    <SearchForm onSearch={search} />
                    {searched === null ? (
                        <DayFilters filters={choice} onChange={change} />
                    ) : null}
                </AdminCard>
            )}
            <section className="flex flex-col gap-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2
                        ref={heading}
                        tabIndex={-1}
                        className="text-h2 text-text-primary outline-none"
                    >
                        {searched === null
                            ? t('booking_office.list.label')
                            : t('booking_office.search.found')}
                    </h2>
                    {searched === null ? null : (
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => change({})}
                        >
                            {t('booking_office.search.clear')}
                        </Button>
                    )}
                </div>
                {list.rows.length === 0 ? (
                    <Empty
                        kind={
                            searched !== null
                                ? 'search'
                                : isCalls
                                  ? 'calls'
                                  : 'day'
                        }
                    />
                ) : (
                    <ul className="flex flex-col gap-3">
                        {list.rows.map((row) => (
                            <li key={row.url}>
                                <BookingCard
                                    row={row}
                                    headers={headers}
                                    onCalled={list.keepLength}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        // More of the old list would take the place of what was just chosen.
                        loading={list.loading || isAsking}
                        failed={list.failed}
                    />
                ) : null}
            </section>
        </AdminPage>
    );
}

/** By day, or whom to call. */
function Views({ isCalls }: { isCalls: boolean }) {
    const { t } = useI18n();
    const views = [
        { key: 'day', href: LIST, icon: CalendarDays, current: !isCalls },
        { key: 'calls', href: CALLS, icon: PhoneCall, current: isCalls },
    ];

    return (
        <nav
            aria-label={t('booking_office.view.label')}
            className="flex flex-wrap gap-2"
        >
            {views.map(({ key, href, icon: Icon, current }) => (
                <Link
                    key={key}
                    href={href}
                    aria-current={current ? 'page' : undefined}
                    className={cn(
                        'inline-flex min-h-touch items-center gap-2 rounded-md border px-4 text-label',
                        current
                            ? 'border-border-focus bg-surface-primary-subtle text-text-link underline underline-offset-4'
                            : 'border-border-default bg-surface-card text-text-primary',
                    )}
                >
                    <Icon aria-hidden className="size-4 shrink-0" />
                    {t(`booking_office.view.${key}`)}
                </Link>
            ))}
        </nav>
    );
}

function SearchForm({ onSearch }: { onSearch: (word: string) => void }) {
    const { t } = useI18n();
    const [word, setWord] = useState('');
    const [missing, setMissing] = useState(false);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const typed = word.trim();
        setMissing(typed === '');

        if (typed !== '') {
            onSearch(typed);
        }
    };

    return (
        <form
            role="search"
            noValidate
            autoComplete="off"
            onSubmit={submit}
            className="flex flex-wrap items-start gap-3"
        >
            <FormField
                label={t('booking_office.search.label')}
                hint={t('booking_office.search.hint')}
                error={missing ? t('forms.required') : undefined}
                className="min-w-0 flex-1 basis-72"
            >
                {(control) => (
                    <TextInput
                        {...control}
                        type="search"
                        autoComplete="off"
                        maxLength={60}
                        value={word}
                        onChange={(event) => setWord(event.target.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                variant="secondary"
                className="max-sm:w-full sm:mt-7"
            >
                <Search aria-hidden className="size-4" />
                {t('booking_office.search.go')}
            </Button>
        </form>
    );
}

function DayFilters({
    filters,
    onChange,
}: {
    filters: Record<string, string>;
    onChange: (next: Record<string, string>) => void;
}) {
    const { t } = useI18n();
    const [today] = useState(() => dhakaDay(new Date().toISOString()));
    const day = filters.day ?? today;
    const set = (name: string, value: string) =>
        onChange({ ...filters, day, [name]: value });
    const kinds = KINDS.map((kind) => ({
        value: kind,
        label: t(`booking.kind.${kind}`),
    }));
    const states = STATES.map((state) => ({
        value: state,
        label: t(`booking.status.${state}`),
    }));

    return (
        <div className="flex flex-wrap items-end gap-3 border-t border-border-default pt-4">
            <FormField
                label={t('booking_office.filter.day')}
                className="min-w-0 basis-48 max-sm:w-full max-sm:basis-full"
            >
                {(control) => (
                    <DateInput
                        {...control}
                        key={day}
                        defaultValue={day}
                        today={today}
                        onValueChange={({ value }) => {
                            if (value !== null && value !== day) {
                                set('day', value);
                            }
                        }}
                    />
                )}
            </FormField>
            <div className="flex flex-wrap gap-2">
                <Button
                    variant="secondary"
                    onClick={() => set('day', addDays(day, -1))}
                >
                    {t('booking_office.filter.previous')}
                </Button>
                <Button
                    variant="secondary"
                    onClick={() => set('day', addDays(day, 1))}
                >
                    {t('booking_office.filter.next')}
                </Button>
            </div>
            <FormField
                label={t('booking_office.filter.status')}
                className="min-w-0 basis-56 max-sm:basis-full"
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        value={filters.status ?? ''}
                        onChange={(event) => set('status', event.target.value)}
                        options={[
                            {
                                value: '',
                                label: t('booking_office.filter.status_all'),
                            },
                            ...states,
                        ]}
                    />
                )}
            </FormField>
            <FormField
                label={t('booking_office.filter.kind')}
                className="min-w-0 basis-56 max-sm:basis-full"
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        value={filters.kind ?? ''}
                        onChange={(event) => set('kind', event.target.value)}
                        options={[
                            {
                                value: '',
                                label: t('booking_office.filter.kind_all'),
                            },
                            ...kinds,
                        ]}
                    />
                )}
            </FormField>
        </div>
    );
}

function Empty({ kind }: { kind: 'day' | 'calls' | 'search' }) {
    const { t } = useI18n();
    const part = kind === 'search' ? 'search.none' : `empty.${kind}`;

    return (
        <StateBlock
            kind="empty"
            icon={kind === 'search' ? Search : CalendarDays}
            title={t(`booking_office.${part}.title`)}
            message={t(`booking_office.${part}.message`)}
        />
    );
}

function BookingCard({
    row,
    headers,
    onCalled,
}: {
    row: OfficeBookingRow;
    headers: Record<string, string>;
    onCalled: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const actedBy = useActedByWords();
    const name = useRef<HTMLAnchorElement>(null);

    return (
        <article className="flex flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col">
                    <h3 className="text-h3 wrap-anywhere text-text-primary">
                        <Link
                            ref={name}
                            href={row.url}
                            aria-label={`${row.patientName ?? t('booking_office.row.nameless')}. ${t('booking_office.row.open', { number: row.number })}`}
                            className="text-h3 inline-flex min-h-touch items-center text-text-link underline-offset-4 hover:underline"
                        >
                            {row.patientName ??
                                t('booking_office.row.nameless')}
                        </Link>
                    </h3>
                    <p className="text-body-strong text-text-primary">
                        {row.startsAt === null
                            ? t('booking_office.row.no_time')
                            : format.dateTime(row.startsAt)}
                    </p>
                </div>
                <p className="text-body text-text-secondary">{row.number}</p>
            </div>
            <BookingMarks row={row} />
            <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Fact label={t('booking_office.row.doctor')}>
                    {row.doctorName ?? t('booking_office.row.doctor_nameless')}
                </Fact>
                <Fact label={t('booking_office.row.mode')}>
                    {t(`booking.mode.${row.mode}`)}
                </Fact>
                <Fact label={t('booking_office.row.booked_by')}>
                    {actedBy(row.bookedBy)}
                </Fact>
                <Fact label={t('booking_office.row.fee')}>
                    {format.money(row.feeTaka)}
                </Fact>
            </dl>
            <WhoToCall row={row} />
            <CallNote
                row={row}
                headers={headers}
                onCalled={() => {
                    // The button is gone now: the keyboard goes on from the name on this card.
                    name.current?.focus();
                    onCalled();
                }}
            />
        </article>
    );
}
