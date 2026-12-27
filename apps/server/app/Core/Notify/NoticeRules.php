<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\MessageLog;

/** What code decides about a message, by its text key; no setting reaches it (plan-WP-15 decisions 9 and 10). */
final class NoticeRules
{
    /**
     * The words a person must get in any case, because it is how they hear of it at all: also when their account is switched
     * off, over the limit per login and with an empty pot (plan-WP-15, "The 28 SMS of today"). Everything `security.` too.
     */
    private const array IN_ANY_CASE = [
        'accounts.deletion_accepted', 'accounts.dependant_deletion_accepted', 'accounts.removed_deletion_accepted',
        'accounts.deletion_last_notice', 'accounts.dependant_deletion_last_notice', 'accounts.removed_deletion_last_notice',
        'accounts.account_deleted',
        'accounts.deletion_in_progress', 'accounts.removed_deletion_in_progress', 'accounts.dependant_deletion_requested', 'accounts.deletion_kept', 'accounts.deletion_accept_undone',
        'accounts.phone_move_requested', 'accounts.phone_return_requested',
        'accounts.phone_move_decided', 'accounts.phone_move_old_number', 'accounts.phone_return_old_number', 'accounts.phone_move_refused',
        'staff.phone_changed_old', 'staff.phone_changed_new',
    ];

    /** Their link opens something by itself, so the text is not kept after it left: whoever reads the table later could use it. */
    private const array HOLDS_A_KEY = [
        'accounts.phone_move_requested', 'accounts.phone_return_requested', 'accounts.phone_move_old_number', 'security.phone_change_not_me',
    ];

    /** They tell what has happened, and that stays true. Everything `security.` and `staff.` too. */
    private const array WHAT_HAPPENED = [
        'accounts.account_deleted', 'accounts.deletion_in_progress', 'accounts.removed_deletion_in_progress', 'accounts.dependant_deletion_requested',
        'accounts.deletion_kept', 'accounts.deletion_accept_undone', 'accounts.invitation_stopped',
        'accounts.phone_move_decided', 'accounts.phone_move_old_number', 'accounts.phone_return_old_number', 'accounts.phone_move_refused',
    ];

    /**
     * The table "which notice goes where" for the SMS of a notice (decision 10); a key that is not here has no SMS of its own.
     * A package adds its keys here, with its texts in the seeder.
     */
    public static function of(string $templateKey): ?NoticeRule
    {
        return match ($templateKey) {
            'booking.confirmed' => new NoticeRule('booking_confirmed', circle: Circle::Side),
            'booking.moved', 'booking.cancelled', 'booking.doctor_cannot_come' => new NoticeRule('booking_changed', circle: Circle::Side, night: NoticeNight::GoesForTheMorning, mustArrive: true),
            'booking.reminder_day' => new NoticeRule('reminder_minutes', circle: Circle::Side, night: NoticeNight::Held, mark: 1440),
            'booking.reminder_hour' => new NoticeRule('reminder_minutes', circle: Circle::Side, mark: 60),
            'booking.reminder_soon' => new NoticeRule('reminder_minutes', circle: Circle::Side, mark: 10),
            'booking.doctor_new', 'booking.doctor_moved', 'booking.doctor_cancelled' => new NoticeRule('doctor_booking'),
            'complaint.answered' => new NoticeRule('complaint_answer', night: NoticeNight::Held),
            default => null,
        };
    }

    /** What the quiet hours do to a text that leaves now. An ordinary text that nobody has thought of waits: that harms nobody. */
    public static function night(MessageLog $row): NoticeNight
    {
        $pot = Pot::from($row->pot);
        if ($pot !== Pot::Normal || self::goesInAnyCase($row->template_key)) {
            return NoticeNight::Goes;
        }

        return self::of($row->template_key)->night ?? NoticeNight::Held;
    }

    public static function goesInAnyCase(string $templateKey): bool
    {
        return str_starts_with($templateKey, 'security.') || in_array($templateKey, self::IN_ANY_CASE, true);
    }

    /** May its row name no thing to ask about (AskAgain)? Every other text must say what it is about. */
    public static function tellsWhatHappened(string $templateKey): bool
    {
        return str_starts_with($templateKey, 'security.') || str_starts_with($templateKey, 'staff.') || in_array($templateKey, self::WHAT_HAPPENED, true);
    }

    /**
     * Its text goes when the row ends (plan-WP-15 decision 9). Either the row names no login and no person, so nothing leads to
     * it when that person is erased later. Or it is an account text without its person: an erasure took the person away, and
     * the text may still leave to a parent (EndMessagesOf); a staff text never had one and keeps its words, for they are about work.
     * Or its words hold a link that needs no sign-in.
     */
    public static function isLastWord(MessageLog $row): bool
    {
        return in_array($row->template_key, self::HOLDS_A_KEY, true)
            || ($row->person_id === null && ($row->user_id === null || (in_array($row->template_key, self::IN_ANY_CASE, true) && ! str_starts_with($row->template_key, 'staff.'))));
    }
}
