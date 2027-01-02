// What was ordered and how it went: only for whoever looks after the partners.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { Alert } from '@/kit/feedback/alert';
import { formatPhoneLocal } from '@/kit/forms/parse';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    OfficeOrderDetails,
    OfficeReport,
    OrderKind,
    OrderPhone,
} from '@/types/service-pages';
import { Fact, Facts } from './facts';

/** What the history says to the partner with "you" has words of its own here. */
const ABOUT_PARTNER = [
    'placed',
    'sent',
    'sent_to_pharmacy',
    'priced',
    'declined_no_time',
    'declined_too_far',
    'declined_cannot_do',
    'declined_other',
    'partner_silent',
    'partner_reminded',
];

export function Details({
    details,
    kind,
    onWithdraw,
}: {
    details: OfficeOrderDetails;
    kind: OrderKind | null;
    onWithdraw: (url: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <>
            <AdminCard title={t('office_orders.lines')}>
                <Facts>
                    {kind === null ? null : (
                        <Fact label={t('office_orders.kind')}>
                            {t(`office_orders.kind.${kind}`)}
                        </Fact>
                    )}
                    {details.visitFrom === null ||
                    details.visitTo === null ? null : (
                        <Fact label={t('office_orders.visit')}>
                            {format.dateTime(details.visitFrom)}
                            {' - '}
                            {format.time(details.visitTo)}
                        </Fact>
                    )}
                </Facts>
                <ul className="flex flex-col gap-2">
                    {details.lines.map((line, index) => (
                        <li
                            key={index}
                            className="text-body wrap-anywhere text-text-primary"
                        >
                            {line.name}
                            {line.quantity === 1
                                ? null
                                : ` × ${format.number(line.quantity)}`}
                        </li>
                    ))}
                </ul>
                <PatientPhone url={details.phoneUrl} />
            </AdminCard>
            {details.reports.length === 0 ? null : (
                <AdminCard title={t('office_orders.reports')}>
                    <ul className="flex flex-col gap-4">
                        {details.reports.map((report) => (
                            <Report
                                key={report.withdrawUrl ?? report.keptAt}
                                report={report}
                                onWithdraw={onWithdraw}
                            />
                        ))}
                    </ul>
                </AdminCard>
            )}
            <AdminCard title={t('office_orders.history')}>
                <Timeline label={t('office_orders.history')}>
                    {details.history.map((event, index) => {
                        const isLast = index === details.history.length - 1;

                        return (
                            <TimelineItem
                                key={index}
                                state={isLast ? 'current' : 'done'}
                                last={isLast}
                                title={
                                    event.note === null
                                        ? t(
                                              `office_orders.status.${event.status}`,
                                          )
                                        : ABOUT_PARTNER.includes(event.note)
                                          ? t(
                                                `office_orders.event.${event.note}`,
                                            )
                                          : t(
                                                `partner_desk.event.${event.note}`,
                                            )
                                }
                                meta={format.dateTime(event.at)}
                            />
                        );
                    })}
                </Timeline>
            </AdminCard>
        </>
    );
}

function Report({
    report,
    onWithdraw,
}: {
    report: OfficeReport;
    onWithdraw: (url: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { withdrawUrl } = report;

    return (
        <li className="flex flex-col items-start gap-1 text-body text-text-primary">
            <span>
                {t('office_orders.report_line', {
                    count: report.pages,
                    date: format.dateTime(report.keptAt),
                })}
            </span>
            {report.withdrawnAt === null ? null : (
                <span className="text-text-secondary">
                    {t('office_orders.report_gone', {
                        date: format.dateTime(report.withdrawnAt),
                    })}
                </span>
            )}
            {withdrawUrl === null ? null : (
                <Button
                    variant="secondary"
                    onClick={() => onWithdraw(withdrawUrl)}
                >
                    {t('office_orders.withdraw')}
                </Button>
            )}
        </li>
    );
}

function PatientPhone({ url }: { url: string }) {
    const { t, digits } = useI18n();
    const [phone, setPhone] = useState<OrderPhone | null>(null);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);

    const ask = async () => {
        setBusy(true);
        setFailed(false);
        const answer = await requestJson<{ data: OrderPhone }>(url);
        setBusy(false);

        if (answer.ok) {
            setPhone(answer.data.data);
        } else {
            setFailed(true);
        }
    };

    if (phone !== null) {
        return (
            <div role="status" className="flex flex-col items-start gap-2">
                {phone.number === null ? (
                    <p className="text-body text-text-primary">
                        {t('office_orders.phone_none')}
                    </p>
                ) : (
                    <Button asChild variant="secondary">
                        <a href={`tel:${phone.number.replace(/[^\d+]/g, '')}`}>
                            {applyDigits(
                                formatPhoneLocal(phone.number),
                                digits,
                            )}
                        </a>
                    </Button>
                )}
                {phone.name === null ? null : (
                    <p className="text-body wrap-anywhere text-text-primary">
                        {t('office_orders.phone_of', { name: phone.name })}
                    </p>
                )}
            </div>
        );
    }

    return (
        <div className="flex flex-col items-start gap-2">
            <Button
                variant="secondary"
                loading={busy}
                className="h-auto min-h-touch max-w-full py-2 whitespace-normal"
                onClick={() => void ask()}
            >
                {t('office_orders.phone')}
            </Button>
            <p className="text-caption-regular text-text-secondary">
                {t('office_orders.phone_hint')}
            </p>
            {failed ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('office_orders.phone_failed')}
                />
            ) : null}
        </div>
    );
}
