// AD-15, one booking on the page of the office (plan-WP-12 decisions 28 to 31 and 46): who and when,
// whom to call, what happened, what is owed back, and the cancel for a patient. No form, no recording
// and no ticked sign ever comes here.
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    DoctorOutLine,
    EarlierTime,
    OfficeBookingPage,
    OfficeCancel,
    RefundLine,
} from '@/types/booking-pages';
import { ASK_FIELD, AskRefund } from './ask-refund';
import { NoShow } from './no-show';
import {
    BookingMarks,
    CallNote,
    Fact,
    WhoToCall,
    useActedByWords,
    FailureLine,
} from './parts';
import type { OfficeFailure } from './parts';

/** Everything, in basis points. */
const ALL = 10000;

export default function OfficeBooking({
    booking,
    version,
    steps,
    earlier,
    refund,
    cancelReason,
    doctorOut,
    cannotComeUrl,
    cancel,
    noShow,
    askRefundUrl,
    listUrl,
}: OfficeBookingPage) {
    const { t } = useI18n();
    const format = useFormat();
    const actedBy = useActedByWords();
    /** Of the cancel: it stays in the window until the next try. */
    const [failure, setFailure] = useState<OfficeFailure | null>(null);
    const { run, dialog } = useAdminRun();
    const [cancelling, setCancelling] = useState(false);
    const [busy, setBusy] = useState(false);
    // What was refused about money back is said where its button stood.
    const problem = Object.entries(usePage().props.errors ?? {}).find(
        ([field, words]) => field !== ASK_FIELD && Boolean(words),
    )?.[1];

    return (
        <AdminPage
            title={t('booking_office.one.title')}
            activeKey="bookings"
            back={{ href: listUrl, label: t('booking_office.one.back') }}
            dialog={dialog}
        >
            {problem === undefined ? null : (
                <Alert tone="danger" title={problem} announce />
            )}
            <AdminCard title={t('booking_office.one.facts')}>
                <BookingMarks row={booking} />
                <dl className="grid grid-cols-2 gap-3 lg:grid-cols-3">
                    <Fact label={t('booking_office.row.patient')}>
                        {booking.patientName ??
                            t('booking_office.row.nameless')}
                    </Fact>
                    <Fact label={t('booking_office.row.time')}>
                        {booking.startsAt === null
                            ? t('booking_office.row.no_time')
                            : format.dateTime(booking.startsAt)}
                    </Fact>
                    <Fact label={t('booking_office.row.number')}>
                        {booking.number}
                    </Fact>
                    <Fact label={t('booking_office.row.doctor')}>
                        {booking.doctorName ??
                            t('booking_office.row.doctor_nameless')}
                    </Fact>
                    <Fact label={t('booking_office.row.mode')}>
                        {t(`booking.mode.${booking.mode}`)}
                    </Fact>
                    <Fact label={t('booking_office.row.booked_by')}>
                        {actedBy(booking.bookedBy)}
                    </Fact>
                    <Fact label={t('booking_office.row.fee')}>
                        {format.money(booking.feeTaka)}
                    </Fact>
                </dl>
                <WhoToCall row={booking} />
                <CallNote row={booking} />
            </AdminCard>
            {noShow === null ? null : (
                <NoShow
                    noShow={noShow}
                    feeTaka={booking.feeTaka}
                    problem={problem}
                    run={run}
                    askRefund={<AskRefund url={askRefundUrl} />}
                />
            )}
            {refund === null ? null : <Refund refund={refund} />}
            {cancelReason === null ? null : (
                <AdminCard title={t('booking_office.one.cancel_reason')}>
                    <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                        {cancelReason}
                    </p>
                </AdminCard>
            )}
            {doctorOut === null ? null : <DoctorOut line={doctorOut} />}
            <AdminCard title={t('booking_office.one.steps')}>
                <Timeline label={t('booking_office.one.steps')}>
                    {steps.map((step, index) => {
                        const at = format.dateTime(step.at);
                        const isLast = index === steps.length - 1;

                        return (
                            <TimelineItem
                                key={`${step.to}-${step.at}-${index}`}
                                state={isLast ? 'current' : 'done'}
                                last={isLast}
                                title={t(`booking.status.${step.to}`)}
                                meta={
                                    step.byStaffName === null
                                        ? at
                                        : t('booking_office.one.step_by', {
                                              at,
                                              name: step.byStaffName,
                                          })
                                }
                            />
                        );
                    })}
                </Timeline>
            </AdminCard>
            {earlier.length === 0 ? null : <Earlier times={earlier} />}
            {noShow?.isSettled ? null : <AskRefund url={askRefundUrl} />}
            {cannotComeUrl === null ? null : (
                <Button
                    asChild
                    variant="secondary"
                    className="self-start max-sm:self-stretch"
                >
                    <Link href={cannotComeUrl}>
                        {t('booking_doctor_out.office.open')}
                    </Link>
                </Button>
            )}
            {cancel === null ? null : (
                <>
                    <Button
                        variant="danger"
                        className="self-start max-sm:self-stretch"
                        onClick={() => {
                            setFailure(null);
                            setCancelling(true);
                        }}
                    >
                        {t('booking_office.cancel.open')}
                    </Button>
                    <CancelDialog
                        open={cancelling}
                        onOpenChange={setCancelling}
                        cancel={cancel}
                        feeTaka={booking.feeTaka}
                        problem={problem}
                        failure={failure}
                        busy={busy}
                        onConfirm={(gives, reason) => {
                            setBusy(true);
                            setFailure(null);
                            run(
                                {
                                    method: 'post',
                                    url: cancel.url,
                                    data: {
                                        gives,
                                        share_bp: cancel.ruleBp,
                                        reason,
                                        version,
                                    },
                                },
                                {
                                    // A refusal or a failure leaves the dialog open with the words typed so far.
                                    onServerFailed: () =>
                                        setFailure('server_failed'),
                                    onLineDead: () => setFailure('line_dead'),
                                    onSuccess: () => setCancelling(false),
                                    onFinish: () => setBusy(false),
                                },
                            );
                        }}
                    />
                </>
            )}
        </AdminPage>
    );
}

