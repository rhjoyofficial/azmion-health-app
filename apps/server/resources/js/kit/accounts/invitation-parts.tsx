// Two small parts every invitation form shares (plan-WP-08 decisions 14 and 21).
// NumberConfirmDialog: the number is confirmed once before anything is sent, with what will happen.
// IssuedCode: the 6-digit code of the invitation just sent, to pass on by voice. The server sends
// it once (a one-time flash); this only prints it. It is never put in a state that outlives the
// page, a URL, the document title or a browser store, and it stays in Latin digits so that it is
// read out and typed the same way on both phones.
import { Phone } from 'lucide-react';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { useIntoView } from './account-page';

export function NumberConfirmDialog({
    open,
    onOpenChange,
    phone,
    description,
    confirmLabel,
    onConfirm,
    busy = false,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The number as it will be sent (the person typed it just now, so it is shown whole). */
    phone: string;
    /** What happens after "yes", in one or two plain sentences. */
    description: string;
    confirmLabel: string;
    onConfirm: () => void;
    busy?: boolean;
}) {
    const { t } = useI18n();

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Phone}
            title={t('accounts.number.confirm_title', { phone })}
            description={description}
            confirmLabel={confirmLabel}
            cancelLabel={t('accounts.number.change')}
            busy={busy}
            onConfirm={onConfirm}
        />
    );
}

export function IssuedCode({ code }: { code: string | null }) {
    const { t } = useI18n();
    const box = useIntoView(code);

    if (!code) {
        return null;
    }

    return (
        <div ref={box}>
            <Alert
                tone="success"
                announce
                title={t('accounts.invitation.sent')}
            >
                <div className="flex flex-col gap-2">
                    <p className="text-label text-text-primary">
                        {t('accounts.invitation.code_label')}
                    </p>
                    <p
                        dir="ltr"
                        translate="no"
                        className="self-start rounded-sm bg-surface-card px-3 py-1 text-h1 tracking-[0.3em] text-text-primary tabular-nums"
                    >
                        {code}
                    </p>
                    <p>{t('accounts.invitation.code_tell')}</p>
                    <p>{t('accounts.invitation.code_once')}</p>
                </div>
            </Alert>
        </div>
    );
}
