<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Audit\Models\AuditLog;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\LazyCollection;

/**
 * What the append-only trail says about one kind of record and one action, for a nightly look that compares the rows with it (plan-WP-17
 * decision 23). It gives the subjects and the fields that stand open in the log, never an actor, a reason or an address.
 */
final class AuditSubjectReader
{
    private const int AT_ONCE = 500;

    public function __construct(private readonly SettingsService $settings) {}

    /** @return list<array<string, mixed>> what these rows wrote ("after"), the oldest first */
    public function written(string $subjectType, string $action): array
    {
        return array_values(AuditLog::query()->toBase()->where('subject_type', $subjectType)->where('action', $action)->orderBy('id')->pluck('after')
            ->map(static fn (mixed $after): array => (array) json_decode((string) $after, true, flags: JSON_THROW_ON_ERROR))->all());
    }

    /** @return array<string, mixed>|null what the newest of these rows wrote, null when there is none */
    public function lastWritten(string $subjectType, string $action): ?array
    {
        $after = AuditLog::query()->toBase()->where('subject_type', $subjectType)->where('action', $action)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(1)->value('after');

        return $after === null ? null : (array) json_decode((string) $after, true, flags: JSON_THROW_ON_ERROR);
    }

    /** The day on which a row of this day may go. What is kept outside as its proof lives as long. */
    public function keptUntil(CarbonImmutable $day): CarbonImmutable
    {
        return $day->addYears($this->settings->int('retention.audit_logs.years'));
    }

    /** @return LazyCollection<int, array{id: string, at: CarbonImmutable}> the subject and the moment of every such row since then, the oldest first */
    public function subjects(string $subjectType, string $action, ?DateTimeInterface $since = null): LazyCollection
    {
        $rows = AuditLog::query()->toBase()->where('subject_type', $subjectType)->where('action', $action);
        if ($since !== null) {
            $rows->where('occurred_at', '>=', AuditRowHash::time($since));
        }

        return $rows->select(['id', 'subject_id', 'occurred_at'])->orderBy('id')->lazy(self::AT_ONCE)
            ->map(static fn (object $row): array => ['id' => (string) $row->subject_id, 'at' => CarbonImmutable::parse((string) $row->occurred_at)]);
    }
}
