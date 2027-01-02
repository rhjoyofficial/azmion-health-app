<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\AI\Broadcasting\HelperTalkChannel;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Calls\Broadcasting\ConsultChannel;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Broadcast channels: each with its own rule (who may listen) and a line in tests/Feature/Foundation/BroadcastChannelsTest.php.

// plan-WP-15 decision 16: "you have something new", to the login itself and nobody else.
Broadcast::channel('users.{id}', fn (User $user, string $id): bool => $user->status === 'active' && $user->id === strtolower($id));
// plan-WP-16: a call and what is new in it, to whoever may come into it.
Broadcast::channel('consults.{consult}', ConsultChannel::class);

// plan-WP-21: something new stands in a talk with the helper, to the login that writes it.
Broadcast::channel('ai-chat-sessions.{talk}', HelperTalkChannel::class);

// plan-WP-12 decision 44, "a doctor now": something changed in the line for this patient; whoever may open the booking may listen.
Broadcast::channel('bookings.{id}', function (User $user, string $id): bool {
    try {
        return $user->status === 'active' && app(BookingAccess::class)->openAsReader($user, $id)->exists;
    } catch (NotFoundHttpException) {
        return false;
    }
});

// An offer came to this duty doctor or is gone: the doctor alone, while approved.
Broadcast::channel('doctors.{id}', fn (User $user, string $id): bool => $user->status === 'active' && ApprovedDoctor::idOf($user) === strtolower($id));

// plan-WP-19 decision 20, the board: whoever has a seat on this shift while it runs, its supervisor too. The others learn an id and no name.
Broadcast::channel('duty-shifts.{shift}', function (User $user, string $shift): array|false {
    $doctorId = $user->status === 'active' ? ApprovedDoctor::idOf($user) : null;
    $seat = $doctorId === null ? null : app(DutyPost::class)->of($doctorId);

    return $seat !== null && $seat['shiftId'] === strtolower($shift) ? ['id' => $doctorId] : false;
});
