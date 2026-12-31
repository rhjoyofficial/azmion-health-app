// The open lines of a batch as a file for the bank (plan-WP-24 decision 14), after the PIN. The file comes in the answer and goes
// straight to the computer of whoever asked; the server keeps none and writes down who took it.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { BankListFile } from '@/types/payout-pages';
import { cardClass } from './parts';
import type { Decide } from './parts';

type Format = 'csv' | 'xlsx';

function save({ name, mime, content }: BankListFile): void {
    const bytes = Uint8Array.from(atob(content), (one) => one.charCodeAt(0));
    const address = URL.createObjectURL(new Blob([bytes], { type: mime }));
    const link = document.createElement('a');
    link.href = address;
    link.download = name;
    link.click();
    // The browser has begun to read it by the next turn.
    setTimeout(() => URL.revokeObjectURL(address), 0);
}

export function BankList({ url, decide }: { url: string; decide: Decide }) {
    const { t } = useI18n();
    const { confirmFirst } = decide;
    const [asking, setAsking] = useState<Format | null>(null);
    const [said, setSaid] = useState<{
        tone: 'success' | 'danger';
        words: string;
    } | null>(null);

    const ask = async (format: Format) => {
        setAsking(format);
        setSaid(null);
        const answer = await requestJson<BankListFile>(`${url}/${format}`);
        setAsking(null);

        if (answer.ok) {
            save(answer.data);
            setSaid({
                tone: 'success',
                words: t('money_office.bank_list.done'),
            });
        } else if (answer.code === 'step_up_required' && confirmFirst) {
            confirmFirst(() => void ask(format));
        } else {
            setSaid({
                tone: 'danger',
                words: answer.message ?? t('money_office.bank_list.failed'),
            });
        }
    };

    return (
        <section className={cardClass}>
            <h2 className="text-h2 text-text-primary">
                {t('money_office.bank_list.title')}
            </h2>
            <p className="text-body text-text-secondary">
                {t('money_office.bank_list.hint')}
            </p>
            {said === null ? null : (
                <Alert tone={said.tone} title={said.words} />
            )}
            <div className="flex flex-wrap gap-3">
                {(['xlsx', 'csv'] as const).map((format) => (
                    <Button
                        key={format}
                        variant="secondary"
                        className="max-sm:w-full"
                        loading={asking === format}
                        disabled={asking !== null}
                        onClick={() => void ask(format)}
                    >
                        {t(`money_office.bank_list.${format}`)}
                    </Button>
                ))}
            </div>
        </section>
    );
}
