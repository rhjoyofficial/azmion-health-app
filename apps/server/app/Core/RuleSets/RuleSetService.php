<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use App\Core\Audit\AuditLogger;
use App\Core\Audit\AuditTrailReader;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\ListQuery;
use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Ids\SystemActor;
use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\Settings\SettingsService;
use App\Core\Settings\StepUpRequired;
use App\Core\Settings\VersionedCache;
use App\Core\Time\Clock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Versioned rule data (spec/08 section 3, FR-ADM-03). Readers ask for the active version and store its id on the
 * record that used it, so a new version applies to new records only:
 *
 *   $version->rule_set_id = $ruleSets->pin(RuleSetKind::MedicineRules);
 *
 * Life of a version: createDraft > (entries) > submit > publish (or sendBack). Each step runs as the signed-in user
 * and is audited. Authorisation lives HERE (plan-WP-09 decision 14), so no caller can skip it: createDraft, submit,
 * sendBack and every entry write need admin.clinical_rules.manage; publish needs it and a fresh step-up, asked after
 * the permission. Outside sample mode the publisher must be someone who did not write the version: not its author
 * (lead RT-14) and not any user recorded in rule_set_contributors (every entry write, import, removal, reorder and the
 * submit add one in the same transaction; security review of 19 Dec), both checked again by the database; and author
 * and publisher must be named medical leads (decision 15, through the NamedClinicians contract). A publish holds
 * the settings write lock, then the set's row, then checks every entry again with the rules of its kind (decisions
 * 17 and 18) and refuses with the list of problems.
 *
 * The entries of each kind belong to their modules: each registers its `Contracts\RuleEntries` handler with the tag
 * ENTRY_HANDLERS and callers reach it through entries() (decision 19). writeEntry(), deleteEntry(),
 * reorderEntries() and import() check, audit and hand the table work to that handler; diff() compares two versions
 * through it (decision 21).
 *
 * sample:seed publishes through asSystem() (decision 14): a console process only, never while an HTTP request is
 * served; it skips the permission and the step-up and nothing else. The copy records the user on the guard (the
 * sample ADM), or the system actor when nobody is on the guard.
 */
final class RuleSetService
{
    /** The container tag of the per-kind entry handlers (`Contracts\RuleEntries`). */
    public const string ENTRY_HANDLERS = 'core.rule_sets.entry_handlers';

    /** Reads every rule data version and its entries (OPS, CE, ML, ADM). */
    public const string READ = 'admin.clinical_rules.read';

    /** Writes drafts and entries, submits, sends back and publishes (ML; ADM only while it also holds ML). */
    public const string MANAGE = 'admin.clinical_rules.manage';

    private readonly VersionedCache $cache;

    /** Set on the copy asSystem() returns. */
    private bool $asSystem = false;

    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
        CacheFactory $cache,
        private readonly Container $app,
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

    /** A copy for console work (sample:seed): see the class note. */
    public function asSystem(): self
    {
        $copy = clone $this;
        $copy->asSystem = true;

        return $copy;
    }

    /**
     * The entry handler of $kind, the one registered last (a test may put a fake over a module's handler). No
     * handler for the kind answers 404: a kind nobody registered is a page that does not exist (fail closed).
     */
    public function entries(RuleSetKind $kind): RuleEntries
    {
        $found = null;
        foreach ($this->app->tagged(self::ENTRY_HANDLERS) as $handler) {
            if ($handler instanceof RuleEntries && $handler->kind() === $kind) {
                $found = $handler;
            }
        }

        return $found ?? throw new NotFoundHttpException("No entry handler is registered for {$kind->value}.");
    }

    /** May the signed-in user change rule data (the pages show the write actions only then)? */
    public function canManage(): bool
    {
        return Auth::check() && Gate::allows(self::MANAGE);
    }

