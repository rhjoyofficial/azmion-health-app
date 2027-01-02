// A login for somebody at a partner: the number typed twice, the name, and why. The PIN of the office is asked again.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { useAdminRun } from '@/kit/layouts/admin-page';

export function LoginSheet({
    url,
    onClose,
}: {
    url: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [phone, setPhone] = useState<string | null>(null);
    const [again, setAgain] = useState<string | null>(null);
    const [name, setName] = useState('');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const differs = phone !== null && again !== null && phone !== again;
    const isReady =
        phone !== null &&
        phone === again &&
        name.trim().length >= 2 &&
        reason.trim() !== '';

    const save = () => {
        if (!isReady || busy) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url,
                data: {
                    phone,
                    phoneAgain: again,
                    displayName: name.trim(),
                    reason: reason.trim(),
                },
            },
            {
                onSuccess: onClose,
                onError: (sent) => setErrors(sent),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => (open ? null : onClose())}
            title={t('partners.add_login')}
            description={t('partners.add_login_text')}
            footer={
                <Button loading={busy} disabled={!isReady} onClick={save}>
                    {t('partners.add_login')}
                </Button>
            }
        >
            <div className="flex flex-col gap-4 px-4">
                {errors.form ? (
                    <Alert tone="danger" title={errors.form} announce />
                ) : null}
                <FormField
                    label={t('partners.login_name')}
                    error={errors.displayName}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={80}
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('partners.login_phone')}
                    error={errors.phone}
                    required
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            onValueChange={(result) => setPhone(result.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('partners.login_phone_again')}
                    error={
                        differs
                            ? t('partners.phone_differs')
                            : errors.phoneAgain
                    }
                    required
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            onValueChange={(result) => setAgain(result.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('admin_common.reason.label')}
                    error={errors.reason}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={500}
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    )}
                </FormField>
            </div>
            {dialog}
        </Sheet>
    );
}
