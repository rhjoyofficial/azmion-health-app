// What stands around the writing: a signed prescription with its change and its stop, and the end of a consult without a prescription
// (plan-WP-17 decisions 24 and 26). Every one of these writes asks for a reason and happens once.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxWritingPage } from '@/types/prescriptions-pages';
import { PrivateWarnings } from './private-warnings';
import { useOnce } from './use-once';
import type { RxClosing } from './writing';

/** A button that asks for a reason, sends it once, and stays open with the words when it was refused. */
export function ReasonButton({
    label,
    title,
    description,
    confirm,
    tone = 'confirm',
    url,
    body = {},
    minLength,
    closing,
    onDone,
}: {
    label: string;
    title: string;
    description: string;
    confirm: string;
    tone?: 'confirm' | 'danger';
    url: string;
    body?: Record<string, unknown>;
    minLength: number;
    /** This button closes the consult. */
    closing?: RxClosing;
    onDone: () => void;
}) {
    const { t } = useI18n();
    const [isOpen, setOpen] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const { run, busy } = useOnce();

    const send = async (reason?: string) => {
        setError(null);

        if (closing !== undefined && !(await closing.before())) {
            setError(closing.failed);

            return;
        }

        const result = await run(url, { ...body, reason });

        if (result?.is === 'done') {
            setOpen(false);
            onDone();
        } else if (result?.is === 'unknown') {
            setError(t('rx_page.unknown_again'));
        } else if (result?.is === 'refused') {
            setError(result.failure.message ?? t('rx_page.not_known'));
        }
    };

    return (
        <>
            <Button
                variant={tone === 'danger' ? 'danger' : 'secondary'}
                onClick={() => setOpen(true)}
            >
                {label}
            </Button>
            <ConfirmDialog
                open={isOpen}
                onOpenChange={(next) => {
                    setOpen(next);
                    setError(null);
                }}
                tone={tone}
                title={title}
                description={description}
                confirmLabel={confirm}
                busy={busy}
                reasonRequired={{ minLength, maxLength: 500 }}
                onConfirm={(reason) => void send(reason)}
            >
                {error === null ? null : (
                    <Alert tone="danger" announce title={error} />
                )}
            </ConfirmDialog>
        </>
    );
}

export function SignedCard({
    signed,
    isChanging,
    mayChange,
    minLength,
    onDone,
}: {
    signed: NonNullable<RxWritingPage['signed']>;
    /** A new version is being written; this one counts until that is signed. */
    isChanging: boolean;
    mayChange: boolean;
    minLength: number;
    onDone: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const values = { number: signed.number, n: signed.version };

    if (signed.status === 'cancelled') {
        return (
            <Alert
                tone="danger"
                title={t('rx_page.signed.cancelled', {
                    ...values,
                    time: format.dateTime(
                        signed.cancelledAt ?? signed.signedAt,
                    ),
                })}
            >
                {t('rx_page.signed.cancelled_hint')}
            </Alert>
        );
    }

    return (
        <Alert
            tone={isChanging ? 'warning' : 'success'}
            title={t(
                isChanging ? 'rx_page.signed.changing' : 'rx_page.signed.title',
                { ...values, time: format.dateTime(signed.signedAt) },
            )}
        >
            <div className="flex flex-col items-start gap-3">
                {isChanging ? <p>{t('rx_page.signed.still_valid')}</p> : null}
                <div className="flex flex-wrap gap-3">
                    {!isChanging && mayChange ? (
                        <ReasonButton
                            label={t('rx_page.signed.change')}
                            title={t('rx_page.signed.change_title')}
                            description={t('rx_page.signed.change_hint')}
                            confirm={t('rx_page.signed.change')}
                            url={signed.actions.change}
                            minLength={minLength}
                            onDone={onDone}
                        />
                    ) : null}
                    <ReasonButton
                        tone="danger"
                        label={t('rx_page.signed.stop')}
                        title={t('rx_page.signed.stop_title', values)}
                        description={t('rx_page.signed.stop_hint')}
                        confirm={t('rx_page.signed.stop')}
                        url={signed.actions.cancel}
                        minLength={minLength}
                        onDone={onDone}
                    />
                </div>
                {signed.actions.privateWarnings === null ? null : (
                    <PrivateWarnings
                        url={signed.actions.privateWarnings}
                        needsReason={false}
                    />
                )}
            </div>
        </Alert>
    );
}

export function EndWithout({
    page,
    hasDraft,
    closing,
    onDone,
}: {
    page: Pick<
        RxWritingPage,
        'consult' | 'actions' | 'officePhone' | 'reasonMinChars'
    >;
    hasDraft: boolean;
    closing?: RxClosing;
    onDone: () => void;
}) {
    const { t } = useI18n();
    const description = [
        t('rx_page.end.reason_hint'),
        hasDraft ? t('rx_page.end.draft_goes') : null,
        closing?.hint,
    ]
        .filter(Boolean)
        .join(' ');

    return (
        <div className="flex flex-col items-start gap-3">
            <p className="text-body text-text-primary">
                {t('rx_page.end.intro')}
            </p>
            <ReasonButton
                label={t('rx_page.end.no_prescription')}
                title={t('rx_page.end.no_prescription')}
                description={description}
                confirm={t('rx_page.end.close')}
                url={page.actions.close}
                body={{ kind: 'no_prescription' }}
                minLength={page.reasonMinChars}
                closing={closing}
                onDone={onDone}
            />
            {page.consult.outcome === 'not_enough' ? (
                <ReasonButton
                    label={t('rx_page.end.unable')}
                    title={t('rx_page.end.unable')}
                    description={description}
                    confirm={t('rx_page.end.close')}
                    url={page.actions.close}
                    body={{ kind: 'unable_to_complete' }}
                    minLength={page.reasonMinChars}
                    closing={closing}
                    onDone={onDone}
                />
            ) : (
                <p className="text-body text-text-secondary">
                    {t('rx_page.end.office', { phone: page.officePhone })}
                </p>
            )}
        </div>
    );
}
