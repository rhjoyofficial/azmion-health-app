// The home of a patient (PA-15 on the phone, WB-17 on the web, WP-26): help in danger first, then what is on now or next, a doctor now or later, what waits for the person,
// and the ways on. The server says what this login may see of the person who is picked; a part with nothing to say is not here, and a part
// that could not be read says so and takes nothing with it. No health word stands on this page: somebody else may look at the phone.
import { Head, Link, router } from '@inertiajs/react';
import {
    Bell,
    CalendarDays,
    Clapperboard,
    FlaskConical,
    FolderHeart,
    MailOpen,
    MessageCircle,
    Pill,
    Sparkles,
    Stethoscope,
    UserRound,
    Users,
    Wallet,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Suspense, lazy, useId, useState } from 'react';
import type { ReactNode } from 'react';
import { PersonPicker } from '@/kit/accounts/person-picker';
import { Button } from '@/kit/actions/button';
import { wrapButton } from '@/kit/actions/wrap-button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DangerLine } from '@/kit/booking/danger-line';
import { ListItem } from '@/kit/display/list-item';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { WithoutIt } from '@/kit/notices/without';
import type {
    HomeConsult,
    HomeDoctor,
    HomeNext,
    HomeRunning,
    HomeWait,
    HomeWayKey,
    PatientHomePageProps,
} from '@/types/auth-pages';

const HomeLive = lazy(async () => ({
    default: (await import('@/kit/home/live')).HomeLive,
}));

const waitIcons: Record<HomeWait['key'], LucideIcon> = {
    dues: Wallet,
    chat_fee: Wallet,
    referrals: Stethoscope,
    follow_up: CalendarDays,
    invitation: MailOpen,
    notice: Bell,
    profile: UserRound,
};

/** The ways on, in the order a sick person needs them, with the words of the menu. */
const ways: { key: HomeWayKey; word: string; icon: LucideIcon }[] = [
    {
        key: 'records',
        word: 'nav.patient.health_records',
        icon: FolderHeart,
    },
    { key: 'prescriptions', word: 'nav.patient.prescriptions', icon: Pill },
    { key: 'family', word: 'nav.patient.family', icon: Users },
    { key: 'videos', word: 'nav.patient.videos', icon: Clapperboard },
    { key: 'helper', word: 'nav.patient.helper', icon: Sparkles },
    { key: 'orders', word: 'nav.patient.orders', icon: FlaskConical },
    { key: 'support', word: 'nav.support', icon: MessageCircle },
];

/** 0 = Sunday, in Dhaka, whatever the clock of the phone says. Dhaka is always six hours ahead. */
const weekdayOf = (moment: string) =>
    new Date(new Date(moment).getTime() + 6 * 60 * 60_000).getUTCDay();

function Part({ title, children }: { title: string; children: ReactNode }) {
    const id = useId();

    return (
        <section
            aria-labelledby={id}
            className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <h2 id={id} className="text-h2 text-text-primary">
                {title}
            </h2>
            {children}
        </section>
    );
}

function Line({ children }: { children: ReactNode }) {
    return (
        <p className="text-body break-words text-text-primary">{children}</p>
    );
}

/** A way to another page. `isCall`: a page of its own, because only its own answer allows the camera. */
function Way({
    href,
    isFirst = false,
    isCall = false,
    label,
    children,
}: {
    href: string;
    /** The one thing to do here. */
    isFirst?: boolean;
    isCall?: boolean;
    /** The words of the button and what it belongs to, for whoever hears the page. */
    label?: string;
    children: ReactNode;
}) {
    return (
        <Button
            asChild
            variant={isFirst ? 'primary' : 'secondary'}
            className={wrapButton}
        >
            {isCall ? (
                <a href={href} aria-label={label}>
                    {children}
                </a>
            ) : (
                <Link href={href} aria-label={label}>
                    {children}
                </Link>
            )}
        </Button>
    );
}

