<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\DataRights\PersonDataRegistry;
use App\Core\Time\DateFormat;
use App\Core\Ui\Words;

/**
 * What staff read for a word of `stopped_by` or of an ErasureBlocker (plan-WP-08 decision 51, "Stopped"): a sentence. The
 * word itself never leaves the server, and one without a sentence of its own only says that a part of the system still
 * needs the data: a word of another module may tell something about a person's health. A consult and an order are named with their day and
 * no more (TellsItsDay), so that the office can say what has to be cancelled first.
 */
final class StopReasons
{
    private const array KNOWN = [
        'legal_hold', 'last_adult', 'consent_given', 'dependant_restorable', 'export_open', 'account_locked', 'number_move_open',
        'no_manager', 'requester_not_entitled', 'sms_unavailable', 'failed', 'open_critical_alert', 'family_without_holder', 'notice_failed', 'notice_failed_restore',
        // Of the money: how to get to zero. They say nothing about anybody's health.
        'wallet_balance', 'open_due', 'money_under_way',
        ...self::WITH_DAY,
    ];

    private const array WITH_DAY = ['live_booking', 'live_order'];

    /** @param  string|null  $personId  whom it stops: then the sentence names the day, where there is one */
    public static function sentence(string $word, ?string $personId = null): string
    {
        $day = $personId === null || ! in_array($word, self::WITH_DAY, true) ? null : app(PersonDataRegistry::class)->dayOfBlocker($word, $personId);
        if ($day !== null) {
            return Words::get("accounts_deletion.stop.{$word}_on", ['date' => DateFormat::date($day)]);
        }

        return Words::get('accounts_deletion.stop.'.(in_array($word, self::KNOWN, true) ? $word : 'other'));
    }

    /**
     * @param  list<string>  $words
     * @return list<string> one sentence each, no sentence twice
     */
    public static function sentences(array $words, ?string $personId = null): array
    {
        return array_values(array_unique(array_map(static fn (string $word): string => self::sentence($word, $personId), $words)));
    }
}
