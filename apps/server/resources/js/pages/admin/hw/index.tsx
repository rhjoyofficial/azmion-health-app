// AD-64 the health worker beside a patient (plan-WP-24 decisions 20 to 22). One number, "found" or "not found", the code that
// the patient reads out, for whom it is, and the sessions that are open. The page never shows the number again, and "not
// found" has one sentence whatever the reason. A phone in the hand is the usual screen.
import { Search } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { OtpInput } from '@/kit/forms/otp-input';
import { PhoneInput } from '@/kit/forms/phone-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { HelpPageProps } from '@/types/assist-pages';

const CODE_LENGTH = 6;
const wrap = 'h-auto max-w-full self-start py-2 whitespace-normal';

/** One write at a time, and its errors. */
function useSending(run: RunAction) {
    const [busy, setBusy] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const send = (
        url: string,
        data: Record<string, string> = {},
        key: string = url,
    ) => {
        if (busy !== null) {
            return;
        }

        setBusy(key);
        setErrors({});
        run(
            { method: 'post', url, data },
            {
                onError: (failed) => setErrors(errorWords(failed)),
                onFinish: () => setBusy(null),
            },
        );
    };

    return { busy, errors, setErrors, send };
}

type Sending = ReturnType<typeof useSending>;

function LookUp({ url, sending }: { url: string; sending: Sending }) {
    const { t } = useI18n();
    const [phone, setPhone] = useState<string | null>(null);
    const { busy, errors, setErrors, send } = sending;

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();

                if (phone === null) {
                    setErrors({ phone: t('auth_errors.phone_invalid') });

                    return;
                }

                send(url, { phone });
            }}
        >
            <FormField
                label={t('assist.phone')}
                hint={t('assist.phone_hint')}
                error={errors.phone}
                required
            >
                {(control) => (
                    <PhoneInput
                        {...control}
                        autoComplete="off"
                        onValueChange={(result) => setPhone(result.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                icon={Search}
                loading={busy === url}
                className="self-start"
            >
                {t('assist.look_up')}
            </Button>
        </form>
    );
}

function Code({
    url,
    resendUrl,
    minutes,
    sending,
}: {
    url: string;
    resendUrl: string;
    minutes: number;
    sending: Sending;
}) {
    const { t } = useI18n();
    const [code, setCode] = useState('');
    const { busy, errors, setErrors, send } = sending;

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();

                if (code.length < CODE_LENGTH) {
                    setErrors({ code: t('assist.code_short') });

                    return;
                }

                send(url, { code });
                setCode('');
            }}
        >
            <p role="status" className="text-body text-text-primary">
                {t('assist.code_sent', { m: minutes })}
            </p>
            <FormField
                label={t('assist.code')}
                hint={t('assist.code_hint')}
                error={errors.code}
                required
            >
                {(control) => (
                    <OtpInput
                        {...control}
                        length={CODE_LENGTH}
                        autoComplete="off"
                        value={code}
                        onChange={setCode}
                    />
                )}
            </FormField>
            <div className="flex flex-wrap gap-3">
                <Button type="submit" loading={busy === url}>
                    {t('assist.check_code')}
                </Button>
                <Button
                    variant="secondary"
                    loading={busy === resendUrl}
                    onClick={() => send(resendUrl)}
                >
                    {t('assist.send_again')}
                </Button>
            </div>
        </form>
    );
}

export default function HelpAPatient({
    step,
    lookup,
    people,
    sessions,
    codeMinutes,
    actions,
}: HelpPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const sending = useSending(run);
    const { busy, errors, send } = sending;

    return (
        <AdminPage
            title={t('assist.title')}
            description={t('assist.intro')}
            activeKey="help-patients"
            dialog={dialog}
            className="max-w-3xl"
        >
            <OtherErrors errors={errors} fields={['phone', 'code']} />
            <AdminCard title={t(`assist.step.${step}`)}>
                {step === 'look' ? (
                    <>
                        {lookup !== null && !lookup.match ? (
                            <Alert
                                tone="warning"
                                announce
                                title={t('assist.not_found')}
                            >
                                {t('assist.not_found_text')}
                            </Alert>
                        ) : null}
                        <LookUp url={actions.lookUp} sending={sending} />
                    </>
                ) : null}
                {step === 'found' ? (
                    <>
                        <p
                            role="status"
                            className="text-body-strong text-text-primary"
                        >
                            {t('assist.found', {
                                initials: lookup?.initials ?? '',
                            })}
                        </p>
                        <p className="text-body text-text-secondary">
                            {t('assist.found_text')}
                        </p>
                        <Button
                            className={wrap}
                            loading={busy === actions.sendCode}
                            onClick={() => send(actions.sendCode)}
                        >
                            {t('assist.send_code')}
                        </Button>
                    </>
                ) : null}
                {step === 'code' ? (
                    <Code
                        url={actions.checkCode}
                        resendUrl={actions.sendCode}
                        minutes={codeMinutes}
                        sending={sending}
                    />
                ) : null}
                {step === 'pick' ? (
                    <ul className="flex flex-col gap-3">
                        {people.map((one) => (
                            <li key={one.id}>
                                <Button
                                    variant="secondary"
                                    className={wrap}
                                    loading={busy === one.id}
                                    onClick={() =>
                                        send(
                                            actions.pick,
                                            { person: one.id },
                                            one.id,
                                        )
                                    }
                                >
                                    {one.isHolder
                                        ? one.name
                                        : t('assist.child', { name: one.name })}
                                </Button>
                            </li>
                        ))}
                    </ul>
                ) : null}
                {step === 'look' ? null : (
                    <Button
                        variant="ghost"
                        className={wrap}
                        loading={busy === actions.startOver}
                        onClick={() => send(actions.startOver)}
                    >
                        {t('assist.start_over')}
                    </Button>
                )}
            </AdminCard>
            <AdminCard title={t('assist.open')}>
                {sessions.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('assist.none_open')}
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {sessions.map((one) => (
                            <li
                                key={one.id}
                                className="flex flex-wrap items-center justify-between gap-3 py-3"
                            >
                                <div className="min-w-0">
                                    <p className="text-body-strong wrap-anywhere text-text-primary">
                                        {one.name}
                                    </p>
                                    <p className="text-small text-text-secondary">
                                        {t('assist.until', {
                                            time: format.time(one.endsAt),
                                        })}
                                    </p>
                                </div>
                                <Button
                                    variant="secondary"
                                    loading={busy === one.endUrl}
                                    aria-label={t('assist.end_of', {
                                        name: one.name,
                                    })}
                                    onClick={() => send(one.endUrl)}
                                >
                                    {t('assist.end')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </AdminCard>
        </AdminPage>
    );
}
