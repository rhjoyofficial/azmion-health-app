// PA-24 and WB-18: before a booking. Is the area served, and does the patient have a danger sign now?
// Nobody with a sign may slide past this page: a tick shows 999 at once, before anything is sent, and
// takes the way on away. Whatever goes wrong while sending (too many tries, our server, a dead line),
// 999 and the helplines stand on top, because they came with the page.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Info } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import {
    AccountCard,
    useIntoView,
    wrapButton,
} from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import {
    DangerLine,
    Helplines,
    HelpInWindow,
    Hospitals,
} from '@/kit/booking/help-now';
import { useAnswerAtTop } from '@/kit/booking/news-focus';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { Alert } from '@/kit/feedback/alert';
import { EmergencyBlock, EmergencyButton } from '@/kit/feedback/emergency';
import { Checkbox } from '@/kit/forms/checkbox';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useNextPage } from '@/lib/next-page';
import type { BookingStartPage, DangerList } from '@/types/booking-pages';

/** What stands in the way of a booking, said before anything is picked. */
function Notices({ page }: { page: BookingStartPage }) {
    const { t } = useI18n();
    const button = (href: string | null, words: string): ReactNode =>
        href === null ? null : (
            <Button asChild variant="secondary" className={wrapButton}>
                <Link href={href}>{words}</Link>
            </Button>
        );

    return (
        <>
            {page.bookingOpen ? null : (
                <Alert
                    tone="info"
                    title={t('booking_find.start.not_open_title')}
                >
                    {t('booking_find.start.not_open_body')}
                </Alert>
            )}
            {page.coverage === 'covered' ? null : (
                <Alert
                    tone="warning"
                    title={t(
                        page.coverage === 'not_covered'
                            ? 'booking_find.start.outside_title'
                            : 'booking_find.start.no_area_title',
                    )}
                >
                    <div className="flex flex-col items-start gap-3">
                        <p className="whitespace-pre-line">
                            {page.coverage === 'not_covered'
                                ? page.outsideText
                                : t('booking_find.start.no_area_body')}
                        </p>
                        {button(
                            page.profileUrl,
                            t('booking_find.start.to_profile'),
                        )}
                    </div>
                </Alert>
            )}
            {page.consentWaits === null ? null : (
                <Alert tone="warning" title={page.consentWaits} />
            )}
            {page.consentUrl === null ? null : (
                <Alert
                    tone="warning"
                    title={t('booking_find.start.terms_title')}
                >
                    <div className="flex flex-col items-start gap-3">
                        <p>{t('booking_find.start.terms_body')}</p>
                        {button(
                            page.consentUrl,
                            t('booking_find.start.to_terms'),
                        )}
                    </div>
                </Alert>
            )}
        </>
    );
}

