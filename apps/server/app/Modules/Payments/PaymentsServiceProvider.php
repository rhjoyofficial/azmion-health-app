<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Policies\DoctorFeeOfferPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The Payments module's provider (plan-WP-11 piece 1K-b). Group C of WP-11 adds one line to register(): the reader behind
 * Contracts\FeeLookup. Until then nothing is bound, so whoever asks for a price stops with an error and shows none.
 */
final class PaymentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(DoctorFeeOffer::class, DoctorFeeOfferPolicy::class);
    }
}
