// How a length and a file size are written beside a video, in the visitor's digits.
import { applyDigits } from '@/kit/i18n/format';
import type { Digits } from '@/kit/i18n/format';

/** 65 is "1:05", 3725 is "1:02:05". */
export function clockText(seconds: number, digits: Digits): string {
    const whole = Math.max(0, Math.round(seconds));
    const [hours, minutes, rest] = [
        Math.floor(whole / 3600),
        Math.floor(whole / 60) % 60,
        String(whole % 60).padStart(2, '0'),
    ];

    return applyDigits(
        hours > 0
            ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}`
            : `${minutes}:${rest}`,
        digits,
    );
}

/** The MB a phone company would count (a million bytes): one decimal under 10, whole above. Never "0". */
export function megabytes(bytes: number, digits: Digits): string {
    const mb = bytes / 1_000_000;

    return applyDigits(
        String(
            mb < 10 ? Math.max(0.1, Math.round(mb * 10) / 10) : Math.round(mb),
        ),
        digits,
    );
}
