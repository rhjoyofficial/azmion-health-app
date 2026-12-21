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
 *
 * An entry travels in two shapes. CELLS are what the table on screen, the CSV file and the diff hold: one value per
 * column, text as typed, a number as the database stores it, an area as its code, a list as one text. PREPARED values
 * are what prepare() makes of cells (trimmed, empty text as null, lists split, yes/no as true/false); rules() checks
 * prepared values and write() and replace() take them. RuleSetService runs prepare and rules before any write
 * (WP-09 group C added columnTypes, prepare, ordered, rows and replace to the step-1 contract: DEPARTURE C-2).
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
     * The type of each column for the table on screen (types/admin-pages.d.ts RuleEntryColumn), in column order:
     * text, number, bool, enum (with its allowed values) or area (an area code).
     *
     * @return array<string, array{type: 'text'|'number'|'bool'|'enum'|'area', allowed: list<string>|null}>
     */
    public function columnTypes(): array;

    /**
     * Laravel validation rules for one entry of prepared values (a form save, every CSV line, every entry again at
     * publish).
     *
     * @return array<string, mixed>
     */
    public function rules(): array;

    /**
     * The prepared values of one entry from its cells (a form, a CSV line or rows()). Never refuses: a value it cannot
     * read stays as given, so rules() names it.
     *
     * @param  array<string, mixed>  $cells
     * @return array<string, mixed> one value per column
     */
    public function prepare(array $cells): array;

    /** Whether the entries have an order of their own (a sort column); reorder() refuses when not. */
    public function ordered(): bool;

    /** @return Paginated<array<string, mixed>> the entries of $set as cells with their `id` first, a page at a time */
    public function list(RuleSet $set, ListQuery $query): Paginated;

    /**
     * Every entry of $set as cells with its `id` first, in the list's order (the diff, the copy check, the export).
     *
     * @return list<array<string, mixed>>
     */
    public function rows(RuleSet $set): array;

    /**
     * Add ($entryId null) or change one entry of the draft. Returns the entry's id.
     *
     * @param  array<string, mixed>  $data  prepared, validated by rules()
     */
    public function write(RuleSet $draft, ?string $entryId, array $data): string;

    public function delete(RuleSet $draft, string $entryId): void;

    /** @param  list<string>  $ids  every entry id of the draft, in the new order */
    public function reorder(RuleSet $draft, array $ids): void;

    /**
     * Replace every entry of the draft with these (a CSV import, decision 20), in the order given. Returns how many
     * entries were removed. The caller holds the transaction.
     *
     * @param  list<array<string, mixed>>  $entries  prepared, validated by rules(), no natural key twice
     */
    public function replace(RuleSet $draft, array $entries): int;

    /** Copy every entry of $from into the new draft $to (a new version starts as a copy of the active one). */
    public function copy(RuleSet $from, RuleSet $to): void;

    /**
     * What makes an entry the same entry in two versions, for the diff (for example the generic name and list tag).
     * Takes cells or prepared values.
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
