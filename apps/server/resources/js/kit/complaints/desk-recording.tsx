// The recording of the call on the page of a case (plan-WP-16 decision 33): first the reason, which stands in the log with every opening,
// then the player. Whoever handles the case sees this, and nobody else.
import { usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { RecordedCall } from '@/kit/call/two-films';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { ComplaintPage } from '@/types/complaint-pages';

const FEWEST = 10;
const MOST = 500;

type Shared = { auth?: { user?: { name?: string | null } | null } | null };

export function CaseRecording({
    kind = 'complaint',
    caseId,
    recording,
}: {
    kind?: 'complaint' | 'incident';
    caseId: string;
    recording: NonNullable<ComplaintPage['recording']>;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { props } = usePage<Shared>();
    const [openedAt] = useState(() => new Date().toISOString());
    const [reason, setReason] = useState('');
    const [isShort, setIsShort] = useState(false);
    const [given, setGiven] = useState<string | null>(null);
    // The same object every time: the player asks again whenever it changes.
    const body = useMemo(
        () => ({ case: kind, case_id: caseId, reason: given }),
        [kind, caseId, given],
    );

    return (
        <AdminCard title={t('complaints_desk.recording')}>
            <p className="text-body text-text-secondary">
                {t('complaints_desk.recording.logged')}
            </p>
            {recording.hasPicture ? null : (
                <p className="text-body text-text-primary">
                    {t('complaints_desk.recording.sound')}
                </p>
            )}
            {given === null ? (
                <form
                    noValidate
                    className="flex min-w-0 flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const words = reason.trim();
                        setIsShort(words.length < FEWEST);
                        setGiven(words.length < FEWEST ? null : words);
                    }}
                >
                    <FormField
                        label={t('complaints_desk.recording.reason')}
                        error={
                            isShort
                                ? t('complaints_desk.recording.short', {
                                      min: FEWEST,
                                  })
                                : undefined
                        }
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                value={reason}
                                maxLength={MOST}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button type="submit" className="self-start">
                        {t('complaints_desk.recording.go')}
                    </Button>
                </form>
            ) : (
                <RecordedCall
                    play={recording.open}
                    close={recording.close}
                    copy="none"
                    stepUp={recording.stepUp}
                    body={body}
                    viewer={`${props.auth?.user?.name ?? ''} ${format.dateTime(openedAt)}`}
                />
            )}
        </AdminCard>
    );
}
