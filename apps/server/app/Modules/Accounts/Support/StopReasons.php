<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Ui\Words;

/**
 * What staff read for a word of `stopped_by` or of an ErasureBlocker (plan-WP-08 decision 51, "Stopped"): a sentence. The
 * word itself never leaves the server, and one without a sentence of its own only says that a part of the system still
 * needs the data: a word of another module may tell something about a person's health.
 */
final class StopReasons
{
    private const array KNOWN = [
        'legal_hold', 'last_adult', 'consent_given', 'dependant_restorable', 'export_open', 'account_locked', 'number_move_open',
        'no_manager', 'requester_not_entitled', 'sms_unavailable', 'failed', 'open_critical_alert', 'family_without_holder', 'notice_failed', 'notice_failed_restore',
        // Of the money: how to get to zero. They say nothing about anybody's health.
        'wallet_balance', 'open_due', 'money_under_way',
    ];

    /** One sentence for all three: what to end, which the office sees in its own lists, and not which of them it is. */
    private const array LIVE = ['live_booking', 'live_order', 'open_call'];

    public static function sentence(string $word): string
    {
        return Words::get('accounts_deletion.stop.'.match (true) {
            in_array($word, self::KNOWN, true) => $word,
            in_array($word, self::LIVE, true) => 'something_live',
            default => 'other',
        });
    }

    /**
     * @param  list<string>  $words
     * @return list<string> one sentence each, no sentence twice
     */
    public static function sentences(array $words): array
    {
        return array_values(array_unique(array_map(self::sentence(...), $words)));
    }
}
