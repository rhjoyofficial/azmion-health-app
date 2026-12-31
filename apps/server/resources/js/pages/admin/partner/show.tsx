// AD-63: one order for the partner that does it. The server sends the phone and the address only while the order is open, and an address
// for a tap only while the tap means something.
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    DeclineReason,
    PartnerOrderPage,
    WithdrawReason,
} from '@/types/service-pages';
import { Medicine } from './parts/medicine';
import type { OfferedLine } from './parts/medicine';
import { orderWord } from './parts/words';

export default function PartnerOrder(props: PartnerOrderPage) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const { run, dialog } = useAdminRun();
    const { order, patient, contact, actions } = props;
    const [busy, setBusy] = useState(false);
    const [asks, setAsks] = useState<'decline' | 'complete' | null>(null);
    const [reason, setReason] = useState<DeclineReason | null>(null);
    /** The report that is being taken back, by its address. */
    const [withdraws, setWithdraws] = useState<string | null>(null);
    const [wrong, setWrong] = useState<WithdrawReason | null>(null);
    const [name, setName] = useState(props.visitor?.name ?? '');
    const [phone, setPhone] = useState(props.visitor?.phone ?? '');

    const send = (
        url: string | null,
        data: Record<string, string | OfferedLine[]> = {},
    ) => {
        if (url === null || busy) {
            return;
        }

        setBusy(true);
        run(
            { method: 'post', url, data },
            {
                onSuccess: () => {
                    setAsks(null);
                    setWithdraws(null);
                },
                onError: () => {
                    setAsks(null);
                    setWithdraws(null);
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <AdminPage
            title={t('partner_desk.order', { number: order.number })}
            activeKey="partner-orders"
            back={{ href: props.listUrl, label: t('partner_desk.back') }}
            dialog={dialog}
        >
            {errors.form ? (
                <Alert tone="warning" title={errors.form} announce />
            ) : null}
            <AdminCard title={t(`partner_desk.kind.${order.kind}`)}>
                <div className="flex flex-wrap items-center gap-2">
                    <Badge
                        tone={
                            order.status === 'requested' ? 'warning' : 'neutral'
                        }
                    >
                        {t(`partner_desk.${orderWord(order)}`)}
                    </Badge>
                </div>
                {order.answerBy === null ? null : (
                    <p className="text-body text-text-primary">
                        {t('partner_desk.answer_by', {
                            time: format.dateTime(order.answerBy),
                        })}
                    </p>
                )}
                <dl className="grid gap-3 sm:grid-cols-2">
                    {patient === null ? null : (
                        <>
                            <Fact label={t('partner_desk.patient')}>
                                {patient.name ?? t('partner_desk.unknown')}
                            </Fact>
                            <Fact label={t('partner_desk.age')}>
                                {patient.age === null
                                    ? t('partner_desk.unknown')
                                    : format.number(patient.age)}
                            </Fact>
                            <Fact label={t('partner_desk.sex')}>
                                {patient.sex === null
                                    ? t('partner_desk.unknown')
                                    : t(`partner_desk.sex.${patient.sex}`)}
                            </Fact>
                        </>
                    )}
                    {order.visitFrom === null ? null : (
                        <Fact label={t('partner_desk.visit')}>
                            {format.dateTime(order.visitFrom)}
                        </Fact>
                    )}
                    {contact === null ? null : (
                        <Fact label={t('partner_desk.phone')}>
                            {contact.phone === null ? (
                                t('partner_desk.unknown')
                            ) : (
                                <a
                                    href={`tel:${contact.phone}`}
                                    className="inline-flex min-h-touch items-center underline"
                                >
                                    {contact.phone}
                                </a>
                            )}
                        </Fact>
                    )}
                    {contact === null || contact.address === null ? null : (
                        <Fact label={t('partner_desk.address')}>
                            {contact.address}
                            {contact.area === null ? null : (
                                <span className="block">{contact.area}</span>
                            )}
                        </Fact>
                    )}
                    {props.shareTaka === null ? null : (
                        <Fact label={t('partner_desk.share')}>
                            {format.money(props.shareTaka)}
                        </Fact>
                    )}
                </dl>
                {contact === null ? (
                    <p className="text-body text-text-secondary">
                        {t(
                            patient === null
                                ? 'partner_desk.medicine_gone'
                                : 'partner_desk.contact_gone',
                        )}
                    </p>
                ) : null}
            </AdminCard>
            {props.lines.length === 0 ? null : (
                <AdminCard title={t('partner_desk.lines')}>
                    <ul className="flex flex-col gap-2 text-body text-text-primary">
                        {props.lines.map((line, index) => (
                            <li key={index}>{line.name}</li>
                        ))}
                    </ul>
                </AdminCard>
            )}
            {props.medicine === null ? null : (
                <Medicine
                    medicine={props.medicine}
                    errors={errors}
                    busy={busy}
                    onOffer={
                        actions.offer === null || !props.medicine.isValid
                            ? null
                            : (lines) => send(actions.offer, { lines })
                    }
                />
            )}
            {actions.accept === null && actions.decline === null ? null : (
                <div className="flex flex-wrap gap-3 max-sm:flex-col">
                    {actions.accept === null ? null : (
                        <Button
                            loading={busy && asks === null}
                            onClick={() => send(actions.accept)}
                        >
                            {t('partner_desk.accept')}
                        </Button>
                    )}
                    {actions.decline === null ? null : (
                        <Button
                            variant="secondary"
                            onClick={() => setAsks('decline')}
                        >
                            {t('partner_desk.decline')}
                        </Button>
                    )}
                </div>
            )}
            {actions.visitor === null ? null : (
                <AdminCard
                    title={t('partner_desk.visitor')}
                    description={t('partner_desk.visitor_hint')}
                >
                    <FormField
                        label={t('partner_desk.visitor_name')}
                        error={errors.name}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                value={name}
                                maxLength={80}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('partner_desk.visitor_phone')}
                        error={errors.phone}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode="tel"
                                value={phone}
                                maxLength={20}
                                onChange={(event) =>
                                    setPhone(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        variant="secondary"
                        className="self-start max-sm:self-stretch"
                        disabled={name.trim().length < 2}
                        loading={busy}
                        onClick={() => send(actions.visitor, { name, phone })}
                    >
                        {t('partner_desk.visitor_save')}
                    </Button>
                </AdminCard>
            )}
            {actions.sample === null ? null : (
                <Button
                    className="self-start max-sm:self-stretch"
                    loading={busy}
                    onClick={() => send(actions.sample)}
                >
                    {t('partner_desk.sample')}
                </Button>
            )}
            {actions.report === null && props.reports.length === 0 ? null : (
                <AdminCard title={t('partner_desk.reports')}>
                    {props.reports.length === 0 ? null : (
                        <ul className="flex flex-col gap-4">
                            {props.reports.map((report) => (
                                <li
                                    key={report.keptAt}
                                    className="flex flex-col items-start gap-1 text-body text-text-primary"
                                >
                                    <span>
                                        {t('partner_desk.report_line', {
                                            count: report.pages,
                                            date: format.dateTime(
                                                report.keptAt,
                                            ),
                                        })}
                                    </span>
                                    {report.withdrawnAt === null ? null : (
                                        <span className="text-text-secondary">
                                            {t('partner_desk.report_gone', {
                                                date: format.dateTime(
                                                    report.withdrawnAt,
                                                ),
                                            })}
                                        </span>
                                    )}
                                    {report.withdrawUntil === null ? null : (
                                        <>
                                            <span className="text-text-secondary">
                                                {t(
                                                    'partner_desk.report_until',
                                                    {
                                                        date: format.dateTime(
                                                            report.withdrawUntil,
                                                        ),
                                                    },
                                                )}
                                            </span>
                                            <Button
                                                variant="secondary"
                                                onClick={() =>
                                                    setWithdraws(
                                                        report.withdrawUrl,
                                                    )
                                                }
                                            >
                                                {t('partner_desk.withdraw')}
                                            </Button>
                                        </>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {actions.report === null ? null : (
                        <Button
                            asChild
                            className="self-start max-sm:self-stretch"
                        >
                            <Link href={actions.report}>
                                {t('partner_desk.report_add')}
                            </Link>
                        </Button>
                    )}
                </AdminCard>
            )}
            {actions.packed === null ? null : (
                <Button
                    className="self-start max-sm:self-stretch"
                    loading={busy}
                    onClick={() => send(actions.packed)}
                >
                    {t('partner_desk.packed')}
                </Button>
            )}
            {actions.onTheWay === null ? null : (
                <Button
                    className="self-start max-sm:self-stretch"
                    loading={busy}
                    onClick={() => send(actions.onTheWay)}
                >
                    {t('partner_desk.on_the_way')}
                </Button>
            )}
            {actions.complete === null ? null : (
                <Button
                    className="self-start max-sm:self-stretch"
                    onClick={() => setAsks('complete')}
                >
                    {t('partner_desk.complete')}
                </Button>
            )}
            <AdminCard title={t('partner_desk.history')}>
                <Timeline label={t('partner_desk.history')}>
                    {props.history.map((event, index) => (
                        <TimelineItem
                            key={index}
                            state={
                                index === props.history.length - 1
                                    ? 'current'
                                    : 'done'
                            }
                            last={index === props.history.length - 1}
                            title={
                                event.note === null
                                    ? t(
                                          `partner_desk.${orderWord({ ...event, kind: order.kind })}`,
                                      )
                                    : t(`partner_desk.event.${event.note}`)
                            }
                            meta={format.dateTime(event.at)}
                        />
                    ))}
                </Timeline>
            </AdminCard>
            <ConfirmDialog
                open={asks === 'decline'}
                onOpenChange={(open) => setAsks(open ? 'decline' : null)}
                tone="danger"
                title={t('partner_desk.decline_ask')}
                description={t('partner_desk.decline_body')}
                confirmLabel={t('partner_desk.decline')}
                cancelLabel={t('partner_desk.keep')}
                busy={busy}
                onConfirm={() => {
                    if (reason !== null) {
                        send(actions.decline, { reason });
                    }
                }}
            >
                <RadioGroup
                    label={t('partner_desk.reason')}
                    value={reason}
                    required
                    options={props.reasons.map((one) => ({
                        value: one,
                        label: t(`partner_desk.reason.${one}`),
                    }))}
                    onChange={setReason}
                />
            </ConfirmDialog>
            <ConfirmDialog
                open={withdraws !== null}
                onOpenChange={(open) => (open ? null : setWithdraws(null))}
                tone="danger"
                title={t('partner_desk.withdraw_ask')}
                description={t('partner_desk.withdraw_body')}
                confirmLabel={t('partner_desk.withdraw')}
                cancelLabel={t('partner_desk.keep')}
                busy={busy}
                onConfirm={() => {
                    if (wrong !== null) {
                        send(withdraws, { reason: wrong });
                    }
                }}
            >
                <RadioGroup
                    label={t('partner_desk.withdraw_reason')}
                    value={wrong}
                    required
                    options={props.withdrawReasons.map((one) => ({
                        value: one,
                        label: t(`partner_desk.withdraw_reason.${one}`),
                    }))}
                    onChange={setWrong}
                />
            </ConfirmDialog>
            <ConfirmDialog
                open={asks === 'complete'}
                onOpenChange={(open) => setAsks(open ? 'complete' : null)}
                title={t('partner_desk.complete_ask')}
                description={t('partner_desk.complete_body')}
                confirmLabel={t('partner_desk.complete')}
                cancelLabel={t('partner_desk.keep')}
                busy={busy}
                onConfirm={() => send(actions.complete)}
            />
        </AdminPage>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-caption text-text-secondary">{label}</dt>
            <dd className="text-body wrap-anywhere text-text-primary">
                {children}
            </dd>
        </div>
    );
}
