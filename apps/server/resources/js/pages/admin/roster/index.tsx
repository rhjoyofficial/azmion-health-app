// AD-14, the duty roster of operations (plan-WP-11 decisions 40 to 42, group E1; no frame of WP-11
// is drawn, so it is built from the kit). One week, day by day: an empty day is shown too, because
// a day without a shift is a day nobody is called in an emergency. Every write carries the version
// of the shift the page shows and a reason. The tab "Swap requests" is group E2's.
import { router, usePage } from '@inertiajs/react';
import { CopyPlus, Plus } from 'lucide-react';
import { useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale } from '@/kit/data/stale-write';
import {
    TakeOffWords,
    WeekNav,
    addDays,
    dhakaDay,
    useShiftWords,
} from '@/kit/doctors/shift-parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { Tabs } from '@/kit/forms/tabs';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type {
    RosterPageProps,
    RosterShift,
    ShiftSeat,
} from '@/types/doctors-pages';
import { CopySheet, SeatSheet, ShiftSheet } from './sheets';
import { FreeTimes, ShiftCard } from './shift-card';
import type { ShiftStep } from './shift-card';
import RosterSwapRequests from './swap-requests';

/** What the last refusal said beside its words: flashed by the server for one page. */
type Refused = {
    doctorName: string | null;
    times: { startsAt: string; endsAt: string }[];
    freeTimesRemoved: { doctorName: string; count: number }[];
};

type Open =
    | { step: 'new' | 'copy' }
    | { step: ShiftStep; row: RosterShift }
    | { step: 'take-off'; row: RosterShift; seat: ShiftSeat };

/** The fields each form shows its own error for; any other error stands on top of the page. */
const SHIFT_FIELDS = [
    'kind',
    'speciality_id',
    'starts_at',
    'ends_at',
    'reason',
];
const FORM_FIELDS: Partial<Record<Open['step'], string[]>> = {
    new: SHIFT_FIELDS,
    edit: SHIFT_FIELDS,
    add: ['doctor_id', 'role', 'reason'],
    copy: ['from', 'to', 'reason'],
};

