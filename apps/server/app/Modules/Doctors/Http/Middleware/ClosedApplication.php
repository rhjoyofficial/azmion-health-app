<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Middleware;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Support\ApplicationWindow;
use App\Modules\Doctors\Support\OwnDoctor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the forms of the own application: an old tab, sent after the application was handed in elsewhere, brings the doctor to
 * the page that says where it stands, with one sentence instead of a bare 404 (as BackToList does for the lists of a
 * family). It reads the finished answer, so it opens nothing. Everything else keeps its 404: an application that is still
 * open, a login without one, and whoever does not come from a page of ours.
 */
final class ClosedApplication
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly ApplicationWindow $window,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $answer = $next($request);
        $user = $request->user();
        if ($answer->getStatusCode() !== 404 || $request->header('X-Inertia') === null || ! $user instanceof User) {
            return $answer;
        }

        $doctor = $this->own->of($user);

        return $doctor === null || $this->window->isEditable($doctor) ? $answer
            : redirect()->to(PublicUrl::to('/console/application'), 303)->withErrors(['form' => Words::get('doctors.problem.application_not_open')]);
    }
}
