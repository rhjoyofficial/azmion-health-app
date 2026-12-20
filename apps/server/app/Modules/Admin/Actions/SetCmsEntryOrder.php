<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The order on the website (plan-WP-09 decision 42a, handed over by plan-WP-10): one number, 0 to 9999, written on
 * every language row of the same (kind, slug) in one transaction, so the bn and en lists never disagree. The rows are
 * locked in id order first (two saves from the bn and the en row then wait for each other, never deadlock); the row
 * version of the row the page showed is checked (decision 53, held by the database); each row written gets a new
 * one. No reason and no step-up (it changes order, not content). One audit row, on the row the page showed.
 */
final class SetCmsEntryOrder
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @throws StaleWrite
     * @throws ModelNotFoundException<CmsEntry>
     */
    public function handle(string $entryId, int $sort, ?string $version): void
    {
        CmsTransaction::run(function () use ($entryId, $sort, $version): void {
            $shown = CmsEntry::query()->findOrFail($entryId);
            $ids = DB::table('cms_entries')
                ->where('kind', $shown->kind)
                ->where('slug', $shown->slug)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            ETag::check('cms_entries', $shown->id, $version);

            DB::table('cms_entries')->whereIn('id', $ids)->update(['sort' => $sort]);
            foreach ($ids as $id) {
                ETag::touch('cms_entries', (string) $id);
            }

            $this->audit->audit('cms.order_set', $shown, ['sort' => $shown->sort], ['sort' => $sort, 'rows' => count($ids)]);
        });
    }
}
