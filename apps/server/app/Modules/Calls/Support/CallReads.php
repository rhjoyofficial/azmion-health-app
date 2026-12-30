<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;

/**
 * "Who saw my data" for what stands beside a call (spec/03 section 8.7). The page asks for the lines again and again, so the same doctor is
 * written once in a quarter of an hour for a consult; the opening of the page counts as such a line. The server decides that from the log
 * itself: nothing the browser sends can keep a reading out. The side of the patient reads its own, and a guest came by its invitation.
 */
final class CallReads
{
    private const int ONE_LOOK_MINUTES = 15;

    public function __construct(private readonly AccessLogger $access, private readonly Clock $clock) {}

    public function log(User $reader, Consult $consult, CallRole $role): void
    {
        if ($role !== CallRole::Doctor) {
            return;
        }
        $isKnown = DB::table('access_logs')->where('person_id', $consult->person_id)
            ->where('occurred_at', '>', $this->clock->now()->subMinutes(self::ONE_LOOK_MINUTES)->format('Y-m-d H:i:s.uP'))
            ->where('user_id', $reader->id)->where('basis', AccessBasis::Consult->value)
            ->where('subject_type', $consult->getTable())->where('subject_id', $consult->id)->exists();
        if (! $isKnown) {
            $this->access->log($consult->person_id, $consult, AccessBasis::Consult);
        }
    }
}
