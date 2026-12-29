// Parsers behind the group F fields (plan-WP-06 decision 25, R17). Typed Bangla digits count as
// digits everywhere. These are hints for the person typing; the server's FormRequest is the rule.
import { applyDigits } from '@/kit/i18n/format';
import type { Digits } from '@/kit/i18n/format';

export type Parsed<T, Reason extends string> =
    | ({ ok: true } & T)
    | { ok: false; reason: Reason };

const latin = (text: string) => applyDigits(text, 'latin');

/** Bangladesh mobile: 10 digits after +880, starting 13 to 19 (all operators today). */
const NATIONAL_MOBILE = /^1[3-9]\d{8}$/;

export type PhoneReason = 'empty' | 'invalid';

/** "০১৭১২৩৪৫৬৭৮", "01712345678", "+880 1712-345678" -> { e164: "+8801712345678" }. */
export function parsePhone(
    text: string,
): Parsed<{ e164: string; national: string }, PhoneReason> {
    const compact = latin(text).replace(/[\s\-().]/g, '');

    if (compact === '') {
        return { ok: false, reason: 'empty' };
    }

    const digits = compact.replace(/^\+/, '');

    if (
        !/^\d+$/.test(digits) ||
        (compact.startsWith('+') && !digits.startsWith('880'))
    ) {
        return { ok: false, reason: 'invalid' };
    }

    let national = digits;
    if (digits.length === 13 && digits.startsWith('880')) {
        national = digits.slice(3);
    } else if (digits.length === 11 && digits.startsWith('0')) {
        national = digits.slice(1);
    }

    if (!NATIONAL_MOBILE.test(national)) {
        return { ok: false, reason: 'invalid' };
    }

    return { ok: true, e164: `+880${national}`, national };
}

/** The national part as Figma shows it after the +880 prefix: "1712-345678". */
export function formatPhoneNational(national: string): string {
    return national.length === 10
        ? `${national.slice(0, 4)}-${national.slice(4)}`
        : national;
}

/**
 * A stored number as a person here reads and dials it: "+8801712345678" -> "01712-345678". Short numbers
 * (999, 16263), numbers of another country and rows with words in them stay as they are.
 */
export function formatPhoneLocal(stored: string): string {
    const text = stored.trim();

    if (!/^\+?[\d\s\-().]+$/.test(text)) {
        return stored;
    }

    const digits = text.replace(/\D/g, '');
    const isWhole =
        /^(?:\+|00)\s*880/.test(text) ||
        (digits.startsWith('880') && digits.length >= 11);
    const local = isWhole
        ? text.replace(/^(?:\+|00)?\s*880[\s\-.]*(?:\(0\)|0)?[\s\-.]*/, '0')
        : text;
    const national = local.replace(/\D/g, '').replace(/^0/, '');

    return local.startsWith('0') && NATIONAL_MOBILE.test(national)
        ? `0${formatPhoneNational(national)}`
        : local;
}

export type MoneyReason =
    | 'empty'
    | 'not_whole'
    | 'invalid'
    | 'too_large'
    | 'too_small';

/** Whole taka: digits and grouping commas only; "12.5" and "1e3" are refused, never rounded. */
export function parseMoney(
    text: string,
    { min, max }: { min?: number; max?: number } = {},
): Parsed<{ value: number }, MoneyReason> {
    const compact = latin(text).replace(/[\s,৳]/g, '');

    if (compact === '') {
        return { ok: false, reason: 'empty' };
    }

    if (/^\d*\.\d*$/.test(compact) && compact !== '.') {
        return { ok: false, reason: 'not_whole' };
    }

    if (!/^\d+$/.test(compact)) {
        return { ok: false, reason: 'invalid' };
    }

    const whole = compact.replace(/^0+(?=\d)/, '');

    // Compared as text first, so a huge number never passes through a float.
    if (whole.length > 16 || BigInt(whole) > BigInt(Number.MAX_SAFE_INTEGER)) {
        return { ok: false, reason: 'too_large' };
    }

    const value = Number(whole);

    if (max !== undefined && value > max) {
        return { ok: false, reason: 'too_large' };
    }

    if (min !== undefined && value < min) {
        return { ok: false, reason: 'too_small' };
    }

    return { ok: true, value };
}

