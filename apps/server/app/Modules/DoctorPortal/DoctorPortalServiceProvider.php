<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal;

use App\Core\Auth\Contracts\DoctorsDay;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use App\Core\DataRights\HealthRecord\UsesHealthRecord;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Ui\HomePart;
use App\Modules\DoctorPortal\Actions\Day\ReadMyDay;
use App\Modules\DoctorPortal\Actions\Notes\SignNotes;
use App\Modules\DoctorPortal\DataRights\ChatSection;
use App\Modules\DoctorPortal\DataRights\DoctorRecord;
use App\Modules\DoctorPortal\DataRights\DoctorUses;
use App\Modules\DoctorPortal\Events\DoctorChatAnswered;
use App\Modules\DoctorPortal\Support\ChatHome;
use App\Modules\DoctorPortal\Support\ChatNotices;
use App\Modules\DoctorPortal\Support\DoctorChatPurpose;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Prescriptions\Contracts\LockNotes;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The working place of a doctor (plan-WP-19). */
final class DoctorPortalServiceProvider extends ServiceProvider
{
    /** Files of routes/. */
    private const array ROUTES = ['console-work.php', 'app-chats.php'];

    public function register(): void
    {
        // Whoever closes a consult signs its notes (plan-WP-19 decision 9).
        $this->app->bind(LockNotes::class, SignNotes::class);
        $this->app->bind(DoctorsDay::class, ReadMyDay::class);
        $this->app->tag(ChatSection::class, PersonDataRegistry::SECTIONS);
        $this->app->tag([DoctorUses::class], UsesHealthRecord::TAG);
        $this->app->tag([DoctorRecord::class], HealthRecordPart::TAG);
        $this->app->tag(DoctorChatPurpose::class, CheckoutPurpose::TAG);
        $this->app->tag(ChatHome::class, HomePart::TAG);
    }

    public function boot(): void
    {
        // A technical limit per account, no business value: the page saves two seconds after the last key.
        RateLimiter::for('work_write', static fn (Request $request): Limit => Limit::perMinute(120)->by('work_write:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        Event::listen(DoctorChatAnswered::class, ChatNotices::class);
        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (self::ROUTES as $file) {
            Route::middleware('web')->group(__DIR__.'/routes/'.$file);
        }
    }
}
