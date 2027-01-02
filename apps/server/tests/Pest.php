<?php

use App\Http\Dev\DevRoutes;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\AsSmallAccount;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// The work of every day with the account that the app has on a server: it owns no table, and no door of the owner opens for it (plan-WP-25, 25h).
// Sign in, book, pay in practice, sign a prescription, the rules of the night, and who may do what.
pest()->use(AsSmallAccount::class)->in(
    'Feature/Foundation/CodeVerifyTest.php',
    'Feature/Foundation/PinTest.php',
    'Feature/Foundation/TwoStepTest.php',
    'Feature/Foundation/RolePermissionsTest.php',
    'Feature/Foundation/DuplicateRoleTest.php',
    'Feature/Booking/BookConsultTest.php',
    'Feature/Booking/ConfirmBookingTest.php',
    'Feature/Payments/Checkout/StartPaymentTest.php',
    'Feature/Payments/PracticeBankTest.php',
    'Feature/Payments/Night',
    'Feature/Prescriptions/SignPrescriptionTest.php',
    'Feature/Prescriptions/NightlyCheckTest.php',
    'Feature/Core/DataRights/Retention/RetentionNightTest.php',
    'Feature/Accounts/DeletionDueTest.php',
);

// No payment test reaches a bank: a call that nobody faked is an error (plan-WP-13, 13a group A).
uses()->beforeEach(fn () => Http::preventStrayRequests())->in('Feature/Payments');

// The races commit on connections of their own and clean up by id. The SMS counts of a day have no id, so they would stay for every later
// test of this database (EndOldTest met two of them), and so would the keys of what was told (NoticeKeysTest met those of the queue).
// Taken away after the test's own transaction is rolled back, or this would wait for it.
uses()->beforeEach(function (): void {
    $this->beforeApplicationDestroyed(static function (): void {
        DB::table('sms_day_pots')->delete();
        DB::table('notice_keys')->delete();
    });
})->in('Feature/Schema/Concurrency');

// Core kit and module unit tests get the app container (config, Clock binding) but no database.
pest()->extend(TestCase::class)
    ->in('Unit/Core', 'Unit/Foundation', 'Unit/Accounts');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Schema tests (WP-03): the database must refuse $write with an error that contains $message (a constraint name or
 * a trigger message). The write runs in a savepoint, so the test's transaction stays usable after the refusal.
 */
function schemaRefuses(Closure $write, string $message): void
{
    expect(fn () => DB::transaction($write))
        ->toThrow(QueryException::class, $message);
}

/** Schema tests (WP-03): the database accepts $write (savepoint, so a refusal shows its real message). */
function schemaAccepts(Closure $write): void
{
    DB::transaction($write);
    expect(true)->toBeTrue();
}

// Dev UI kit gallery (plan-WP-06 R10): open or close the three locks, then register its routes.
function uiKitEnvironment(string $environment, bool $debug, bool $flag): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.debug' => $debug, 'app.dev_ui_kit' => $flag]);
}

function uiKitRegister(): void
{
    DevRoutes::registerIfEnabled();
    Route::getRoutes()->refreshNameLookups();
    Route::getRoutes()->refreshActionLookups();
}
