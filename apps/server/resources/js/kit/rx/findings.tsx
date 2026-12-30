// What the checker found (plan-WP-17 decisions 9 to 17). Red: the line cannot be signed. Serious: a reason in words. Tick: read and
// ticked, or yes and no. Quiet: only a line. The number of rules and pairs that were asked stands below, because an empty list says
// nothing while our lists are small.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxCheck, RxFinding } from '@/types/prescriptions-pages';

const REASON_MIN = 10;
const ORDER = ['stop', 'serious', 'tick', 'quiet'];
const TONE = {
    stop: 'danger',
    serious: 'danger',
    tick: 'warning',
    quiet: 'neutral',
} as const;

export function Findings({
    check,
    answers,
    nameOf,
    onAnswer,
    onAddAdvice,
}: {
    check: RxCheck;
    answers: Record<string, string | null>;
    /** The name of a medicine by the key of its line. */
    nameOf: (lineKey: string) => string | null;
    onAnswer: (key: string, answer: string | null | undefined) => void;
    /** Puts the sentence "do not stop suddenly" into the advice. */
    onAddAdvice: (() => void) | null;
}) {
    const { t } = useI18n();
    const findings = check.findings.toSorted(
        (a, b) => ORDER.indexOf(a.level) - ORDER.indexOf(b.level),
    );

    return (
        <div className="flex flex-col gap-4">
            {findings.length === 0 ? (
                <p className="text-body text-text-primary">
                    {t('rx_page.check.nothing')}
                </p>
            ) : (
                <ul className="flex flex-col gap-4">
                    {findings.map((one) => (
                        <li
                            key={one.key}
                            className="flex flex-col gap-3 rounded-md border border-border-default p-4"
                        >
                            <div className="flex flex-wrap items-center gap-2">
                                <Badge tone={TONE[one.level]}>
                                    {t(`rx_page.check.level.${one.level}`)}
                                </Badge>
                                {one.lineKey === null ? null : (
                                    <span className="text-label text-text-secondary">
                                        {nameOf(one.lineKey)}
                                    </span>
                                )}
                            </div>
                            <p className="text-body wrap-anywhere text-text-primary">
                                {one.text}
                            </p>
                            <Answer
                                finding={one}
                                isThere={one.key in answers}
                                answer={answers[one.key] ?? null}
                                onAnswer={(answer) => onAnswer(one.key, answer)}
                            />
                            {one.sayDoNotStop && onAddAdvice !== null ? (
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    className="self-start"
                                    onClick={onAddAdvice}
                                >
                                    {t('rx_page.check.do_not_stop')}
                                </Button>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}
            <p className="text-body text-text-secondary">
                {t('rx_page.check.asked', {
                    pairs: check.pairs,
                    contents: check.contents,
                    pregnancy: check.pregnancyRules,
                })}
            </p>
            {check.sampleRules ? (
                <p className="text-body-strong text-text-warning">
                    {t('rx_page.check.sample')}
                </p>
            ) : null}
        </div>
    );
}

function Answer({
    finding,
    isThere,
    answer,
    onAnswer,
}: {
    finding: RxFinding;
    isThere: boolean;
    answer: string | null;
    onAnswer: (answer: string | null | undefined) => void;
}) {
    const { t } = useI18n();
    const [reason, setReason] = useState(answer ?? '');

    if (finding.level === 'serious') {
        const isShort = Array.from(reason.trim()).length < REASON_MIN;

        return (
            <FormField
                label={t('rx_page.check.reason')}
                hint={t('rx_page.check.reason_hint', { n: REASON_MIN })}
                error={
                    reason !== '' && isShort
                        ? t('rx_page.check.reason_short')
                        : undefined
                }
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={2}
                        maxLength={500}
                        value={reason}
                        onChange={(event) => {
                            setReason(event.target.value);
                            onAnswer(event.target.value.trim() || undefined);
                        }}
                    />
                )}
            </FormField>
        );
    }

    if (finding.level !== 'tick') {
        return null;
    }

    if (finding.asks === 'in_person') {
        return (
            <RadioGroup
                label={t('rx_page.check.in_person')}
                required
                orientation="horizontal"
                value={answer === 'yes' || answer === 'no' ? answer : null}
                onChange={onAnswer}
                options={(['yes', 'no'] as const).map((value) => ({
                    value,
                    label: t(`rx_page.facts.${value}`),
                }))}
            />
        );
    }

    return (
        <Checkbox
            label={t(
                finding.asks === 'not_prescribed'
                    ? 'rx_page.check.not_prescribed'
                    : 'rx_page.check.read',
            )}
            checked={isThere}
            onCheckedChange={(is) => onAnswer(is === true ? null : undefined)}
        />
    );
}
