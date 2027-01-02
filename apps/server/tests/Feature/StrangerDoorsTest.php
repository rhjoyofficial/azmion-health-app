<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\Strangers;

uses(RefreshDatabase::class);

/*
 * A role alone is not enough (plan-WP-26 part 6): whoever has the same role and knocks at an address with an id of somebody else hears what
 * an id that does not exist would answer, and nothing is written. Every address with an id in it outside the office is walked: a new one
 * without being written down here, as long as the world of Tests\Support\Strangers has one of what its id names.
 */

/** Walked by a table of their own, each of which finds a new address by itself. */
const SDT_ELSEWHERE = [
    '~^(app/helper|api/v1/helper)/~' => 'AI/Helper/HelperDoorsTest.php',
    '~\{consult\}/call~' => 'Calls/CallIdorTest.php',
    '~recording|quality~' => 'Calls/RecordingPagesTest.php',
    '~^hw/~' => 'Booking/Assist/BookBesideTest.php',
    '~video~' => 'Education/VideoIdorTest.php',
];

/** Nobody is a stranger there: the address, and why. */
const SDT_NO_STRANGER = [
    '~^admin/(?!partner/)~' => 'the office: a role decides, and no family (tests/Schema/route-roles.txt, Office/WhoMayLookTest)',
    '~^console/office/~' => 'a supervisor reads and closes with a written reason (spec/03 M07, letter R)',
    '~^(\{|media/|brand/|doctor-media/|api/v1/(cms|doctors)/|app/consent-texts/|app/book/\{doctor\}$)~' => 'there for everybody',
    '~^(freeze/|phone-move/|payments/sslcommerz/)~' => 'the long word in the address is the key',
    '~^(horizon|dev/)~' => 'tools of the developers',
    '~^api/v1/admin/~' => 'no login of the office has an app',
];

/** There a stranger hears another word than 403 or 404, still the same for an id of somebody else and for none: the door, the answer, why. */
const SDT_SAYS = [
    '~ app/(family/\{group\}/|caregiver-links/)~' => [303, 'back to the list with one sentence, as from an old tab (BackToList)'],
    '~ (app|console)/settings/phone/\{change\}/confirm$~' => [303, 'the change stands in the session, and the id alone opens nothing'],
    '~ api/v1/me/phone-change/\{change\}/confirm$~' => [422, 'the change stands in the ticket, and the id alone opens nothing'],
    '~^DELETE console/(templates|favourites)/~' => [200, 'gone is gone'],
    '~ payments/\{payment\}/back$~' => [303, 'only leads on to the page of the payment, which is a 404'],
];

/** There the owner of this world hears a no as well, for what it has one of is not in the state the door asks for: the test that walks both. */
const SDT_OWNER_ELSEWHERE = [
    '~invitations/\{invitation\}/(accept|decline)$|caregiver-links/\{invitation\}/accept$~' => 'Accounts/InvitationTest.php',
    '~caregiver-invitations/~' => 'Accounts/CaregiverLinkTest.php',
    '~own-account~' => 'Accounts/OwnAccountStartTest.php',
    '~/restore$~' => 'Accounts/RemovedDependantTest.php',
    '~ app/family/\{group\}/dependants~' => 'Accounts/DependantTest.php',
    '~data-requests/\{req\}/download$~' => 'Accounts/ExportDownloadTest.php',
    '~consents/\{consent\}/withdraw$~' => 'Accounts/WithdrawConsentTest.php',
    '~phone(-change)?/\{change\}/confirm$~' => 'Accounts/PhoneChangeTest.php',
    '~/work/ai/~' => 'AI/WorkAiTest.php',
    '~earnings/statements/~' => 'Payments/Doctor/EarningsPageTest.php',
    '~duty/forms/voice-notes/~' => 'Booking/Duty/BoardTest.php',
    '~duty/patients/~' => 'Booking/Duty/FinishPatientTest.php',
    '~^DELETE console/fee-offers/~' => 'Payments/Fees/OwnFeeOfferRoutesTest.php',
    '~/calls/papers/~' => 'Calls/PapersTest.php',
    '~ (app|api/v1)/(people/\{person\}/)?doctor-chats/~' => 'DoctorPortal/PaidChatTest.php',
    '~papers/\{invoice\}$~' => 'Payments/Papers/PaperDoorsTest.php',
    '~ practice-bank/| payments/\{payment\}/back$~' => 'Payments/PayDoorsTest.php',
    '~^DELETE (app|api/v1)/consults/\{consult\}/reviews?$~' => 'Support/Reviews/OwnReviewTest.php',
];

