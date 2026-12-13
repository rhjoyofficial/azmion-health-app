<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Ids\SystemActor;
use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Every business value is a setting (spec/08). Read typed values with fallback doctor > speciality > area > role >
 * global > the definition's default; change them with set(), which validates, keeps the history and audits.
 *
 *   $settings->int('files.url_minutes');
 *   $settings->int('consult.default_minutes', SettingScope::lookup(doctor: $d, speciality: $s));
 *   $settings->set('uploads.target_kb', 2048, SettingScope::global(), 'Bigger scans');
 *
 * The value in force is read from `setting_changes` (the newest change whose effective_from has come), so a change
 * may be saved today for a later date and is served from that moment on, with no job. `settings` keeps the latest
 * written value and its version per scope.
 *
 * set() enforces who may change a value (plan-WP-07 decision 31, R23): the signed-in user needs the definition's
 * `edit_permission` (Laravel Gate) and, for a definition marked `needs_step_up`, a fresh step-up (StepUpGate).
 * Seeders, sample:seed and jobs change values as the system actor through asSystem(), which works only in a console
 * process and never while an HTTP request is being served (MarkHttpRequest).
 */
final class SettingsService
{
    /** Container tag of the CrossSettingCheck classes. */
    public const string CROSS_CHECKS = 'core.settings.cross_checks';

    /** One lock for every settings write (and rule set publish): rare admin actions, and no write skew between checks. */
    public const string WRITE_LOCK = 'core.settings.write';

    private readonly VersionedCache $cache;

