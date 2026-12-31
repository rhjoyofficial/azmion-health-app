// AD-63 for a pharmacy: the medicines of this order and nothing else of the prescription. Before the offer each line is answered with "have
// it" and a price or "do not have it"; no other medicine can be typed, and no more than the doctor wrote.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    PartnerMedicine,
    PartnerMedicineLine,
} from '@/types/service-pages';

/** What is sent for one medicine (OfferRequest). */
export type OfferedLine = {
    id: string;
    has: boolean;
    pieces: number | null;
    taka: number | null;
};

type Answer = { has: 'yes' | 'no' | null; pieces: string; taka: number | null };

const MOST_TAKA = 1_000_000;

export function Medicine({
    medicine,
    errors,
    busy,
    onOffer,
}: {
    medicine: PartnerMedicine;
    errors: Record<string, string>;
    busy: boolean;
    /** Null: there is nothing to answer (any more). */
    onOffer: ((lines: OfferedLine[]) => void) | null;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [answers, setAnswers] = useState<Record<string, Answer>>({});
    const answerOf = (line: PartnerMedicineLine): Answer =>
        answers[line.id] ?? {
            has: null,
            pieces: line.most === null ? '' : String(line.most),
            taka: null,
        };
    const offered = medicine.lines.map((line) => toSend(line, answerOf(line)));
    const total = offered.reduce((sum, line) => sum + (line?.taka ?? 0), 0);
    const isReady =
        offered.every((line) => line !== null) &&
        offered.some((line) => line?.has === true);

    return (
        <AdminCard title={t('partner_desk.medicine')}>
            {medicine.isValid ? null : (
                <Alert
                    tone="danger"
                    title={t('partner_desk.medicine_stopped')}
                />
            )}
            {medicine.deliveredOn === null ? null : (
                <Alert
                    tone="warning"
                    title={t('partner_desk.delivered_before', {
                        date: format.date(medicine.deliveredOn),
                    })}
                />
            )}
            <p className="text-body text-text-primary">
                {t('partner_desk.written_by', {
                    doctor: medicine.doctor,
                    number: medicine.bmdc,
                    date: format.date(medicine.date),
                })}
            </p>
            <ul className="flex flex-col gap-6">
                {medicine.lines.map((line, index) => (
                    <li key={line.id} className="flex flex-col gap-3">
                        <div className="text-body wrap-anywhere text-text-primary">
                            <p className="text-body-strong">{line.name}</p>
                            <p>{line.contents}</p>
                            <p>{line.dose}</p>
                            <p className="text-text-secondary">
                                {line.most === null
                                    ? t('partner_desk.whole_course')
                                    : t('partner_desk.most', {
                                          count: line.most,
                                      })}
                            </p>
                        </div>
                        {onOffer === null ? (
                            <Answered line={line} />
                        ) : (
                            <Ask
                                line={line}
                                answer={answerOf(line)}
                                errors={{
                                    pieces:
                                        errors[`lines.${line.id}.pieces`] ??
                                        errors[`lines.${index}.pieces`],
                                    taka: errors[`lines.${index}.taka`],
                                }}
                                onAnswer={(answer) =>
                                    setAnswers((before) => ({
                                        ...before,
                                        [line.id]: answer,
                                    }))
                                }
                            />
                        )}
                    </li>
                ))}
            </ul>
            {onOffer === null ? null : (
                <>
                    <p
                        aria-live="polite"
                        className="text-body-strong text-text-primary"
                    >
                        {t('partner_desk.offer_total', {
                            taka: format.money(total),
                        })}
                    </p>
                    <p className="text-body text-text-secondary">
                        {t('partner_desk.offer_hint')}
                    </p>
                    <Button
                        className="self-start max-sm:self-stretch"
                        disabled={!isReady}
                        loading={busy}
                        onClick={() =>
                            onOffer(offered.filter((line) => line !== null))
                        }
                    >
                        {t('partner_desk.offer')}
                    </Button>
                </>
            )}
            {medicine.totalTaka === null ? null : (
                <p className="text-body-strong text-text-primary">
                    {t('partner_desk.offer_total', {
                        taka: format.money(medicine.totalTaka),
                    })}
                </p>
            )}
            {medicine.payBy === null ? null : (
                <p className="text-body text-text-primary">
                    {t('partner_desk.waits_for_payment', {
                        time: format.dateTime(medicine.payBy),
                    })}
                </p>
            )}
        </AdminCard>
    );
}

/** Null: this medicine is not answered yet. */
function toSend(line: PartnerMedicineLine, answer: Answer): OfferedLine | null {
    if (answer.has === 'no') {
        return { id: line.id, has: false, pieces: null, taka: null };
    }

    const pieces = line.most === null ? null : Number(answer.pieces);
    const isCounted =
        pieces === null ||
        (Number.isInteger(pieces) && pieces >= 1 && pieces <= (line.most ?? 0));

    return answer.has === 'yes' && answer.taka !== null && isCounted
        ? { id: line.id, has: true, pieces, taka: answer.taka }
        : null;
}

function Answered({ line }: { line: PartnerMedicineLine }) {
    const { t } = useI18n();
    const format = useFormat();

    if (line.isAvailable === null) {
        return null;
    }

    return (
        <p className="text-body text-text-primary">
            {line.isAvailable
                ? [
                      line.pieces === null
                          ? null
                          : t('partner_desk.pieces_of', { count: line.pieces }),
                      line.taka === null ? null : format.money(line.taka),
                  ]
                      .filter((word) => word !== null)
                      .join(', ')
                : t('partner_desk.has.no')}
        </p>
    );
}

function Ask({
    line,
    answer,
    errors,
    onAnswer,
}: {
    line: PartnerMedicineLine;
    answer: Answer;
    errors: { pieces: string | undefined; taka: string | undefined };
    onAnswer: (answer: Answer) => void;
}) {
    const { t } = useI18n();

    return (
        <>
            <RadioGroup
                label={t('partner_desk.has', { name: line.name })}
                value={answer.has}
                required
                options={(['yes', 'no'] as const).map((has) => ({
                    value: has,
                    label: t(`partner_desk.has.${has}`),
                }))}
                onChange={(has) => onAnswer({ ...answer, has })}
            />
            {answer.has !== 'yes' ? null : (
                <div className="grid gap-3 sm:grid-cols-2">
                    {line.most === null ? null : (
                        <FormField
                            label={t('partner_desk.pieces')}
                            error={errors.pieces}
                            required
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    inputMode="numeric"
                                    value={answer.pieces}
                                    maxLength={5}
                                    onChange={(event) =>
                                        onAnswer({
                                            ...answer,
                                            pieces: event.target.value.trim(),
                                        })
                                    }
                                />
                            )}
                        </FormField>
                    )}
                    <FormField
                        label={t('partner_desk.price')}
                        error={errors.taka}
                        required
                    >
                        {(control) => (
                            <MoneyInput
                                {...control}
                                min={0}
                                max={MOST_TAKA}
                                onValueChange={(result) =>
                                    onAnswer({
                                        ...answer,
                                        taka:
                                            result.error === undefined
                                                ? result.value
                                                : null,
                                    })
                                }
                            />
                        )}
                    </FormField>
                </div>
            )}
        </>
    );
}
