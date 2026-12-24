// AD-14, the three forms of the roster: a shift and its times, a doctor for a seat, a week to copy.
// Every one asks for a reason (it goes to the audit log). Times are typed as Bangladesh time and
// sent as they are typed; the server knows the zone.
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { addDays, dhakaDay, firstOpenDay } from '@/kit/doctors/shift-parts';
import { Sheet } from '@/kit/feedback/sheet';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { TimeInput } from '@/kit/forms/time-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    RosterPageProps,
    RosterShift,
    ShiftDoctorChoice,
    ShiftFacts,
    ShiftSeat,
} from '@/types/doctors-pages';

const KINDS: ShiftFacts['kind'][] = ['instant_gp', 'speciality', 'chat_review'];
const ROLES: ShiftSeat['role'][] = ['duty_doctor', 'supervisor'];
const REASON_MAX = 500;

type SheetProps = {
    busy: boolean;
    errors: Record<string, string>;
    onClose: () => void;
    onSend: (data: Record<string, unknown>) => void;
};

function FormSheet({
    title,
    description,
    busy,
    isReady,
    reasonLabel,
    submitLabel,
    errors,
    onClose,
    onSubmit,
    children,
}: {
    title: string;
    description: string;
    busy: boolean;
    isReady: boolean;
    reasonLabel: string;
    submitLabel: string;
    errors: Record<string, string>;
    onClose: () => void;
    onSubmit: (reason: string) => void;
    children: ReactNode;
}) {
    const [reason, setReason] = useState('');

    return (
        <Sheet
            open
            onOpenChange={(open) => (open || busy ? undefined : onClose())}
            title={title}
            description={description}
            footer={
                <Button
                    block
                    loading={busy}
                    disabled={!isReady || reason.trim() === ''}
                    onClick={() => onSubmit(reason.trim())}
                >
                    {submitLabel}
                </Button>
            }
        >
            <div className="flex flex-col gap-4 px-4 pt-1 pb-2">
                {children}
                <FormField label={reasonLabel} error={errors.reason} required>
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={2}
                            maxLength={REASON_MAX}
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    )}
                </FormField>
            </div>
        </Sheet>
    );
}

/** "20:00" in Dhaka, for the time box. */
function dhakaTime(moment: string): string {
    return new Date(Date.parse(moment) + 6 * 3_600_000)
        .toISOString()
        .slice(11, 16);
}

export function ShiftSheet({
    row,
    monday,
    specialities,
    maxHours,
    busy,
    errors,
    onClose,
    onSend,
}: SheetProps & {
    /** The shift to change; null for a new one. */
    row: RosterShift | null;
    monday: string;
    specialities: RosterPageProps['specialities'];
    maxHours: number;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const shift = row?.shift ?? null;
    const [kind, setKind] = useState<string>(shift?.kind ?? 'instant_gp');
    const [speciality, setSpeciality] = useState(
        // The contract names the speciality of a shift by its words; the words of a speciality are its own.
        specialities.find((item) => item.name.en === shift?.speciality?.en)
            ?.id ?? '',
    );
    const [startDay, setStartDay] = useState<string | null>(
        shift ? dhakaDay(shift.startsAt) : firstOpenDay(monday),
    );
    const [startTime, setStartTime] = useState<string | null>(
        shift ? dhakaTime(shift.startsAt) : null,
    );
    const [endDay, setEndDay] = useState<string | null>(
        shift ? dhakaDay(shift.endsAt) : firstOpenDay(monday),
    );
    const [endTime, setEndTime] = useState<string | null>(
        shift ? dhakaTime(shift.endsAt) : null,
    );
    const isReady =
        startDay !== null &&
        startTime !== null &&
        endDay !== null &&
        endTime !== null &&
        (kind !== 'speciality' || speciality !== '');

    return (
        <FormSheet
            title={t(row ? 'roster.action.edit' : 'roster.action.new')}
            description={
                row?.isPublished
                    ? t('roster.confirm.save.body')
                    : t('roster.field.times_hint', {
                          hours: format.number(maxHours),
                      })
            }
            busy={busy}
            isReady={isReady}
            reasonLabel={t(row ? 'roster.reason.save' : 'roster.reason.create')}
            submitLabel={t('roster.action.save')}
            errors={errors}
            onClose={onClose}
            onSubmit={(reason) =>
                onSend({
                    kind,
                    speciality_id: kind === 'speciality' ? speciality : null,
                    starts_at: `${startDay} ${startTime}`,
                    ends_at: `${endDay} ${endTime}`,
                    reason,
                })
            }
        >
            <FormField
                label={t('roster.field.kind')}
                error={errors.kind}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        value={kind}
                        onChange={(event) => setKind(event.target.value)}
                        options={KINDS.map((value) => ({
                            value,
                            label: t(`roster.kind.${value}`),
                        }))}
                    />
                )}
            </FormField>
            {kind === 'speciality' ? (
                <FormField
                    label={t('roster.field.speciality')}
                    error={errors.speciality_id}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={speciality}
                            onChange={(event) =>
                                setSpeciality(event.target.value)
                            }
                            options={specialities.map((item) => ({
                                value: item.id,
                                label: item.name[locale],
                            }))}
                        />
                    )}
                </FormField>
            ) : null}
            <div className="grid grid-cols-2 gap-3">
                <FormField
                    label={t('roster.field.start_day')}
                    error={errors.starts_at}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            value={startDay}
                            onValueChange={(result) => {
                                // The end follows the start until it is set to another day.
                                if (endDay === startDay) {
                                    setEndDay(result.value);
                                }

                                setStartDay(result.value);
                            }}
                        />
                    )}
                </FormField>
                <FormField label={t('roster.field.start_time')} required>
                    {(control) => (
                        <TimeInput
                            {...control}
                            value={startTime}
                            onValueChange={(result) =>
                                setStartTime(result.value)
                            }
                        />
                    )}
                </FormField>
                <FormField
                    label={t('roster.field.end_day')}
                    error={errors.ends_at}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            value={endDay}
                            onValueChange={(result) => setEndDay(result.value)}
                        />
                    )}
                </FormField>
                <FormField label={t('roster.field.end_time')} required>
                    {(control) => (
                        <TimeInput
                            {...control}
                            value={endTime}
                            onValueChange={(result) => setEndTime(result.value)}
                        />
                    )}
                </FormField>
            </div>
        </FormSheet>
    );
}

