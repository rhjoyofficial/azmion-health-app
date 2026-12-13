// The shared state of the typed fields (phone, money, date, time): the text in the box, the
// clean value it stands for, and the client hint when it cannot be read. Typed digits follow the
// digits setting (Bangla digits typed on a Latin page become Latin, R17). A `value` prop from the
// caller (for example after a form reset) replaces the text when it stands for something else.
import { useState } from 'react';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { Parsed } from './parse';

export type FieldResult<T> = {
    /** The clean value to send, or null when the box is empty or cannot be read. */
    value: T | null;
    /** What is in the box, digits in Latin. */
    text: string;
    /** The client hint (already translated); undefined when the text is fine or empty. */
    error?: string;
};

export function useParsedField<T, Reason extends string>({
    value,
    defaultValue,
    toText,
    parse,
    message,
    onValueChange,
}: {
    value?: T | null;
    defaultValue?: T | null;
    toText: (value: T) => string;
    parse: (latinText: string) => Parsed<{ value: T }, Reason>;
    /** Reason -> translated hint; return undefined for "empty" on an optional field. */
    message: (reason: Reason) => string | undefined;
    onValueChange?: (result: FieldResult<T>) => void;
}) {
    const { digits } = useI18n();
    const start = value ?? defaultValue;
    const [text, setText] = useState(() =>
        start === undefined || start === null
            ? ''
            : applyDigits(toText(start), digits),
    );
    const [seenValue, setSeenValue] = useState(value);

    const latinText = applyDigits(text, 'latin');
    const parsed = parse(latinText);

    // The caller moved the value (reset, load): show it unless the box already means it.
    if (value !== undefined && value !== seenValue) {
        setSeenValue(value);
        const same = parsed.ok ? parsed.value === value : value === null;

        if (!same) {
            setText(value === null ? '' : applyDigits(toText(value), digits));
        }
    }

    const result: FieldResult<T> = parsed.ok
        ? { value: parsed.value, text: latinText }
        : { value: null, text: latinText, error: message(parsed.reason) };

    const change = (typed: string) => {
        const shown = applyDigits(typed, digits);
        setText(shown);
        const latinTyped = applyDigits(typed, 'latin');
        const next = parse(latinTyped);
        onValueChange?.(
            next.ok
                ? { value: next.value, text: latinTyped }
                : {
                      value: null,
                      text: latinTyped,
                      error: message(next.reason),
                  },
        );
    };

    /** On blur a readable value is shown in its tidy form ("1,250", "7:30 pm"). */
    const tidy = () => {
        if (parsed.ok) {
            setText(applyDigits(toText(parsed.value), digits));
        }
    };

    return {
        text,
        result,
        change,
        tidy,
        /** What a plain form submit sends: the clean value, else the raw text for the server to refuse. */
        submitValue: parsed.ok ? String(parsed.value) : latinText,
    };
}
