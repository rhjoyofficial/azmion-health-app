<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Database\InTransaction;
use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Ids\SystemActor;
use App\Core\Settings\Checks\KeepsLess;
use App\Core\Settings\Checks\NotScheduled;
use App\Core\Settings\Contracts\SecondPerson;
use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Every business value is a setting (spec/08). Read typed values with fallback doctor > speciality > area > role >
 * global > the definition's default; change them with set(), clear() and cancel(), which validate, keep the history
 * and audit.
 *
 *   $settings->int('files.url_minutes');
 *   $settings->int('consult.default_minutes', SettingScope::lookup(doctor: $d, speciality: $s));
 *   $settings->set('uploads.target_kb', 2048, SettingScope::global(), 'Bigger scans');
 *   $settings->clear('payments.platform_fee_bp', SettingScope::speciality($s), 'Back to the global fee');
 *   $settings->cancel($changeId, 'Not this year');
 *
 * The value in force is read from `setting_changes` (plan-WP-09 decisions 3 and 5a): per level, the newest change in
 * force (effective_from, then version) that was not cancelled; a level whose newest such change is a `clear` holds
 * nothing; the most specific level holding a value wins, else the default. A change may be saved today for a later
 * date and is served from that moment on, with no job. Cancel rows and the changes they cancel are never read.
 * `settings` keeps, per level, the latest write (value, is_cleared) and its version: the version is what an editor
 * sends back as `expectedVersion` (decision 4), compared after the write lock and the row lock.
 *
 * Writes enforce who may change a value (plan-WP-07 decision 31, R23): the signed-in user needs the definition's
 * `edit_permission` (Laravel Gate) and, for a definition marked `needs_step_up`, a fresh step-up (StepUpGate).
 * Seeders, sample:seed and jobs change values as the system actor through asSystem(), which works only in a console
 * process and never while an HTTP request is being served (MarkHttpRequest).
 */
final class SettingsService
{
    /** Container tag of the CrossSettingCheck classes. */
    public const string CROSS_CHECKS = 'core.settings.cross_checks';

    /** Container tag of the ConfirmWarning classes (plan-WP-09 decision 8): they warn, they never refuse. */
    public const string CONFIRM_WARNINGS = 'core.settings.confirm_warnings';

    /** One lock for every settings write (and rule set publish): rare admin actions, and no write skew between checks. */
    public const string WRITE_LOCK = 'core.settings.write';

    /**
     * The cache group of brandVersion() (plan-WP-09 decision 26): every write of a key of class `brand` changes its
     * token, so the count runs again only after a brand change.
     */
    public const string BRAND_VERSION_GROUP = 'brand.version';

    /** Part of every cache item key: changed whenever the cached snapshot changes shape (v2: changes carry their action). */
    private const string SNAPSHOT_FORMAT = 'v2';

    /**
     * Changed only when a second person agrees (plan-WP-13 decision 47): set() keeps a request and refuses, agreedByTwo() writes. The
     * trigger setting_changes_second_person names the same keys, and has the rule of Checks\KeepsLess for the retention settings.
     */
    public const array SECOND_PERSON_KEYS = ['money.two_person_threshold_taka', 'services.commission_bp', 'tokens.per_taka', 'tokens.max_earn_bp', 'invite.reward_tokens', 'invite.reward_tokens_new_user'];

    private const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    /** The select expression of a change's effective time in whole microseconds (exact: extract() is numeric). */
    private const string FROM_US = '(extract(epoch from c.effective_from) * 1000000)::bigint AS from_us';

    private readonly VersionedCache $cache;

    /** Set on the copy asSystem() returns: writes as the system actor, without the permission and step-up checks. */
    private bool $asSystem = false;

