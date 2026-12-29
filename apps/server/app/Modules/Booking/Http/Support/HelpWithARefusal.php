<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Modules\Booking\Http\Resources\HelpAnswer;
use App\Modules\Support\Actions\EmergencyHelp;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Whoever asks about danger signs gets 999 and the helplines, also when the answer is no (plan-WP-12 decision 11, T19): every
 * refusal of POST /danger-checks carries `help`, and so do the "too often" of the public numbers and the danger_check_due of a
 * booking: when no list can be read that is all there is to say. A listener on RequestHandled
 * and no middleware, because the limiter, the sign-in and an unexpected error answer before and outside of any controller.
 *
 * It names the numbers of the country only: a refusal never says where the person lives.
 */
final class HelpWithARefusal
{
    public function handle(RequestHandled $event): void
    {
        /** @var SymfonyResponse $answer the event names Laravel's page answer, but every kind of answer comes by here */
        $answer = $event->response;
        if (! $answer instanceof JsonResponse || ! self::isMeant($event->request, $answer->getStatusCode())) {
            return;
        }
        $body = $answer->getData();
        if (! $body instanceof stdClass || (self::isBooking($event->request, $answer->getStatusCode()) && ($body->code ?? null) !== 'danger_check_due')) {
            return;
        }
        $body->help = self::help();
        $answer->setData($body);
        $answer->headers->set('Cache-Control', 'no-store, private');
    }

    private static function isMeant(Request $request, int $status): bool
    {
        return ($status >= 400 && $request->isMethod('POST') && $request->is('api/v1/danger-checks'))
            || ($status === 429 && $request->is('api/v1/emergency-help', 'api/v1/emergency-help/*'))
            || self::isBooking($request, $status);
    }

    /** A booking that was refused for what was sent; which of its refusals it is stands in the body. */
    private static function isBooking(Request $request, int $status): bool
    {
        return $status === 422 && $request->isMethod('POST') && $request->is('api/v1/bookings');
    }

    /** @return array<string, mixed> 999 stands in the code: it comes also when nothing can be read. */
    private static function help(): array
    {
        try {
            return app(HelpAnswer::class)->of();
        } catch (Throwable $failure) {
            report($failure);

            return ['number' => EmergencyHelp::NUMBER, 'helplines' => [], 'hospitals' => []];
        }
    }
}
