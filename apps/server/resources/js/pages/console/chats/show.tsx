// One chat of a doctor (plan-WP-19 decision 24, FR-DPT-07): what the patient wrote, and the answer with name and BMDC number. A sent
// answer is never changed, so the page says it before the button is pressed; what is typed stays until the server has it.
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import {
    LeaveGuard,
    useLeaveGuard,
    useUnsaved,
} from '@/kit/booking/leave-guard';
import { Badge } from '@/kit/display/badge';
import { EmergencyLead } from '@/kit/duty/emergency-lead';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useOnce } from '@/kit/rx/use-once';
import { cn } from '@/lib/utils';
import type { WorkChat, WorkChatPage } from '@/types/work-pages';

const LONGEST = 4000;

export default function Chat({ chat }: WorkChatPage) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('work_chats.one')}
            activeKey="chats"
        >
            <Head title={t('work_chats.one')} />
            <LeaveGuard
                words={{
                    title: t('work_chats.leave.title'),
                    stay: t('work_chats.leave.stay'),
                    go: t('work_chats.leave.go'),
                    lost: () => t('work_chats.leave.lost'),
                }}
            >
                <Conversation key={chat.id} chat={chat} />
            </LeaveGuard>
        </AuthWorkArea>
    );
}

function Conversation({ chat }: { chat: WorkChat }) {
    const { t } = useI18n();
    const format = useFormat();
    const { leaveNow } = useLeaveGuard();
    const [text, setText] = useState('');
    const [isMissing, setMissing] = useState(false);
    const [isBusy, setBusy] = useState(false);
    const [isGiving, setGiving] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    // The same press again after a broken line is the same answer.
    const { run, busy: isSending } = useOnce();
    const { patient, lines, urls, status } = chat;
    useUnsaved('words', text.trim() !== '');

    const answer = async () => {
        if (text.trim() === '') {
            setMissing(true);

            return;
        }
        setFailure(null);
        const result = await run(urls.answer, { text: text.trim() });

        if (result?.is === 'done') {
            setText('');
            router.reload({ only: ['chat'] });
        } else if (result?.is === 'unknown') {
            setFailure(t('work_chats.unsent_answer'));
        } else if (result?.is === 'refused') {
            const { failure: refused } = result;
            setFailure(
                refused.errors.text ??
                    refused.message ??
                    t('work_chats.unsent_answer'),
            );
        }
    };
    const giveBack = async (url: string) => {
        setBusy(true);
        setFailure(null);
        const result = await requestJson<{ url: string }>(url, {
            method: 'POST',
            body: {},
        });
        setBusy(false);
        setGiving(false);

        if (result.ok) {
            leaveNow(() => router.visit(result.data.url));
        } else {
            setFailure(result.message ?? t('work_chats.unsent'));
        }
    };
    const about = [
        patient.age === null
            ? null
            : patient.age === 0
              ? t('booking_office.own.age_baby')
              : t('booking_office.own.age', { years: patient.age }),
        patient.sex === null
            ? null
            : t(`booking_office.own.sex.${patient.sex}`),
    ].filter((one) => one !== null);

    return (
        <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
            <header className="flex flex-col gap-2">
                <Link
                    href={urls.back}
                    className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                >
                    <Icon icon={ArrowLeft} size="sm" />
                    {t('work_chats.back')}
                </Link>
                <h2 className="text-h2 wrap-anywhere text-text-primary">
                    {patient.name}
                </h2>
                {about.length === 0 ? null : (
                    <p className="text-body text-text-secondary">
                        {about.join(', ')}
                    </p>
                )}
                <EmergencyLead url={urls.emergency} />
                {status === 'answered' ? (
                    <Badge tone="success" className="self-start">
                        {t('work_chats.answered')}
                    </Badge>
                ) : (
                    <p className="text-body text-text-primary">
                        {t('work_chats.due', {
                            time: format.dateTime(chat.dueAt),
                        })}
                    </p>
                )}
            </header>
            {chat.helperLevel === null ? null : (
                <Alert
                    tone={chat.helperLevel === 'danger' ? 'danger' : 'info'}
                    title={t(`work_chats.helper.${chat.helperLevel}`)}
                />
            )}
            {patient.allergies.length === 0 ? null : (
                <Alert tone="danger" title={t('work_chats.allergies')}>
                    {patient.allergies.join(', ')}
                </Alert>
            )}
            <ol
                className="flex flex-col gap-4"
                aria-label={t('work_chats.lines')}
            >
                {lines.map((line) => (
                    <li
                        key={line.id}
                        className={cn(
                            'flex max-w-[85%] flex-col gap-1 rounded-lg border border-border-default p-4',
                            line.side === 'doctor'
                                ? 'self-end bg-surface-sunken'
                                : 'self-start bg-surface-card',
                        )}
                    >
                        <p className="text-label text-text-secondary">
                            {line.doctor ??
                                (line.side === 'patient'
                                    ? patient.name
                                    : t('work_chats.system'))}
                            {', '}
                            {format.dateTime(line.at)}
                        </p>
                        {line.text === null ? null : (
                            <p className="text-body wrap-anywhere whitespace-pre-wrap text-text-primary">
                                {line.text}
                            </p>
                        )}
                        {line.hasFile ? (
                            <p className="text-body text-text-secondary">
                                {t('work_chats.file')}
                            </p>
                        ) : null}
                    </li>
                ))}
            </ol>
            {failure === null ? null : (
                <Alert tone="danger" announce title={failure} />
            )}
            <AdminCard title={t('work_chats.answer')}>
                <div className="flex flex-col gap-4">
                    <FormField
                        label={t('work_chats.answer_label')}
                        hint={t('work_chats.answer_hint')}
                        error={
                            isMissing
                                ? t('work_chats.answer_missing')
                                : undefined
                        }
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={6}
                                value={text}
                                maxLength={LONGEST}
                                readOnly={isSending}
                                onChange={(event) => {
                                    setMissing(false);
                                    setText(event.target.value);
                                }}
                            />
                        )}
                    </FormField>
                    <div className="flex flex-wrap gap-3">
                        <Button
                            loading={isSending}
                            onClick={() => void answer()}
                        >
                            {t('work_chats.send')}
                        </Button>
                        {urls.giveBack === null ? null : (
                            <Button
                                variant="secondary"
                                disabled={isBusy || isSending}
                                onClick={() => setGiving(true)}
                            >
                                {t('work_chats.give_back')}
                            </Button>
                        )}
                    </div>
                </div>
            </AdminCard>
            <ConfirmDialog
                open={isGiving}
                onOpenChange={setGiving}
                title={t('work_chats.give_back_ask')}
                description={t('work_chats.give_back_text')}
                confirmLabel={t('work_chats.give_back')}
                busy={isBusy}
                onConfirm={() => {
                    if (urls.giveBack !== null) {
                        void giveBack(urls.giveBack);
                    }
                }}
            />
        </div>
    );
}
