// PA-21 and WB-04 inside the booking: the shared directory for the person in the address. The word that
// is searched and the field of medicine say something about that person, so they travel in two headers
// and never stand in an address: not in the bar, not in the history, not in a log of the server.
import { Head, Link, router, useRemember } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useId } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DangerLine, HelpInWindow } from '@/kit/booking/help-now';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { DoctorCard } from '@/kit/display/doctor-card';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { FilterChip } from '@/kit/forms/filter-chip';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';
import type { BookableDoctor, BookingDoctorsPage } from '@/types/booking-pages';

/** What was asked for and what came: kept with this entry of the (encrypted) history, gone after a reload. */
type Asked = {
    /** What stands in the field. */
    word: string;
    /** What the list was asked with. */
    search: string;
    speciality: string | null;
    rows: BookableDoctor[];
    next: string | null;
};

function headersOf(search: string, speciality: string | null) {
    return {
        ...(search === ''
            ? {}
            : { 'X-Dorodi-Search': encodeURIComponent(search) }),
        ...(speciality === null
            ? {}
            : {
                  'X-Dorodi-Filter': encodeURIComponent(
                      `speciality=${speciality}`,
                  ),
              }),
    };
}

export default function BookingDoctors({
    barName,
    doctors,
    specialities,
    bookingOpen,
    referral,
    checkUrl,
    emergencyUrl,
}: BookingDoctorsPage) {
    const { t } = useI18n();
    const visit = useBookingVisit();
    const nextPage = useNextPage();
    const chipsId = useId();
    const [asked, setAsked] = useRemember<Asked>(
        {
            word: '',
            search: '',
            speciality: referral?.speciality ?? null,
            rows: doctors.data,
            next: doctors.links.next,
        },
        'booking-doctors',
    );
    const { search, speciality } = asked;
    const { choice, ask } = useChoice({ search, speciality });
    const filtered = asked.search !== '' || asked.speciality !== null;

    const load = (
        url: string,
        change: Partial<Pick<Asked, 'word' | 'search' | 'speciality'>>,
        more: boolean,
    ) => {
        const wanted = {
            search: change.search ?? choice.search,
            speciality:
                change.speciality === undefined
                    ? choice.speciality
                    : change.speciality,
        };

        router.get(
            url,
            {},
            nextPage(
                visit.options(
                    ask(wanted, {
                        only: ['doctors'],
                        headers: headersOf(wanted.search, wanted.speciality),
                        // The cursor stays out of the address bar as well.
                        preserveUrl: true,
                        preserveState: true,
                        onSuccess: (page) => {
                            const list = (
                                page.props as unknown as BookingDoctorsPage
                            ).doctors;

                            setAsked((before) => ({
                                ...before,
                                ...change,
                                ...wanted,
                                rows: more
                                    ? [
                                          ...before.rows,
                                          // A doctor whose free time moved meanwhile may come twice.
                                          ...list.data.filter(
                                              (row) =>
                                                  !before.rows.some(
                                                      (old) =>
                                                          old.doctor.id ===
                                                          row.doctor.id,
                                                  ),
                                          ),
                                      ]
                                    : list.data,
                                next: list.links.next,
                            }));
                        },
                    }),
                ),
            ),
        );
    };
    const here = () => window.location.pathname;
    const showAll = () =>
        load(here(), { word: '', search: '', speciality: null }, false);

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('booking_find.doctors.title')}
            activeKey="book"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
            sessionWindow={<HelpInWindow />}
        >
            <Head title={t('booking_find.doctors.title')} />
            <div className="flex w-full max-w-4xl min-w-0 flex-col gap-4">
                <DangerLine emergencyUrl={emergencyUrl} />
                {bookingOpen ? null : (
                    <Alert
                        tone="info"
                        title={t('booking_find.start.not_open_title')}
                    >
                        {t('booking_find.start.not_open_body')}
                    </Alert>
                )}
                {checkUrl === null ? null : (
                    <Alert
                        tone="warning"
                        title={t('booking_find.doctors.check_due_title')}
                    >
                        <div className="flex flex-col items-start gap-3">
                            <p>{t('booking_find.doctors.check_due_body')}</p>
                            <Button asChild className={wrapButton}>
                                <Link href={checkUrl}>
                                    {t('booking_find.doctors.check_due_button')}
                                </Link>
                            </Button>
                        </div>
                    </Alert>
                )}
                {referral === null ? null : (
                    <Alert
                        tone="info"
                        title={t(`referrals.field_note.${referral.kind}`, {
                            doctor: referral.from ?? t('referrals.nameless'),
                            field:
                                specialities.find(
                                    (one) => one.slug === referral.speciality,
                                )?.name ?? '',
                        })}
                    />
                )}
                <form
                    role="search"
                    className="flex flex-wrap items-end gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        load(here(), { search: asked.word.trim() }, false);
                    }}
                >
                    <FormField
                        id="doctor_name"
                        label={t('booking_find.doctors.search')}
                        className="min-w-0 flex-1 basis-48"
                    >
                        {(field) => (
                            <TextInput
                                {...field}
                                type="search"
                                autoComplete="off"
                                maxLength={60}
                                value={asked.word}
                                onChange={(event) => {
                                    const word = event.target.value;

                                    setAsked((before) => ({
                                        ...before,
                                        word,
                                    }));
                                }}
                            />
                        )}
                    </FormField>
                    <Button type="submit" icon={Search}>
                        {t('booking_find.doctors.search_button')}
                    </Button>
                </form>
                {specialities.length === 0 ? null : (
                    <div className="flex flex-col gap-2">
                        <p
                            id={chipsId}
                            className="text-label text-text-primary"
                        >
                            {t('booking_find.doctors.speciality')}
                        </p>
                        <div
                            role="group"
                            aria-labelledby={chipsId}
                            className="flex flex-wrap gap-2"
                        >
                            <FilterChip
                                className="min-h-touch"
                                selected={choice.speciality === null}
                                onSelectedChange={() =>
                                    load(here(), { speciality: null }, false)
                                }
                            >
                                {t('booking_find.doctors.all')}
                            </FilterChip>
                            {specialities.map((one) => (
                                <FilterChip
                                    key={one.slug}
                                    className="min-h-touch max-w-full text-left"
                                    selected={choice.speciality === one.slug}
                                    onSelectedChange={(on) =>
                                        load(
                                            here(),
                                            {
                                                speciality: on
                                                    ? one.slug
                                                    : null,
                                            },
                                            false,
                                        )
                                    }
                                >
                                    {one.name}
                                </FilterChip>
                            ))}
                        </div>
                    </div>
                )}
                {visit.failure === null ? null : (
                    <Alert
                        tone="danger"
                        announce
                        title={t(
                            visit.failure === 'limit'
                                ? 'booking_find.start.failed_limit'
                                : 'booking_find.doctors.failed',
                        )}
                    />
                )}
                <p className="text-body text-text-secondary">
                    {t('booking_find.doctors.order')}
                </p>
                <div
                    aria-busy={visit.busy || undefined}
                    className="flex flex-col gap-3"
                >
                    {asked.rows.length === 0 ? (
                        <StateBlock
                            kind="empty"
                            title={t('booking_find.doctors.none_title')}
                            message={t(
                                filtered
                                    ? 'booking_find.doctors.none_body'
                                    : 'booking_find.doctors.none_at_all',
                            )}
                            action={
                                filtered ? (
                                    <Button
                                        variant="secondary"
                                        className={wrapButton}
                                        onClick={showAll}
                                    >
                                        {t('booking_find.doctors.clear')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <ul className="flex flex-col gap-3">
                            {asked.rows.map(({ doctor, timesUrl }) => (
                                <li key={doctor.id}>
                                    <DoctorCard
                                        doctor={doctor}
                                        headingLevel={2}
                                        actions={
                                            <Button
                                                asChild
                                                className={wrapButton}
                                            >
                                                <Link
                                                    href={timesUrl}
                                                    aria-label={t(
                                                        'booking_find.doctors.times_of',
                                                        { name: doctor.name },
                                                    )}
                                                >
                                                    {t(
                                                        'booking_find.doctors.times',
                                                    )}
                                                </Link>
                                            </Button>
                                        }
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                    {asked.next === null ? null : (
                        <Button
                            variant="secondary"
                            block
                            loading={visit.busy}
                            onClick={() => load(asked.next ?? here(), {}, true)}
                        >
                            {t('booking_find.doctors.more')}
                        </Button>
                    )}
                </div>
                <p role="status" className="sr-only">
                    {visit.busy ? t('common.loading') : null}
                </p>
            </div>
        </AuthWorkArea>
    );
}
