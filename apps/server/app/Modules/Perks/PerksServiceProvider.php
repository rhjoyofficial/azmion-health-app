<?php

declare(strict_types=1);

namespace App\Modules\Perks;

use App\Core\Auth\Contracts\InviteDoor;
use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Foundation\Fraud\DeviceLogins;
use App\Modules\Foundation\Fraud\FraudRule;
use App\Modules\Payments\Contracts\ConsultFinal;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Perks\Actions\RedeemInvite;
use App\Modules\Perks\DataRights\PerksSection;
use App\Modules\Perks\Fraud\InvitesOnOneDevice;
use App\Modules\Perks\Fraud\RewardsOnOneDevice;
use App\Modules\Perks\Support\AgreedTerms;
use App\Modules\Perks\Support\ConsultCredits;
use App\Modules\Perks\Support\PerkDiscounts;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class PerksServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        Discounts::class => PerkDiscounts::class,
        PerkTerms::class => AgreedTerms::class,
        ConsultFinal::class => ConsultCredits::class,
        InviteDoor::class => RedeemInvite::class,
    ];

    public function register(): void
    {
        $this->app->tag(PerksSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag(RewardsOnOneDevice::class, FraudRule::TAG);
        $this->app->tag(InvitesOnOneDevice::class, DeviceLogins::TAG);
    }

    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/admin.php');
            Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/api.php');
        }
    }
}
