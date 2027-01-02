// Web formatters, the exact mirror of the server's MoneyFormat, DateFormat, DigitStyle and
// NumberGrouping (plan-WP-06 decision 18, R20). Parity is proven by tests/Fixtures/format-cases.json.
// Money never becomes a float: amounts are whole taka and are formatted from their digits.

export type Digits = 'latin' | 'bangla';
export type Grouping = 'lakh' | 'international';

export interface FormatOptions {
    digits?: Digits;
    grouping?: Grouping;
}

export const TAKA_SIGN = '৳';

const BANGLA_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

/** Rewrites every digit into the style; everything else stays (DigitStyle::apply). */
export function applyDigits(text: string, digits: Digits): string {
    if (digits === 'bangla') {
        return text.replace(/[0-9]/g, (d) => BANGLA_DIGITS[Number(d)]);
    }

    return text.replace(/[০-৯]/g, (d) => String(BANGLA_DIGITS.indexOf(d)));
}

/** Groups a string of digits, no sign (NumberGrouping::apply): 1234567 -> 12,34,567 or 1,234,567. */
export function groupDigits(digitString: string, grouping: Grouping): string {
    if (digitString.length <= 3) {
        return digitString;
    }

    // Only ASCII digits reach here, so a plain split is safe.
    const reverse = (s: string) => s.split('').reverse().join('');
    const chunks = (s: string, size: number) =>
        s.match(new RegExp(`.{1,${size}}`, 'g')) ?? [];

    if (grouping === 'international') {
        return reverse(chunks(reverse(digitString), 3).join(','));
    }

    const head = digitString.slice(0, -3);

    return `${reverse(chunks(reverse(head), 2).join(','))},${digitString.slice(-3)}`;
}

function wholeDigits(value: number | bigint | string): {
    negative: boolean;
    digits: string;
} {
    let text: string;

    if (typeof value === 'number') {
        if (!Number.isSafeInteger(value)) {
            throw new RangeError(
                'Only whole numbers within the safe integer range can be formatted.',
            );
        }
        text = String(value);
    } else {
        text = String(value);
    }

    if (!/^-?\d+$/.test(text)) {
        throw new RangeError('Only whole numbers can be formatted.');
    }

    const negative = text.startsWith('-') && !/^-0+$/.test(text);

    // A digit string is read as the number it writes: "007" is 7 (verifier round 1, LOW 9).
    return {
        negative,
        digits: text.replace(/^-/, '').replace(/^0+(?=\d)/, ''),
    };
}

/** "12,34,567", "-1,250", "৪২". */
export function formatNumber(
    value: number | bigint | string,
    options: FormatOptions = {},
): string {
    const { negative, digits } = wholeDigits(value);
    const text =
        (negative ? '-' : '') + groupDigits(digits, options.grouping ?? 'lakh');

    return applyDigits(text, options.digits ?? 'latin');
}

/**
 * "1,250৳" (MoneyFormat::short): whole taka; a digit string or bigint beyond 2^53. Below zero with a minus, "-300৳": the part from the
 * wallet, a balance after a refund. That an amount may not be below zero is checked where it is made, never where it is shown: a throw
 * here takes the whole page away.
 */
export function formatMoney(
    taka: number | bigint | string,
    options: FormatOptions = {},
): string {
    return formatNumber(taka, options) + TAKA_SIGN;
}

/**
 * Basis points as the percent a person reads, two decimals, in the digit style of money:
 * 1850 -> "18.50", or "১৮.৫০" with Bangla digits (WP-09 step 5, the owner's decision D4). Web only:
 * the server sends basis points and never shows a setting's percent, so this one has no mirror.
 */
export function formatPercent(bp: number, options: FormatOptions = {}): string {
    return applyDigits((bp / 100).toFixed(2), options.digits ?? 'latin');
}

/**
 * A share of a price inside a sentence, without the sign: 5000 -> "50", 3350 -> "33.50". The decimals of a setting mean nothing to
 * somebody who reads what they get back.
 */
export function formatShare(bp: number, options: FormatOptions = {}): string {
    return bp % 100 === 0
        ? formatNumber(bp / 100, options)
        : formatPercent(bp, options);
}

const dhakaParts = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Asia/Dhaka',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: 'numeric',
    minute: '2-digit',
    hourCycle: 'h23',
});

function parts(moment: string | Date): {
    day: string;
    month: string;
    year: string;
    hour: number;
    minute: string;
} {
    const date = typeof moment === 'string' ? new Date(moment) : moment;

    if (Number.isNaN(date.getTime())) {
        throw new RangeError('Not a valid moment.');
    }

    // formatToParts, not format(): Intl puts a narrow no-break space before am/pm (R20).
    const found: Record<string, string> = {};
    for (const part of dhakaParts.formatToParts(date)) {
        found[part.type] = part.value;
    }

    return {
        day: found.day,
        month: found.month,
        year: found.year,
        hour: Number(found.hour) % 24,
        minute: found.minute,
    };
}

/** "15/01/2027" in Dhaka time. */
export function formatDate(
    moment: string | Date,
    options: FormatOptions = {},
): string {
    const p = parts(moment);

    return applyDigits(
        `${p.day}/${p.month}/${p.year}`,
        options.digits ?? 'latin',
    );
}

/** "8:05 pm" in Dhaka time; "am" and "pm" stay in English letters (DateFormat::TIME). */
export function formatTime(
    moment: string | Date,
    options: FormatOptions = {},
): string {
    const p = parts(moment);
    const hour12 = p.hour % 12 === 0 ? 12 : p.hour % 12;

    return applyDigits(
        `${hour12}:${p.minute} ${p.hour < 12 ? 'am' : 'pm'}`,
        options.digits ?? 'latin',
    );
}

/**
 * A time alone is a time of today: "8:05 pm". On any other day in Dhaka the day stands before it: "16/01/2027 8:05 pm". For a moment that
 * stands without its day, an end or a beginning above all.
 */
export function formatMoment(
    moment: string | Date,
    options: FormatOptions = {},
): string {
    return formatDate(moment) === formatDate(new Date())
        ? formatTime(moment, options)
        : formatDateTime(moment, options);
}

/** "15/01/2027 8:05 pm" in Dhaka time. */
export function formatDateTime(
    moment: string | Date,
    options: FormatOptions = {},
): string {
    return `${formatDate(moment, options)} ${formatTime(moment, options)}`;
}
