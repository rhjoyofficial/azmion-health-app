// The private part of the warnings (plan-WP-17 decision 17): a medicine that the patient has shown to the signing doctor alone. The signed
// record names none, so it is asked for here, by that doctor or by the medical lead with a reason of its own. HEALTH DATA: only in this
// window's memory.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxPrivateWarnings } from '@/types/prescriptions-pages';

export function PrivateWarnings({
    url,
    needsReason,
}: {
    url: string;
    needsReason: boolean;
}) {
    const { t } = useI18n();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [rows, setRows] = useState<RxPrivateWarnings['warnings'] | null>(
        null,
    );

    const read = async () => {
        if (busy) {
            return;
        }

        setBusy(true);
        setError(null);
        const answer = await requestJson<RxPrivateWarnings>(url, {
            body: needsReason ? { reason } : {},
        });
        setBusy(false);

        if (answer.ok) {
            setRows(answer.data.warnings);
        } else {
            setError(
                answer.errors.reason ??
                    answer.message ??
                    t('rx_office.not_there'),
            );
        }
    };

    if (rows !== null) {
        return (
            <div role="status">
                <ul className="flex flex-col gap-3">
                    {rows.map((row, index) => (
                        <li key={index} className="flex flex-col gap-1">
                            <p className="text-body-strong wrap-anywhere">
                                {t('rx_office.private.line', {
                                    n: row.version,
                                    medicine: row.medicine,
                                })}
                            </p>
                            <p lang="en">{row.text}</p>
                            {row.reason === null ? null : (
                                <p className="whitespace-pre-wrap text-text-secondary">
                                    {t('rx_office.record.reason', {
                                        reason: row.reason,
                                    })}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
        );
    }

    return (
        <form
            noValidate
            className="flex flex-col items-start gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                void read();
            }}
        >
            <p className="text-body">{t('rx_office.private.hint')}</p>
            {needsReason ? (
                <FormField
                    label={t('admin_common.reason.label')}
                    hint={t('admin_common.reason.hint')}
                    error={error ?? undefined}
                    required
                    className="w-full"
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={500}
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    )}
                </FormField>
            ) : error === null ? null : (
                <Alert tone="danger" announce title={error} />
            )}
            <Button type="submit" variant="secondary" loading={busy}>
                {t('rx_office.private.show')}
            </Button>
        </form>
    );
}
