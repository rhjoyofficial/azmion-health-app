// The doctor's own words about a consult they gave (DA-50, plan-WP-15 decision 37): once, for our office and the medical lead.
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import type { ConsoleBookingPage } from '@/types/booking-pages';

const MOST_LETTERS = 2000;

export function DoctorNote({
    note,
}: {
    note: NonNullable<ConsoleBookingPage['note']>;
}) {
    const { t } = useI18n();
    const { url } = usePage();
    const [path = ''] = url.split('?');
    const [words, setWords] = useState('');
    const [isMissing, setMissing] = useState(false);
    const { send, busy, errors } = useKeyedSend();

    if (note.isSent) {
        return (
            <AdminCard title={t('booking_office.own.note')}>
                <p className="text-body text-text-secondary">
                    {t('booking_office.own.note_sent')}
                </p>
            </AdminCard>
        );
    }

    return (
        <AdminCard>
            <form
                noValidate
                className="flex flex-col gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    const typed = words.trim();
                    setMissing(typed === '');

                    if (typed !== '') {
                        send({
                            url: note.url,
                            data: { body: typed },
                            doneAt: path,
                            onDone: () => setWords(''),
                        });
                    }
                }}
            >
                <OtherErrors errors={errors} fields={['body']} />
                <LimitLine sending={busy} />
                <FormField
                    label={t('booking_office.own.note')}
                    hint={t('booking_office.own.note_hint')}
                    error={isMissing ? t('forms.required') : errors.body}
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            value={words}
                            maxLength={MOST_LETTERS}
                            disabled={busy}
                            onChange={(event) => setWords(event.target.value)}
                        />
                    )}
                </FormField>
                <Button
                    type="submit"
                    loading={busy}
                    className={`${wrapButton} self-start`}
                >
                    {t('booking_office.own.note_send')}
                </Button>
            </form>
        </AdminCard>
    );
}
