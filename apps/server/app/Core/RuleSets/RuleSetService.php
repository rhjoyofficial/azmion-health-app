<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use App\Core\Audit\AuditLogger;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\Settings\SettingsService;
use App\Core\Settings\VersionedCache;
use App\Core\Time\Clock;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Versioned rule data (spec/08 section 3, FR-ADM-03). Readers ask for the active version and store its id on the
 * record that used it, so a new version applies to new records only:
 *
 *   $version->rule_set_id = $ruleSets->pin(RuleSetKind::MedicineRules);
 *
 * Life of a version: createDraft > submit > publish (or sendBack). Outside sample mode the publisher must differ
 * from the author (lead RT-14), checked here and again by the database. Each step runs as the signed-in user and
 * is audited; authorisation (who may edit or publish, step-up) is the caller's job. The entries of each kind
 * (medicine_rules, danger_signs, ...) belong to their modules, which also copy entries into a new draft.
 */
final class RuleSetService
{
    private readonly VersionedCache $cache;

    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
        CacheFactory $cache,
    ) {
        $seconds = config('core.settings.cache_seconds', 300);
        $this->cache = new VersionedCache($cache, 'core:rule_sets', is_int($seconds) ? $seconds : 300);
    }

    /** @throws NoActiveRuleSet */
    public function active(RuleSetKind $kind): ActiveRuleSet
    {
        $row = $this->cache->remember($kind->value, 'active', fn (): ?array => $this->loadActive($kind));
        if ($row === null) {
            throw NoActiveRuleSet::of($kind);
        }

        return new ActiveRuleSet($row['id'], $kind, $row['version_no'], $row['sample_mode']);
    }

    /**
     * The id a record stores as the version it used.
     *
     * @throws NoActiveRuleSet
     */
    public function pin(RuleSetKind $kind): string
    {
        return $this->active($kind)->id;
    }

    /** A new draft version, empty or (with $copyOf) marked as a copy of an earlier version of the same kind. */
    public function createDraft(RuleSetKind $kind, string $title, string $changeNote, ?RuleSet $copyOf = null): RuleSet
    {
        if ($copyOf !== null && $copyOf->kind !== $kind) {
            throw new RuleSetRefused("A {$kind->value} draft cannot copy a {$copyOf->kind->value} version.");
        }
        $actorId = $this->actorId();

        return DB::transaction(function () use ($kind, $title, $changeNote, $copyOf, $actorId): RuleSet {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['core.rule_sets.'.$kind->value]);
            $last = RuleSet::query()->where('kind', $kind->value)->max('version_no');

            $set = RuleSet::query()->create([
                'kind' => $kind,
                'version_no' => (is_numeric($last) ? (int) $last : 0) + 1,
                'status' => RuleSetStatus::Draft,
                'title' => $title,
                'change_note' => $changeNote,
                'created_by' => $actorId,
                'copied_from_id' => $copyOf?->id,
                // Set again at publish; a draft only shows the mode it was started in.
                'sample_mode' => $this->sampleMode(),
            ]);

            $this->audit->audit('rule_set.created', $set, [], ['status' => RuleSetStatus::Draft->value, 'version_no' => $set->version_no]);

            return $set;
        });
    }

    public function submit(RuleSet $set): RuleSet
    {
        return $this->move($set, RuleSetStatus::Draft, RuleSetStatus::InReview, 'rule_set.submitted', null);
    }

    public function sendBack(RuleSet $set, string $reason): RuleSet
    {
        if (trim($reason) === '') {
            throw new RuleSetRefused('Sending a version back needs a reason.');
        }

        return $this->move($set, RuleSetStatus::InReview, RuleSetStatus::Draft, 'rule_set.sent_back', $reason);
    }

    /**
     * Make an in-review version the active one of its kind; the previous active version is retired in the same
     * transaction. The version records whether sample mode was on (one person may publish only then).
     */
    public function publish(RuleSet $set): RuleSet
    {
        $actorId = $this->actorId();

        return DB::transaction(function () use ($set, $actorId): RuleSet {
            // The same lock as every settings write: system.sample_mode cannot flip between our read and our commit.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [SettingsService::WRITE_LOCK]);

            $set = $this->locked($set, RuleSetStatus::InReview);
            $sampleMode = $this->sampleMode();

            if (! $sampleMode && $set->created_by === $actorId) {
                throw new RuleSetRefused('Outside sample mode a version must be published by someone other than its author.');
            }

            $previous = RuleSet::query()
                ->where('kind', $set->kind->value)
                ->where('status', RuleSetStatus::Active->value)
                ->lockForUpdate()
                ->first();
            if ($previous !== null) {
                $previous->update(['status' => RuleSetStatus::Retired]);
                $this->audit->audit('rule_set.retired', $previous, ['status' => RuleSetStatus::Active->value], ['status' => RuleSetStatus::Retired->value]);
            }

            $set->update([
                'status' => RuleSetStatus::Active,
                'reviewed_by' => $actorId,
                'published_by' => $actorId,
                'published_at' => $this->clock->now(),
                'sample_mode' => $sampleMode,
            ]);
            $this->audit->audit(
                'rule_set.published',
                $set,
                ['status' => RuleSetStatus::InReview->value],
                ['status' => RuleSetStatus::Active->value, 'sample_mode' => $sampleMode, 'replaces_id' => $previous?->id],
            );

            $this->cache->changing($set->kind->value);

            return $set;
        });
    }

    private function move(RuleSet $set, RuleSetStatus $from, RuleSetStatus $to, string $action, ?string $reason): RuleSet
    {
        $this->actorId();

        return DB::transaction(function () use ($set, $from, $to, $action, $reason): RuleSet {
            $set = $this->locked($set, $from);
            $set->update(['status' => $to]);
            $this->audit->audit($action, $set, ['status' => $from->value], ['status' => $to->value], $reason);

            return $set;
        });
    }

    /** The row again, locked, refused unless it is in the expected status. */
    private function locked(RuleSet $set, RuleSetStatus $expected): RuleSet
    {
        $row = RuleSet::query()->lockForUpdate()->findOrFail($set->id);
        if ($row->status !== $expected) {
            throw new RuleSetRefused("Rule set {$row->id} is {$row->status->value}, not {$expected->value}.");
        }

        return $row;
    }

    /** @return array{id: string, version_no: int, sample_mode: bool}|null */
    private function loadActive(RuleSetKind $kind): ?array
    {
        $row = RuleSet::query()->where('kind', $kind->value)->where('status', RuleSetStatus::Active->value)->first();

        return $row === null ? null : ['id' => $row->id, 'version_no' => $row->version_no, 'sample_mode' => $row->sample_mode];
    }

    private function sampleMode(): bool
    {
        return $this->settings->fresh('system.sample_mode') === true;
    }

    private function actorId(): string
    {
        $id = Auth::id();

        return is_string($id) ? $id : throw new LogicException('Rule data is changed by a signed-in user only.');
    }
}
