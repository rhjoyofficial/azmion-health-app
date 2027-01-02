// What a person sent to a doctor on duty, and the answer (plan-WP-21, PA-77). No time is promised; once it is late the page says so and
// offers a visit.
import { Head, Link, usePage } from '@inertiajs/react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { EmergencyLine } from '@/kit/feedback/emergency';
import { UnpaidChat } from '@/kit/helper/unpaid-chat';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { useFresh } from '@/kit/support/use-fresh';
import type { DoctorAnswerPage } from '@/types/helper-pages';

const EVERY_MS = 60_000;

/** Paid, and no answer yet: what was paid and who can ask for it. Only what is true today: nothing goes back by itself, and no hour is named. */
function PaidFor({
    paid,
}: {
    paid: NonNullable<DoctorAnswerPage['chat']['paid']>;
}) {
    const { t, digits, grouping } = useI18n();
    const taka = formatMoney(paid.taka, { digits, grouping });
    if (paid.paymentUrl === null) {
        return <p>{t('helper_page.answer.late_paid_other', { taka })}</p>;
    }

    return (
        <>
            <p>
                {t(
                    paid.isAsked
                        ? 'helper_page.answer.late_asked'
                        : 'helper_page.answer.late_paid',
                    { taka },
                )}
            </p>
            <Button asChild variant="secondary" className={wrapButton}>
                <Link href={paid.paymentUrl}>
                    {t(
                        paid.isAsked
                            ? 'helper_page.answer.see_payment'
                            : 'helper_page.answer.ask_back',
                    )}
                </Link>
            </Button>
        </>
    );
}

export default function DoctorAnswer({
    barName,
    person,
    chat,
    bookUrl,
    helperUrl,
}: DoctorAnswerPage) {
    const { t } = useI18n();
    const { url } = usePage();
    const [path = ''] = url.split('?');
    const isOlder = url.includes('before=');
    useFresh(['chat'], EVERY_MS);
    const title = t('helper_page.answer.title', { name: person.name });
    const [oldest] = chat.lines;

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="helper"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
        >
            <Head title={t('helper_page.answer.head')} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
                <EmergencyLine />
                {chat.fee === null ? null : <UnpaidChat fee={chat.fee} />}
                {chat.state === 'unpaid_ended' ? (
                    <Alert
                        tone="info"
                        title={t('helper_page.answer.unpaid_ended')}
                    >
                        {t('helper_page.answer.unpaid_ended_text')}
                    </Alert>
                ) : null}
                {chat.state === 'waiting' ? (
                    <Alert tone="info" title={t('helper_page.answer.waiting')}>
                        {t('helper_page.answer.waiting_text')}
                    </Alert>
                ) : null}
                {chat.state === 'late' ? (
                    <Alert tone="warning" title={t('helper_page.answer.late')}>
                        <div className="flex flex-col items-start gap-3">
                            <p>{t('helper_page.answer.late_text')}</p>
                            {chat.paid === null ? null : (
                                <PaidFor paid={chat.paid} />
                            )}
                        </div>
                    </Alert>
                ) : null}
                {chat.state === 'closed' ? (
                    <Alert tone="info" title={t('helper_page.answer.closed')} />
                ) : null}
                <AccountCard title={t('helper_page.answer.lines')}>
                    {chat.hasMore && oldest !== undefined ? (
                        <Link
                            href={`${path}?before=${oldest.id}`}
                            className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                        >
                            {t('helper_page.older')}
                        </Link>
                    ) : null}
                    <ul className="flex min-w-0 flex-col gap-4">
                        {chat.lines.map((line) => (
                            <li
                                key={line.id}
                                className="flex min-w-0 flex-col gap-1"
                            >
                                <span className="flex flex-wrap items-baseline gap-x-2 text-caption-regular text-text-secondary">
                                    <span className="min-w-0 wrap-anywhere">
                                        {line.isDoctor
                                            ? (line.doctor ??
                                              t('helper_page.answer.a_doctor'))
                                            : t('helper_page.answer.sent')}
                                    </span>
                                    <DateText value={line.at} mode="datetime" />
                                </span>
                                <span className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                                    {line.text ?? t('helper_page.answer.file')}
                                </span>
                            </li>
                        ))}
                    </ul>
                    {isOlder ? (
                        <Link
                            href={path}
                            className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                        >
                            {t('helper_page.answer.newest')}
                        </Link>
                    ) : null}
                </AccountCard>
                <div className="flex flex-wrap gap-2">
                    <Button asChild className={wrapButton}>
                        <Link href={bookUrl}>
                            {t('helper_page.answer.book')}
                        </Link>
                    </Button>
                    {chat.isFromHelper ? (
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={helperUrl}>
                                {t('helper_page.answer.back')}
                            </Link>
                        </Button>
                    ) : null}
                </div>
            </div>
        </AuthWorkArea>
    );
}
