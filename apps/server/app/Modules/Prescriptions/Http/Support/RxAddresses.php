<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Models\User;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Prescriptions\Actions\Office\ReadPrivateWarnings;
use Illuminate\Contracts\Container\Container;

/** Every address the writing page opens or posts to (types/prescriptions-pages.d.ts, RxActions). The page builds none itself. */
final readonly class RxAddresses
{
    public function __construct(private Container $app) {}

    /** @return array<string, mixed> */
    public function page(User $doctor, ConsultState $consult): array
    {
        $here = "/console/consults/{$consult->id}/prescription";

        return [
            'actions' => [
                'page' => $here,
                'save' => $here,
                'preview' => "{$here}/preview",
                'allergy' => "{$here}/allergies",
                'close' => "/console/consults/{$consult->id}/close",
                'search' => '/console/medicines',
                'back' => "/console/bookings/{$consult->bookingId}",
            ],
            'ownStepUp' => $this->app->bound(AdminSurfacePrompts::class) ? $this->app->make(AdminSurfacePrompts::class)->stepUpOf($doctor) : null,
        ];
    }

    /**
     * @param  bool  $mayRead  the days of reading are not over
     * @return array{sign: string, change: string, cancel: string, privateWarnings: string|null}
     */
    public static function of(string $prescriptionId, bool $mayRead = true): array
    {
        $it = "/console/prescriptions/{$prescriptionId}";

        return [
            'sign' => "{$it}/sign",
            'change' => "{$it}/change",
            'cancel' => "{$it}/cancel",
            'privateWarnings' => $mayRead && ReadPrivateWarnings::exist($prescriptionId) ? "{$it}/private-warnings" : null,
        ];
    }
}
