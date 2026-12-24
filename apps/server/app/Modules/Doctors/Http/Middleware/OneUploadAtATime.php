<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Middleware;

use App\Models\User;
use App\Modules\Doctors\Support\DoctorProblem;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * One upload at a time for a person, whatever browser or phone it comes from. Checking a file can hold a web worker for
 * seconds, and `throttle:upload` counts uploads per hour, not at the same moment. Put it last on the route, with the
 * field of the form that shows the words: `OneUploadAtATime::class.':files'`.
 *
 * The second one gets 409 `upload_running`, as Idempotency answers a request that still runs: it broke no limit, and the
 * same upload goes through once the first is done. 429 stays the answer of a counted limit with a known time to wait.
 */
final class OneUploadAtATime
{
    /** The lock ends by itself, so a worker that died holds nobody up for longer. Far above what one upload takes. */
    public const int SECONDS = 120;

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws DoctorProblem 409 `upload_running`
     */
    public function handle(Request $request, Closure $next, string $field): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        // Only the holder can release it: an upload that outlived its lock never frees the next one.
        $lock = Cache::lock('doctors.upload:'.$user->id, self::SECONDS);
        if (! $lock->get()) {
            throw new DoctorProblem('upload_running', 409, $field, 'doctors');
        }
        try {
            return $next($request);
        } finally {
            $lock->release();
        }
    }
}