    /** Set on the copy agreedByTwo() returns. */
    private bool $agreedByTwo = false;

    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly Container $app,
        private readonly TransactionSettings $ahead,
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
     * Inside a transaction every setting is read from the database at each reading (plan-WP-09 decision 5b). An Action that needs
     * several names them here: they are read in one statement and remembered for THIS transaction only (TransactionSettings).
     *
     *   $settings->readAhead(RuleSnapshot::SETTINGS, SettingScope::lookup(speciality: $s));
     *
     * Call it only AFTER the waits for a lock, never before: from here to the end of the transaction the values are those of this
     * moment, and what the office saves while we wait for somebody else must still count.
     *
     * A key or a level that was not named is read as always, so what is forgotten here is slow and never wrong. fresh() never
     * answers from it. A job that runs at once inside the transaction (dispatch_sync) reads the same memory, which is right: it is
     * the same transaction. Outside a transaction this does nothing: there the shared cache serves.
     *
     * @param  list<string>  $keys
     *
     * @throws UnknownSetting
     */
    public function readAhead(array $keys, ?SettingScope $scope = null): void
    {
        if ($keys === [] || ! InTransaction::isOpen()) {
            return;
        }
        $chain = ($scope ?? SettingScope::global())->chain();
        $this->ahead->remember($this->rows($keys, $chain), self::levelNames($chain));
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
     * The same service, for the transaction in which the second person has just agreed. It opens nothing by itself: the database looks
     * for that agreement, with this key and this value, given in this transaction by the one who writes.
     */
    public function agreedByTwo(): self
    {
        $copy = clone $this;
        $copy->agreedByTwo = true;

        return $copy;
    }

    /**
     * Change a setting, as the signed-in user (or the system actor, see asSystem()), in one transaction: settings
     * (version + 1), a `set` row in setting_changes and an audit_logs row; SettingChanged is dispatched after the
     * commit. The user needs the definition's edit permission and, where the definition says so, a fresh step-up.
     * $effectiveFrom = null means now; a later moment schedules the value (never for a brand or spec key, decision
     * 10); an earlier one is refused. $expectedVersion is the level's version the page showed (0 when it held
     * nothing); null skips the comparison (seeders, jobs). Runs nested inside a caller's transaction too (SaveBrand).
     *
     * @throws InvalidSettingValue
     * @throws UnknownSetting
     * @throws AuthorizationException the user lacks the definition's edit_permission
     * @throws StepUpRequired the definition needs a step-up and the user has none fresh
     * @throws SettingChangedMeanwhile the level is no longer at $expectedVersion
     */
    public function set(
        string $key,
        mixed $value,
        SettingScope $scope,
        string $reason,
        ?CarbonImmutable $effectiveFrom = null,
        ?int $expectedVersion = null,
    ): void {
        $now = $this->clock->now();
        $effectiveFrom = ($effectiveFrom ?? $now)->utc();
        [$scopeType, $scopeId] = $scope->target();
        $definition = $this->definition($key);
        $actorId = $this->authorisedActor($definition);
        $this->refuse($key, $this->writeProblems($definition, $scope, $reason, $effectiveFrom, $now));
        $problem = $definition->type->problem($value, $definition->min_value, $definition->max_value, $definition->allowed);
        if ($problem !== null) {
            throw InvalidSettingValue::because($key, $problem);
        }
        $isLess = ! $this->asSystem && str_starts_with($key, KeepsLess::TIMES) && KeepsLess::than($key, $value, $this->fresh($key));
        if ($isLess && ! $this->agreedByTwo) {
            // Nobody is asked to agree to a value that the other checks refuse; they run again under the lock.
            $this->runCrossChecks($key, $value, $scope, $effectiveFrom);
        }
        if (! $this->agreedByTwo && ($isLess || in_array($key, self::SECOND_PERSON_KEYS, true))) {
            throw InvalidSettingValue::secondPerson($key, $this->app->make(SecondPerson::class)->ask($key, $value, $actorId, $reason));
        }

        $this->scopeTargetGuarded($key, fn () => DB::transaction(function () use ($definition, $key, $value, $scope, $scopeType, $scopeId, $reason, $effectiveFrom, $now, $actorId, $expectedVersion): void {
            $this->lock();
            $row = $this->lockedLevel($key, $scopeType, $scopeId);
            $this->compareVersion($key, $row, $expectedVersion);
            $this->runCrossChecks($key, $value, $scope, $effectiveFrom);

            $oldValue = ($row === null || (bool) $row->is_cleared) ? null : self::decode($row->value);
            [$settingId, $version] = $this->writeLevel($key, $scopeType, $scopeId, $row, self::encode($value), false, $actorId, $now);
            $this->writeChange('set', $key, $scopeType, $scopeId, $oldValue, $value, $version, $actorId, $reason, $effectiveFrom, $now);
            $this->audit->audit(
                'setting.changed',
                $this->subject($settingId, $key),
                ['value' => $oldValue],
                ['value' => $value, 'effective_from' => $effectiveFrom->toIso8601ZuluString('microsecond')],
                $reason,
            );
            $this->changed($definition, $effectiveFrom, $scopeType, $scopeId);
        }, 2));
    }

    /**
     * Remove an override (plan-WP-09 decision 3): a `clear` change, so from $effectiveFrom on the level holds nothing
     * and the parent level's value serves again. Never on global ("back to the default" there is a set of the
     * default value). Refused when the level holds no standing value (none in force now and none scheduled). The
     * same lock, permission, step-up, expected version, audit and SettingChanged as set().
     *
     * The cross-setting checks do not run: a clear only removes a value, and every pairwise check (spec/08 section 4,
     * SettingPair) already tested each value that stays against every value of the other key at every scope.
     *
     * @throws InvalidSettingValue
     * @throws SettingChangedMeanwhile
     */
    public function clear(
        string $key,
        SettingScope $scope,
        string $reason,
        ?CarbonImmutable $effectiveFrom = null,
        ?int $expectedVersion = null,
    ): void {
        $now = $this->clock->now();
        $effectiveFrom = ($effectiveFrom ?? $now)->utc();
        [$scopeType, $scopeId] = $scope->target();
        $definition = $this->definition($key);
        $actorId = $this->authorisedActor($definition);
        if ($scopeType === ScopeType::Global) {
            throw InvalidSettingValue::because($key, 'cannot be cleared on global: set the default value instead');
        }
        $this->refuse($key, $this->writeProblems($definition, $scope, $reason, $effectiveFrom, $now));

        $this->scopeTargetGuarded($key, fn () => DB::transaction(function () use ($definition, $key, $scopeType, $scopeId, $reason, $effectiveFrom, $now, $actorId, $expectedVersion): void {
            $this->lock();
            $row = $this->lockedLevel($key, $scopeType, $scopeId);
            $this->compareVersion($key, $row, $expectedVersion);
            if ($row === null || ! $this->standing($key, $scopeType, $scopeId, $now)) {
                throw InvalidSettingValue::because($key, 'has no override here to remove');
            }

            $oldValue = (bool) $row->is_cleared ? null : self::decode($row->value);
            [$settingId, $version] = $this->writeLevel($key, $scopeType, $scopeId, $row, null, true, $actorId, $now);
            $this->writeChange('clear', $key, $scopeType, $scopeId, $oldValue, null, $version, $actorId, $reason, $effectiveFrom, $now);
            $this->audit->audit(
                'setting.cleared',
                $this->subject($settingId, $key),
                ['value' => $oldValue],
                ['value' => null, 'effective_from' => $effectiveFrom->toIso8601ZuluString('microsecond')],
                $reason,
            );
            $this->changed($definition, $effectiveFrom, $scopeType, $scopeId);
        }, 2));
    }

    /**
     * Cancel a scheduled change (plan-WP-09 decision 5a), as a fact of its own: a `cancel` row that names it (once,
     * enforced by the database), effective now. The cancelled value never serves and never takes part in a cross
     * check again. The level's settings row takes the next version and goes back to its newest write that still
     * stands (value and is_cleared), or holds nothing when none does. Refused for a change that has started, for a
     * cancel row, and for a change cancelled before. The same lock, permission, step-up, expected version (of the
     * change's level), audit and SettingChanged as set().
     *
     * The cross checks run on what the cancel brings back (plan-WP-09 Risks, "a cancelled value against a cross
     * check"): the value the change's level serves from the change's moment once it is cancelled (the level's earlier
     * value, or its parent's when the level then holds nothing). A later save of the other key of a pair met only the
     * values in force at its own moment, so it never met a value the cancelled change was going to replace; when a
     * check fails the cancel is refused with the check's words and nothing is written.
     *
     * @throws InvalidSettingValue
     * @throws ModelNotFoundException<SettingChange> no change has this id
     * @throws SettingChangedMeanwhile
     */
    public function cancel(string $changeId, string $reason, ?int $expectedVersion = null): void
    {
        $now = $this->clock->now();
        $target = Str::isUuid($changeId) ? DB::table('setting_changes')->where('id', $changeId)->first() : null;
        if ($target === null) {
            throw (new ModelNotFoundException)->setModel(SettingChange::class, [$changeId]);
        }
        $key = (string) $target->key;
        $definition = $this->definition($key);
        $actorId = $this->authorisedActor($definition);
        if (trim($reason) === '') {
            throw InvalidSettingValue::because($key, 'needs a reason for the change');
        }
        if ($target->action === 'cancel') {
            throw InvalidSettingValue::because($key, 'a cancel is never cancelled');
        }
        $scopeType = ScopeType::from((string) $target->scope_type);
        $scopeId = $target->scope_id === null ? null : (string) $target->scope_id;
        $targetFrom = CarbonImmutable::parse((string) $target->effective_from)->utc();

        $this->scopeTargetGuarded($key, fn () => DB::transaction(function () use ($definition, $key, $target, $targetFrom, $scopeType, $scopeId, $reason, $now, $actorId, $expectedVersion): void {
            $this->lock();
            $row = $this->lockedLevel($key, $scopeType, $scopeId);
            $this->compareVersion($key, $row, $expectedVersion);
            if (DB::table('setting_changes')->where('cancels_change_id', $target->id)->exists()) {
                throw InvalidSettingValue::because($key, 'this change was cancelled before');
            }
            if (! $targetFrom->greaterThan($now)) {
                throw InvalidSettingValue::because($key, 'this change has started: save a new value instead');
            }
            if ($row === null) {
                throw new LogicException("{$key}: a change without its settings row");
            }

            // The newest write of the level that still stands once the target is cancelled.
            $back = $this->standingChanges($key)
                ->where('c.scope_type', $scopeType->value)
                ->where('c.scope_id', $scopeId)
                ->where('c.id', '<>', $target->id)
                ->orderByDesc('c.version')
                ->first(['c.action', 'c.new_value']);
            $holds = $back !== null && $back->action === 'set';

            $oldValue = $target->action === 'set' ? self::decode($target->new_value) : null;
            [$settingId, $version] = $this->writeLevel($key, $scopeType, $scopeId, $row, $holds ? (string) $back->new_value : null, ! $holds, $actorId, $now);
            $this->writeChange('cancel', $key, $scopeType, $scopeId, $oldValue, null, $version, $actorId, $reason, $now, $now, (string) $target->id);
            // Read after the cancel row, inside this transaction: the cancelled change no longer serves.
            $level = SettingScope::at($scopeType, $scopeId);
            $this->runCrossChecks($key, $this->fresh($key, $level, $targetFrom), $level, $targetFrom);
            $this->audit->audit(
                'setting.cancelled',
                $this->subject($settingId, $key),
                ['value' => $oldValue, 'effective_from' => $targetFrom->toIso8601ZuluString('microsecond')],
                [],
                $reason,
            );
            $this->changed($definition, $now, $scopeType, $scopeId);
        }, 2));
    }

    /**
     * Runs a write and turns the database guard's refusal of a missing scope target into InvalidSettingValue with the
     * problem scope_target_gone (review-B item 2): the target was there at the check and was deleted before the row went in.
     *
     * @param  Closure(): mixed  $write
     *
     * @throws InvalidSettingValue
     */
    private function scopeTargetGuarded(string $key, Closure $write): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            if (InvalidSettingValue::isScopeTargetGuard($e)) {
                throw InvalidSettingValue::scopeTargetGone($key, $e);
            }
            throw $e;
        }
    }

    /**
     * What the AD-33 confirm dialog shows before a save (plan-WP-09 decision 8), saving nothing: the value, its effect
     * (`now` or `new_records`) and moment, every problem that would refuse the save (scope, time, scheduling, type,
     * cross checks, each as "<key> <problem>") and the warnings that would not. Throws SettingChangedMeanwhile when
     * $expectedVersion is given and the level has moved on (the page is old).
     *
     * @return array{value: mixed, effect: string, effectiveFrom: CarbonImmutable, problems: list<string>, warnings: list<WarningText>}
     */
    public function preview(string $key, mixed $value, SettingScope $scope, ?CarbonImmutable $effectiveFrom = null, ?int $expectedVersion = null): array
    {
        $now = $this->clock->now();
        $effectiveFrom = ($effectiveFrom ?? $now)->utc();
        $definition = $this->definition($key);
        if ($expectedVersion !== null) {
            $found = $this->version($key, $scope);
            if ($found !== $expectedVersion) {
                throw SettingChangedMeanwhile::at($key, $expectedVersion, $found);
            }
        }

        $problems = $this->writeProblems($definition, $scope, 'a preview needs no reason', $effectiveFrom, $now);
        $warnings = [];
        $typeProblem = $definition->type->problem($value, $definition->min_value, $definition->max_value, $definition->allowed);
        if ($typeProblem !== null) {
            $problems[] = $typeProblem;
        } else {
            array_push($problems, ...$this->crossCheckProblems($key, $value, $scope, $effectiveFrom));
            $warnings = $this->warnings($key, $value, $scope);
        }

        return [
            'value' => $value,
            'effect' => $definition->takes_effect,
            'effectiveFrom' => $effectiveFrom,
            'problems' => array_map(fn (string $problem): string => "{$key} {$problem}", $problems),
            'warnings' => $warnings,
        ];
    }

    /**
     * The confirm warnings for saving $value on $key (plan-WP-09 decision 8). They never block a save.
     *
     * @return list<WarningText>
     */
    public function warnings(string $key, mixed $value, SettingScope $scope): array
    {
        $warnings = [];
        foreach ($this->app->tagged(self::CONFIRM_WARNINGS) as $warning) {
            if ($warning instanceof ConfirmWarning && in_array($key, $warning->keys(), true)) {
                array_push($warnings, ...$warning->warnings($key, $value, $scope, $this));
            }
        }

        return $warnings;
    }

    /** The level's settings.version (decision 4): what an editor shows and sends back; 0 while the level holds nothing. */
    public function version(string $key, SettingScope $scope): int
    {
        [$type, $id] = $scope->target();
        $version = DB::table('settings')->where('key', $key)->where('scope_type', $type->value)->where('scope_id', $id)->value('version');

        return is_numeric($version) ? (int) $version : 0;
    }

    /**
     * Every level of a key as it stands now, global first (with the default when global holds nothing in force),
     * then each override level that was ever written: the value in force on that level (null when it holds none),
     * whether it holds none, its version, and whether it holds a value a clear could remove (in force or scheduled).
     * Two queries whatever the number of levels.
     *
     * @return list<array{scope_type: string, scope_id: string|null, value: mixed, is_cleared: bool, version: int, standing: bool}>
     */
    public function levels(string $key): array
    {
        $definition = $this->definition($key);
        $nowUs = (int) $this->clock->now()->format('Uu');
        $byLevel = [];
        foreach ($this->standingChanges($key)->orderByDesc('c.effective_from')->orderByDesc('c.version')
            ->get(['c.scope_type', 'c.scope_id', 'c.action', 'c.new_value', DB::raw(self::FROM_US)]) as $change) {
            $byLevel[$change->scope_type.'|'.$change->scope_id][] = $change;
        }

        $global = ['scope_type' => ScopeType::Global->value, 'scope_id' => null, 'value' => $definition->default_value,
            'is_cleared' => false, 'version' => 0, 'standing' => false];
        $overrides = [];
        foreach (DB::table('settings')->where('key', $key)->orderBy('scope_type')->orderBy('scope_id')->get(['scope_type', 'scope_id', 'version']) as $row) {
            [$holds, $value, $scheduled] = self::levelState($byLevel[$row->scope_type.'|'.$row->scope_id] ?? [], $nowUs);
            if ($row->scope_type === ScopeType::Global->value) {
                $global = [...$global, 'value' => $holds ? $value : $definition->default_value, 'version' => (int) $row->version, 'standing' => $holds || $scheduled];

                continue;
            }
            $overrides[] = [
                'scope_type' => (string) $row->scope_type,
                'scope_id' => (string) $row->scope_id,
                'value' => $holds ? $value : null,
                'is_cleared' => ! $holds,
                'version' => (int) $row->version,
                'standing' => $holds || $scheduled,
            ];
        }

        return [$global, ...$overrides];
    }

    /**
     * Every change of a key still waiting for its moment, all scopes, soonest first, without cancelled ones and
     * without cancel rows (decision 5a): what the editor lists with a Cancel action each.
     *
     * @return list<array{id: string, scope_type: string, scope_id: string|null, action: string, value: mixed, effective_from: CarbonImmutable, changed_by: string}>
     */
    public function scheduled(string $key): array
    {
        $rows = $this->standingChanges($key)
            ->where('c.effective_from', '>', $this->clock->now()->format(self::TIME_FORMAT))
            ->orderBy('c.effective_from')
            ->orderBy('c.version')
            ->get(['c.id', 'c.scope_type', 'c.scope_id', 'c.action', 'c.new_value', 'c.effective_from', 'c.changed_by']);

        $scheduled = [];
        foreach ($rows as $row) {
            $scheduled[] = [
                'id' => (string) $row->id,
                'scope_type' => (string) $row->scope_type,
                'scope_id' => $row->scope_id === null ? null : (string) $row->scope_id,
                'action' => (string) $row->action,
                'value' => $row->action === 'set' ? self::decode($row->new_value) : null,
                'effective_from' => CarbonImmutable::parse((string) $row->effective_from)->utc(),
                'changed_by' => (string) $row->changed_by,
            ];
        }

        return $scheduled;
    }

    /**
     * For the settings list (AD-32), in four queries whatever the number of keys: the global value in force now, the
     * number of override levels whose latest write holds a value (no values shown), and the next scheduled change of
     * any scope.
     *
     * @param  list<string>  $keys
     * @return array<string, array{global: mixed, overrides: int, next_scheduled_at: CarbonImmutable|null}>
     */
    public function summaries(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $now = $this->clock->now()->format(self::TIME_FORMAT);

        $summaries = [];
        foreach (SettingDefinition::query()->whereIn('key', $keys)->get(['key', 'type', 'default_value']) as $definition) {
            $summaries[$definition->key] = ['global' => $definition->default_value, 'overrides' => 0, 'next_scheduled_at' => null];
        }

        // Global never holds a clear (CHECK), so its newest live change in force is a set.
        $globals = $this->liveChanges()
            ->whereIn('c.key', $keys)->where('c.scope_type', ScopeType::Global->value)->where('c.effective_from', '<=', $now)
            ->distinct('c.key')
            ->orderBy('c.key')->orderByDesc('c.effective_from')->orderByDesc('c.version')
            ->get(['c.key', 'c.new_value']);
        foreach ($globals as $row) {
            if (isset($summaries[(string) $row->key])) {
                $summaries[(string) $row->key]['global'] = self::decode($row->new_value);
            }
        }

        $overrides = DB::table('settings')->whereIn('key', $keys)->where('scope_type', '<>', ScopeType::Global->value)
            ->where('is_cleared', false)->groupBy('key')->get(['key', DB::raw('count(*) AS overrides')]);
        foreach ($overrides as $row) {
            if (isset($summaries[(string) $row->key])) {
                $summaries[(string) $row->key]['overrides'] = (int) $row->overrides;
            }
        }

        $next = $this->liveChanges()->whereIn('c.key', $keys)->where('c.effective_from', '>', $now)
            ->groupBy('c.key')->get(['c.key', DB::raw('min(c.effective_from) AS next_at')]);
        foreach ($next as $row) {
            if (isset($summaries[(string) $row->key])) {
                $summaries[(string) $row->key]['next_scheduled_at'] = CarbonImmutable::parse((string) $row->next_at)->utc();
            }
        }

        return $summaries;
    }

    /**
     * plan-WP-09 decision 26: the number of `set` changes of brand keys whose moment has come; it moves on every
     * brand save, so an app compares it with the number it holds. Cached in the group BRAND_VERSION_GROUP, whose
     * token every write of a class `brand` key changes.
     */
    public function brandVersion(): int
    {
        return (int) $this->cache->remember(self::BRAND_VERSION_GROUP, self::SNAPSHOT_FORMAT, fn (): int => DB::table('setting_changes')
            ->where('key', 'like', 'brand.%')
            ->where('action', 'set')
            ->where('effective_from', '<=', $this->clock->now()->format(self::TIME_FORMAT))
            ->count());
    }

    /**
     * Every value $key can take from $from on, at every scope (plan-WP-05 R11), straight from the database: on each
     * level, the value in force at $from when the level holds one (its newest live change in force is a set), and
     * every set scheduled after it; global falls back to the definition's default. Cancelled changes, cancel rows and
     * cleared levels add no value (plan-WP-09 decisions 3 and 5a). A cross-setting check tests the new value against
     * each of these, so a doctor override or a value scheduled for next month cannot break a rule that today's
     * global values keep. Read inside the write transaction (after WRITE_LOCK): committed values only.
     *
     * @return list<array{scope: string, from: CarbonImmutable, value: mixed}> scope is "global" or "<level> <id>"
     */
    public function valuesFrom(string $key, CarbonImmutable $from): array
    {
        $definition = $this->definition($key);
        $fromUs = (int) $from->format('Uu');

        $rows = $this->standingChanges($key)
            ->orderBy('c.scope_type')
            ->orderBy('c.scope_id')
            ->orderByDesc('c.effective_from')
            ->orderByDesc('c.version')
            ->get(['c.scope_type', 'c.scope_id', 'c.action', 'c.new_value', 'c.effective_from', DB::raw(self::FROM_US)]);

        $values = [];
        $inForce = [];
        $decided = [];
        foreach ($rows as $row) {
            $scope = $row->scope_id === null ? (string) $row->scope_type : $row->scope_type.' '.$row->scope_id;
            if ((int) $row->from_us > $fromUs) {
                if ($row->action === 'set') {
                    $values[] = ['scope' => $scope, 'from' => CarbonImmutable::parse((string) $row->effective_from)->utc(), 'value' => self::decode($row->new_value)];
                }
            } elseif (! isset($decided[$scope])) {
                // Newest first per level, so the first live change already in force decides the level at $from.
                $decided[$scope] = true;
                if ($row->action === 'set') {
                    $inForce[$scope] = ['scope' => $scope, 'from' => $from, 'value' => self::decode($row->new_value)];
                }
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
        $this->ahead->forget();
        foreach ($keys as $key) {
            $this->cache->dropping($key);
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
        $load = fn (): array => $this->load($key, $scope, $cached);
        $snapshot = $cached ? $this->cache->remember($key, self::SNAPSHOT_FORMAT.'|'.$scope->key(), $load) : $load();

        return ['type' => $snapshot['type'], 'value' => $this->inForce($snapshot, $at)];
    }

    /**
     * Everything needed to answer for this key and scope chain, as plain arrays (cache-safe): the type, the default
     * and every live change (not a cancel, not cancelled) on the chain's levels, newest first.
     *
     * @return array{type: string, default: mixed, changes: list<array{level: int, from_us: int, action: string, value: mixed}>}
     */
    private function load(string $key, SettingScope $scope, bool $mayBeNamed): array
    {
        $chain = $scope->chain();
        $found = ($mayBeNamed ? $this->ahead->rows($key, self::levelNames($chain)) : null) ?? $this->rows([$key], $chain)[$key];

        $changes = [];
        foreach ($found['rows'] as $row) {
            $level = self::levelOf($chain, $row['type'], $row['id']);
            if ($level !== null) { // null: a level that was named for somebody else
                $changes[] = ['level' => $level, 'from_us' => $row['from_us'], 'action' => $row['action'], 'value' => $row['value']];
            }
        }

        return ['type' => $found['type'], 'default' => $found['default'], 'changes' => $changes];
    }

    /**
     * The definitions of these keys with every live change (not a cancel, not cancelled) on the levels of the chain, newest
     * first, in one statement.
     *
     * @param  list<string>  $keys
     * @param  list<array{0: ScopeType, 1: string|null}>  $chain
     * @return array<string, array{type: string, default: mixed, rows: list<array{type: string, id: string|null, from_us: int, action: string, value: mixed}>}>
     *
     * @throws UnknownSetting
     */
    private function rows(array $keys, array $chain): array
    {
        $changes = $this->liveChanges()
            ->where(function (Builder $levels) use ($chain): void {
                foreach ($chain as [$type, $id]) {
                    $levels->orWhere(fn (Builder $level) => $level->where('c.scope_type', $type->value)->where('c.scope_id', $id));
                }
            })
            ->select(['c.key', 'c.scope_type', 'c.scope_id', 'c.action', 'c.new_value', 'c.effective_from', 'c.version', DB::raw(self::FROM_US)]);
        $rows = DB::table('setting_definitions as d')->leftJoinSub($changes, 'c', 'c.key', '=', 'd.key')->whereIn('d.key', $keys)
            ->orderByDesc('c.effective_from')
            ->orderByDesc('c.version')
            ->get(['d.key', 'd.type', 'd.default_value', 'c.scope_type', 'c.scope_id', 'c.action', 'c.new_value', 'c.from_us']);

        $found = [];
        foreach ($rows as $row) {
            $key = (string) $row->key;
            $found[$key] ??= ['type' => (string) $row->type, 'default' => self::decode($row->default_value), 'rows' => []];
            if ($row->action !== null) { // null: a definition nobody changed on these levels
                $found[$key]['rows'][] = [
                    'type' => (string) $row->scope_type, 'id' => $row->scope_id === null ? null : (string) $row->scope_id, 'from_us' => (int) $row->from_us,
                    'action' => (string) $row->action, 'value' => self::decode($row->new_value),
                ];
            }
        }
        foreach ($keys as $key) {
            isset($found[$key]) || throw UnknownSetting::key($key);
        }

        return $found;
    }

    /**
     * @param  list<array{0: ScopeType, 1: string|null}>  $chain
     * @return list<string>
     */
    private static function levelNames(array $chain): array
    {
        return array_map(fn (array $level): string => TransactionSettings::level($level[0]->value, $level[1]), $chain);
    }

    /**
     * Per level the newest live change in force at $at decides; a level whose newest is a clear holds nothing; the
     * most specific level that holds a value wins, else the default.
     *
     * @param  array{type: string, default: mixed, changes: list<array{level: int, from_us: int, action: string, value: mixed}>}  $snapshot
     */
    private function inForce(array $snapshot, CarbonImmutable $at): mixed
    {
        $atUs = (int) $at->format('Uu');
        $decided = [];
        $best = null;

        // Changes come newest first, so the first one in force on a level decides that level.
        foreach ($snapshot['changes'] as $change) {
            if ($change['from_us'] > $atUs || isset($decided[$change['level']])) {
                continue;
            }
            $decided[$change['level']] = true;
            if ($change['action'] === 'set' && ($best === null || $change['level'] < $best['level'])) {
                $best = $change;
            }
        }

        return $best === null ? $snapshot['default'] : $best['value'];
    }

    /**
     * One level's live changes (newest first) at a moment: whether it holds a value in force (its newest live change
     * in force is a set), that value, and whether a set is scheduled after the moment.
     *
     * @param  array<int, stdClass>  $changes  rows with action, new_value and from_us, newest first
     * @return array{0: bool, 1: mixed, 2: bool}
     */
    private static function levelState(array $changes, int $atUs): array
    {
        $holds = false;
        $value = null;
        $decided = false;
        $scheduled = false;
        foreach ($changes as $change) {
            if ((int) $change->from_us > $atUs) {
                $scheduled = $scheduled || $change->action === 'set';
            } elseif (! $decided) {
                $decided = true;
                $holds = $change->action === 'set';
                $value = $holds ? self::decode($change->new_value) : null;
            }
        }

        return [$holds, $value, $scheduled];
    }

    /** Live changes, aliased `c`: no cancel row, and no change a cancel row names (decision 5a). */
    private function liveChanges(): Builder
    {
        return DB::table('setting_changes as c')
            ->where('c.action', '<>', 'cancel')
            ->whereNotExists(fn (Builder $cancel) => $cancel->select(DB::raw(1))->from('setting_changes as x')->whereColumn('x.cancels_change_id', 'c.id'));
    }

    /** The live changes of one key. */
    private function standingChanges(string $key): Builder
    {
        return $this->liveChanges()->where('c.key', $key);
    }

    /** Whether the level holds a value that a clear would remove: a set in force now, or one scheduled. */
    private function standing(string $key, ScopeType $type, ?string $id, CarbonImmutable $now): bool
    {
        $changes = $this->standingChanges($key)
            ->where('c.scope_type', $type->value)->where('c.scope_id', $id)
            ->orderByDesc('c.effective_from')->orderByDesc('c.version')
            ->get(['c.action', 'c.new_value', DB::raw(self::FROM_US)])->all();
        [$holds, , $scheduled] = self::levelState($changes, (int) $now->format('Uu'));

        return $holds || $scheduled;
    }

    /**
     * The problems that refuse any write before its value is looked at: no reason, a moment in the past, a scope the
     * definition does not allow, a brand or spec key scheduled (decision 10).
     *
     * @return list<string>
     */
    private function writeProblems(SettingDefinition $definition, SettingScope $scope, string $reason, CarbonImmutable $effectiveFrom, CarbonImmutable $now): array
    {
        $problems = [];
        if (trim($reason) === '') {
            $problems[] = 'needs a reason for the change';
        }
        if ($effectiveFrom->lessThan($now)) {
            $problems[] = 'cannot take effect in the past';
        }
        [$scopeType] = $scope->target();
        if (! in_array($scopeType->value, $definition->scopeTypes(), true)) {
            $problems[] = "cannot be set per {$scopeType->value}";
        }
        $scheduled = NotScheduled::problem($definition, $effectiveFrom, $now);
        if ($scheduled !== null) {
            $problems[] = $scheduled;
        }

        return $problems;
    }

    /** @param  list<string>  $problems */
    private function refuse(string $key, array $problems): void
    {
        if ($problems !== []) {
            throw InvalidSettingValue::because($key, $problems[0]);
        }
    }

    private function lock(): void
    {
        $this->ahead->forget();
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [self::WRITE_LOCK]);
    }

    /** The level's settings row, locked for this transaction, or null while the level was never written. */
    private function lockedLevel(string $key, ScopeType $type, ?string $id): ?stdClass
    {
        /** @var stdClass|null */
        return DB::table('settings')
            ->where('key', $key)
            ->where('scope_type', $type->value)
            ->where('scope_id', $id)
            ->lockForUpdate()
            ->first(['id', 'value', 'version', 'is_cleared']);
    }

    private function compareVersion(string $key, ?stdClass $row, ?int $expectedVersion): void
    {
        $found = $row === null ? 0 : (int) $row->version;
        if ($expectedVersion !== null && $expectedVersion !== $found) {
            throw SettingChangedMeanwhile::at($key, $expectedVersion, $found);
        }
    }

    /**
     * Writes the level's settings row (the next version), and gives its id and new version. $valueJson null keeps the
     * stored value (a clear, or a cancel that leaves the level holding nothing: the column is NOT NULL).
     *
     * @return array{0: string, 1: int}
     */
    private function writeLevel(string $key, ScopeType $type, ?string $id, ?stdClass $row, ?string $valueJson, bool $cleared, string $actorId, CarbonImmutable $now): array
    {
        $stamp = $now->format(self::TIME_FORMAT);
        if ($row === null) {
            if ($valueJson === null) {
                throw new LogicException("{$key}: a level written for the first time needs a value");
            }
            $settingId = (string) Str::uuid7();
            // ON CONFLICT DO NOTHING: at REPEATABLE READ a row another save committed after this snapshot raises a
            // serialization failure here, so the transaction runs again and then meets the new version.
            $inserted = DB::table('settings')->insertOrIgnore([
                'id' => $settingId, 'key' => $key, 'scope_type' => $type->value, 'scope_id' => $id, 'value' => $valueJson,
                'version' => 1, 'is_cleared' => $cleared, 'updated_by' => $actorId, 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            if ($inserted !== 1) {
                throw SettingChangedMeanwhile::at($key, 0, 1);
            }

            return [$settingId, 1];
        }

        $version = (int) $row->version + 1;
        $columns = ['version' => $version, 'is_cleared' => $cleared, 'updated_by' => $actorId, 'updated_at' => $stamp];
        if ($valueJson !== null) {
            $columns['value'] = $valueJson;
        }
        DB::table('settings')->where('id', $row->id)->update($columns);

        return [(string) $row->id, $version];
    }

    /** One append-only setting_changes row. A clear or a cancel carries JSON null as new_value (CHECK). */
    private function writeChange(
        string $action,
        string $key,
        ScopeType $type,
        ?string $id,
        mixed $oldValue,
        mixed $newValue,
        int $version,
        string $actorId,
        string $reason,
        CarbonImmutable $effectiveFrom,
        CarbonImmutable $now,
        ?string $cancels = null,
    ): void {
        DB::table('setting_changes')->insert([
            'id' => (string) Str::uuid7(),
            'key' => $key,
            'scope_type' => $type->value,
            'scope_id' => $id,
            'action' => $action,
            'cancels_change_id' => $cancels,
            'old_value' => $oldValue === null ? null : self::encode($oldValue),
            'new_value' => self::encode($action === 'set' ? $newValue : null),
            'version' => $version,
            'changed_by' => $actorId,
            'reason' => $reason,
            'effective_from' => $effectiveFrom->format(self::TIME_FORMAT),
            'changed_at' => $now->format(self::TIME_FORMAT),
        ]);
    }

    /**
     * After any write: the key's cache token changes after the commit (and the brand version's, for a brand key),
     * and SettingChanged goes out after the commit (ShouldDispatchAfterCommit).
     */
    private function changed(SettingDefinition $definition, CarbonImmutable $effectiveFrom, ScopeType $type, ?string $id): void
    {
        $this->ahead->forget();
        $this->cache->changing($definition->key);
        if ($definition->step_up_class === 'brand') {
            $this->cache->changing(self::BRAND_VERSION_GROUP);
        }

        SettingChanged::dispatch($definition->key, $effectiveFrom, $type->value, $id);
    }

    /** The audit subject: the level's settings row (its uuid and its declared audit fields). */
    private function subject(string $settingId, string $key): Setting
    {
        return (new Setting)->newFromBuilder(['id' => $settingId, 'key' => $key]);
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

    /** @param  list<array{0: ScopeType, 1: string|null}>  $chain */
    private static function levelOf(array $chain, string $type, ?string $id): ?int
    {
        $place = array_search(TransactionSettings::level($type, $id), self::levelNames($chain), true);

        return $place === false ? null : $place;
    }

    private function definition(string $key): SettingDefinition
    {
        return SettingDefinition::query()->find($key) ?? throw UnknownSetting::key($key);
    }

    private function runCrossChecks(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom): void
    {
        $problems = $this->crossCheckProblems($key, $value, $scope, $effectiveFrom, firstOnly: true);
        if ($problems !== []) {
            throw InvalidSettingValue::because($key, $problems[0]);
        }
    }

    /** @return list<string> */
    private function crossCheckProblems(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, bool $firstOnly = false): array
    {
        $problems = [];
        foreach ($this->app->tagged(self::CROSS_CHECKS) as $check) {
            if (! $check instanceof CrossSettingCheck || ! in_array($key, $check->keys(), true)) {
                continue;
            }
            $problem = $check->problem($key, $value, $scope, $effectiveFrom, $this);
            if ($problem !== null) {
                $problems[] = $problem;
                if ($firstOnly) {
                    break;
                }
            }
        }

        return $problems;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function decode(mixed $json): mixed
    {
        return is_string($json) ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
    }
}