    /** Set on the copy asSystem() returns: writes as the system actor, without the permission and step-up checks. */
    private bool $asSystem = false;

    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly Container $app,
        CacheFactory $cache,
    ) {
        $seconds = config('core.settings.cache_seconds', 300);
        $this->cache = new VersionedCache($cache, 'core:settings', is_int($seconds) ? $seconds : 300);
    }

    /** The value in force now, as stored (bool, int, string, list or array). */
    public function get(string $key, ?SettingScope $scope = null): mixed
    {
        return $this->read($key, $scope ?? SettingScope::global(), $this->clock->now(), cached: true)['value'];
    }

    /**
     * The value in force at a moment, straight from the database. Use it for decisions taken inside a transaction
     * (cross-setting checks, sample-mode guards), where only committed truth may count.
     */
    public function fresh(string $key, ?SettingScope $scope = null, ?CarbonImmutable $at = null): mixed
    {
        return $this->read($key, $scope ?? SettingScope::global(), $at ?? $this->clock->now(), cached: false)['value'];
    }

    public function bool(string $key, ?SettingScope $scope = null): bool
    {
        $value = $this->typed($key, $scope, 'bool', SettingType::Bool);

        return is_bool($value) ? $value : throw new LogicException("{$key}: stored value is not a bool");
    }

    /** int, money_taka, bp and duration settings. */
    public function int(string $key, ?SettingScope $scope = null): int
    {
        $value = $this->typed($key, $scope, 'int', SettingType::Int, SettingType::MoneyTaka, SettingType::Bp, SettingType::Duration);

        return is_int($value) ? $value : throw new LogicException("{$key}: stored value is not a whole number");
    }

    /** text and file settings. */
    public function string(string $key, ?SettingScope $scope = null): string
    {
        $value = $this->typed($key, $scope, 'string', SettingType::Text, SettingType::File);

        return is_string($value) ? $value : throw new LogicException("{$key}: stored value is not text");
    }

    /** file settings: a file id, or null where the definition is nullable (null = the bundled default, e.g. brand.logo_file). */
    public function file(string $key, ?SettingScope $scope = null): ?string
    {
        $value = $this->typed($key, $scope, 'file', SettingType::File);

        return $value === null || is_string($value) ? $value : throw new LogicException("{$key}: stored value is not a file id");
    }

    public function enum(string $key, ?SettingScope $scope = null): string
    {
        $value = $this->typed($key, $scope, 'enum', SettingType::Enum);

        return is_string($value) ? $value : throw new LogicException("{$key}: stored value is not text");
    }

    /**
     * text_list and int_list settings.
     *
     * @return list<string|int>
     */
    public function list(string $key, ?SettingScope $scope = null): array
    {
        $value = $this->typed($key, $scope, 'list', SettingType::TextList, SettingType::IntList);

        return is_array($value) && array_is_list($value) ? $value : throw new LogicException("{$key}: stored value is not a list");
    }

    /** @return array<array-key, mixed> */
    public function json(string $key, ?SettingScope $scope = null): array
    {
        $value = $this->typed($key, $scope, 'json', SettingType::Json);

        return is_array($value) ? $value : throw new LogicException("{$key}: stored value is not json");
    }

    /**
     * The same service, writing as the system actor (`SystemActor::ID`): for seeders, `sample:seed` and jobs only.
     * The copy refuses every write outside a console process, and inside one while an HTTP request is being served
     * (the request carries the MarkHttpRequest mark), so no route can ever take this way round the checks.
     */
    public function asSystem(): self
    {
        $copy = clone $this;
        $copy->asSystem = true;

        return $copy;
    }

    /**
     * Change a setting, as the signed-in user (or the system actor, see asSystem()), in one transaction: settings
     * (version + 1), a setting_changes row and an audit_logs row; SettingChanged is dispatched after the commit.
     * The user needs the definition's edit permission and, where the definition says so, a fresh step-up.
     * $effectiveFrom = null means now; a later moment schedules the value; an earlier one is refused.
     *
     * @throws InvalidSettingValue
     * @throws UnknownSetting
     * @throws AuthorizationException the user lacks the definition's edit_permission
     * @throws StepUpRequired the definition needs a step-up and the user has none fresh
     */
    public function set(string $key, mixed $value, SettingScope $scope, string $reason, ?CarbonImmutable $effectiveFrom = null): void
    {
        $now = $this->clock->now();
        $effectiveFrom = ($effectiveFrom ?? $now)->utc();
        [$scopeType, $scopeId] = $scope->target();
        $definition = $this->definition($key);
        $actorId = $this->authorisedActor($definition);
        if (trim($reason) === '') {
            throw InvalidSettingValue::because($key, 'needs a reason for the change');
        }
        if ($effectiveFrom->lessThan($now)) {
            throw InvalidSettingValue::because($key, 'cannot take effect in the past');
        }
        if (! in_array($scopeType->value, $definition->scopeTypes(), true)) {
            throw InvalidSettingValue::because($key, "cannot be set per {$scopeType->value}");
        }
        $problem = $definition->type->problem($value, $definition->min_value, $definition->max_value, $definition->allowed);
        if ($problem !== null) {
            throw InvalidSettingValue::because($key, $problem);
        }

        DB::transaction(function () use ($key, $value, $scope, $scopeType, $scopeId, $reason, $effectiveFrom, $now, $actorId): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [self::WRITE_LOCK]);

            $this->runCrossChecks($key, $value, $scope, $effectiveFrom);

            $row = Setting::query()
                ->where('key', $key)
                ->where('scope_type', $scopeType->value)
                ->where('scope_id', $scopeId)
                ->lockForUpdate()
                ->first() ?? new Setting(['key' => $key, 'scope_type' => $scopeType->value, 'scope_id' => $scopeId, 'version' => 0]);

            $oldValue = $row->exists ? $row->value : null;
            $row->fill(['value' => $value, 'version' => $row->version + 1, 'updated_by' => $actorId])->save();

            SettingChange::query()->create([
                'key' => $key,
                'scope_type' => $scopeType->value,
                'scope_id' => $scopeId,
                'old_value' => $oldValue,
                'new_value' => $value,
                'version' => $row->version,
                'changed_by' => $actorId,
                'reason' => $reason,
                'effective_from' => $effectiveFrom,
                'changed_at' => $now,
            ]);

            $this->audit->audit(
                'setting.changed',
                $row,
                ['value' => $oldValue],
                ['value' => $value, 'effective_from' => $effectiveFrom->toIso8601ZuluString('microsecond')],
                $reason,
            );

            $this->cache->changing($key);

            // ShouldDispatchAfterCommit: listeners run only once this change is committed.
            SettingChanged::dispatch($key, $effectiveFrom, $scopeType->value, $scopeId);
        });
    }

    /**
     * Who writes this change (decision 31): the system actor on an asSystem() copy in a console process with no HTTP
     * request in flight; otherwise the signed-in user, who must hold the edit permission and, for a step-up
     * definition, a fresh step-up. The permission is checked first, so a user who may not edit is never asked to
     * confirm it is them.
     */
    private function authorisedActor(SettingDefinition $definition): string
    {
        if ($this->asSystem) {
            $request = $this->app->bound('request') ? $this->app->make('request') : null;
            if (! $this->app->runningInConsole() || ($request instanceof Request && MarkHttpRequest::isMarked($request))) {
                throw new LogicException('Settings are changed as the system actor only from the console (seeders, sample:seed, jobs), never during an HTTP request.');
            }

            return SystemActor::ID;
        }

        $actor = Auth::user();
        if (! $actor instanceof User) {
            throw new LogicException('A setting is changed by a signed-in user only.');
        }
        if (! Gate::forUser($actor)->allows($definition->edit_permission)) {
            throw new AuthorizationException("{$definition->key} needs the permission {$definition->edit_permission}.");
        }
        if ($definition->needs_step_up && ! $this->app->make(StepUpGate::class)->isFresh()) {
            throw StepUpRequired::forSetting($definition->key);
        }

        return $actor->id;
    }

    /**
     * Every value $key can take from $from on, at every scope (plan-WP-05 R11), straight from the database: on each
     * level that holds a value (global, and each doctor, speciality, area or role override), the one in force at $from
     * and every one scheduled after it; global falls back to the definition's default. A cross-setting check tests the
     * new value against each of these, so a doctor override or a value scheduled for next month cannot break a rule
     * that today's global values keep. Read inside the write transaction (after WRITE_LOCK): committed values only.
     *
     * @return list<array{scope: string, from: CarbonImmutable, value: mixed}> scope is "global" or "<level> <id>"
     */
    public function valuesFrom(string $key, CarbonImmutable $from): array
    {
        $definition = $this->definition($key);
        $fromUs = (int) $from->format('Uu');

        $rows = DB::table('setting_changes')
            ->where('key', $key)
            ->orderBy('scope_type')
            ->orderBy('scope_id')
            ->orderByDesc('effective_from')
            ->orderByDesc('version')
            ->get(['scope_type', 'scope_id', 'new_value', 'effective_from',
                DB::raw('(extract(epoch from effective_from) * 1000000)::bigint AS from_us')]);

        $values = [];
        $inForce = [];
        foreach ($rows as $row) {
            $scope = $row->scope_id === null ? (string) $row->scope_type : $row->scope_type.' '.$row->scope_id;
            $value = json_decode((string) $row->new_value, true);
            if ((int) $row->from_us > $fromUs) {
                $values[] = ['scope' => $scope, 'from' => CarbonImmutable::parse((string) $row->effective_from)->utc(), 'value' => $value];
            } elseif (! isset($inForce[$scope])) {
                // Newest first per level, so the first change already in force is that level's value at $from.
                $inForce[$scope] = ['scope' => $scope, 'from' => $from, 'value' => $value];
            }
        }
        $global = ScopeType::Global->value;
        $inForce[$global] ??= ['scope' => $global, 'from' => $from, 'value' => $definition->default_value];

        return [...array_values($inForce), ...$values];
    }

    /**
     * Drop cached values of these keys (after their definitions were reseeded).
     *
     * @param  list<string>  $keys
     */
    public function forget(array $keys): void
    {
        foreach ($keys as $key) {
            $this->cache->changing($key);
        }
    }

    private function typed(string $key, ?SettingScope $scope, string $asked, SettingType ...$types): mixed
    {
        $read = $this->read($key, $scope ?? SettingScope::global(), $this->clock->now(), cached: true);
        $type = SettingType::from($read['type']);

        if (! in_array($type, $types, true)) {
            throw WrongSettingType::for($key, $type, $asked);
        }

        return $read['value'];
    }

    /** @return array{type: string, value: mixed} */
    private function read(string $key, SettingScope $scope, CarbonImmutable $at, bool $cached): array
    {
        $load = fn (): array => $this->load($key, $scope);
        $snapshot = $cached ? $this->cache->remember($key, $scope->key(), $load) : $load();

        return ['type' => $snapshot['type'], 'value' => $this->inForce($snapshot, $at)];
    }

    /**
     * Everything needed to answer for this key and scope chain, as plain arrays (cache-safe): the type, the default
     * and every change on the chain's levels, newest first.
     *
     * @return array{type: string, default: mixed, changes: list<array{level: int, from_us: int, value: mixed}>}
     */
    private function load(string $key, SettingScope $scope): array
    {
        $definition = $this->definition($key);
        $chain = $scope->chain();

        $query = DB::table('setting_changes')
            ->where('key', $key)
            ->where(function ($levels) use ($chain): void {
                foreach ($chain as [$type, $id]) {
                    $levels->orWhere(fn ($level) => $level->where('scope_type', $type->value)->where('scope_id', $id));
                }
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('version')
            ->get(['scope_type', 'scope_id', 'new_value', DB::raw('(extract(epoch from effective_from) * 1000000)::bigint AS from_us')]);

        $changes = [];
        foreach ($query as $row) {
            $level = $this->levelOf($chain, (string) $row->scope_type, $row->scope_id === null ? null : (string) $row->scope_id);
            $changes[] = ['level' => $level, 'from_us' => (int) $row->from_us, 'value' => json_decode((string) $row->new_value, true)];
        }

        return ['type' => $definition->type->value, 'default' => $definition->default_value, 'changes' => $changes];
    }

    /**
     * The newest change in force at $at on the most specific level that has one, else the default.
     *
     * @param  array{type: string, default: mixed, changes: list<array{level: int, from_us: int, value: mixed}>}  $snapshot
     */
    private function inForce(array $snapshot, CarbonImmutable $at): mixed
    {
        $atUs = (int) $at->format('Uu');
        $best = null;

        // Changes come newest first, so the first one in force on a level is that level's value.
        foreach ($snapshot['changes'] as $change) {
            if ($change['from_us'] <= $atUs && ($best === null || $change['level'] < $best['level'])) {
                $best = $change;
            }
        }

        return $best === null ? $snapshot['default'] : $best['value'];
    }

    /** @param  list<array{0: ScopeType, 1: string|null}>  $chain */
    private function levelOf(array $chain, string $type, ?string $id): int
    {
        foreach ($chain as $index => [$levelType, $levelId]) {
            if ($levelType->value === $type && $levelId === $id) {
                return $index;
            }
        }

        throw new LogicException("Change outside the scope chain: {$type} {$id}");
    }

    private function definition(string $key): SettingDefinition
    {
        return SettingDefinition::query()->find($key) ?? throw UnknownSetting::key($key);
    }

    private function runCrossChecks(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom): void
    {
        foreach ($this->app->tagged(self::CROSS_CHECKS) as $check) {
            if (! $check instanceof CrossSettingCheck || ! in_array($key, $check->keys(), true)) {
                continue;
            }
            $problem = $check->problem($key, $value, $scope, $effectiveFrom, $this);
            if ($problem !== null) {
                throw InvalidSettingValue::because($key, $problem);
            }
        }
    }
}
