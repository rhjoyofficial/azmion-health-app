// The inbox of the chats (plan-WP-19 decision 24, FR-DPT-07): what waits, the nearest hour first, and what this doctor has. It asks the
// server every ten seconds. A waiting chat shows no name and no word: the next in the line is taken, not the easiest.
import { Head, Link, router } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Badge } from '@/kit/display/badge';
import { StaleNote } from '@/kit/duty/stale-note';
import { ALERT_PARTS, useFresh } from '@/kit/duty/use-fresh';
import { WaitingAlerts } from '@/kit/duty/waiting-alerts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { WorkChatsPage, WorkInbox } from '@/types/work-pages';

const FRESH = ['inbox', ...ALERT_PARTS];

export default function Chats({ inbox, reasonMinChars }: WorkChatsPage) {
    const { t } = useI18n();
    const fresh = useFresh(FRESH, false);
    const [busy, setBusy] = useState<string | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    const [taking, setTaking] = useState<WorkInbox['ofShift'][number] | null>(
        null,
    );
    const { waiting, mine, ofShift, mayAnswer, isOnShift, serverNow } = inbox;

    const send = async (url: string, body: Record<string, unknown> = {}) => {
        setBusy(url);
        setFailure(null);
        const answer = await requestJson<{ url: string }>(url, {
            method: 'POST',
            body,
        });
        setBusy(null);
        setTaking(null);

        if (!answer.ok) {
            setFailure(answer.message ?? t('work_chats.unsent'));
        }

        return answer;
    };
    const claim = async (url: string) => {
        const answer = await send(url);

        if (answer.ok) {
            router.visit(answer.data.url);
        } else {
            fresh.ask();
        }
    };
    const takeBack = async (url: string, reason: string) => {
        await send(url, { reason });
        fresh.ask();
    };

    return (
        <AuthWorkArea
            surface="console"
            title={t('work_chats.title')}
            activeKey="chats"
        >
            <Head title={t('work_chats.title')} />
            <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
                {fresh.isStale ? <StaleNote onAsk={fresh.ask} /> : null}
                <WaitingAlerts />
                {failure === null ? null : (
                    <Alert tone="danger" announce title={failure} />
                )}
                {mayAnswer ? (
                    <AdminCard title={t('work_chats.mine')}>
                        {mine.length === 0 ? (
                            <p className="text-body text-text-secondary">
                                {t('work_chats.mine_none')}
                            </p>
                        ) : (
                            <ul className="flex flex-col divide-y divide-border-default">
                                {mine.map((chat) => {
                                    const name =
                                        chat.patientName ??
                                        t('booking_office.row.nameless');

                                    return (
                                        <li
                                            key={chat.id}
                                            className="flex flex-wrap items-center justify-between gap-3 py-4"
                                        >
                                            <div className="flex min-w-0 flex-col gap-1">
                                                <p className="text-body-strong wrap-anywhere text-text-primary">
                                                    {name}
                                                </p>
                                                {chat.status === 'answered' ? (
                                                    <Badge tone="success">
                                                        {t(
                                                            'work_chats.answered',
                                                        )}
                                                    </Badge>
                                                ) : (
                                                    <Due
                                                        at={chat.dueAt}
                                                        now={serverNow}
                                                    />
                                                )}
                                            </div>
                                            <Button
                                                asChild
                                                variant={
                                                    chat.status === 'answered'
                                                        ? 'secondary'
                                                        : 'primary'
                                                }
                                            >
                                                <Link
                                                    href={chat.url}
                                                    aria-label={t(
                                                        'work_chats.open_one',
                                                        { name },
                                                    )}
                                                >
                                                    {t('work_chats.open')}
                                                </Link>
                                            </Button>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </AdminCard>
                ) : null}
                {isOnShift && mayAnswer ? (
                    <AdminCard
                        title={t('work_chats.waiting')}
                        description={t('work_chats.waiting_hint')}
                    >
                        {waiting.length === 0 ? (
                            <p className="text-body text-text-secondary">
                                {t('work_chats.waiting_none')}
                            </p>
                        ) : (
                            <ul className="flex flex-col divide-y divide-border-default">
                                {waiting.map((chat, index) => (
                                    <li
                                        key={chat.id}
                                        className="flex flex-wrap items-center justify-between gap-3 py-4"
                                    >
                                        <Due at={chat.dueAt} now={serverNow} />
                                        {chat.claimUrl === null ? null : (
                                            <Button
                                                variant={
                                                    index === 0
                                                        ? 'primary'
                                                        : 'secondary'
                                                }
                                                loading={busy === chat.claimUrl}
                                                disabled={busy !== null}
                                                onClick={() =>
                                                    void claim(
                                                        chat.claimUrl ?? '',
                                                    )
                                                }
                                            >
                                                {t('work_chats.claim')}
                                            </Button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </AdminCard>
                ) : null}
                {isOnShift ? null : (
                    <StateBlock
                        kind="empty"
                        icon={Inbox}
                        title={t('work_chats.off.title')}
                        message={t(
                            mayAnswer
                                ? 'work_chats.off.message'
                                : 'work_chats.off.lead',
                        )}
                    />
                )}
                {isOnShift && !mayAnswer && ofShift.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('work_chats.shift_none')}
                    </p>
                ) : null}
                {ofShift.length === 0 ? null : (
                    <AdminCard
                        title={t('work_chats.shift')}
                        description={t('work_chats.shift_hint')}
                    >
                        <ul className="flex flex-col divide-y divide-border-default">
                            {ofShift.map((chat) => {
                                const name =
                                    chat.doctorName ?? t('work_chats.a_doctor');

                                return (
                                    <li
                                        key={chat.id}
                                        className="flex flex-wrap items-center justify-between gap-3 py-4"
                                    >
                                        <div className="flex min-w-0 flex-col gap-1">
                                            <p className="text-body-strong wrap-anywhere text-text-primary">
                                                {name}
                                            </p>
                                            <Due
                                                at={chat.dueAt}
                                                now={serverNow}
                                            />
                                        </div>
                                        <Button
                                            variant="secondary"
                                            aria-label={t(
                                                'work_chats.take_back_one',
                                                { name },
                                            )}
                                            onClick={() => setTaking(chat)}
                                        >
                                            {t('work_chats.take_back')}
                                        </Button>
                                    </li>
                                );
                            })}
                        </ul>
                    </AdminCard>
                )}
            </div>
            <ConfirmDialog
                open={taking !== null}
                onOpenChange={() => setTaking(null)}
                title={t('work_chats.take_back_ask')}
                description={t('work_chats.take_back_text')}
                confirmLabel={t('work_chats.take_back')}
                reasonRequired={{ minLength: reasonMinChars, maxLength: 500 }}
                busy={busy !== null}
                onConfirm={(reason) => {
                    if (taking !== null) {
                        void takeBack(taking.takeBackUrl, reason ?? '');
                    }
                }}
            />
        </AuthWorkArea>
    );
}

/** Until when; late is said in words too, not only in red. */
export function Due({ at, now }: { at: string; now: string }) {
    const { t } = useI18n();
    const format = useFormat();
    const isLate = Date.parse(at) <= Date.parse(now);
    const time = format.dateTime(at);

    return (
        <Badge tone={isLate ? 'danger' : 'neutral'}>
            {t(isLate ? 'work_chats.late' : 'work_chats.due', { time })}
        </Badge>
    );
}
