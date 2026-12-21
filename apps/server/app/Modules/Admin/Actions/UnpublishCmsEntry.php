<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * "Unpublish" (plan-WP-09 decision 41): the entry is a draft again and its schedule is cleared in the same UPDATE, so
 * nothing of it is live any more and a due schedule cannot bring it back (review R21). The published pointer stays as
 * the record of what was live; the reader never serves it while the status is not `published`. One audit row.
 */
final class UnpublishCmsEntry
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @throws ModelNotFoundException<CmsEntry> */
    public function handle(string $entryId): void
    {
        CmsTransaction::run(function () use ($entryId): void {
            $entry = CmsEntry::query()->whereKey($entryId)->lockForUpdate()->firstOrFail();
            $before = ['status' => $entry->status, 'scheduled_version_id' => $entry->scheduled_version_id];

            DB::table('cms_entries')->where('id', $entry->id)->update([
                'status' => 'draft',
                'scheduled_version_id' => null,
                'scheduled_for' => null,
            ]);

            $this->audit->audit('cms.unpublished', $entry, $before, ['status' => 'draft', 'scheduled_version_id' => null]);
        });
    }
}
