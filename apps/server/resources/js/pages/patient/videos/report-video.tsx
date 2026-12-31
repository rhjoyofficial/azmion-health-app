// "Report this video" (plan-WP-23 decision 23): one reason, and a note for who wants to say more. The doctor never hears who it was.
import { useId, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { toast } from '@/kit/feedback/toast';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { newKey } from '@/lib/new-key';
import type { VideoReportReason } from '@/types/admin-videos';
import type { PatientVideoPageProps } from '@/types/patient-videos';

export function ReportVideo({
    report: { url, reasons, maxNoteLength },
    onClose,
}: {
    report: NonNullable<PatientVideoPageProps['report']>;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const id = `note-${useId()}`;
    const [reason, setReason] = useState<VideoReportReason | null>(null);
    const [note, setNote] = useState('');
    const [isBusy, setBusy] = useState(false);
    const [isMissing, setMissing] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    /** The same words go with the same key until the answer is known, so a lost answer makes no second report. */
    const open = useRef<{ content: string; key: string } | null>(null);

    const send = async () => {
        if (isBusy) {
            return;
        }

        if (reason === null) {
            setMissing(true);

            return;
        }

        const body = { reason, note: note.trim() === '' ? null : note.trim() };
        const content = JSON.stringify(body);

        if (open.current?.content !== content) {
            open.current = { content, key: newKey() };
        }

        setBusy(true);
        setProblem(null);
        const answer = await requestJson(url, {
            body,
            headers: { 'Idempotency-Key': open.current.key },
        });
        setBusy(false);

        if (answer.ok) {
            toast.success(t('videos.report_sent'));
            onClose();
        } else {
            setProblem(
                answer.status === 404
                    ? t('site_videos.gone')
                    : (answer.message ?? t('videos.report_failed')),
            );
        }
    };

    return (
        <Sheet
            open
            onOpenChange={(isOpen) => {
                if (!isOpen && !isBusy) {
                    onClose();
                }
            }}
            title={t('videos.report')}
            description={t('videos.report_text')}
            // The button stays in view while the form scrolls on a phone.
            footer={
                <div className="flex flex-wrap gap-3">
                    <Button type="submit" form={`form-${id}`} loading={isBusy}>
                        {t('videos.report_send')}
                    </Button>
                    <Button variant="ghost" disabled={isBusy} onClick={onClose}>
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={`form-${id}`}
                noValidate
                className="flex flex-col gap-5 px-4 pb-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    void send();
                }}
            >
                {problem === null ? null : (
                    <Alert tone="danger" title={problem} />
                )}
                <RadioGroup
                    label={t('videos.reason_label')}
                    required
                    error={isMissing ? t('videos.reason_missing') : undefined}
                    options={reasons.map((value) => ({
                        value,
                        label: t(`videos.reason.${value}`),
                    }))}
                    value={reason}
                    onChange={(value) => {
                        setReason(value);
                        setMissing(false);
                    }}
                />
                <FormField
                    id={id}
                    label={t('videos.note')}
                    hint={t('videos.note_hint')}
                >
                    {({ required: _required, ...control }) => (
                        <Textarea
                            {...control}
                            value={note}
                            maxLength={maxNoteLength}
                            rows={3}
                            onChange={(event) => setNote(event.target.value)}
                        />
                    )}
                </FormField>
            </form>
        </Sheet>
    );
}
