// AD-65 one booking that was made with help (plan-WP-24 decisions 24 to 27): the form as the patient says it, the yes to the consult by a code
// the patient reads out, and the page of the bank. There is no tick for the worker anywhere, and nothing here shows what the patient has
// stored or answered before.
import { Link, router } from '@inertiajs/react';
import { CircleCheck } from 'lucide-react';
import { useState } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { BeingChecked } from '@/kit/booking/being-checked';
import { HoldClock } from '@/kit/booking/hold-clock';
import { IntakeSection } from '@/kit/booking/intake-section';
import { Alert } from '@/kit/feedback/alert';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { PriceLines } from '@/kit/money/price-lines';
import { BookingBadge, DoctorLine, When } from '@/pages/patient/booking/parts';
import type { HelpBookingPageProps } from '@/types/assist-pages';
import { CODE_LENGTH, CodeField, useSending, wrap } from './parts';
import type { Sending } from './parts';

function Done({ children }: { children: string }) {
    return (
        <p
            role="status"
            className="flex items-start gap-2 text-body-strong text-text-success"
        >
            <Icon icon={CircleCheck} size="sm" className="mt-0.5 shrink-0" />
            {children}
        </p>
    );
}

/** The text is read aloud in the language of the patient; the code that is sent belongs to that text, and reading it out is the yes. */
function Yes({
    consent,
    minutes,
    sending,
}: {
    consent: HelpBookingPageProps['consent'];
    minutes: number;
    sending: Sending;
}) {
    const { t } = useI18n();
    const [picked, setPicked] = useState(0);
    const [code, setCode] = useState('');
    /** The text the last code was sent for: another text needs another code. */
    const [sentFor, setSentFor] = useState<string | null>(null);
    const { busy, errors, setErrors, send } = sending;
    const text = consent.texts[picked] ?? consent.texts[0];

    if (text === undefined) {
        return (
            <p className="text-body text-text-secondary">
                {t('assist.yes_not_now')}
            </p>
        );
    }

    const shown = `${text.version}.${text.locale}`;
    const isSent = sentFor === shown;
    const other = consent.texts.find((one) => one !== text);
    const ask = () => {
        setCode('');
        send(
            consent.codeUrl,
            { version: text.version, shown_locale: text.locale },
            { onSuccess: () => setSentFor(shown) },
        );
    };

    return (
        <form
            noValidate
            className="flex min-w-0 flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();

                if (!isSent) {
                    ask();

                    return;
                }

                if (code.length < CODE_LENGTH) {
                    setErrors({ code: t('assist.code_short') });

                    return;
                }

                send(consent.giveUrl, { code });
                setCode('');
            }}
        >
            <p className="text-body text-text-primary">
                {t('assist.yes_text')}
            </p>
            {other === undefined ? null : (
                <Button
                    variant="secondary"
                    className={wrap}
                    disabled={busy !== null}
                    onClick={() => setPicked(consent.texts.indexOf(other))}
                >
                    {t(`assist.read_in.${other.locale}`)}
                </Button>
            )}
            <h3
                lang={text.locale}
                className="text-body-strong text-text-primary"
            >
                {text.title}
            </h3>
            {/* In full, never in a box that scrolls: whoever says yes has heard the whole text. */}
            <div
                lang={text.locale}
                className="rounded-sm bg-surface-sunken p-3 text-body break-words whitespace-pre-line text-text-secondary"
            >
                {text.body}
            </div>
            {isSent ? (
                <>
                    <p role="status" className="text-body text-text-primary">
                        {t('assist.code_sent', { m: minutes })}
                    </p>
                    <CodeField
                        code={code}
                        onChange={setCode}
                        error={errors.code}
                    />
                </>
            ) : null}
            <div className="flex flex-wrap gap-3">
                <Button
                    type="submit"
                    className={wrap}
                    loading={
                        busy === (isSent ? consent.giveUrl : consent.codeUrl)
                    }
                >
                    {t(isSent ? 'assist.yes_check' : 'assist.yes_send')}
                </Button>
                {isSent ? (
                    <Button
                        variant="secondary"
                        className={wrap}
                        loading={busy === consent.codeUrl}
                        onClick={ask}
                    >
                        {t('assist.send_again')}
                    </Button>
                ) : null}
            </div>
        </form>
    );
}

