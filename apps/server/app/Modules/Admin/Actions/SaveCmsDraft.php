<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Content\CmsBlockProblem;
use App\Core\Content\CmsBlocks;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * "Save draft" and "Restore" (plan-WP-09 decision 40). Versions never change: every save writes version n+1 of the
 * version the page showed (`basedOnVersion`). A save from an older page is stale_write, and two saves of the same next
 * version are held by the database itself: the UNIQUE (entry_id, version) lets one through and the other is answered
 * stale_write (no lock taken). A save never writes the entry row, so the row version of the entry (and an open order
 * field) stays as it was. The blocks are checked by CmsBlocks (decision 39) with Admin's LiveCmsImage rule, and the
 * normal form is what is stored. Restore copies an old version of the same entry into a new one as it was.
 */
final class SaveCmsDraft
{
    private const string VERSION_UNIQUE = 'cms_entry_versions_entry_version_unique';

    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /**
     * @param  array{title: string, summary: string|null, blocks: mixed, seo: array{title: string|null, description: string|null}}  $draft
     *
     * @throws StaleWrite
     * @throws ValidationException on `blocks.<path>`
     * @throws ModelNotFoundException<CmsEntry>
     */
    public function handle(string $entryId, int $basedOnVersion, array $draft, string $userId): CmsEntryVersion
    {
        try {
            $blocks = CmsBlocks::validate($draft['blocks'], fn (string $id): bool => LiveCmsImage::find($id) !== null);
        } catch (CmsBlockProblem $problem) {
            $field = $problem->path === '' ? 'blocks' : 'blocks.'.$problem->path;
            throw ValidationException::withMessages([$field => [Words::get('admin_cms.error.block.'.$problem->reason)]]);
        }

        return $this->write($entryId, $basedOnVersion, 'cms.version_saved', $userId, [
            'title' => $draft['title'],
            'summary' => $draft['summary'],
            'blocks' => $blocks,
            'seo' => ['title' => $draft['seo']['title'], 'description' => $draft['seo']['description']],
        ]);
    }

    /**
     * Copies version $versionId of the entry into version n+1.
     *
     * @throws StaleWrite
     * @throws ModelNotFoundException<CmsEntryVersion>
     */
    public function restore(string $entryId, string $versionId, string $userId): CmsEntryVersion
    {
        $old = CmsEntryVersion::query()->where('entry_id', $entryId)->whereKey($versionId)->firstOrFail();
        $newest = (int) CmsEntryVersion::query()->where('entry_id', $entryId)->max('version');

        return $this->write($entryId, $newest, 'cms.version_restored', $userId, [
            'title' => $old->title,
            'summary' => $old->summary,
            'blocks' => $old->blocks,
            'seo' => $old->seo ?? ['title' => null, 'description' => null],
        ], restoredFrom: $old->version);
    }

    /**
     * @param  array{title: mixed, summary: mixed, blocks: mixed, seo: mixed}  $content
     */
    private function write(string $entryId, int $basedOnVersion, string $action, string $userId, array $content, ?int $restoredFrom = null): CmsEntryVersion
    {
        try {
            return CmsTransaction::run(function () use ($entryId, $basedOnVersion, $action, $userId, $content, $restoredFrom): CmsEntryVersion {
                $entry = CmsEntry::query()->findOrFail($entryId);
                $newest = (int) CmsEntryVersion::query()->where('entry_id', $entry->id)->max('version');
                if ($basedOnVersion !== $newest) {
                    throw new StaleWrite;
                }

                $now = $this->clock->now();
                $version = CmsEntryVersion::query()->create([
                    'entry_id' => $entry->id,
                    'version' => $newest + 1,
                    ...$content,
                    'edited_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->audit->audit($action, $entry, ['version_no' => $newest], array_filter([
                    'version_no' => $version->version, 'title' => $version->title, 'restored_from' => $restoredFrom,
                ], fn (mixed $value): bool => $value !== null));

                return $version;
            });
        } catch (QueryException $e) {
            // The other save of the same next version committed first (decision 40).
            if ((string) $e->getCode() === '23505' && str_contains($e->getMessage(), self::VERSION_UNIQUE)) {
                throw new StaleWrite;
            }

            throw $e;
        }
    }
}
