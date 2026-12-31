<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\TokenHold;
use App\Modules\Perks\Models\TokenLot;
use App\Modules\Perks\Support\TokenPurse;

/** All tokens in sums, and the invites in numbers (WP-14c). Never a name, a login or one single movement: who earned by whom is nobody's business. */
final readonly class ShowPerkNumbers
{
    /** The days of "where the tokens came from". */
    private const int DAYS = 30;

    public function __construct(private TokenPurse $purse, private SettingsService $settings, private Clock $clock) {}

    /** @return array<string, mixed> PerkNumbersPage */
    public function handle(): array
    {
        $book = $this->purse->book();
        $perTaka = $this->settings->int('tokens.per_taka');
        $window = $this->settings->int('invite.reward_window_days');
        $now = $this->clock->now();
        $invites = InviteRedemption::query()->toBase()->where('created_at', '>=', $now->subDays($window))
            ->selectRaw('count(*) AS friends, count(qualified_at) AS counted, count(passed_over_at) AS passed_over, count(DISTINCT invite_code_id) AS inviters')->first();
        $sources = TokenLot::query()->toBase()->where('created_at', '>=', $now->subDays(self::DAYS))->groupBy('source')
            ->selectRaw('source, sum(amount) AS tokens')->orderByRaw('sum(amount) DESC, source')->get();

        return [
            'tokens' => ['open' => $book['open'], 'worthTaka' => intdiv($book['open'], $perTaka), 'putAside' => (int) TokenHold::query()->whereNull('closed_at')->sum('tokens'),
                'given' => $book['given'], 'spent' => $book['spent'], 'ended' => $book['ended'], 'perTaka' => $perTaka,
                'perTakaPaid' => $this->settings->int('tokens.default_earn_per_taka'), 'mostBp' => $this->settings->int('tokens.max_earn_bp')],
            'days' => self::DAYS,
            'sources' => array_values($sources->map(static fn (object $row): array => ['source' => (string) $row->source, 'tokens' => (int) $row->tokens])->all()),
            'inviteDays' => $window,
            'invites' => ['isOpen' => $this->settings->bool('invite.enabled'), 'friends' => (int) $invites?->friends, 'counted' => (int) $invites?->counted,
                'passedOver' => (int) $invites?->passed_over, 'inviters' => (int) $invites?->inviters],
        ];
    }
}