function CancelDialog({
    open,
    onOpenChange,
    cancel,
    feeTaka,
    problem,
    failure,
    busy,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    cancel: OfficeCancel;
    feeTaka: number;
    problem: string | undefined;
    failure: OfficeFailure | null;
    busy: boolean;
    onConfirm: (gives: 'rule' | 'all', reason: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [gives, setGives] = useState<'rule' | 'all'>('rule');
    const { ruleBp, ruleTaka } = cancel;
    // Unpaid, or all of it by the rule: there is nothing to choose.
    const hasChoice = ruleBp !== null && ruleBp < ALL;

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="danger"
            title={t('booking_office.cancel.title')}
            description={t('booking_office.cancel.body')}
            confirmLabel={t('booking_office.cancel.confirm')}
            cancelLabel={t('booking_office.cancel.keep')}
            busy={busy}
            reasonRequired={{
                minLength: 10,
                maxLength: 500,
                label: t('booking_office.cancel.reason'),
                hint: t('booking_office.cancel.reason_hint'),
            }}
            onConfirm={(reason) =>
                onConfirm(hasChoice ? gives : 'rule', reason ?? '')
            }
        >
            {problem === undefined ? null : (
                <Alert tone="danger" title={problem} announce />
            )}
            <FailureLine failure={failure} />
            {hasChoice ? (
                <RadioGroup
                    label={t('booking_office.cancel.gives')}
                    name="gives"
                    required
                    disabled={busy}
                    value={gives}
                    onChange={setGives}
                    options={[
                        {
                            value: 'rule',
                            label:
                                ruleBp === 0
                                    ? t('booking_office.cancel.gives_rule_none')
                                    : t('booking_office.cancel.gives_rule', {
                                          taka: format.money(ruleTaka ?? 0),
                                      }),
                        },
                        {
                            value: 'all',
                            label: t('booking_office.cancel.gives_all', {
                                taka: format.money(feeTaka),
                            }),
                            hint: t('booking_office.cancel.gives_all_hint'),
                        },
                    ]}
                />
            ) : (
                <p className="text-body-strong text-text-primary">
                    {ruleBp === null
                        ? t('booking_office.cancel.unpaid')
                        : t('booking_office.cancel.all_only', {
                              taka: format.money(ruleTaka ?? feeTaka),
                          })}
                </p>
            )}
        </ConfirmDialog>
    );
}

/** What was done when the doctor could not come. The reason stands only here (plan-WP-19 decision 19). */
function DoctorOut({ line }: { line: DoctorOutLine }) {
    const { t } = useI18n();
    const format = useFormat();
    const at = format.dateTime(line.at);

    return (
        <AdminCard title={t('booking_doctor_out.office.title')}>
            <p className="text-body-strong text-text-primary">
                {t(
                    line.action === 'pass'
                        ? `booking_doctor_out.office.pass.${line.decision}`
                        : `booking_doctor_out.office.${line.action}`,
                )}
            </p>
            <p className="text-body text-text-secondary">
                {line.byStaffName === null
                    ? t('booking_doctor_out.office.at', { at })
                    : t('booking_doctor_out.office.at_by', {
                          at,
                          name: line.byStaffName,
                      })}
            </p>
            {line.reason === null ? null : (
                <dl className="flex flex-col gap-1">
                    <dt className="text-caption-regular text-text-secondary">
                        {t('booking_doctor_out.office.reason')}
                    </dt>
                    <dd className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                        {line.reason}
                    </dd>
                </dl>
            )}
        </AdminCard>
    );
}

function Refund({ refund }: { refund: RefundLine }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard title={t('booking_office.one.refund')}>
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p className="text-body-strong">
                    {refund.taka === null
                        ? t(`booking_office.one.refund_state.${refund.state}`)
                        : format.money(refund.taka)}
                </p>
                {refund.taka === null ? null : (
                    <p>
                        {t(`booking_office.one.refund_state.${refund.state}`)}
                    </p>
                )}
                {refund.walletTaka > 0 ? (
                    <p>
                        {t('booking_office.one.refund_wallet', {
                            taka: format.money(refund.walletTaka),
                        })}
                    </p>
                ) : null}
                {refund.nettedTaka > 0 ? (
                    <p>
                        {t('booking_office.one.refund_netted', {
                            taka: format.money(refund.nettedTaka),
                        })}
                    </p>
                ) : null}
                {refund.reason === null ? null : (
                    <p>{t(`booking.refund.reason.${refund.reason}`)}</p>
                )}
                <p className="text-text-secondary">
                    {t('booking_office.one.refund_decided', {
                        at: format.dateTime(refund.decidedAt),
                    })}
                </p>
            </div>
        </AdminCard>
    );
}

function Earlier({ times }: { times: EarlierTime[] }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard title={t('booking_office.one.earlier')}>
            <ul className="flex flex-col gap-3">
                {times.map((time) => (
                    <li
                        key={time.movedAt}
                        className="text-body text-text-primary"
                    >
                        {t('booking_office.one.earlier_line', {
                            from: format.dateTime(time.from),
                            at: format.dateTime(time.movedAt),
                        })}
                        {time.doctorCouldNotCome ? (
                            <span className="block text-text-secondary">
                                {t('booking_office.one.earlier_doctor')}
                            </span>
                        ) : null}
                    </li>
                ))}
            </ul>
        </AdminCard>
    );
}
