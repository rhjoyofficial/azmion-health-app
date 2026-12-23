<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Daily at 06:00 Dhaka (plan-WP-08 decision 38): a dependant who has reached the age may have their own account. It marks the
 * offer once and tells every manager who can sign in; the family page shows it from then on. It gives nobody anything:
 * a manager starts the move. A child whose deletion is asked for is left alone, and one nobody can answer for now is not
 * marked, so that the offer comes on the first day somebody can read it.
 */
final class OwnAccountAgeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds between the tries (spec/01 section 7) */
    public array $backoff = [60, 300, 900];

    private const int AT_ONCE = 200;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(PersonGuard $guard, Families $families, BirthDate $age, SettingsService $settings, Clock $clock): void
    {
        // A day more than needed: BirthDate knows the Dhaka day and 29 February, and decides below.
        $latest = $clock->now()->addDay()->subYears($settings->int('accounts.own_account_age'))->format('Y-m-d');
        $people = Person::query()->open()->whereNull('user_id')->whereNull('own_account_offer_at')->where('birth_date', '<=', $latest)
            ->whereIn('id', FamilyMember::query()->select('person_id')->where('member_role', 'dependant')->whereNull('left_at'))
            ->whereNotIn('id', DataRightsRequest::query()->select('person_id')->where('type', 'deletion')->whereIn('status', DataRequests::LIVE));

        foreach ($people->select('id')->lazyById(self::AT_ONCE) as $found) {
            try {
                DB::transaction(function () use ($found, $guard, $families, $age, $clock): void {
                    $person = $guard->lock($found->id);
                    $managers = $families->managersOf($person);
                    if ($person->user_id !== null || $person->own_account_offer_at !== null || $person->birth_date === null || ! $age->hasOwnAccountAge($person->birth_date)
                        || $managers === [] || ! Person::query()->open()->whereKey($person->id)->exists() || $this->isAskedToBeDeleted($person->id)) {
                        return;
                    }
                    $now = $clock->now();
                    $person->forceFill(['own_account_offer_at' => $now, 'updated_at' => $now])->save();
                    foreach ($managers as $manager) {
                        AccountNotices::sendAfterCommit($manager, 'accounts.own_account_offer', ['name' => $person->display_name], personId: $person->id);
                    }
                }, 2);
            } catch (Throwable $failed) {
                // Without its mark this person comes again tomorrow; those behind them do not wait for it.
                report($failed);
            }
        }
    }

    private function isAskedToBeDeleted(string $personId): bool
    {
        return DataRightsRequest::query()->where('person_id', $personId)->where('type', 'deletion')->whereIn('status', DataRequests::LIVE)->exists();
    }
}
