// PA-25 and WB-11 inside the signed-in frame: 999 first, then the helplines, then the hospitals of one
// place. Everything a person needs in danger came with the page; a failed visit takes nothing away.
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { requestJson } from '@/kit/admin/request-json';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Helplines, Hospitals } from '@/kit/booking/help-now';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { Alert } from '@/kit/feedback/alert';
import { EmergencyBlock } from '@/kit/feedback/emergency';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';
import { cn } from '@/lib/utils';
import type {
    ApiAreaDistrict,
    BookingEmergencyPage,
} from '@/types/booking-pages';

type Areas =
    | { state: 'closed' | 'loading' | 'failed' }
    | { state: 'here'; districts: ApiAreaDistrict[] };

/** Another place: the public list of districts and upazilas comes only when somebody asks for it. */
function PlacePicker({ areasUrl }: { areasUrl: string }) {
    const { t, locale } = useI18n();
    const visit = useBookingVisit();
    const nextPage = useNextPage();
    const [areas, setAreas] = useState<Areas>({ state: 'closed' });
    const [district, setDistrict] = useState('');
    const [upazila, setUpazila] = useState('');
    const nameOf = (area: { name_bn: string; name_en: string }) =>
        locale === 'bn' ? area.name_bn : area.name_en;

    const open = async () => {
        setAreas({ state: 'loading' });

        const answer = await requestJson<{ data: ApiAreaDistrict[] }>(
            areasUrl,
            { method: 'GET' },
        );

        setAreas(
            answer.ok
                ? { state: 'here', districts: answer.data.data }
                : { state: 'failed' },
        );
    };

    const show = () => {
        if (upazila === '' || visit.busy) {
            return;
        }

        // Only the hospitals come again: `leftUrl` of the visit after the tick stays on the page.
        router.get(
            window.location.pathname,
            { upazila },
            nextPage(
                visit.options(
                    {
                        only: ['help', 'place'],
                        preserveState: true,
                        replace: true,
                    },
                    { staysAtSignIn: true },
                ),
            ),
        );
    };

    if (areas.state !== 'here') {
        return (
            <div className="flex flex-col items-start gap-3">
                {areas.state === 'failed' ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('booking_find.emergency.areas_failed')}
                    />
                ) : null}
                <Button
                    variant="secondary"
                    className={wrapButton}
                    loading={areas.state === 'loading'}
                    onClick={() => void open()}
                >
                    {t(
                        areas.state === 'failed'
                            ? 'booking_find.emergency.try_again'
                            : 'booking_find.emergency.other_place',
                    )}
                </Button>
                <p role="status" className="sr-only">
                    {areas.state === 'loading'
                        ? t('booking_find.emergency.areas_loading')
                        : null}
                </p>
            </div>
        );
    }

    const upazilas =
        areas.districts.find((one) => one.id === district)?.upazilas ?? [];

    return (
        <form
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                show();
            }}
        >
            <div className="grid min-w-0 gap-4 sm:grid-cols-2">
                <FormField
                    id="danger_district"
                    label={t('booking_find.emergency.district')}
                >
                    {(field) => (
                        <Select
                            {...field}
                            value={district}
                            onChange={(event) => {
                                setDistrict(event.target.value);
                                setUpazila('');
                            }}
                            options={areas.districts.map((one) => ({
                                value: one.id,
                                label: nameOf(one),
                            }))}
                        />
                    )}
                </FormField>
                <FormField
                    id="danger_upazila"
                    label={t('booking_find.emergency.upazila')}
                >
                    {(field) => (
                        <Select
                            {...field}
                            value={upazila}
                            disabled={district === ''}
                            onChange={(event) => setUpazila(event.target.value)}
                            options={upazilas.map((one) => ({
                                value: one.id,
                                label: nameOf(one),
                            }))}
                        />
                    )}
                </FormField>
            </div>
            <Button
                type="submit"
                variant="secondary"
                className={wrapButton}
                disabled={upazila === ''}
                loading={visit.busy}
            >
                {t('booking_find.emergency.show')}
            </Button>
            {visit.failure === 'session' ? (
                <Alert
                    tone="warning"
                    announce
                    title={t('booking_find.emergency.session_over')}
                >
                    {/* This address again: whoever signed in meanwhile in another tab is back here at once. */}
                    <Button
                        asChild
                        variant="secondary"
                        className={cn(wrapButton, 'mt-2')}
                    >
                        <Link href={window.location.pathname}>
                            {t('auth.sign_in_again')}
                        </Link>
                    </Button>
                </Alert>
            ) : visit.failure === null ? null : (
                <Alert
                    tone="danger"
                    announce
                    title={t('booking_find.emergency.place_failed')}
                />
            )}
        </form>
    );
}

/** "I am safe": the server notes it when it can, and nobody is kept here when it cannot. */
function GoHome({
    leftUrl,
    homeUrl,
}: {
    leftUrl: string | null;
    homeUrl: string;
}) {
    const { t } = useI18n();
    const visit = useBookingVisit();
    const nextPage = useNextPage();

    if (leftUrl === null || visit.failure !== null) {
        return (
            <div className="flex flex-col items-start gap-3">
                {visit.failure === null ? null : (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_find.emergency.safe_failed')}
                    />
                )}
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={homeUrl}>
                        {t('booking_find.emergency.home')}
                    </Link>
                </Button>
            </div>
        );
    }

    return (
        <Button
            variant="secondary"
            className={wrapButton}
            loading={visit.busy}
            onClick={() => {
                if (!visit.busy) {
                    router.post(
                        leftUrl,
                        { to: 'left' },
                        nextPage(visit.options()),
                    );
                }
            }}
        >
            {t('booking_find.emergency.safe')}
        </Button>
    );
}

export default function BookingEmergency({
    barName,
    help,
    place,
    areasUrl,
    leftUrl,
    homeUrl,
    doctorNowUrl,
}: BookingEmergencyPage) {
    const { t, locale } = useI18n();

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('booking_find.emergency.title')}
            activeKey="book"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
            sessionWindow={false}
        >
            <Head title={t('booking_find.emergency.title')} />
            <div className="flex w-full max-w-3xl min-w-0 flex-col gap-4">
                <EmergencyBlock />
                <Helplines lines={help.helplines} />
                <Hospitals
                    hospitals={help.hospitals}
                    place={
                        place === null
                            ? null
                            : locale === 'bn'
                              ? place.nameBn
                              : place.nameEn
                    }
                />
                <AccountCard>
                    <PlacePicker areasUrl={areasUrl} />
                </AccountCard>
                {doctorNowUrl === null ? null : (
                    <AccountCard
                        title={t('booking_find.emergency.doctor_now_title')}
                    >
                        <p className="text-body text-text-primary">
                            {t('booking_find.emergency.doctor_now_body')}
                        </p>
                        <Button
                            asChild
                            variant="secondary"
                            className={cn(wrapButton, 'self-start')}
                        >
                            <Link href={doctorNowUrl}>
                                {t('booking_find.emergency.doctor_now')}
                            </Link>
                        </Button>
                    </AccountCard>
                )}
                <GoHome leftUrl={leftUrl} homeUrl={homeUrl} />
            </div>
        </AuthWorkArea>
    );
}