export function SeatSheet({
    choices,
    busy,
    errors,
    onClose,
    onSend,
}: SheetProps & { choices: ShiftDoctorChoice[] }) {
    const { t } = useI18n();
    const [role, setRole] = useState<string>('duty_doctor');
    const [doctorId, setDoctorId] = useState('');
    const fitting = choices.filter((doctor) =>
        doctor.roles.some((held) => held === role),
    );

    return (
        <FormSheet
            title={t('roster.action.add')}
            description={t('roster.confirm.add.body')}
            busy={busy}
            isReady={doctorId !== ''}
            reasonLabel={t('roster.reason.any')}
            submitLabel={t('roster.action.add')}
            errors={errors}
            onClose={onClose}
            onSubmit={(reason) => onSend({ doctor_id: doctorId, role, reason })}
        >
            <FormField
                label={t('roster.field.role')}
                hint={t('roster.field.role_hint')}
                error={errors.role}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        value={role}
                        onChange={(event) => {
                            setRole(event.target.value);
                            setDoctorId('');
                        }}
                        options={ROLES.map((value) => ({
                            value,
                            label: t(`roster.role.${value}`),
                        }))}
                    />
                )}
            </FormField>
            <FormField
                label={t('roster.field.doctor')}
                hint={
                    fitting.length === 0
                        ? t('roster.field.no_choice')
                        : undefined
                }
                error={errors.doctor_id}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        value={doctorId}
                        onChange={(event) => setDoctorId(event.target.value)}
                        options={fitting.map((doctor) => ({
                            value: doctor.doctorId,
                            label: doctor.name,
                        }))}
                    />
                )}
            </FormField>
        </FormSheet>
    );
}

export function CopySheet({
    monday,
    busy,
    errors,
    onClose,
    onSend,
}: SheetProps & { monday: string }) {
    const { t } = useI18n();
    const [from, setFrom] = useState<string | null>(monday);
    const [to, setTo] = useState<string | null>(addDays(monday, 7));

    return (
        <FormSheet
            title={t('roster.action.copy')}
            description={t('roster.confirm.copy.body')}
            busy={busy}
            isReady={from !== null && to !== null}
            reasonLabel={t('roster.reason.any')}
            submitLabel={t('roster.action.copy')}
            errors={errors}
            onClose={onClose}
            onSubmit={(reason) => onSend({ from, to, reason })}
        >
            <FormField
                label={t('roster.field.from_week')}
                error={errors.from}
                required
            >
                {(control) => (
                    <DateInput
                        {...control}
                        value={from}
                        onValueChange={(result) => setFrom(result.value)}
                    />
                )}
            </FormField>
            <FormField
                label={t('roster.field.to_week')}
                error={errors.to}
                required
            >
                {(control) => (
                    <DateInput
                        {...control}
                        value={to}
                        onValueChange={(result) => setTo(result.value)}
                    />
                )}
            </FormField>
        </FormSheet>
    );
}
