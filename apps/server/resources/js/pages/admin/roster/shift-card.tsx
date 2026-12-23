// AD-14, one shift of the week as operations plan it: its times, who sits on it, what is missing
// before it can be published, and the steps the server allows now (a step without an address has
// no button).
import { Ban, Pencil, Plus, Send, Trash2 } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import {
    SeatList,
    ShiftStatusBadge,
    useShiftWords,
} from '@/kit/doctors/shift-parts';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { RosterShift, ShiftSeat } from '@/types/doctors-pages';

export type ShiftStep = 'edit' | 'add' | 'publish' | 'cancel' | 'delete';

export function ShiftCard({
    row,
    onStep,
    onRemove,
}: {
    row: RosterShift;
    onStep: (step: ShiftStep) => void;
    onRemove: (seat: ShiftSeat) => void;
}) {
    const { t } = useI18n();
    const words = useShiftWords();
    const { actions, seats, shift, isPublished } = row;
    const holds = (role: ShiftSeat['role']) =>
        seats.some((seat) => seat.role === role);
    const isOver = shift.status === 'closed' || shift.status === 'cancelled';

    return (
        <AdminCard
            headingLevel={3}
            title={words.time(shift)}
            description={words.kind(shift)}
            actions={<ShiftStatusBadge shift={shift} isDraft={!isPublished} />}
        >
            {seats.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('roster.seats.none')}
                </p>
            ) : (
                <SeatList seats={seats} onRemove={onRemove} />
            )}
            {isOver || (holds('supervisor') && holds('duty_doctor')) ? null : (
                <div className="flex flex-wrap gap-2">
                    {holds('supervisor') ? null : (
                        <Badge tone="warning">
                            {t('roster.seats.no_supervisor')}
                        </Badge>
                    )}
                    {holds('duty_doctor') ? null : (
                        <Badge tone="warning">
                            {t('roster.seats.no_duty_doctor')}
                        </Badge>
                    )}
                </div>
            )}
            <FreeTimes rows={row.freeTimesRemoved} />
            <div className="mt-auto flex flex-wrap gap-2">
                {actions.addMember === null ? null : (
                    <Button
                        variant="secondary"
                        size="sm"
                        icon={Plus}
                        onClick={() => onStep('add')}
                    >
                        {t('roster.action.add')}
                    </Button>
                )}
                {actions.save === null ? null : (
                    <Button
                        variant="secondary"
                        size="sm"
                        icon={Pencil}
                        onClick={() => onStep('edit')}
                    >
                        {t('roster.action.edit')}
                    </Button>
                )}
                {actions.publish === null ? null : (
                    <Button
                        size="sm"
                        icon={Send}
                        disabled={!holds('supervisor') || !holds('duty_doctor')}
                        onClick={() => onStep('publish')}
                    >
                        {t('roster.action.publish')}
                    </Button>
                )}
                {actions.cancel === null ? null : (
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={Ban}
                        onClick={() => onStep('cancel')}
                    >
                        {t('roster.action.cancel')}
                    </Button>
                )}
                {actions.remove === null ? null : (
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={Trash2}
                        onClick={() => onStep('delete')}
                    >
                        {t('roster.action.delete')}
                    </Button>
                )}
            </div>
        </AdminCard>
    );
}

/** The free times that leave the shop when this draft is published (decision 41). */
export function FreeTimes({
    rows,
}: {
    rows: { doctorName: string; count: number }[];
}) {
    const { t } = useI18n();
    const format = useFormat();

    return rows.length === 0 ? null : (
        <div className="rounded-md bg-surface-sunken p-3 text-small text-text-primary">
            <p className="font-medium">{t('roster.free_times.title')}</p>
            <ul>
                {rows.map((row) => (
                    <li key={row.doctorName}>
                        {t('roster.free_times.row', {
                            name: row.doctorName,
                            count: format.number(row.count),
                        })}
                    </li>
                ))}
            </ul>
        </div>
    );
}