export default function HelpBooking(page: HelpBookingPageProps) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const sending = useSending(run);
    const { busy, errors, send } = sending;
    const { booking, consent, pay } = page;
    const payUrl = pay?.url ?? null;

    return (
        <AdminPage
            title={t('assist.booking')}
            activeKey="help-patients"
            back={{ href: page.homeUrl, label: t('assist.back_session') }}
            dialog={dialog}
            className="max-w-3xl"
        >
            {page.barName === null ? null : (
                <ActingForPersonBar name={page.barName} />
            )}
            <OtherErrors errors={errors} fields={['code']} />
            <AdminCard>
                <DoctorLine booking={booking} headingLevel={2} />
                {booking.startsAt === null ? null : (
                    <p className="text-body-strong text-text-primary">
                        <When from={booking.startsAt} />
                    </p>
                )}
                <BookingBadge status={booking.status} />
                {pay === null || page.payBy === null ? null : (
                    <HoldClock
                        payBy={page.payBy}
                        serverNow={page.serverNow}
                        onOver={() => router.reload()}
                    />
                )}
                {page.callUrl === null ? null : (
                    <Button asChild className={wrap}>
                        <Link href={page.callUrl}>{t('assist.to_call')}</Link>
                    </Button>
                )}
            </AdminCard>
            {page.isFormWritten ? (
                <AdminCard title={t('booking_steps.form.title')}>
                    <Done>{t('assist.form_written')}</Done>
                    <p className="text-body text-text-secondary">
                        {t('assist.form_written_text')}
                    </p>
                </AdminCard>
            ) : null}
            {page.form === null ? null : (
                <IntakeSection
                    step={{
                        questions: page.form.questions,
                        answers: [],
                        version: null,
                        saveUrl: page.form.saveUrl,
                        earlier: null,
                    }}
                    readers={null}
                />
            )}
            <AdminCard title={t('booking_steps.consent.title')}>
                {consent.isGiven ? (
                    <Done>{t('assist.yes_given')}</Done>
                ) : (
                    <Yes
                        consent={consent}
                        minutes={page.codeMinutes}
                        sending={sending}
                    />
                )}
            </AdminCard>
            {pay === null ? null : (
                <AdminCard title={t('assist.pay')}>
                    {pay.checkedUntil === null ? (
                        <>
                            {pay.isPractice ? (
                                <Alert
                                    tone="info"
                                    title={t('payments.pay.practice')}
                                />
                            ) : null}
                            <PriceLines
                                lines={pay.lines}
                                totalLabel={t('assist.pay_total')}
                                totalTaka={pay.toPayTaka}
                            />
                            {consent.isGiven ? null : (
                                <Alert
                                    tone="warning"
                                    title={t('assist.pay_without_yes')}
                                />
                            )}
                            <p className="text-body text-text-secondary">
                                {t(
                                    payUrl === null
                                        ? 'assist.pay_closed'
                                        : 'assist.pay_text',
                                )}
                            </p>
                            {payUrl === null ? null : (
                                <Button
                                    className={wrap}
                                    loading={busy === payUrl}
                                    onClick={() =>
                                        send(payUrl, {
                                            use_wallet: false,
                                            total: pay.toPayTaka,
                                        })
                                    }
                                >
                                    {t('assist.pay_go')}
                                </Button>
                            )}
                        </>
                    ) : (
                        <BeingChecked until={pay.checkedUntil} />
                    )}
                </AdminCard>
            )}
        </AdminPage>
    );
}
