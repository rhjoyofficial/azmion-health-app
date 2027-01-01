<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use Carbon\CarbonImmutable;

/** An incident further on its way (plan-WP-24 decision 16), written as the database wants it: each step with its line. */
final class IncidentFixtures
{
    public const string CAUSE = 'Two papers lay on one desk.';

    public const string DONE = 'Each paper has a tray of its own now.';

    /** @param  array<string, mixed>  $values */
    public static function reported(array $values = []): Incident
    {
        $incident = Incident::factory()->create($values);
        self::line($incident, null, $incident->reported_by);

        return $incident;
    }

    /** @param  array<string, mixed>  $values */
    public static function taken(User $by, array $values = []): Incident
    {
        return self::step(self::reported($values), 'investigating', $by, ['investigator_id' => $by->id]);
    }

    /** @param  array<string, mixed>  $values */
    public static function acted(User $by, array $values = []): Incident
    {
        return self::step(self::taken($by, $values), 'action_taken', $by, ['root_cause_enc' => self::CAUSE, 'actions_enc' => self::DONE]);
    }

    /** @param  array<string, mixed>  $values */
    public static function closed(User $by, array $values = [], ?CarbonImmutable $at = null): Incident
    {
        return self::step(self::acted($by, $values), 'closed', $by, ['closed_at' => $at ?? CarbonImmutable::now()]);
    }

    /** @param  array<string, mixed>  $change */
    public static function step(Incident $incident, string $to, User $by, array $change = []): Incident
    {
        $from = $incident->status;
        $incident->update(['status' => $to, ...$change]);
        self::line($incident, $from, $by->id);

        return $incident;
    }

    private static function line(Incident $incident, ?string $from, string $by): void
    {
        IncidentEvent::query()->create(['incident_id' => $incident->id, 'from_status' => $from, 'to_status' => $incident->status, 'by_user_id' => $by, 'at' => CarbonImmutable::now()]);
    }
}
