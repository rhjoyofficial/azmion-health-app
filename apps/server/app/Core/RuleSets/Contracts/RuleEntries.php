<?php

declare(strict_types=1);

namespace App\Core\RuleSets\Contracts;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;

/**
 * The entries of ONE rule-set kind (plan-WP-09 decision 19). The module that owns the entry table registers one
 * handler with the tag from its own provider, and the Admin controllers reach it only through
 * `RuleSetService::entries($kind)` (no handler for a kind = 404):
 *
 *   $this->app->singleton(HelplineEntries::class);
 *   $this->app->tag([HelplineEntries::class], RuleSetService::ENTRY_HANDLERS);
 *
 * Every write takes the draft's row first (FOR UPDATE), then checks it is a `draft` of this kind; the database
 * refuses anything else anyway (the WP-04 entry guard). Entries are never written into a version that is not a
 * draft, so a published version cannot change.
 */
interface RuleEntries
{
    /** The kind this handler owns. */
    public function kind(): RuleSetKind;

    /**
     * The columns of an entry, in order: the table on screen and the CSV header (import and export).
     *
     * @return list<string>
     */
    public function columns(): array;

    /**
     * Laravel validation rules for one entry (a form save and every CSV line).
     *
     * @return array<string, mixed>
     */
    public function rules(): array;

    /** @return Paginated<array<string, mixed>> the entries of $set, a page at a time */
    public function list(RuleSet $set, ListQuery $query): Paginated;

    /**
     * Add ($entryId null) or change one entry of the draft. Returns the entry's id.
     *
     * @param  array<string, mixed>  $data  validated by rules()
     */
    public function write(RuleSet $draft, ?string $entryId, array $data): string;

    public function delete(RuleSet $draft, string $entryId): void;

    /** @param  list<string>  $ids  every entry id of the draft, in the new order */
    public function reorder(RuleSet $draft, array $ids): void;

    /** Copy every entry of $from into the new draft $to (a new version starts as a copy of the active one). */
    public function copy(RuleSet $from, RuleSet $to): void;

    /**
     * What makes an entry the same entry in two versions, for the diff (for example the generic name and list tag).
     *
     * @param  array<string, mixed>  $entry
     */
    public function naturalKey(array $entry): string;

    /**
     * The problems that stop $set going live, in plain words (empty = it may be published). Runs after the set's row
     * is held (decision 17); the database checks the floor again (`rule_sets_publish_guard`).
     *
     * @return list<string>
     */
    public function validateForPublish(RuleSet $set): array;
}
