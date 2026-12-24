<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Content\CmsBlocks;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use App\Modules\Admin\Support\CmsTransaction;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Publish now" and "Publish on" (plan-WP-09 decisions 41, 43 and 44).
 *
 * Now: the version becomes the published one at the Clock's time, and the same UPDATE clears any schedule (a newer
 * human action wins over a due schedule, review R21). On: the version and its time are saved as the schedule; the
 * reader serves it from its minute and PromoteScheduledCms folds it in later. The time is in the future (checked by
 * the request and again here).
 *
 * Only the newest version goes online: the page always offers that one, so an older one comes from a page that somebody
 * else's save has overtaken, and it is refused as stale_write. An old text comes back through "Restore", as a new version.
 *
 * Legal texts (decision 43): the flag is a column of the entry, so a publish of a legal entry sets it again in the same
 * UPDATE, unless the publisher asks "Publish as final" (`asFinal`), which needs `settings.edit` (ADM) and a fresh
 * step-up; then a publish now clears it, and a schedule leaves it as it is. A schedule by anyone else sets it at once.
 *
 * Pictures (decision 44): the entry is locked first, then every picture the version names (FOR SHARE, the order the
 * delete of a picture locks in), and each must still be a live original, else 422 image_deleted.
 */
final class PublishCmsVersion
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly StepUpGate $stepUp,
    ) {}

    /**
     * @throws ValidationException on `versionId` or `scheduledFor`
     * @throws StaleWrite when a newer version was saved
     * @throws CmsRefused image_deleted
     * @throws AuthorizationException when asFinal is asked without settings.edit
     * @throws AuthProblem step_up_required when asFinal is asked without a fresh step-up
     * @throws ModelNotFoundException<CmsEntry>
     */
    public function handle(string $entryId, string $versionId, ?CarbonImmutable $scheduledFor = null, bool $asFinal = false): void
    {
        if ($asFinal) {
            if (! Gate::allows('settings.edit')) {
                throw new AuthorizationException;
            }
            if (! $this->stepUp->isFresh()) {
                throw AuthProblem::stepUpRequired();
            }
        }

        CmsTransaction::run(function () use ($entryId, $versionId, $scheduledFor, $asFinal): void {
            $now = $this->clock->now();
            if ($scheduledFor !== null && $scheduledFor->lessThanOrEqualTo($now)) {
                throw ValidationException::withMessages(['scheduledFor' => [Words::get('admin_cms.error.schedule_past')]]);
            }

            $entry = CmsEntry::query()->whereKey($entryId)->lockForUpdate()->firstOrFail();
            $version = CmsEntryVersion::query()->where('entry_id', $entry->id)->whereKey(strtolower($versionId))->first();
            if ($version === null) {
                throw ValidationException::withMessages(['versionId' => [Words::get('admin_cms.error.version_unknown')]]);
            }
            if (CmsEntryVersion::query()->where('entry_id', $entry->id)->where('version', '>', $version->version)->exists()) {
                throw new StaleWrite;
            }
            $this->checkPictures($version);

            $legalDraft = $entry->kind === 'legal' ? ! $asFinal : false;
            $before = $this->trail($entry);
            if ($scheduledFor === null) {
                DB::table('cms_entries')->where('id', $entry->id)->update([
                    'status' => 'published',
                    'published_version_id' => $version->id,
                    'published_at' => $now->format('Y-m-d H:i:s.uP'),
                    'scheduled_version_id' => null,
                    'scheduled_for' => null,
                    'is_legal_draft' => $legalDraft,
                ]);
            } else {
                DB::table('cms_entries')->where('id', $entry->id)->update([
                    'scheduled_version_id' => $version->id,
                    'scheduled_for' => $scheduledFor->format('Y-m-d H:i:s.uP'),
                    // A final schedule leaves the flag of the text live now as it is.
                    'is_legal_draft' => $entry->kind === 'legal' && $asFinal ? $entry->is_legal_draft : $legalDraft,
                ]);
            }

            $entry->refresh();
            $this->audit->audit($scheduledFor === null ? 'cms.published' : 'cms.scheduled', $entry, $before, [
                ...$this->trail($entry), 'version_no' => $version->version, 'as_final' => $asFinal,
            ]);
        });
    }

    /** Every picture the version names, locked FOR SHARE in id order, must still be a live original. */
    private function checkPictures(CmsEntryVersion $version): void
    {
        $ids = CmsBlocks::imageIds($version->blocks);
        if ($ids === []) {
            return;
        }
        sort($ids);
        DB::table('files')->whereIn('id', $ids)->orderBy('id')->sharedLock()->pluck('id');
        foreach ($ids as $id) {
            if (LiveCmsImage::find($id) === null) {
                throw CmsRefused::imageDeleted();
            }
        }
    }

    /** @return array<string, mixed> */
    private function trail(CmsEntry $entry): array
    {
        return [
            'status' => $entry->status,
            'published_version_id' => $entry->published_version_id,
            'scheduled_version_id' => $entry->scheduled_version_id,
            'scheduled_for' => $entry->scheduled_for === null ? null : DhakaTime::toDhaka($entry->scheduled_for)->toIso8601String(),
            'is_legal_draft' => $entry->is_legal_draft,
        ];
    }
}