export type DateReason =
    | 'empty'
    | 'format'
    | 'not_real'
    | 'before_min'
    | 'after_max';

const pad = (n: number) => String(n).padStart(2, '0');

/** A real calendar day? (no 31/02, no 29/02 outside leap years). Years 1900 to 2100. */
export function isRealDate(year: number, month: number, day: number): boolean {
    if (year < 1900 || year > 2100 || month < 1 || month > 12 || day < 1) {
        return false;
    }

    return day <= new Date(Date.UTC(year, month, 0)).getUTCDate();
}

export function toIsoDate(year: number, month: number, day: number): string {
    return `${year}-${pad(month)}-${pad(day)}`;
}

/** "2027-02-01" -> "01/02/2027" (no time zone involved: a calendar day). */
export function isoToDisplay(iso: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);

    return match ? `${match[3]}/${match[2]}/${match[1]}` : '';
}

/** "12/03/1968" (also with - or . and one-digit day or month) -> { iso: "1968-03-12" }. */
export function parseDate(
    text: string,
    { min, max }: { min?: string; max?: string } = {},
): Parsed<{ iso: string; display: string }, DateReason> {
    const compact = latin(text).trim();

    if (compact === '') {
        return { ok: false, reason: 'empty' };
    }

    const match = /^(\d{1,2})[/.\-\s](\d{1,2})[/.\-\s](\d{4})$/.exec(compact);

    if (!match) {
        return { ok: false, reason: 'format' };
    }

    const [day, month, year] = [match[1], match[2], match[3]].map(Number);

    if (!isRealDate(year, month, day)) {
        return { ok: false, reason: 'not_real' };
    }

    const iso = toIsoDate(year, month, day);

    // ISO calendar days compare correctly as text.
    if (min !== undefined && iso < min) {
        return { ok: false, reason: 'before_min' };
    }

    if (max !== undefined && iso > max) {
        return { ok: false, reason: 'after_max' };
    }

    return { ok: true, iso, display: isoToDisplay(iso) };
}

export type TimeReason = 'empty' | 'invalid';

/** "07:30 pm" or "19:30" -> { value: "19:30", display: "7:30 pm" } (DateFormat::TIME style). */
export function parseTime(
    text: string,
): Parsed<{ value: string; display: string }, TimeReason> {
    const compact = latin(text).trim().toLowerCase();

    if (compact === '') {
        return { ok: false, reason: 'empty' };
    }

    const match = /^(\d{1,2})[:.](\d{2})\s*(am|pm)?$/.exec(compact);

    if (!match) {
        return { ok: false, reason: 'invalid' };
    }

    let hour = Number(match[1]);
    const minute = Number(match[2]);
    const meridiem = match[3];

    if (minute > 59) {
        return { ok: false, reason: 'invalid' };
    }

    if (meridiem) {
        if (hour < 1 || hour > 12) {
            return { ok: false, reason: 'invalid' };
        }
        hour = (hour % 12) + (meridiem === 'pm' ? 12 : 0);
    } else if (hour > 23) {
        return { ok: false, reason: 'invalid' };
    }

    const hour12 = hour % 12 === 0 ? 12 : hour % 12;

    return {
        ok: true,
        value: `${pad(hour)}:${pad(minute)}`,
        display: `${hour12}:${pad(minute)} ${hour < 12 ? 'am' : 'pm'}`,
    };
}

/** "620 KB", "4.2 MB" (file sizes are the one place a decimal appears in the kit). */
export function formatBytes(bytes: number, digits: Digits = 'latin'): string {
    const mb = 1024 * 1024;
    const text =
        bytes < mb
            ? `${Math.max(1, Math.round(bytes / 1024))} KB`
            : `${(bytes / mb).toFixed(1)} MB`;

    return applyDigits(text, digits);
}
