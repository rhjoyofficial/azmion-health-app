// What the question of the LeaveGuard says on the pages of a booking.
import { useI18n } from '@/kit/i18n/i18n';
import type { LeaveWords } from './leave-guard';

export function useLeaveWords(): LeaveWords {
    const { t } = useI18n();

    return {
        title: t('booking_steps.leave.title'),
        stay: t('booking_steps.leave.stay'),
        go: t('booking_steps.leave.go'),
        lost: ({ payment, words, recording }) =>
            [
                payment ? t('booking_steps.leave.payment') : null,
                words && recording
                    ? t('booking_steps.leave.both')
                    : recording
                      ? t('booking_steps.leave.recording')
                      : words
                        ? t('booking_steps.leave.words')
                        : null,
            ]
                .filter((line) => line !== null)
                .join(' '),
    };
}
