<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Policies\DoctorFeeOfferPolicy;
use App\Modules\Payments\Support\DatabaseFeeLookup;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The Payments module's provider (plan-WP-11 piece 1K-b, group C).
 */
final class PaymentsServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        FeeLookup::class => DatabaseFeeLookup::class,
    ];

    public function boot(): void
    {
        Gate::policy(DoctorFeeOffer::class, DoctorFeeOfferPolicy::class);
    }
}
