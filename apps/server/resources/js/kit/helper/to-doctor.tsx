// Sending a talk to a doctor on duty (plan-WP-21 decision 15, PA-76): the person sees which of their lines go and may leave some out. That
// a danger was found goes along always, and the person is told so.
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { UnpaidChat } from './unpaid-chat';
import type { HelperLine, HelperTalk } from '@/types/helper-pages';

export function ToDoctor({
    talk,
    lines,
    sendUrl,
    doctorsUrl,
}: {
    talk: HelperTalk;
    lines: HelperLine[];
    sendUrl: string;
    doctorsUrl: string;
}) {
    const { t, digits, grouping } = useI18n();
    const money = (taka: number) => formatMoney(taka, { digits, grouping });
    const [isOpen, setIsOpen] = useState(false);
    const [left, setLeft] = useState<string[]>([]);
    const [problem, setProblem] = useState<string | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const { canSend, isOnDuty, feeTaka, chatId, fee } = talk.doctor;
    const own = lines.filter(({ isMe }) => isMe);

    if (chatId !== null) {
        return (
            <>
                {fee === null ? null : <UnpaidChat fee={fee} />}
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={`/app/doctor-chats/${chatId}`}>
                        {t('helper_page.send.sent')}
                    </Link>
                </Button>
            </>
        );
    }

    if (!canSend || own.length === 0) {
        return null;
    }

    if (!isOnDuty) {
        return (
            <p className="text-body text-text-secondary">
                {t('helper_page.send.nobody')}{' '}
                <Link
                    href={doctorsUrl}
                    className="text-text-link underline underline-offset-4"
                >
                    {t('helper_page.doctors')}
                </Link>
            </p>
        );
    }

    if (!isOpen) {
        return (
            <Button
                variant="secondary"
                className={wrapButton}
                onClick={() => setIsOpen(true)}
            >
                {t('helper_page.send.open')}
            </Button>
        );
    }

    const send = async () => {
        setIsBusy(true);
        setProblem(null);
        const answer = await requestJson<{ url: string }>(sendUrl, {
            body: {
                lines: own
                    .filter(({ id }) => !left.includes(id))
                    .map(({ id }) => id),
            },
        });

        if (!answer.ok) {
            setIsBusy(false);
            setProblem(answer.message ?? t('helper_page.not_sent'));

            return;
        }
        router.visit(answer.data.url);
    };

    return (
        <section
            aria-labelledby="helper-send"
            className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <h2 id="helper-send" className="text-h3 text-text-primary">
                {t('helper_page.send.title')}
            </h2>
            <p className="text-body text-text-secondary">
                {t('helper_page.send.hint')}{' '}
                {feeTaka === 0
                    ? t('helper_page.send.free')
                    : t('helper_page.send.fee', { taka: money(feeTaka) })}
            </p>
            {talk.level === 'danger' ? (
                <p className="text-body-strong text-text-danger">
                    {t('helper_page.send.danger')}
                </p>
            ) : null}
            {own.map((line) => (
                <Checkbox
                    key={line.id}
                    label={line.text}
                    className="wrap-anywhere"
                    checked={!left.includes(line.id)}
                    disabled={isBusy}
                    onCheckedChange={(isTicked) =>
                        setLeft((now) =>
                            isTicked === true
                                ? now.filter((id) => id !== line.id)
                                : [...now, line.id],
                        )
                    }
                />
            ))}
            {problem === null ? null : (
                <Alert tone="warning" title={problem} announce />
            )}
            <div className="flex flex-wrap gap-2">
                <Button
                    loading={isBusy}
                    disabled={left.length >= own.length}
                    className={wrapButton}
                    onClick={() => void send()}
                >
                    {t('helper_page.send.go')}
                </Button>
                <Button
                    variant="secondary"
                    disabled={isBusy}
                    className={wrapButton}
                    onClick={() => setIsOpen(false)}
                >
                    {t('helper_page.send.stop')}
                </Button>
            </div>
        </section>
    );
}
