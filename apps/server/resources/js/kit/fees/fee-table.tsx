// The prices of one speciality, or of one doctor in it: a row for each kind of consult, a column for
// video and for audio (plan-WP-11 decisions 26, 29). A price that waits for its day stands below the
// one in force, with its day. For a doctor without an own price the one of the speciality is shown
// and named as such: that is what a patient pays.
import { Undo2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { ScrollBox } from '@/kit/data/data-table';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ConsultMode, FeeKind, FeeRow } from '@/types/doctors-pages';
import { FEE_KINDS, FEE_MODES, useFeeWords } from './fee-words';

export function FeeTable({
    name,
    fees,
    fallback,
    run,
}: {
    /** Whose prices these are: the caption for screen readers. */
    name: string;
    fees: FeeRow[];
    /** The prices of the speciality, on the page of a doctor. */
    fallback?: { kind: FeeKind; mode: ConsultMode; feeTaka: number }[];
    run: RunAction;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { kindOf, modeOf } = useFeeWords();
    const [leaving, setLeaving] = useState<FeeRow | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string>();

    const cell = (kind: FeeKind, mode: ConsultMode) => {
        const here = fees.filter(
            (fee) => fee.kind === kind && fee.mode === mode,
        );
        const now = here.find((fee) => !fee.isFuture);
        const general = fallback?.find(
            (fee) => fee.kind === kind && fee.mode === mode,
        );

        return (
            <div className="flex flex-col items-start gap-1">
                {now ? (
                    <span className="text-body-strong text-text-primary">
                        {format.money(now.feeTaka)}
                    </span>
                ) : general ? (
                    <>
                        <span className="text-text-primary">
                            {format.money(general.feeTaka)}
                        </span>
                        <span className="text-small text-text-secondary">
                            {t('fees.table.of_speciality')}
                        </span>
                    </>
                ) : (
                    <span className="text-text-secondary">
                        {t('fees.table.none')}
                    </span>
                )}
                {here
                    .filter((fee) => fee.isFuture)
                    .map((fee) => (
                        <div
                            key={fee.id}
                            className="flex flex-col items-start gap-1"
                        >
                            <span className="text-small text-text-secondary">
                                {t('fees.table.from', {
                                    amount: format.money(fee.feeTaka),
                                    date: format.date(fee.validFrom),
                                })}
                            </span>
                            {fee.withdraw ? (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    icon={Undo2}
                                    className="-mr-2 -ml-3"
                                    aria-label={t('fees.table.withdraw_of', {
                                        kind: kindOf(kind),
                                        mode: modeOf(mode),
                                        name,
                                    })}
                                    onClick={() => {
                                        setError(undefined);
                                        setLeaving(fee);
                                    }}
                                >
                                    {t('fees.withdraw')}
                                </Button>
                            ) : null}
                        </div>
                    ))}
            </div>
        );
    };

    return (
        <>
            <ScrollBox label={t('fees.table.caption', { name })}>
                <table className="w-full border-collapse text-left text-body">
                    <caption className="sr-only">
                        {t('fees.table.caption', { name })}
                    </caption>
                    <thead className="bg-surface-sunken">
                        <tr>
                            <th
                                scope="col"
                                className="h-11 px-2 text-label text-text-secondary sm:px-3"
                            >
                                {t('fees.field.kind')}
                            </th>
                            {FEE_MODES.map((mode) => (
                                <th
                                    key={mode}
                                    scope="col"
                                    className="h-11 px-2 text-label text-text-secondary sm:px-3"
                                >
                                    {modeOf(mode)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {FEE_KINDS.map((kind) => (
                            <tr
                                key={kind}
                                className="border-t border-border-default align-top"
                            >
                                <th
                                    scope="row"
                                    className="px-2 py-3 text-body font-normal text-text-primary sm:px-3"
                                >
                                    {kindOf(kind)}
                                </th>
                                {FEE_MODES.map((mode) => (
                                    <td
                                        key={mode}
                                        className="px-2 py-3 sm:px-3"
                                    >
                                        {cell(kind, mode)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </ScrollBox>
            <ConfirmDialog
                open={leaving !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setLeaving(null);
                    }
                }}
                tone="danger"
                title={t('fees.withdraw_fee.title')}
                description={t('fees.withdraw_fee.text')}
                confirmLabel={t('fees.withdraw')}
                reasonRequired={{ minLength: 1, maxLength: 500 }}
                busy={busy}
                onConfirm={(reason) => {
                    if (!leaving?.withdraw) {
                        return;
                    }

                    setBusy(true);
                    run(
                        {
                            method: 'delete',
                            url: leaving.withdraw.url,
                            data: { reason },
                        },
                        {
                            onSuccess: () => setLeaving(null),
                            onError: (errors) =>
                                setError(errors.form ?? errors.reason),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            >
                {error ? (
                    <p role="alert" className="text-body text-text-danger">
                        {error}
                    </p>
                ) : null}
            </ConfirmDialog>
        </>
    );
}
