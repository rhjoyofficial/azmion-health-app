<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\ConsentDocument;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Daily (plan-WP-08 decision 25): the repair of a lost PublishConsentVersionJob. Active patient accounts that are not
 * flagged although their own consent to a required sign-up text is not its published version are flagged, so FR-ACC-08
 * holds whatever happened to the queue. Reads and writes in steps of 1,000; a second run finds nobody. While no required
 * text is published there is nothing to agree to, so nobody is asked.
 */
final class ConsentVersionCheckJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 1000;

    public function handle(): void
    {
        $required = ConsentDocument::query()->whereIn('key', ConsentStatus::SIGN_UP_KEYS)->where('audience', 'patient')
            ->where('status', 'published')->where('is_required', true)->distinct()->pluck('version', 'key');
        if ($required->isEmpty()) {
            return;
        }

        User::query()->toBase()->select('id')->where('account_kind', 'patient')->where('status', 'active')->where('consent_check_due', false)
            ->chunkById(self::AT_ONCE, function ($rows) use ($required): void {
                $ids = $rows->pluck('id')->all();
                foreach ($required as $key => $version) {
                    $current = DB::table('persons')->join('consent_current', 'consent_current.person_id', '=', 'persons.id')
                        ->whereIn('persons.user_id', $ids)->whereNull('persons.deleted_at')
                        ->where('consent_current.key', $key)->whereNull('consent_current.purpose')
                        ->where('consent_current.action', 'given')->where('consent_current.version', '>=', $version)
                        ->pluck('persons.user_id')->all();
                    $due = array_values(array_diff($ids, $current));
                    if ($due !== []) {
                        User::query()->toBase()->whereIn('id', $due)->update(['consent_check_due' => true]);
                    }
                }
            });
    }
}
