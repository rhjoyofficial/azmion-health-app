// The form and the voice note of a patient for the supervisor of the shift and the medical lead (plan-WP-19 decision 20): nothing before a
// written reason. HEALTH DATA: the words are in no prop of the page and nowhere but in this window's memory; closing forgets them.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Answers, Recording } from '@/kit/booking/intake-answers';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { FormAnswer } from '@/types/queue-pages';

export function FormWithReason({
    url,
    name,
    heading: Heading = 'h3',
    reasonMin,
    reasonMax,
    onClose,
}: {
    url: string;
    name: string;
    /** The level that comes next on the page. */
    heading?: 'h2' | 'h3';
    reasonMin: number;
    reasonMax: number;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string>();
    const [failed, setFailed] = useState<string>();
    const [busy, setBusy] = useState(false);
    const [form, setForm] = useState<FormAnswer | null>(null);

    const ask = () =>
        requestJson<FormAnswer>(url, { body: { reason: reason.trim() } });
    const read = async () => {
        if (busy) {
            return;
        }
        if (Array.from(reason.trim()).length < reasonMin) {
            setError(t('duty_desk.form.reason_short', { count: reasonMin }));

            return;
        }
        setBusy(true);
        setError(undefined);
        setFailed(undefined);
        const answer = await ask();
        setBusy(false);

        if (answer.ok) {
            setForm(answer.data);
        } else if (answer.errors.reason === undefined) {
            setFailed(answer.message ?? t('duty_desk.form.failed'));
        } else {
            setError(answer.errors.reason);
        }
    };
    const title = t('duty_desk.form.title', { name });

    return (
        <section
            aria-label={title}
            className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <Heading className="text-h3 wrap-anywhere text-text-primary">
                {title}
            </Heading>
            {failed === undefined ? null : (
                <Alert tone="danger" title={failed} announce />
            )}
            {form === null ? (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void read();
                    }}
                >
                    <p className="text-body text-text-secondary">
                        {t('duty_desk.form.hint')}
                    </p>
                    <FormField
                        label={t('duty_desk.form.reason')}
                        hint={t('duty_desk.form.reason_hint', {
                            count: reasonMin,
                        })}
                        error={error}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={reasonMax}
                                value={reason}
                                onChange={(event) => {
                                    setReason(event.target.value);
                                    setError(undefined);
                                }}
                            />
                        )}
                    </FormField>
                    <div className="flex flex-wrap gap-3">
                        <Button type="submit" loading={busy}>
                            {t('duty_desk.form.read')}
                        </Button>
                        <Button variant="secondary" onClick={onClose}>
                            {t('duty_desk.form.close')}
                        </Button>
                    </div>
                </form>
            ) : (
                <>
                    {form.answers.length === 0 ? (
                        <p className="text-body text-text-secondary">
                            {t('duty_desk.form.empty')}
                        </p>
                    ) : (
                        <Answers
                            questions={form.questions}
                            answers={form.answers}
                        />
                    )}
                    {form.voice === null ? (
                        <p className="text-body text-text-secondary">
                            {t('duty_desk.form.no_voice')}
                        </p>
                    ) : (
                        <Recording
                            voice={form.voice}
                            renew={async () => {
                                const again = await ask();

                                return again.ok
                                    ? (again.data.voice?.url ?? null)
                                    : null;
                            }}
                        />
                    )}
                    <Button
                        variant="secondary"
                        className="self-start"
                        onClick={onClose}
                    >
                        {t('duty_desk.form.close')}
                    </Button>
                </>
            )}
        </section>
    );
}
