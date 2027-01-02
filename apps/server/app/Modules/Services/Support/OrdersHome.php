<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Settings\SettingsService;
use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;

/** The way to the orders at a lab or a pharmacy, on the home page (PA-15, WP-26): while one of the kinds is switched on. */
final readonly class OrdersHome implements HomePart
{
    public function __construct(private PersonGuard $guard, private SettingsService $settings) {}

    public function for(HomeAsk $ask): array
    {
        return [self::WAYS => fn (): array => $ask->viewer->can(ServicePermissions::PLACE) && $this->settings->list('services.enabled_kinds') !== []
            && ! in_array($this->guard->basisOf($ask->viewer, $ask->personId, Scope::Bookings), [null, PersonBasis::Shared], true)
            ? ['orders' => "/app/people/{$ask->personId}/orders"] : []];
    }
}