function Running({ one }: { one: HomeRunning }) {
    const { t } = useI18n();
    const format = useFormat();
    const until = { time: one.until === null ? '' : format.moment(one.until) };

    return (
        <Part title={t('home.now.title')}>
            <div role="status" className="flex flex-col gap-1">
                <Line>
                    {t(
                        one.state === 'checked' || one.state === 'in_call'
                            ? `home.next.state.${one.state}`
                            : `home.now.state.${one.state}`,
                        until,
                    )}
                </Line>
                {one.state === 'waiting' && one.ahead !== null ? (
                    <Line>
                        {one.ahead === 0
                            ? t('home.now.first')
                            : t('home.now.ahead', { count: one.ahead })}
                    </Line>
                ) : null}
            </div>
            {one.state === 'waiting' ? (
                <Line>
                    {one.waitMinutes === null
                        ? t('home.now.nobody')
                        : t('home.now.minutes', { minutes: one.waitMinutes })}
                </Line>
            ) : null}
            {one.callClosed === null ? null : <Line>{one.callClosed}</Line>}
            <div className="flex flex-wrap gap-2">
                {one.callUrl === null ? null : (
                    <Way href={one.callUrl} isFirst isCall>
                        {t('home.next.join')}
                    </Way>
                )}
                <Way href={one.url} isFirst={one.callUrl === null}>
                    {t(
                        one.state === 'unpaid'
                            ? 'home.next.pay'
                            : one.state === 'checked'
                              ? 'home.next.see'
                              : 'home.now.line',
                    )}
                </Way>
            </div>
        </Part>
    );
}

function Consult({ one }: { one: HomeConsult }) {
    const { t } = useI18n();
    const format = useFormat();
    const time = format.time(one.startsAt);
    const when =
        one.day === null
            ? `${t(`forms.calendar.weekday_long.${weekdayOf(one.startsAt)}`)} ${format.date(one.startsAt)}, ${time}`
            : t(`home.next.day.${one.day}`, { time });
    const doctor = one.doctor ?? t('home.next.doctor');
    const until = one.until ?? one.opensAt;
    const labelOf = (words: string) => `${words}, ${doctor}, ${when}`;

    return (
        <li className="flex min-w-0 flex-col gap-2 py-3 first:pt-0 last:pb-0">
            <h3 className="text-body-strong break-words text-text-primary">
                {doctor}
            </h3>
            <Line>{when}</Line>
            {one.state === 'coming' && one.opensAt === null ? null : (
                <p className="text-body break-words text-text-secondary">
                    {t(`home.next.state.${one.state}`, {
                        time: until === null ? '' : format.moment(until),
                    })}
                </p>
            )}
            {one.callClosed === null ? null : <Line>{one.callClosed}</Line>}
            <div className="flex flex-wrap gap-2">
                {one.callUrl === null ? null : (
                    <Way
                        href={one.callUrl}
                        isFirst
                        isCall
                        label={labelOf(t('home.next.join'))}
                    >
                        {t('home.next.join')}
                    </Way>
                )}
                {one.state === 'unpaid' ? (
                    <Way
                        href={one.url}
                        isFirst
                        label={labelOf(t('home.next.pay'))}
                    >
                        {t('home.next.pay')}
                    </Way>
                ) : (
                    // The form stands on the page of the consult.
                    <Way
                        href={one.url}
                        label={labelOf(
                            t(
                                one.needsForm
                                    ? 'home.next.form'
                                    : 'home.next.see',
                            ),
                        )}
                    >
                        {t(one.needsForm ? 'home.next.form' : 'home.next.see')}
                    </Way>
                )}
            </div>
        </li>
    );
}

function Next({ next }: { next: HomeNext }) {
    const { t } = useI18n();

    return (
        <>
            {next.running === null ? null : <Running one={next.running} />}
            {next.coming.length === 0 ? null : (
                <Part title={t('home.next.title')}>
                    <ul className="divide-y divide-border-default">
                        {next.coming.map((one) => (
                            <Consult key={one.id} one={one} />
                        ))}
                    </ul>
                    {next.hasMore ? (
                        <div>
                            <Way href={next.listUrl}>{t('home.next.all')}</Way>
                        </div>
                    ) : null}
                </Part>
            )}
        </>
    );
}

function Doctor({ doctor }: { doctor: HomeDoctor | null }) {
    const { t } = useI18n();
    const format = useFormat();
    const now = doctor?.now ?? null;
    const isOpen = now?.state === 'open';

    return (
        <Part title={t('home.doctor.title')}>
            {doctor?.isNew ? (
                <Line>
                    {t(isOpen ? 'home.doctor.start' : 'home.doctor.start_book')}
                </Line>
            ) : null}
            {now === null ? null : (
                <Line>
                    {now.opensAt === null
                        ? t(`home.doctor.now.${now.state}`, {
                              minutes: now.waitMinutes ?? '',
                          })
                        : t('home.doctor.now.closed_until', {
                              time: format.dateTime(now.opensAt),
                          })}
                </Line>
            )}
            <div className="flex flex-wrap gap-2">
                {isOpen ? (
                    <Way href={now.url} isFirst>
                        {t('home.doctor.see_now')}
                    </Way>
                ) : null}
                <Way
                    href={doctor?.bookUrl ?? '/app/book'}
                    isFirst={!isOpen && doctor?.isNew === true}
                >
                    {t('home.doctor.book')}
                </Way>
            </div>
        </Part>
    );
}

