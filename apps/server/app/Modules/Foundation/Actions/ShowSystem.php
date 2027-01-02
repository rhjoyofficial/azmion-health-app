<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Foundation\Backups\BackupBook;
use App\Modules\Foundation\Backups\BackupsCheck;
use App\Modules\Foundation\Jobs\WatchTheWatchJob;
use App\Modules\Foundation\Models\BackupRun;
use App\Modules\Foundation\Models\ServiceAlarm;
use App\Modules\Foundation\Models\ServiceCheck;
use App\Modules\Foundation\Watch\Probes;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * AD-59 (FR-FND-07): how our services are, what was red before and who was told. Read from the book of the watch alone; the page itself
 * asks no service, because a dead one would hold it up.
 */
final readonly class ShowSystem
{
    public const string KEY = 'foundation.service_status.read';

    private const int BELIEVED_MINUTES = 3;

    /** WatchBackupsJob looks every ten minutes. */
    private const int BACKUPS_BELIEVED_MINUTES = 25;

    /** Which copies make a part of the backups good. */
    private const array KINDS = [
        BackupsCheck::DATABASE => [BackupBook::FULL, BackupBook::DIFFERENCE],
        BackupsCheck::FILES => [BackupBook::FILES],
        BackupsCheck::RESTORE => [BackupBook::DRILL],
    ];

    public function __construct(private Probes $probes, private SettingsService $settings, private AccountDisplayName $names, private Clock $clock) {}

    /** @return array<string, mixed> SystemPage */
    public function handle(Request $request): array
    {
        $now = $this->clock->now();
        $watchedAt = ServiceCheck::query()->where('service', Probes::DATABASE)->orderByDesc('checked_at')->first()?->checked_at;
        /** @var User $reader */
        $reader = $request->user();
        $open = ServiceAlarm::query()->whereNull('ended_at')->orderByDesc('started_at')->get();
        $rows = ListQuery::from($request)->defaultSort('-started_at')->cursor(ServiceAlarm::query()->whereNotNull('ended_at'));
        $told = $this->told([...$open->modelKeys(), ...array_map(fn (ServiceAlarm $alarm): string => $alarm->id, $rows->data)]);
        $may = SeeServiceAlarm::may($reader);

        return [
            'services' => $this->services($open, $now),
            'backups' => $reader->can(ShowDeletions::KEY) ? $this->backups($now) : null,
            'isWatching' => $watchedAt !== null && $watchedAt->greaterThanOrEqualTo($now->subMinutes(self::BELIEVED_MINUTES)),
            'watchedAt' => self::time($watchedAt),
            'repeatMinutes' => $this->settings->int('monitoring.repeat_minutes'),
            'open' => array_values($open->map(fn (ServiceAlarm $alarm): array => $this->alarm($alarm, $told, $may))->all()),
            'rows' => $rows->through(fn (ServiceAlarm $alarm): array => $this->alarm($alarm, $told, false))->toArray(),
        ];
    }

    /**
     * @param  Collection<int, ServiceAlarm>  $open
     * @return list<array<string, mixed>> ServiceLine, the red ones first
     */
    private function services(Collection $open, CarbonImmutable $now): array
    {
        $alarms = $open->keyBy('service');
        $last = $this->last([...$this->probes->names(), WatchTheWatchJob::WATCH], $now->subMinutes(self::BELIEVED_MINUTES));
        $lines = [];
        foreach ([...$this->probes->names(), WatchTheWatchJob::WATCH] as $service) {
            $look = $last[$service] ?? null;
            $alarm = $alarms->get($service);
            $state = match (true) {
                $alarm !== null => 'red',
                $look === null => 'unknown',
                default => $look->ok ? 'well' : 'once',
            };
            $lines[] = ['service' => $service, 'state' => $state, 'since' => self::time($alarm?->started_at), 'detail' => $state === 'well' ? null : $look->detail ?? $alarm?->detail];
        }
        $order = array_flip(['red', 'once', 'unknown', 'well']);
        usort($lines, fn (array $one, array $other): int => $order[$one['state']] <=> $order[$other['state']]);

        return $lines;
    }

    /** @return list<array<string, mixed>> BackupLine */
    private function backups(CarbonImmutable $now): array
    {
        $last = $this->last(BackupsCheck::ALL, $now->subMinutes(self::BACKUPS_BELIEVED_MINUTES));

        return array_map(function (string $part) use ($last): array {
            $look = $last[$part] ?? null;
            $good = isset(self::KINDS[$part])
                ? BackupRun::query()->whereIn('kind', self::KINDS[$part])->where('status', 'ok')->max('started_at')
                : DB::table('deletion_shipments')->max('until');

            return [
                'part' => $part,
                'state' => $look === null ? 'unknown' : ($look->ok ? 'well' : 'red'),
                'since' => $look?->ok === false ? self::time(ServiceCheck::redSince($part)) : null,
                'lastGoodAt' => is_string($good) ? self::time(CarbonImmutable::parse($good)) : null,
            ];
        }, BackupsCheck::ALL);
    }

    /**
     * The newest look at each of them, none older than $since.
     *
     * @param  list<string>  $services
     * @return array<string, ServiceCheck>
     */
    private function last(array $services, CarbonImmutable $since): array
    {
        return ServiceCheck::query()->selectRaw('DISTINCT ON (service) *')->whereIn('service', $services)->where('checked_at', '>=', $since)
            ->orderBy('service')->orderByDesc('checked_at')->get()->keyBy('service')->all();
    }

    /**
     * @param  Collection<string, list<array<string, mixed>>>  $told
     * @return array<string, mixed> AlarmRow
     */
    private function alarm(ServiceAlarm $alarm, Collection $told, bool $maySee): array
    {
        $by = $alarm->seenBy;

        return [
            'id' => $alarm->id,
            'service' => $alarm->service,
            'detail' => $alarm->detail,
            'startedAt' => self::time($alarm->started_at),
            'endedAt' => self::time($alarm->ended_at),
            'toldAt' => self::time($alarm->told_at),
            'told' => $told->get($alarm->id, []),
            'seenAt' => self::time($alarm->seen_at),
            'seenBy' => $by === null ? null : $this->names->for($by),
            'seenUrl' => $maySee && $alarm->seen_at === null ? "/admin/system/alarms/{$alarm->id}/seen" : null,
        ];
    }

    /**
     * Who was told that it is red: one line for each person and way, and whether the last one went.
     *
     * @param  list<string>  $alarms
     * @return Collection<string, list<array<string, mixed>>> ToldPerson by the id of the alarm
     */
    private function told(array $alarms): Collection
    {
        $notices = DB::table('service_alarm_notices')->whereIn('service_alarm_id', $alarms)->where('what', 'red')->orderBy('told_at')->get();
        $names = User::query()->whereKey($notices->pluck('user_id')->filter()->unique()->all())->get()->mapWithKeys(fn (User $user): array => [$user->id => $this->names->for($user)]);

        return $notices->groupBy('service_alarm_id')->map(fn (Collection $ofOne): array => array_values($ofOne
            ->groupBy(fn (object $one): string => "{$one->way}:{$one->user_id}:{$one->phone_mask}")
            ->map(fn (Collection $same): array => [
                'who' => $same->last()->phone_mask ?? $names->get($same->last()->user_id),
                'way' => $same->last()->way,
                'hasGone' => in_array($same->last()->outcome, ['sent', 'delivered', 'logged'], true),
                'times' => $same->count(),
            ])->all()));
    }

    private static function time(?CarbonImmutable $at): ?string
    {
        return $at === null ? null : DhakaTime::toDhaka($at)->toIso8601String();
    }
}
