// Our share of the orders of this partner. One colleague asks, a second one agrees; an order that is paid keeps the share it was paid with.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { PartnerShareFacts } from '@/types/service-pages';

const SHARE = /^(100(\.0{1,2})?|[0-9]{1,2}(\.[0-9]{1,2})?)$/;

export function ShareCard({
    share,
    askUrl,
}: {
    share: PartnerShareFacts;
    /** Null: a question waits already, it is the reader's own side, or the partner has ended. */
    askUrl: string | null;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [typed, setTyped] = useState('');
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const { waiting } = share;
    const percent = applyDigits(typed, 'latin').trim();
    const isReady =
        (percent === '' || SHARE.test(percent)) && note.trim().length >= 10;

    const send = (url: string | null, data: Record<string, string> = {}) => {
        if (url === null || busy) {
            return;
        }

        setBusy(true);
        run(
            { method: 'post', url, data },
            {
                onSuccess: () => {
                    setErrors({});
                    setTyped('');
                    setNote('');
                },
                onError: (sent) => setErrors(sent),
                onFinish: () => setBusy(false),
            },
        );
    };
    const inWords = (bp: number | null) =>
        bp === null
            ? t('partners.share_for_all', {
                  percent: format.share(share.forAllBp),
              })
            : t('partners.share_own', { percent: format.share(bp) });

    return (
        <AdminCard title={t('partners.share')}>
            <p className="text-body text-text-primary">
                {inWords(share.ownBp)}
            </p>
            {errors.form ? (
                <Alert tone="warning" title={errors.form} announce />
            ) : null}
            {share.isOwnSide ? (
                <p className="text-body text-text-secondary">
                    {t('partners.share_own_side')}
                </p>
            ) : null}
            {waiting === null ? null : (
                <div className="flex flex-col gap-3">
                    <Alert
                        tone="info"
                        title={t('partners.share_waits', {
                            name: waiting.askedBy ?? t('partners.no_name'),
                        })}
                    >
                        {inWords(waiting.shareBp)}
                        <span className="block">{waiting.note}</span>
                        <span className="block">
                            {t('partners.share_until')}{' '}
                            {format.dateTime(waiting.endsAt)}
                        </span>
                    </Alert>
                    {waiting.whyNot === 'asked_yourself' ? (
                        <p className="text-body text-text-secondary">
                            {t('partners.share_asked_yourself')}
                        </p>
                    ) : null}
                    {waiting.approveUrl === null ? null : (
                        <div className="flex flex-wrap gap-3">
                            <Button
                                loading={busy}
                                onClick={() => send(waiting.approveUrl)}
                            >
                                {t('partners.share_agree')}
                            </Button>
                            <Button
                                variant="secondary"
                                disabled={busy}
                                onClick={() => send(waiting.refuseUrl)}
                            >
                                {t('partners.share_refuse')}
                            </Button>
                        </div>
                    )}
                </div>
            )}
            {askUrl === null ? null : (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (isReady) {
                            send(askUrl, {
                                share: percent,
                                note: note.trim(),
                            });
                        }
                    }}
                >
                    <FormField
                        label={t('partners.share_new')}
                        hint={t('partners.share_hint')}
                        error={errors.share}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode="decimal"
                                maxLength={6}
                                value={typed}
                                onChange={(event) =>
                                    setTyped(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('partners.share_note')}
                        hint={t('partners.share_note_hint')}
                        error={errors.note}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={500}
                                value={note}
                                onChange={(event) =>
                                    setNote(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        type="submit"
                        variant="secondary"
                        loading={busy}
                        disabled={!isReady}
                        className="self-start"
                    >
                        {t('partners.share_ask')}
                    </Button>
                </form>
            )}
            {dialog}
        </AdminCard>
    );
}
