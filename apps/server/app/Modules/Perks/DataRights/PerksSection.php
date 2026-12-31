<?php

declare(strict_types=1);

namespace App\Modules\Perks\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Perks\Support\InviteCodes;
use Illuminate\Support\Facades\DB;

/**
 * `perks.perks` (plan-WP-14): the tokens and the discount codes of a login. Day, number and sum, never what the consult was or whose rule
 * gave it. The rows stay for their years, a used code as long as the money it belongs to; no free word stands in them. An inviter reads how
 * many friends counted and never who.
 */
final class PerksSection implements PersonDataSection
{
    public const string KEY = 'perks.perks';

    /** Table => why its rows stay. */
    private const array KEPT = [
        'token_lots' => 'part of the money records, retention.finance.years, plan-WP-13 decision 48',
        'coupon_redemptions' => 'part of the money records, retention.finance.years, plan-WP-13 decision 48',
        'perk_credits' => 'what a paid consult earns, retention.perks.years, plan-WP-14 decision 6',
        'invite_redemptions' => 'why somebody was paid for an invite, retention.perks.years, plan-WP-14 decision 7',
    ];

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return [...array_keys(self::KEPT), 'invite_codes', 'loyalty_status'];
    }

    public function __construct(private readonly Clock $clock) {}

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $login = self::login($personId);
        if ($login !== null) {
            foreach (DB::table('token_lots')->where('user_id', $login)->orderBy('created_at')->orderBy('id')->get(['created_at', 'amount', 'remaining', 'expires_at']) as $lot) {
                $part->line('perk_tokens', SectionPart::day($lot->created_at), (string) $lot->amount, SectionPart::word('perk_tokens.left'), (string) $lot->remaining,
                    SectionPart::word('perk_tokens.until'), SectionPart::day($lot->expires_at));
            }
            foreach (DB::table('coupon_redemptions as r')->join('coupons as c', 'c.id', '=', 'r.coupon_id')->where('r.user_id', $login)->whereRaw("r.reversed_as IS DISTINCT FROM 'let_go'")
                ->orderBy('r.redeemed_at')->orderBy('r.id')->get(['r.redeemed_at', 'c.code', 'r.discount_taka', 'r.reversed_as']) as $use) {
                $part->line('perk_code', SectionPart::day($use->redeemed_at), (string) $use->code, '৳'.$use->discount_taka, $use->reversed_as === 'returned' ? SectionPart::word('perk_code.returned') : null);
            }
            foreach (DB::table('perk_credits')->where('user_id', $login)->orderBy('created_at')->orderBy('id')->get(['consult_ended_at', 'state', 'tokens']) as $credit) {
                $part->line('perk_credit', SectionPart::day($credit->consult_ended_at), SectionPart::word("perk_credit.{$credit->state}"), $credit->tokens === null ? null : (string) $credit->tokens);
            }
            $this->stepAndInvites($part, $login);
        }
        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $report = new ErasureReport;
        foreach ($ctx->userId === null ? [] : self::KEPT as $table => $why) {
            $report->kept($table, DB::table($table)->where($table === 'invite_redemptions' ? 'invitee_user_id' : 'user_id', $ctx->userId)->count(), $why);
        }
        if ($ctx->userId !== null) {
            $report->anonymised('invite_codes', InviteCodes::replace($ctx->userId), ['code']);
            $report->anonymised('loyalty_status', DB::table('loyalty_status')->where('user_id', $ctx->userId)
                ->update(['tier_id' => null, 'spend_taka_window' => 0, 'paid_consults_window' => 0, 'computed_at' => $this->clock->now()]), ['tier_id', 'spend_taka_window', 'paid_consults_window']);
        }

        return $report;
    }

    private function stepAndInvites(SectionPart $part, string $login): void
    {
        $step = DB::table('loyalty_status as s')->leftJoin('loyalty_tiers as t', 't.id', '=', 's.tier_id')->where('s.user_id', $login)->first(['s.computed_at', 's.spend_taka_window', 's.paid_consults_window', 't.name_en']);
        if ($step !== null) {
            $part->line('perk_step', SectionPart::day($step->computed_at), $step->name_en ?? SectionPart::word('perk_step.none'), '৳'.$step->spend_taka_window,
                SectionPart::word('perk_step.consults'), (string) $step->paid_consults_window);
        }
        $code = DB::table('invite_codes')->where('user_id', $login)->first(['id', 'code']);
        if ($code !== null) {
            $part->line('perk_invite_code', (string) $code->code, SectionPart::word('perk_invite_code.friends'),
                (string) DB::table('invite_redemptions')->where('invite_code_id', $code->id)->whereNotNull('qualified_at')->count());
        }
        $invited = DB::table('invite_redemptions')->where('invitee_user_id', $login)->value('created_at');
        if ($invited !== null) {
            $part->line('perk_invited', SectionPart::day($invited));
        }
    }

    private static function login(string $personId): ?string
    {
        $login = DB::table('persons')->where('id', $personId)->value('user_id');

        return is_string($login) ? $login : null;
    }
}
