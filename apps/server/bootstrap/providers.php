<?php

use App\Core\CoreServiceProvider;
use App\Modules\Accounts\AccountsServiceProvider;
use App\Modules\Admin\AdminServiceProvider;
use App\Modules\AI\AIServiceProvider;
use App\Modules\Booking\BookingServiceProvider;
use App\Modules\Calls\CallsServiceProvider;
use App\Modules\DoctorPortal\DoctorPortalServiceProvider;
use App\Modules\Doctors\DoctorsServiceProvider;
use App\Modules\Education\EducationServiceProvider;
use App\Modules\Foundation\FactorsServiceProvider;
use App\Modules\Foundation\FoundationServiceProvider;
use App\Modules\Payments\PaymentsServiceProvider;
use App\Modules\Perks\PerksServiceProvider;
use App\Modules\Prescriptions\PrescriptionsServiceProvider;
use App\Modules\Services\ServicesServiceProvider;
use App\Modules\Support\SupportServiceProvider;
use App\Modules\Vault\VaultServiceProvider;
use App\Modules\Web\WebServiceProvider;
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
    // plan-WP-09 step 1: every WP-09 provider, registered once here by the lead.
    AdminServiceProvider::class,
    WebServiceProvider::class,
    DoctorsServiceProvider::class,
    BookingServiceProvider::class,
    CallsServiceProvider::class,
    PaymentsServiceProvider::class,
    PerksServiceProvider::class,
    PrescriptionsServiceProvider::class,
    ServicesServiceProvider::class,
    DoctorPortalServiceProvider::class,
    SupportServiceProvider::class,
    VaultServiceProvider::class,
    AppServiceProvider::class,
    HorizonServiceProvider::class,
    SampleDataServiceProvider::class,
];
