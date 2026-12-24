<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Jobs\PublishConsentVersionJob;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentTexts;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Publishes a draft version of a consent text (AD-36, plan-WP-08 decision 25): with a fresh step-up and a reason, both
 * languages at once, only when both are written, and only the words the page showed. ONE transaction retires the
 * published version of the key in both languages and publishes the draft, so there is never a moment without a text or
 * with two (the partial UNIQUEs of migration 003050 hold it too). Two publishes at once: one wins, the other finds no draft any more.
 *
 * After the commit, and only for a sign-up text of patients, everybody is asked again (PublishConsentVersionJob). Any
 * other text applies to new links and memberships and asks nobody.
 */
final class PublishConsentText
{
    public function __construct(
        private readonly ConsentTexts $texts,
        private readonly StepUpGate $stepUp,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string|null  $draftVersion  the version of the two drafts the page showed (ConsentTexts::draftVersion)
     *
     * @throws AuthProblem step_up_required (403)
     * @throws StaleWrite either language was saved since the page was opened: these are not the words that were read
     * @throws AccountsProblem consent_text_frozen (409), consent_text_incomplete (422)
     * @throws NotFoundHttpException no such version
     */
    public function handle(User $actor, string $key, int $version, ?string $draftVersion, string $reason): void
    {
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        DB::transaction(function () use ($actor, $key, $version, $draftVersion, $reason): void {
            $rows = $this->texts->lock($key);
            $drafts = $rows->where('version', $version);
            $draft = $drafts->first() ?? throw new NotFoundHttpException;
            if ($draft->status !== 'draft') {
                throw new AccountsProblem('consent_text_frozen', 409);
            }
            ConsentTexts::assertFresh($drafts, $draftVersion);
            if (! ConsentTexts::complete($drafts)) {
                throw new AccountsProblem('consent_text_incomplete', 422);
            }

            $now = $this->clock->now();
            $retired = $rows->where('status', 'published');
            // The old one first: one published text per key and language, also inside this transaction.
            foreach ($retired as $row) {
                $row->forceFill(['status' => 'retired'])->save();
            }
            foreach ($drafts as $row) {
                $row->forceFill(['status' => 'published', 'published_at' => $now, 'published_by' => $actor->id])->save();
            }
            $this->audit->audit('consent_text.published', $draft,
                before: ['status' => 'draft', ...($retired->isEmpty() ? [] : ['published_version' => $retired->firstOrFail()->version])],
                after: ['status' => 'published', 'published_version' => $version], reason: $reason);

            if ($draft->audience === 'patient' && in_array($key, ConsentStatus::SIGN_UP_KEYS, true)) {
                PublishConsentVersionJob::dispatch($key)->afterCommit();
            }
        }, 2);
    }
}
