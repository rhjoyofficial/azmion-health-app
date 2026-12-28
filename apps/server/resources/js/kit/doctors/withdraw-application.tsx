// Deleting an own draft application (plan-WP-11 decision 4): a red button, and a dialog that says
// what goes and asks for the PIN. The server signs the browser out; a refusal stays in the dialog.
import { router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import {
    SecondStepField,
    firstError,
    problemOf,
    problemText,
} from '@/kit/auth/code-step';
import { unlessExpired } from '@/kit/data/stale-write';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';

const PIN_LENGTH = 6;

export function WithdrawApplication({ url }: { url: string }) {
    const { t } = useI18n();
    const [isOpen, setOpen] = useState(false);
    const [pin, setPin] = useState('');
    const [error, setError] = useState<string>();
    const [busy, setBusy] = useState(false);
    // The server signs the browser out: the answer is another page.
    const nextPage = useNextPage();

    const refuse = (words: string) => {
        setPin('');
        setError(words);
    };

    const send = () => {
        if (pin.length !== PIN_LENGTH) {
            setError(t('auth_errors.pin_format'));

            return;
        }

        setError(undefined);
        router.post(
            url,
            { pin },
            nextPage({
                preserveState: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: (page) => {
                    const problem = problemOf(page);

                    if (problem) {
                        refuse(problemText(t, problem));
                    }
                },
                onError: unlessExpired((errors) =>
                    refuse(
                        firstError(errors, ['pin', 'form']) ??
                            t('auth.problem.generic'),
                    ),
                ),
            }),
        );
    };

    return (
        <div>
            <Button
                variant="danger"
                icon={Trash2}
                onClick={() => setOpen(true)}
            >
                {t('doctors.withdraw.button')}
            </Button>
            <ConfirmDialog
                open={isOpen}
                onOpenChange={(next) => {
                    setOpen(next);
                    setPin('');
                    setError(undefined);
                }}
                tone="danger"
                title={t('doctors.withdraw.title')}
                description={t('doctors.withdraw.body')}
                confirmLabel={t('doctors.withdraw.confirm')}
                onConfirm={send}
                busy={busy}
            >
                <SecondStepField
                    id="withdraw-pin"
                    method="pin"
                    value={pin}
                    onChange={(next) => {
                        setPin(next);
                        setError(undefined);
                    }}
                    error={error}
                />
            </ConfirmDialog>
        </div>
    );
}
