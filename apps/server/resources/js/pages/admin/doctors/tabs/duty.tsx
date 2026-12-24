// AD-12, tab "duty" (plan-WP-11 decision 57). Owner: group E1. Which duty roles the doctor holds,
// who may change them (an admin, with the second step and a reason), and the shifts to come.
import { Save } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import {
    CannotWork,
    MissingSeats,
    ShiftStatusBadge,
    dhakaDay,
    useShiftWords,
} from '@/kit/doctors/shift-parts';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { DoctorDutyTab } from '@/types/doctors-pages';
import type { DoctorTabProps } from './registry';

type RoleCode = DoctorDutyTab['roles'][number];

const ROLES: RoleCode[] = ['DUT', 'SUP'];

export default function DutyTab({ data }: DoctorTabProps<'duty'>) {
    const { t } = useI18n();
    const words = useShiftWords();

    return (
        <div className="flex flex-col gap-6">
            <AdminCard
                title={t('roster.tab_duty.roles')}
                description={t('roster.tab_duty.roles_hint')}
            >
                {data.saveRoles === null ? (
                    <div className="flex flex-wrap gap-2">
                        {data.roles.length === 0
                            ? t('roster.tab_duty.none')
                            : data.roles.map((role) => (
                                  <Badge key={role} tone="primary">
                                      {t(`roster.role_code.${role}`)}
                                  </Badge>
                              ))}
                    </div>
                ) : (
                    // Another set of roles from the server starts the ticks again.
                    <RoleForm
                        key={data.rolesVersion}
                        data={data}
                        url={data.saveRoles.url}
                    />
                )}
            </AdminCard>
            <AdminCard title={t('roster.tab_duty.shifts')}>
                {data.shifts.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('roster.tab_duty.shifts_none')}
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {data.shifts.map(
                            ({ shift, role, cannotWork, lacks }) => (
                                <li
                                    key={shift.id}
                                    className="flex flex-wrap items-center justify-between gap-3 py-3"
                                >
                                    <div className="min-w-0">
                                        <p className="text-body text-text-primary">
                                            {words.day(
                                                dhakaDay(shift.startsAt),
                                            )}
                                        </p>
                                        <p className="text-small text-text-secondary">
                                            {`${words.time(shift)} · ${words.kind(shift)}`}
                                        </p>
                                    </div>
                                    <span className="flex flex-wrap gap-2">
                                        <CannotWork why={cannotWork} />
                                        <MissingSeats
                                            shift={shift}
                                            lacks={lacks ?? []}
                                        />
                                        <Badge>
                                            {t(`roster.role.${role}`)}
                                        </Badge>
                                        <ShiftStatusBadge shift={shift} />
                                    </span>
                                </li>
                            ),
                        )}
                    </ul>
                )}
            </AdminCard>
        </div>
    );
}

function RoleForm({ data, url }: { data: DoctorDutyTab; url: string }) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [roles, setRoles] = useState<RoleCode[]>(data.roles);
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const isChanged = ROLES.some(
        (role) => roles.includes(role) !== data.roles.includes(role),
    );
    const close = () => setAsking(false);

    const save = (reason?: string) => {
        setBusy(true);
        setProblem(null);
        run(
            {
                method: 'put',
                url,
                data: { roles, expected: data.rolesVersion, reason },
            },
            {
                onSuccess: close,
                onDeferred: close,
                onError: (errors) => {
                    setProblem(Object.values(errors)[0] ?? null);
                    close();
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div className="flex flex-col gap-3">
            {ROLES.map((role) => (
                <Checkbox
                    key={role}
                    label={t(`roster.role_code.${role}`)}
                    hint={t(`roster.tab_duty.role_hint.${role}`)}
                    checked={roles.includes(role)}
                    onCheckedChange={(checked) =>
                        setRoles(
                            ROLES.filter((one) =>
                                one === role
                                    ? checked === true
                                    : roles.includes(one),
                            ),
                        )
                    }
                />
            ))}
            {problem === null ? null : (
                <p role="alert" className="text-body text-text-danger">
                    {problem}
                </p>
            )}
            <Button
                icon={Save}
                className="self-start"
                disabled={!isChanged}
                onClick={() => setAsking(true)}
            >
                {t('roster.tab_duty.save')}
            </Button>
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('roster.tab_duty.confirm.title')}
                description={t('roster.tab_duty.confirm.body')}
                confirmLabel={t('roster.tab_duty.save')}
                busy={busy}
                reasonRequired={{ minLength: 1, maxLength: 500 }}
                onConfirm={save}
            />
            {dialog}
        </div>
    );
}