    /**
     * A new draft version, empty or (with $copyOf) holding a copy of every entry of an earlier version of the same
     * kind, in the same transaction.
     */
    public function createDraft(RuleSetKind $kind, string $title, string $changeNote, ?RuleSet $copyOf = null): RuleSet
    {
        $actorId = $this->authorise();
        if ($copyOf !== null && $copyOf->kind !== $kind) {
            throw new RuleSetRefused("A {$kind->value} draft cannot copy a {$copyOf->kind->value} version.");
        }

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
            if ($copyOf !== null) {
                $this->entries($kind)->copy($copyOf, $set);
            }
            $this->contributed($set, $actorId, 'created');

            $this->audit->audit('rule_set.created', $set, [], [
                'status' => RuleSetStatus::Draft->value,
                'version_no' => $set->version_no,
                'copied_from_id' => $copyOf?->id,
            ]);

            return $set;
        });
    }

    /**
     * Add ($entryId null) or change one entry of a draft. $input holds the cells of the kind's columns (a form or a
     * CSV line); a value that breaks the kind's rules is refused with errors keyed by column.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function writeEntry(RuleSet $draft, ?string $entryId, array $input): string
    {
        $actorId = $this->authorise();
        $this->expectDraft($draft);
        $handler = $this->entries($draft->kind);
        $data = $handler->prepare($input);
        Validator::make($data, $handler->rules())->validate();

        return DB::transaction(function () use ($draft, $entryId, $handler, $data, $actorId): string {
            $set = $this->locked($draft, RuleSetStatus::Draft);
            $id = $handler->write($set, $entryId, $data);
            $this->contributed($set, $actorId, $entryId === null ? 'entry_added' : 'entry_changed');
            $this->audit->audit($entryId === null ? 'rule_set.entry_added' : 'rule_set.entry_changed', $set, [], [
                'entry_id' => $id,
                'entry_key' => $handler->naturalKey($data),
            ]);

            return $id;
        });
    }

    public function deleteEntry(RuleSet $draft, string $entryId): void
    {
        $actorId = $this->authorise();
        $this->expectDraft($draft);
        $handler = $this->entries($draft->kind);

        DB::transaction(function () use ($draft, $entryId, $handler, $actorId): void {
            $set = $this->locked($draft, RuleSetStatus::Draft);
            $handler->delete($set, $entryId);
            $this->contributed($set, $actorId, 'entry_removed');
            $this->audit->audit('rule_set.entry_removed', $set, ['entry_id' => strtolower($entryId)], []);
        });
    }

    /** @param  list<string>  $ids  every entry id of the draft, in the new order */
    public function reorderEntries(RuleSet $draft, array $ids): void
    {
        $actorId = $this->authorise();
        $handler = $this->entries($draft->kind);
        if (! $handler->ordered()) {
            throw new RuleSetRefused("The {$draft->kind->value} entries have no order of their own, so there is no order to change.");
        }
        $this->expectDraft($draft);

        DB::transaction(function () use ($draft, $ids, $handler, $actorId): void {
            $set = $this->locked($draft, RuleSetStatus::Draft);
            $handler->reorder($set, $ids);
            $this->contributed($set, $actorId, 'entries_reordered');
            $this->audit->audit('rule_set.entries_reordered', $set, [], ['entries_written' => count($ids)]);
        });
    }

    /**
     * Load a draft from a CSV file (decision 20): every line is checked with the kind's rules first; any problem
     * refuses the whole file with line numbers and writes nothing. Otherwise the file REPLACES the draft's entries,
     * the delete and the insert in one transaction, with one summary audit row.
     *
     * @return array{replaced: int, written: int, sha256: string}
     *
     * @throws RuleSetImportFailed
     */
    public function import(RuleSet $draft, string $contents): array
    {
        $actorId = $this->authorise();
        $this->expectDraft($draft);
        $handler = $this->entries($draft->kind);
        $sha256 = hash('sha256', $contents);
        $entries = $this->importedEntries($handler, CsvImport::read($contents, $handler->columns()));

        return DB::transaction(function () use ($draft, $handler, $entries, $sha256, $actorId): array {
            $set = $this->locked($draft, RuleSetStatus::Draft);
            $replaced = $handler->replace($set, $entries);
            $this->contributed($set, $actorId, 'entries_imported');
            $this->audit->audit('rule_set.entries_imported', $set, [], [
                'kind' => $set->kind->value,
                'entries_replaced' => $replaced,
                'entries_written' => count($entries),
                'file_sha256' => $sha256,
            ]);

            return ['replaced' => $replaced, 'written' => count($entries), 'sha256' => $sha256];
        });
    }

    /**
     * Move a draft to review. A new change note (trimmed) replaces the one the draft carries; none keeps it.
     */
    public function submit(RuleSet $set, ?string $changeNote = null): RuleSet
    {
        $actorId = $this->authorise();
        $note = $changeNote === null ? '' : trim($changeNote);

        // The submitter vouches for the content, so they count as one who wrote it (decision 15).
        return $this->move($set, RuleSetStatus::Draft, RuleSetStatus::InReview, 'rule_set.submitted', null, $note === '' ? [] : ['change_note' => $note], $actorId);
    }

    public function sendBack(RuleSet $set, string $reason): RuleSet
    {
        $this->authorise();
        if (trim($reason) === '') {
            throw new RuleSetRefused('Sending a version back needs a reason.');
        }

        return $this->move($set, RuleSetStatus::InReview, RuleSetStatus::Draft, 'rule_set.sent_back', trim($reason), [], null);
    }

    /**
     * Make an in-review version the active one of its kind; the previous active version is retired in the same
     * transaction. The version records whether sample mode was on (one person may publish only then).
     *
     * @throws StepUpRequired
     */
    public function publish(RuleSet $set): RuleSet
    {
        $actorId = $this->authorise();
        if (! $this->asSystem && ! app(StepUpGate::class)->isFresh()) {
            throw new StepUpRequired('step_up_required: publishing rule data needs a fresh step-up');
        }

        return DB::transaction(function () use ($set, $actorId): RuleSet {
            // The same lock as every settings write: system.sample_mode cannot flip between our read and our commit.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [SettingsService::WRITE_LOCK]);

            $set = $this->locked($set, RuleSetStatus::InReview);
            $sampleMode = $this->sampleMode();

            if (! $sampleMode) {
                // Everyone who wrote the version, not only its author (security review of 19 Dec); the database
                // refuses the same publish (rule_sets_contributor_guard).
                $wrote = $set->created_by === $actorId
                    || DB::table('rule_set_contributors')->where('rule_set_id', $set->id)->where('user_id', $actorId)->exists();
                if ($wrote) {
                    throw new RuleSetRefused('Outside sample mode a version must be published by someone other than its author, by someone who did not write it (no entry added, changed, removed, reordered or loaded, and no submit).');
                }
                $leads = app(NamedClinicians::class);
                if (! $leads->isNamedMedicalLead($set->created_by) || ! $leads->isNamedMedicalLead($actorId)) {
                    throw new RuleSetRefused('Outside sample mode a version is published only when its author and its publisher are both named medical leads.');
                }
            }

            $problems = $this->publishProblems($set);
            if ($problems !== []) {
                throw new RuleSetRefused(
                    "Rule set {$set->id} ({$set->kind->value} v{$set->version_no}) cannot be published: ".count($problems).' problem(s).',
                    $problems,
                );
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

    /**
     * $set against the version it is compared with (decision 21): a draft or a version in review against the active
     * version of its kind, a live or retired version against the version it replaced.
     */
    public function diff(RuleSet $set): RuleSetDiff
    {
        $handler = $this->entries($set->kind);
        $against = $this->comparedWith($set);

        $cells = fn (array $row): array => array_diff_key($row, ['id' => true]);
        $mine = [];
        foreach ($handler->rows($set) as $row) {
            $mine[$handler->naturalKey($row)] = $cells($row);
        }
        $theirs = [];
        foreach ($against === null ? [] : $handler->rows($against) as $row) {
            $theirs[$handler->naturalKey($row)] = $cells($row);
        }

        $changed = [];
        foreach (array_intersect_key($mine, $theirs) as $key => $now) {
            $fields = [];
            foreach ($handler->columns() as $column) {
                if (($now[$column] ?? null) !== ($theirs[$key][$column] ?? null)) {
                    $fields[] = ['field' => $column, 'old' => $theirs[$key][$column] ?? null, 'new' => $now[$column] ?? null];
                }
            }
            if ($fields !== []) {
                $changed[] = ['naturalKey' => (string) $key, 'fields' => $fields];
            }
        }

        return new RuleSetDiff(
            $against,
            array_values(array_diff_key($mine, $theirs)),
            array_values(array_diff_key($theirs, $mine)),
            $changed,
        );
    }

    /**
     * The reason given when a draft was last sent back, read from its audit trail (the reviewer's words for the
     * author); null for a version that is not a draft or was never sent back.
     */
    public function lastSendBackReason(RuleSet $set): ?string
    {
        if ($set->status !== RuleSetStatus::Draft) {
            return null;
        }

        $reader = app(AuditTrailReader::class);
        $cursor = null;
        // Newest first; a draft rarely has more than a few pages of entry writes since it came back.
        for ($page = 0; $page < 50; $page++) {
            $request = Request::create('/', 'GET', array_filter(['limit' => '100', 'cursor' => $cursor]));
            $trail = $reader->forSubject($set->getTable(), $set->id, ListQuery::from($request));
            foreach ($trail->data as $entry) {
                if ($entry['action'] === 'rule_set.sent_back') {
                    return $entry['reason'];
                }
            }
            $cursor = $trail->meta['next_cursor'] ?? null;
            if (! is_string($cursor)) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $extra  more columns written with the status (the change note of a submit)
     * @param  string|null  $contributor  the user recorded as one who wrote the version (the submitter), in the same transaction
     */
    private function move(RuleSet $set, RuleSetStatus $from, RuleSetStatus $to, string $action, ?string $reason, array $extra, ?string $contributor): RuleSet
    {
        return DB::transaction(function () use ($set, $from, $to, $action, $reason, $extra, $contributor): RuleSet {
            $set = $this->locked($set, $from);
            if ($contributor !== null) {
                $this->contributed($set, $contributor, 'submitted');
            }
            $set->update(['status' => $to, ...$extra]);
            $this->audit->audit($action, $set, ['status' => $from->value], ['status' => $to->value, ...$extra], $reason);

            return $set;
        });
    }

    /**
     * Record $userId as one who wrote $set (rule_set_contributors, decision 15): once per version and user, keeping
     * the first action. Called inside the transaction of the change, after the set's row lock.
     */
    private function contributed(RuleSet $set, string $userId, string $action): void
    {
        DB::table('rule_set_contributors')->insertOrIgnore([
            'rule_set_id' => $set->id,
            'user_id' => $userId,
            'first_action' => $action,
            'first_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
        ]);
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

    /** Refused at once unless the version is a draft now (checked again under the row lock before any write). */
    private function expectDraft(RuleSet $set): void
    {
        $status = RuleSet::query()->whereKey($set->id)->value('status');
        $status = $status instanceof RuleSetStatus ? $status->value : (is_string($status) ? $status : 'missing');
        if ($status !== RuleSetStatus::Draft->value) {
            throw new RuleSetRefused("Rule set {$set->id} is {$status}, not draft.");
        }
    }

    /**
     * The problems that stop $set going live: no entries at all, then each entry against the rules of its kind.
     *
     * @return list<string>
     */
    private function publishProblems(RuleSet $set): array
    {
        $handler = $this->entries($set->kind);
        if ($handler->rows($set) === []) {
            return ['The version has no entries: an empty list is never published.'];
        }

        return $handler->validateForPublish($set);
    }

    /**
     * Every line of an import checked: its own problem (not UTF-8, wrong number of cells), the kind's rules, and a
     * natural key already given on an earlier line.
     *
     * @param  list<array{line: int, cells: array<string, string>|null, problem: string|null}>  $lines
     * @return list<array<string, mixed>> the prepared entries, in file order
     *
     * @throws RuleSetImportFailed
     */
    private function importedEntries(RuleEntries $handler, array $lines): array
    {
        $rules = $handler->rules();
        $entries = [];
        $bad = [];
        $firstLine = [];
        foreach ($lines as $line) {
            if ($line['cells'] === null) {
                $bad[] = ['line' => $line['line'], 'messages' => [(string) $line['problem']]];

                continue;
            }
            $data = $handler->prepare($line['cells']);
            $messages = [];
            foreach (Validator::make($data, $rules)->errors()->messages() as $field => $fieldMessages) {
                foreach ($fieldMessages as $message) {
                    $messages[] = "{$field}: {$message}";
                }
            }
            $key = $handler->naturalKey($data);
            if (isset($firstLine[$key])) {
                $messages[] = "This is the same entry as line {$firstLine[$key]}.";
            } else {
                $firstLine[$key] = $line['line'];
            }

            if ($messages === []) {
                $entries[] = $data;
            } else {
                $bad[] = ['line' => $line['line'], 'messages' => $messages];
            }
        }

        if ($bad !== []) {
            throw new RuleSetImportFailed(
                count($bad).' line(s) of the file have problems; nothing was written.',
                array_slice($bad, 0, RuleSetImportFailed::LISTED),
                count($bad),
            );
        }

        return $entries;
    }

    /** The version $set is compared with in its diff (see diff()). */
    private function comparedWith(RuleSet $set): ?RuleSet
    {
        if ($set->status === RuleSetStatus::Draft || $set->status === RuleSetStatus::InReview) {
            return RuleSet::query()->where('kind', $set->kind->value)->where('status', RuleSetStatus::Active->value)->first();
        }

        // The published version before this one: earlier published_at, or the same instant and a lower number.
        return RuleSet::query()
            ->where('kind', $set->kind->value)
            ->whereKeyNot($set->id)
            ->whereIn('status', [RuleSetStatus::Active->value, RuleSetStatus::Retired->value])
            ->where(function ($query) use ($set): void {
                $at = $set->published_at?->format('Y-m-d H:i:s.uP');
                $query->where('published_at', '<', $at)
                    ->orWhere(fn ($same) => $same->where('published_at', $at)->where('version_no', '<', $set->version_no));
            })
            ->orderByDesc('published_at')
            ->orderByDesc('version_no')
            ->first();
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

    /**
     * Who is changing rule data: refused without a signed-in user (or the console system path), then without
     * admin.clinical_rules.manage unless on the system path (decision 14).
     *
     * @throws AuthorizationException
     */
    private function authorise(): string
    {
        $actorId = $this->actorId();
        if (! $this->asSystem && ! Gate::allows(self::MANAGE)) {
            throw new AuthorizationException('Changing rule data needs the permission '.self::MANAGE.'.');
        }

        return $actorId;
    }

    private function actorId(): string
    {
        $id = Auth::id();
        if ($this->asSystem) {
            $request = $this->app->bound('request') ? $this->app->make('request') : null;
            if (! $this->app->runningInConsole() || ($request instanceof Request && MarkHttpRequest::isMarked($request))) {
                throw new LogicException('Rule data is changed as the system only from the console (sample:seed), never during an HTTP request.');
            }

            return is_string($id) ? $id : SystemActor::ID;
        }

        return is_string($id) ? $id : throw new LogicException('Rule data is changed by a signed-in user only.');
    }
}
