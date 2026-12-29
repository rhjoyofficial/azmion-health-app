// DC-18, a doctor's own shifts (plan-WP-11 decisions 42 and 43, group E1; no frame of WP-11 is
// drawn, so it is built from the kit). Top: the duty switch. Then the published shifts of the week
// with the supervisor's name and no other. A supervisor also gets the duty doctors of the shifts
// they look after. The parts about swaps are group E2's (./swap-request, ./swap-answer).
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CalendarClock, Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { keepUnlessStale, unlessExpired } from '@/kit/data/stale-write';
import { DutyStatusSwitch } from '@/kit/doctors/duty-status-switch';
import {
    MissingSeats,
    SeatList,
    ShiftStatusBadge,
    TakeOffWords,
    missingRoles,
    WeekNav,
    dhakaDay,
    useShiftWords,
} from '@/kit/doctors/shift-parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    OwnShift,
    ShiftSeat,
    ShiftsPageProps,
    SupervisedShift,
} from '@/types/doctors-pages';
import SwapAnswer from './swap-answer';
import SwapRequest from './swap-request';

export default function ConsoleShifts(props: ShiftsPageProps) {
    const { t } = useI18n();
    const errors = usePage().props.errors ?? {};
    const problem = Object.values(errors).find((words) => words !== '');

    return (
        <AuthWorkArea
            surface="console"
            title={t('roster.my.title')}
            activeKey="shifts"
        >
            <Head title={t('roster.my.title')} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                {props.consentDueUrl === null ? null : (
                    <Alert tone="warning" title={t('roster.consent.title')}>
                        <p>{t('roster.consent.body')}</p>
                        <Link
                            href={props.consentDueUrl}
                            className="inline-flex min-h-touch items-center font-medium underline underline-offset-4"
                        >
                            {t('roster.consent.open')}
                        </Link>
                    </Alert>
                )}
                {problem === undefined ? null : (
                    <Alert tone="danger" title={problem} announce />
                )}
                <AdminCard title={t('roster.duty.title')}>
                    <DutyStatusSwitch duty={props.duty} />
                </AdminCard>
                <SwapAnswer
                    swapAsks={props.swapAsks}
                    swapDecisions={props.swapDecisions}
                    seatChoices={props.seatChoices}
                />
                <WeekNav week={props.week} />
                <section className="flex flex-col gap-3">
                    <h2 className="text-h2 text-text-primary">
                        {t('roster.my.list')}
                    </h2>
                    {props.shifts.length === 0 ? (
                        <StateBlock
                            kind="empty"
                            icon={CalendarClock}
                            title={t('roster.my.empty.title')}
                            message={t('roster.my.empty.message')}
                        />
                    ) : (
                        <ul className="flex flex-col gap-3">
                            {props.shifts.map((shift) => (
                                <li key={shift.shift.id}>
                                    <OwnShiftCard
                                        shift={shift}
                                        colleagues={props.colleagues}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                {props.supervised.length === 0 ? null : (
                    <Supervised
                        shifts={props.supervised}
                        choices={props.seatChoices}
                    />
                )}
            </div>
        </AuthWorkArea>
    );
}

function OwnShiftCard({
    shift,
    colleagues,
}: {
    shift: OwnShift;
    colleagues: ShiftsPageProps['colleagues'];
}) {
    const { t } = useI18n();
    const words = useShiftWords();

    return (
        <AdminCard
            headingLevel={3}
            title={words.day(dhakaDay(shift.shift.startsAt))}
            actions={<ShiftStatusBadge shift={shift.shift} />}
        >
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p>{words.time(shift.shift)}</p>
                <p className="text-text-secondary">{words.kind(shift.shift)}</p>
                <p className="text-text-secondary">
                    {t('roster.my.role', {
                        role: t(`roster.role.${shift.myRole}`),
                    })}
                </p>
                {shift.supervisorName === null ? null : (
                    <p className="text-text-secondary">
                        {t('roster.my.supervisor', {
                            name: shift.supervisorName,
                        })}
                    </p>
                )}
            </div>
            <SwapRequest shift={shift} colleagues={colleagues} />
        </AdminCard>
    );
}

function Supervised({
    shifts,
    choices,
}: {
    shifts: SupervisedShift[];
    choices: ShiftsPageProps['seatChoices'];
}) {
    const { t } = useI18n();
    const words = useShiftWords();
    const [adding, setAdding] = useState<SupervisedShift | null>(null);
    const [removing, setRemoving] = useState<{
        shift: SupervisedShift;
        seat: ShiftSeat;
    } | null>(null);
    const [doctorId, setDoctorId] = useState('');
    const [busy, setBusy] = useState(false);
    const close = () => {
        setAdding(null);
        setRemoving(null);
        setDoctorId('');
    };
    // The answer, yes or no, stands on the page: the dialog closes either way.
    const options = {
        preserveScroll: true,
        preserveState: keepUnlessStale,
        onSuccess: close,
        onError: unlessExpired(close),
        onFinish: () => setBusy(false),
    };

    const add = () => {
        if (!adding?.addMemberUrl || doctorId === '') {
            return;
        }

        setBusy(true);
        router.post(
            adding.addMemberUrl,
            {
                doctor_id: doctorId,
                role: 'duty_doctor',
                version: adding.version,
            },
            options,
        );
    };

    const remove = () => {
        if (!removing?.seat.removeUrl) {
            return;
        }

        setBusy(true);
        router.visit(removing.seat.removeUrl, {
            method: 'delete',
            data: { version: removing.shift.version },
            ...options,
        });
    };

    return (
        <section className="flex flex-col gap-3">
            <div className="flex flex-col gap-1">
                <h2 className="text-h2 text-text-primary">
                    {t('roster.my.supervised')}
                </h2>
                <p className="text-body text-text-secondary">
                    {t('roster.my.supervised_hint')}
                </p>
            </div>
            <ul className="flex flex-col gap-3">
                {shifts.map((row) => (
                    <li key={row.shift.id}>
                        <AdminCard
                            headingLevel={3}
                            title={words.day(dhakaDay(row.shift.startsAt))}
                            description={`${words.time(row.shift)} · ${words.kind(row.shift)}`}
                            actions={<ShiftStatusBadge shift={row.shift} />}
                        >
                            <SeatList
                                seats={row.seats}
                                onRemove={(seat) =>
                                    setRemoving({ shift: row, seat })
                                }
                            />
                            <MissingSeats
                                shift={row.shift}
                                lacks={missingRoles(row.seats)}
                            />
                            {row.addMemberUrl === null ? null : (
                                <Button
                                    variant="secondary"
                                    icon={Plus}
                                    className="self-start"
                                    onClick={() => setAdding(row)}
                                >
                                    {t('roster.action.add')}
                                </Button>
                            )}
                        </AdminCard>
                    </li>
                ))}
            </ul>
            <Sheet
                open={adding !== null}
                onOpenChange={(open) => (open ? undefined : close())}
                title={t('roster.action.add')}
                description={
                    adding === null
                        ? undefined
                        : `${words.day(dhakaDay(adding.shift.startsAt))}, ${words.time(adding.shift)}`
                }
                footer={
                    <Button
                        block
                        loading={busy}
                        disabled={doctorId === ''}
                        onClick={add}
                    >
                        {t('roster.action.add')}
                    </Button>
                }
            >
                <div className="px-4 pt-1 pb-2">
                    <FormField
                        label={t('roster.field.doctor')}
                        hint={
                            choices.length === 0
                                ? t('roster.field.no_choice')
                                : undefined
                        }
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={doctorId}
                                onChange={(event) =>
                                    setDoctorId(event.target.value)
                                }
                                options={choices.map((doctor) => ({
                                    value: doctor.doctorId,
                                    label: doctor.name,
                                }))}
                            />
                        )}
                    </FormField>
                </div>
            </Sheet>
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => (open ? undefined : close())}
                tone="danger"
                title={t('roster.confirm.remove.title', {
                    name: removing?.seat.doctorName ?? '',
                })}
                description={
                    removing === null ? undefined : (
                        <TakeOffWords
                            seat={removing.seat}
                            seats={removing.shift.seats}
                        />
                    )
                }
                confirmLabel={t('roster.action.remove')}
                busy={busy}
                onConfirm={remove}
            />
        </section>
    );
}