export default function Roster(props: RosterPageProps) {
    const { week, tab, shifts, leftOut, actions } = props;
    const { t } = useI18n();
    const page = usePage();
    const errors = (page.props.errors ?? {}) as Record<string, string>;
    const refused =
        (page.flash as { rosterRefused?: Refused } | undefined)
            ?.rosterRefused ?? null;
    const [open, setOpen] = useState<Open | null>(null);
    const [busy, setBusy] = useState(false);
    // The tab list reports one click twice (press, then focus): one visit only.
    const opening = useRef(false);
    const close = () => setOpen(null);
    const formFields = (open && FORM_FIELDS[open.step]) ?? [];

    const send = (
        method: 'post' | 'patch' | 'delete',
        url: string | null,
        data: Record<string, unknown>,
    ) => {
        if (url === null) {
            return;
        }

        setBusy(true);
        router.visit(url, {
            method,
            data: data as Record<string, string>,
            preserveScroll: true,
            preserveState: keepUnlessStale,
            onSuccess: close,
            // A form stays open and shows its field; everything else is told on the page.
            onError: (found) => {
                if (
                    !Object.keys(found).every((key) => formFields.includes(key))
                ) {
                    close();
                }
            },
            onFinish: () => setBusy(false),
        });
    };

    const sheet = { busy, errors, onClose: close };
    const row = open !== null && 'row' in open ? open.row : null;
    const pageErrors = Object.entries(errors).filter(
        ([field]) => !formFields.includes(field),
    );

    return (
        <AdminPage
            title={t('roster.title')}
            description={t('roster.description')}
            actions={
                <Button icon={Plus} onClick={() => setOpen({ step: 'new' })}>
                    {t('roster.action.new')}
                </Button>
            }
        >
            {pageErrors.length === 0 ? null : (
                <Alert tone="danger" title={pageErrors[0][1]} announce>
                    <RefusedDetails refused={refused} />
                </Alert>
            )}
            {leftOut === null ? null : <LeftOut rows={leftOut} />}
            <Tabs<RosterPageProps['tab']>
                label={t('roster.tabs')}
                value={tab}
                onChange={(next) => {
                    if (next === tab || opening.current) {
                        return;
                    }

                    opening.current = true;
                    router.visit(
                        `/admin/roster?week=${week.monday}${next === 'week' ? '' : `&tab=${next}`}`,
                        {
                            preserveScroll: true,
                            onFinish: () => {
                                opening.current = false;
                            },
                        },
                    );
                }}
                tabs={[
                    {
                        value: 'week',
                        label: t('roster.tab.week'),
                        content:
                            tab === 'week' ? (
                                <Week
                                    week={week}
                                    shifts={shifts}
                                    onOpen={setOpen}
                                />
                            ) : null,
                    },
                    {
                        value: 'swap_requests',
                        label: t('roster.tab.swap_requests'),
                        content:
                            tab === 'swap_requests' ? (
                                <RosterSwapRequests
                                    swapRequests={props.swapRequests}
                                    seatChoices={props.seatChoices}
                                />
                            ) : null,
                    },
                ]}
            />

            {open?.step === 'new' || open?.step === 'edit' ? (
                <ShiftSheet
                    {...sheet}
                    row={row}
                    monday={week.monday}
                    specialities={props.specialities}
                    maxHours={props.maxHours}
                    onSend={(data) =>
                        row === null
                            ? send('post', actions.createShift, data)
                            : send('patch', row.actions.save, {
                                  ...data,
                                  version: row.version,
                              })
                    }
                />
            ) : null}
            {open?.step === 'add' && row !== null ? (
                <SeatSheet
                    {...sheet}
                    choices={props.seatChoices}
                    onSend={(data) =>
                        send('post', row.actions.addMember, {
                            ...data,
                            version: row.version,
                        })
                    }
                />
            ) : null}
            {open?.step === 'copy' ? (
                <CopySheet
                    {...sheet}
                    monday={week.monday}
                    onSend={(data) => send('post', actions.copyWeek, data)}
                />
            ) : null}
            <Confirm open={open} busy={busy} onClose={close} onSend={send} />
        </AdminPage>
    );
}

