<?php

declare(strict_types=1);

namespace App\Modules\Doctors;

use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Auth\Contracts\SurfaceLanding;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Desk\DeskWork;
use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Directory\VideoDoctors;
use App\Core\Settings\Contracts\ScopeTargets;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Actions\Review\EraseApplicationAgain;
use App\Modules\Doctors\Console\SlotsRebuildCommand;
use App\Modules\Doctors\Contracts\BookableCheck;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Doctors\Policies\DoctorApplicationPolicy;
use App\Modules\Doctors\Policies\DutyShiftPolicy;
use App\Modules\Doctors\Policies\SchedulePolicy;
use App\Modules\Doctors\Settings\FeeRangeInOrder;
use App\Modules\Doctors\Settings\ReapplyWithinRetention;
use App\Modules\Doctors\Settings\SlotsCoverBookingDays;
use App\Modules\Doctors\Support\ApplicantLanding;
use App\Modules\Doctors\Support\ApplicationsDesk;
use App\Modules\Doctors\Support\DoctorDataSection;
use App\Modules\Doctors\Support\DoctorDirectoryAdapter;
use App\Modules\Doctors\Support\DoctorDisplayName;
use App\Modules\Doctors\Support\DoctorIdentityAdapter;
use App\Modules\Doctors\Support\DoctorPayeesAdapter;
use App\Modules\Doctors\Support\DoctorScopeTargets;
use App\Modules\Doctors\Support\DutyHoursAdapter;
use App\Modules\Doctors\Support\PractisingDoctors;
use App\Modules\Doctors\Support\VideoDoctorsAdapter;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\DutyHours;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The Doctors module: its route files (one per group of WP-11), Policies and what it lends to Core (plan-WP-11 piece 1K-b).
 * Every route file is loaded here already, so a group writes its routes and does not touch this file.
 */
final class DoctorsServiceProvider extends ServiceProvider
{
    /** Each with the owner of its routes. */
    private const array WEB = [
        'web-apply.php', // A
        'web-review.php', // B
        'web-catalogue.php', // C
        'web-schedule.php', // D
        'web-roster.php', // E1
        'web-roster-swaps.php', // E2
    ];

    private const array API = [
        'api-public.php', // C
        'api-doctor.php', // the lead, from D and E1
    ];

    public function register(): void
    {
        // plan-WP-24: what this module gives to the first page of the admin panel.
        $this->app->tag(ApplicationsDesk::class, DeskWork::TAG);

        // WP-09 group A: the speciality and doctor targets of a setting override (plan-WP-09 decision 6).
        $this->app->singleton(DoctorScopeTargets::class);
        $this->app->tag([DoctorScopeTargets::class], ScopeTargets::TAG);

        $this->app->bind(BookableCheck::class, PractisingDoctors::class);
        $this->app->bind(PublicDoctorDirectory::class, DoctorDirectoryAdapter::class);
        // WP-23: who is shown with a video, and whether a member of staff is its doctor.
        $this->app->bind(VideoDoctors::class, VideoDoctorsAdapter::class);
        $this->app->bind(DoctorIdentityCheck::class, DoctorIdentityAdapter::class);
        $this->app->bind(DoctorPayees::class, DoctorPayeesAdapter::class);
        $this->app->bind(DutyHours::class, DutyHoursAdapter::class);
        $this->app->tag([FeeRangeInOrder::class, SlotsCoverBookingDays::class, ReapplyWithinRetention::class], SettingsService::CROSS_CHECKS);
        $this->app->tag([DoctorDisplayName::class], DisplayNamesForKind::TAG);
        $this->app->tag([ApplicantLanding::class], SurfaceLanding::TAG);
        $this->app->tag([DoctorDataSection::class], PersonDataRegistry::USER_SECTIONS);
        $this->app->tag([EraseApplicationAgain::class], ErasesAgain::TAG);
    }

    public function boot(): void
    {
        Gate::policy(Doctor::class, DoctorAdminPolicy::class);
        Gate::policy(DutyShift::class, DutyShiftPolicy::class);
        Gate::policy(ScheduleException::class, SchedulePolicy::class);
        // Two rules with no model of their own: a file belongs to Core, and an own application has no id in its address.
        Gate::define(CredentialFilePolicy::VIEW, [CredentialFilePolicy::class, 'view']);
        foreach (DoctorApplicationPolicy::ABILITIES as $ability => $method) {
            Gate::define($ability, [DoctorApplicationPolicy::class, $method]);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([SlotsRebuildCommand::class]);
        }

        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (self::WEB as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
        foreach (self::API as $file) {
            Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes/'.$file);
        }
        // The photos: outside `web`, so no session is started and no cookie is set (decision 18).
        Route::group([], __DIR__.'/routes/media.php');
    }
}
