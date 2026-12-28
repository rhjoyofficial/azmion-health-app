// One text of AD-37 in both languages (plan-WP-15 decision 19): what is sent now, the draft with its preview and the number of SMS,
// and the words before. A content editor saves drafts; an admin publishes one, or goes back to earlier words, after the second step.
//
// Two people at once: every save carries the version its words were typed on. The second one is refused, the typed words stay, and what
// the other one saved stands above them with two ways on (OtherWords).
import { useState } from 'react';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { Preview } from './parts';
import { TextSide } from './text-side';
import type { AskToSend } from './text-side';
import type { MessageTextPage } from './types';
import { useTextWrite } from './use-text-write';

export default function MessageText(page: MessageTextPage) {
    const { t } = useI18n();
    const { send, busy, dialog } = useTextWrite();
    const [asked, setAsked] = useState<AskToSend | null>(null);

    return (
        <AdminPage
            title={page.name}
            description={t('message_texts.show.description', {
                channel: t(`message_texts.channel.${page.channel}`),
                key: page.textKey,
            })}
            back={{ href: page.backUrl, label: t('message_texts.show.back') }}
            activeKey="message-texts"
            dialog={dialog}
        >
            <div className="grid items-start gap-6 xl:grid-cols-2">
                {(['bn', 'en'] as const).map((language) => (
                    <TextSide
                        key={language}
                        page={page}
                        language={language}
                        send={send}
                        busy={busy}
                        onAsk={setAsked}
                    />
                ))}
            </div>
            <SendWindow
                key={asked === null ? 'closed' : asked.kind + asked.words.id}
                asked={asked}
                busy={busy !== null}
                onClose={() => setAsked(null)}
            />
        </AdminPage>
    );
}

/** The last question before words go to everybody: how they look, and a yes to what they cost. */
function SendWindow({
    asked,
    busy,
    onClose,
}: {
    asked: AskToSend | null;
    busy: boolean;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [hasAccepted, setAccepted] = useState(false);
    const [isMissing, setMissing] = useState(false);

    if (asked === null) {
        return null;
    }

    const { kind, words, language } = asked;
    const { costs } = words;

    return (
        <ConfirmDialog
            open
            onOpenChange={(isOpen) => {
                if (!isOpen) {
                    onClose();
                }
            }}
            title={t(`message_texts.${kind}.confirm.title`)}
            description={t(`message_texts.${kind}.confirm.body`, {
                n: words.number,
            })}
            confirmLabel={t(
                kind === 'publish'
                    ? 'message_texts.publish'
                    : 'message_texts.restore.confirm.do',
            )}
            busy={busy}
            onConfirm={() => {
                if (costs !== null && !hasAccepted) {
                    setMissing(true);

                    return;
                }

                asked.onYes(costs === null ? {} : { accept_parts: costs });
            }}
        >
            <Preview words={words} language={language} />
            {costs === null ? null : (
                <Checkbox
                    label={t('message_texts.publish.accept', { count: costs })}
                    checked={hasAccepted}
                    onCheckedChange={(checked) => {
                        setAccepted(checked === true);
                        setMissing(false);
                    }}
                    error={
                        isMissing
                            ? t('message_texts.publish.accept.missing')
                            : undefined
                    }
                />
            )}
        </ConfirmDialog>
    );
}
