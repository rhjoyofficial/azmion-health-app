<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Core\Settings\SettingsService;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;

/**
 * Until when a share shall last (plan-WP-18 decision 39): one of the offered windows, or an end of the person's own. It becomes a
 * time only inside the Action, on the one moment of that Action, so the shortest window is never refused for the time the
 * request has taken.
 *
 * The page sends the end the person has read, reckoned by the clock of the phone. That clock may be a little wrong: an end just
 * over the longest time is cut to it, one just short of the shortest time is taken as it is.
 */
final readonly class ShareEnd
{
    private const string PRESETS = 'vault.share_window_presets';

    private const string LONGEST = 'vault.share_custom_max_hours';

    private const int SHORTEST_HOURS = 1;

    private const int CLOCK_AHEAD_SECONDS = 300;

    private const int CLOCK_BEHIND_SECONDS = 60;

    private function __construct(private ?int $hours, private ?CarbonImmutable $at) {}

    public static function inHours(int $hours): self
    {
        return new self($hours, null);
    }

    public static function at(CarbonImmutable $at): self
    {
        return new self(null, $at->utc());
    }

    /**
     * What the page offers.
     *
     * @return array{presetHours: list<int>, maxHours: int}
     */
    public static function offered(SettingsService $settings): array
    {
        return ['presetHours' => array_map(intval(...), $settings->list(self::PRESETS)), 'maxHours' => $settings->int(self::LONGEST)];
    }

    /**
     * Never later than the longest time the settings allow.
     *
     * @throws VaultProblem share_end_refused
     */
    public function from(CarbonImmutable $now, SettingsService $settings): CarbonImmutable
    {
        ['presetHours' => $presets, 'maxHours' => $longest] = self::offered($settings);
        $refused = fn (string $field): VaultProblem => new VaultProblem('share_end_refused', field: $field, values: ['hours' => $longest]);
        if ($this->at === null) {
            return in_array($this->hours, $presets, true) ? $now->addHours((int) $this->hours) : throw $refused('hours');
        }

        $last = $now->addHours($longest);
        if ($this->at->lessThanOrEqualTo($now->addHours(self::SHORTEST_HOURS)->subSeconds(self::CLOCK_BEHIND_SECONDS))
            || $this->at->greaterThan($last->addSeconds(self::CLOCK_AHEAD_SECONDS))) {
            throw $refused('ends_at');
        }

        return $this->at->lessThan($last) ? $this->at : $last;
    }
}
