<?php

declare(strict_types=1);

/*
 * Two consults whose call is over, medicines and rules for practice, and the three browsers of the journeys of a prescription
 * (tests/site/rx-journeys.mjs). Run it in the container of a served local app, after `php artisan sample:seed`:
 *   php tests/site/rx-scene.php
 * It prints one line of JSON: the consults, and for each of the three a cookie of a signed-in browser. It refuses to run unless APP_ENV is
 * local and the sample mode is on. The names of medicines are contents everybody knows; what the rules say is made up for this scene.
 */

use App\Core\RuleSets\RuleSetKind;
use App\Core\Sample\SampleMode;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Prescriptions\Models\Medicine;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\IngredientFactory;
use Database\Sample\LoginsSample;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Tests\Support\RuleSetFixtures;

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

$sample = fn (string $code): User => User::query()->where('email', LoginsSample::email($code))->where('is_sample', true)->sole();
[$patient, $doctor, $boss, $lead] = [$sample('PAT'), $sample('DOC'), $sample('SUP'), $sample('ML')];
$personId = (string) DB::table('persons')->where('user_id', $patient->id)->value('id');
$doctorId = (string) DB::table('doctors')->where('user_id', $doctor->id)->value('id');

foreach (['paracetamol' => 'Practice Fever', 'ibuprofen' => 'Practice Pain', 'warfarin' => 'Practice Thinner'] as $content => $brand) {
    Medicine::factory()->create(['brand_name' => $brand, 'generic_name' => $content]);
}
Medicine::factory()->create(['brand_name' => 'Practice Forbidden', 'generic_name' => 'codeine']);
DB::table('ingredients')->where('id', IngredientFactory::named('codeine')[0])->update(['never_remote' => true, 'never_remote_source' => 'The scene of the journeys']);
RuleSetFixtures::activeSet(RuleSetKind::MedicineRules, [
    ...array_map(fn (string $name): array => ['generic_name' => $name, 'list_tag' => 'O', 'on_violation' => 'allow', 'applies_when' => '{}', 'reason_en' => null], ['paracetamol', 'ibuprofen']),
    ['generic_name' => 'warfarin', 'list_tag' => 'A', 'on_violation' => 'refuse', 'applies_when' => '{"mode": "video"}', 'reason_en' => 'Not in this practice scene.', 'reason_bn' => 'এই অনুশীলনে নয়।'],
]);

$consults = [];
foreach ([2, 1] as $daysAgo) {
    $starts = CarbonImmutable::now('UTC')->subDays($daysAgo)->startOfHour();
    $slot = Slot::factory()->create(['doctor_id' => $doctorId, 'starts_at' => $starts, 'ends_at' => $starts->addMinutes(15)]);
    $booking = Booking::factory()->create(['slot_id' => $slot->id, 'person_id' => $personId]);
    $consult = Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]);
    $consult->update(['status' => 'ended', 'ended_at' => CarbonImmutable::now('UTC')->subMinute(), 'service_outcome' => 'enough']);
    foreach (['said_name_degree', 'confirmed_age_identity', 'adult_present_for_child'] as $point) {
        DB::table('consult_checklist_items')->insert(['consult_id' => $consult->id, 'item_key' => $point, 'done_at' => CarbonImmutable::now('UTC')]);
    }
    $consults[] = $consult->id;
}

/** A browser that is signed in: its session, and the cookie that names it. @return array{name: string, value: string} */
$browser = function (User $user, Surface $surface): array {
    $device = DeviceSession::factory()->create(['user_id' => $user->id, 'app' => 'web', 'platform' => 'web', 'device_name' => 'Chrome', 'step_up_at' => CarbonImmutable::now('UTC')]);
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
    'consults' => $consults,
    'doctor' => $browser($doctor, Surface::Console),
    'supervisor' => $browser($boss, Surface::Console),
    'lead' => $browser($lead, Surface::Admin),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
