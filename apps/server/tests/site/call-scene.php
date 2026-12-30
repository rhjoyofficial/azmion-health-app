<?php

declare(strict_types=1);

/*
 * One consult that can begin now, and the two browsers that may enter it, for the journeys of a call (tests/site/call-journeys.mjs).
 * Run it in the container of a served local app, after `php artisan sample:seed`:
 *   php tests/site/call-scene.php [video|audio] [time|line]
 * It books with the real steps: a time that begins in three minutes, or a place in the line of "a doctor now" whose duty doctor is not
 * switched on yet. It prints one line of JSON: the addresses, and for each of the
 * two a cookie of a signed-in browser. It refuses to run unless APP_ENV is local and the sample mode is on.
 */

use App\Core\Sample\SampleMode;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Actions\Queue\JoinQueue;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\GpSpeciality;
use App\Modules\Booking\Support\InstantOrder;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Support\Actions\DangerSignsNow;
use Carbon\CarbonImmutable;
use Database\Sample\LoginsSample;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('app.env') !== 'local' || ! app(SampleMode::class)->isOn()) {
    fwrite(STDERR, "REFUSED: this scene is for a local app with sample data only.\n");
    exit(1);
}

// The handler of the app prints an error and ends with 0: the journey must see that there is no scene.
set_exception_handler(function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().' '.$error->getFile().':'.$error->getLine()."\n");
    exit(1);
});

$mode = $argv[1] ?? 'video';
$isLine = ($argv[2] ?? 'time') === 'line';
$sample = fn (string $code): User => User::query()->where('email', LoginsSample::email($code))->where('is_sample', true)->sole();
$patient = $sample('PAT');
$doctorLogin = $sample($isLine ? 'DUT' : 'DOC');
$person = (string) DB::table('persons')->where('user_id', $patient->id)->value('id');
$doctor = DB::table('doctors')->where('user_id', $doctorLogin->id)->first(['id']);

$set = function (string $key, mixed $value): void {
    DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]);
    app(SettingsService::class)->forget([$key]);
};
$set('calls.enabled', true);

/** The place in the line: the switch of the duty doctor is off, so the journey itself turns it on and says yes. */
$inLine = function () use ($patient, $person, $doctor, $mode): Booking {
    $gp = GpSpeciality::id() ?? throw new RuntimeException('the sample sells no doctor now');
    $fee = app(FeeLookup::class)->forSpeciality($gp, 'instant', $mode, app(Clock::class)->now())->feeTaka ?? throw new RuntimeException('no price for a doctor now');
    $signs = app(DangerSignsNow::class)->version();
    $check = $signs === null ? null : app(CheckDangerSigns::class)->handle($patient, $person, $signs, [])->checkId;
    $on = fn (string $word): int => DB::table('duty_shift_members')->where('doctor_id', $doctor->id)->update(['availability' => $word]);
    // Nobody can join while no doctor is there.
    $on('available');
    $booking = app(JoinQueue::class)->handle($patient, $person, new InstantOrder($mode, $fee, $check));
    $on('off');

    return $booking;
};
/** A time in three minutes. */
$aTime = function () use ($patient, $person, $doctor, $mode, $set): Booking {
    // A time that begins sooner than a hold lasts cannot be booked.
    $hold = app(SettingsService::class)->int('booking.hold_minutes');
    $set('booking.hold_minutes', 1);

    // Whatever is still free in the calendar of the doctor makes room.
    $starts = CarbonImmutable::now('UTC')->addMinutes(3)->startOfMinute();
    $ends = $starts->addMinutes(15);
    $written = fn (CarbonImmutable $at): string => $at->format('Y-m-d H:i:sP');
    $template = DB::table('slots')->where('doctor_id', $doctor->id)->first(['speciality_id']);
    DB::table('slots')->where('doctor_id', $doctor->id)->where('status', 'open')->where('starts_at', '<', $written($ends))->where('ends_at', '>', $written($starts))->delete();
    $slot = (string) DB::table('slots')->insertGetId([
        'doctor_id' => $doctor->id, 'speciality_id' => $template->speciality_id, 'starts_at' => $written($starts), 'ends_at' => $written($ends),
        'modes' => '{video,audio}', 'status' => 'open', 'release_to' => 'open',
    ]);

    $signs = app(DangerSignsNow::class)->version();
    $check = $signs === null ? null : app(CheckDangerSigns::class)->handle($patient, $person, $signs, [])->checkId;
    $fee = app(FeeLookup::class)->for($doctor->id, $template->speciality_id, 'scheduled', $mode, app(Clock::class)->now())->feeTaka ?? throw new RuntimeException('no price for the sample doctor');
    $booking = app(BookConsult::class)->handle($patient, $person, new TimeOrder($slot, $mode, $fee, $check));
    $set('booking.hold_minutes', $hold);

    return $booking;
};

$booking = $isLine ? $inLine() : $aTime();
app(GiveBookingConsent::class)->handle($patient, $person, $booking->id, 1, 'en');
app()->forgetScopedInstances();
app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $patient);

$consult = (string) DB::table('consults')->where('booking_id', $booking->id)->value('id');

/** A browser that is signed in: its session, and the cookie that names it. @return array{name: string, value: string} */
$browser = function (User $user, Surface $surface): array {
    $device = DeviceSession::factory()->create(['user_id' => $user->id, 'app' => 'web', 'platform' => 'web', 'device_name' => 'Chrome']);
    $session = app('session')->driver();
    $session->setId(null);
    $session->start();
    $session->flush();
    $session->put([
        app('auth')->guard('web')->getName() => $user->id,
        SignInFlow::SESSION_DEVICE => (string) $device->getKey(),
        SignInFlow::SESSION_SURFACE => $surface->value,
        SignInFlow::SESSION_LAST_ACTIVITY => time(),
    ]);
    $session->save();
    $name = config()->string('session.cookie');

    return ['name' => $name, 'value' => app('encrypter')->encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$session->getId(), false)];
};

echo json_encode([
    // Our own live line: the only address beside ours and the call server that a call page may ask.
    'live' => config()->string('services.live.public_url'),
    'consult' => $consult,
    'isLine' => $isLine,
    'patient' => ['page' => "/app/people/{$person}/bookings/{$booking->id}".($isLine ? '/queue' : ''), 'call' => "/app/people/{$person}/consults/{$consult}/call", 'cookie' => $browser($patient, Surface::PatientWeb)],
    // The same person, signed in on another device: two browsers with one cookie are one device to the server.
    'second' => ['cookie' => $browser($patient, Surface::PatientWeb)],
    'doctor' => ['page' => $isLine ? '/console/duty' : "/console/bookings/{$booking->id}", 'call' => "/console/consults/{$consult}/call", 'cookie' => $browser($doctorLogin, Surface::Console)],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
