<?php

declare(strict_types=1);

namespace App\Modules\Vault\DataRights;

use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\ItemTombstone;
use Illuminate\Support\Facades\DB;

/**
 * `vault.items` (plan-WP-18 decisions 51 to 53): the health records of a person, in the copy of their data (VaultCopy) and at
 * the end of a deletion.
 *
 * The erasure has one rule: what the person gave us goes; what a doctor or a lab made, or rested a decision on, stays
 * restricted until retention. It runs once, inside RunDeletion, which holds the row of the person and has asked for a legal
 * hold; the account is still switched off, so this one path does not ask MayDestroy: it would never erase. It deletes no file
 * itself: DeleteErasedFilesJob does after the commit, and what that job leaves is found by the hourly jobs of the Vault.
 */
final class VaultSection implements PersonDataSection
{
    public const string KEY = 'vault.items';

    private const string CLINICAL = 'kept restricted under the tombstone, BR-13, plan-WP-18 decision 52';

    private const string NAMED = 'another record names them: it decides how long they stay, plan-WP-18 decision 52';

    public function __construct(
        private readonly VaultCopy $copy,
        private readonly FilesPointedAt $references,
        private readonly Clock $clock,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['vault_items', 'observations', 'timeline_entries', 'files', 'upload_sessions'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $this->copy->write(self::KEY, $personId, $bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        // A reference to files that nobody knows stops the erasure before it has written anything.
        $this->references->compare();
        $report = new ErasureReport;
        $this->uploads($personId, $ctx, $report);
        $buried = $this->papers($personId, $ctx, $report);
        $values = $this->values($personId, $ctx, $buried, $report);
        $this->timeline($personId, $ctx, $buried, $values, $report);
        $this->files($personId, $buried, $report);

        return $report;
    }

    /**
     * Every upload of the person, and the ones this login left unsaved in the vault of somebody else. The files of those are
     * not ours to hand over: the sweep finds them, and asks for a legal hold on the person they belong to.
     */
    private function uploads(string $personId, ErasureContext $ctx, ErasureReport $report): void
    {
        // Held first: a page that arrives now must not lose its upload between the two deletes.
        $held = DB::select('UPDATE upload_sessions SET updated_at = updated_at WHERE person_id = ? OR (user_id = ? AND vault_item_id IS NULL) RETURNING id', [$personId, $ctx->userId]);
        $ids = PgArray::literal(self::ids($held));
        // The pages of a saved paper stay with the paper (ON DELETE SET NULL).
        ErasureLog::delete($ctx, 'vault_item_pages', 'DELETE FROM vault_item_pages WHERE upload_session_id = ANY (?::uuid[]) AND vault_item_id IS NULL RETURNING id', [$ids]);
        $report->deleted('upload_sessions', ErasureLog::delete($ctx, 'upload_sessions', 'DELETE FROM upload_sessions WHERE id = ANY (?::uuid[]) RETURNING id', [$ids]));
    }

    /** @return list<string> the papers that are only a tombstone now */
    private function papers(string $personId, ErasureContext $ctx, ErasureReport $report): array
    {
        $now = $this->clock->now();
        $buried = [];
        foreach (ItemTombstone::free(VaultItem::query())->where('vault_items.person_id', $personId)->orderBy('vault_items.id')->get() as $item) {
            ItemTombstone::bury($item, $now);
            $buried[] = $item->id;
        }
        ErasureLog::write($ctx, 'vault_items', $buried, 'anonymised');
        $report->anonymised('vault_items', count($buried), ['title', 'files'])
            ->kept('vault_items', VaultItem::query()->where('person_id', $personId)->whereNull('purged_at')->whereNotIn('id', $buried)->count(), self::CLINICAL);

        return $buried;
    }

    /**
     * What the person's side typed, and what the machine read out of a paper that is empty now or was before. A value a doctor
     * was alerted by stays, the first one of an alert and those that joined it.
     *
     * @param  list<string>  $buried
     * @return list<string> the values that are gone
     */
    private function values(string $personId, ErasureContext $ctx, array $buried, ErasureReport $report): array
    {
        $gone = self::ids(DB::select("DELETE FROM observations WHERE person_id = ?
            AND (source IN ('report', 'wellness') OR (source = 'ocr' AND EXISTS (SELECT 1 FROM vault_items paper
                WHERE paper.id = observations.vault_item_id AND (paper.id = ANY (?::uuid[]) OR paper.purged_at IS NOT NULL))))
            AND folded_into_alert_id IS NULL AND NOT EXISTS (SELECT 1 FROM critical_alerts WHERE critical_alerts.observation_id = observations.id) RETURNING id", [$personId, PgArray::literal($buried)]));
        ErasureLog::write($ctx, 'observations', $gone, 'deleted');
        $kept = Observation::query()->where('person_id', $personId);
        $report->deleted('observations', count($gone))
            ->kept('observations', $kept->count(), self::CLINICAL)
            ->kept('critical_alerts', CriticalAlert::query()->whereIn('observation_id', $kept->select('id'))->count(), self::CLINICAL);

        return $gone;
    }

    /**
     * @param  list<string>  $papers
     * @param  list<string>  $values
     */
    private function timeline(string $personId, ErasureContext $ctx, array $papers, array $values, ErasureReport $report): void
    {
        $report->deleted('timeline_entries', ErasureLog::delete($ctx, 'timeline_entries', "DELETE FROM timeline_entries WHERE person_id = ?
            AND ((ref_type = 'vault_item' AND ref_id = ANY (?::uuid[])) OR (ref_type = 'observation' AND ref_id = ANY (?::uuid[]))) RETURNING id",
            [$personId, PgArray::literal($papers), PgArray::literal($values)]))
            ->kept('timeline_entries', TimelineEntry::query()->where('person_id', $personId)->count(), self::CLINICAL);
    }

    /**
     * Found by their owner and not through the papers, so a page that never got its row goes too.
     *
     * @param  list<string>  $buried
     */
    private function files(string $personId, array $buried, ErasureReport $report): void
    {
        $files = array_values(StoredFile::query()->where('owner_person_id', $personId)->where('bucket', Bucket::Vault->value)->whereNull('deleted_at')->orderBy('id')->pluck('id')->all());
        $kept = $this->references->among($files, except: [
            'vault_items' => $buried,
            'vault_item_pages' => array_values(VaultItemPage::query()->whereIn('vault_item_id', $buried)->pluck('id')->all()),
        ]);
        // The row of a file stays after its bytes are gone, so its name goes now: of our files, and of any that is deleted
        // already. A living file in another bucket belongs to the section of its module.
        DB::update("UPDATE files SET original_name_enc = NULL, updated_at = ? WHERE owner_person_id = ? AND original_name_enc IS NOT NULL
            AND (deleted_at IS NOT NULL OR (bucket = 'vault' AND id <> ALL (?::uuid[])))", [$this->clock->now()->format('Y-m-d H:i:s.uP'), $personId, PgArray::literal($kept)]);
        $report->kept('files', count($kept), self::NAMED)->files(array_values(array_diff($files, $kept)));
    }

    /**
     * @param  array<mixed>  $rows
     * @return list<string>
     */
    private static function ids(array $rows): array
    {
        return array_values(array_map(fn (mixed $row): string => (string) data_get($row, 'id'), $rows));
    }
}