function Questions({
    page,
    list,
}: {
    page: BookingStartPage;
    list: DangerList;
}) {
    const { t, locale } = useI18n();
    const { props } = usePage();
    const refused = (props.errors as Record<string, string> | undefined)
        ?.dangerCheck;
    const questionId = useId();
    const hintId = useId();
    const visit = useBookingVisit();
    const nextPage = useNextPage();
    const [ticked, setTicked] = useState<string[]>([]);
    // A sign was ticked and the answer came back unjudged: the way on stays shut until the person says so.
    const [stopped, setStopped] = useState(false);
    const danger = ticked.length > 0;
    const failed = visit.failure !== null;
    const top = useIntoView(danger || stopped || failed);
    // The button stands far below: 999 comes to the person, in every way the answer can fail.
    useAnswerAtTop(top, visit.busy, failed || stopped || refused !== undefined);

    const tick = (id: string, on: boolean) => {
        // "None of these" may be on its way: that answer is not true any more.
        if (visit.busy) {
            visit.cancel();
        }
        visit.forget();
        setTicked((before) =>
            on ? [...before, id] : before.filter((one) => one !== id),
        );
    };

    const send = () => {
        if (visit.busy) {
            return;
        }

        const signs = ticked;

        router.post(
            page.checkUrl,
            {
                version: list.version,
                signs,
                ...(page.doctorId === null ? {} : { doctor: page.doctorId }),
            },
            nextPage(
                visit.options({
                    preserveState: true,
                    onError: () => {
                        setStopped(signs.length > 0);
                        setTicked([]);
                    },
                }),
            ),
        );
    };

    return (
        <div className="flex flex-col gap-4">
            <div
                ref={top}
                role="alert"
                tabIndex={-1}
                className="flex scroll-mt-28 flex-col gap-4 outline-none empty:hidden"
            >
                {danger || stopped ? (
                    <Alert
                        tone="danger"
                        title={t(
                            stopped && !danger
                                ? 'booking_find.start.stopped_title'
                                : 'booking_find.start.ticked_title',
                        )}
                    >
                        <div className="flex flex-col items-start gap-3">
                            <p>
                                {t(
                                    failed
                                        ? 'booking_find.start.failed_ticked'
                                        : stopped && !danger
                                          ? 'booking_find.start.stopped_body'
                                          : 'booking_find.start.ticked_body',
                                )}
                            </p>
                            <EmergencyButton block className={wrapButton} />
                        </div>
                    </Alert>
                ) : null}
                {visit.failure === null ? null : (
                    <Alert
                        tone={danger ? 'warning' : 'danger'}
                        title={t(`booking_find.start.failed_${visit.failure}`)}
                    >
                        {danger ? null : (
                            <EmergencyButton block className={wrapButton} />
                        )}
                    </Alert>
                )}
                {refused && !stopped ? (
                    <Alert tone="warning" title={refused} />
                ) : null}
            </div>
            {failed ? (
                <>
                    <Helplines lines={page.help.helplines} />
                    {danger && page.help.hospitals.length > 0 ? (
                        <Hospitals
                            hospitals={page.help.hospitals}
                            place={null}
                        />
                    ) : null}
                </>
            ) : null}
            <section
                aria-labelledby={questionId}
                className="flex flex-col gap-3 rounded-md border border-border-default bg-surface-card p-4"
            >
                <h2 id={questionId} className="text-h2 text-text-primary">
                    {t('booking_find.start.question')}
                </h2>
                <p id={hintId} className="text-body text-text-secondary">
                    {t('booking_find.start.hint')}
                </p>
                <div
                    role="group"
                    aria-labelledby={questionId}
                    aria-describedby={hintId}
                    className="flex flex-col"
                >
                    {list.signs.map((sign) => (
                        <Checkbox
                            key={sign.id}
                            label={
                                locale === 'bn' ? sign.labelBn : sign.labelEn
                            }
                            checked={ticked.includes(sign.id)}
                            onCheckedChange={(on) => tick(sign.id, on === true)}
                        />
                    ))}
                </div>
                {danger ? (
                    <>
                        <Button
                            variant="danger"
                            block
                            className={wrapButton}
                            loading={visit.busy}
                            onClick={send}
                        >
                            {t('booking_find.start.some')}
                        </Button>
                        <p className="text-caption text-text-secondary">
                            {t('booking_find.start.ticked_mistake')}
                        </p>
                    </>
                ) : stopped ? (
                    <Button
                        variant="secondary"
                        block
                        className={wrapButton}
                        onClick={() => setStopped(false)}
                    >
                        {t('booking_find.start.stopped_again')}
                    </Button>
                ) : (
                    <Button
                        block
                        className={wrapButton}
                        loading={visit.busy}
                        onClick={send}
                    >
                        {t('booking_find.start.none')}
                    </Button>
                )}
            </section>
            <p className="flex items-start gap-2 text-body text-text-secondary">
                <Icon icon={Info} className="mt-0.5 shrink-0" />
                {t('booking_find.start.not_a_diagnosis')}
            </p>
        </div>
    );
}

export default function BookingStart(page: BookingStartPage) {
    const { t } = useI18n();
    const format = useFormat();
    const [again, setAgain] = useState(false);
    const goOn =
        page.nextUrl === null ? null : (
            <Button asChild block className={wrapButton}>
                <Link href={page.nextUrl}>{t('booking_find.start.go_on')}</Link>
            </Button>
        );

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('booking_find.start.title')}
            activeKey="book"
            actingFor={
                page.barName === null ? null : (
                    <ActingForPersonBar name={page.barName} />
                )
            }
            sessionWindow={<HelpInWindow lines={page.help.helplines} />}
        >
            <Head title={t('booking_find.start.title')} />
            <div className="grid min-w-0 gap-4 lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start lg:gap-6">
                <div className="flex min-w-0 flex-col gap-4">
                    <DangerLine
                        emergencyUrl={page.emergencyUrl}
                        className="lg:hidden"
                    />
                    <Notices page={page} />
                    {page.dangerList === null ? (
                        <AccountCard
                            title={t('booking_find.start.no_list_title')}
                        >
                            <p className="flex items-start gap-2 text-body text-text-primary">
                                {t(
                                    page.nextUrl === null
                                        ? 'booking_find.start.no_list_wait_body'
                                        : 'booking_find.start.no_list_body',
                                )}
                            </p>
                            <EmergencyButton block className={wrapButton} />
                            {goOn}
                        </AccountCard>
                    ) : page.clearUntil !== null && !again ? (
                        <AccountCard
                            title={t('booking_find.start.clear_title')}
                        >
                            <p className="text-body text-text-primary">
                                {t('booking_find.start.clear_body', {
                                    time: format.time(page.clearUntil),
                                })}
                            </p>
                            {goOn}
                            <Button
                                variant="secondary"
                                block
                                className={wrapButton}
                                onClick={() => setAgain(true)}
                            >
                                {t('booking_find.start.again')}
                            </Button>
                        </AccountCard>
                    ) : (
                        <Questions page={page} list={page.dangerList} />
                    )}
                </div>
                <EmergencyBlock
                    hospitalsHref={page.emergencyUrl}
                    className="max-lg:hidden"
                />
            </div>
        </AuthWorkArea>
    );
}
