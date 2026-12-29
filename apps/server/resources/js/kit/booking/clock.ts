import { applyDigits } from '@/kit/i18n/format';
import type { Digits } from '@/kit/i18n/format';

/** Whole seconds as "2:05". */
export function formatClock(seconds: number, digits: Digits): string {
    const whole = Math.max(0, Math.floor(seconds));

    return applyDigits(
        `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`,
        digits,
    );
}
