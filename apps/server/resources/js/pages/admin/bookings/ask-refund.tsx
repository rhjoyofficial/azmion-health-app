// "The patient wants money back" (plan-WP-13 decision 26): support writes it down, finance answers. No
// money moves by it, so no PIN is asked.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { DecisionDialog, useDecide } from '../money/parts';

export function AskRefund({ url }: { url: string }) {
    const { t } = useI18n();
    const decide = useDecide();
    const [asking, setAsking] = useState(false);

    return (
        <>
            <Button
                variant="secondary"
                className="self-start max-sm:self-stretch"
                onClick={() => {
                    decide.reset();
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
                    decide.send(url, { reason: reason ?? '' }, () =>
                        setAsking(false),
                    )
                }
            />
            {decide.dialog}
        </>
    );
}
