<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;

/**
 * Writes the sign-up and re-consent ticks (FR-ACC-06, 08, plan-WP-07 decisions 33, 36): one append-only
 * `consent_records` row per sign-up document, `given` or `withdrawn`, method `in_app_tick`, pinned to the exact
 * document the page showed (the version the browser sends must be the current one, so a person never agrees to a
 * text they did not see). The required tick refused = 422 `consent_required`. Clears `users.consent_check_due`.
 */
final class RecordConsentTicks
{
    public function __construct(
        private readonly ConsentStatus $status,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $ticks  document key => bool
     * @param  array<string, mixed>  $versions  document key => the version the page showed
     * @param  'signup'|'reconsent'  $context
     *
     * @throws AuthProblem consent_required
     */
    public function handle(User $user, string $personId, array $ticks, array $versions, string $context, ?string $deviceSessionId): void
    {
        $current = $this->status->current($user->locale);
        if ($current->isEmpty()) {
            throw new AuthProblem('consent_required', 422);
        }
        // A document the page did not show (an optional one already accepted at its latest version) is left as it is.
        $current = $current->filter(fn (ConsentDocument $doc, string $key): bool => $doc->is_required || array_key_exists($key, $versions));
        foreach ($current as $key => $doc) {
            if ((int) ($versions[$key] ?? 0) !== $doc->version || ($doc->is_required && ($ticks[$key] ?? false) !== true)) {
                throw new AuthProblem('consent_required', 422);
            }
        }

        DB::transaction(function () use ($user, $personId, $ticks, $current, $context, $deviceSessionId): void {
            $now = $this->clock->now();
            foreach ($current as $key => $doc) {
                $record = new ConsentRecord;
                $record->forceFill([
                    'person_id' => $personId,
                    'given_by_user_id' => $user->id,
                    'method' => 'in_app_tick',
                    'purpose' => null,
                    'consent_document_id' => $doc->getKey(),
                    'action' => ($ticks[$key] ?? false) === true ? 'given' : 'withdrawn',
                    'context' => $context,
                    'device_session_id' => $deviceSessionId,
                    'recorded_at' => $now,
                ])->save();
                $this->audit->audit('consent.recorded', $record, after: [
                    'key' => $key, 'version' => $doc->version, 'action' => $record->getAttribute('action'), 'context' => $context,
                ]);
            }
            DB::table('users')->where('id', $user->id)->update(['consent_check_due' => false, 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
        });
    }
}
