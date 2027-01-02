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
        'accounts.restored_deletion_accepted', 'accounts.restored_deletion_last_notice',
        'accounts.account_deleted',
        'accounts.deletion_in_progress', 'accounts.removed_deletion_in_progress', 'accounts.dependant_deletion_requested', 'accounts.deletion_kept', 'accounts.deletion_accept_undone',
        'accounts.phone_move_requested', 'accounts.phone_return_requested',
        'accounts.phone_move_decided', 'accounts.phone_move_old_number', 'accounts.phone_return_old_number', 'accounts.phone_move_refused',
        'staff.phone_changed_old', 'staff.phone_changed_new',
        // A doctor who has left opens no page of earnings any more.
        'doctor.last_payout_agreed', 'doctor.last_payout_paid', 'doctor.last_payout_failed',
    ];

    /** The names of `notifications.sms_by_notice` and their keys; SmsByNoticeTest holds this list to of(). */
    private const array SWITCHED = [
        'booking_confirmed' => ['booking.confirmed'],
        'booking_changed' => [
            'booking.moved', 'booking.cancelled', 'booking.doctor_cannot_come',
            self::BOOKING_WORDS, 'booking.out_cancelled', 'booking.out_moved', 'booking.out_passed', 'booking.out_offer',
        ],
        'reminder_minutes' => ['booking.reminder_day', 'booking.reminder_hour', 'booking.reminder_soon'],
        'doctor_booking' => ['booking.doctor_new', 'booking.doctor_moved', 'booking.doctor_cancelled', 'booking.doctor_moved_by_us'],
        'complaint_answer' => ['complaint.answered'],
        'consult_without_prescription' => ['consult.closed_for_doctor'],
        'payment' => [
            self::PAYMENT_WORDS, 'money.paid', 'money.checking', 'money.refund_on_its_way', 'money.refund_arrived', 'money.refund_in_wallet', 'money.refund_delayed',
            'money.request_answered', 'money.wrong_sum',
        ],
        'support' => [self::SUPPORT_WORDS, 'support.answered'],
        'order_ended' => ['order.ended'],
        'partner_waiting' => ['order.waiting'],
        'order_priced' => ['order.priced'],
    ];

    /** Their link or code opens something by itself, so the text is not kept after it left: whoever reads the table later could use it. */
    private const array HOLDS_A_KEY = [
        'accounts.phone_move_requested', 'accounts.phone_return_requested', 'accounts.phone_move_old_number', 'security.phone_change_not_me',
        // The code of an invitation into a call.
        'call.invited',
    ];

    /** They tell what has happened, and that stays true. Everything `security.` and `staff.` too. */
    private const array WHAT_HAPPENED = [
        'accounts.account_deleted', 'accounts.deletion_in_progress', 'accounts.removed_deletion_in_progress', 'accounts.dependant_deletion_requested',
        'accounts.deletion_kept', 'accounts.deletion_accept_undone', 'accounts.invitation_stopped',
        'accounts.phone_move_decided', 'accounts.phone_move_old_number', 'accounts.phone_return_old_number', 'accounts.phone_move_refused',
        'doctor.last_payout_agreed', 'doctor.last_payout_paid', 'doctor.last_payout_failed',
    ];

    public const string BOOKING_WORDS = 'booking.news';

    public const string PAYMENT_WORDS = 'payment.news';

    public const string SUPPORT_WORDS = 'support.news';

    public const string PRESCRIPTION_WORDS = 'prescription.news';

    private const array ONE_FOR_OUR_PEOPLE = ['prescription.changed', 'prescription.cancelled', 'prescription.note'];

    /** A doctor reads a mail about next week; an SMS is for a consult that begins within so many hours. */
    public const int DOCTOR_SMS_HOURS = 24;

    /**
     * The table "which notice goes where" for the SMS of a notice (decision 10); a key that is not here has no SMS of its own.
     * A package adds its keys here, with its texts in the seeder.
     */
    public static function of(string $templateKey): ?NoticeRule
    {
        return match ($templateKey) {
            'booking.confirmed' => new NoticeRule('booking_confirmed', circle: Circle::Side),
            'booking.moved', 'booking.cancelled', 'booking.doctor_cannot_come' => new NoticeRule('booking_changed', circle: Circle::Side, night: NoticeNight::GoesForTheMorning, mustArrive: true),
            // What a doctor who cannot come did (plan-WP-19 decision 19). An offer has less than an hour, and no SMS says a doctor or a price.
            'booking.out_cancelled' => new NoticeRule('booking_changed', circle: Circle::Side, night: NoticeNight::GoesForTheMorning, mustArrive: true, words: 'booking.cancelled'),
            'booking.out_moved' => new NoticeRule('booking_changed', circle: Circle::Side, night: NoticeNight::GoesForTheMorning, mustArrive: true, words: 'booking.moved'),
            'booking.out_passed', 'booking.out_offer', self::BOOKING_WORDS => new NoticeRule('booking_changed', circle: Circle::Side, night: NoticeNight::GoesForTheMorning, mustArrive: true, words: self::BOOKING_WORDS),
            'booking.doctor_moved_by_us' => new NoticeRule('doctor_booking', words: 'booking.doctor_moved'),
            // In the app alone: the doctor did it, or the office with them; and work for the office.
            'booking.doctor_given_away', 'booking.office_doctor_often_out' => null,
            'booking.reminder_day' => new NoticeRule('reminder_minutes', circle: Circle::Side, night: NoticeNight::Held, mark: 1440),
            'booking.reminder_hour' => new NoticeRule('reminder_minutes', circle: Circle::Side, mark: 60),
            'booking.reminder_soon' => new NoticeRule('reminder_minutes', circle: Circle::Side, mark: 10),
            'booking.doctor_new', 'booking.doctor_moved', 'booking.doctor_cancelled' => new NoticeRule('doctor_booking'),
            'consult.closed_for_doctor' => new NoticeRule('consult_without_prescription', circle: Circle::Side, night: NoticeNight::Goes, mustArrive: true),
            // In the app alone: the doctor sits at the console.
            'consult.not_signed' => null,
            // Safety: both go at any hour, nobody can switch them off, and nobody who reads the phone can tell the one from the other.
            'prescription.changed', 'prescription.cancelled' => new NoticeRule(null, Pot::Urgent, Circle::SidePrescriptions, mustArrive: true, words: self::PRESCRIPTION_WORDS),
            'prescription.note' => new NoticeRule(null, Pot::Urgent, Circle::SideHiddenItem, mustArrive: true, words: self::PRESCRIPTION_WORDS),
            // In the app alone: nothing is in danger while it waits to be read.
            'prescription.signed', 'prescription.quiet_note', 'prescription.visit_due', 'prescription.medicine_time', 'prescription.shown_to_doctor',
            'prescription.report_sent', 'prescription.report_answered' => null,
            self::PRESCRIPTION_WORDS => new NoticeRule(null, Pot::Urgent, Circle::SidePrescriptions, mustArrive: true),
            'complaint.answered' => new NoticeRule('complaint_answer', night: NoticeNight::Held, words: self::SUPPORT_WORDS),
            'support.answered' => new NoticeRule('support', night: NoticeNight::Held, words: self::SUPPORT_WORDS),
            'doctor.last_payout_agreed', 'doctor.last_payout_paid', 'doctor.last_payout_failed' => new NoticeRule(null, night: NoticeNight::Held),
            // Paid, decided, given back, needs you.
            'money.paid', 'money.checking', 'money.refund_on_its_way', 'money.refund_arrived', 'money.refund_in_wallet', 'money.refund_delayed',
            'money.request_answered', 'money.wrong_sum' => new NoticeRule('payment', circle: Circle::Payer, night: NoticeNight::Held, words: self::PAYMENT_WORDS),
            // In the app alone, on purpose: "paid" has told of this payment already, and the others are work for the desk of finance.
            'money.receipt_ready', 'money.finance_held', 'money.finance_difference', 'money.finance_request', 'money.finance_refund_stuck', 'money.finance_batch_due',
            // The wallet and the dues (plan-WP-13 decision 49). Money for an account is told by SMS too: security.wallet_payout_asked.
            'money.wallet_payout_sent', 'money.wallet_payout_paid', 'money.wallet_payout_refused', 'money.wallet_payout_back', 'money.wallet_changed',
            'money.due_added', 'money.due_paid', 'money.due_waived' => null,
            // In the app alone: tokens are no news that an SMS is worth, and another hand may hold the phone.
            'perks.tokens_arrived' => null,
            // A severe incident (plan-WP-24 decision 16): at any hour, and nobody can switch it off.
            'staff.incident_waits' => new NoticeRule(null, Pot::Urgent),
            // Work for the desk that looks after the AI: in the app alone.
            'staff.ai_budget_reached' => null,
            // Neutral words that several notices share; the packages for money and for support name them in their own rows.
            self::PAYMENT_WORDS => new NoticeRule('payment', circle: Circle::Payer, night: NoticeNight::Held),
            // plan-WP-16: the doctor waits in the open room. Nobody can switch it off, and it goes at night too.
            'call.ringing' => new NoticeRule(null, pot: Pot::Urgent, circle: Circle::Side),
            // plan-WP-24 decision 22: a health worker acts for the patient from now on. Whoever did not mean that has to hear it at any hour.
            'assist.started' => new NoticeRule(null, pot: Pot::Urgent, circle: Circle::Side),
            // The code of an invitation into a call, for the login it was sent to: it counts for minutes only.
            'call.invited' => new NoticeRule(null, pot: Pot::Urgent, circle: Circle::Login),
            self::SUPPORT_WORDS => new NoticeRule('support', night: NoticeNight::Held),
            // No doctor has answered a dangerous value (plan-WP-18 decision 36): at any hour, nobody can switch it off, and our people call when it is not opened.
            'vault.critical_alert.escalated' => new NoticeRule(null, Pot::Critical, Circle::Critical, mustArrive: true),
            // In the app alone: the list of a doctor on duty refreshes by itself, and to the patient a doctor has spoken.
            'vault.critical_alert.raised', 'vault.critical_alert.doctor_acted',
            // plan-WP-22: a report was taken back; the line about it stays in the record until they come.
            'vault.report_withdrawn', 'vault.report_withdrawn.doctor' => null,
            // In the app alone, as the answer to a report: a chat is never for an emergency.
            'chat.answered' => null,
            // plan-WP-22 decision 14: somebody may be at home for a visit that does not come, and a lab that does not look is woken.
            'order.ended' => new NoticeRule('order_ended', circle: Circle::Side, night: NoticeNight::GoesForTheMorning),
            'order.waiting' => new NoticeRule('partner_waiting', night: NoticeNight::Held),
            // The price of a pharmacy stands for some hours only.
            'order.priced' => new NoticeRule('order_priced', circle: Circle::Side, night: NoticeNight::Held),
            'order.accepted', 'order.report_added', 'order.came_in', 'order.stopped', 'order.paid' => null,
            default => null,
        };
    }

    /**
     * The keys whose SMS hangs on this name of `notifications.sms_by_notice`, for the count in the dialog.
     *
     * @return list<string>
     */
    public static function keysOf(string $switch): array
    {
        return self::SWITCHED[$switch] ?? [];
    }

    /**
     * Under which key our people see this message in the log. Whoever works there must not be able to tell a private note from a change
     * (plan-WP-17 decision 17), so these share one line there, as they share their words.
     */
    public static function shownAs(string $templateKey): string
    {
        return in_array($templateKey, self::ONE_FOR_OUR_PEOPLE, true) ? self::PRESCRIPTION_WORDS : $templateKey;
    }

    /** @return list<string> the keys behind a line of the log */
    public static function keysShownAs(string $templateKey): array
    {
        return match (true) {
            $templateKey === self::PRESCRIPTION_WORDS => [$templateKey, ...self::ONE_FOR_OUR_PEOPLE],
            in_array($templateKey, self::ONE_FOR_OUR_PEOPLE, true) => [],
            default => [$templateKey],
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

    /**
     * The values a text may name (plan-WP-15 decision 10). An SMS lies on a locked screen and a shared phone, a mail in somebody's
     * inbox: no name of a person or a doctor, no speciality, no paper, no words of a complaint. A sum of money only by mail, a pot or a
     * count only to staff. `m` and `hours` are how long something lasts.
     *
     * @return list<string>|null null: inside the app, behind the login, every value may stand
     */
    public static function valuesFor(NotifyChannel $channel, string $templateKey): ?array
    {
        $always = ['brand', 'date', 'time', 'minutes', 'm', 'hours', 'code', 'link'];

        return match ($channel) {
            NotifyChannel::InApp => null,
            NotifyChannel::Email => [...$always, 'sum', ...(str_starts_with($templateKey, 'staff.') ? ['pot', 'count', 'service'] : [])],
            // The alarm to our own phones says how many, nothing else (decision 34), or which service of ours has stopped (plan-WP-26, 26g).
            NotifyChannel::Sms, NotifyChannel::Push => [...$always, ...match ($templateKey) {
                'staff.danger_words' => ['count'],
                'staff.service_red', 'staff.service_well' => ['service'],
                default => [],
            }],
        };
    }

    /**
     * The only values a title or the subject of a mail may name, whatever valuesFor() allows for the text below it: the notice
     * centre shows the title alone to somebody who may no longer see the person or the consult (plan-WP-15 decision 16).
     *
     * @return list<string>
     */
    public static function valuesInTitle(): array
    {
        return ['brand'];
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
