<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Models\User;
use App\Modules\Calls\Models\Consult;
use Illuminate\Contracts\Container\Container;

/** Every address the writing page opens or posts to (types/prescriptions-pages.d.ts, RxActions). The page builds none itself. */
final readonly class RxAddresses
{
    public function __construct(private Container $app) {}

    /** @return array<string, mixed> */
    public function page(User $doctor, Consult $consult): array
    {
        $here = ['consult' => $consult->id];

        return [
            'actions' => [
                'page' => route('console.consults.prescription.show', $here, false),
                'save' => route('console.consults.prescription.save', $here, false),
                'preview' => route('console.consults.prescription.preview', $here, false),
                'allergy' => route('console.consults.prescription.allergies', $here, false),
                'close' => route('console.consults.close', $here, false),
                'search' => route('console.medicines.search', absolute: false),
                'back' => route('console.bookings.show', ['booking' => $consult->booking_id], false),
            ],
            'ownStepUp' => $this->app->bound(AdminSurfacePrompts::class) ? $this->app->make(AdminSurfacePrompts::class)->stepUpOf($doctor) : null,
        ];
    }

    /** @return array{sign: string, change: string, cancel: string} */
    public static function of(string $prescriptionId): array
    {
        $it = ['prescription' => $prescriptionId];

        return [
            'sign' => route('console.prescriptions.sign', $it, false),
            'change' => route('console.prescriptions.change', $it, false),
            'cancel' => route('console.prescriptions.cancel', $it, false),
        ];
    }
}
