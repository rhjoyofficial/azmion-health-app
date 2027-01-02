<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use App\Modules\Booking\Contracts\ReviewDoor;
use App\Modules\Support\Actions\Reviews\GiveFeedback;
use App\Modules\Support\Models\Review;
use Illuminate\Support\Facades\DB;
use stdClass;

/** From the page of a booking to the review of its consult, and to the doctor's own note (plan-WP-15 decisions 35 and 37). */
final class WayToReview implements ReviewDoor
{
    public function __construct(private readonly ReviewSide $side, private readonly GiveFeedback $feedback) {}

    public function forPatient(User $viewer, string $bookingId): ?string
    {
        $consult = self::closed($bookingId);
        if ($consult === null || ! $viewer->can(SupportPermissions::RATINGS_GIVE)) {
            return null;
        }
        $isThere = Review::query()->where('consult_id', $consult->id)->where('author_side', 'patient')->exists();
        $shows = $this->side->mayGive($viewer, $consult->person_id, $consult->id) && ($isThere || $this->side->hindrance($viewer, $consult) === null);

        return $shows ? "/app/consults/{$consult->id}/review" : null;
    }

    public function forDoctor(User $doctor, string $bookingId): ?array
    {
        $consult = self::closed($bookingId);
        $state = $consult === null || ! $doctor->can(SupportPermissions::RATINGS_GIVE) ? null : $this->feedback->stateOf($doctor, $consult->id);

        return $consult === null || $state === null ? null : ['isSent' => $state === 'sent', 'url' => "/console/consults/{$consult->id}/feedback"];
    }

    private static function closed(string $bookingId): ?stdClass
    {
        return DB::table('consults')->where('booking_id', $bookingId)->where('status', 'closed')
            ->first(['id', 'person_id', 'doctor_id', 'status', 'close_kind', 'started_at', 'ended_at', 'closed_at']);
    }
}