function Waits({ lines, isRead }: { lines: HomeWait[]; isRead: boolean }) {
    const { t } = useI18n();
    const format = useFormat();
    const words = (line: HomeWait) =>
        t(`home.waits.${line.key}`, {
            count: line.count ?? '',
            taka: line.taka === null ? '' : format.money(line.taka),
            date: line.at === null ? '' : format.date(line.at),
            title: line.title ?? '',
        });

    return (
        <Part title={t('home.waits.title')}>
            {lines.length === 0 ? null : (
                <ul className="-mx-3 max-sm:-mx-2">
                    {lines.map((line, index) => (
                        <ListItem
                            key={`${line.key}-${index}`}
                            icon={waitIcons[line.key]}
                            title={
                                <span className="break-words">
                                    {words(line)}
                                </span>
                            }
                            href={line.url}
                        />
                    ))}
                </ul>
            )}
            {isRead ? null : (
                <>
                    <Line>{t('home.waits.unread')}</Line>
                    <Button
                        variant="secondary"
                        className={`${wrapButton} self-start`}
                        onClick={() => router.reload({ only: ['waits'] })}
                    >
                        {t('home.again')}
                    </Button>
                </>
            )}
        </Part>
    );
}

export default function PatientHome({
    picker,
    emergencyUrl,
    next,
    doctor,
    waits,
    ways: open,
}: PatientHomePageProps) {
    const { t } = useI18n();
    const own = picker?.people.find(({ kind }) => kind === 'self');
    const shown = ways.filter(({ key }) => open.data?.[key] !== undefined);
    // An answer without this part takes nothing off the page: what stood there for the same person stays, and the page asks on.
    const person = picker?.currentId ?? null;
    const [last, setLast] = useState({ person, next });
    if ((next.isRead || last.person !== person) && last.next !== next) {
        setLast({ person, next });
    }
    const coming =
        next.data ??
        (next.isRead || last.person !== person ? null : last.next.data);
    const watch = coming?.watch ?? null;

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('auth.home.title')}
            activeKey="home"
        >
            <Head title={t('auth.home.title')} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
                <DangerLine emergencyUrl={emergencyUrl} />
                {picker && picker.people.length > 0 ? (
                    <div className="flex min-w-0 flex-col gap-2">
                        {own && own.personId === picker.currentId ? (
                            <p className="text-body-strong break-words text-text-primary">
                                {t('home.hello', { name: own.name })}
                            </p>
                        ) : null}
                        <p className="text-label text-text-secondary">
                            {t('accounts.home.picker_label')}
                        </p>
                        <PersonPicker
                            people={picker.people}
                            currentId={picker.currentId}
                            addHref={picker.addUrl}
                        />
                    </div>
                ) : null}
                {watch === null ? null : (
                    <WithoutIt>
                        <Suspense fallback={null}>
                            <HomeLive
                                watch={watch}
                                bookingId={coming?.running?.bookingId ?? null}
                            />
                        </Suspense>
                    </WithoutIt>
                )}
                {next.isRead || coming === null ? null : (
                    <Line>{t('home.next.old')}</Line>
                )}
                {next.isRead || coming !== null ? null : (
                    <Part title={t('home.next.title')}>
                        <Line>{t('home.next.unread')}</Line>
                        <div>
                            <Way href="/app/bookings">{t('home.next.all')}</Way>
                        </div>
                    </Part>
                )}
                {coming === null ? null : <Next next={coming} />}
                {doctor.isRead && doctor.data === null ? null : (
                    <Doctor doctor={doctor.data} />
                )}
                {waits.isRead && !waits.data?.length ? null : (
                    <Waits lines={waits.data ?? []} isRead={waits.isRead} />
                )}
                {shown.length === 0 ? null : (
                    <Part title={t('home.ways.title')}>
                        <ul className="-mx-3 grid max-sm:-mx-2 sm:grid-cols-2">
                            {shown.map(({ key, word, icon }) => (
                                <ListItem
                                    key={key}
                                    icon={icon}
                                    title={t(word)}
                                    href={open.data?.[key]}
                                />
                            ))}
                        </ul>
                    </Part>
                )}
            </div>
        </AuthWorkArea>
    );
}
