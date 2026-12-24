// AD-12, find one doctor login by its exact sign-in number (plan-WP-11 decision 4, R9 (a)): for an applicant who forgot the
// PIN before the application was sent, so that no list shows them. The server leads to the page or says that nothing was
// found, and never why; the number is not kept in an address or in the session.
import { Search } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { RestOfErrors } from '@/kit/doctors/form-parts';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { useAdminRun } from '@/kit/layouts/admin-page';
import type { StaffWrite } from '@/types/doctors-pages';
import { NumberField, emptyPhone } from './number-field';
import type { Phone } from './number-field';

/** The field of the dialog that shows its own message. */
const FIELDS = ['phone'] as const;

export function FindByPhone({ find }: { find: StaffWrite }) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [isOpen, setIsOpen] = useState(false);
    const [phone, setPhone] = useState<Phone>(emptyPhone);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const close = () => setIsOpen(false);

    const open = () => {
        setPhone(emptyPhone);
        setErrors({});
        setIsOpen(true);
    };

    const send = (reason?: string) => {
        if (phone.value === null) {
            setErrors({ phone: t('admin_staff.error.phone_invalid') });

            return;
        }

        setIsBusy(true);
        setErrors({});
        run(
            {
                method: 'post',
                url: find.url,
                data: { phone: phone.value, reason },
            },
            {
                onSuccess: close,
                onDeferred: close,
                onError: setErrors,
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <>
            <Button variant="secondary" icon={Search} onClick={open}>
                {t('doctors_admin.find.open')}
            </Button>
            {isOpen ? (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => (next ? undefined : close())}
                    title={t('doctors_admin.find.title')}
                    description={t('doctors_admin.find.body')}
                    confirmLabel={t('doctors_admin.find.send')}
                    tone="confirm"
                    reasonRequired={{ minLength: 1, maxLength: 500 }}
                    busy={isBusy}
                    onConfirm={send}
                >
                    <NumberField
                        label={t('doctors_admin.find.phone')}
                        error={errors.phone}
                        disabled={isBusy}
                        value={phone}
                        onChange={setPhone}
                    />
                    <RestOfErrors errors={errors} shown={FIELDS} />
                </ConfirmDialog>
            ) : null}
            {dialog}
        </>
    );
}
