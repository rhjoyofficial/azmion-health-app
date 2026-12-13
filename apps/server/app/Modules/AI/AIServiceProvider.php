<?php

declare(strict_types=1);

namespace App\Modules\AI;

use App\Core\Settings\SettingsService;
use App\Modules\AI\Settings\AdapterIsActiveVendor;
use Illuminate\Support\ServiceProvider;

/** M12 AI: adds its spec/08 section 4 save check (the adapter names an active vendor) to the settings service. */
final class AIServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([AdapterIsActiveVendor::class], SettingsService::CROSS_CHECKS);
    }
}
