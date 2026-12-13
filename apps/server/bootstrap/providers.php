<?php

use App\Core\CoreServiceProvider;
use App\Modules\AI\AIServiceProvider;
use App\Modules\Education\EducationServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SampleDataServiceProvider;

return [
    CoreServiceProvider::class,
    AIServiceProvider::class,
    EducationServiceProvider::class,
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
    SampleDataServiceProvider::class,
];
