<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Models\PerkTier;
use App\Modules\Perks\Models\TokenLot;

/**
 * The facts of the own tokens, steps and invites. No countdown, no "two more consults to the next step" and no names of friends: nobody is
 * pressed to buy care, and nobody learns who saw a doctor (plan-WP-14 decisions 7 and 11).
 */
final readonly class TokenPages
{
    /** Days on which parts of the tokens end, on one page. */
    private const int PARTS = 50;

    public function __construct(private TokenPurse $purse, private Steps $steps, private SettingsService $settings) {}

    /** @return array{tokens: int, worth_taka: int, tokens_per_taka: int, parts: list<array{tokens: int, last_day: string}>, waiting: bool} */
    public function tokens(string $userId): array
    {
        $parts = $this->purse->parts($userId);
        $free = array_sum(array_column($parts, 'tokens'));
        $perTaka = $this->settings->int('tokens.per_taka');

        return ['tokens' => $free, 'worth_taka' => intdiv($free, $perTaka), 'tokens_per_taka' => $perTaka,
            'parts' => array_map(static fn (array $part): array => ['tokens' => $part['tokens'], 'last_day' => DhakaTime::date($part['until'])], array_slice($parts, 0, self::PARTS)),
            // Tokens of a consult come after some days. Only yes or no: a complaint of the patient must not be read out of it.
            'waiting' => PerkCredit::query()->where('user_id', $userId)->where('state', 'waiting')->exists()];
    }

    /** @return array{loyalty: array<string, mixed>|null, shop: array<string, mixed>|null} */
    public function steps(string $userId): array
    {
        return ['loyalty' => self::step($this->steps->loyalty($userId)), 'shop' => self::step($this->steps->shop($userId))];
    }

    /** @return array{code: string, friends_counted: int, tokens: int} */
    public function invites(string $userId): array
    {
        if (! $this->settings->bool('invite.enabled')) {
            throw new PaymentProblem('invites_paused', 409, 'invite_code');
        }
        $code = InviteCodes::of($userId);
        $friends = InviteRedemption::query()->where('invite_code_id', $code->id)->whereNotNull('qualified_at')->count();
        // By the entry: the own reward for being invited stands in the same table.
        $tokens = (int) TokenLot::query()->where('user_id', $userId)->where('source', 'invite')
            ->whereIn('earned_entry_id', InviteRedemption::query()->select('reward_entry_id')->where('invite_code_id', $code->id)->whereNotNull('reward_entry_id'))->sum('amount');

        return ['code' => $code->code, 'friends_counted' => $friends, 'tokens' => $tokens];
    }

    /** @return array<string, mixed>|null */
    private static function step(LoyaltyTier|PerkTier|null $step): ?array
    {
        return $step === null ? null : ['name_en' => $step->name_en, 'name_bn' => $step->name_bn, 'percent_bp' => $step->discount_bp, 'most_taka' => $step->max_discount_taka,
            'last_day' => $step instanceof LoyaltyTier && $step->valid_to !== null ? DhakaTime::date($step->valid_to) : null];
    }
}
