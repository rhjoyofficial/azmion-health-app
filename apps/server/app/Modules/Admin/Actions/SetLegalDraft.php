<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Ui\Words;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Support\CmsTransaction;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The legal-draft flag of a legal text (plan-WP-09 decision 43, FR-WEB-03), with a reason. Setting it is a CMS edit
 * (admin.web_pages.edit, checked by the route). Clearing it tells the public the text is final: that needs
 * `settings.edit` (ADM) and a fresh step-up, checked here. Only a legal entry has the flag. One audit row.
 *
 * The flag belongs to the entry, so a clear covers whatever goes live next. No text may become final that the admin did
 * not see: a clear is refused from a page older than the last publish or schedule (the row version), and while a version
 * waits for its time. Setting the flag is always safe and asks neither.
 */
final class SetLegalDraft
{
    public function __construct(private readonly AuditLogger $audit, private readonly StepUpGate $stepUp) {}

    /**
     * @throws ValidationException on `set` when the entry is not a legal text
     * @throws AuthorizationException when a clear is asked without settings.edit
     * @throws AuthProblem step_up_required when a clear is asked without a fresh step-up
     * @throws StaleWrite when a clear comes from an older page
     * @throws CmsRefused schedule_waiting when a clear is asked while a version waits for its time
     * @throws ModelNotFoundException<CmsEntry>
     */
    public function handle(string $entryId, bool $set, string $reason, ?string $rowVersion = null): void
    {
        CmsTransaction::run(function () use ($entryId, $set, $reason, $rowVersion): void {
            $entry = CmsEntry::query()->whereKey($entryId)->lockForUpdate()->firstOrFail();
            if ($entry->kind !== 'legal') {
                throw ValidationException::withMessages(['set' => [Words::get('admin_cms.error.not_legal')]]);
            }
            if (! $set) {
                if (! Gate::allows('settings.edit')) {
                    throw new AuthorizationException;
                }
                if (! $this->stepUp->isFresh()) {
                    throw AuthProblem::stepUpRequired();
                }
                ETag::check('cms_entries', $entry->id, $rowVersion);
                if ($entry->scheduled_version_id !== null) {
                    throw CmsRefused::scheduleWaiting();
                }
            }

            DB::table('cms_entries')->where('id', $entry->id)->update(['is_legal_draft' => $set]);
            $this->audit->audit($set ? 'cms.legal_draft_set' : 'cms.legal_draft_cleared', $entry,
                ['is_legal_draft' => $entry->is_legal_draft], ['is_legal_draft' => $set], $reason);
        });
    }
}
