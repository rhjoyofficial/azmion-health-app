// AD-15, "who did not come" (plan-WP-12 decision 42): what the rule found, who put it right and why, and
// the window that puts it right. The share is typed and never filled in from the rule; the sum in taka
// stands under it before anything is sent.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { useAdminRun } from '@/kit/layouts/admin-page';
import type { NoShowBlock } from '@/types/queue-pages';
import { FailureLine } from './parts';
import type { OfficeFailure } from './parts';

/** A percent in basis points; null: not a whole number from 0 to 100. */
function shareOf(typed: string): number | null {
    const text = applyDigits(typed, 'latin').trim();

    return /^\d{1,3}$/.test(text) && Number(text) <= 100
        ? Number(text) * 100
        : null;
}

/** As App\Modules\Booking\Support\RefundShare: half a taka is rounded up. */
function takaOf(feeTaka: number, bp: number): number {
    return Math.floor((feeTaka * bp + 5000) / 10000);
}

export function NoShow({
    noShow,
    feeTaka,
    problem,
    run,
    askRefund,
}: {
    noShow: NoShowBlock;
    feeTaka: number;
    problem: string | undefined;
    run: ReturnType<typeof useAdminRun>['run'];
    /** Once the money is settled the way on stands here, where the refusal is read. */
    askRefund: ReactNode;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [isOpen, setOpen] = useState(false);
    const [failure, setFailure] = useState<OfficeFailure | null>(null);
    const [busy, setBusy] = useState(false);
    const { overrideUrl, overriddenAt, overriddenBy } = noShow;

    return (
        <AdminCard title={t('booking_office.no_show.title')}>
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p className="text-body-strong">
                    {t(`booking.status.no_show_${noShow.party}`)}
                </p>
                <p className="text-text-secondary">
                    {t('booking_office.no_show.found', {
                        at: format.dateTime(noShow.detectedAt),
                    })}
                </p>
                {overriddenAt === null ? null : (
                    <p>
                        {overriddenBy === null
                            ? t('booking_office.no_show.righted', {
                                  at: format.dateTime(overriddenAt),
                              })
                            : t('booking_office.no_show.righted_by', {
                                  at: format.dateTime(overriddenAt),
                                  name: overriddenBy,
                              })}
                    </p>
                )}
                {noShow.overrideReason === null ? null : (
                    <p className="wrap-anywhere whitespace-pre-line">
                        {noShow.overrideReason}
                    </p>
                )}
            </div>
            {noShow.isSettled ? (
                <>
                    <p className="text-body text-text-primary">
                        {t('booking_office.no_show.settled')}
                    </p>
                    {noShow.refundUrl === null ? null : (
                        <Button
                            asChild
                            variant="secondary"
                            className="self-start max-sm:self-stretch"
                        >
                            <Link href={noShow.refundUrl}>
                                {t('booking_office.no_show.payment')}
                            </Link>
                        </Button>
                    )}
                    {askRefund}
                </>
            ) : null}
            {overrideUrl === null ? null : (
                <>
                    <Button
                        variant="secondary"
                        className="self-start max-sm:self-stretch"
                        onClick={() => {
                            setFailure(null);
                            setOpen(true);
                        }}
                    >
                        {t('booking_office.no_show.open')}
                    </Button>
                    <PutRight
                        open={isOpen}
                        onOpenChange={setOpen}
                        feeTaka={feeTaka}
                        problem={problem}
                        failure={failure}
                        busy={busy}
                        onConfirm={(bp, reason) => {
                            setBusy(true);
                            setFailure(null);
                            run(
                                {
                                    method: 'post',
                                    url: overrideUrl,
                                    data: {
                                        party: noShow.party,
                                        refund_bp: bp,
                                        reason,
                                    },
                                },
                                {
                                    // A refusal or a failure leaves the window open with what was typed so far.
                                    onServerFailed: () =>
                                        setFailure('server_failed'),
                                    onLineDead: () => setFailure('line_dead'),
                                    onSuccess: () => setOpen(false),
                                    onFinish: () => setBusy(false),
                                },
                            );
                        }}
                    />
                </>
            )}
        </AdminCard>
    );
}

function PutRight({
    open,
    onOpenChange,
    feeTaka,
    problem,
    failure,
    busy,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    feeTaka: number;
    problem: string | undefined;
    failure: OfficeFailure | null;
    busy: boolean;
    onConfirm: (bp: number, reason: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [typed, setTyped] = useState('');
    const [wasSent, setSent] = useState(false);
    const [wasOpen, setWasOpen] = useState(open);
    const isFree = feeTaka === 0;
    const bp = isFree ? 0 : shareOf(typed);

    // A closed window forgets the share, as it forgets the reason (adjusting state on a prop change, during render).
    if (open !== wasOpen) {
        setWasOpen(open);

        if (!open) {
            setTyped('');
            setSent(false);
        }
    }

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t('booking_office.no_show.ask')}
            description={t('booking_office.no_show.body')}
            confirmLabel={t('booking_office.no_show.confirm')}
            cancelLabel={t('booking_office.no_show.keep')}
            busy={busy}
            reasonRequired={{
                minLength: 10,
                maxLength: 500,
                label: t('booking_office.cancel.reason'),
                hint: t('booking_office.cancel.reason_hint'),
            }}
            onConfirm={(reason) => {
                setSent(true);
                if (bp !== null) {
                    onConfirm(bp, reason ?? '');
                }
            }}
        >
            {problem === undefined ? null : (
                <Alert tone="danger" title={problem} announce />
            )}
            <FailureLine failure={failure} />
            {isFree ? (
                <p className="text-body-strong text-text-primary">
                    {t('booking_office.no_show.free')}
                </p>
            ) : (
                <>
                    <FormField
                        label={t('booking_office.no_show.share')}
                        hint={t('booking_office.no_show.share_hint')}
                        error={
                            bp === null && (wasSent || typed.trim() !== '')
                                ? t('booking_office.no_show.share_wrong')
                                : undefined
                        }
                        required
                        disabled={busy}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode="numeric"
                                autoComplete="off"
                                value={typed}
                                onChange={(event) =>
                                    setTyped(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    {bp === null ? null : (
                        <p className="text-body-strong text-text-primary">
                            {t('booking_office.no_show.taka', {
                                taka: format.money(takaOf(feeTaka, bp)),
                                fee: format.money(feeTaka),
                            })}
                        </p>
                    )}
                </>
            )}
        </ConfirmDialog>
    );
}
