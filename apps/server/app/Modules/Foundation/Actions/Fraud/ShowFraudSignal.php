<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions\Fraud;

use App\Core\Audit\AuditLogger;
use App\Core\People\Contracts\Households;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Models\User;
use App\Modules\Foundation\Fraud\FraudAccess;
use App\Modules\Foundation\Models\FraudSignal;

/** One line of the list of misuse with the people behind it (AD-24). Each look is written down, because names are shown here. */
final readonly class ShowFraudSignal
{
    /** Names on the page; of more there is the number. */
    private const int NAMES = 50;

    /** The counts of `details` that are shown, each with its words. */
    private const array FACTS = ['accounts', 'late_cancels', 'by_hand', 'coupons', 'invites'];

    public function __construct(private FraudAccess $access, private Households $households, private AuditActorLabels $names, private SettingsService $settings, private AuditLogger $audit) {}

    /** @return array<string, mixed> FraudSignalPage without `noteMin` */
    public function handle(User $staff, string $id): array
    {
        $line = $this->access->find($staff, $id);
        $logins = $this->access->logins($line);
        $isOwnSide = $this->access->isOwnSide($staff, $line, $logins);
        $isNobodyFound = $this->access->isNobodyFound($line, $logins);
        $mayDecide = $isNobodyFound ? $this->access->isAdmin($staff) : $this->access->mayDecide($staff);
        $this->audit->audit('fraud_signal.opened', $line);

        return [
            'line' => $this->line($line),
            'people' => $isOwnSide ? [] : $this->people(array_slice($logins, 0, self::NAMES)),
            'morePeople' => $isOwnSide ? 0 : max(0, count($logins) - self::NAMES),
            'isOwnSide' => $isOwnSide,
            'isNobodyFound' => $isNobodyFound,
            'decision' => $line->status === 'open' ? null : $this->decision($line),
            'decideUrl' => $line->status === 'open' && ! $isOwnSide && $mayDecide ? "/admin/fraud/{$line->id}/decide" : null,
            'quietDays' => $this->settings->int('fraud.quiet_days'),
        ];
    }

    /** @return array<string, mixed> FraudLine */
    private function line(FraudSignal $line): array
    {
        $facts = [];
        foreach (self::FACTS as $key) {
            if (is_int($line->details[$key] ?? null) && $line->details[$key] > 0) {
                $facts[] = ['key' => $key, 'value' => $line->details[$key]];
            }
        }
        $network = $line->details['network'] ?? null;

        return [...ListFraudSignals::row($line), 'isAboutDevice' => $line->subject_type === 'device', 'network' => is_string($network) ? $network : null, 'facts' => $facts];
    }

    /**
     * @param  list<string>  $logins
     * @return list<array{name: string, household: int}>
     */
    private function people(array $logins): array
    {
        $homes = $this->households->of($logins);
        $numbers = array_flip(array_values(array_unique($homes)));
        $labels = $this->labels($logins);
        $people = [];
        foreach ($logins as $place => $login) {
            $people[] = ['name' => $labels[$place], 'household' => $numbers[$homes[$login]] + 1];
        }
        usort($people, static fn (array $a, array $b): int => $a['household'] <=> $b['household']);

        return $people;
    }

    /** @return array<string, mixed> FraudDecision */
    private function decision(FraudSignal $line): array
    {
        return [
            'byName' => $line->reviewed_by === null ? null : $this->labels([$line->reviewed_by])[0],
            'at' => $line->reviewed_at === null ? null : DhakaTime::toDhaka($line->reviewed_at)->toIso8601String(),
            'note' => $line->decided_note,
            'quietUntil' => $line->quiet_until === null ? null : DhakaTime::toDhaka($line->quiet_until)->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $logins
     * @return list<string>
     */
    private function labels(array $logins): array
    {
        $labels = array_values($this->names->labels(array_map(static fn (string $login): array => ['user_id' => $login, 'role' => null], $logins)));

        return array_map(static fn (string $login, ?string $label): string => $label ?? substr($login, -8), $logins, $labels);
    }
}
