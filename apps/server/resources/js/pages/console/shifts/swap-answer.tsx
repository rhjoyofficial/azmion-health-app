// DC-18, the parts for the named colleague (yes or no) and for the supervisor of the shift (approve or decline).
// Owner: group E2 (plan-WP-11 decision 45). Rendered once by console/shifts/index (E1).
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale, unlessExpired } from '@/kit/data/stale-write';
import { dhakaDay, useShiftWords } from '@/kit/doctors/shift-parts';
import { SwapDecisions } from '@/kit/doctors/swap-parts';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { ShiftsPageProps, SwapAsk } from '@/types/doctors-pages';

export default function SwapAnswer({
    swapAsks,
    swapDecisions,
    seatChoices,
}: Pick<ShiftsPageProps, 'swapAsks' | 'swapDecisions' | 'seatChoices'>) {
    const { t } = useI18n();

    return (
        <>
            {swapAsks.length === 0 ? null : <Asks asks={swapAsks} />}
            {swapDecisions.length === 0 ? null : (
                <section className="flex flex-col gap-3">
                    <h2 className="text-h2 text-text-primary">
                        {t('roster_swaps.decide.title')}
                    </h2>
                    <SwapDecisions
                        rows={swapDecisions}
                        choices={seatChoices}
                        needsReason={false}
                    />
                </section>
            )}
        </>
    );
}

function Asks({ asks }: { asks: SwapAsk[] }) {
    const { t } = useI18n();
    const words = useShiftWords();
    const [open, setOpen] = useState<{
        answer: 'accept' | 'decline';
        ask: SwapAsk;
    } | null>(null);
    const [busy, setBusy] = useState(false);
    const close = () => setOpen(null);
    const answer = open?.answer ?? 'accept';

    const send = () => {
        if (open === null) {
            return;
        }

        setBusy(true);
        router.post(
            open.ask.answerUrl,
            { answer: open.answer, version: open.ask.version },
            {
                preserveScroll: true,
                preserveState: keepUnlessStale,
                // The answer, yes or no, stands on the page: the dialog closes either way.
                onSuccess: close,
                onError: unlessExpired(close),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-h2 text-text-primary">
                {t('roster_swaps.ask.title')}
            </h2>
            <ul className="flex flex-col gap-3">
                {asks.map((ask) => (
                    <li key={ask.answerUrl}>
                        <AdminCard
                            headingLevel={3}
                            title={t('roster_swaps.ask.from', {
                                name: ask.requesterName,
                            })}
                            description={`${words.day(dhakaDay(ask.shift.startsAt))} · ${words.time(ask.shift)} · ${words.kind(ask.shift)}`}
                        >
                            <div className="flex flex-col gap-1 text-body text-text-primary">
                                <p>
                                    {t('roster_swaps.role', {
                                        role: t(`roster.role.${ask.role}`),
                                    })}
                                </p>
                                {ask.note === null ? null : (
                                    <p className="break-words">
                                        {t('roster_swaps.note', {
                                            note: ask.note,
                                        })}
                                    </p>
                                )}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    onClick={() =>
                                        setOpen({ answer: 'accept', ask })
                                    }
                                >
                                    {t('roster_swaps.ask.accept')}
                                </Button>
                                <Button
                                    variant="secondary"
                                    onClick={() =>
                                        setOpen({ answer: 'decline', ask })
                                    }
                                >
                                    {t('roster_swaps.ask.decline')}
                                </Button>
                            </div>
                        </AdminCard>
                    </li>
                ))}
            </ul>
            <ConfirmDialog
                open={open !== null}
                onOpenChange={(isOpen) => (isOpen ? undefined : close())}
                tone={answer === 'accept' ? 'confirm' : 'danger'}
                title={t(`roster_swaps.ask.${answer}_title`)}
                description={t(`roster_swaps.ask.${answer}_body`, {
                    name: open?.ask.requesterName ?? '',
                })}
                confirmLabel={t(`roster_swaps.ask.${answer}`)}
                busy={busy}
                onConfirm={send}
            />
        </section>
    );
}
