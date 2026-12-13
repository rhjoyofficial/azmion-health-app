<?php

use App\Core\CoreServiceProvider;
use App\Modules\Accounts\AccountsServiceProvider;
use App\Modules\AI\AIServiceProvider;
use App\Modules\Education\EducationServiceProvider;
use App\Modules\Foundation\FactorsServiceProvider;
use App\Modules\Foundation\FoundationServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SampleDataServiceProvider;

return [
    CoreServiceProvider::class,
    FoundationServiceProvider::class,
    FactorsServiceProvider::class,
    AccountsServiceProvider::class,
    AIServiceProvider::class,
    EducationServiceProvider::class,
    AppServiceProvider::class,
    HorizonServiceProvider::class,
    SampleDataServiceProvider::class,
];
