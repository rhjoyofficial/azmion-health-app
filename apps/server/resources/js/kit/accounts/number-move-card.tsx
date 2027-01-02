// "Someone asked to move your account to another number" on the security page of its owner (WP-26, finding 62): when, how the new number
// ends, one press, one question with what the press does, and then what happened. The notice and the SMS name this button by its words.
import { ShieldQuestion } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { firstError } from '@/kit/auth/code-step';
import { useFocusOnNews } from '@/kit/booking/news-focus';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { NumberMoveProps } from '@/types/auth-pages';
import { AccountCard, useBusy, usePlainRun, wrapButton } from './account-page';

/** Stays on the page without a request as well: what the press did is said when the request is gone. */
export function NumberMoveCard({ move }: { move: NumberMoveProps | null }) {
    const { t } = useI18n();
    const format = useFormat();
    const { busy, send } = useBusy(usePlainRun());
    const [isAsking, setIsAsking] = useState(false);
    const [isStopped, setIsStopped] = useState(false);
    const [refusal, setRefusal] = useState<string>();
    // The button that was pressed is gone with the request: the words that say what happened have the focus.
    const news = useFocusOnNews(
        refusal ?? (isStopped && move === null ? 'stopped' : null),
    );

    const stop = (url: string) =>
        send(
            { method: 'post', url },
            {
                onSuccess: () => {
                    setIsAsking(false);
                    setIsStopped(true);
                    setRefusal(undefined);
                },
                onError: (errors) => {
                    setIsAsking(false);
                    setRefusal(firstError(errors, ['form']));
                },
            },
        );

    return (
        <>
            <div
                ref={news}
                tabIndex={-1}
                className="scroll-mt-28 rounded-lg empty:hidden"
            >
                {refusal ? (
                    <Alert tone="danger" announce title={refusal} />
                ) : isStopped && move === null ? (
                    <Alert
                        tone="success"
                        announce
                        title={t('accounts.number_move.done_title')}
                    >
                        {t('accounts.number_move.done_body')}
                    </Alert>
                ) : null}
            </div>
            {move === null ? null : (
                <AccountCard title={t('accounts.number_move.card_title')}>
                    <p className="text-body text-text-primary">
                        {t('accounts.number_move.card_asked', {
                            at: format.dateTime(move.askedAt),
                            digits: move.newPhoneLast3,
                        })}
                    </p>
                    <p className="text-body text-text-primary">
                        {t('accounts.number_move.card_if_not')}
                    </p>
                    <Button
                        variant="danger"
                        className={`${wrapButton} self-start max-sm:w-full`}
                        onClick={() => {
                            setRefusal(undefined);
                            setIsAsking(true);
                        }}
                    >
                        {t('accounts.number_move.confirm')}
                    </Button>
                </AccountCard>
            )}
            <ConfirmDialog
                open={isAsking && move !== null}
                onOpenChange={setIsAsking}
                tone="danger"
                icon={ShieldQuestion}
                title={t('accounts.number_move.ask_title')}
                description={[
                    t('accounts.number_move.effect_stopped'),
                    t('accounts.number_move.effect_support'),
                    t('accounts.number_move.effect_open'),
                ].join(' ')}
                confirmLabel={t('accounts.number_move.ask_stop')}
                cancelLabel={t('accounts.number_move.ask_back')}
                busy={busy}
                onConfirm={() => move && stop(move.objectUrl)}
            />
        </>
    );
}