function Week({
    week,
    shifts,
    onOpen,
}: Pick<RosterPageProps, 'week' | 'shifts'> & {
    onOpen: (open: Open) => void;
}) {
    const { t } = useI18n();
    const words = useShiftWords();
    const days = Array.from({ length: 7 }, (_, index) =>
        addDays(week.monday, index),
    );

    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <WeekNav week={week} />
                <Button
                    variant="secondary"
                    size="sm"
                    icon={CopyPlus}
                    onClick={() => onOpen({ step: 'copy' })}
                >
                    {t('roster.action.copy')}
                </Button>
            </div>
            {shifts.length === 0 ? (
                <StateBlock
                    kind="empty"
                    title={t('roster.week.empty.title')}
                    message={t('roster.week.empty.message')}
                />
            ) : (
                days.map((day, index) => {
                    // A shift that began before Monday stands under Monday.
                    const rows = shifts.filter(({ shift }) => {
                        const start = dhakaDay(shift.startsAt);

                        return start === day || (index === 0 && start < day);
                    });

                    return (
                        <section key={day} className="flex flex-col gap-3">
                            <h2 className="text-h3 text-text-primary">
                                {words.day(day)}
                            </h2>
                            {rows.length === 0 ? (
                                <p className="text-body text-text-secondary">
                                    {t('roster.day.none')}
                                </p>
                            ) : (
                                <ul className="grid gap-4 lg:grid-cols-2">
                                    {rows.map((row) => (
                                        <li
                                            key={row.shift.id}
                                            className="flex min-w-0 *:flex-1"
                                        >
                                            <ShiftCard
                                                row={row}
                                                onStep={(step) =>
                                                    onOpen({ step, row })
                                                }
                                                onRemove={(seat) =>
                                                    onOpen({
                                                        step: 'take-off',
                                                        row,
                                                        seat,
                                                    })
                                                }
                                            />
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>
                    );
                })
            )}
        </div>
    );
}

function RefusedDetails({ refused }: { refused: Refused | null }) {
    const { t } = useI18n();
    const format = useFormat();

    return refused === null ? null : (
        <div className="flex flex-col gap-1">
            {refused.doctorName === null ? null : (
                <p>{t('roster.refused.who', { name: refused.doctorName })}</p>
            )}
            {refused.times.length === 0 ? null : (
                <>
                    <p>{t('roster.refused.times')}</p>
                    <ul className="list-disc pl-5">
                        {refused.times.map((time) => (
                            <li key={time.startsAt}>
                                {t('roster.time.same_day', {
                                    from: format.dateTime(time.startsAt),
                                    to: format.time(time.endsAt),
                                })}
                            </li>
                        ))}
                    </ul>
                </>
            )}
            <FreeTimes rows={refused.freeTimesRemoved} />
        </div>
    );
}

function LeftOut({ rows }: { rows: NonNullable<RosterPageProps['leftOut']> }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <Alert tone="warning" title={t('roster.left_out.title')} announce>
            <ul className="list-disc pl-5">
                {rows.map((row) => (
                    <li key={`${row.startsAt} ${row.doctorName}`}>
                        {t('roster.left_out.row', {
                            name: row.doctorName,
                            at: format.dateTime(row.startsAt),
                            reason: t(`roster.left_out.${row.reason}`),
                        })}
                    </li>
                ))}
            </ul>
        </Alert>
    );
}

/** The steps that need nothing but a yes and a reason. */
function Confirm({
    open,
    busy,
    onClose,
    onSend,
}: {
    open: Open | null;
    busy: boolean;
    onClose: () => void;
    onSend: (
        method: 'post' | 'delete',
        url: string | null,
        data: Record<string, unknown>,
    ) => void;
}) {
    const { t } = useI18n();

    if (open === null || !('row' in open) || !isConfirmed(open.step)) {
        return null;
    }

    const { row } = open;
    const seat = open.step === 'take-off' ? open.seat : null;
    const step = seat === null ? open.step : 'remove';
    const [method, url] = (
        {
            publish: ['post', row.actions.publish],
            cancel: ['post', row.actions.cancel],
            delete: ['delete', row.actions.remove],
            remove: ['delete', seat?.removeUrl ?? null],
        } as const
    )[step as 'publish' | 'cancel' | 'delete' | 'remove'];

    return (
        <ConfirmDialog
            open
            onOpenChange={(isOpen) => (isOpen ? undefined : onClose())}
            tone={step === 'publish' ? 'confirm' : 'danger'}
            title={t(`roster.confirm.${step}.title`, {
                name: seat?.doctorName ?? '',
            })}
            description={
                seat === null ? (
                    t(`roster.confirm.${step}.body`)
                ) : (
                    <TakeOffWords
                        seat={seat}
                        seats={row.seats}
                        isDraft={!row.isPublished}
                    />
                )
            }
            confirmLabel={t(`roster.action.${step}`)}
            // "Cancel" beside "Cancel shift" would be one word for two opposite things.
            cancelLabel={
                step === 'cancel' ? t('roster.confirm.cancel.keep') : undefined
            }
            busy={busy}
            reasonRequired={{ minLength: 1, maxLength: 500 }}
            onConfirm={(reason) =>
                onSend(method, url, {
                    reason,
                    version: row.version,
                    // The planner read the list below; the server refuses when it is longer by now.
                    ...(step === 'publish'
                        ? { confirm: row.freeTimesRemoved.length > 0 }
                        : {}),
                })
            }
        >
            {step === 'publish' ? (
                <FreeTimes rows={row.freeTimesRemoved} />
            ) : null}
        </ConfirmDialog>
    );
}

function isConfirmed(step: Open['step']): boolean {
    return ['publish', 'cancel', 'delete', 'take-off'].includes(step);
}
