// "The patient wants money back" (plan-WP-13 decision 26): support writes it down, finance answers. No
// money moves by it, so no PIN is asked. It stays on the page when the button goes: what was sent, or why
// nothing was, is said where the button stood.
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useFocusOnNews } from '@/kit/booking/news-focus';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { DecideNews, DecisionDialog, useDecide } from '../money/parts';

/** The field of its refusals. The page has a cancel too, with words of its own. */
export const ASK_FIELD = 'ask';

export function AskRefund({ url }: { url: string | null }) {
    const { t } = useI18n();
    const decide = useDecide();
    const [asking, setAsking] = useState(false);
    const [isSent, setSent] = useState(false);
    const refused = usePage().props.errors?.[ASK_FIELD];

    // Somebody was quicker: the window goes with the button, and does not come back with it.
    if (url === null && asking) {
        setAsking(false);
    }

    return (
        <>
            {refused ? <DecideNews decide={decide} /> : null}
            {isSent ? <Sent /> : null}
            {url === null ? null : (
                <>
                    <Button
                        variant="secondary"
                        className="self-start max-sm:self-stretch"
                        onClick={() => {
                            decide.reset();
                            setSent(false);
                            setAsking(true);
                        }}
                    >
                        {t('money_office.ask.open')}
                    </Button>
                    <DecisionDialog
                        decide={decide}
                        open={asking}
                        onOpenChange={setAsking}
                        title={t('money_office.ask.title')}
                        description={t('money_office.ask.body')}
                        confirmLabel={t('money_office.ask.send')}
                        noteLabel={t('money_office.ask.label')}
                        noteHint={t('money_office.ask.hint')}
                        onConfirm={(reason) =>
                            decide.send(url, { reason: reason ?? '' }, () => {
                                setAsking(false);
                                setSent(true);
                            })
                        }
                    />
                </>
            )}
            {decide.dialog}
        </>
    );
}

/** The message of the server goes away by itself. This line does not. */
function Sent() {
    const { t } = useI18n();
    const words = t('money_office.ask.sent');
    const box = useFocusOnNews(words);

    return (
        <div ref={box} tabIndex={-1} className="outline-none">
            <Alert tone="success" title={words} />
        </div>
    );
}
