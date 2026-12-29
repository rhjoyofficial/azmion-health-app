// Who is woken by a danger word (plan-WP-15 decision 34): nobody to five phones, each only after a code that was sent to it was typed
// here. Admins, each change with a fresh second step.
import { TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { OtpInput } from '@/kit/forms/otp-input';
import { PhoneInput } from '@/kit/forms/phone-input';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { AlarmPhonesPage } from '@/types/support-pages';

type Run = ReturnType<typeof useAdminRun>['run'];
type AlarmPhone = AlarmPhonesPage['phones'][number];

export default function AlarmPhones({
    phones,
    most,
    waiting,
    phonesUrl,
}: AlarmPhonesPage) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [removing, setRemoving] = useState<AlarmPhone | null>(null);
    const [isOther, setOther] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    return (
        <AdminPage
            title={t('support_office.phones.title')}
            description={t('support_office.phones.description', { n: most })}
            activeKey="alarm-phones"
            dialog={dialog}
        >
            <OtherErrors errors={errors} fields={[]} />
            {phones.length === 0 ? (
                <Alert
                    tone="danger"
                    title={t('support_office.phones.none.title')}
                >
                    {t('support_office.phones.none.body')}
                </Alert>
            ) : (
                <AdminCard title={t('support_office.phones.list')}>
                    <ul className="flex flex-col divide-y divide-border-default">
                        {phones.map((one) => (
                            <li
                                key={one.place}
                                className="flex flex-wrap items-center justify-between gap-3 py-3"
                            >
                                <div className="flex min-w-0 flex-col items-start gap-1">
                                    <span className="text-body-strong break-words text-text-primary">
                                        {one.name}
                                    </span>
                                    <span
                                        dir="ltr"
                                        className="text-body whitespace-nowrap text-text-secondary"
                                    >
                                        {one.phone}
                                    </span>
                                    {one.isLoginClosed ? (
                                        <Badge
                                            tone="danger"
                                            icon={TriangleAlert}
                                        >
                                            {t('support_office.phones.closed')}
                                        </Badge>
                                    ) : null}
                                </div>
                                <Button
                                    variant="secondary"
                                    aria-label={`${t('support_office.phones.remove')}: ${one.name}`}
                                    onClick={() => setRemoving(one)}
                                >
                                    {t('support_office.phones.remove')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                </AdminCard>
            )}
            {waiting !== null && !isOther ? (
                <CodeForm
                    waiting={waiting}
                    url={`${phonesUrl}/confirm`}
                    run={run}
                    onOther={() => setOther(true)}
                />
            ) : phones.length < most ? (
                <NewPhone
                    url={phonesUrl}
                    run={run}
                    onSent={() => setOther(false)}
                />
            ) : null}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setRemoving(null);
                    }
                }}
                tone="danger"
                title={t('support_office.phones.remove.title', {
                    name: removing?.name ?? '',
                })}
                description={t('support_office.phones.remove.body')}
                confirmLabel={t('support_office.phones.remove')}
                busy={busy}
                onConfirm={() => {
                    if (removing === null) {
                        return;
                    }

                    setBusy(true);
                    setErrors({});
                    run(
                        {
                            method: 'delete',
                            url: `${phonesUrl}/${removing.place}`,
                            data: { phone: removing.phone },
                        },
                        {
                            onSuccess: () => setRemoving(null),
                            onError: (found) => {
                                setRemoving(null);
                                setErrors(found as Record<string, string>);
                            },
                            onDeferred: () => setBusy(false),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            />
        </AdminPage>
    );
}

function NewPhone({
    url,
    run,
    onSent,
}: {
    url: string;
    run: Run;
    onSent: () => void;
}) {
    const { t } = useI18n();
    const [name, setName] = useState('');
    const [phone, setPhone] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    return (
        <AdminCard title={t('support_office.phones.add')}>
            <form
                noValidate
                autoComplete="off"
                className="flex max-w-md flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    const missing = {
                        ...(name.trim() === ''
                            ? { name: t('forms.required') }
                            : {}),
                        ...(phone === null
                            ? { phone: t('auth_errors.phone_invalid') }
                            : {}),
                    };
                    setErrors(missing);

                    if (Object.keys(missing).length > 0 || busy) {
                        return;
                    }

                    setBusy(true);
                    run(
                        {
                            method: 'post',
                            url,
                            data: { name: name.trim(), phone },
                        },
                        {
                            onSuccess: onSent,
                            onError: (found) =>
                                setErrors(found as Record<string, string>),
                            onDeferred: () => setBusy(false),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            >
                <OtherErrors errors={errors} fields={['name', 'phone']} />
                <FormField
                    label={t('support_office.phones.name')}
                    hint={t('support_office.phones.name_hint')}
                    error={errors.name}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            value={name}
                            maxLength={60}
                            disabled={busy}
                            onChange={(event) => setName(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('support_office.phones.phone')}
                    error={errors.phone}
                    required
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            disabled={busy}
                            onValueChange={({ value }) => setPhone(value)}
                        />
                    )}
                </FormField>
                <Button type="submit" loading={busy} className="self-start">
                    {t('support_office.phones.send_code')}
                </Button>
            </form>
        </AdminCard>
    );
}

function CodeForm({
    waiting,
    url,
    run,
    onOther,
}: {
    waiting: { name: string; phone: string };
    url: string;
    run: Run;
    onOther: () => void;
}) {
    const { t } = useI18n();
    const [code, setCode] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    return (
        <AdminCard title={waiting.name}>
            <form
                noValidate
                autoComplete="off"
                className="flex max-w-md flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    setErrors(
                        code === '' ? { code: t('forms.required') } : {},
                    );

                    if (code === '' || busy) {
                        return;
                    }

                    setBusy(true);
                    run(
                        { method: 'post', url, data: { code } },
                        {
                            onError: (found) => {
                                setCode('');
                                setErrors(found as Record<string, string>);
                            },
                            onDeferred: () => setBusy(false),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            >
                <OtherErrors errors={errors} fields={['code']} />
                <FormField
                    label={t('support_office.phones.code')}
                    hint={t('support_office.phones.code_hint', {
                        phone: waiting.phone,
                    })}
                    error={errors.code}
                    required
                >
                    {(control) => (
                        <OtpInput
                            {...control}
                            value={code}
                            disabled={busy}
                            onChange={setCode}
                        />
                    )}
                </FormField>
                <div className="flex flex-wrap gap-3">
                    <Button type="submit" loading={busy}>
                        {t('support_office.phones.confirm')}
                    </Button>
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={busy}
                        onClick={onOther}
                    >
                        {t('support_office.phones.other')}
                    </Button>
                </div>
            </form>
        </AdminCard>
    );
}