/** @return array<string, RoutingRoute> */
function sdt_doors(): array
{
    $ofBooking = (string) file_get_contents(base_path('tests/Feature/Booking/BookingIdorTest.php'));
    $doors = [];
    foreach (Route::getRoutes() as $route) {
        $isKnown = array_filter(array_keys(SDT_ELSEWHERE + SDT_NO_STRANGER), static fn (string $where): bool => preg_match($where, $route->uri()) === 1) !== [];
        if ($route->parameterNames() !== [] && ! $isKnown && ! str_contains($ofBooking, "'{$route->getName()}'")) {
            $doors[$route->methods()[0].' '.$route->uri()] = $route;
        }
    }

    return $doors;
}

it('names tests that are there, and has one of everything an address can ask for', function (): void {
    foreach ([...array_fill_keys(SDT_ELSEWHERE, '/getRoutes\(\)/'), ...array_fill_keys(SDT_OWNER_ELSEWHERE, '/404|another move|stranger|nobody else|assertNotFound/')] as $test => $word) {
        expect(base_path("tests/Feature/{$test}"))->toBeFile()->and((string) file_get_contents(base_path("tests/Feature/{$test}")))->toMatch($word);
    }
    $ids = Strangers::world()->ids;
    $missing = array_filter(array_map(static fn (RoutingRoute $route): array => array_diff($route->parameterNames(), array_keys($ids)), sdt_doors()));

    $unused = array_filter(array_keys(SDT_SAYS + SDT_OWNER_ELSEWHERE), static fn (string $door): bool => preg_grep($door, array_keys(sdt_doors())) === []);

    expect($missing)->toBe([])->and($unused)->toBe([]);
});

it('tells a stranger with the same role nothing at any address with an id', function (string $where): void {
    $world = Strangers::world();
    $nowhere = $world->nowhere();
    $wrong = $shut = $log = [];
    foreach (sdt_doors() as $door => $route) {
        if (preg_match($where, $route->uri()) !== 1) {
            continue;
        }
        [$owner, $stranger] = $world->pair($route);
        $none = $world->hear($stranger, $route, $nowhere);
        $real = $world->hear($stranger, $route, $world->ids);
        $says = array_column(array_filter(SDT_SAYS, static fn (string $of): bool => preg_match($of, $door) === 1, ARRAY_FILTER_USE_KEY), 0);
        $isNo = in_array($real['status'], [403, 404, ...$says], true);
        if (! $isNo || $real !== $none || $real['wrote'] !== [] || $real['asks'] !== []) {
            $wrong[$door] = [$none, $real];
        }
        // The thing of somebody else under the own person: both are asked together.
        $things = array_diff($route->parameterNames(), ['person', 'type']);
        if (in_array('person', $route->parameterNames(), true) && array_filter(array_intersect_key($world->ids, array_flip($things)), Str::isUuid(...)) !== []) {
            $none = $world->hear($stranger, $route, [...$nowhere, 'person' => $world->ownPerson]);
            $real = $world->hear($stranger, $route, [...$world->ids, 'person' => $world->ownPerson]);
            if ($real !== $none || $real['wrote'] !== [] || $real['asks'] !== []) {
                $wrong["{$door} under the own person"] = [$none, $real];
            }
        }
        // The control: whose it is hears something else than for an id nobody has. Without it a door that is shut to everybody would pass.
        $mine = $world->hear($owner, $route, $world->ids);
        if ($mine === $world->hear($owner, $route, $nowhere) && array_filter(array_keys(SDT_OWNER_ELSEWHERE), static fn (string $of): bool => preg_match($of, $door) === 1) === []) {
            $shut[] = $door;
        }
        $log[] = "{$door}: owner {$mine['status']} ".implode(',', $mine['asks']).($mine === $world->hear($owner, $route, $nowhere) ? ' SAME' : '');
    }
    file_put_contents(storage_path('logs/strangers.txt'), implode("\n", $log)."\n".json_encode($wrong, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);

    expect(array_keys($wrong))->toBe([])->and($shut)->toBe([]);
})->with(['the website' => ['~^(app|payments|practice-bank)/~'], 'the app' => ['~^api/~'], 'the console and the laboratory' => ['~^(console|admin)/~']]);
