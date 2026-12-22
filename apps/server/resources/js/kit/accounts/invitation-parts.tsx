// The small parts the invitation forms share (plan-WP-08 decisions 14 and 21).
// NumberConfirmDialog: the number is confirmed once before anything is sent, with what will happen.
// WaitingInvitation: one invitation of an adult that waits, and its cancel button.
// IssuedCode: the 6-digit code of the invitation just sent, to pass on by voice. The server sends
// it once (a one-time flash); this only prints it. It is never put in a state that outlives the
// page, a URL, the document title or a browser store, and it stays in Latin digits so that it is
// read out and typed the same way on both phones.
import { Phone } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { formatPhoneNational } from '@/kit/forms/parse';
import { useI18n } from '@/kit/i18n/i18n';
import type { SentInvitationRow } from '@/types/accounts-pages';
import { useIntoView, wrapButton } from './account-page';

/** "+880 1712-345678": the number as the form shows it. */
function shownNumber(e164: string): string {
    return `+880 ${formatPhoneNational(e164.replace(/^\+880/, ''))}`;
}

export function NumberConfirmDialog({
    open,
    onOpenChange,
    phone,
    description,
    confirmLabel,
    onConfirm,
    busy = false,
    children,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The number as it will be sent, E.164 (the person typed it just now: shown whole); null = none yet. */
    phone: string | null;
    /** What happens after "yes", in one or two plain sentences. */
    description: string;
    confirmLabel: string;
    onConfirm: () => void;
    busy?: boolean;
    /** What the "yes" gives, under the words. */
    children?: ReactNode;
}) {
    const { t } = useI18n();

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Phone}
            title={t('accounts.number.confirm_title', {
                phone: phone === null ? '' : shownNumber(phone),
            })}
            description={description}
            confirmLabel={confirmLabel}
            cancelLabel={t('accounts.number.change')}
            busy={busy}
            onConfirm={onConfirm}
        >
            {children}
        </ConfirmDialog>
    );
}

/** One invitation of an adult that waits, with the masked number only (family page, invite page). */
export function WaitingInvitation({
    invitation,
    onCancel,
}: {
    invitation: SentInvitationRow;
    onCancel: () => void;
}) {
    const { t } = useI18n();

    return (
        <li className="flex flex-wrap items-center gap-3 py-3">
            <div className="flex min-w-0 flex-1 basis-40 flex-col gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    <span
                        dir="ltr"
                        className="text-body-strong text-text-primary"
                    >
                        {invitation.phoneMasked}
                    </span>
                    <Badge tone="warning">{t('accounts.family.waiting')}</Badge>
                </div>
                {invitation.relationship ? (
                    <span className="text-small text-text-secondary">
                        {t(`accounts.relationship.${invitation.relationship}`)}
                    </span>
                ) : null}
                <p className="text-small text-text-secondary">
                    {t('accounts.family.valid_until')}{' '}
                    <DateText value={invitation.expiresAt} />
                </p>
            </div>
            <Button
                variant="secondary"
                className={wrapButton}
                onClick={onCancel}
            >
                <span>
                    {t('accounts.family.cancel_invitation')}
                    <span className="sr-only">
                        {t('accounts.family.for_name', {
                            name: invitation.phoneMasked,
                        })}
                    </span>
                </span>
            </Button>
        </li>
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
